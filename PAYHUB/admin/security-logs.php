<?php
/**
 * Admin Security Monitor, Automated IP/Device/Pool Firewall, Persistent IP Whitelist & Gated Unblock Center.
 * All unblock, whitelist, and manual-block operations strictly require Admin Security PIN + Google Authenticator / Email OTP step-up.
 */
require_once '../includes/functions.php';

if (!isLoggedIn() || !isAdmin()) {
    redirect('../login.php');
}

$user = getAuthUser(true);
$db = Database::connect();
payhub_ensure_firewall_tables();
ensure_security_guard_table();

$pageTitle = 'Security Monitor & Firewall - Admin Hub';
$success_msg = '';
$error_msg = '';
$currentAdminIp = getClientIp();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = 'Invalid security token. Reload and try again.';
    } else {
        $stepPin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
        $stepCode = trim((string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? ($_POST['auth_code'] ?? ''))));
        $stepCheck = verify_admin_stepup($user, $stepPin, $stepCode, false);

        if (!$stepCheck['ok']) {
            $error_msg = $stepCheck['error'];
        } else {
            $action = (string)($_POST['action'] ?? '');

            if ($action === 'unblock_firewall_entry' || $action === 'unblock_and_whitelist_entry') {
                $blockId = (int)($_POST['block_id'] ?? 0);
                $stmt = $db->prepare("SELECT * FROM security_blocks WHERE id = ? LIMIT 1");
                $stmt->execute([$blockId]);
                $blockRow = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$blockRow) {
                    $error_msg = 'Firewall block record not found.';
                } else {
                    $now = date('Y-m-d H:i:s');
                    $bType = (string)$blockRow['block_type'];
                    $bTarget = (string)$blockRow['target_value'];

                    $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE id = ?")
                       ->execute([(int)$user['id'], $now, $now, $blockId]);

                    payhub_unblock_target_and_correlations($bType, $bTarget, (int)$user['id']);

                    $whitelistedTargets = [];
                    if ($action === 'unblock_and_whitelist_entry') {
                        if (in_array($bType, ['ip', 'cidr'], true)) {
                            $wlRes = payhub_whitelist_ip($bTarget, 'Unblocked & whitelisted from Firewall Monitor', (int)$user['id']);
                            if (!empty($wlRes['ok']) && !empty($wlRes['value'])) {
                                $whitelistedTargets[] = $wlRes['value'];
                            }
                        } elseif ($bType === 'device') {
                            $sIps = json_decode((string)($blockRow['sample_ips'] ?? '[]'), true);
                            if (is_array($sIps)) {
                                foreach ($sIps as $sIp) {
                                    if (is_string($sIp) && $sIp !== '') {
                                        $wlRes = payhub_whitelist_ip($sIp, 'Unblocked & whitelisted device IP from Firewall Monitor', (int)$user['id']);
                                        if (!empty($wlRes['ok']) && !empty($wlRes['value'])) {
                                            $whitelistedTargets[] = $wlRes['value'];
                                        }
                                    }
                                }
                            }
                        }
                    }

                    if (!empty($whitelistedTargets)) {
                        $wlListStr = implode(', ', array_unique($whitelistedTargets));
                        log_security_event(
                            'security_ip_whitelisted',
                            "Admin unblocked {$bType} '{$bTarget}' (Block #{$blockId}) and persistently whitelisted [{$wlListStr}] via PIN + 2FA step-up.",
                            'info',
                            (int)$user['id']
                        );
                        $success_msg = strtoupper($bType) . " '{$bTarget}' (and correlated device blocks) unblocked and [{$wlListStr}] added to Persistent Trusted Whitelist.";
                    } else {
                        log_security_event(
                            'admin_firewall_unblocked',
                            "Admin unblocked {$bType} '{$bTarget}' and correlated device rules (Block #{$blockId}) via PIN + 2FA step-up.",
                            'info',
                            (int)$user['id']
                        );
                        $success_msg = strtoupper($bType) . " target '{$bTarget}' and any correlated device blocks have been unblocked.";
                    }
                }
            } elseif ($action === 'add_ip_whitelist') {
                $targetInput = trim((string)($_POST['whitelist_target'] ?? ''));
                $labelInput = sanitize($_POST['whitelist_label'] ?? 'Trusted Admin / Office IP');
                $wlRes = payhub_whitelist_ip($targetInput, $labelInput, (int)$user['id']);
                if (empty($wlRes['ok'])) {
                    $error_msg = (string)($wlRes['message'] ?? 'Invalid IP or CIDR target.');
                } else {
                    log_security_event(
                        'security_ip_whitelisted',
                        "Admin whitelisted {$wlRes['type']} '{$wlRes['value']}' ({$labelInput}) via PIN + 2FA step-up.",
                        'info',
                        (int)$user['id']
                    );
                    $success_msg = (string)$wlRes['message'];
                }
            } elseif ($action === 'remove_ip_whitelist') {
                $wlId = (int)($_POST['whitelist_id'] ?? 0);
                $removed = payhub_remove_ip_whitelist($wlId, (int)$user['id']);
                if (!$removed) {
                    $error_msg = 'Whitelist entry not found.';
                } else {
                    log_security_event(
                        'security_ip_whitelist_removed',
                        "Admin removed {$removed['target_type']} '{$removed['target_value']}' from Trusted IP Whitelist.",
                        'info',
                        (int)$user['id']
                    );
                    $success_msg = strtoupper((string)$removed['target_type']) . " '{$removed['target_value']}' removed from Trusted IP Whitelist.";
                }
            } elseif ($action === 'unblock_user') {
                $targetUserId = (int)($_POST['target_user_id'] ?? 0);
                $uStmt = $db->prepare("SELECT id, email, business_name, role FROM users WHERE id = ? LIMIT 1");
                $uStmt->execute([$targetUserId]);
                $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC);

                if (!$targetUser) {
                    $error_msg = 'User account not found.';
                } else {
                    $now = date('Y-m-d H:i:s');
                    $db->prepare("UPDATE users SET is_suspended = 0 WHERE id = ?")->execute([$targetUserId]);
                    $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ? WHERE block_type = 'user' AND target_value = ? AND is_active = 1")
                       ->execute([(int)$user['id'], $now, (string)$targetUserId]);
                    $db->prepare("DELETE FROM security_device_sightings WHERE user_id = ?")->execute([$targetUserId]);
                    security_rate_limit_clear('login_fail_email', strtolower((string)$targetUser['email']));
                    clear_payout_approval_failures(strtolower((string)$targetUser['email']));

                    log_security_event(
                        'admin_user_unblocked',
                        "Admin unblocked & unsuspended user #{$targetUserId} ({$targetUser['email']}) via PIN + 2FA step-up.",
                        'info',
                        (int)$user['id']
                    );
                    $success_msg = "User account {$targetUser['email']} has been unblocked and reactivated.";
                }
            } elseif ($action === 'manual_block') {
                $blockType = (string)($_POST['block_type'] ?? 'ip');
                $targetVal = trim((string)($_POST['target_value'] ?? ''));
                $reason = sanitize($_POST['reason'] ?? 'Manual administrator firewall block');

                if (!in_array($blockType, ['ip', 'cidr', 'device'], true)) {
                    $error_msg = 'Invalid block type.';
                } elseif ($blockType === 'ip' && !filter_var($targetVal, FILTER_VALIDATE_IP)) {
                    $error_msg = 'Enter a valid IPv4 or IPv6 address.';
                } elseif ($blockType === 'cidr' && (strpos($targetVal, '/') === false || !filter_var(explode('/', $targetVal, 2)[0], FILTER_VALIDATE_IP))) {
                    $error_msg = 'Enter a valid CIDR subnet pool (e.g. 203.0.113.0/24).';
                } elseif ($targetVal === '' || in_array($targetVal, ['127.0.0.1', '::1'], true)) {
                    $error_msg = 'Cannot block empty or loopback address.';
                } else {
                    if ($blockType === 'ip' || $blockType === 'cidr') {
                        $normBlk = payhub_normalize_whitelist_target($targetVal);
                        if ($normBlk) {
                            $db->prepare("UPDATE security_ip_whitelist SET is_active = 0, revoked_reason = ?, revoked_at = ? WHERE is_active = 1 AND target_type = ? AND target_value = ?")
                               ->execute(['Overridden by manual Admin block', date('Y-m-d H:i:s'), $normBlk['type'], $normBlk['value']]);
                        }
                    }
                    payhub_create_security_block($blockType, $targetVal, $reason !== '' ? $reason : 'Manual admin firewall block', 200, null, [$targetVal], null);
                    log_security_event('admin_manual_firewall_block', "Admin manually blocked {$blockType} '{$targetVal}': {$reason}", 'warning', (int)$user['id']);
                    $success_msg = strtoupper($blockType) . " '{$targetVal}' added to active firewall blocks.";
                }
            } elseif ($action === 'block_registration_domain') {
                $rawDom = trim((string)($_POST['domain_input'] ?? ''));
                $domReason = sanitize($_POST['domain_reason'] ?? 'Restricted by administrator');
                $parts = array_values(array_filter(preg_split('/[\s,;]+/', $rawDom) ?: []));
                if (empty($parts)) {
                    $error_msg = 'Enter one or more domain names to block from registration.';
                } else {
                    $added = [];
                    $errs = [];
                    foreach ($parts as $p) {
                        $res = payhub_block_registration_domain($p, $domReason, (int)$user['id'], 'manual', true);
                        if ($res['ok'] && !empty($res['domain'])) {
                            $added[] = $res['domain'];
                        } else {
                            $errs[] = $res['message'];
                        }
                    }
                    $added = array_values(array_unique($added));
                    if (!empty($added)) {
                        log_security_event('domain_registration_blocked', 'Admin blocked registration domain(s): ' . implode(', ', $added), 'warning', (int)$user['id']);
                        $success_msg = 'Blocked registration domain(s): @' . implode(', @', $added);
                    }
                    if (!empty($errs)) {
                        $error_msg = implode(' ', array_values(array_unique($errs)));
                    }
                }
            } elseif ($action === 'unblock_registration_domain') {
                $domId = (int)($_POST['domain_id'] ?? 0);
                $removed = $domId > 0 ? payhub_unblock_registration_domain($domId, (int)$user['id']) : null;
                if (!$removed) {
                    $error_msg = 'Blocked domain record not found.';
                } else {
                    log_security_event('domain_registration_unblocked', "Admin unblocked registration domain @{$removed['domain']}", 'info', (int)$user['id']);
                    $success_msg = "Domain @{$removed['domain']} has been unblocked for new registrations.";
                }
            } elseif ($action === 'self_rescue_unblock') {
                $rescueIp = getClientIp();
                if ($rescueIp === '' || in_array($rescueIp, ['0.0.0.0','127.0.0.1','::1'], true)) {
                    $error_msg = 'Could not determine your current IP for rescue. Try refreshing.';
                } else {
                    $wlRes = payhub_whitelist_ip($rescueIp, 'Self-rescue Admin IP', (int)$user['id']);
                    $clearedDevices = 0;
                    if (function_exists('payhub_candidate_device_keys')) {
                        foreach (payhub_candidate_device_keys() as $dk) {
                            if ($dk !== '') {
                                $clearedDevices += payhub_unblock_target_and_correlations('device', $dk, (int)$user['id']);
                            }
                        }
                    }
                    // Also clear any CIDR that contains this IP (in case pool was blocked)
                    if (!empty($wlRes['ok'])) {
                        $pool = function_exists('payhub_compute_subnet_pool') ? payhub_compute_subnet_pool($rescueIp) : '';
                        if ($pool !== '') {
                            payhub_unblock_target_and_correlations('cidr', $pool, (int)$user['id']);
                        }
                    }
                    // Session verify flag so head guard passes instantly
                    if (!empty($_COOKIE['__ph_hw'])) {
                        $_SESSION['__ph_hw_verified'] = preg_replace('/[^a-f0-9]/', '', strtolower((string)$_COOKIE['__ph_hw']));
                    }
                    $msg = !empty($wlRes['ok']) ? $wlRes['message'] : "IP {$rescueIp} rescue attempted";
                    log_security_event('admin_self_rescue_unblock', "Admin self-rescue unblocked IP {$rescueIp} and {$clearedDevices} device vector(s) via PIN+OTP.", 'info', (int)$user['id']);
                    $success_msg = $msg . " — self device blocks cleared ({$clearedDevices}). Refresh if still blocked.";
                }
            } elseif ($action === 'purge_all_blocks') {
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($confirm !== 'CLEAR BLOCKS') {
                    $error_msg = 'Bulk purge confirmation failed. Type exactly CLEAR BLOCKS to confirm.';
                } else {
                    try {
                        $cntBlocks = (int)$db->query("SELECT COUNT(*) FROM security_blocks")->fetchColumn();
                        $cntSight = 0;
                        try { $cntSight = (int)$db->query("SELECT COUNT(*) FROM security_device_sightings")->fetchColumn(); } catch (\Throwable $e2) {}
                        $db->exec("DELETE FROM security_blocks");
                        try { $db->exec("DELETE FROM security_device_sightings"); } catch (\Throwable $e2) {}
                        try { $db->exec("DELETE FROM security_rate_limits"); } catch (\Throwable $e2) {}
                        log_security_event('admin_purged_all_blocks', "Admin purged all block history via PIN+OTP: {$cntBlocks} block(s) + {$cntSight} sighting(s) cleared.", 'warning', (int)$user['id']);
                        $success_msg = "All block history cleared: {$cntBlocks} block(s) and {$cntSight} sighting(s) purged securely.";
                    } catch (\Throwable $e) {
                        $error_msg = 'Failed to purge block history: ' . $e->getMessage();
                    }
                }
            } elseif ($action === 'purge_all_whitelist') {
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($confirm !== 'CLEAR WHITELIST') {
                    $error_msg = 'Bulk purge confirmation failed. Type exactly CLEAR WHITELIST to confirm.';
                } else {
                    try {
                        $cntWl = (int)$db->query("SELECT COUNT(*) FROM security_ip_whitelist")->fetchColumn();
                        $db->exec("DELETE FROM security_ip_whitelist");
                        log_security_event('admin_purged_all_whitelist', "Admin purged all whitelist history via PIN+OTP: {$cntWl} entry(ies) cleared.", 'warning', (int)$user['id']);
                        $success_msg = "All whitelist history cleared: {$cntWl} entry(ies) purged securely.";
                    } catch (\Throwable $e) {
                        $error_msg = 'Failed to purge whitelist history: ' . $e->getMessage();
                    }
                }
            } elseif ($action === 'purge_all_devices') {
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($confirm !== 'CLEAR DEVICES') {
                    $error_msg = 'Bulk purge confirmation failed. Type exactly CLEAR DEVICES to confirm.';
                } else {
                    try {
                        $cntDevices = (int)$db->query("SELECT COUNT(*) FROM security_blocks WHERE block_type = 'device'")->fetchColumn();
                        $cntSight = 0;
                        try { $cntSight = (int)$db->query("SELECT COUNT(*) FROM security_device_sightings WHERE device_hash != ''")->fetchColumn(); } catch (\Throwable $e2) {}
                        $db->exec("DELETE FROM security_blocks WHERE block_type = 'device'");
                        // Clear device sightings, keep IP-only sightings
                        try {
                            $db->exec("DELETE FROM security_device_sightings WHERE device_hash != '' AND device_hash IS NOT NULL");
                        } catch (\Throwable $e2) {}
                        // Clear device-related user ledger if needed but keep for audit
                        log_security_event('admin_purged_all_devices', "Admin purged all blocked devices via PIN+OTP: {$cntDevices} device block(s) + {$cntSight} device sighting(s) cleared.", 'warning', (int)$user['id']);
                        $success_msg = "All blocked devices cleared: {$cntDevices} device block(s) and {$cntSight} device sighting(s) purged securely. Devices can now freely access.";
                    } catch (\Throwable $e) {
                        $error_msg = 'Failed to purge blocked devices: ' . $e->getMessage();
                    }
                }
            } elseif ($action === 'purge_all_ips') {
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($confirm !== 'CLEAR IPS') {
                    $error_msg = 'Bulk purge confirmation failed. Type exactly CLEAR IPS to confirm.';
                } else {
                    try {
                        $cntIps = (int)$db->query("SELECT COUNT(*) FROM security_blocks WHERE block_type IN ('ip','cidr')")->fetchColumn();
                        $cntSight = 0;
                        try { $cntSight = (int)$db->query("SELECT COUNT(*) FROM security_device_sightings WHERE ip_address != ''")->fetchColumn(); } catch (\Throwable $e2) {}
                        $db->exec("DELETE FROM security_blocks WHERE block_type IN ('ip','cidr')");
                        try { $db->exec("DELETE FROM security_device_sightings WHERE ip_address != ''"); } catch (\Throwable $e2) {}
                        try { $db->exec("DELETE FROM security_rate_limits WHERE ip_address != ''"); } catch (\Throwable $e2) {}
                        log_security_event('admin_purged_all_ips', "Admin purged all blocked IPs/pools via PIN+OTP: {$cntIps} IP/CIDR block(s) + {$cntSight} IP sighting(s) cleared.", 'warning', (int)$user['id']);
                        $success_msg = "All blocked IPs cleared: {$cntIps} IP/CIDR block(s) and {$cntSight} IP sighting(s) purged securely. IPs can now freely access.";
                    } catch (\Throwable $e) {
                        $error_msg = 'Failed to purge blocked IPs: ' . $e->getMessage();
                    }
                }
            } elseif ($action === 'purge_all_ips_devices') {
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($confirm !== 'CLEAR IPS DEVICES') {
                    $error_msg = 'Bulk purge confirmation failed. Type exactly CLEAR IPS DEVICES to confirm.';
                } else {
                    try {
                        $cntAll = (int)$db->query("SELECT COUNT(*) FROM security_blocks WHERE block_type IN ('ip','cidr','device')")->fetchColumn();
                        $cntSight = 0;
                        try { $cntSight = (int)$db->query("SELECT COUNT(*) FROM security_device_sightings")->fetchColumn(); } catch (\Throwable $e2) {}
                        $db->exec("DELETE FROM security_blocks WHERE block_type IN ('ip','cidr','device')");
                        try { $db->exec("DELETE FROM security_device_sightings"); } catch (\Throwable $e2) {}
                        try { $db->exec("DELETE FROM security_rate_limits"); } catch (\Throwable $e2) {}
                        log_security_event('admin_purged_all_ips_devices', "Admin purged all blocked IPs & devices via PIN+OTP: {$cntAll} block(s) + {$cntSight} sighting(s) cleared.", 'warning', (int)$user['id']);
                        $success_msg = "All blocked IPs & devices cleared: {$cntAll} block(s) and {$cntSight} sighting(s) purged securely. All can now freely access.";
                    } catch (\Throwable $e) {
                        $error_msg = 'Failed to purge blocked IPs & devices: ' . $e->getMessage();
                    }
                }
            } elseif ($action === 'remove_merchant_watchlist') {
                $merchantIdentifier = trim((string)($_POST['merchant_identifier'] ?? ''));
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($merchantIdentifier === '') {
                    $error_msg = 'Enter merchant email or ID to remove from watchlist.';
                } elseif ($confirm !== 'REMOVE MERCHANT') {
                    $error_msg = 'Confirmation failed. Type exactly REMOVE MERCHANT to confirm.';
                } else {
                    try {
                        // Locate merchant (by ID or email)
                        $merchant = null;
                        if (ctype_digit($merchantIdentifier)) {
                            $mStmt = $db->prepare("SELECT id, email, business_name, is_suspended, is_kyc_verified FROM users WHERE id = ? AND role = 'merchant' LIMIT 1");
                            $mStmt->execute([(int)$merchantIdentifier]);
                            $merchant = $mStmt->fetch(PDO::FETCH_ASSOC);
                        }
                        if (!$merchant) {
                            $mStmt = $db->prepare("SELECT id, email, business_name, is_suspended, is_kyc_verified FROM users WHERE LOWER(email) = LOWER(?) AND role = 'merchant' LIMIT 1");
                            $mStmt->execute([$merchantIdentifier]);
                            $merchant = $mStmt->fetch(PDO::FETCH_ASSOC);
                        }
                        if (!$merchant) {
                            $error_msg = 'Merchant not found for: ' . htmlspecialchars($merchantIdentifier, ENT_QUOTES, 'UTF-8');
                        } else {
                            $merchantId = (int)$merchant['id'];
                            $cleared = 0; $whitelisted = []; $unsuspended = false;

                            // Collect merchant IPs/devices from ledger
                            $merchantIps = []; $merchantDevices = []; $merchantPools = [];
                            try {
                                $devRows = $db->prepare("SELECT ip_address, subnet_pool, device_hash FROM security_device_sightings WHERE user_id = ?");
                                $devRows->execute([$merchantId]);
                                foreach ($devRows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                                    if (!empty($r['ip_address'])) $merchantIps[] = $r['ip_address'];
                                    if (!empty($r['subnet_pool'])) $merchantPools[] = $r['subnet_pool'];
                                    if (!empty($r['device_hash'])) $merchantDevices[] = $r['device_hash'];
                                }
                                $udRows = $db->prepare("SELECT ip_address, device_id, hw_hash, ls_hash, token_hash FROM security_user_devices WHERE user_id = ?");
                                $udRows->execute([$merchantId]);
                                foreach ($udRows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                                    if (!empty($r['ip_address'])) $merchantIps[] = $r['ip_address'];
                                    foreach (['device_id','hw_hash','ls_hash','token_hash'] as $k) { if (!empty($r[$k])) $merchantDevices[] = $r[$k]; }
                                }
                            } catch (\Throwable $e) {}

                            $merchantIps = array_values(array_unique(array_filter($merchantIps)));
                            $merchantDevices = array_values(array_unique(array_filter($merchantDevices)));
                            $merchantPools = array_values(array_unique(array_filter($merchantPools)));

                            // Unblock & whitelist each IP (so merchant can freely access without re-block)
                            foreach ($merchantIps as $mIp) {
                                if (filter_var($mIp, FILTER_VALIDATE_IP)) {
                                    $wlRes = payhub_whitelist_ip($mIp, 'Merchant watchlist removal - ' . $merchant['email'], (int)$user['id']);
                                    if (!empty($wlRes['ok']) && !empty($wlRes['value'])) $whitelisted[] = $wlRes['value'];
                                    $cleared += payhub_unblock_target_and_correlations('ip', $mIp, (int)$user['id']);
                                }
                            }
                            // Unblock device vectors
                            foreach ($merchantDevices as $dev) {
                                $cleared += payhub_unblock_target_and_correlations('device', $dev, (int)$user['id']);
                            }
                            // Unblock CIDR pools
                            foreach ($merchantPools as $pool) {
                                $cleared += payhub_unblock_target_and_correlations('cidr', $pool, (int)$user['id']);
                            }

                            // Direct WATCHLIST reason blocks (e.g. \"WATCHLIST: Merchant #123 ...\")
                            try {
                                $wStmt = $db->prepare("SELECT id, block_type, target_value FROM security_blocks WHERE is_active = 1 AND reason LIKE ?");
                                $wStmt->execute(['%Merchant #' . $merchantId . '%']);
                                foreach ($wStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
                                    $bt = $b['block_type'] ?? 'ip';
                                    $tv = $b['target_value'] ?? '';
                                    if ($tv !== '') $cleared += payhub_unblock_target_and_correlations($bt, $tv, (int)$user['id']);
                                    else {
                                        $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE id = ?")->execute([(int)$user['id'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), (int)$b['id']]);
                                        $cleared++;
                                    }
                                }
                                // Broader watchlist reason match
                                $w2 = $db->prepare("SELECT id, block_type, target_value FROM security_blocks WHERE is_active = 1 AND reason LIKE '%WATCHLIST%' AND (sample_ips LIKE ? OR reason LIKE ?)");
                                $w2->execute(['%' . $merchant['email'] . '%', '%' . $merchant['email'] . '%']);
                                foreach ($w2->fetchAll(PDO::FETCH_ASSOC) as $b) {
                                    $bt = $b['block_type'] ?? 'ip';
                                    $tv = $b['target_value'] ?? '';
                                    if ($tv !== '') $cleared += payhub_unblock_target_and_correlations($bt, $tv, (int)$user['id']);
                                }
                            } catch (\Throwable $e) {}

                            // Clear sightings for merchant
                            try { $db->prepare("DELETE FROM security_device_sightings WHERE user_id = ?")->execute([$merchantId]); } catch (\Throwable $e) {}

                            // Unsuspend if suspended
                            if ((int)($merchant['is_suspended'] ?? 0) === 1) {
                                $db->prepare("UPDATE users SET is_suspended = 0 WHERE id = ?")->execute([$merchantId]);
                                $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ? WHERE block_type = 'user' AND target_value = ? AND is_active = 1")->execute([(int)$user['id'], date('Y-m-d H:i:s'), (string)$merchantId]);
                                try { $db->prepare("DELETE FROM security_rate_limits WHERE identifier = ?")->execute([strtolower($merchant['email'])]); } catch (\Throwable $e) {}
                                $unsuspended = true;
                            }

                            // Clear probe counter session if present (not DB)
                            unset($_SESSION['payhub_probe_count_' . $merchantId]);

                            $wlStr = !empty($whitelisted) ? ' Whitelisted: ' . implode(', ', array_unique($whitelisted)) . '.' : '';
                            $susStr = $unsuspended ? ' Account reactivated.' : '';
                            log_security_event('admin_merchant_watchlist_removed', "Admin removed merchant #{$merchantId} ({$merchant['email']}) from security watchlist via PIN+OTP: {$cleared} block(s) cleared." . $wlStr, 'info', (int)$user['id']);
                            $success_msg = "Merchant {$merchant['email']} (ID #{$merchantId}) removed from security watchlist: {$cleared} block(s) cleared." . $wlStr . $susStr . " Merchant can now freely access the website without repeated blocks.";
                        }
                    } catch (\Throwable $e) {
                        $error_msg = 'Failed to remove merchant from watchlist: ' . $e->getMessage();
                    }
                }
            }
        }
    }
}

