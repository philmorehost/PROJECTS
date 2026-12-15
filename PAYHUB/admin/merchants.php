<?php
// php-version/admin/merchants.php
require_once '../includes/functions.php';

if (!isLoggedIn()) redirect('../login.php');

// Handle Exit Impersonation securely before admin check
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'exit_impersonation') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Invalid security token.');
    }
    $origAdminId = (int)($_SESSION['admin_id'] ?? ($_SESSION['admin_user_id'] ?? 0));
    if ($origAdminId > 0) {
        $db = Database::connect();
        $admStmt = $db->prepare("SELECT * FROM users WHERE id = ? AND role = 'admin' AND COALESCE(is_deleted, 0) = 0 AND COALESCE(is_suspended, 0) = 0 LIMIT 1");
        $admStmt->execute([$origAdminId]);
        $admUser = $admStmt->fetch(PDO::FETCH_ASSOC);
        unset($_SESSION['admin_id'], $_SESSION['admin_user_id']);
        if ($admUser) {
            establish_authenticated_session($admUser);
            log_security_event('admin_impersonation_ended', 'Admin exited merchant impersonation.', 'info', (int)$admUser['id']);
            redirect('merchants.php');
        }
    }
    invalidate_current_session();
    redirect('../login.php');
}

if (!isAdmin()) {
    redirect('../login.php');
}

$user = getAuthUser(true);
$pageTitle = 'Merchant Directory - Admin Hub';

$db = Database::connect();
payhub_ensure_firewall_tables();
$error_msg = '';

/**
 * Parses single `merchant_id` or multi-select `merchant_ids` into a clean deduplicated list of positive merchant IDs.
 *
 * @return int[]
 */
$parseSelectedMerchantIds = static function (array $postData): array {
    $ids = [];
    if (isset($postData['merchant_ids'])) {
        $rawList = $postData['merchant_ids'];
        if (is_array($rawList)) {
            foreach ($rawList as $item) {
                $v = (int)$item;
                if ($v > 0) {
                    $ids[] = $v;
                }
            }
        } elseif (is_string($rawList) && trim($rawList) !== '') {
            foreach (preg_split('/[\s,]+/', trim($rawList)) ?: [] as $part) {
                $v = (int)$part;
                if ($v > 0) {
                    $ids[] = $v;
                }
            }
        }
    }
    if (!empty($postData['merchant_id'])) {
        $single = (int)$postData['merchant_id'];
        if ($single > 0) {
            $ids[] = $single;
        }
    }
    return array_values(array_unique($ids));
};

/**
 * Formats a concise human-readable summary of applied Domain / Device / IP blocks after deletion.
 */
$formatBanSummarySuffix = static function (array $banResult): string {
    $parts = [];
    if (!empty($banResult['domains_blocked'])) {
        $parts[] = count($banResult['domains_blocked']) . ' domain(s) blocked (' . implode(', ', array_slice($banResult['domains_blocked'], 0, 4)) . ')';
    }
    if (!empty($banResult['devices_blocked'])) {
        $parts[] = (int)$banResult['devices_blocked'] . ' device vector(s) blocked';
    }
    if (!empty($banResult['ips_blocked'])) {
        $parts[] = count($banResult['ips_blocked']) . ' IP(s) blocked';
    }
    if (!empty($banResult['skipped_notes'])) {
        $parts[] = implode(' ', $banResult['skipped_notes']);
    }
    return !empty($parts) ? (' Security blocks applied: ' . implode('; ', $parts) . '.') : '';
};

