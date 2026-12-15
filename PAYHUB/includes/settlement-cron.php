<?php
// A1 Instant + Split settlement cron — call after fulfilTransaction() or via cron every minute for instant
require_once __DIR__ . '/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();

function payhub_enqueue_settlement_for_tx(array $tx): void {
    // Called inside fulfilTransaction() after ledger credit — enqueues instant/split payouts
    $userId = (int)$tx['user_id'];
    $db = Database::connect();
    $prefStmt = $db->prepare("SELECT * FROM settlement_preferences WHERE user_id=?");
    $prefStmt->execute([$userId]); $pref = $prefStmt->fetch();
    if (!$pref) return; // default T+1 — existing payout-cron handles T+1, nothing to enqueue
    $mode = $pref['mode'] ?? 't1';
    if ($mode === 't1') return;

    $amount = (float)($tx['settled_amount'] ?? $tx['amount']);
    if ($amount <= 0) return;

    if ($mode === 'instant') {
        $feePct = (float)($pref['instant_fee_percent'] ?? getConfig('instant_settlement_fee_percent','0.5'));
        $fee = round($amount * $feePct / 100, 2);
        $net = max(0, $amount - $fee);
        if ($net <= 0) return;
        // Atomic enqueue — UNIQUE tx+mode prevents duplicate on duplicate webhook
        try {
            $db->prepare("INSERT IGNORE INTO settlement_queue (transaction_id, user_id, amount, net_amount, mode, status) VALUES (?,?,?,?,?, 'queued')")
               ->execute([$tx['id'], $userId, $amount, $net, 'instant']);
            if ($db->lastInsertId() || $db->query("SELECT ROW_COUNT()")->fetchColumn()==0) {
                // Log ledger fee immediately (idempotent via tx idempotency check)
                log_ledger_entry($userId, $fee, 'debit', 'instant_settlement_fee', "Instant settlement fee {$feePct}% on {$tx['reference']}", (bool)$tx['is_test']);
            }
        } catch (Throwable $e) {}
        // Try immediate payout (best-effort)
        payhub_process_settlement_queue(5);
    } elseif ($mode === 'split') {
        $rules = json_decode($pref['split_rules'] ?? '[]', true);
        if (!is_array($rules) || empty($rules)) return;
        foreach ($rules as $idx=>$rule) {
            $share = (float)($rule['share_percent'] ?? 0);
            if ($share <= 0) continue;
            $splitAmt = round($amount * $share / 100, 2);
            $flat = (float)($rule['share_flat'] ?? 0);
            $splitAmt = max(0, $splitAmt + $flat);
            // Need vendor resolution
            $vendorId = (int)($rule['vendor_user_id'] ?? 0);
            $bankCode = $rule['bank_code'] ?? ''; $acct = $rule['account_number'] ?? '';
            try {
                $db->prepare("INSERT IGNORE INTO settlement_queue (transaction_id, user_id, amount, net_amount, mode, status, provider_ref) VALUES (?,?,?,?,?, 'queued', ?)")
                   ->execute([$tx['id'], $userId, $amount, $splitAmt, 'split_'.$idx, $vendorId ? "vendor:{$vendorId}" : "{$bankCode}:{$acct}"]);
            } catch (Throwable $e) {}
        }
        payhub_process_settlement_queue(10);
    }
}

function payhub_process_settlement_queue(int $limit=20): void {
    // Called by cron or inline — processes queued settlements via active provider
    $db = Database::connect();
    $rows = $db->query("SELECT sq.*, t.is_test, t.reference as tx_ref FROM settlement_queue sq JOIN transactions t ON t.id=sq.transaction_id WHERE sq.status='queued' ORDER BY sq.created_at ASC LIMIT ".(int)$limit)->fetchAll();
    foreach ($rows as $q) {
        $db->prepare("UPDATE settlement_queue SET status='processing' WHERE id=? AND status='queued'")->execute([$q['id']]);
        if ($db->query("SELECT ROW_COUNT()")->fetchColumn()==0) continue; // raced
        $net = (float)$q['net_amount'];
        $isTest = (bool)($q['is_test'] ?? 0);
        $reason = "Instant settlement for {$q['tx_ref']} — ".($q['mode']??'instant');
        // Resolve destination: vendor user -> their settlement bank, else external bank in provider_ref
        $dest = null;
        if (str_starts_with($q['provider_ref']??'', 'vendor:')) {
            $vid = (int)str_replace('vendor:','',$q['provider_ref']);
            $uStmt=$db->prepare("SELECT settlement_bank_code, settlement_account_number, settlement_account_name FROM users WHERE id=?");
            $uStmt->execute([$vid]); $dest=$uStmt->fetch();
            if (!$dest || empty($dest['settlement_account_number'])) {
                $db->prepare("UPDATE settlement_queue SET status='failed', provider_ref=? WHERE id=?")->execute(["no vendor bank for {$vid}",$q['id']]); continue;
            }
            $bankCode=$dest['settlement_bank_code']; $acct=$dest['settlement_account_number']; $name=$dest['settlement_account_name'];
        } else {
            [$bankCode,$acct]=explode(':',$q['provider_ref'].':'); $name='Split recipient';
            if ($acct==='') { $db->prepare("UPDATE settlement_queue SET status='failed', provider_ref='invalid split destination' WHERE id=?")->execute([$q['id']]); continue; }
        }
        $res = gateway_payout($q['user_id'], $net, $reason, ['bank_code'=>$bankCode,'account_number'=>$acct,'account_name'=>$name]);
        if (!empty($res['status'])) {
            $db->prepare("UPDATE settlement_queue SET status='success', provider_ref=?, settled_at=NOW() WHERE id=?")->execute([$res['data']['transfer_code']??$res['provider_ref']??$reason,$q['id']]);
        } else {
            $msg=(string)($res['message']??'provider failed');
            // 4xx = permanent fail, 5xx/0 = retry (reset to queued)
            $http=(int)($res['_http_code']??0);
            if ($http>=400 && $http<500) $db->prepare("UPDATE settlement_queue SET status='failed', provider_ref=? WHERE id=?")->execute([substr($msg,0,250),$q['id']]);
            else $db->prepare("UPDATE settlement_queue SET status='queued', provider_ref=? WHERE id=?")->execute([substr($msg,0,250),$q['id']]);
        }
    }
}