if (!empty($GLOBALS['__payhub_stepup_flash_error']) && $error_msg === '') {
    $error_msg = (string)$GLOBALS['__payhub_stepup_flash_error'];
}

// Fetch live KPIs & tables (resilient to partial migrations)
$nowStr = date('Y-m-d H:i:s');
$since24h = date('Y-m-d H:i:s', time() - 86400);

$activeBlocks = [];
try {
    $activeBlocksStmt = $db->prepare("SELECT * FROM security_blocks WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > ?) ORDER BY id DESC LIMIT 150");
    $activeBlocksStmt->execute([$nowStr]);
    $activeBlocks = $activeBlocksStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    ensure_critical_tables(true);
    try {
        $activeBlocksStmt = $db->prepare("SELECT * FROM security_blocks WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > ?) ORDER BY id DESC LIMIT 150");
        $activeBlocksStmt->execute([$nowStr]);
        $activeBlocks = $activeBlocksStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e2) {
        error_log('[PayHub Security Logs Blocks] ' . $e2->getMessage());
        $activeBlocks = [];
    }
}

$whitelistEntries = [];
$activeWhitelistCount = 0;
try {
    $wlStmt = $db->query("SELECT w.*, u.email AS admin_email FROM security_ip_whitelist w LEFT JOIN users u ON w.whitelisted_by = u.id ORDER BY w.is_active DESC, w.updated_at DESC LIMIT 100");
    $whitelistEntries = $wlStmt ? $wlStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    foreach ($whitelistEntries as $wItem) {
        if ((int)($wItem['is_active'] ?? 0) === 1) {
            $activeWhitelistCount++;
        }
    }
} catch (\Throwable $e) {
    error_log('[PayHub Security Whitelist Query] ' . $e->getMessage());
    $whitelistEntries = [];
}