// Handle Actions (ALL require valid CSRF token + universal portal PIN & 2FA step-up)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
            $error_msg = "Invalid security token. Please refresh the page and try again.";
        } else {
            $actionName = (string)$_POST['action'];
            $merchantId = (int)($_POST['merchant_id'] ?? 0);

            // Explicit server-side Admin PIN + 2FA step-up defense-in-depth on destructive delete & domain-block mutations
            $destructiveActions = [
                'soft_delete',
                'bulk_soft_delete',
                'permanent_delete',
                'bulk_permanent_delete',
                'terminate_merchant',
                'bulk_terminate_merchant',
                'restore_merchant',
                'bulk_restore_merchants',
                'block_registration_domain',
                'unblock_registration_domain',
            ];
            $stepupPassed = true;
            if (in_array($actionName, $destructiveActions, true)) {
                $stepPin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
                $stepCode = trim((string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? ($_POST['auth_code'] ?? ($_POST['otp_code'] ?? '')))));
                $stepVerdict = verify_admin_stepup($user, $stepPin, $stepCode);
                if (!$stepVerdict['ok']) {
                    $stepupPassed = false;
                    $error_msg = $stepVerdict['error'];
                }
            }

            if (!$stepupPassed) {
                // Error already populated above
            } elseif ($actionName === 'verify_merchant') {
                $status = (int)($_POST['status'] ?? 0);
                $stmt = $db->prepare("UPDATE users SET is_kyc_verified = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$status, $merchantId]);
                log_security_event('merchant_kyc_updated', "Admin updated is_kyc_verified={$status} for merchant #{$merchantId}", 'info', (int)$user['id']);
                $success_msg = "Merchant verification status updated.";
            } elseif ($actionName === 'suspend_merchant') {
                $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
                $stmt = $db->prepare("UPDATE users SET is_suspended = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$status, $merchantId]);
                log_security_event('merchant_suspension_updated', "Admin set is_suspended={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
                $success_msg = $status ? "Merchant account suspended and sessions revoked." : "Merchant account reactivated.";
            } elseif ($actionName === 'toggle_api_access') {
                $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
                $stmt = $db->prepare("UPDATE users SET api_access_enabled = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$status, $merchantId]);
                log_security_event('merchant_api_toggled', "Admin set api_access_enabled={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
                $success_msg = $status ? "Merchant API access enabled." : "Merchant API access turned OFF.";
            } elseif ($actionName === 'toggle_payout_api') {
                $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
                $stmt = $db->prepare("UPDATE users SET payout_api_enabled = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$status, $merchantId]);
                log_security_event('merchant_payout_api_toggled', "Admin set payout_api_enabled={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
                $success_msg = $status ? "Payout via API enabled for merchant." : "Payout via API disabled for merchant (payment collection API unaffected).";
            } elseif ($actionName === 'toggle_force_security_setup') {
                $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
                $stmt = $db->prepare("UPDATE users SET force_security_setup = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$status, $merchantId]);
                log_security_event('merchant_force_security_toggled', "Admin set force_security_setup={$status} for merchant #{$merchantId}", 'info', (int)$user['id']);
                $success_msg = $status ? "Mandatory Security PIN + 2FA setup enforced for merchant." : "Per-merchant mandatory security setup flag cleared.";
            } elseif ($actionName === 'update_fees') {
                $percent = $_POST['fee_percentage'] === '' ? null : (float)$_POST['fee_percentage'];
                $flat = $_POST['fee_flat'] === '' ? null : (float)$_POST['fee_flat'];
                $stmt = $db->prepare("UPDATE users SET fee_percentage = ?, fee_flat = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$percent, $flat, $merchantId]);
                $success_msg = "Merchant custom fees updated.";
            } elseif ($actionName === 'update_details') {
                $biz_name = sanitize($_POST['business_name'] ?? '');
                $email = trim((string)($_POST['email'] ?? ''));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $error_msg = "Please enter a valid email address.";
                } else {
                    $stmt = $db->prepare("UPDATE users SET business_name = ?, email = ? WHERE id = ? AND role = 'merchant'");
                    $stmt->execute([$biz_name, $email, $merchantId]);
                    $success_msg = "Merchant details updated.";
                }
            } elseif ($actionName === 'toggle_payout_review') {
                $status = (int)($_POST['status'] ?? 1) === 1 ? 1 : 0;
                $stmt = $db->prepare("UPDATE users SET require_payout_review = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$status, $merchantId]);
                log_security_event('merchant_payout_review_toggled', "Admin set require_payout_review={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
                $success_msg = "Payout review status updated for merchant.";
            } elseif ($actionName === 'approve_payout_switch') {
                $stmt = $db->prepare("SELECT pending_payout_method, email, business_name FROM users WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$merchantId]);
                $m = $stmt->fetch();
                if ($m && $m['pending_payout_method']) {
                    $new_method = $m['pending_payout_method'];
                    $stmt = $db->prepare("UPDATE users SET payout_method = ?, payout_method_status = 'active', pending_payout_method = NULL WHERE id = ? AND role = 'merchant'");
                    $stmt->execute([$new_method, $merchantId]);
                    log_security_event('merchant_payout_switch_approved', "Admin approved switch to {$new_method} for merchant #{$merchantId}", 'warning', (int)$user['id']);

                    $site_name = getConfig('site_name', 'Payhub');
                    @sendEmail($m['email'], "Payout Method Switch Approved - $site_name", "
                        <h2 style='color: #10b981;'>Request Approved</h2>
                        <p>Hello " . htmlspecialchars((string)$m['business_name'], ENT_QUOTES, 'UTF-8') . ",</p>
                        <p>Your request to switch your payout method to <strong>" . htmlspecialchars(ucfirst((string)$new_method), ENT_QUOTES, 'UTF-8') . "</strong> has been approved.</p>
                    ");
                    $success_msg = "Payout method switch approved for {$m['business_name']}.";
                }
            } elseif ($actionName === 'reject_payout_switch') {
                $stmt = $db->prepare("SELECT payout_method, email, business_name FROM users WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$merchantId]);
                $m = $stmt->fetch();
                if ($m) {
                    $stmt = $db->prepare("UPDATE users SET payout_method_status = 'active', pending_payout_method = NULL WHERE id = ? AND role = 'merchant'");
                    $stmt->execute([$merchantId]);

                    $site_name = getConfig('site_name', 'Payhub');
                    @sendEmail($m['email'], "Payout Method Switch Rejected - $site_name", "
                        <h2 style='color: #ef4444;'>Request Rejected</h2>
                        <p>Hello " . htmlspecialchars((string)$m['business_name'], ENT_QUOTES, 'UTF-8') . ",</p>
                        <p>Your request to change your payout method has been rejected by the administrator.</p>
                    ");
                    $success_msg = "Payout method switch rejected for {$m['business_name']}.";
                }
            } elseif ($actionName === 'impersonate') {
                if ($merchantId > 0 && $merchantId !== (int)$user['id']) {
                    $targetStmt = $db->prepare("SELECT * FROM users WHERE id = ? AND role = 'merchant' AND COALESCE(is_deleted, 0) = 0 LIMIT 1");
                    $targetStmt->execute([$merchantId]);
                    $targetMerchant = $targetStmt->fetch(PDO::FETCH_ASSOC);
                    if ($targetMerchant) {
                        log_security_event('admin_impersonation_started', "Admin #{$user['id']} started impersonating merchant #{$merchantId}", 'warning', (int)$user['id']);
                        establish_authenticated_session($targetMerchant, [
                            'admin_id' => (int)$user['id'],
                            'admin_user_id' => (int)$user['id'],
                        ]);
                        redirect('../merchant/dashboard.php');
                    }
                }
            } elseif ($actionName === 'reset_password') {
                $rawPass = (string)($_POST['password'] ?? '');
                $pwErr = validate_strong_password($rawPass);
                if ($pwErr !== null) {
                    $error_msg = $pwErr;
                } else {
                    $new_pass = password_hash($rawPass, PASSWORD_DEFAULT);
                    $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'merchant'");
                    $stmt->execute([$new_pass, $merchantId]);
                    log_security_event('admin_reset_merchant_password', "Admin reset password for merchant #{$merchantId}", 'warning', (int)$user['id']);
                    $success_msg = "Merchant password has been reset and active sessions invalidated.";
                }
            } elseif ($actionName === 'soft_delete' || $actionName === 'bulk_soft_delete') {
                $targetIds = $parseSelectedMerchantIds($_POST);
                $targetIds = array_values(array_filter($targetIds, static function (int $id) use ($user): bool {
                    return $id > 0 && $id !== (int)$user['id'];
                }));

                if (empty($targetIds)) {
                    $error_msg = "Select at least one merchant account to delete.";
                } else {
                    $ph = implode(',', array_fill(0, count($targetIds), '?'));
                    $selStmt = $db->prepare("SELECT * FROM users WHERE id IN ({$ph}) AND role = 'merchant'");
                    $selStmt->execute($targetIds);
                    $targetRows = $selStmt->fetchAll(PDO::FETCH_ASSOC);

                    if (empty($targetRows)) {
                        $error_msg = "No matching merchant accounts found.";
                    } else {
                        $verifiedIds = array_map(static function (array $r): int {
                            return (int)$r['id'];
                        }, $targetRows);
                        $vPh = implode(',', array_fill(0, count($verifiedIds), '?'));

                        // Apply optional Domain / Device / IP blocks BEFORE completing soft delete
                        $banResult = payhub_apply_merchant_delete_blocks($targetRows, [
                            'block_domain'         => !empty($_POST['block_domain']),
                            'allow_public_domains' => !empty($_POST['allow_public_domains']),
                            'extra_domains'        => (string)($_POST['extra_domains'] ?? ''),
                            'block_device'         => !empty($_POST['block_device']),
                            'block_ip'             => !empty($_POST['block_ip']),
                            'reason'               => trim((string)($_POST['ban_reason'] ?? '')),
                        ], (int)$user['id']);

                        $upd = $db->prepare("UPDATE users SET is_deleted = 1, is_suspended = 1, api_access_enabled = 0, payout_api_enabled = 0 WHERE id IN ({$vPh}) AND role = 'merchant'");
                        $upd->execute($verifiedIds);
                        $affected = count($verifiedIds);

                        $banSuffix = $formatBanSummarySuffix($banResult);
                        log_security_event(
                            $affected > 1 ? 'merchants_bulk_soft_deleted' : 'merchant_soft_deleted',
                            "Admin soft-deleted {$affected} merchant account(s) [" . implode(',', $verifiedIds) . "].{$banSuffix}",
                            'warning',
                            (int)$user['id']
                        );
                        $success_msg = "{$affected} merchant account(s) moved to the deleted list and API access disabled.{$banSuffix}";
                    }
                }
            } elseif ($actionName === 'restore_merchant' || $actionName === 'bulk_restore_merchants') {
                $targetIds = $parseSelectedMerchantIds($_POST);
                if (empty($targetIds)) {
                    $error_msg = "Select at least one deleted merchant account to restore.";
                } else {
                    $ph = implode(',', array_fill(0, count($targetIds), '?'));
                    $stmt = $db->prepare("UPDATE users SET is_deleted = 0, is_suspended = 0 WHERE id IN ({$ph}) AND role = 'merchant'");
                    $stmt->execute($targetIds);
                    $restoredCount = $stmt->rowCount();
                    log_security_event(
                        $restoredCount > 1 ? 'merchants_bulk_restored' : 'merchant_restored',
                        "Admin restored {$restoredCount} merchant account(s) [" . implode(',', $targetIds) . "].",
                        'info',
                        (int)$user['id']
                    );
                    $success_msg = "{$restoredCount} merchant account(s) restored.";
                }
            } elseif ($actionName === 'permanent_delete' || $actionName === 'bulk_permanent_delete' || $actionName === 'terminate_merchant' || $actionName === 'bulk_terminate_merchant') {
                $targetIds = $parseSelectedMerchantIds($_POST);
                $targetIds = array_values(array_filter($targetIds, static function (int $id) use ($user): bool {
                    return $id > 0 && $id !== (int)$user['id'];
                }));

                if (empty($targetIds)) {
                    $error_msg = "Select at least one merchant account to permanently delete.";
                } elseif (isset($_POST['from_delete_modal']) && empty($_POST['confirm_irreversible'])) {
                    $error_msg = "Please confirm irreversible permanent deletion before continuing.";
                } else {
                    $ph = implode(',', array_fill(0, count($targetIds), '?'));
                    $selStmt = $db->prepare("SELECT * FROM users WHERE id IN ({$ph}) AND role = 'merchant'");
                    $selStmt->execute($targetIds);
                    $targetRows = $selStmt->fetchAll(PDO::FETCH_ASSOC);

                    if (empty($targetRows)) {
                        $error_msg = "No matching merchant accounts found for permanent deletion.";
                    } else {
                        // Collect & apply optional Domain / Device / IP blocks BEFORE purging security_user_devices rows
                        $banResult = payhub_apply_merchant_delete_blocks($targetRows, [
                            'block_domain'         => !empty($_POST['block_domain']),
                            'allow_public_domains' => !empty($_POST['allow_public_domains']),
                            'extra_domains'        => (string)($_POST['extra_domains'] ?? ''),
                            'block_device'         => !empty($_POST['block_device']),
                            'block_ip'             => !empty($_POST['block_ip']),
                            'reason'               => trim((string)($_POST['ban_reason'] ?? '')),
                        ], (int)$user['id']);

                        $purgedIds = [];
                        $failedIds = [];
                        foreach ($targetRows as $mRow) {
                            $mId = (int)$mRow['id'];
                            try {
                                if (payhub_permanently_delete_merchant($db, $mId)) {
                                    $purgedIds[] = $mId;
                                } else {
                                    $failedIds[] = $mId;
                                }
                            } catch (\Throwable $delErr) {
                                error_log("[PayHub Permanent Delete #{$mId}] " . $delErr->getMessage());
                                $failedIds[] = $mId;
                            }
                        }

                        $banSuffix = $formatBanSummarySuffix($banResult);
                        if (!empty($purgedIds)) {
                            $purgedCount = count($purgedIds);
                            log_security_event(
                                'merchant_permanently_deleted',
                                "Admin permanently purged {$purgedCount} merchant account(s) [" . implode(',', $purgedIds) . "].{$banSuffix}",
                                'critical',
                                (int)$user['id']
                            );
                            $success_msg = "{$purgedCount} merchant account(s) and associated data permanently deleted.{$banSuffix}";
                            if (!empty($failedIds)) {
                                $error_msg = count($failedIds) . " account(s) could not be purged (#" . implode(', #', $failedIds) . ").";
                            }
                        } else {
                            $error_msg = "Permanent delete could not remove the selected account(s).{$banSuffix}";
                        }
                    }
                }
            } elseif ($actionName === 'block_registration_domain') {
                $rawDomainsInput = trim((string)($_POST['domain_input'] ?? ''));
                $reasonInput = trim((string)($_POST['domain_reason'] ?? ''));
                $allowPub = !empty($_POST['allow_public_provider']);

                if ($rawDomainsInput === '') {
                    $error_msg = "Enter one or more domain names to block from new registrations.";
                } else {
                    $entries = array_values(array_filter(preg_split('/[\s,;]+/', $rawDomainsInput) ?: []));
                    $blockedOk = [];
                    $errorsOut = [];
                    foreach ($entries as $entry) {
                        $res = payhub_block_registration_domain($entry, $reasonInput, (int)$user['id'], 'manual', $allowPub);
                        if ($res['ok'] && !empty($res['domain'])) {
                            $blockedOk[] = $res['domain'];
                        } else {
                            $errorsOut[] = $res['message'];
                        }
                    }
                    $blockedOk = array_values(array_unique($blockedOk));
                    if (!empty($blockedOk)) {
                        log_security_event(
                            'domain_registration_blocked',
                            "Admin blocked new merchant registrations from domain(s): " . implode(', ', $blockedOk),
                            'warning',
                            (int)$user['id']
                        );
                        $success_msg = "Blocked new registrations from: @" . implode(', @', $blockedOk) . " (including all subdomains).";
                    }
                    if (!empty($errorsOut)) {
                        $error_msg = implode(' ', array_values(array_unique($errorsOut)));
                    }
                }
            } elseif ($actionName === 'unblock_registration_domain') {
                $domId = (int)($_POST['domain_id'] ?? 0);
                $removed = $domId > 0 ? payhub_unblock_registration_domain($domId, (int)$user['id']) : null;
                if ($removed) {
                    log_security_event(
                        'domain_registration_unblocked',
                        "Admin unblocked registration domain @{$removed['domain']}",
                        'info',
                        (int)$user['id']
                    );
                    $success_msg = "Registration domain @{$removed['domain']} has been unblocked.";
                } else {
                    $error_msg = "Blocked domain record not found.";
                }
            }
        }
    } catch (\Throwable $postErr) {
        ensure_critical_tables(true);
        error_log('[PayHub Admin Merchants POST] ' . $postErr->getMessage());
        $error_msg = 'Action could not be completed due to a database schema sync. Please try once more.';
    }
}

$initialTab = (string)($_GET['tab'] ?? 'active');
if (!in_array($initialTab, ['active', 'pending_switches', 'deleted'], true)) {
    $initialTab = 'active';
}
$initialSearch = trim((string)($_GET['q'] ?? ''));

$rawMerchants = [];
$fetchAllMerchants = static function (PDO $dbConn): array {
    $stmt = $dbConn->query("SELECT m.*, p.business_name as parent_name FROM users m LEFT JOIN users p ON m.parent_id = p.id WHERE m.role = 'merchant' ORDER BY m.created_at DESC");
    return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
};

try {
    $rawMerchants = $fetchAllMerchants($db);
} catch (\Throwable $queryErr) {
    ensure_critical_tables(true);
    try {
        $rawMerchants = $fetchAllMerchants($db);
    } catch (\Throwable $fallbackErr) {
        error_log('[PayHub Admin Merchants Query] ' . $fallbackErr->getMessage());
        try {
            $rawMerchants = $db->query("SELECT * FROM users WHERE role = 'merchant' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $innerErr) {
            $rawMerchants = [];
        }
    }
}

// Precollect non-sensitive domain / IP / device counts per merchant for the Delete & Anti-Abuse Modal
$banSummaryMap = [];
try {
    $collected = payhub_collect_merchants_ban_targets($rawMerchants);
    $banSummaryMap = $collected['per_merchant'] ?? [];
} catch (\Throwable $e) {
    $banSummaryMap = [];
}

// Fetch active blocked registration domains for standalone management modal
$blockedDomainsRows = [];
try {
    $bdStmt = $db->query("SELECT id, domain, reason, source, hit_count, created_at, updated_at FROM security_blocked_domains WHERE is_active = 1 ORDER BY updated_at DESC");
    $blockedDomainsRows = $bdStmt ? $bdStmt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (\Throwable $e) {
    $blockedDomainsRows = [];
}

// Project ONLY safe non-sensitive display fields for instant client-side search & responsive pagination
$merchantDirectoryPayload = [];
foreach ($rawMerchants as $row) {
    $mId = (int)$row['id'];
    $kycVal = (int)($row['is_kyc_verified'] ?? 0);
    $kycLabel = $kycVal === 1 ? 'Verified' : ($kycVal === 2 ? 'Submitted' : 'Pending');
    $suspended = ((int)($row['is_suspended'] ?? 0) === 1);
    $deleted = ((int)($row['is_deleted'] ?? 0) === 1);
    $parentId = !empty($row['parent_id']) ? (int)$row['parent_id'] : null;
    $parentName = (string)($row['parent_name'] ?? '');
    $createdAt = (string)($row['created_at'] ?? '');
    $createdTs = $createdAt !== '' ? strtotime($createdAt) : false;

    $feePct = ($row['fee_percentage'] ?? null) !== null && $row['fee_percentage'] !== '' ? (string)$row['fee_percentage'] : null;
    $feeFlat = ($row['fee_flat'] ?? null) !== null && $row['fee_flat'] !== '' ? (string)$row['fee_flat'] : null;
    $walletRaw = (float)($row['wallet_balance'] ?? 0);
    $walletFormatted = formatCurrency($walletRaw);

    $bizName = (string)($row['business_name'] ?? '');
    $emailStr = (string)($row['email'] ?? '');
    $phoneStr = (string)($row['phone_number'] ?? '');
    $countryStr = (string)($row['country'] ?? '');
    $rcNum = (string)($row['rc_number'] ?? ($row['registration_number'] ?? ($row['bn_number'] ?? '')));

    $mBan = $banSummaryMap[$mId] ?? [
        'custom_domains' => [],
        'public_domains' => [],
        'ips'            => [],
        'devices'        => [],
    ];

    $searchBlob = strtolower(implode(' ', [
        '#' . $mId,
        (string)$mId,
        $bizName,
        $emailStr,
        $parentName,
        $parentId ? 'sub-account subaccount' : 'main account',
        $kycLabel,
        $suspended ? 'suspended' : 'active',
        $phoneStr,
        $countryStr,
        $rcNum,
        implode(' ', $mBan['ips']),
    ]));

    $merchantDirectoryPayload[] = [
        'id'                    => $mId,
        'business_name'         => $bizName !== '' ? $bizName : ('Merchant #' . $mId),
        'email'                 => $emailStr,
        'parent_id'             => $parentId,
        'parent_name'           => $parentName,
        'created_label'         => $createdTs ? date('M d, Y', $createdTs) : ($createdAt ?: '—'),
        'is_kyc_verified'       => $kycVal,
        'kyc_label'             => $kycLabel,
        'is_suspended'          => $suspended ? 1 : 0,
        'is_deleted'            => $deleted ? 1 : 0,
        'require_payout_review' => ((int)($row['require_payout_review'] ?? 1) === 1) ? 1 : 0,
        'api_access_enabled'    => ((int)($row['api_access_enabled'] ?? 1) === 1) ? 1 : 0,
        'payout_api_enabled'    => ((int)($row['payout_api_enabled'] ?? 0) === 1) ? 1 : 0,
        'fee_percentage'        => $feePct,
        'fee_flat'              => $feeFlat,
        'payout_method_status'  => (string)($row['payout_method_status'] ?? 'active'),
        'pending_payout_method' => ucfirst((string)($row['pending_payout_method'] ?? 'manual')),
        'custom_domains'        => array_values($mBan['custom_domains']),
        'public_domains'        => array_values($mBan['public_domains']),
        'ip_count'              => count($mBan['ips']),
        'ips_preview'           => array_slice($mBan['ips'], 0, 5),
        'wallet_balance'        => $walletRaw,
        'wallet_balance_formatted' => $walletFormatted,
        'device_count'          => count($mBan['devices']),
        'search_blob'           => $searchBlob,
    ];
}

$totalWalletActive = 0.0;
$totalWalletAll = 0.0;
foreach ($merchantDirectoryPayload as $mp) {
    $totalWalletAll += (float)$mp['wallet_balance'];
    if ((int)($mp['is_deleted'] ?? 0) === 0) {
        $totalWalletActive += (float)$mp['wallet_balance'];
    }
}
$totalWalletActiveFormatted = formatCurrency($totalWalletActive);
$totalWalletAllFormatted = formatCurrency($totalWalletAll);

$csrfVal = csrf_token();

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data="merchantDirectoryController()">
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8" x-ref="directoryScroller">
            <div class="max-w-7xl mx-auto">
                <?php if (!empty($success_msg)): ?>
                    <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium text-sm">
                        <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>
                <?php if (!empty($error_msg)): ?>
                    <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium text-sm">
                        <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <!-- Header & Instant Tabs + Domain Blocklist Manager Button -->
                <div class="mb-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-slate-900">Merchant Directory</h1>
                        <div class="flex flex-wrap items-center gap-4 sm:gap-6 mt-3 border-b border-slate-200/80">
                            <button type="button" @click="setTab('active')"
                                    :class="currentTab === 'active' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'"
                                    class="text-xs sm:text-sm font-bold pb-2.5 inline-flex items-center gap-2 transition-colors">
                                <span>Active Merchants</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold"
                                      :class="currentTab === 'active' ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500'"
                                      x-text="tabCounts.active"></span>
                            </button>
                            <button type="button" @click="setTab('pending_switches')"
                                    :class="currentTab === 'pending_switches' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'"
                                    class="text-xs sm:text-sm font-bold pb-2.5 inline-flex items-center gap-2 transition-colors">
                                <span>Pending Switches</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold"
                                      :class="tabCounts.pending_switches > 0 ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'"
                                      x-text="tabCounts.pending_switches"></span>
                            </button>
                            <button type="button" @click="setTab('deleted')"
                                    :class="currentTab === 'deleted' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'"
                                    class="text-xs sm:text-sm font-bold pb-2.5 inline-flex items-center gap-2 transition-colors">
                                <span>Deleted Accounts</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold"
                                      :class="currentTab === 'deleted' ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-500'"
                                      x-text="tabCounts.deleted"></span>
                            </button>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2.5 self-start md:self-auto">
                        <button type="button"
                                x-show="filteredMerchants.length > 0"
                                @click="toggleSelectPage(!areAllPageSelected)"
                                :class="selectedIds.length > 0 ? 'bg-indigo-600 text-white hover:bg-indigo-700 ring-2 ring-indigo-500/25' : 'bg-white text-slate-800 border border-slate-300 hover:border-indigo-500 hover:text-indigo-700'"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold transition-all shadow-sm">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="3" rx="4"/><path d="m9 12 2 2 4-4"/></svg>
                            <span x-text="areAllPageSelected ? 'Unselect Page' : 'Select Multiple'"></span>
                            <span x-show="selectedIds.length > 0"
                                  x-cloak
                                  class="px-1.5 py-0.5 rounded-full text-[10px] font-extrabold bg-white/20 text-white"
                                  x-text="selectedIds.length"></span>
                        </button>
                        <button type="button"
                                @click="showDomainModal = true"
                                class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold hover:bg-slate-800 transition-all shadow-sm">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-rose-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                            <span>Blocked Domains</span>
                            <span class="px-1.5 py-0.5 rounded-full text-[10px] font-extrabold bg-white/15 text-white"><?php echo count($blockedDomainsRows); ?></span>
                        </button>
                        <div x-show="currentTab === 'active'" class="text-xs text-slate-500 bg-slate-100 px-3.5 py-2 rounded-xl font-medium">
                            Empty fee fields revert to Global Platform Fees
                        </div>
                    </div>
                </div>

                <!-- Automated Instant Search & Filter Bar (Zero Page Reload) -->
                <div class="mb-4 bg-white p-4 rounded-2xl border border-slate-200 shadow-sm">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-[minmax(260px,1fr)_165px_165px_135px] gap-3 items-center">
                        <div class="relative sm:col-span-2 lg:col-span-1">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            <input type="search"
                                   x-ref="merchantSearchInput"
                                   x-model="searchQuery"
                                   @input="onFilterChange()"
                                   @keydown.escape="searchQuery = ''; onFilterChange()"
                                   aria-label="Search merchants automatically"
                                   placeholder="Type to search business name, email, #ID, parent, phone, IP..."
                                   class="w-full pl-10 pr-9 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm text-slate-900 placeholder:text-slate-400 focus:bg-white focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/15 outline-none transition-all">
                            <button type="button"
                                    x-show="searchQuery !== ''"
                                    x-cloak
                                    @click="searchQuery = ''; onFilterChange(); $refs.merchantSearchInput.focus()"
                                    aria-label="Clear search"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 rounded-full text-slate-400 hover:text-slate-700 hover:bg-slate-200/70 transition-colors">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                            </button>
                        </div>

                        <select x-model="kycFilter" @change="onFilterChange()" aria-label="Filter by KYC status"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:bg-white focus:border-indigo-500 outline-none">
                            <option value="">All KYC Statuses</option>
                            <option value="1">KYC Verified</option>
                            <option value="2">KYC Submitted</option>
                            <option value="0">KYC Pending</option>
                        </select>

                        <select x-model="statusFilter" @change="onFilterChange()" aria-label="Filter by account status"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:bg-white focus:border-indigo-500 outline-none">
                            <option value="">All Account States</option>
                            <option value="active">Active Only</option>
                            <option value="suspended">Suspended Only</option>
                        </select>

                        <select x-model.number="perPage" @change="onFilterChange()" aria-label="Merchants per page"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:bg-white focus:border-indigo-500 outline-none">
                            <option :value="10">10 / page</option>
                            <option :value="25">25 / page</option>
                            <option :value="50">50 / page</option>
                            <option :value="100">100 / page</option>
                        </select>
                    </div>
                    <!-- Admin Wallet Portfolio Totals (accurate live wallet_balance, admin-only) -->
                    <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="rounded-2xl border border-emerald-200 bg-emerald-50/60 px-4 py-3 flex items-center justify-between">
                            <div>
                                <p class="text-[10px] font-extrabold uppercase tracking-wider text-emerald-700">Active Merchants Wallet Total</p>
                                <p class="text-sm font-extrabold text-emerald-900 mt-1" x-text="formatNaira(tabWalletTotal)"></p>
                                <p class="text-[11px] text-emerald-700/70 mt-1" x-text="tabCounts.active + ' active merchant(s)'"></p>
                            </div>
                            <div class="w-9 h-9 rounded-xl bg-emerald-600 text-white flex items-center justify-center shrink-0">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/></svg>
                            </div>
                        </div>
                        <div class="rounded-2xl border border-indigo-200 bg-indigo-50/60 px-4 py-3 flex items-center justify-between">
                            <div>
                                <p class="text-[10px] font-extrabold uppercase tracking-wider text-indigo-700">Filtered Wallet Total (search & tab)</p>
                                <p class="text-sm font-extrabold text-indigo-900 mt-1" x-text="formatNaira(filteredWalletTotal)"></p>
                                <p class="text-[11px] text-indigo-700/70 mt-1" x-text="filteredMerchants.length + ' matching · page ' + safePage + '/' + totalPages"></p>
                            </div>
                            <div class="w-9 h-9 rounded-xl bg-indigo-600 text-white flex items-center justify-center shrink-0">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                            </div>
                        </div>
                        <div class="rounded-2xl border border-slate-200 bg-white px-4 py-3 flex items-center justify-between">
                            <div>
                                <p class="text-[10px] font-extrabold uppercase tracking-wider text-slate-500">All Merchants Portfolio (incl. deleted)</p>
                                <p class="text-sm font-extrabold text-slate-900 mt-1"><?php echo htmlspecialchars($totalWalletAllFormatted, ENT_QUOTES, 'UTF-8'); ?></p>
                                <p class="text-[11px] text-slate-500 mt-1"><?php echo count($merchantDirectoryPayload); ?> total record(s) · live DB wallet_balance</p>
                            </div>
                            <div class="w-9 h-9 rounded-xl bg-slate-900 text-white flex items-center justify-center shrink-0">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                            </div>
                        </div>
                    </div>
                    <p class="mt-2 text-[11px] text-slate-400">Wallet balances are read live from <code class="font-mono bg-slate-100 px-1 rounded">users.wallet_balance</code> (source of truth updated atomically with <code class="font-mono bg-slate-100 px-1 rounded">ledger</code> entries) — visible only to verified admins on this page.</p>
                </div>

                <!-- Always-Visible Multi-Select & Bulk Delete Command Bar -->
                <div x-show="filteredMerchants.length > 0"
                     x-ref="bulkToolbar"
                     :class="selectedIds.length > 0 ? 'bg-slate-900 text-white border-slate-800 shadow-lg' : 'bg-white text-slate-800 border-slate-200 shadow-sm'"
                     class="mb-5 p-3.5 sm:p-4 rounded-2xl border transition-all flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2.5 sm:gap-3">
                        <button type="button"
                                role="checkbox"
                                :aria-checked="areAllPageSelected ? 'true' : 'false'"
                                @click="toggleSelectPage(!areAllPageSelected)"
                                :class="selectedIds.length > 0 ? 'bg-white/10 hover:bg-white/15 text-white border-white/20' : 'bg-slate-50 hover:bg-indigo-50 text-slate-800 border-slate-300'"
                                class="inline-flex items-center gap-2.5 px-3 py-2 rounded-xl border text-xs font-extrabold transition-colors cursor-pointer">
                            <span class="w-4 h-4 rounded flex items-center justify-center border-2 transition-colors shrink-0"
                                  :class="areAllPageSelected ? 'bg-indigo-600 border-indigo-600 text-white' : (selectedIds.length > 0 ? 'border-slate-300 bg-slate-800' : 'border-slate-400 bg-white')">
                                <svg x-show="areAllPageSelected" xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                            </span>
                            <span x-text="areAllPageSelected ? ('Unselect Page (' + paginatedMerchants.length + ')') : ('Select Page (' + paginatedMerchants.length + ')')"></span>
                        </button>

                        <button type="button"
                                x-show="filteredMerchants.length > paginatedMerchants.length && selectedIds.length < filteredMerchants.length"
                                @click="selectAllFiltered()"
                                :class="selectedIds.length > 0 ? 'bg-indigo-500/20 hover:bg-indigo-500/30 text-indigo-200 border-indigo-400/30' : 'bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border-indigo-200'"
                                class="px-3 py-2 rounded-xl border text-xs font-extrabold transition-colors"
                                x-text="'Select All (' + filteredMerchants.length + ')'"></button>

                        <button type="button"
                                x-show="selectedIds.length > 0"
                                x-cloak
                                @click="clearSelection()"
                                class="px-3 py-2 rounded-xl bg-white/10 hover:bg-white/20 text-slate-200 text-xs font-bold transition-colors">
                            Clear Selection
                        </button>

                        <span class="text-xs font-bold px-2.5 py-1 rounded-full"
                              :class="selectedIds.length > 0 ? 'bg-indigo-500/25 border border-indigo-400/30 text-indigo-200' : 'bg-slate-100 text-slate-500'"
                              x-text="selectedIds.length > 0 ? (selectedIds.length + ' merchant(s) selected — ready for bulk action') : 'Tick checkboxes below (Shift+Click for range) to delete multiple merchants'"></span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <template x-if="currentTab !== 'deleted'">
                            <div class="flex flex-wrap items-center gap-2">
                                <button type="button"
                                        :disabled="selectedIds.length === 0"
                                        :title="selectedIds.length === 0 ? 'Tick one or more merchants below first' : 'Soft-delete selected merchants'"
                                        @click="openDeleteModal('soft', selectedIds)"
                                        :class="selectedIds.length > 0 ? 'bg-amber-500 hover:bg-amber-600 text-slate-950 shadow-sm cursor-pointer' : 'bg-slate-100 text-slate-400 border border-slate-200 cursor-not-allowed'"
                                        class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all inline-flex items-center gap-1.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                                    <span x-text="selectedIds.length > 0 ? ('Delete Selected (' + selectedIds.length + ')') : 'Delete Selected'"></span>
                                </button>
                                <button type="button"
                                        :disabled="selectedIds.length === 0"
                                        :title="selectedIds.length === 0 ? 'Tick one or more merchants below first' : 'Permanently delete selected merchants'"
                                        @click="openDeleteModal('permanent', selectedIds)"
                                        :class="selectedIds.length > 0 ? 'bg-rose-600 hover:bg-rose-700 text-white shadow-sm cursor-pointer' : 'bg-rose-50/70 text-rose-300 border border-rose-200/70 cursor-not-allowed'"
                                        class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all inline-flex items-center gap-1.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10 11v6"/><path d="M14 11v6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                    <span x-text="selectedIds.length > 0 ? ('Delete Permanently (' + selectedIds.length + ')') : 'Delete Permanently'"></span>
                                </button>
                                <button type="button"
                                        :disabled="selectedIds.length === 0"
                                        :title="selectedIds.length === 0 ? 'Tick merchants first, then permanently delete AND block their domain, device and IP so PayHub never loads for them again' : 'Permanently delete AND block domain, device & IP — PayHub will no longer load for them (403 Forbidden)'"
                                        @click="openDeleteModal('permanent', selectedIds, true)"
                                        :class="selectedIds.length > 0 ? 'bg-slate-950 hover:bg-black text-white border border-rose-500/50 shadow-md shadow-rose-500/10 cursor-pointer' : 'bg-slate-800/40 text-slate-300 border border-slate-600 cursor-not-allowed'"
                                        class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all inline-flex items-center gap-1.5 border">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 text-rose-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>
                                    <span x-text="selectedIds.length > 0 ? ('Delete Permanently & Block Domain/Device/IP (' + selectedIds.length + ')') : 'Delete Permanently & Block Domain/Device/IP'"></span>
                                </button>
                            </div>
                        </template>

                        <template x-if="currentTab === 'deleted'">
                            <div class="flex flex-wrap items-center gap-2">
                                <form method="POST" class="inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="bulk_restore_merchants">
                                    <input type="hidden" name="merchant_ids" :value="selectedIds.join(',')">
                                    <button type="submit"
                                            :disabled="selectedIds.length === 0"
                                            :class="selectedIds.length > 0 ? 'bg-emerald-600 hover:bg-emerald-700 text-white shadow-sm cursor-pointer' : 'bg-slate-100 text-slate-400 border border-slate-200 cursor-not-allowed'"
                                            class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all">
                                        <span x-text="selectedIds.length > 0 ? ('Restore Selected (' + selectedIds.length + ')') : 'Restore Selected'"></span>
                                    </button>
                                </form>
                                <button type="button"
                                        :disabled="selectedIds.length === 0"
                                        @click="openDeleteModal('permanent', selectedIds)"
                                        :class="selectedIds.length > 0 ? 'bg-rose-600 hover:bg-rose-700 text-white shadow-sm cursor-pointer' : 'bg-rose-50/70 text-rose-300 border border-rose-200/70 cursor-not-allowed'"
                                        class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all inline-flex items-center gap-1.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10 11v6"/><path d="M14 11v6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                    <span x-text="selectedIds.length > 0 ? ('Permanently Delete Selected (' + selectedIds.length + ')') : 'Permanently Delete Selected'"></span>
                                </button>
                            </div>
                        </template>
                    </div>
                </div>

                <!-- Directory Card (Desktop Table + Mobile Responsive Cards + Responsive Pagination) -->
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">

                    <!-- Empty State -->
                    <template x-if="filteredMerchants.length === 0">
                        <div class="px-6 py-16 text-center">
                            <div class="w-12 h-12 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mx-auto mb-3">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            </div>
                            <p class="text-sm font-bold text-slate-800">No matching merchants found</p>
                            <p class="text-xs text-slate-500 mt-1">Try adjusting your search keywords or status filters.</p>
                            <button type="button"
                                    x-show="hasActiveFilters"
                                    @click="resetFilters()"
                                    class="mt-4 px-4 py-2 rounded-xl bg-indigo-50 text-indigo-700 text-xs font-bold hover:bg-indigo-100 transition-colors">
                                Clear Search &amp; Filters
                            </button>
                        </div>
                    </template>

                    <!-- Desktop / Tablet Table View (md and up) -->
                    <div class="hidden md:block overflow-x-auto" x-show="filteredMerchants.length > 0">
                        <table class="w-full text-left">
                            <thead>
                                <tr class="bg-slate-50/70 border-b border-slate-100">
                                    <th class="pl-5 pr-3 py-4 w-24">
                                        <button type="button"
                                                role="checkbox"
                                                :aria-checked="areAllPageSelected ? 'true' : 'false'"
                                                aria-label="Select all merchants on this page"
                                                @click="toggleSelectPage(!areAllPageSelected)"
                                                class="inline-flex items-center gap-2 text-xs font-bold text-slate-600 hover:text-indigo-700 uppercase cursor-pointer select-none">
                                            <span class="w-5 h-5 rounded-md border-2 flex items-center justify-center transition-all shadow-sm shrink-0"
                                                  :class="areAllPageSelected ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-slate-400 hover:border-indigo-500'">
                                                <svg x-show="areAllPageSelected" xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                                            </span>
                                            <span>Select</span>
                                        </button>
                                    </th>
                                    <th class="px-4 py-4 text-xs font-bold text-slate-500 uppercase">Business Name</th>
                                    <th class="hidden lg:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Type</th>
                                    <th class="hidden xl:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Joined On</th>
                                    <th class="px-5 py-4 text-xs font-bold text-slate-500 uppercase">KYC Status</th>
                                    <th class="px-5 py-4 text-xs font-bold text-slate-500 uppercase">Account Status</th>
                                    <th class="hidden lg:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Payout &amp; API</th>
                                    <th class="hidden xl:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Custom Fees</th>
                                    <th class="px-5 py-4 text-xs font-bold text-slate-500 uppercase">Wallet Balance</th>
                                    <th x-show="currentTab === 'pending_switches'" class="px-5 py-4 text-xs font-bold text-slate-500 uppercase">Switch Request</th>
                                    <th class="px-6 py-4 text-xs font-bold text-slate-500 uppercase text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <template x-for="m in paginatedMerchants" :key="'row-' + m.id">
                                    <tr class="hover:bg-slate-50/50 transition-colors"
                                        :class="isSelected(m.id) ? 'bg-indigo-50/60' : ''">
                                        <td class="pl-5 pr-3 py-4 align-middle">
                                            <button type="button"
                                                    role="checkbox"
                                                    :aria-checked="isSelected(m.id) ? 'true' : 'false'"
                                                    :aria-label="'Select ' + m.business_name"
                                                    @click="toggleMerchantSelection(m.id, $event)"
                                                    class="inline-flex items-center gap-2 py-1 pr-2 rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500/30 cursor-pointer select-none group">
                                                <span class="w-5 h-5 rounded-md border-2 flex items-center justify-center transition-all shadow-sm shrink-0"
                                                      :class="isSelected(m.id) ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-slate-400 group-hover:border-indigo-500'">
                                                    <svg x-show="isSelected(m.id)" xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                                                </span>
                                                <span class="text-[11px] font-bold"
                                                      :class="isSelected(m.id) ? 'text-indigo-700' : 'text-slate-400 group-hover:text-slate-700'"
                                                      x-text="'#' + m.id"></span>
                                            </button>
                                        </td>
                                        <td class="px-4 py-4">
                                            <div class="font-bold text-slate-900" x-text="m.business_name"></div>
                                            <div class="text-xs text-slate-500" x-text="m.email"></div>
                                        </td>
                                        <td class="hidden lg:table-cell px-5 py-4">
                                            <template x-if="m.parent_id">
                                                <div class="flex flex-col">
                                                    <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase bg-purple-100 text-purple-700 w-fit">Sub-account</span>
                                                    <span class="text-[10px] text-slate-400 mt-1" x-text="'Main: ' + (m.parent_name || ('#' + m.parent_id))"></span>
                                                </div>
                                            </template>
                                            <template x-if="!m.parent_id">
                                                <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase bg-blue-100 text-blue-700">Main Account</span>
                                            </template>
                                        </td>
                                        <td class="hidden xl:table-cell px-5 py-4 text-sm font-medium text-slate-500 whitespace-nowrap" x-text="m.created_label"></td>
                                        <td class="px-5 py-4">
                                            <span class="px-2.5 py-1 rounded-full text-xs font-bold"
                                                  :class="m.is_kyc_verified === 1 ? 'bg-emerald-100 text-emerald-700' : (m.is_kyc_verified === 2 ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-700')"
                                                  x-text="m.kyc_label"></span>
                                        </td>
                                        <td class="px-5 py-4">
                                            <span class="px-2.5 py-1 rounded-full text-xs font-bold"
                                                  :class="m.is_suspended ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700'"
                                                  x-text="m.is_suspended ? 'Suspended' : 'Active'"></span>
                                        </td>
                                        <td class="hidden lg:table-cell px-5 py-4">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_payout_review">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <input type="hidden" name="status" :value="m.require_payout_review ? 0 : 1">
                                                    <button type="submit"
                                                            class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all"
                                                            :class="m.require_payout_review ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-400'"
                                                            x-text="m.require_payout_review ? 'Review ON' : 'Review OFF'"></button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_api_access">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <input type="hidden" name="status" :value="m.api_access_enabled ? 0 : 1">
                                                    <button type="submit"
                                                            title="Toggle Merchant Payment API Access"
                                                            class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all"
                                                            :class="m.api_access_enabled ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'"
                                                            x-text="m.api_access_enabled ? 'API: ON' : 'API: OFF'"></button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_payout_api">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <input type="hidden" name="status" :value="m.payout_api_enabled ? 0 : 1">
                                                    <button type="submit"
                                                            title="Toggle Payout via API for this merchant"
                                                            class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all"
                                                            :class="m.payout_api_enabled ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500'"
                                                            x-text="m.payout_api_enabled ? 'Payout API: ON' : 'Payout API: OFF'"></button>
                                                </form>
                                            </div>
                                        </td>
                                        <td class="hidden xl:table-cell px-5 py-4 text-sm whitespace-nowrap">
                                            <template x-if="m.fee_percentage !== null">
                                                <span class="text-indigo-600 font-bold" x-text="m.fee_percentage + '% + ' + (m.fee_flat || 0)"></span>
                                            </template>
                                            <template x-if="m.fee_percentage === null">
                                                <span class="text-slate-400 italic">Global Default</span>
                                            </template>
                                            <button type="button" @click="openFeesModal(m)" class="ml-2 text-slate-400 hover:text-indigo-600 align-middle" title="Edit Custom Fees">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 inline" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" x2="5" y1="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg>
                                            </button>
                                        </td>
                                        <td class="px-5 py-4 whitespace-nowrap">
                                            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-bold border"
                                                  :class="m.wallet_balance > 0 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : (m.wallet_balance < 0 ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-slate-50 text-slate-500 border-slate-200')"
                                                  x-text="m.wallet_balance_formatted"></span>
                                        </td>
                                        <td x-show="currentTab === 'pending_switches'" class="px-5 py-4">
                                            <span class="text-[10px] font-bold text-amber-600 uppercase" x-text="'Switching to ' + m.pending_payout_method"></span>
                                        </td>
                                        <td class="px-6 py-4 text-right">
                                            <div class="inline-flex items-center justify-end gap-2">
                                                <template x-if="currentTab === 'pending_switches'">
                                                    <div class="flex gap-2">
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="approve_payout_switch">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="px-3 py-1.5 bg-emerald-100 text-emerald-700 rounded-lg text-[10px] font-bold hover:bg-emerald-200 transition-all">Approve</button>
                                                        </form>
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="reject_payout_switch">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="px-3 py-1.5 bg-rose-100 text-rose-700 rounded-lg text-[10px] font-bold hover:bg-rose-200 transition-all">Reject</button>
                                                        </form>
                                                    </div>
                                                </template>

                                                <template x-if="currentTab === 'active'">
                                                    <div class="flex items-center gap-1.5">
                                                        <a :href="'transaction-history.php?merchant_id=' + m.id" class="p-2 bg-slate-50 text-slate-500 hover:text-emerald-600 hover:bg-emerald-50 rounded-lg transition-all" title="View Transaction History & Reports">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
                                                        </a>
                                                        <button type="button" @click="openEditModal(m)" class="p-2 bg-slate-50 text-slate-500 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition-all" title="Edit Details">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.376 3.622a1 1 0 0 1 3.002 3.002L7.368 18.635a2 2 0 0 1-.855.506l-2.872.838a.5.5 0 0 1-.62-.62l.838-2.872a2 2 0 0 1 .506-.854z"/></svg>
                                                        </button>
                                                        <button type="button" @click="openResetModal(m)" class="p-2 bg-slate-50 text-slate-500 hover:text-amber-600 hover:bg-amber-50 rounded-lg transition-all" title="Reset Password">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>
                                                        </button>
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="suspend_merchant">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <input type="hidden" name="status" :value="m.is_suspended ? 0 : 1">
                                                            <button type="submit"
                                                                    class="p-2 bg-slate-50 rounded-lg transition-all"
                                                                    :class="m.is_suspended ? 'text-emerald-600 hover:bg-emerald-50' : 'text-rose-400 hover:bg-rose-50'"
                                                                    :title="m.is_suspended ? 'Unsuspend' : 'Suspend'">
                                                                <template x-if="m.is_suspended">
                                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="6 3 20 12 6 21 6 3"/></svg>
                                                                </template>
                                                                <template x-if="!m.is_suspended">
                                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="14" y="4" width="4" height="16" rx="1"/><rect x="6" y="4" width="4" height="16" rx="1"/></svg>
                                                                </template>
                                                            </button>
                                                        </form>
                                                        <button type="button" @click="impersonate(m.id)" class="p-2 bg-slate-50 text-indigo-600 hover:text-indigo-800 hover:bg-indigo-50 rounded-lg transition-all" title="Login as Merchant">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" x2="3" y1="12" y2="12"/></svg>
                                                        </button>
                                                        <button type="button"
                                                                @click="openDeleteModal('soft', [m.id])"
                                                                class="p-2 bg-slate-50 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-all"
                                                                title="Delete / Block Domain, Device & IP">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                                                        </button>
                                                        <button type="button"
                                                                @click="openDeleteModal('permanent', [m.id], true)"
                                                                class="p-2 bg-slate-50 text-slate-400 hover:text-rose-700 hover:bg-rose-100 rounded-lg transition-all"
                                                                title="Securely Permanently Terminate Merchant Account (Wipe Everything) & Ban Domain, Device & IP Pool (/24)">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-rose-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>
                                                        </button>
                                                    </div>
                                                </template>

                                                <template x-if="currentTab === 'deleted'">
                                                    <div class="flex items-center gap-3">
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="restore_merchant">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="text-emerald-600 font-bold text-xs hover:underline">Restore</button>
                                                        </form>
                                                        <button type="button"
                                                                @click="openDeleteModal('permanent', [m.id])"
                                                                class="text-red-600 font-bold text-xs hover:underline">
                                                            Delete Permanently
                                                        </button>
                                                    </div>
                                                </template>
                                            </div>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    <!-- Mobile Responsive Card List (< md) -->
                    <div class="md:hidden divide-y divide-slate-100" x-show="filteredMerchants.length > 0">
                        <div class="px-4 py-3 bg-slate-50/90 flex items-center justify-between text-xs">
                            <button type="button"
                                    role="checkbox"
                                    :aria-checked="areAllPageSelected ? 'true' : 'false'"
                                    @click="toggleSelectPage(!areAllPageSelected)"
                                    class="inline-flex items-center gap-2.5 font-extrabold text-slate-700 cursor-pointer select-none">
                                <span class="w-5 h-5 rounded-md border-2 flex items-center justify-center transition-all shadow-sm shrink-0"
                                      :class="areAllPageSelected ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-slate-400'">
                                    <svg x-show="areAllPageSelected" xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                                </span>
                                <span x-text="areAllPageSelected ? 'Unselect page' : 'Select all on page'"></span>
                            </button>
                            <span class="px-2.5 py-0.5 rounded-full font-extrabold"
                                  :class="selectedIds.length > 0 ? 'bg-indigo-100 text-indigo-700' : 'text-slate-400'"
                                  x-text="selectedIds.length + ' selected'"></span>
                        </div>
                        <template x-for="m in paginatedMerchants" :key="'card-' + m.id">
                            <div class="p-4 space-y-3.5 transition-colors" :class="isSelected(m.id) ? 'bg-indigo-50/50' : ''">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="flex items-start gap-3 min-w-0">
                                        <button type="button"
                                                role="checkbox"
                                                :aria-checked="isSelected(m.id) ? 'true' : 'false'"
                                                :aria-label="'Select ' + m.business_name"
                                                @click="toggleMerchantSelection(m.id, $event)"
                                                class="mt-0.5 w-6 h-6 rounded-lg border-2 flex items-center justify-center transition-all shadow-sm shrink-0 cursor-pointer"
                                                :class="isSelected(m.id) ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-slate-400 hover:border-indigo-500'">
                                            <svg x-show="isSelected(m.id)" xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                                        </button>
                                        <div class="min-w-0">
                                            <p class="font-bold text-slate-900 truncate" x-text="m.business_name"></p>
                                            <p class="text-xs text-slate-500 truncate" x-text="m.email"></p>
                                            <p class="text-[11px] text-slate-400 mt-0.5" x-text="'#' + m.id + ' · Joined ' + m.created_label"></p>
                                        </div>
                                    </div>
                                    <div class="flex flex-col items-end gap-1 shrink-0">
                                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold"
                                              :class="m.is_suspended ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700'"
                                              x-text="m.is_suspended ? 'Suspended' : 'Active'"></span>
                                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold"
                                              :class="m.is_kyc_verified === 1 ? 'bg-emerald-100 text-emerald-700' : (m.is_kyc_verified === 2 ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-700')"
                                              x-text="'KYC: ' + m.kyc_label"></span>
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-2 text-xs bg-slate-50 rounded-xl px-3 py-2">
                                    <div>
                                        <template x-if="m.parent_id">
                                            <span class="font-bold text-purple-700" x-text="'Sub-account (' + (m.parent_name || ('#' + m.parent_id)) + ')'"></span>
                                        </template>
                                        <template x-if="!m.parent_id">
                                            <span class="font-bold text-blue-700">Main Account</span>
                                        </template>
                                    </div>
                                    <button type="button" @click="openFeesModal(m)" class="font-bold text-indigo-600 hover:underline">
                                        <span x-text="m.fee_percentage !== null ? ('Fees: ' + m.fee_percentage + '% + ' + (m.fee_flat || 0)) : 'Fees: Global Default'"></span>
                                    </button>
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-bold border"
                                          :class="m.wallet_balance > 0 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : (m.wallet_balance < 0 ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-slate-50 text-slate-500 border-slate-200')"
                                          x-text="'Wallet: ' + m.wallet_balance_formatted"></span>
                                </div>

                                <!-- Quick API & Payout Toggles on Mobile -->
                                <div class="flex flex-wrap items-center gap-1.5" x-show="currentTab !== 'deleted'">
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_payout_review">
                                        <input type="hidden" name="merchant_id" :value="m.id">
                                        <input type="hidden" name="status" :value="m.require_payout_review ? 0 : 1">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-xl text-[10px] font-bold"
                                                :class="m.require_payout_review ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'"
                                                x-text="m.require_payout_review ? 'Review ON' : 'Review OFF'"></button>
                                    </form>
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_api_access">
                                        <input type="hidden" name="merchant_id" :value="m.id">
                                        <input type="hidden" name="status" :value="m.api_access_enabled ? 0 : 1">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-xl text-[10px] font-bold"
                                                :class="m.api_access_enabled ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'"
                                                x-text="m.api_access_enabled ? 'API: ON' : 'API: OFF'"></button>
                                    </form>
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_payout_api">
                                        <input type="hidden" name="merchant_id" :value="m.id">
                                        <input type="hidden" name="status" :value="m.payout_api_enabled ? 0 : 1">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-xl text-[10px] font-bold"
                                                :class="m.payout_api_enabled ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500'"
                                                x-text="m.payout_api_enabled ? 'Payout API: ON' : 'Payout API: OFF'"></button>
                                    </form>
                                </div>

                                <!-- Mobile Action Buttons -->
                                <div class="pt-1 flex flex-wrap items-center justify-between gap-2">
                                    <template x-if="currentTab === 'pending_switches'">
                                        <div class="flex items-center justify-between w-full gap-2">
                                            <span class="text-[11px] font-bold text-amber-600 uppercase" x-text="'Switch -> ' + m.pending_payout_method"></span>
                                            <div class="flex gap-2">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="approve_payout_switch">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <button type="submit" class="px-3 py-1.5 bg-emerald-100 text-emerald-700 rounded-lg text-xs font-bold">Approve</button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="reject_payout_switch">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <button type="submit" class="px-3 py-1.5 bg-rose-100 text-rose-700 rounded-lg text-xs font-bold">Reject</button>
                                                </form>
                                            </div>
                                        </div>
                                    </template>

                                    <template x-if="currentTab === 'active'">
                                        <div class="flex flex-wrap items-center gap-2 w-full">
                                            <button type="button" @click="openEditModal(m)" class="px-3 py-1.5 bg-slate-100 text-slate-700 rounded-xl text-xs font-bold">Edit</button>
                                            <button type="button" @click="openResetModal(m)" class="px-3 py-1.5 bg-amber-50 text-amber-700 rounded-xl text-xs font-bold">Reset Pass</button>
                                            <button type="button" @click="impersonate(m.id)" class="px-3 py-1.5 bg-indigo-50 text-indigo-700 rounded-xl text-xs font-bold">Login As</button>
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="suspend_merchant">
                                                <input type="hidden" name="merchant_id" :value="m.id">
                                                <input type="hidden" name="status" :value="m.is_suspended ? 0 : 1">
                                                <button type="submit"
                                                        class="px-3 py-1.5 rounded-xl text-xs font-bold"
                                                        :class="m.is_suspended ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-600'"
                                                        x-text="m.is_suspended ? 'Unsuspend' : 'Suspend'"></button>
                                            </form>
                                            <button type="button"
                                                    @click="openDeleteModal('soft', [m.id])"
                                                    class="ml-auto px-3 py-1.5 bg-slate-100 text-rose-600 rounded-xl text-xs font-bold">
                                                Delete
                                            </button>
                                            <button type="button"
                                                    @click="openDeleteModal('permanent', [m.id], true)"
                                                    title="Securely Permanently Terminate Merchant Account (Wipe Everything) &amp; Ban Domain, Device &amp; IP Pool (/24)"
                                                    class="px-2.5 py-1.5 bg-slate-900 text-white border border-rose-500/50 rounded-xl text-xs font-bold flex items-center gap-1">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3 text-rose-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                                                Ban All
                                            </button>
                                        </div>
                                    </template>

                                    <template x-if="currentTab === 'deleted'">
                                        <div class="flex items-center justify-between w-full gap-3">
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="restore_merchant">
                                                <input type="hidden" name="merchant_id" :value="m.id">
                                                <button type="submit" class="px-3.5 py-1.5 bg-emerald-50 text-emerald-700 rounded-xl text-xs font-bold">Restore</button>
                                            </form>
                                            <button type="button"
                                                    @click="openDeleteModal('permanent', [m.id])"
                                                    class="px-3.5 py-1.5 bg-rose-50 text-rose-700 rounded-xl text-xs font-bold">
                                                Delete Permanently
                                            </button>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>

                    <!-- Responsive Pagination Footer (All Devices) -->
                    <nav aria-label="Merchant directory pagination"
                         x-show="filteredMerchants.length > 0"
                         class="border-t border-slate-100 bg-slate-50/70 px-4 sm:px-6 py-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <p class="text-xs text-slate-500 text-center sm:text-left">
                            Showing <strong class="text-slate-800" x-text="pageRangeStart"></strong>&ndash;<strong class="text-slate-800" x-text="pageRangeEnd"></strong>
                            of <strong class="text-slate-800" x-text="filteredMerchants.length"></strong> merchant(s)
                            <span x-show="hasActiveFilters" class="text-indigo-600 font-semibold" x-text="'(filtered from ' + tabMerchants.length + ')'"></span>
                        </p>

                        <!-- Mobile Compact Touch Controls (< sm) -->
                        <div class="flex sm:hidden items-center justify-between gap-2">
                            <button type="button"
                                    @click="goToPage(safePage - 1)"
                                    :disabled="safePage <= 1"
                                    class="flex-1 min-h-[40px] px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 disabled:opacity-40 active:bg-slate-100">
                                &larr; Prev
                            </button>
                            <span class="px-3 text-xs font-bold text-slate-600 whitespace-nowrap" x-text="'Page ' + safePage + ' / ' + totalPages"></span>
                            <button type="button"
                                    @click="goToPage(safePage + 1)"
                                    :disabled="safePage >= totalPages"
                                    class="flex-1 min-h-[40px] px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 disabled:opacity-40 active:bg-slate-100">
                                Next &rarr;
                            </button>
                        </div>

                        <!-- Tablet & Desktop Numbered Windowed Pagination (sm and up) -->
                        <div class="hidden sm:flex items-center gap-1.5 flex-wrap justify-end">
                            <button type="button"
                                    @click="goToPage(safePage - 1)"
                                    :disabled="safePage <= 1"
                                    class="px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-40 transition-colors">
                                Previous
                            </button>
                            <template x-for="(item, idx) in visiblePageItems" :key="'pg-' + idx + '-' + item">
                                <div>
                                    <template x-if="item === '...'">
                                        <span class="px-2 text-xs font-bold text-slate-400">&hellip;</span>
                                    </template>
                                    <template x-if="item !== '...'">
                                        <button type="button"
                                                @click="goToPage(item)"
                                                :aria-current="item === safePage ? 'page' : null"
                                                :class="item === safePage ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'"
                                                class="min-w-[34px] h-[34px] px-2.5 rounded-xl border text-xs font-bold transition-colors"
                                                x-text="item"></button>
                                    </template>
                                </div>
                            </template>
                            <button type="button"
                                    @click="goToPage(safePage + 1)"
                                    :disabled="safePage >= totalPages"
                                    class="px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-40 transition-colors">
                                Next
                            </button>
                        </div>
                    </nav>
                </div>
            </div>
        </div>

        <!-- Sticky Floating Bottom Multi-Select Action Dock (visible while scrolling with selections) -->
        <div x-show="selectedIds.length > 0"
             x-cloak
             x-transition
             class="fixed bottom-4 left-4 right-4 md:left-auto md:right-8 md:max-w-2xl z-[85] bg-slate-900/95 backdrop-blur-md text-white border border-slate-700/80 rounded-2xl shadow-2xl px-4 py-3 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2.5">
                <span class="px-2.5 py-1 rounded-full bg-indigo-500/30 border border-indigo-400/40 text-indigo-200 text-xs font-extrabold"
                      x-text="selectedIds.length + ' selected'"></span>
                <button type="button"
                        x-show="filteredMerchants.length > selectedIds.length"
                        @click="selectAllFiltered()"
                        class="text-xs font-bold text-indigo-300 hover:text-white underline"
                        x-text="'All ' + filteredMerchants.length"></button>
                <button type="button"
                        @click="clearSelection()"
                        class="text-xs font-bold text-slate-400 hover:text-white">
                    Clear
                </button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <template x-if="currentTab !== 'deleted'">
                    <div class="flex items-center gap-2">
                        <button type="button"
                                @click="openDeleteModal('soft', selectedIds)"
                                class="px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 text-xs font-extrabold transition-colors">
                            <span x-text="'Delete (' + selectedIds.length + ')'"></span>
                        </button>
                        <button type="button"
                                @click="openDeleteModal('permanent', selectedIds)"
                                class="px-3.5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-extrabold transition-colors">
                            <span x-text="'Delete Permanently (' + selectedIds.length + ')'"></span>
                        </button>
                        <button type="button"
                                @click="openDeleteModal('permanent', selectedIds, true)"
                                title="Permanently delete AND block domain, device & IP — PayHub will no longer load (403 Forbidden)"
                                class="px-3.5 py-2 rounded-xl bg-slate-800 hover:bg-black text-white border border-rose-500/40 text-xs font-extrabold transition-colors inline-flex items-center gap-1.5">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-3 h-3 text-rose-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                            <span x-text="'Block & Purge (' + selectedIds.length + ')'"></span>
                        </button>
                    </div>
                </template>
                <template x-if="currentTab === 'deleted'">
                    <div class="flex items-center gap-2">
                        <form method="POST" class="inline">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="bulk_restore_merchants">
                            <input type="hidden" name="merchant_ids" :value="selectedIds.join(',')">
                            <button type="submit"
                                    class="px-3.5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold transition-colors">
                                <span x-text="'Restore (' + selectedIds.length + ')'"></span>
                            </button>
                        </form>
                        <button type="button"
                                @click="openDeleteModal('permanent', selectedIds)"
                                class="px-3.5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-extrabold transition-colors">
                            <span x-text="'Purge (' + selectedIds.length + ')'"></span>
                        </button>
                    </div>
                </template>
            </div>
        </div>

        <!-- Unified Single & Bulk Merchant Delete + Domain / Device / IP Block Modal -->
        <div x-show="showDeleteModal" x-cloak class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center z-[105] p-4 overflow-y-auto" @click.self="showDeleteModal = false">
            <div class="bg-white rounded-3xl w-full max-w-xl overflow-hidden shadow-2xl border border-slate-200 my-auto">
                <div class="px-6 py-5 border-b border-slate-100 flex justify-between items-center"
                     :class="deleteMode === 'permanent' ? 'bg-rose-950 text-white' : 'bg-slate-900 text-white'">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl flex items-center justify-center"
                             :class="deleteMode === 'permanent' ? 'bg-rose-500/20 text-rose-300 border border-rose-400/30' : 'bg-amber-500/20 text-amber-300 border border-amber-400/30'">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10"/><path d="m9 12 2 2 4-4"/></svg>
                        </div>
                        <div>
                            <h3 class="font-bold text-base leading-tight"
                                x-text="deleteMode === 'permanent' ? ('Permanently Terminate & Wipe ' + deleteTargetMerchants.length + ' Merchant Account(s)') : ('Delete ' + deleteTargetMerchants.length + ' Merchant Account(s)')"></h3>
                            <p class="text-[11px] text-slate-300">Protected by Admin 4-Digit Security PIN + 2FA Step-Up &bull; Wipes all data, files &amp; sub-accounts</p>
                        </div>
                    </div>
                    <button type="button" @click="showDeleteModal = false" class="p-2 text-slate-300 hover:text-white rounded-lg">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>

                <form method="POST" class="p-6 space-y-5 max-h-[82vh] overflow-y-auto">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="from_delete_modal" value="1">
                    <input type="hidden" name="action" :value="deleteMode === 'permanent' ? (deleteTargetIds.length > 1 ? 'bulk_permanent_delete' : 'permanent_delete') : (deleteTargetIds.length > 1 ? 'bulk_soft_delete' : 'soft_delete')">
                    <input type="hidden" name="merchant_ids" :value="deleteTargetIds.join(',')">
                    <input type="hidden" name="merchant_id" :value="deleteTargetIds.length === 1 ? deleteTargetIds[0] : ''">

                    <!-- Selected Merchant Preview -->
                    <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200 space-y-2">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-bold text-slate-700" x-text="'Target Account(s): ' + deleteTargetMerchants.length"></span>
                            <div class="inline-flex rounded-lg bg-slate-200/70 p-0.5 text-[11px] font-bold">
                                <button type="button" @click="deleteMode = 'soft'"
                                        :class="deleteMode === 'soft' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600'"
                                        class="px-2.5 py-1 rounded-md transition-all">Soft Delete</button>
                                <button type="button" @click="deleteMode = 'permanent'"
                                        :class="deleteMode === 'permanent' ? 'bg-rose-600 text-white shadow-sm' : 'text-slate-600'"
                                        class="px-2.5 py-1 rounded-md transition-all">Permanent Terminate &amp; Wipe</button>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-1.5 max-h-24 overflow-y-auto">
                            <template x-for="tm in deleteTargetMerchants" :key="'del-chip-' + tm.id">
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-200 text-[11px] font-semibold text-slate-700">
                                    <span class="font-bold text-slate-900" x-text="tm.business_name"></span>
                                    <span class="text-slate-400" x-text="'(' + tm.email + ')'"></span>
                                </span>
                            </template>
                        </div>
                    </div>

                    <!-- Anti-Fraud Enforcement: Delete & Block — System Will No Longer Access Website -->
                    <div class="space-y-3">
                        <div class="p-4 rounded-2xl bg-slate-900 text-white border border-slate-800 space-y-2">
                            <div class="flex items-start gap-3">
                                <div class="w-8 h-8 rounded-xl bg-rose-500/20 border border-rose-400/30 text-rose-300 flex items-center justify-center shrink-0 mt-0.5">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                                </div>
                                <div class="flex-1 space-y-1">
                                    <p class="text-xs font-extrabold uppercase tracking-wider text-rose-300">Delete & Block Options — System Will No Longer Access Website</p>
                                    <p class="text-[11px] leading-relaxed text-slate-300">When blocked, PayHub shows <span class="font-bold text-white">403 Forbidden</span> and <span class="font-bold text-white">refuses to load the website</span> on that merchant's device, IP address, and email domain — even in Incognito or on VPN rotation.</p>
                                </div>
                            </div>
                            <label class="flex items-center gap-2.5 p-2.5 rounded-xl bg-white/10 hover:bg-white/15 border border-white/10 cursor-pointer transition-colors mt-2">
                                <input type="checkbox" :checked="banBlockDomain && banBlockDevice && banBlockIp" @change="toggleBlockAll($event.target.checked)" class="w-4 h-4 rounded border-slate-400 text-indigo-600 focus:ring-indigo-500">
                                <span class="text-xs font-extrabold text-white">Block Domain + Device + IP together (recommended for permanent delete)</span>
                            </label>
                        </div>

                        <!-- 1. Block Domain Registrations -->
                        <label class="flex items-start gap-3 p-3.5 rounded-2xl border cursor-pointer transition-all"
                               :class="banBlockDomain ? 'bg-indigo-50/60 border-indigo-300' : 'bg-white border-slate-200 hover:bg-slate-50'">
                            <input type="checkbox" name="block_domain" value="1" x-model="banBlockDomain"
                                   class="mt-0.5 w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                            <div class="flex-1 text-xs space-y-1">
                                <div class="font-bold text-slate-900">Block new registrations from merchant domain(s) — <span class="text-rose-700">system will no longer access website from this domain</span></div>
                                <p class="text-slate-500">Prevents future merchant or sub-account signups using the merchant's domain (and subdomains). Blocked domains show <strong>registration denied</strong> instantly.</p>
                                <template x-if="deleteTargetSummary.customDomains.length > 0">
                                    <div class="pt-1 flex flex-wrap gap-1">
                                        <template x-for="d in deleteTargetSummary.customDomains" :key="'cdom-' + d">
                                            <span class="px-2 py-0.5 rounded bg-indigo-100 text-indigo-800 font-mono text-[10px] font-bold" x-text="'@' + d"></span>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="banBlockDomain && deleteTargetSummary.publicDomains.length > 0">
                                    <div class="mt-2 p-2.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 space-y-1.5">
                                        <p class="text-[11px] font-semibold">
                                            Detected shared public email provider(s): <span class="font-mono font-bold" x-text="deleteTargetSummary.publicDomains.join(', ')"></span>
                                        </p>
                                        <label class="inline-flex items-center gap-2 text-[11px] font-bold cursor-pointer">
                                            <input type="checkbox" name="allow_public_domains" value="1" x-model="banAllowPublicDomains"
                                                   class="w-3.5 h-3.5 rounded border-amber-400 text-amber-600 focus:ring-amber-500">
                                            <span>Also block all signups from these public email provider(s)</span>
                                        </label>
                                    </div>
                                </template>
                            </div>
                        </label>

                        <div x-show="banBlockDomain" x-cloak class="pl-2">
                            <label class="block text-[11px] font-bold text-slate-600 mb-1">Additional Domain(s) to Block (Optional)</label>
                            <input type="text" name="extra_domains" x-model="banExtraDomains"
                                   placeholder="e.g. clone-domain.com, anotherdomain.ng"
                                   class="w-full px-3.5 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:bg-white focus:border-indigo-500 outline-none">
                        </div>

                        <!-- 2. Block Merchant Device(s) -->
                        <label class="flex items-start gap-3 p-3.5 rounded-2xl border cursor-pointer transition-all"
                               :class="banBlockDevice ? 'bg-rose-50/60 border-rose-300' : 'bg-white border-slate-200 hover:bg-slate-50'">
                            <input type="checkbox" name="block_device" value="1" x-model="banBlockDevice"
                                   class="mt-0.5 w-4 h-4 rounded border-slate-300 text-rose-600 focus:ring-rose-500">
                            <div class="flex-1 text-xs space-y-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-bold text-slate-900">Block merchant device(s) — Do Not Load Website <span class="text-rose-700 font-extrabold">(system will no longer access website)</span></span>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700"
                                          x-text="deleteTargetSummary.deviceCount + ' device vector(s)'"></span>
                                </div>
                                <p class="text-slate-500">Automatically detects hardware signature, storage token & signed cookie across Incognito/VPN and <strong class="text-slate-900">refuses to load PayHub — 403 Forbidden on every page</strong>.</p>
                            </div>
                        </label>

                        <!-- 3. Block Merchant IP(s) -->
                        <label class="flex items-start gap-3 p-3.5 rounded-2xl border cursor-pointer transition-all"
                               :class="banBlockIp ? 'bg-rose-50/60 border-rose-300' : 'bg-white border-slate-200 hover:bg-slate-50'">
                            <input type="checkbox" name="block_ip" value="1" x-model="banBlockIp"
                                   class="mt-0.5 w-4 h-4 rounded border-slate-300 text-rose-600 focus:ring-rose-500">
                            <div class="flex-1 text-xs space-y-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-bold text-slate-900">Block merchant IP address(es) &amp; Subnet Pool(s) (/24) <span class="text-rose-700 font-extrabold">(system will no longer access website)</span></span>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700"
                                          x-text="deleteTargetSummary.ipCount + ' recorded IP(s)'"></span>
                                </div>
                                <p class="text-slate-500">Blocks all recorded signup/login IPs and their network CIDR pool (e.g. <code class="text-[10px] bg-slate-100 px-1 py-0.5 rounded font-mono">10.0.0.0/24</code> for IPv4, <code class="text-[10px] bg-slate-100 px-1 py-0.5 rounded font-mono">/64</code> for IPv6). Blocked IPs and subnet pools see <strong class="text-slate-900">403 Forbidden — PayHub will not load</strong>. Admin &amp; whitelisted IPs are protected.</p>
                                <template x-if="deleteTargetSummary.ipsPreview.length > 0">
                                    <div class="pt-1 flex flex-wrap gap-1">
                                        <template x-for="ipItem in deleteTargetSummary.ipsPreview" :key="'mip-' + ipItem">
                                            <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-mono text-[10px]" x-text="ipItem"></span>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </label>

                        <div x-show="banBlockDomain || banBlockDevice || banBlockIp" x-cloak>
                            <label class="block text-[11px] font-bold text-slate-600 mb-1">Audit / Block Reason (Optional)</label>
                            <input type="text" name="ban_reason" x-model="banReason" maxlength="220"
                                   placeholder="e.g. Fraudulent KYC / chargeback abuse"
                                   class="w-full px-3.5 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs focus:bg-white focus:border-indigo-500 outline-none">
                        </div>
                    </div>

                    <!-- Irreversible Warning for Permanent Purge -->
                    <template x-if="deleteMode === 'permanent'">
                        <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-900 space-y-2.5 text-xs">
                            <p class="font-extrabold text-rose-800">IRREVERSIBLE PERMANENT PURGE</p>
                            <p>This permanently deletes the selected merchant account(s) along with virtual accounts, transactions, ledger entries, payouts, invoices, and customer records.</p>
                            <label class="flex items-center gap-2.5 font-bold text-rose-900 cursor-pointer pt-1">
                                <input type="checkbox" name="confirm_irreversible" value="1" x-model="confirmIrreversible" required
                                       class="w-4 h-4 rounded border-rose-400 text-rose-600 focus:ring-rose-500">
                                <span>I understand this permanent deletion cannot be undone</span>
                            </label>
                        </div>
                    </template>

                    <div class="flex items-center gap-3 pt-1">
                        <button type="button" @click="showDeleteModal = false"
                                class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold text-sm hover:bg-slate-200 transition-colors">
                            Cancel
                        </button>
                        <button type="submit"
                                :disabled="deleteMode === 'permanent' && !confirmIrreversible"
                                :class="deleteMode === 'permanent' ? 'bg-rose-600 hover:bg-rose-700 disabled:opacity-50' : 'bg-slate-900 hover:bg-slate-800'"
                                class="flex-1 py-3 text-white rounded-xl font-bold text-sm transition-all shadow-lg">
                            <span x-text="deleteMode === 'permanent' ? ('Permanently Delete (' + deleteTargetMerchants.length + ')') : ('Delete Account(s) (' + deleteTargetMerchants.length + ')')"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Standalone Domain Registration Blocklist Modal -->
        <div x-show="showDomainModal" x-cloak class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center z-[105] p-4 overflow-y-auto" @click.self="showDomainModal = false">
            <div class="bg-white rounded-3xl w-full max-w-2xl overflow-hidden shadow-2xl border border-slate-200 my-auto">
                <div class="px-6 py-5 bg-slate-900 text-white flex justify-between items-center">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-rose-500/20 border border-rose-400/30 text-rose-300 flex items-center justify-center">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                        </div>
                        <div>
                            <h3 class="font-bold text-base leading-tight">Blocked Registration Domains</h3>
                            <p class="text-[11px] text-slate-400">Block new merchant &amp; sub-account signups from specific email domains</p>
                        </div>
                    </div>
                    <button type="button" @click="showDomainModal = false" class="p-2 text-slate-400 hover:text-white rounded-lg">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>

                <div class="p-6 space-y-6 max-h-[82vh] overflow-y-auto">
                    <form method="POST" class="p-4 rounded-2xl bg-slate-50 border border-slate-200 space-y-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="block_registration_domain">
                        <input type="hidden" name="allow_public_provider" value="1">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Domain(s) to Block</label>
                                <input type="text" name="domain_input" required
                                       placeholder="e.g. scamdomain.com, @fraudshop.ng"
                                       class="w-full px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl text-xs font-mono focus:border-indigo-500 outline-none">
                            </div>
                            <div>
                                <label class="block text-[11px] font-bold text-slate-600 uppercase mb-1">Reason (Optional)</label>
                                <input type="text" name="domain_reason" maxlength="200"
                                       placeholder="e.g. Disposable / abusive signup wave"
                                       class="w-full px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl text-xs focus:border-indigo-500 outline-none">
                            </div>
                        </div>
                        <div class="flex items-center justify-between gap-3 pt-1">
                            <span class="text-[11px] text-slate-500">Blocking <code class="font-mono text-slate-700">domain.com</code> also blocks <code class="font-mono text-slate-700">*.domain.com</code>.</span>
                            <button type="submit" class="px-4 py-2.5 bg-rose-600 hover:bg-rose-700 text-white rounded-xl text-xs font-extrabold transition-colors shrink-0">
                                Block Domain(s)
                            </button>
                        </div>
                    </form>

                    <div>
                        <div class="flex items-center justify-between mb-3">
                            <h4 class="text-xs font-extrabold uppercase tracking-wider text-slate-500">Active Blocked Domains (<?php echo count($blockedDomainsRows); ?>)</h4>
                            <a href="security-logs.php" class="text-xs font-bold text-indigo-600 hover:underline">Open Full Firewall Center &rarr;</a>
                        </div>

                        <?php if (empty($blockedDomainsRows)): ?>
                            <div class="p-8 text-center rounded-2xl border border-dashed border-slate-200 text-xs text-slate-400">
                                No custom domains are currently blocked from registration.
                            </div>
                        <?php else: ?>
                            <div class="divide-y divide-slate-100 border border-slate-200 rounded-2xl overflow-hidden">
                                <?php foreach ($blockedDomainsRows as $bdRow): ?>
                                    <div class="px-4 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white hover:bg-slate-50/70">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2 flex-wrap">
                                                <span class="font-mono text-xs font-extrabold text-slate-900">@<?php echo htmlspecialchars((string)$bdRow['domain'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-50 text-rose-700">
                                                    <?php echo (int)($bdRow['hit_count'] ?? 0); ?> blocked signup(s)
                                                </span>
                                                <?php if (($bdRow['source'] ?? '') === 'merchant_delete'): ?>
                                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700">From Merchant Delete</span>
                                                <?php endif; ?>
                                            </div>
                                            <p class="text-[11px] text-slate-500 truncate mt-0.5">
                                                <?php echo htmlspecialchars((string)($bdRow['reason'] ?: 'Restricted by administrator'), ENT_QUOTES, 'UTF-8'); ?>
                                            </p>
                                        </div>
                                        <form method="POST" class="shrink-0">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="unblock_registration_domain">
                                            <input type="hidden" name="domain_id" value="<?php echo (int)$bdRow['id']; ?>">
                                            <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-50 text-emerald-700 hover:bg-emerald-100 text-xs font-bold transition-colors">
                                                Unblock
                                            </button>
                                        </form>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Reset Password Modal -->
        <div x-show="showReset" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4" @click.self="showReset = false">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Reset Password</h3>
                    <button type="button" @click="showReset = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <p class="text-sm text-slate-500 mb-6">Enter new password for <span class="text-slate-900 font-bold" x-text="merchantName"></span></p>
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <input type="password" name="password" minlength="8" required placeholder="New strong password (8+ chars)" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                        <button type="submit" class="w-full bg-slate-900 text-white py-4 rounded-xl font-bold hover:bg-slate-800 transition-all shadow-lg">Reset Merchant Password</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Edit Modal -->
        <div x-show="showEdit" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4" @click.self="showEdit = false">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Edit Merchant</h3>
                    <button type="button" @click="showEdit = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_details">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Business Name</label>
                            <input type="text" name="business_name" x-model="merchantName" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Email Address</label>
                            <input type="email" name="email" x-model="merchantEmail" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                        </div>
                        <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">Update Merchant</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Fee Modal -->
        <div x-show="showFees" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4" @click.self="showFees = false">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Custom Fees</h3>
                    <button type="button" @click="showFees = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <p class="text-sm font-medium text-slate-500 mb-6">Set custom fees for <span class="text-slate-900 font-bold" x-text="merchantName"></span></p>
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_fees">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Percentage (%)</label>
                            <div class="relative">
                                <input type="number" step="0.01" name="fee_percentage" x-model="feePercentage" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 text-sm font-bold">%</span>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Flat Fee (NGN)</label>
                            <div class="relative">
                                <input type="number" name="fee_flat" x-model="feeFlat" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 text-sm font-bold">₦</span>
                            </div>
                        </div>
                        <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">Save Custom Fees</button>
                    </form>
                </div>
            </div>
        </div>
    </main>

    <script>
        function merchantDirectoryController() {
            return {
                allMerchants: <?php echo json_encode($merchantDirectoryPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                currentTab: <?php echo json_encode($initialTab); ?>,
                searchQuery: <?php echo json_encode($initialSearch); ?>,
                kycFilter: '',
                statusFilter: '',
                currentPage: 1,
                perPage: 10,

                selectedIds: [],
                lastToggledId: null,
                showDeleteModal: false,
                showDomainModal: false,
                deleteMode: 'soft',
                deleteTargetIds: [],
                banBlockDomain: false,
                banAllowPublicDomains: false,
                banExtraDomains: '',
                banBlockDevice: false,
                banBlockIp: false,
                banReason: '',
                confirmIrreversible: false,

                showEdit: false,
                showReset: false,
                showFees: false,
                merchantId: null,
                merchantName: '',
                merchantEmail: '',
                feePercentage: '',
                feeFlat: '',

                formatNaira(amount) {
                    const n = Number(amount) || 0;
                    return '\u20A6' + n.toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                },

                get tabCounts() {
                    let active = 0, pending = 0, deleted = 0;
                    for (let i = 0; i < this.allMerchants.length; i++) {
                        const m = this.allMerchants[i];
                        if (m.is_deleted === 1) {
                            deleted++;
                        } else {
                            active++;
                            if (m.payout_method_status === 'pending_switch') {
                                pending++;
                            }
                        }
                    }
                    return { active: active, pending_switches: pending, deleted: deleted };
                },

                get tabWalletTotal() {
                    let sum = 0;
                    for (let i = 0; i < this.tabMerchants.length; i++) sum += Number(this.tabMerchants[i].wallet_balance || 0);
                    return sum;
                },

                get filteredWalletTotal() {
                    let sum = 0;
                    for (let i = 0; i < this.filteredMerchants.length; i++) sum += Number(this.filteredMerchants[i].wallet_balance || 0);
                    return sum;
                },

                get paginatedWalletTotal() {
                    let sum = 0;
                    for (let i = 0; i < this.paginatedMerchants.length; i++) sum += Number(this.paginatedMerchants[i].wallet_balance || 0);
                    return sum;
                },

                get tabMerchants() {
                    return this.allMerchants.filter((m) => {
                        if (this.currentTab === 'deleted') {
                            return m.is_deleted === 1;
                        }
                        if (this.currentTab === 'pending_switches') {
                            return m.is_deleted === 0 && m.payout_method_status === 'pending_switch';
                        }
                        return m.is_deleted === 0;
                    });
                },

                get hasActiveFilters() {
                    return this.searchQuery.trim() !== '' || this.kycFilter !== '' || this.statusFilter !== '';
                },

                get filteredMerchants() {
                    const tokens = this.searchQuery.toLowerCase().trim().split(/\s+/).filter(Boolean);
                    return this.tabMerchants.filter((m) => {
                        if (this.kycFilter !== '' && String(m.is_kyc_verified) !== String(this.kycFilter)) {
                            return false;
                        }
                        if (this.statusFilter === 'active' && m.is_suspended === 1) {
                            return false;
                        }
                        if (this.statusFilter === 'suspended' && m.is_suspended === 0) {
                            return false;
                        }
                        if (tokens.length > 0) {
                            for (let t = 0; t < tokens.length; t++) {
                                if (m.search_blob.indexOf(tokens[t]) === -1) {
                                    return false;
                                }
                            }
                        }
                        return true;
                    });
                },

                get totalPages() {
                    return Math.max(1, Math.ceil(this.filteredMerchants.length / this.perPage));
                },

                get safePage() {
                    return Math.min(Math.max(1, this.currentPage), this.totalPages);
                },

                get paginatedMerchants() {
                    const start = (this.safePage - 1) * this.perPage;
                    return this.filteredMerchants.slice(start, start + this.perPage);
                },

                get pageRangeStart() {
                    if (this.filteredMerchants.length === 0) return 0;
                    return (this.safePage - 1) * this.perPage + 1;
                },

                get pageRangeEnd() {
                    return Math.min(this.safePage * this.perPage, this.filteredMerchants.length);
                },

                get visiblePageItems() {
                    const total = this.totalPages;
                    const cur = this.safePage;
                    if (total <= 7) {
                        const all = [];
                        for (let p = 1; p <= total; p++) all.push(p);
                        return all;
                    }
                    const items = [1];
                    const left = Math.max(2, cur - 1);
                    const right = Math.min(total - 1, cur + 1);
                    if (left > 2) items.push('...');
                    for (let p = left; p <= right; p++) items.push(p);
                    if (right < total - 1) items.push('...');
                    items.push(total);
                    return items;
                },

                get areAllPageSelected() {
                    const pageItems = this.paginatedMerchants;
                    if (pageItems.length === 0) return false;
                    for (let i = 0; i < pageItems.length; i++) {
                        if (!this.selectedIds.includes(pageItems[i].id)) {
                            return false;
                        }
                    }
                    return true;
                },

                get deleteTargetMerchants() {
                    const idSet = new Set(this.deleteTargetIds.map(Number));
                    return this.allMerchants.filter((m) => idSet.has(Number(m.id)));
                },

                get deleteTargetSummary() {
                    const customSet = new Set();
                    const publicSet = new Set();
                    const ipPreviewSet = new Set();
                    let ipCount = 0;
                    let deviceCount = 0;

                    for (const m of this.deleteTargetMerchants) {
                        (m.custom_domains || []).forEach((d) => customSet.add(d));
                        (m.public_domains || []).forEach((d) => publicSet.add(d));
                        (m.ips_preview || []).forEach((ip) => {
                            if (ipPreviewSet.size < 8) ipPreviewSet.add(ip);
                        });
                        ipCount += Number(m.ip_count || 0);
                        deviceCount += Number(m.device_count || 0);
                    }

                    return {
                        customDomains: Array.from(customSet),
                        publicDomains: Array.from(publicSet),
                        ipsPreview: Array.from(ipPreviewSet),
                        ipCount: ipCount,
                        deviceCount: deviceCount,
                    };
                },

                isSelected(id) {
                    return this.selectedIds.includes(Number(id));
                },

                toggleSelectOne(id, checked) {
                    const numId = Number(id);
                    if (checked) {
                        if (!this.selectedIds.includes(numId)) {
                            this.selectedIds = [...this.selectedIds, numId];
                        }
                    } else {
                        this.selectedIds = this.selectedIds.filter((x) => x !== numId);
                    }
                    this.lastToggledId = numId;
                },

                toggleMerchantSelection(id, ev) {
                    const numId = Number(id);
                    const willSelect = !this.selectedIds.includes(numId);

                    if (ev && ev.shiftKey && this.lastToggledId !== null && this.lastToggledId !== numId) {
                        const list = this.paginatedMerchants.map((m) => Number(m.id));
                        const idxA = list.indexOf(this.lastToggledId);
                        const idxB = list.indexOf(numId);
                        if (idxA !== -1 && idxB !== -1) {
                            const start = Math.min(idxA, idxB);
                            const end = Math.max(idxA, idxB);
                            const rangeIds = list.slice(start, end + 1);
                            if (willSelect) {
                                this.selectedIds = Array.from(new Set([...this.selectedIds, ...rangeIds]));
                            } else {
                                const removeSet = new Set(rangeIds);
                                this.selectedIds = this.selectedIds.filter((x) => !removeSet.has(x));
                            }
                            this.lastToggledId = numId;
                            return;
                        }
                    }

                    this.toggleSelectOne(numId, willSelect);
                },

                toggleSelectPage(checked) {
                    const pageIds = this.paginatedMerchants.map((m) => Number(m.id));
                    if (checked) {
                        const merged = new Set([...this.selectedIds, ...pageIds]);
                        this.selectedIds = Array.from(merged);
                    } else {
                        const pageSet = new Set(pageIds);
                        this.selectedIds = this.selectedIds.filter((id) => !pageSet.has(id));
                    }
                },

                selectAllFiltered() {
                    this.selectedIds = this.filteredMerchants.map((m) => Number(m.id));
                },

                clearSelection() {
                    this.selectedIds = [];
                    this.lastToggledId = null;
                },

                toggleBlockAll(checked) {
                    this.banBlockDomain = checked;
                    this.banBlockDevice = checked;
                    this.banBlockIp = checked;
                },

                openDeleteModal(mode, ids, blockAll = null) {
                    const cleanIds = Array.from(new Set((ids || []).map((x) => Number(x)).filter((x) => x > 0)));
                    if (cleanIds.length === 0) return;
                    this.deleteMode = mode === 'permanent' ? 'permanent' : 'soft';
                    this.deleteTargetIds = cleanIds;
                    const shouldBlockAll = blockAll !== null ? !!blockAll : (this.deleteMode === 'permanent');
                    this.banBlockDomain = shouldBlockAll;
                    this.banAllowPublicDomains = false;
                    this.banExtraDomains = '';
                    this.banBlockDevice = shouldBlockAll;
                    this.banBlockIp = shouldBlockAll;
                    this.banReason = '';
                    this.confirmIrreversible = false;
                    this.showDeleteModal = true;
                },

                setTab(tab) {
                    this.currentTab = tab;
                    this.currentPage = 1;
                    this.selectedIds = [];
                    this.syncUrlState();
                },

                onFilterChange() {
                    this.currentPage = 1;
                    this.syncUrlState();
                },

                resetFilters() {
                    this.searchQuery = '';
                    this.kycFilter = '';
                    this.statusFilter = '';
                    this.currentPage = 1;
                    this.syncUrlState();
                },

                goToPage(p) {
                    const target = Math.min(Math.max(1, Number(p) || 1), this.totalPages);
                    if (target === this.currentPage) return;
                    this.currentPage = target;
                    if (this.$refs && this.$refs.directoryScroller) {
                        this.$refs.directoryScroller.scrollTo({ top: 0, behavior: 'smooth' });
                    }
                },

                syncUrlState() {
                    try {
                        const url = new URL(window.location.href);
                        if (this.currentTab && this.currentTab !== 'active') {
                            url.searchParams.set('tab', this.currentTab);
                        } else {
                            url.searchParams.delete('tab');
                        }
                        if (this.searchQuery.trim() !== '') {
                            url.searchParams.set('q', this.searchQuery.trim());
                        } else {
                            url.searchParams.delete('q');
                        }
                        window.history.replaceState({ phInstant: true, url: url.href }, '', url.href);
                    } catch (e) {}
                },

                openEditModal(m) {
                    this.merchantId = m.id;
                    this.merchantName = m.business_name;
                    this.merchantEmail = m.email;
                    this.showEdit = true;
                },

                openResetModal(m) {
                    this.merchantId = m.id;
                    this.merchantName = m.business_name;
                    this.showReset = true;
                },

                openFeesModal(m) {
                    this.merchantId = m.id;
                    this.merchantName = m.business_name;
                    this.feePercentage = m.fee_percentage !== null ? m.fee_percentage : '';
                    this.feeFlat = m.fee_flat !== null ? m.fee_flat : '';
                    this.showFees = true;
                },

                impersonate(id) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = '';
                    const action = document.createElement('input');
                    action.type = 'hidden'; action.name = 'action'; action.value = 'impersonate';
                    const merchantId = document.createElement('input');
                    merchantId.type = 'hidden'; merchantId.name = 'merchant_id'; merchantId.value = id;
                    const csrf = document.createElement('input');
                    csrf.type = 'hidden'; csrf.name = 'csrf_token'; csrf.value = <?php echo json_encode($csrfVal); ?>;
                    form.appendChild(action);
                    form.appendChild(merchantId);
                    form.appendChild(csrf);
                    document.body.appendChild(form);
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.submit();
                    }
                }
            };
        }
        window.merchantDirectoryController = merchantDirectoryController;

        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        });
    </script>
</body>
</html>
