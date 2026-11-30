<?php
/**
 * Admin Security Monitor, Automated IP/Device/Pool Firewall & Gated Unblock Center.
 * All unblock & manual-block operations strictly require Admin Security PIN + Google Authenticator / Email OTP step-up.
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

            if ($action === 'unblock_firewall_entry') {
                $blockId = (int)($_POST['block_id'] ?? 0);
                $stmt = $db->prepare("SELECT * FROM security_blocks WHERE id = ? LIMIT 1");
                $stmt->execute([$blockId]);
                $blockRow = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$blockRow) {
                    $error_msg = 'Firewall block record not found.';
                } else {
                    $now = date('Y-m-d H:i:s');
                    $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ? WHERE id = ?")
                       ->execute([(int)$user['id'], $now, $blockId]);

                    $bType = (string)$blockRow['block_type'];
                    $bTarget = (string)$blockRow['target_value'];

                    if ($bType === 'ip') {
                        $db->prepare("DELETE FROM security_device_sightings WHERE ip_address = ?")->execute([$bTarget]);
                        $db->prepare("DELETE FROM security_rate_limits WHERE ip_address = ? OR identifier = ?")->execute([$bTarget, $bTarget]);
                    } elseif ($bType === 'cidr') {
                        $db->prepare("DELETE FROM security_device_sightings WHERE subnet_pool = ?")->execute([$bTarget]);
                    } elseif ($bType === 'device') {
                        $db->prepare("DELETE FROM security_device_sightings WHERE device_hash = ?")->execute([$bTarget]);
                    } elseif ($bType === 'user' && ctype_digit($bTarget)) {
                        $db->prepare("UPDATE users SET is_suspended = 0 WHERE id = ? AND role = 'merchant'")->execute([(int)$bTarget]);
                        $db->prepare("DELETE FROM security_device_sightings WHERE user_id = ?")->execute([(int)$bTarget]);
                    }

                    log_security_event(
                        'admin_firewall_unblocked',
                        "Admin unblocked {$bType} '{$bTarget}' (Block #{$blockId}) via PIN + 2FA step-up.",
                        'info',
                        (int)$user['id']
                    );
                    $success_msg = strtoupper($bType) . " target '{$bTarget}' has been unblocked.";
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
                    payhub_create_security_block($blockType, $targetVal, $reason !== '' ? $reason : 'Manual admin firewall block', 200, null, [$targetVal], null);
                    log_security_event('admin_manual_firewall_block', "Admin manually blocked {$blockType} '{$targetVal}': {$reason}", 'warning', (int)$user['id']);
                    $success_msg = strtoupper($blockType) . " '{$targetVal}' added to active firewall blocks.";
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
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden">
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>

        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="max-w-6xl mx-auto space-y-8">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-slate-900">Security Monitor &amp; Automated Firewall</h1>
                        <p class="text-slate-500 text-sm mt-1">Monitor real-time threats, multi-IP rotation pool blocks, blocked computer systems, malware blocks, and locked accounts.</p>
                    </div>
                    <span class="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-slate-900 text-white text-xs font-bold">
                        <i data-lucide="shield-check" class="w-4 h-4 text-emerald-400"></i>
                        Unblock Actions Gated by PIN + 2FA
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
                <div class="grid grid-cols-2 lg:grid-cols-5 gap-4">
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
                    <div class="bg-white p-5 rounded-3xl border border-slate-200 shadow-sm col-span-2 lg:col-span-1">
                        <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Malware / 24h Alerts</p>
                        <p class="text-2xl font-extrabold text-slate-900 mt-1"><?php echo $malwareBlockedTotal; ?> / <?php echo $alerts24h; ?></p>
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
                            <p class="text-xs text-slate-500">Unblocking requires your 4-digit Admin Security PIN + Google Authenticator / Email OTP.</p>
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
                                    <th class="px-6 py-3.5 text-right">Action</th>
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
                                            <td class="px-6 py-4 text-right">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="unblock_firewall_entry">
                                                    <input type="hidden" name="block_id" value="<?php echo (int)$blk['id']; ?>">
                                                    <button type="submit" class="px-3.5 py-2 rounded-xl bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100 text-xs font-bold transition-colors">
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
                            <p class="text-xs text-slate-500">Chronological trail of logins, step-up checks, key rotations, API blocks, and antivirus detections.</p>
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
