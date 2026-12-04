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
            }
        }
    }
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

// Audit log filter
$severityFilter = (string)($_GET['severity'] ?? '');
$searchQuery = trim((string)($_GET['q'] ?? ''));
$auditLogs = [];

try {
    $logSql = "SELECT l.*, u.email AS actor_email, u.business_name AS actor_business
               FROM security_audit_logs l
               LEFT JOIN users u ON l.actor_user_id = u.id
               WHERE 1=1";
    $logParams = [];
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

                <!-- KPI Grid -->
                <div class="grid grid-cols-2 lg:grid-cols-6 gap-4">
                    <div class="bg-white p-5 rounded-3xl border border-emerald-200 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-emerald-600">Trusted Whitelist</p>
                        <p class="text-2xl font-extrabold text-emerald-600 mt-1"><?php echo $activeWhitelistCount; ?></p>
                    </div>
                    <div class="bg-white p-5 rounded-3xl border border-slate-200 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Blocked IPs</p>
                        <p class="text-2xl font-extrabold text-rose-600 mt-1"><?php echo $countIpBlocks; ?></p>
                    </div>
                    <div class="bg-white p-5 rounded-3xl border border-slate-200 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Blocked IP Pools</p>
                        <p class="text-2xl font-extrabold text-amber-600 mt-1"><?php echo $countCidrBlocks; ?></p>
                    </div>
                    <div class="bg-white p-5 rounded-3xl border border-slate-200 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Blocked Systems</p>
                        <p class="text-2xl font-extrabold text-purple-600 mt-1"><?php echo $countDeviceBlocks; ?></p>
                    </div>
                    <div class="bg-white p-5 rounded-3xl border border-slate-200 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Suspended Users</p>
                        <p class="text-2xl font-extrabold text-indigo-600 mt-1"><?php echo count($suspendedUsers); ?></p>
                    </div>
                    <div class="bg-white p-5 rounded-3xl border border-slate-200 shadow-sm">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Malware / 24h Alerts</p>
                        <p class="text-2xl font-extrabold text-slate-900 mt-1"><?php echo $malwareBlockedTotal; ?> / <?php echo $alerts24h; ?></p>
                    </div>
                </div>

                <!-- Persistent Trusted IP & CIDR Whitelist -->
                <div class="bg-white rounded-3xl border border-emerald-200 shadow-sm overflow-hidden">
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

                <!-- Active Firewall Blocks (IPs, CIDR Pools, Computer Systems) -->
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-slate-100 flex items-center justify-between">
                        <div>
                            <h3 class="font-bold text-slate-900">Active Blocked IPs, IP Pools &amp; Computer Systems</h3>
                            <p class="text-xs text-slate-500">Unblocking automatically clears paired computer-device fingerprint blocks too. Use <strong>Unblock &amp; Whitelist</strong> to keep trusted IPs permanently whitelisted.</p>
                        </div>
                        <span class="text-xs font-bold text-slate-400"><?php echo count($activeBlocks); ?> Active Rule(s)</span>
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
                                <?php if (empty($activeBlocks)): ?>
                                    <tr><td colspan="6" class="px-6 py-8 text-center text-xs text-slate-400">No active IP, CIDR pool, or device blocks right now.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($activeBlocks as $blk): ?>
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
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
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
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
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
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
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
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') lucide.createIcons();
        });
    </script>
</body>
</html>
