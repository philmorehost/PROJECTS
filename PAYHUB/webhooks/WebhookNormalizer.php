<?php
require_once __DIR__ . '/../includes/functions.php';
function payhub_normalize_webhook(string $providerId, array $raw): ?array {
    require_once __DIR__ . '/../includes/providers/ProviderFactory.php';
    try {
        $provider = ProviderFactory::make($providerId);
        $rawBody = json_encode($raw);
        $evt = $provider->parseWebhookEvent($rawBody);
        if (!$evt) {
            $ref = $raw['data']['reference'] ?? $raw['paymentReference'] ?? $raw['eventData']['paymentReference'] ?? null;
            if (!$ref) return null;
            return ['provider'=>$providerId,'type'=>'charge.success','payHubReference'=>$ref,'amount'=>isset($raw['data']['amount'])?(float)$raw['data']['amount']/100:null,'data'=>$raw,'raw'=>$raw];
        }
        return $evt;
    } catch (Throwable $e) { error_log("[PayHub] webhook normalize failed {$providerId}: ".$e->getMessage()); return null; }
}
function payhub_process_normalized_event(array $event): array {
    $ref = trim((string)($event['payHubReference'] ?? ''));
    if ($ref==='') return ['ok'=>false,'reason'=>'no_reference'];
    $db = Database::connect();
    $stmt=$db->prepare("SELECT * FROM transactions WHERE reference=? LIMIT 1");
    $stmt->execute([$ref]);
    $tx=$stmt->fetch();
    if (!$tx) {
        $stmt2=$db->prepare("SELECT * FROM payouts WHERE reference=? OR id=? LIMIT 1");
        $stmt2->execute([$ref,$ref]);
        $payout=$stmt2->fetch();
        if ($payout) {
            $status = $event['type']==='transfer.success' ? 'success' : ($event['type']==='transfer.failed' ? 'failed' : 'pending');
            try { $db->prepare("UPDATE payouts SET status=?, gateway_response=? WHERE id=?")->execute([$status, json_encode($event['data']??[]), $payout['id']]); } catch(Throwable $e) {}
            return ['ok'=>true,'reason'=>'payout_'.$status];
        }
        return ['ok'=>false,'reason'=>'tx_not_found'];
    }
    if ($tx['status']==='success' && $event['type']==='charge.success') return ['ok'=>true,'reason'=>'already_success'];
    if ($event['amount']!==null && isset($tx['amount']) && (float)$event['amount'] + 0.001 < (float)$tx['amount']) {
        try { log_transaction_event((int)$tx['id'],'amount_mismatch',"Webhook amount ".number_format((float)$event['amount'],2)." < stored ".number_format((float)$tx['amount'],2)." — not fulfilling. Provider: {$event['provider']}"); } catch(Throwable $e) {}
        return ['ok'=>false,'reason'=>'amount_mismatch'];
    }
    if ($event['type']!=='charge.success' && $event['type']!=='charge.completed') {
        if (in_array($event['type'], ['refund.processed','charge.refunded','charge.dispute.create','transfer.failed'])) {
            $revRef = $event['provider_ref'] ?? $ref.'_rev_'.bin2hex(random_bytes(3));
            $amt = (float)($event['amount'] ?? $tx['amount']);
            try { record_transaction_reversal((int)$tx['id'],$revRef,$amt,$event['type']); } catch(Throwable $e) {}
            return ['ok'=>true,'reason'=>'reversal_handled'];
        }
        return ['ok'=>true,'reason'=>'event_ignored_'.$event['type']];
    }
    try {
        if (function_exists('fulfilTransaction')) {
            $res = fulfilTransaction((int)$tx['id'], $event);
            return ['ok'=>true,'reason'=>'fulfilled','res'=>$res];
        }
        $provider = ProviderFactory::makeForTransaction($tx);
        $verification = $provider->verifyTransaction($ref, (bool)$tx['is_test']);
        $fee = isset($verification['data']['gateway_fee']) ? (float)$verification['data']['gateway_fee'] : 0;
        if ($fee===0) { $fee = $provider->estimateFee((float)$tx['amount'], false, $tx['channel']??''); }
        $markup = (float)getConfig($tx['is_test']?'local_markup_percent':'local_markup_percent','0') * (float)$tx['amount']/100;
        $settled = max(0, (float)$tx['amount'] - $fee - $markup);
        $db->beginTransaction();
        $u=$db->prepare("SELECT * FROM transactions WHERE id=? FOR UPDATE"); $u->execute([(int)$tx['id']]); $locked=$u->fetch();
        if (!$locked || $locked['status']==='success') { $db->rollBack(); return ['ok'=>true,'reason'=>'already_success_locked']; }
        $db->prepare("UPDATE transactions SET status='success', gateway_amount=?, settled_amount=?, paid_at=NOW(), gateway_provider=? WHERE id=?")
           ->execute([$verification['data']['gateway_amount']??$tx['amount'], $settled, $tx['gateway_provider']??$event['provider'], (int)$tx['id']]);
        log_ledger_entry((int)$tx['user_id'], $settled, 'credit', 'transaction', 'Payment for '.$ref, (bool)$tx['is_test']);
        log_transaction_event((int)$tx['id'],'charge.success','Fulfilled via '.$event['provider'].' webhook. Fee '.number_format($fee,2).' markup '.number_format($markup,2));
        $db->commit();
        if (function_exists('payhub_enqueue_generic_outbox')) payhub_enqueue_generic_outbox($db,(int)$tx['id'],'charge.success');
        return ['ok'=>true,'reason'=>'fulfilled_via_webhook'];
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('[PayHub] fulfil via webhook failed '.$ref.': '.$e->getMessage());
        return ['ok'=>false,'reason'=>'fulfil_error '.$e->getMessage()];
    }
}