$blockedRegistrationDomains = [];
try {
    $bdStmt = $db->query("SELECT * FROM security_blocked_domains WHERE is_active = 1 ORDER BY updated_at DESC LIMIT 150");
    $blockedRegistrationDomains = $bdStmt ? $bdStmt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (\Throwable $e) {
    $blockedRegistrationDomains = [];
}

$countIpBlocks = 0;
$countCidrBlocks = 0;
$countDeviceBlocks = 0;
foreach ($activeBlocks as $b) {
    if ($b['block_type'] === 'ip') $countIpBlocks++;
    elseif ($b['block_type'] === 'cidr') $countCidrBlocks++;
    elseif ($b['block_type'] === 'device') $countDeviceBlocks++;
}

$suspendedUsers = [];
try {
    $suspendedUsers = $db->query("SELECT id, email, business_name, role, created_at FROM users WHERE COALESCE(is_suspended, 0) = 1 AND COALESCE(is_deleted, 0) = 0 ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    try {
        $suspendedUsers = $db->query("SELECT id, email, business_name, role, created_at FROM users WHERE is_suspended = 1 ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e2) {
        $suspendedUsers = [];
    }
}

$malwareBlockedTotal = 0;
$alerts24h = 0;
try {
    $malwareCountStmt = $db->prepare("SELECT COUNT(*) FROM security_audit_logs WHERE event_type LIKE '%malware%' OR event_type LIKE '%malicious_upload%'");
    $malwareCountStmt->execute();
    $malwareBlockedTotal = (int)$malwareCountStmt->fetchColumn();

    $crit24hStmt = $db->prepare("SELECT COUNT(*) FROM security_audit_logs WHERE severity IN ('critical', 'warning') AND created_at >= ?");
    $crit24hStmt->execute([$since24h]);
    $alerts24h = (int)$crit24hStmt->fetchColumn();
} catch (\Throwable $e) {
    error_log('[PayHub Security Logs KPIs] ' . $e->getMessage());
}

// Audit log base filters (must be before stat-card helper so closure captures them)
$severityFilter = (string)($_GET['severity'] ?? '');
$searchQuery = trim((string)($_GET['q'] ?? ''));

// Stat-card filter (user request: click KPI to filter tables + logs)
$filter = strtolower(trim((string)($_GET['filter'] ?? '')));
$allowedFilters = ['whitelist','ip','cidr','device','user','malware',''];
if (!in_array($filter, $allowedFilters, true)) $filter = '';
// helper to build filter URL (preserves other params)
$filterUrl = function(string $f) use ($severityFilter, $searchQuery): string {
    $q = [];
    if ($f !== '') $q['filter'] = $f;
    if ($severityFilter !== '') $q['severity'] = $severityFilter;
    if ($searchQuery !== '') $q['q'] = $searchQuery;
    return $q ? ('?' . http_build_query($q)) : '?';
};
$clearFilterUrl = $filterUrl('');

// Derived filtered views
$filteredBlocks = $activeBlocks;
if (in_array($filter, ['ip','cidr','device'], true)) {
    $filteredBlocks = array_values(array_filter($activeBlocks, function($b) use ($filter) {
        return ($b['block_type'] ?? '') === $filter;
    }));
}
$dimWhitelist = ($filter !== '' && $filter !== 'whitelist');
$dimBlocks = ($filter !== '' && !in_array($filter, ['ip','cidr','device'], true));
$dimUsers = ($filter !== '' && $filter !== 'user');
$dimDomains = ($filter !== '' && $filter !== 'malware' && $filter !== 'user' && $filter !== 'whitelist'); // hide domains unless relevant
// when malware filter active, audit logs will be filtered below
$auditLogs = [];

try {
    $logSql = "SELECT l.*, u.email AS actor_email, u.business_name AS actor_business
               FROM security_audit_logs l
               LEFT JOIN users u ON l.actor_user_id = u.id
               WHERE 1=1";
    $logParams = [];
    if ($filter === 'malware') {
        $logSql .= " AND (l.event_type LIKE '%malware%' OR l.event_type LIKE '%malicious_upload%')";
    }
    if (in_array($severityFilter, ['critical', 'warning', 'info'], true)) {
        $logSql .= " AND l.severity = ?";
        $logParams[] = $severityFilter;
    }
    if ($searchQuery !== '') {
        $logSql .= " AND (l.event_type LIKE ? OR l.ip_address LIKE ? OR l.details LIKE ? OR u.email LIKE ?)";
        $like = '%' . $searchQuery . '%';
        array_push($logParams, $like, $like, $like, $like);
    }
    $logSql .= " ORDER BY l.id DESC LIMIT 200";
    $logsStmt = $db->prepare($logSql);
    $logsStmt->execute($logParams);
    $auditLogs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    error_log('[PayHub Security Audit Logs] ' . $e->getMessage());
}

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>

        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="max-w-6xl mx-auto space-y-8">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-slate-900">Security Monitor &amp; Automated Firewall</h1>
                        <p class="text-slate-500 text-sm mt-1">Monitor real-time threats, manage persistent Trusted IP Whitelist rules, and unblock IPs, pools, systems, or accounts.</p>
                    </div>
                    <span class="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-slate-900 text-white text-xs font-bold self-start sm:self-auto">
                        <i data-lucide="shield-check" class="w-4 h-4 text-emerald-400"></i>
                        Firewall Actions Gated by PIN + 2FA
                    </span>
                </div>

                <?php if ($success_msg !== ''): ?>
                    <div class="p-4 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-2xl text-sm font-bold flex items-center gap-3">
                        <i data-lucide="check-circle-2" class="w-5 h-5 text-emerald-600 shrink-0"></i>
                        <span><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($error_msg !== ''): ?>
                    <div class="p-4 bg-rose-50 border border-rose-200 text-rose-800 rounded-2xl text-sm font-bold flex items-center gap-3">
                        <i data-lucide="alert-triangle" class="w-5 h-5 text-rose-600 shrink-0"></i>
                        <span><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                <?php endif; ?>

                <!-- KPI Grid — clickable filters (user requested) -->
                <?php $cardBase = 'bg-white p-5 rounded-3xl border shadow-sm transition-all hover:shadow-md hover:-translate-y-0.5 block'; ?>
                <div class="grid grid-cols-2 lg:grid-cols-6 gap-4">
                    <a href="<?php echo htmlspecialchars($filterUrl('whitelist'), ENT_QUOTES, 'UTF-8'); ?>#whitelist" class="<?php echo $cardBase; ?> <?php echo $filter==='whitelist' ? 'border-emerald-400 ring-2 ring-emerald-200' : 'border-emerald-200'; ?>">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-emerald-600">Trusted Whitelist</p>
                        <p class="text-2xl font-extrabold text-emerald-600 mt-1"><?php echo $activeWhitelistCount; ?></p>
                        <p class="text-[10px] text-slate-400 mt-1">Click to filter →</p>
                    </a>
                    <a href="<?php echo htmlspecialchars($filterUrl('ip'), ENT_QUOTES, 'UTF-8'); ?>#blocks" class="<?php echo $cardBase; ?> <?php echo $filter==='ip' ? 'border-rose-400 ring-2 ring-rose-200' : 'border-slate-200'; ?>">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Blocked IPs</p>
                        <p class="text-2xl font-extrabold text-rose-600 mt-1"><?php echo $countIpBlocks; ?></p>
                        <p class="text-[10px] text-slate-400 mt-1">Filter IPs →</p>
                    </a>
                    <a href="<?php echo htmlspecialchars($filterUrl('cidr'), ENT_QUOTES, 'UTF-8'); ?>#blocks" class="<?php echo $cardBase; ?> <?php echo $filter==='cidr' ? 'border-amber-400 ring-2 ring-amber-200' : 'border-slate-200'; ?>">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Blocked IP Pools</p>
                        <p class="text-2xl font-extrabold text-amber-600 mt-1"><?php echo $countCidrBlocks; ?></p>
                        <p class="text-[10px] text-slate-400 mt-1">Filter pools →</p>
                    </a>
                    <a href="<?php echo htmlspecialchars($filterUrl('device'), ENT_QUOTES, 'UTF-8'); ?>#blocks" class="<?php echo $cardBase; ?> <?php echo $filter==='device' ? 'border-purple-400 ring-2 ring-purple-200' : 'border-slate-200'; ?>">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Blocked Systems</p>
                        <p class="text-2xl font-extrabold text-purple-600 mt-1"><?php echo $countDeviceBlocks; ?></p>
                        <p class="text-[10px] text-slate-400 mt-1">Filter devices →</p>
                    </a>
                    <a href="<?php echo htmlspecialchars($filterUrl('user'), ENT_QUOTES, 'UTF-8'); ?>#users" class="<?php echo $cardBase; ?> <?php echo $filter==='user' ? 'border-indigo-400 ring-2 ring-indigo-200' : 'border-slate-200'; ?>">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Suspended Users</p>
                        <p class="text-2xl font-extrabold text-indigo-600 mt-1"><?php echo count($suspendedUsers); ?></p>
                        <p class="text-[10px] text-slate-400 mt-1">Filter users →</p>
                    </a>
                    <a href="<?php echo htmlspecialchars($filterUrl('malware'), ENT_QUOTES, 'UTF-8'); ?>#audit" class="<?php echo $cardBase; ?> <?php echo $filter==='malware' ? 'border-slate-400 ring-2 ring-slate-200' : 'border-slate-200'; ?>">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Malware / 24h Alerts</p>
                        <p class="text-2xl font-extrabold text-slate-900 mt-1"><?php echo $malwareBlockedTotal; ?> / <?php echo $alerts24h; ?></p>
                        <p class="text-[10px] text-slate-400 mt-1">View alerts →</p>
                    </a>
                </div>
                <?php if ($filter !== ''): ?>
                    <div class="flex items-center gap-3 text-sm">
                        <span class="px-3 py-1.5 rounded-full bg-slate-900 text-white font-bold text-xs">Filter: <?php echo htmlspecialchars(strtoupper($filter), ENT_QUOTES, 'UTF-8'); ?></span>
                        <a href="<?php echo htmlspecialchars($clearFilterUrl, ENT_QUOTES, 'UTF-8'); ?>" class="text-xs font-bold text-indigo-600 hover:underline">Clear filter & show all</a>
                        <span class="text-xs text-slate-500">— tables below are filtered to match</span>
                    </div>
                <?php endif; ?>

                <!-- Self-Rescue: Admin Unblock My Device & IP (PIN+OTP) -->
                <div id="self-rescue" class="bg-amber-50 rounded-3xl border-2 border-amber-300 shadow-sm overflow-hidden">
                    <div class="p-6">
                        <h3 class="font-bold text-amber-900 flex items-center gap-2">
                            <i data-lucide="life-buoy" class="w-4 h-4 text-amber-600"></i>
                            Rescue: Unblock My Current Device & IP (Self-Service)
                        </h3>
                        <p class="text-xs text-amber-800 mt-1">If you are locked out by the device firewall, use your Security PIN + Google Authenticator / Email OTP to whitelist your current IP and clear all device blocks tied to this browser. Requires step-up, not just session.</p>
                        <form method="POST" class="mt-4 grid sm:grid-cols-4 gap-3 items-end" id="selfRescueForm">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="self_rescue_unblock">
                            <div>
                                <label class="block text-[11px] font-bold uppercase text-amber-700 mb-1">Security PIN</label>
                                <input type="password" name="stepup_pin" required placeholder="••••" maxlength="6" class="w-full px-3 py-2.5 bg-white border border-amber-200 rounded-xl text-xs">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold uppercase text-amber-700 mb-1">Google Auth / Email OTP (6-digit)</label>
                                <div class="flex gap-2">
                                    <input type="text" name="stepup_code" required placeholder="123456" maxlength="6" class="flex-1 px-3 py-2.5 bg-white border border-amber-200 rounded-xl text-xs font-mono">
                                    <button type="button" onclick="sendRescueOtp(this)" class="px-3 py-2.5 rounded-xl bg-white border border-amber-300 text-amber-800 text-xs font-bold whitespace-nowrap">Send OTP</button>
                                </div>
                            </div>
                            <div class="text-xs text-slate-600">
                                Current IP: <span class="font-mono font-bold"><?php echo htmlspecialchars($currentAdminIp, ENT_QUOTES, 'UTF-8'); ?></span><br>
                                Device vectors: <?php echo htmlspecialchars(implode(', ', array_slice(function_exists('payhub_candidate_device_keys') ? payhub_candidate_device_keys() : [], 0, 2)), ENT_QUOTES, 'UTF-8'); ?>…
                            </div>
                            <button type="submit" class="px-5 py-2.5 bg-amber-600 text-white rounded-xl font-bold text-xs hover:bg-amber-700">Unblock Me (PIN+OTP)</button>
                        </form>
                        <script>
                        function sendRescueOtp(btn){ var f=document.getElementById('selfRescueForm'); var tok=f.querySelector('input[name=csrf_token]').value; btn.disabled=true; btn.textContent='Sending…'; fetch('<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>ajax-stepup-otp.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'csrf_token='+encodeURIComponent(tok)}).then(r=>r.json()).then(d=>{ alert(d.message|| (d.status?'OTP sent':'Error')); }).catch(()=>alert('Could not send OTP')).finally(()=>{btn.disabled=false; btn.textContent='Send OTP';}); }
                        </script>
                    </div>
                </div>

                <!-- Persistent Trusted IP & CIDR Whitelist -->
                <div id="whitelist" class="bg-white rounded-3xl border border-emerald-200 shadow-sm overflow-hidden <?php echo $dimWhitelist ? 'opacity-60' : ''; ?>">
                    <div class="p-6 border-b border-slate-100 space-y-4">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <h3 class="font-bold text-slate-900 flex items-center gap-2">
                                    <i data-lucide="shield-check" class="w-4 h-4 text-emerald-600"></i>
                                    Persistent Trusted IP &amp; Subnet Whitelist
                                </h3>
                                <p class="text-xs text-slate-500 mt-0.5">
                                    Whitelisted IPs remain permanently trusted across configuration updates and routine retries, and are <strong>only revoked automatically if an illegal attack</strong> (malware upload, payout bank tampering, LFI/RCE/SQLi exploit) originates from that IP.
                                </p>
                            </div>
                            <?php if ($currentAdminIp !== '' && !in_array($currentAdminIp, ['0.0.0.0', '127.0.0.1', '::1'], true)): ?>
                                <button type="button"
                                        onclick="document.getElementById('whitelist_target_input').value='<?php echo htmlspecialchars($currentAdminIp, ENT_QUOTES, 'UTF-8'); ?>'; document.getElementById('whitelist_label_input').focus();"
                                        class="px-3.5 py-2 rounded-xl bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 text-xs font-bold transition-colors whitespace-nowrap self-start sm:self-auto">
                                    Use My Current IP (<?php echo htmlspecialchars($currentAdminIp, ENT_QUOTES, 'UTF-8'); ?>)
                                </button>
                            <?php endif; ?>
                        </div>

                        <form method="POST" class="grid sm:grid-cols-3 gap-3">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="add_ip_whitelist">
                            <input type="text" id="whitelist_target_input" name="whitelist_target" required placeholder="IP or CIDR (e.g. 102.89.34.12 or 102.89.34.0/24)" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-xs">
                            <input type="text" id="whitelist_label_input" name="whitelist_label" placeholder="Label (e.g. Primary Admin Laptop / Office HQ)" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-xs">
                            <button type="submit" class="px-5 py-3 bg-emerald-600 text-white rounded-xl font-bold text-xs hover:bg-emerald-700 transition-colors">
                                Whitelist &amp; Clear Blocks (PIN + 2FA)
                            </button>
                        </form>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                <tr>
                                    <th class="px-6 py-3">Status</th>
                                    <th class="px-6 py-3">Whitelisted IP / CIDR</th>
                                    <th class="px-6 py-3">Label &amp; Notes</th>
                                    <th class="px-6 py-3">Updated</th>
                                    <th class="px-6 py-3 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <?php if (empty($whitelistEntries)): ?>
                                    <tr><td colspan="5" class="px-6 py-6 text-center text-xs text-slate-400">No IPs whitelisted yet. Add your trusted Admin or Office IP above so it stays protected from accidental lockouts.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($whitelistEntries as $wl): ?>
                                        <?php $wlActive = (int)($wl['is_active'] ?? 0) === 1; ?>
                                        <tr class="hover:bg-slate-50/60">
                                            <td class="px-6 py-3.5">
                                                <?php if ($wlActive): ?>
                                                    <span class="px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase bg-emerald-100 text-emerald-800">Active Trusted</span>
                                                <?php else: ?>
                                                    <span class="px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase bg-rose-100 text-rose-800">Revoked</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-6 py-3.5 font-mono text-xs font-bold text-slate-900">
                                                <?php echo htmlspecialchars((string)$wl['target_value'], ENT_QUOTES, 'UTF-8'); ?>
                                                <span class="ml-1 text-[10px] uppercase text-slate-400">(<?php echo htmlspecialchars((string)$wl['target_type'], ENT_QUOTES, 'UTF-8'); ?>)</span>
                                            </td>
                                            <td class="px-6 py-3.5 text-xs text-slate-600">
                                                <div class="font-semibold text-slate-800"><?php echo htmlspecialchars((string)($wl['label'] ?: 'Trusted IP'), ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php if (!$wlActive && !empty($wl['revoked_reason'])): ?>
                                                    <div class="text-[11px] text-rose-600 font-semibold mt-0.5"><?php echo htmlspecialchars((string)$wl['revoked_reason'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-6 py-3.5 text-xs text-slate-500 font-mono"><?php echo htmlspecialchars((string)($wl['updated_at'] ?? $wl['created_at']), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-3.5 text-right">
                                                <?php if ($wlActive): ?>
                                                    <form method="POST" class="inline">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                        <input type="hidden" name="action" value="remove_ip_whitelist">
                                                        <input type="hidden" name="whitelist_id" value="<?php echo (int)$wl['id']; ?>">
                                                        <button type="submit" class="px-3 py-1.5 rounded-xl bg-slate-100 text-slate-700 hover:bg-rose-50 hover:text-rose-700 text-xs font-bold transition-colors">
                                                            Remove
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <form method="POST" class="inline">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                        <input type="hidden" name="action" value="add_ip_whitelist">
                                                        <input type="hidden" name="whitelist_target" value="<?php echo htmlspecialchars((string)$wl['target_value'], ENT_QUOTES, 'UTF-8'); ?>">
                                                        <input type="hidden" name="whitelist_label" value="<?php echo htmlspecialchars((string)($wl['label'] ?: 'Restored Trusted IP'), ENT_QUOTES, 'UTF-8'); ?>">
                                                        <button type="submit" class="px-3 py-1.5 rounded-xl bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 text-xs font-bold transition-colors">
                                                            Re-Whitelist
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Manual Block Bar -->
                <div class="bg-white p-6 rounded-3xl border border-slate-200 shadow-sm">
                    <h3 class="font-bold text-slate-900 text-sm mb-3">Proactive Firewall Rule (Block IP, Subnet Pool, or Computer System)</h3>
                    <form method="POST" class="grid sm:grid-cols-4 gap-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="manual_block">
                        <select name="block_type" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
                            <option value="ip">Single IP Address</option>
                            <option value="cidr">IP Pool / Subnet CIDR (/24, /64)</option>
                            <option value="device">Computer Device Hash (dev_...)</option>
                        </select>
                        <input type="text" name="target_value" required placeholder="e.g. 203.0.113.45 or 203.0.113.0/24" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-xs">
                        <input type="text" name="reason" placeholder="Reason (e.g. Suspicious probing)" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-xs">
                        <button type="submit" class="px-5 py-3 bg-rose-600 text-white rounded-xl font-bold text-xs hover:bg-rose-700 transition-colors">
                            Block Target (PIN + 2FA)
                        </button>
                    </form>
                </div>

                <!-- Danger Zone — Secure Bulk Purge (PIN+OTP + typed confirmation) -->
                <?php
                    // totals for danger zone display (include inactive history)
                    $totalBlockHistory = 0; $totalWhitelistHistory = 0;
                    try { $totalBlockHistory = (int)$db->query("SELECT COUNT(*) FROM security_blocks")->fetchColumn(); } catch (\Throwable $e) {}
                    try { $totalWhitelistHistory = (int)$db->query("SELECT COUNT(*) FROM security_ip_whitelist")->fetchColumn(); } catch (\Throwable $e) {}
                ?>
                <div class="bg-rose-50 rounded-3xl border-2 border-rose-300 shadow-sm overflow-hidden">
                    <div class="px-6 py-4 bg-rose-600 text-white flex items-center justify-between">
                        <h3 class="font-bold flex items-center gap-2 text-sm"><i data-lucide="alert-triangle" class="w-4 h-4"></i> Danger Zone — Secure Bulk Purge (PIN + 2FA Required)</h3>
                        <span class="text-[11px] bg-white/20 px-2 py-1 rounded-full"><?php echo $totalBlockHistory; ?> blocks · <?php echo $totalWhitelistHistory; ?> whitelist entries</span>
                    </div>
                    <div class="p-6 grid md:grid-cols-2 gap-6">
                        <!-- Purge All Block History -->
                        <div class="bg-white rounded-2xl border border-rose-200 p-5">
                            <h4 class="font-bold text-rose-800 text-sm">Clear All Block History</h4>
                            <p class="text-xs text-slate-500 mt-1">Permanently deletes <strong>all</strong> IP / CIDR / Device block records (<?php echo $totalBlockHistory; ?>) and sightings. Active blocks will be released. Use PIN + OTP + type <code class="bg-rose-100 px-1 rounded">CLEAR BLOCKS</code> to confirm.</p>
                            <form method="POST" class="mt-4 space-y-3" onsubmit="return confirm('This will permanently delete ALL '+<?php echo (int)$totalBlockHistory; ?>+' block records. Continue?')">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="purge_all_blocks">
                                <input type="text" name="confirm_text" required placeholder="Type CLEAR BLOCKS to confirm" class="w-full px-3 py-2.5 bg-slate-50 border border-rose-200 rounded-xl text-xs font-mono focus:border-rose-400 outline-none">
                                <p class="text-[11px] text-amber-700">Also requires Security PIN + 6-digit OTP via bottom bar (or fill here if session not unlocked).</p>
                                <button type="submit" class="w-full px-5 py-2.5 bg-rose-600 hover:bg-rose-700 text-white rounded-xl font-bold text-xs transition-colors">Purge All Block History (PIN+2FA)</button>
                            </form>
                        </div>
                        <!-- Purge All Whitelist History -->
                        <div class="bg-white rounded-2xl border border-rose-200 p-5">
                            <h4 class="font-bold text-rose-800 text-sm">Clear All Whitelist History</h4>
                            <p class="text-xs text-slate-500 mt-1">Permanently deletes <strong>all</strong> Trusted IP/CIDR entries (<?php echo $totalWhitelistHistory; ?>, active + revoked). Use PIN + OTP + type <code class="bg-rose-100 px-1 rounded">CLEAR WHITELIST</code> to confirm.</p>
                            <form method="POST" class="mt-4 space-y-3" onsubmit="return confirm('This will permanently delete ALL '+<?php echo (int)$totalWhitelistHistory; ?>+' whitelist entries. Continue?')">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="purge_all_whitelist">
                                <input type="text" name="confirm_text" required placeholder="Type CLEAR WHITELIST to confirm" class="w-full px-3 py-2.5 bg-slate-50 border border-rose-200 rounded-xl text-xs font-mono focus:border-rose-400 outline-none">
                                <p class="text-[11px] text-amber-700">Also requires Security PIN + 6-digit OTP via bottom bar.</p>
                                <button type="submit" class="w-full px-5 py-2.5 bg-rose-600 hover:bg-rose-700 text-white rounded-xl font-bold text-xs transition-colors">Purge All Whitelist History (PIN+2FA)</button>
                            </form>
                        </div>
                    </div>
                    <div class="px-6 pb-4 text-[11px] text-rose-700 text-center">All purges are audited to Security Audit Logs with your admin ID. Irreversible — use only if you intend to reset firewall history.</div>
                </div>

                <!-- Secure Bulk Clear: Blocked Devices & IPs -->
                <?php
                    // reuse totals already computed above; fallback if not set
                    $dgTotalDevices = $totalDeviceBlocks ?? 0;
                    $dgTotalIps = $totalIpBlocks ?? 0;
                ?>
                <div class="bg-white rounded-3xl border-2 border-amber-300 shadow-sm overflow-hidden">
                    <div class="px-6 py-4 bg-amber-500 text-white flex items-center justify-between">
                        <h3 class="font-bold flex items-center gap-2 text-sm"><i data-lucide="shield-off" class="w-4 h-4"></i> Bulk Clear Blocked Devices &amp; IPs — Secure (PIN + 2FA)</h3>
                        <span class="text-[11px] bg-white/20 px-2 py-1 rounded-full"><?php echo $countDeviceBlocks; ?> devices · <?php echo ($countIpBlocks+$countCidrBlocks); ?> IPs/pools active</span>
                    </div>
                    <div class="p-6 grid md:grid-cols-3 gap-6">
                        <div class="bg-amber-50 rounded-2xl border border-amber-200 p-5">
                            <h4 class="font-bold text-amber-800 text-sm">Clear All Blocked Devices</h4>
                            <p class="text-xs text-slate-500 mt-1">Removes all blocked devices (<?php echo $dgTotalDevices; ?> total · <?php echo $countDeviceBlocks; ?> active). Type <code class="bg-amber-100 px-1 rounded">CLEAR DEVICES</code>.</p>
                            <form method="POST" class="mt-4 space-y-3" onsubmit="return confirm('Clear ALL '+<?php echo (int)$dgTotalDevices; ?>+' blocked devices?')">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="purge_all_devices">
                                <input type="text" name="confirm_text" required placeholder="Type CLEAR DEVICES" class="w-full px-3 py-2.5 bg-white border border-amber-200 rounded-xl text-xs font-mono">
                                <p class="text-[11px] text-amber-700">Requires PIN + OTP via bottom bar.</p>
                                <button type="submit" class="w-full px-5 py-2.5 bg-amber-600 hover:bg-amber-700 text-white rounded-xl font-bold text-xs">Clear Devices (PIN+2FA)</button>
                            </form>
                        </div>
                        <div class="bg-sky-50 rounded-2xl border border-sky-200 p-5">
                            <h4 class="font-bold text-sky-800 text-sm">Clear All Blocked IPs</h4>
                            <p class="text-xs text-slate-500 mt-1">Removes all blocked IPs/pools (<?php echo $dgTotalIps; ?> total · <?php echo ($countIpBlocks+$countCidrBlocks); ?> active). Type <code class="bg-sky-100 px-1 rounded">CLEAR IPS</code>.</p>
                            <form method="POST" class="mt-4 space-y-3" onsubmit="return confirm('Clear ALL '+<?php echo (int)$dgTotalIps; ?>+' blocked IPs/pools?')">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="purge_all_ips">
                                <input type="text" name="confirm_text" required placeholder="Type CLEAR IPS" class="w-full px-3 py-2.5 bg-white border border-sky-200 rounded-xl text-xs font-mono">
                                <p class="text-[11px] text-amber-700">Requires PIN + OTP via bottom bar.</p>
                                <button type="submit" class="w-full px-5 py-2.5 bg-sky-600 hover:bg-sky-700 text-white rounded-xl font-bold text-xs">Clear IPs (PIN+2FA)</button>
                            </form>
                        </div>
                        <div class="bg-emerald-50 rounded-2xl border border-emerald-200 p-5">
                            <h4 class="font-bold text-emerald-800 text-sm">Clear Both (IPs &amp; Devices)</h4>
                            <p class="text-xs text-slate-500 mt-1">Fastest: clears both at once (<?php echo ($dgTotalIps+$dgTotalDevices); ?> total). Type <code class="bg-emerald-100 px-1 rounded">CLEAR IPS DEVICES</code>.</p>
                            <form method="POST" class="mt-4 space-y-3" onsubmit="return confirm('Clear ALL '+<?php echo (int)($dgTotalIps+$dgTotalDevices); ?>+' IPs+devices?')">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="purge_all_ips_devices">
                                <input type="text" name="confirm_text" required placeholder="Type CLEAR IPS DEVICES" class="w-full px-3 py-2.5 bg-white border border-emerald-200 rounded-xl text-xs font-mono">
                                <p class="text-[11px] text-amber-700">Requires PIN + OTP via bottom bar.</p>
                                <button type="submit" class="w-full px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl font-bold text-xs">Clear IPs &amp; Devices (PIN+2FA)</button>
                            </form>
                        </div>
                    </div>
                    <div class="px-6 pb-4 text-[11px] text-amber-700 text-center">Audited to Security Audit Logs. Use to let blocked clients freely access the website again.</div>
                </div>

                <!-- Merchant Security Watchlist Recovery — Secure Removal -->
                <div class="bg-white rounded-3xl border-2 border-indigo-300 shadow-sm overflow-hidden">
                    <div class="px-6 py-4 bg-indigo-600 text-white">
                        <h3 class="font-bold flex items-center gap-2 text-sm"><i data-lucide="user-check" class="w-4 h-4"></i> Merchant Security Watchlist — Secure Removal</h3>
                        <p class="text-xs text-indigo-100 mt-1">Merchants placed on watchlist (repeated probing while pending approval) get their IP + subnet pool blocked and shown 403. Remove them here so they can freely access the website without repeated blocks — PIN + 2FA + typed <code class="bg-white/20 px-1 rounded">REMOVE MERCHANT</code> required.</p>
                    </div>
                    <div class="p-6">
                        <form method="POST" class="grid md:grid-cols-[1fr_180px_auto] gap-3 items-end" onsubmit="return confirm('Remove this merchant from watchlist, whitelist their IPs/devices and reactivate account? This is audited.')">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="remove_merchant_watchlist">
                            <div>
                                <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1">Merchant Email or ID</label>
                                <input type="text" name="merchant_identifier" required placeholder="e.g. merchant@example.com or 42" class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:border-indigo-400 outline-none">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1">Confirm</label>
                                <input type="text" name="confirm_text" required placeholder="REMOVE MERCHANT" class="w-full px-3.5 py-2.5 bg-slate-50 border border-indigo-200 rounded-xl text-xs font-mono focus:border-indigo-400 outline-none">
                            </div>
                            <button type="submit" class="px-5 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-bold text-xs transition-colors">Remove from Watchlist (PIN+2FA)</button>
                        </form>
                        <p class="text-[11px] text-slate-500 mt-2">What it does: finds WATCHLIST blocks for that merchant, unblocks &amp; whitelists their IPs/pools/devices (so they stop getting blocked), clears sightings, unsuspends account if suspended, and clears probe counter. Requires Security PIN + 6-digit OTP via bottom bar.</p>
                    </div>
                </div>

                <!-- Active Firewall Blocks (IPs, CIDR Pools, Computer Systems) — filtered -->
                <div id="blocks" class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden <?php echo $dimBlocks ? 'opacity-60' : ''; ?>">
                    <?php if (in_array($filter, ['ip','cidr','device'], true)): ?>
                        <div class="px-6 py-2 bg-amber-50 border-b border-amber-200 text-xs font-bold text-amber-800">Filtered to <?php echo strtoupper($filter); ?> blocks — <a href="<?php echo htmlspecialchars($clearFilterUrl, ENT_QUOTES, 'UTF-8'); ?>" class="underline">Show all</a></div>
                    <?php endif; ?>
                    <div class="px-6 py-5 border-b border-slate-100 flex items-center justify-between">
                        <div>
                            <h3 class="font-bold text-slate-900">Active Blocked IPs, IP Pools &amp; Computer Systems</h3>
                            <p class="text-xs text-slate-500">Unblocking automatically clears paired computer-device fingerprint blocks too. Use <strong>Unblock &amp; Whitelist</strong> to keep trusted IPs permanently whitelisted.</p>
                        </div>
                        <span class="text-xs font-bold text-slate-400"><?php echo count($filteredBlocks); ?> of <?php echo count($activeBlocks); ?> Active Rule(s)<?php if ($filter!=='' ) echo ' (filtered)'; ?></span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                <tr>
                                    <th class="px-6 py-3.5">Type</th>
                                    <th class="px-6 py-3.5">Blocked Target</th>
                                    <th class="px-6 py-3.5">Reason &amp; Observed IPs</th>
                                    <th class="px-6 py-3.5">Hits</th>
                                    <th class="px-6 py-3.5">Blocked At</th>
                                    <th class="px-6 py-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <?php if (empty($filteredBlocks)): ?>
                                    <tr><td colspan="6" class="px-6 py-8 text-center text-xs text-slate-400"><?php echo $filter!=='' ? 'No matching blocks for this filter.' : 'No active IP, CIDR pool, or device blocks right now.'; ?></td></tr>
                                <?php else: ?>
                                    <?php foreach ($filteredBlocks as $blk): ?>
                                        <?php
                                            $samples = json_decode((string)($blk['sample_ips'] ?? '[]'), true);
                                            $sampleStr = is_array($samples) && !empty($samples) ? implode(', ', array_slice($samples, 0, 5)) : '';
                                            $canWhitelistRow = in_array($blk['block_type'], ['ip', 'cidr'], true) || ($blk['block_type'] === 'device' && !empty($samples));
                                            $badgeCls = $blk['block_type'] === 'cidr'
                                                ? 'bg-amber-100 text-amber-800'
                                                : ($blk['block_type'] === 'device' ? 'bg-purple-100 text-purple-800' : 'bg-rose-100 text-rose-800');
                                        ?>
                                        <tr class="hover:bg-slate-50/60">
                                            <td class="px-6 py-4">
                                                <span class="px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase <?php echo $badgeCls; ?>">
                                                    <?php echo htmlspecialchars((string)$blk['block_type'], ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="px-6 py-4 font-mono text-xs font-bold text-slate-900">
                                                <?php echo htmlspecialchars((string)$blk['target_value'], ENT_QUOTES, 'UTF-8'); ?>
                                            </td>
                                            <td class="px-6 py-4 text-xs text-slate-600">
                                                <div class="font-semibold text-slate-800"><?php echo htmlspecialchars((string)$blk['reason'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php if ($sampleStr !== ''): ?>
                                                    <div class="text-[11px] font-mono text-slate-400 mt-0.5">Observed IPs: <?php echo htmlspecialchars($sampleStr, ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-6 py-4 font-mono text-xs font-bold text-slate-700"><?php echo (int)$blk['hit_count']; ?></td>
                                            <td class="px-6 py-4 text-xs text-slate-500"><?php echo htmlspecialchars((string)$blk['created_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-4 text-right whitespace-nowrap space-x-1.5">
                                                <?php if ($canWhitelistRow): ?>
                                                    <form method="POST" class="inline">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                        <input type="hidden" name="action" value="unblock_and_whitelist_entry">
                                                        <input type="hidden" name="block_id" value="<?php echo (int)$blk['id']; ?>">
                                                        <button type="submit" class="px-3 py-2 rounded-xl bg-emerald-600 text-white hover:bg-emerald-700 text-xs font-bold transition-colors">
                                                            Unblock &amp; Whitelist
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="unblock_firewall_entry">
                                                    <input type="hidden" name="block_id" value="<?php echo (int)$blk['id']; ?>">
                                                    <button type="submit" class="px-3 py-2 rounded-xl bg-slate-100 text-slate-700 border border-slate-200 hover:bg-slate-200 text-xs font-bold transition-colors">
                                                        Unblock Only
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Blocked Registration Domains -->
                <div id="domains" class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden <?php echo $dimDomains ? 'opacity-60' : ''; ?>">
                    <div class="px-6 py-5 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <h3 class="font-bold text-slate-900">Blocked Registration Domains</h3>
                            <p class="text-xs text-slate-500">Prevent new merchant &amp; sub-account signups from restricted email domains and subdomains (PIN + 2FA required).</p>
                        </div>
                        <span class="text-xs font-bold text-rose-600"><?php echo count($blockedRegistrationDomains); ?> Blocked Domain(s)</span>
                    </div>
                    <div class="p-6 border-b border-slate-100 bg-slate-50/50">
                        <form method="POST" class="grid grid-cols-1 md:grid-cols-[1fr_1fr_auto] gap-3 items-end">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="block_registration_domain">
                            <div>
                                <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1">Domain(s) to Block</label>
                                <input type="text" name="domain_input" required placeholder="e.g. scamdomain.com, @fraudshop.ng"
                                       class="w-full px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl text-xs font-mono focus:border-indigo-500 outline-none">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1">Reason</label>
                                <input type="text" name="domain_reason" maxlength="200" placeholder="e.g. Abusive registration wave / deleted fraud merchant"
                                       class="w-full px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl text-xs focus:border-indigo-500 outline-none">
                            </div>
                            <button type="submit" class="px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold transition-colors">
                                Block Domain
                            </button>
                        </form>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                <tr>
                                    <th class="px-6 py-3.5">Domain</th>
                                    <th class="px-6 py-3.5">Reason / Source</th>
                                    <th class="px-6 py-3.5">Blocked Signups</th>
                                    <th class="px-6 py-3.5">Updated</th>
                                    <th class="px-6 py-3.5 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <?php if (empty($blockedRegistrationDomains)): ?>
                                    <tr><td colspan="5" class="px-6 py-6 text-center text-xs text-slate-400">No domains are currently blocked from registration.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($blockedRegistrationDomains as $bd): ?>
                                        <tr class="hover:bg-slate-50/60">
                                            <td class="px-6 py-4 font-mono text-xs font-bold text-slate-900">@<?php echo htmlspecialchars((string)$bd['domain'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-4 text-xs text-slate-600">
                                                <span class="font-semibold text-slate-800"><?php echo htmlspecialchars((string)$bd['reason'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                <span class="ml-1.5 px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600"><?php echo htmlspecialchars((string)$bd['source'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            </td>
                                            <td class="px-6 py-4 font-mono text-xs font-bold text-rose-600"><?php echo (int)($bd['hit_count'] ?? 0); ?></td>
                                            <td class="px-6 py-4 text-xs text-slate-500"><?php echo htmlspecialchars((string)$bd['updated_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-4 text-right">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="unblock_registration_domain">
                                                    <input type="hidden" name="domain_id" value="<?php echo (int)$bd['id']; ?>">
                                                    <button type="submit" class="px-3 py-1.5 rounded-xl bg-emerald-50 text-emerald-700 hover:bg-emerald-100 text-xs font-bold transition-colors">
                                                        Unblock
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Locked / Suspended Users -->
                <div id="users" class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden <?php echo $dimUsers ? 'opacity-60' : ''; ?>">
                    <div class="px-6 py-5 border-b border-slate-100 flex items-center justify-between">
                        <div>
                            <h3 class="font-bold text-slate-900">Locked &amp; Suspended User Accounts</h3>
                            <p class="text-xs text-slate-500">Reactivate accounts locked by repeated step-up failures or manual suspension (PIN + 2FA required).</p>
                        </div>
                        <span class="text-xs font-bold text-slate-400"><?php echo count($suspendedUsers); ?> User(s)</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                <tr>
                                    <th class="px-6 py-3.5">User</th>
                                    <th class="px-6 py-3.5">Email</th>
                                    <th class="px-6 py-3.5">Role</th>
                                    <th class="px-6 py-3.5 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <?php if (empty($suspendedUsers)): ?>
                                    <tr><td colspan="4" class="px-6 py-6 text-center text-xs text-slate-400">No locked or suspended users.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($suspendedUsers as $su): ?>
                                        <tr class="hover:bg-slate-50/60">
                                            <td class="px-6 py-4 font-bold text-slate-900"><?php echo htmlspecialchars((string)($su['business_name'] ?: 'User #' . $su['id']), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-4 text-xs text-slate-600"><?php echo htmlspecialchars((string)$su['email'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-4 text-xs uppercase font-bold text-slate-500"><?php echo htmlspecialchars((string)$su['role'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-4 text-right">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="unblock_user">
                                                    <input type="hidden" name="target_user_id" value="<?php echo (int)$su['id']; ?>">
                                                    <button type="submit" class="px-3.5 py-2 rounded-xl bg-indigo-50 text-indigo-700 border border-indigo-200 hover:bg-indigo-100 text-xs font-bold transition-colors">
                                                        Unblock User
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Live Security Audit Logs -->
                <div id="audit" class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden <?php echo ($filter!=='' && $filter!=='malware') ? 'opacity-60' : ''; ?>">
                    <div class="px-6 py-5 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div>
                            <h3 class="font-bold text-slate-900">Security Audit &amp; Threat Event Logs</h3>
                            <p class="text-xs text-slate-500">Chronological trail of logins, step-up checks, key rotations, API blocks, whitelist changes, and antivirus detections.</p>
                        </div>
                        <form method="GET" class="flex flex-wrap items-center gap-2">
                            <select name="severity" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
                                <option value="">All Severities</option>
                                <option value="critical" <?php echo $severityFilter === 'critical' ? 'selected' : ''; ?>>Critical</option>
                                <option value="warning" <?php echo $severityFilter === 'warning' ? 'selected' : ''; ?>>Warning</option>
                                <option value="info" <?php echo $severityFilter === 'info' ? 'selected' : ''; ?>>Info</option>
                            </select>
                            <input type="text" name="q" value="<?php echo htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search IP, event, email..." class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs">
                            <button type="submit" class="px-4 py-2 bg-slate-900 text-white rounded-xl text-xs font-bold">Filter</button>
                        </form>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                <tr>
                                    <th class="px-6 py-3.5">Timestamp</th>
                                    <th class="px-6 py-3.5">Severity</th>
                                    <th class="px-6 py-3.5">Event</th>
                                    <th class="px-6 py-3.5">Actor</th>
                                    <th class="px-6 py-3.5">IP Address</th>
                                    <th class="px-6 py-3.5">Details</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <?php if (empty($auditLogs)): ?>
                                    <tr><td colspan="6" class="px-6 py-8 text-center text-slate-400">No matching security events found.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($auditLogs as $log): ?>
                                        <?php
                                            $sev = strtolower((string)$log['severity']);
                                            $sevBadge = $sev === 'critical'
                                                ? 'bg-rose-100 text-rose-800'
                                                : ($sev === 'warning' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700');
                                        ?>
                                        <tr class="hover:bg-slate-50/60">
                                            <td class="px-6 py-3.5 whitespace-nowrap text-slate-500 font-mono"><?php echo htmlspecialchars((string)$log['created_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-3.5">
                                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold uppercase <?php echo $sevBadge; ?>">
                                                    <?php echo htmlspecialchars($sev, ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="px-6 py-3.5 font-mono font-bold text-slate-800"><?php echo htmlspecialchars((string)$log['event_type'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-3.5 text-slate-600">
                                                <?php if (!empty($log['actor_email'])): ?>
                                                    <span class="font-semibold text-slate-800"><?php echo htmlspecialchars((string)$log['actor_email'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                <?php elseif (!empty($log['actor_user_id'])): ?>
                                                    User #<?php echo (int)$log['actor_user_id']; ?>
                                                <?php else: ?>
                                                    <span class="text-slate-400">Anonymous / API</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-6 py-3.5 font-mono text-slate-700"><?php echo htmlspecialchars((string)($log['ip_address'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="px-6 py-3.5 text-slate-600 max-w-md break-words"><?php echo htmlspecialchars((string)$log['details'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </main>
        </div>
    </main>
    <!-- Global Step-Up Bar for all firewall POSTs -->
    <div id="stepupBar" class="fixed bottom-0 left-0 right-0 bg-slate-900 text-white p-3 flex flex-wrap items-center justify-center gap-3 text-xs z-40 border-t border-slate-700">
        <span class="font-bold flex items-center gap-1"><i data-lucide="shield-check" class="w-4 h-4"></i> Firewall Actions Require PIN + 2FA (unlocks 20m):</span>
        <input id="global_stepup_pin" type="password" placeholder="PIN (4-digit)" maxlength="4" class="px-3 py-2 rounded-lg bg-white text-slate-900 w-28">
        <input id="global_stepup_code" type="text" placeholder="OTP 6-digit" maxlength="6" class="px-3 py-2 rounded-lg bg-white text-slate-900 w-32 font-mono">
        <button type="button" id="sendGlobalOtp" class="px-3 py-2 rounded-lg bg-indigo-600 text-white font-bold">Send OTP</button>
        <span class="text-slate-400 text-[11px]">Fill once — attached to every Unblock/Whitelist/Block action. After 1 success, session unlocks for 20 min.</span>
    </div>
    <div style="height:56px"></div>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') lucide.createIcons();
            const pinEl = document.getElementById('global_stepup_pin');
            const codeEl = document.getElementById('global_stepup_code');
            document.getElementById('sendGlobalOtp')?.addEventListener('click', (e)=>{
                const tok = document.querySelector('input[name=csrf_token]')?.value || '';
                e.target.textContent='Sending…';
                fetch('<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>ajax-stepup-otp.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'csrf_token='+encodeURIComponent(tok)}).then(r=>r.json()).then(d=>alert(d.message||'OTP sent')).catch(()=>alert('Failed')).finally(()=>e.target.textContent='Send OTP');
            });
            // Attach PIN+OTP to every firewall POST form on submit
            document.querySelectorAll('form[method="POST"]').forEach(f=>{
                f.addEventListener('submit', (ev)=>{
                    const action = f.querySelector('input[name=action]')?.value || '';
                    const needsStepup = ['unblock_firewall_entry','unblock_and_whitelist_entry','add_ip_whitelist','remove_ip_whitelist','unblock_user','manual_block','block_registration_domain','unblock_registration_domain','purge_all_blocks','purge_all_whitelist','purge_all_devices','purge_all_ips','purge_all_ips_devices','self_rescue_unblock','remove_merchant_watchlist'].includes(action);
                    if (!needsStepup) return;
                    // If form already has its own stepup fields (self-rescue), skip global injection
                    if (f.querySelector('input[name=stepup_pin]') || f.querySelector('input[name=stepup_code]')) return;
                    if (!pinEl.value || !codeEl.value) {
                        ev.preventDefault();
                        alert('Enter your 4-digit Security PIN and 6-digit Google Auth / Email OTP in the bottom bar first. Use “Send OTP” if needed.');
                        pinEl.focus();
                        return;
                    }
                    // inject hidden fields
                    ['stepup_pin','stepup_code'].forEach((n,i)=>{
                        let h = f.querySelector('input[name="'+n+'"]');
                        if (!h) { h=document.createElement('input'); h.type='hidden'; h.name=n; f.appendChild(h); }
                        h.value = i===0 ? pinEl.value : codeEl.value;
                    });
                });
            });
        });
        function sendRescueOtp(btn){ var f=document.getElementById('selfRescueForm'); var tok=f.querySelector('input[name=csrf_token]').value; btn.disabled=true; btn.textContent='Sending…'; fetch('<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>ajax-stepup-otp.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'csrf_token='+encodeURIComponent(tok)}).then(r=>r.json()).then(d=>{ alert(d.message|| (d.status?'OTP sent':'Error')); }).catch(()=>alert('Could not send OTP')).finally(()=>{btn.disabled=false; btn.textContent='Send OTP';}); }
    </script>
</body>
</html>
