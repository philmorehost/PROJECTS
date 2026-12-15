<?php
/**
 * Admin Self-Rescue Unblock — accessible even when IP/device is blocked.
 * Requires Security PIN + Google Auth / Email OTP (step-up) to whitelist current IP and clear device blocks.
 */
require_once __DIR__ . '/../includes/functions.php';

$db = Database::connect();
payhub_ensure_firewall_tables();
ensure_security_guard_table();

$msg = '';
$err = '';
$currentIp = getClientIp();
$deviceKeys = function_exists('payhub_candidate_device_keys') ? payhub_candidate_device_keys() : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $err = 'Invalid security token.';
    } else {
        $email = trim(strtolower((string)($_POST['email'] ?? '')));
        $pin = trim((string)($_POST['stepup_pin'] ?? ''));
        $code = trim((string)($_POST['stepup_code'] ?? ''));
        if ($email === '' || $pin === '' || $code === '') {
            $err = 'Email, Security PIN and OTP code are required.';
        } else {
            $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(email)=? AND role='admin' LIMIT 1");
            $stmt->execute([$email]);
            $adminUser = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$adminUser) {
                $err = 'Admin account not found.';
            } else {
                $chk = verify_admin_stepup($adminUser, $pin, $code, false);
                if (!$chk['ok']) {
                    $err = $chk['error'];
                } else {
                    $wl = payhub_whitelist_ip($currentIp, 'Self-rescue via self-unblock.php', (int)$adminUser['id']);
                    $cleared = 0;
                    foreach ($deviceKeys as $dk) {
                        if ($dk !== '') $cleared += payhub_unblock_target_and_correlations('device', $dk, (int)$adminUser['id']);
                    }
                    $pool = function_exists('payhub_compute_subnet_pool') ? payhub_compute_subnet_pool($currentIp) : '';
                    if ($pool !== '') payhub_unblock_target_and_correlations('cidr', $pool, (int)$adminUser['id']);
                    if (!empty($_COOKIE['__ph_hw'])) $_SESSION['__ph_hw_verified'] = preg_replace('/[^a-f0-9]/','',strtolower((string)$_COOKIE['__ph_hw']));
                    log_security_event('admin_self_rescue_unblock', "Admin self-rescue unblocked IP {$currentIp} and {$cleared} device vectors via self-unblock.php", 'info', (int)$adminUser['id']);
                    $msg = ($wl['ok'] ?? false ? $wl['message'] : "IP {$currentIp} processed") . " — device blocks cleared: {$cleared}. You may now log in.";
                }
            }
        }
    }
}
$pageTitle = 'Admin Self-Rescue Unblock';
include __DIR__ . '/../includes/dashboard-head.php';
?>
<body class="bg-slate-50 min-h-screen flex items-center justify-center p-6">
<div class="max-w-lg w-full bg-white rounded-3xl border-2 border-amber-300 shadow-xl p-8">
    <h1 class="text-xl font-bold text-slate-900">Admin Self-Rescue</h1>
    <p class="text-xs text-slate-500 mt-1">If your device or IP was blocked by the firewall, enter your admin email, Security PIN and OTP to whitelist <strong><?php echo htmlspecialchars($currentIp); ?></strong> and clear this browser's device blocks.</p>
    <?php if ($msg): ?><div class="mt-4 p-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl text-sm font-bold"><?php echo htmlspecialchars($msg); ?></div><?php endif; ?>
    <?php if ($err): ?><div class="mt-4 p-3 bg-rose-50 border border-rose-200 text-rose-800 rounded-xl text-sm font-bold"><?php echo htmlspecialchars($err); ?></div><?php endif; ?>
    <form method="POST" class="mt-6 space-y-3">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
        <label class="block text-xs font-bold">Admin Email</label><input type="email" name="email" required class="w-full px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm">
        <label class="block text-xs font-bold">Security PIN</label><input type="password" name="stepup_pin" required maxlength="6" class="w-full px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm">
        <label class="block text-xs font-bold">Google Auth / Email OTP</label><div class="flex gap-2"><input type="text" name="stepup_code" required maxlength="6" class="flex-1 px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm font-mono"><button type="button" onclick="fetch('<?php echo BASE_URL; ?>ajax-stepup-otp.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'csrf_token='+document.querySelector('input[name=csrf_token]').value}).then(r=>r.json()).then(d=>alert(d.message))" class="px-3 py-2.5 bg-white border rounded-xl text-xs font-bold">Send OTP</button></div>
        <div class="text-xs text-slate-500">Current IP: <?php echo htmlspecialchars($currentIp); ?> · Device: <?php echo htmlspecialchars(implode(', ', array_slice($deviceKeys,0,2))); ?>…</div>
        <button type="submit" class="w-full py-3 bg-amber-600 text-white rounded-xl font-bold text-sm">Unblock My IP & Device (PIN+OTP)</button>
    </form>
    <a href="security-logs.php" class="block text-center mt-4 text-xs text-indigo-600 font-bold">Back to Security Monitor</a>
</div>
</body></html>
