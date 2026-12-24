<?php
/** Incident remediation: NGN mutation, receipt and replay key commit together.
 * No DDL here, no nested transaction and no provider calls while a row is locked.
 */
function bc_incident_wallet_failure($code) {
    error_log('[WALLET_MUTATION_REFUSED] '.$code);
    $messages = array(
        'already_refunded' => 'This transaction has already been refunded. Duplicate refunds are blocked.',
        'already_failed_or_refunded' => 'This transaction is already marked failed/refunded. Duplicate refunds are blocked.',
        'cannot_refund_non_debit' => 'Only debit/purchase transactions can be refunded.',
        'original_user_mismatch' => 'The referenced transaction belongs to a different recipient.',
        'refund_has_no_matching_debit' => 'Refund refused: no matching durable debit exists for this user/reference or the amount does not match the original debited amount.',
        'original_status_update_failed' => 'Unable to mark the original transaction as failed. No refund was credited.',
    );
    $GLOBALS['bc_charge_failure_reason'] = $messages[$code] ?? ('Unable to update wallet safely. Please contact support with code WALLET_'.strtoupper($code).'.');
    return 'failed';
}
function bc_incident_decimal($value) {
    if (is_bool($value) || !is_scalar($value) || !is_numeric($value) || !is_finite((float)$value) || (float)$value <= 0) return null;
    if (is_float($value)) $value = sprintf('%.8F', $value);
    $value = trim((string)$value);
    if (!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,8})?$/D', $value)) return null;
    $parts=explode('.',$value,2);
    $whole=ltrim($parts[0],'0'); if ($whole==='') $whole='0';
    $fraction=isset($parts[1])?rtrim($parts[1],'0'):'';
    return $whole.($fraction!==''?'.'.$fraction:'');
}
function bc_incident_refund_source($description) {
    $plain = strip_tags((string)$description);
    if (preg_match("/Ref:?\s*'([^']+)'/i", $plain, $m)) return $m[1];
    if (preg_match('/withdrawal\s+([A-Za-z0-9_-]+)$/i', $plain, $m)) return $m[1];
    return null;
}
function bc_incident_wallet_post($vendor, $username, $direction, $product, $label, $reference, $api_reference, $amount, $charged, $description, $mode, $website, $status, $is_vendor = false) {
    global $connection_server;
    $started=microtime(true);
    $GLOBALS['bc_charge_failure_reason']=null;
    $vid=(int)$vendor; $direction=strtolower((string)$direction);
    $amount=bc_incident_decimal($amount); $charged=bc_incident_decimal($charged);
    $username=strtolower(trim((string)$username)); $reference=trim((string)$reference);
    if (!$connection_server || $vid<=0 || (!$is_vendor && $username==='') || $amount===null || $charged===null || !in_array($direction,array('credit','debit'),true) || !in_array((int)$status,array(1,2,3),true) || $reference==='' || strlen($reference)>225) return bc_incident_wallet_failure('invalid_input');
    $table=$is_vendor?'sas_vendors':'sas_users'; $history=$is_vendor?'sas_vendor_transactions':'sas_transactions';
    // Fail closed on missing/nontransactional migrations. Never silently commit caller work.
    try {
        $q=mysqli_query($connection_server,"SELECT @@session.autocommit AS auto_commit");
        $tx=$q?mysqli_fetch_assoc($q):null;
        // MySQL has no MariaDB @@in_transaction. This next-transaction statement
        // refuses an active outer transaction without committing it (not SET SESSION).
        if (!$tx || (int)$tx['auto_commit']!==1 || mysqli_query($connection_server,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')!==true) {
            return bc_incident_wallet_failure('transaction_unavailable');
        }
    } catch(Throwable $e) { return bc_incident_wallet_failure('transaction_unavailable'); }
    $q=mysqli_query($connection_server,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('$table','$history','sas_wallet_mutation_events')");
    $engines=array(); while($q && ($r=mysqli_fetch_assoc($q))) $engines[$r['TABLE_NAME']]=strtoupper((string)$r['ENGINE']);
    foreach(array($table,$history,'sas_wallet_mutation_events') as $t) if (($engines[$t]??'')!=='INNODB') return bc_incident_wallet_failure('transactional_schema_required');
    if (!$is_vendor && $direction==='debit' && $label!=='Charge' && function_exists('bc_tx_failure_guard_check') && bc_tx_failure_guard_check($vid,$username,$label)!==true) return bc_incident_wallet_failure('service_security_hold');
    $refund=$direction==='credit' && strcasecmp(trim((string)$label),'Refund')===0;
    $original=$refund?bc_incident_refund_source($description):null;
    if ($refund && !$original) return 'failed';
    $is_admin_refund=$refund && $product==='admin_wallet' && $website==='ADMIN';
    $canonical=$refund?'refund:'.$original:($direction==='credit' && (string)$api_reference!==''?'provider:'.(string)$api_reference:'reference:'.$reference);
    $actor=$is_vendor?'vendor':'user:'.$username;
    $key=hash('sha256',json_encode(array($vid,$actor,$direction,$canonical)));
    $fingerprint=hash('sha256',json_encode(array($vid,$actor,$direction,(string)$charged,$refund?$original:$canonical)));
    $esc=function($v)use($connection_server){return mysqli_real_escape_string($connection_server,(string)$v);};
    $u=$esc($username);$ref=$esc($reference);$api=$esc($api_reference);$lab=$esc(strip_tags((string)$label));
    $where=$is_vendor?"id=$vid":"vendor_id=$vid AND username='$u'";
    $scope=$is_vendor?'':" AND username='$u'";
    if (!mysqli_begin_transaction($connection_server)) return bc_incident_wallet_failure('transaction_unavailable');
    try {
        $q=mysqli_query($connection_server,"SELECT balance,status,email FROM $table WHERE $where LIMIT 1 FOR UPDATE");
        $row=$q?mysqli_fetch_assoc($q):null;
        if (!$row || (int)$row['status']!==1) throw new RuntimeException('inactive_wallet');
        $before=(string)$row['balance'];
        $q=mysqli_query($connection_server,"SELECT payload_hash,reference FROM sas_wallet_mutation_events WHERE event_key='$key' LIMIT 1");
        if (!$q) throw new RuntimeException('event_lookup_failed');
        if ($old=mysqli_fetch_assoc($q)) {
            mysqli_rollback($connection_server);
            if ($is_admin_refund && (string)($old['reference'] ?? '')!==$reference) {
                return bc_incident_wallet_failure('already_refunded');
            }
            // A replayed debit MUST NOT authorize another provider delivery.
            return $direction==='credit' && hash_equals($old['payload_hash'],$fingerprint)?'success':'failed';
        }
        $orig_tx = null;
        if ($refund) {
            if ($is_admin_refund) {
                $orig_sql=$esc($original);
                $orig_like=$esc(addcslashes((string)$original, '%_\\'));
                $q_orig=mysqli_query($connection_server,"SELECT id,status,description,type_alternative,product_unique_id".(!$is_vendor?',username':'')." FROM $history WHERE vendor_id=$vid AND reference='$orig_sql' LIMIT 1 FOR UPDATE");
                if (!$q_orig) throw new RuntimeException('original_lookup_failed');
                $orig_tx=mysqli_fetch_assoc($q_orig);
                if ($orig_tx) {
                    if (!$is_vendor && strtolower(trim((string)($orig_tx['username'] ?? '')))!==$username) {
                        throw new RuntimeException('original_user_mismatch');
                    }
                    $orig_type_alt=strtolower(trim((string)($orig_tx['type_alternative'] ?? '')));
                    $orig_prod_uid=strtolower(trim((string)($orig_tx['product_unique_id'] ?? '')));
                    if (strpos($orig_type_alt,'refund')!==false || strpos($orig_type_alt,'credit')!==false || strpos($orig_type_alt,'wallet funding')!==false || in_array($orig_prod_uid,array('wallet_funding','manual_funding'),true)) {
                        throw new RuntimeException('cannot_refund_non_debit');
                    }
                    if ((int)$orig_tx['status']===3) {
                        throw new RuntimeException('already_failed_or_refunded');
                    }
                }
                $q_dup=mysqli_query($connection_server,"SELECT reference,description".(!$is_vendor?',api_reference':'')." FROM $history WHERE vendor_id=$vid$scope AND type_alternative='Refund' AND (".(!$is_vendor?"api_reference IN ('cancel_pending:$orig_sql','cancel_old_pending:$orig_sql') OR ":"")."description LIKE '%$orig_like%') LIMIT 10 FOR UPDATE");
                if ($q_dup) {
                    while ($dup_row=mysqli_fetch_assoc($q_dup)) {
                        $dup_api=(string)($dup_row['api_reference'] ?? '');
                        if ($dup_api==='cancel_pending:'.$original || $dup_api==='cancel_old_pending:'.$original || bc_incident_refund_source($dup_row['description'] ?? '')===$original) {
                            throw new RuntimeException('already_refunded');
                        }
                    }
                }
            }
            $debit_key=hash('sha256',json_encode(array($vid,$actor,'debit','reference:'.$original)));
            $q=mysqli_query($connection_server,"SELECT amount FROM sas_wallet_mutation_events WHERE event_key='$debit_key' LIMIT 1");
            $source=$q?mysqli_fetch_assoc($q):null;
            if (!$source || (float)$charged!==(float)$source['amount']) throw new RuntimeException('refund_has_no_matching_debit');
        }
        // Protect pre-upgrade receipts too. Legacy uncertain/refunded cases need reconciliation.
        $q=mysqli_query($connection_server,"SELECT reference FROM $history WHERE vendor_id=$vid$scope AND (reference='$ref'".(!$is_vendor && $api!==''?" OR (api_reference='$api' AND type_alternative='$lab' AND status=1)":'').") LIMIT 1");
        if (!$q || mysqli_num_rows($q)>0) throw new RuntimeException('historical_reference_requires_reconciliation');
        $delta=$direction==='debit'?'-':'+';
        $guard=$direction==='debit'?" AND balance >= $charged":'';
        if (!mysqli_query($connection_server,"UPDATE $table SET balance=balance$delta$charged WHERE $where$guard") || mysqli_affected_rows($connection_server)!==1) throw new RuntimeException('debit_or_credit_failed');
        $q=mysqli_query($connection_server,"SELECT balance FROM $table WHERE $where LIMIT 1");
        $fresh=$q?mysqli_fetch_assoc($q):null;
        if (!$fresh) throw new RuntimeException('balance_read_failed');
        $after=(string)$fresh['balance'];
        $fields="vendor_id,product_unique_id,type_alternative,reference,amount,discounted_amount,balance_before,balance_after,description,api_website,status";
        $values="$vid,'".$esc(strip_tags((string)$product))."','$lab','$ref','$amount','$charged','".$esc($before)."','".$esc($after)."','".$esc(strip_tags((string)$description))."','".$esc($website)."',".(int)$status;
        if (!$is_vendor) { $fields.=',username,api_reference,mode';$values.=",'$u','$api','".$esc($mode)."'"; }
        if (!mysqli_query($connection_server,"INSERT INTO $history ($fields) VALUES ($values)")) throw new RuntimeException('receipt_failed');
        if (!mysqli_query($connection_server,"INSERT INTO sas_wallet_mutation_events (event_key,payload_hash,vendor_id,actor,direction,reference,amount) VALUES ('$key','$fingerprint',$vid,'".$esc($actor)."','$direction','$ref','$charged')")) throw new RuntimeException('replay_claim_failed');
        if ($is_admin_refund && !empty($orig_tx['id'])) {
            $old_orig_desc=trim((string)($orig_tx['description'] ?? ''));
            $refund_tag='Marked Failed & Refunded by Admin (Refund Ref: '.$reference.')';
            $updated_orig_desc=$old_orig_desc!==''?($old_orig_desc.' | '.$refund_tag):$refund_tag;
            $updated_orig_desc_sql=$esc(strip_tags($updated_orig_desc));
            if (!mysqli_query($connection_server,"UPDATE $history SET status=3,description='$updated_orig_desc_sql' WHERE id=".(int)$orig_tx['id']." AND vendor_id=$vid$scope AND status IN (1,2) LIMIT 1") || mysqli_affected_rows($connection_server)!==1) {
                throw new RuntimeException('original_status_update_failed');
            }
        }
        if (!mysqli_commit($connection_server)) throw new RuntimeException('commit_failed');
    } catch(Throwable $e) {
        mysqli_rollback($connection_server);
        return bc_incident_wallet_failure(preg_match('/^[a-z_]+$/D',$e->getMessage()) ? $e->getMessage() : 'storage_error');
    }
    $committed_at=microtime(true);
    if (!$is_vendor) {
        if (function_exists('bc_invalidate_dashboard_stats_cache')) {
            bc_invalidate_dashboard_stats_cache($connection_server, (int)$vid, (string)$username);
        } else {
            @mysqli_query($connection_server,"DELETE FROM sas_dashboard_cache WHERE vendor_id=$vid AND cache_key IN ('admin_stats','admin_stats_v2')");
            @mysqli_query($connection_server,"DELETE FROM sas_dashboard_cache WHERE vendor_id=$vid AND LOWER(username)=LOWER('$u') AND cache_key IN ('user_stats','user_stats_v2')");
        }
    }
    // Notify only AFTER the wallet, replay claim and receipt have committed.
    try {
        if (function_exists('sendVendorEmail')) {
            $recipient=(string)($row['email'] ?? '');
            $notice_desc = (!$is_vendor && function_exists('bc_mask_provider_names')) ? bc_mask_provider_names((string)$description) : (string)$description;
            if (is_string($recipient) && filter_var($recipient,FILTER_VALIDATE_EMAIL)) {
                $prev_vid = $GLOBALS['vendor_id'] ?? null;
                if (empty($GLOBALS['vendor_id']) && $vid > 0) $GLOBALS['vendor_id'] = $vid;
                try {
                    if (!function_exists('bc_wallet_notice_email') && is_file(__DIR__ . '/email-design.php')) {
                        require_once __DIR__ . '/email-design.php';
                    }
                    $firstname = (!$is_vendor && !empty($GLOBALS['get_logged_user_details']['firstname']) && strcasecmp((string)($GLOBALS['get_logged_user_details']['username'] ?? ''), $username) === 0)
                        ? (string)$GLOBALS['get_logged_user_details']['firstname']
                        : '';
                    if (function_exists('bc_wallet_notice_email')) {
                        $notice = bc_wallet_notice_email(array(
                            'direction' => $direction,
                            'label' => $label,
                            'reference' => $reference,
                            'amount' => $amount,
                            'charged' => $charged,
                            'before' => $before,
                            'after' => $after,
                            'description' => $notice_desc,
                            'status' => $status,
                            'firstname' => $firstname,
                            'is_vendor' => $is_vendor,
                        ));
                        sendVendorEmail($recipient, $notice['subject'], $notice['body']);
                    } else {
                        $clean_desc = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($notice_desc), ENT_QUOTES, 'UTF-8')));
                        sendVendorEmail($recipient, 'Wallet transaction recorded', htmlspecialchars("Reference: $reference | $direction NGN " . number_format((float)$charged, 2) . " | Balance: NGN " . number_format((float)$after, 2) . " | $clean_desc", ENT_QUOTES, 'UTF-8'));
                    }
                } finally {
                    if ($prev_vid === null) unset($GLOBALS['vendor_id']);
                    else $GLOBALS['vendor_id'] = $prev_vid;
                }
            }
        }
    } catch(Throwable $ignored) { error_log('[WALLET_NOTICE] Delivery failed after committed transaction.'); }
    $finished=microtime(true);
    if ($finished-$started>=1) error_log('[WALLET_TIMING] '.json_encode(['mutation_ms'=>(int)round(1000*($committed_at-$started)),'notice_ms'=>(int)round(1000*($finished-$committed_at))]));
    return 'success';
}
