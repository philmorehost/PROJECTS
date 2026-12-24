<?php
/** PayHub dedicated-account deposits only. No checkout, payout or legacy settlement fallback. */
function bc_ph_deposits_enabled($db = null) {
    $env = getenv('BC_PAYHUB_DEPOSITS_ENABLED');
    if ($env !== false && trim((string)$env) !== '') {
        $norm = strtolower(trim((string)$env));
        if (in_array($norm, ['0', 'false', 'off', 'no'], true)) return false;
        if (in_array($norm, ['1', 'true', 'on', 'yes'], true)) return true;
        return false;
    }
    if ($db instanceof mysqli) {
        try {
            $q = @$db->query("SELECT option_value FROM sas_super_admin_options WHERE option_name='payhub_deposits_enabled' LIMIT 1");
            if ($q instanceof mysqli_result) {
                $row = $q->fetch_assoc();
                $q->free();
                if ($row && isset($row['option_value']) && trim((string)$row['option_value']) !== '') {
                    $opt = strtolower(trim((string)$row['option_value']));
                    if (in_array($opt, ['0', 'false', 'off', 'no'], true)) return false;
                }
            }
        } catch (Throwable $e) {
            // Optional table in minimal fixtures; default enabled when unset.
        }
    }
    return true;
}
function bc_ph_ensure_deposit_schema($db) {
    if (!($db instanceof mysqli)) return;
    try {
        $acRes = @$db->query('SELECT @@session.autocommit AS ac');
        if ($acRes instanceof mysqli_result) {
            $acRow = $acRes->fetch_assoc();
            $acRes->free();
            if ((int)($acRow['ac'] ?? 1) !== 1) return;
        }
        @$db->query("CREATE TABLE IF NOT EXISTS sas_payhub_deposits (
            provider_reference VARCHAR(128) NOT NULL,
            fingerprint CHAR(64) NOT NULL,
            vendor_id INT UNSIGNED NOT NULL,
            target VARCHAR(16) NOT NULL,
            username VARCHAR(225) NOT NULL DEFAULT '',
            account_number CHAR(10) NOT NULL,
            gross_minor BIGINT UNSIGNED NOT NULL,
            fee_minor BIGINT UNSIGNED NOT NULL,
            net_minor BIGINT UNSIGNED NOT NULL,
            local_reference VARCHAR(160) NOT NULL,
            state VARCHAR(24) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            credited_at TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (provider_reference),
            UNIQUE KEY uq_payhub_local_reference (local_reference),
            KEY idx_payhub_owner (vendor_id, target, username),
            KEY idx_payhub_account (account_number)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        @$db->query("CREATE TABLE IF NOT EXISTS sas_wallet_mutation_events (
            event_key CHAR(64) NOT NULL PRIMARY KEY,
            payload_hash CHAR(64) NOT NULL,
            vendor_id INT UNSIGNED NOT NULL,
            actor VARCHAR(240) NOT NULL,
            direction VARCHAR(10) NOT NULL,
            reference VARCHAR(225) NOT NULL,
            amount DECIMAL(30,8) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX wallet_event_lookup(vendor_id, reference)
        ) ENGINE=InnoDB");
        @$db->query("CREATE TABLE IF NOT EXISTS sas_super_admin_options (
            option_name VARCHAR(225) NOT NULL,
            option_value LONGTEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $colRes = @$db->query("SHOW COLUMNS FROM `sas_transactions` LIKE 'api_reference'");
        if ($colRes instanceof mysqli_result) {
            $hasCol = $colRes->num_rows > 0;
            $colRes->free();
            if (!$hasCol) {
                @$db->query("ALTER TABLE `sas_transactions` ADD COLUMN api_reference VARCHAR(225) AFTER reference");
            }
        }
        $tables = ['sas_payhub_deposits','sas_users','sas_vendors','sas_user_banks','sas_vendor_banks','sas_transactions','sas_vendor_transactions','sas_wallet_mutation_events','sas_payment_gateways','sas_super_admin_payment_gateways'];
        $names = "'" . implode("','", $tables) . "'";
        $engRes = @$db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($names)");
        if ($engRes instanceof mysqli_result) {
            $nonInnodb = [];
            while ($r = $engRes->fetch_assoc()) {
                if (strtoupper((string)($r['ENGINE'] ?? '')) !== 'INNODB') {
                    $nonInnodb[] = (string)$r['TABLE_NAME'];
                }
            }
            $engRes->free();
            if ($nonInnodb) {
                $origMode = null;
                $mRes = @$db->query('SELECT @@SESSION.sql_mode AS m');
                if ($mRes instanceof mysqli_result) {
                    $mRow = $mRes->fetch_assoc();
                    $mRes->free();
                    $origMode = $mRow['m'] ?? null;
                }
                foreach ($nonInnodb as $tbl) {
                    if (!@$db->query("ALTER TABLE `$tbl` ENGINE=InnoDB")) {
                        if ($origMode !== null) @$db->query("SET SESSION sql_mode=''");
                        @$db->query("ALTER TABLE `$tbl` ENGINE=InnoDB");
                        if ($origMode !== null) @$db->query("SET SESSION sql_mode='" . $db->real_escape_string((string)$origMode) . "'");
                    }
                }
            }
        }
        foreach (['sas_user_banks', 'sas_vendor_banks'] as $bTbl) {
            $cols = [];
            $cRes = @$db->query("SHOW COLUMNS FROM `$bTbl`");
            if ($cRes instanceof mysqli_result) {
                while ($cRow = $cRes->fetch_assoc()) {
                    $cols[strtolower((string)($cRow['Field'] ?? ''))] = true;
                }
                $cRes->free();
            }
            $conds = [];
            if (!empty($cols['bank_code'])) $conds[] = "LOWER(TRIM(COALESCE(bank_code,'')))='payhub'";
            if (!empty($cols['account_name'])) $conds[] = "UPPER(TRIM(COALESCE(account_name,''))) LIKE 'PAYHUB/%'";
            if (!empty($cols['bank_name'])) $conds[] = "UPPER(COALESCE(bank_name,'')) LIKE '%PAYHUB%'";
            if (!empty($cols['reference'])) {
                $conds[] = "UPPER(TRIM(COALESCE(reference,''))) LIKE 'PH\\_%'";
                $conds[] = "UPPER(COALESCE(reference,'')) LIKE '%PAYHUB%'";
            }
            if ($conds && !empty($cols['gateway_name'])) {
                @$db->query("UPDATE `$bTbl` SET gateway_name='payhub' WHERE (" . implode(' OR ', $conds) . ") AND LOWER(TRIM(COALESCE(gateway_name,''))) NOT IN ('payhub')");
            }
            if (!empty($cols['status']) && !empty($cols['gateway_name'])) {
                @$db->query("UPDATE `$bTbl` SET status=1 WHERE status IS NULL AND LOWER(TRIM(COALESCE(gateway_name,'')))='payhub'");
            }
        }
    } catch (Throwable $e) {
        // Non-fatal preflight; bc_ph_storage_ready() still enforces strict InnoDB invariants.
    }
}
function bc_ph_query($db, $sql, $args = []) {
    $s = $db->prepare($sql);
    if (!$s) throw new RuntimeException('storage_unavailable');
    try {
        if ($args) { $types = str_repeat('s', count($args)); $s->bind_param($types, ...$args); }
        if (!$s->execute()) throw new RuntimeException('storage_unavailable');
        return $s->get_result();
    } finally { $s->close(); }
}
function bc_ph_minor($v, $zero = false) {
    if (is_int($v)) $v = (string)$v;
    if (!is_string($v) || !preg_match('/\A(?:0|[1-9][0-9]{0,11})\z/D', $v)) return null;
    $n = (int)$v;
    return $n > 0 || ($zero && $n === 0) ? $n : null;
}
function bc_ph_decimal($n) { return intdiv($n, 100).'.'.str_pad((string)($n % 100), 2, '0', STR_PAD_LEFT); }
function bc_ph_parse($raw) {
    if (!is_string($raw) || strlen($raw) > 131072) throw new RuntimeException('invalid_event');
    $e = json_decode($raw, true, 32);
    $d = is_array($e) ? ($e['data'] ?? null) : null;
    if (($e['event'] ?? '') !== 'charge.success' || !is_array($d) || !is_string($d['reference'] ?? null) || !preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/D', $d['reference'])) throw new RuntimeException('invalid_event');
    // Only a routing hint until signature and independent verification succeed.
    $account = $d['receiving_account_number']
        ?? ($d['dedicated_account']['account_number']
        ?? ($d['dedicated_combined_account']['account_number']
        ?? ($d['authorization']['receiver_bank_account_number']
        ?? ($d['virtual_account']['account_number']
        ?? ($d['customer']['dedicated_account']['account_number']
        ?? ($d['metadata']['receiver_account_number'] ?? ''))))));
    if (!is_string($account) || !preg_match('/\A[0-9]{10}\z/D', $account)) throw new RuntimeException('account_evidence_missing');
    return ['reference'=>$d['reference'], 'account'=>$account];
}
function bc_ph_binding($db, $account, $lock = false) {
    $suffix = $lock ? ' FOR UPDATE' : '';
    $active = [];
    foreach (['user'=>'sas_user_banks','vendor'=>'sas_vendor_banks'] as $target=>$table) {
        $q = bc_ph_query($db, "SELECT * FROM $table WHERE account_number=? AND LOWER(TRIM(gateway_name))='payhub' LIMIT 10".$suffix, [$account]);
        while ($r = $q->fetch_assoc()) {
            if ($r['status'] !== null && (int)$r['status'] !== 1) continue;
            if ($r['status'] === null) $r['status'] = 1;
            $r['target'] = $target;
            $ownerKey = $target . '|' . (int)($r['vendor_id'] ?? 0) . '|' . strtolower(trim((string)($r['username'] ?? '')));
            if (!isset($active[$ownerKey])) {
                $active[$ownerKey] = $r;
            }
        }
    }
    $found = array_values($active);
    if (count($found) !== 1 || (int)$found[0]['status'] !== 1 || (int)$found[0]['vendor_id'] <= 0) throw new RuntimeException('account_binding_requires_review');
    $r = $found[0];
    if ($r['target'] === 'user' && (!is_string($r['username'] ?? null) || trim($r['username']) === '')) throw new RuntimeException('account_binding_requires_review');
    return $r;
}
function bc_ph_keys($db, $b, $lock = false) {
    if ($b['target'] === 'vendor') {
        $sql = "SELECT secret_key,status FROM sas_super_admin_payment_gateways WHERE LOWER(TRIM(gateway_name))='payhub'"; $args=[];
    } else {
        $sql = "SELECT secret_key,status FROM sas_payment_gateways WHERE vendor_id=? AND LOWER(TRIM(gateway_name))='payhub'"; $args=[(string)$b['vendor_id']];
    }
    $q = bc_ph_query($db, $sql.' LIMIT 10'.($lock ? ' FOR UPDATE' : ''), $args);
    $rows = $q->fetch_all(MYSQLI_ASSOC);
    $validKeys = [];
    foreach ($rows as $row) {
        if ((int)($row['status'] ?? 0) !== 1 || !is_string($row['secret_key'] ?? null)) continue;
        $cand = trim($row['secret_key']);
        if (stripos($cand, 'Bearer ') === 0) $cand = trim(substr($cand, 7));
        if ($cand === '') continue;
        if (!preg_match('/\Ask_live_[A-Za-z0-9_-]{8,200}\z/D', $cand)) throw new RuntimeException('merchant_configuration_requires_review');
        $validKeys[$cand] = true;
    }
    $distinct = array_keys($validKeys);
    if (count($distinct) !== 1) throw new RuntimeException('merchant_configuration_requires_review');
    return $distinct[0];
}
function bc_ph_hmac_secrets($db, $b, $primarySecret) {
    $secrets = [$primarySecret => true];
    $table = ($b['target'] === 'vendor') ? 'sas_super_admin_payment_gateways' : 'sas_payment_gateways';
    try {
        $colRes = @$db->query("SHOW COLUMNS FROM `$table`");
        if ($colRes instanceof mysqli_result) {
            $cols = [];
            while ($cRow = $colRes->fetch_assoc()) {
                $cols[strtolower((string)($cRow['Field'] ?? ''))] = true;
            }
            $colRes->free();
            $extraCols = array_values(array_filter(['webhook_secret', 'encrypt_key'], static fn($c) => !empty($cols[$c])));
            if ($extraCols) {
                $sel = implode(',', $extraCols);
                if ($b['target'] === 'vendor') {
                    $q = bc_ph_query($db, "SELECT $sel,status FROM $table WHERE LOWER(TRIM(gateway_name))='payhub' LIMIT 10", []);
                } else {
                    $q = bc_ph_query($db, "SELECT $sel,status FROM $table WHERE vendor_id=? AND LOWER(TRIM(gateway_name))='payhub' LIMIT 10", [(string)$b['vendor_id']]);
                }
                foreach ($q->fetch_all(MYSQLI_ASSOC) as $row) {
                    if ((int)($row['status'] ?? 0) !== 1) continue;
                    foreach ($extraCols as $col) {
                        $cand = trim((string)($row[$col] ?? ''));
                        if ($cand !== '') $secrets[$cand] = true;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Minimal schemas without webhook_secret/encrypt_key fall back to $primarySecret.
    }
    return array_keys($secrets);
}
function bc_ph_verified($v, $hint) {
    $d = is_array($v) ? ($v['data'] ?? null) : null;
    if (($v['status'] ?? null) !== true || ($v['paid'] ?? null) !== true || !is_array($d) || ($d['status'] ?? '') !== 'success' || ($d['paid'] ?? null) !== true || ($d['domain'] ?? '') !== 'live' || ($d['currency'] ?? '') !== 'NGN' || ($d['reference'] ?? null) !== $hint['reference'] || ($d['receiving_account_number'] ?? null) !== $hint['account'] || ($d['deposit_evidence_version'] ?? null) !== 1) throw new RuntimeException('payment_evidence_requires_review');
    $gross = bc_ph_minor($d['gateway_amount'] ?? null);
    $fee = bc_ph_minor($d['fee_amount'] ?? null, true);
    $net = bc_ph_minor($d['settled_amount'] ?? null);
    if ($gross === null || $fee === null || $net === null || $net + $fee !== $gross) throw new RuntimeException('payment_amount_requires_review');
    // Provider amounts are explicitly KOBO. No float/naira heuristics or metadata beneficiaries.
    return $hint + ['gross'=>$gross, 'fee'=>$fee, 'net'=>$net];
}
function bc_ph_fetch($base, $secret, $reference) {
    // The audited PayHub host only. Do not send merchant credentials to arbitrary config URLs.
    if (!is_string($base) || !preg_match('~\Ahttps://(?:merchant\.|www\.)?payhub\.com\.ng/?\z~D', $base)) throw new RuntimeException('provider_endpoint_requires_review');
    $baseTrim = rtrim($base, '/');
    $encRef = rawurlencode($reference);
    $urls = [
        $baseTrim . '/api/transaction/verify/' . $encRef,
        $baseTrim . '/api/transaction/verify?reference=' . $encRef,
        $baseTrim . '/api/transaction/verify.php?reference=' . $encRef,
    ];
    foreach ($urls as $url) {
        $ch = curl_init($url);
        if (!$ch) continue;
        $body = '';
        $ok = false;
        $httpCode = 0;
        try {
            curl_setopt_array($ch, [CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$secret,'Accept: application/json','User-Agent: PayHub-VTU-DepositVerifier/1.0'], CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>15, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_WRITEFUNCTION=>function($c,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>131072)return 0;$body.=$chunk;return strlen($chunk);}]);
            $ok = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        } finally { curl_close($ch); }
        if ($ok !== false && $httpCode === 200) {
            $v = json_decode($body, true, 32);
            if (is_array($v)) return $v;
        }
    }
    throw new RuntimeException('verification_unavailable');
}
function bc_ph_storage_ready($db) {
    $tables=['sas_payhub_deposits','sas_users','sas_vendors','sas_user_banks','sas_vendor_banks','sas_transactions','sas_vendor_transactions','sas_wallet_mutation_events','sas_payment_gateways','sas_super_admin_payment_gateways'];
    $names="'".implode("','",$tables)."'";
    $q=bc_ph_query($db,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($names)");
    $engines=[];while($r=$q->fetch_assoc())$engines[$r['TABLE_NAME']]=strtoupper($r['ENGINE']);
    foreach($tables as $t)if(($engines[$t]??'')!=='INNODB')throw new RuntimeException('transactional_schema_required');
    $q=bc_ph_query($db,"SHOW INDEX FROM sas_payhub_deposits WHERE Key_name='PRIMARY'");
    $primary=$q->fetch_all(MYSQLI_ASSOC);
    if(count($primary)!==1 || $primary[0]['Column_name']!=='provider_reference' || (int)$primary[0]['Non_unique']!==0)throw new RuntimeException('transactional_schema_required');
}
function bc_ph_schema($db) {
    bc_ph_storage_ready($db);
    $q=bc_ph_query($db,'SELECT @@session.autocommit AS ac');
    if((int)$q->fetch_assoc()['ac']!==1)throw new RuntimeException('transaction_unavailable');
    // Fails if caller already has a transaction; never commits caller-owned work.
    bc_ph_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
}
function bc_ph_binding_hash($b) {
    return hash('sha256',json_encode([$b['target'],(string)$b['id'],(string)$b['vendor_id'],(string)($b['username']??''),$b['account_number'],(string)$b['status']]));
}
function bc_ph_settle($db, $b, $secret, $p) {
    bc_ph_schema($db);
    $vid=(int)$b['vendor_id'];$vendor=$b['target']==='vendor';$u=$vendor?'':(string)$b['username'];
    $reference='PH_'.hash('sha256',$p['reference']);
    $fingerprint=hash('sha256',json_encode([$p,bc_ph_binding_hash($b),hash('sha256',$secret)]));
    if(!$db->begin_transaction())throw new RuntimeException('transaction_unavailable');
    try {
        // Global provider reference claim serializes deliveries across routes/tenants/beneficiaries.
        bc_ph_query($db,'INSERT INTO sas_payhub_deposits (provider_reference,fingerprint,vendor_id,target,username,account_number,gross_minor,fee_minor,net_minor,local_reference,state) VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE provider_reference=provider_reference',[$p['reference'],$fingerprint,(string)$vid,$b['target'],$u,$p['account'],(string)$p['gross'],(string)$p['fee'],(string)$p['net'],$reference,'processing']);
        $q=bc_ph_query($db,'SELECT fingerprint,state,local_reference FROM sas_payhub_deposits WHERE provider_reference=? FOR UPDATE',[$p['reference']]);$claim=$q->fetch_assoc();
        if(!$claim || !hash_equals($claim['fingerprint'],$fingerprint))throw new RuntimeException('payment_claim_conflict');
        $fresh=bc_ph_binding($db,$p['account'],true);
        if(!hash_equals(bc_ph_binding_hash($b),bc_ph_binding_hash($fresh)) || !hash_equals($secret,bc_ph_keys($db,$fresh,true)))throw new RuntimeException('binding_changed');
        $q=bc_ph_query($db,'SELECT id,status,is_blocked FROM sas_vendors WHERE id=? FOR UPDATE',[(string)$vid]);$tenant=$q->fetch_assoc();
        if(!$tenant || (int)$tenant['status']!==1 || !empty($tenant['is_blocked']))throw new RuntimeException('wallet_restricted');
        $table=$vendor?'sas_vendors':'sas_users';$history=$vendor?'sas_vendor_transactions':'sas_transactions';
        $args=$vendor?[(string)$vid]:[(string)$vid,$u];
        $where=$vendor?'id=?':'vendor_id=? AND username=?';
        $q=bc_ph_query($db,"SELECT id,balance,status,is_blocked FROM $table WHERE $where LIMIT 2 FOR UPDATE",$args);$wallets=$q->fetch_all(MYSQLI_ASSOC);
        if(count($wallets)!==1 || (int)$wallets[0]['status']!==1 || !empty($wallets[0]['is_blocked']))throw new RuntimeException('wallet_restricted');
        $wallet=$wallets[0];
        if($claim['state']==='credited'){$db->rollback();return ['status'=>'success','code'=>'ALREADY_CREDITED','reference'=>$claim['local_reference']];}
        // Legacy receipts/events cannot silently be credited again. No auto backfill of old references.
        $q=bc_ph_query($db,'SELECT reference FROM sas_transactions WHERE api_reference=? OR reference=? OR reference=? LIMIT 1',[$p['reference'],$p['reference'],$reference]);
        if($q->fetch_assoc())throw new RuntimeException('historical_payment_requires_reconciliation');
        $q=bc_ph_query($db,'SELECT reference FROM sas_vendor_transactions WHERE reference=? OR reference=? LIMIT 1',[$p['reference'],$reference]);
        if($q->fetch_assoc())throw new RuntimeException('historical_payment_requires_reconciliation');
        $actor=$vendor?'vendor':'user:'.strtolower($u);$canonical='provider:'.$p['reference'];
        $event=hash('sha256',json_encode([$vid,$actor,'credit',$canonical]));
        $q=bc_ph_query($db,'SELECT event_key FROM sas_wallet_mutation_events WHERE event_key=? LIMIT 1',[$event]);
        if($q->fetch_assoc())throw new RuntimeException('historical_payment_requires_reconciliation');
        $amount=bc_ph_decimal($p['net']);$gross=bc_ph_decimal($p['gross']);
        bc_ph_query($db,"UPDATE $table SET balance=balance+? WHERE id=?",[$amount,(string)$wallet['id']]);
        $q=bc_ph_query($db,"SELECT balance FROM $table WHERE id=?",[(string)$wallet['id']]);$after=$q->fetch_assoc()['balance'];
        $fields='vendor_id,product_unique_id,type_alternative,reference,amount,discounted_amount,balance_before,balance_after,description,api_website,status';
        $values=[(string)$vid,'wallet_funding','Wallet Funding',$reference,$gross,$amount,(string)$wallet['balance'],(string)$after,'Verified PayHub virtual-account deposit; provider fees deducted','PAYHUB','1'];
        if(!$vendor){$fields.=',username,api_reference,mode';$values=array_merge($values,[$u,$p['reference'],'WEBHOOK']);}
        bc_ph_query($db,"INSERT INTO $history ($fields) VALUES (".implode(',',array_fill(0,count($values),'?')).')',$values);
        $eventHash=hash('sha256',json_encode([$vid,$actor,'credit',rtrim(rtrim($amount,'0'),'.'),$canonical]));
        bc_ph_query($db,'INSERT INTO sas_wallet_mutation_events (event_key,payload_hash,vendor_id,actor,direction,reference,amount) VALUES (?,?,?,?,?,?,?)',[$event,$eventHash,(string)$vid,$actor,'credit',$reference,$amount]);
        bc_ph_query($db,"UPDATE sas_payhub_deposits SET state='credited',credited_at=CURRENT_TIMESTAMP WHERE provider_reference=?",[$p['reference']]);
        if(!$db->commit())throw new RuntimeException('commit_uncertain');
        if (!$vendor) {
            if (function_exists('bc_invalidate_dashboard_stats_cache')) {
                bc_invalidate_dashboard_stats_cache($db, (int)$vid, (string)$u);
            } else {
                $u_cache_esc = mysqli_real_escape_string($db, (string)$u);
                @mysqli_query($db, "DELETE FROM sas_dashboard_cache WHERE vendor_id=".(int)$vid." AND cache_key IN ('admin_stats','admin_stats_v2')");
                @mysqli_query($db, "DELETE FROM sas_dashboard_cache WHERE vendor_id=".(int)$vid." AND LOWER(username)=LOWER('$u_cache_esc') AND cache_key IN ('user_stats','user_stats_v2')");
            }
        }
        return ['status'=>'success','code'=>'CREDITED','reference'=>$reference];
    } catch(Throwable $e) { $db->rollback();throw $e; }
}
function bc_ph_receive($db, $raw, $signature, $route, $verify = null) {
    $hint=bc_ph_parse($raw);$b=bc_ph_binding($db,$hint['account']);
    if($b['target']!==$route)throw new RuntimeException('wrong_receiver');
    $secret=bc_ph_keys($db,$b);
    if(!is_string($signature) || !preg_match('/\A[a-f0-9]{64}\z/D',$signature))throw new RuntimeException('invalid_signature');
    $sigMatched = false;
    foreach (bc_ph_hmac_secrets($db, $b, $secret) as $candSecret) {
        if (hash_equals(hash_hmac('sha256', $raw, $candSecret), $signature)) {
            $sigMatched = true;
            break;
        }
    }
    if(!$sigMatched)throw new RuntimeException('invalid_signature');
    if($verify===null){
        $q=bc_ph_query($db,"SELECT option_value FROM sas_super_admin_options WHERE option_name='payhub_base_url' LIMIT 2");$options=$q->fetch_all(MYSQLI_ASSOC);
        if(count($options)>1)throw new RuntimeException('provider_endpoint_requires_review');
        $rawBase=$options[0]['option_value']??null;
        $base=($rawBase===null || (is_string($rawBase) && trim($rawBase)==='')) ? 'https://merchant.payhub.com.ng/' : $rawBase;
        $verified=bc_ph_fetch($base,$secret,$hint['reference']);
    } else $verified=$verify($secret,$hint['reference']);
    return bc_ph_settle($db,$b,$secret,bc_ph_verified($verified,$hint));
}
