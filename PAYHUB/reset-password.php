<?php
// php-version/reset-password.php
require_once 'includes/functions.php';
require_once 'includes/totp.php';

ensure_security_guard_table();
$db = Database::connect();

$rawToken = trim((string)($_GET['token'] ?? ($_POST['token'] ?? '')));
$success_msg = '';
$error_msg = '';
$tokenRow = null;
$targetUser = null;

if (preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
    $tokenHash = hash('sha256', $rawToken);
    $now = date('Y-m-d H:i:s');
    $stmt = $db->prepare("SELECT * FROM password_reset_tokens WHERE token_hash = ? AND used = 0 AND expires_at > ? LIMIT 1");
    $stmt->execute([$tokenHash, $now]);
    $tokenRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($tokenRow) {
        $uStmt = $db->prepare("SELECT * FROM users WHERE id = ? AND COALESCE(is_deleted, 0) = 0 LIMIT 1");
        $uStmt->execute([(int)$tokenRow['user_id']]);
        $targetUser = $uStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

$adminRequiresPin = $targetUser && ($targetUser['role'] ?? '') === 'admin' && !empty($targetUser['security_pin']);
$userRequiresTotp = $targetUser && !empty($targetUser['two_factor_enabled']) && !empty($targetUser['two_factor_secret']);

if (!$tokenRow || !$targetUser) {
    $error_msg = "This password reset link is invalid or has expired. Please request a new reset link.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token. Please reload and try again.";
    } elseif (security_rate_limit_exceeded('pwd_reset_verify', (string)$targetUser['email'], 5, 900)) {
        $error_msg = "Too many failed verification attempts. Please wait 15 minutes.";
    } else {
        $pass = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $pin = trim((string)($_POST['security_pin'] ?? ''));
        $totp = preg_replace('/\s+/', '', (string)($_POST['totp_code'] ?? ''));

        $pwErr = validate_strong_password($pass);
        if ($pwErr !== null) {
            $error_msg = $pwErr;
        } elseif ($pass !== $confirm) {
            $error_msg = "Passwords do not match.";
        } elseif ($adminRequiresPin && (!preg_match('/^\d{4}$/', $pin) || !password_verify($pin, (string)$targetUser['security_pin']))) {
            security_rate_limit_record('pwd_reset_verify', (string)$targetUser['email']);
            $error_msg = "Invalid 4-digit Admin Security PIN.";
        } elseif ($userRequiresTotp && (!preg_match('/^\d{6}$/', $totp) || !TOTP::verifyCode((string)$targetUser['two_factor_secret'], $totp))) {
            security_rate_limit_record('pwd_reset_verify', (string)$targetUser['email']);
            $error_msg = "Invalid 6-digit Google Authenticator code.";
        } else {
            $db->beginTransaction();
            try {
                $consume = $db->prepare("UPDATE password_reset_tokens SET used = 1 WHERE id = ? AND used = 0");
                $consume->execute([(int)$tokenRow['id']]);
                if ($consume->rowCount() !== 1) {
                    throw new RuntimeException('Reset token was already used.');
                }

                $newHash = password_hash($pass, PASSWORD_DEFAULT);
                $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                   ->execute([$newHash, (int)$targetUser['id']]);
                $db->commit();

                security_rate_limit_clear('login_fail_email', (string)$targetUser['email']);
                security_rate_limit_clear('pwd_reset_verify', (string)$targetUser['email']);
                log_security_event('password_reset_completed', "Password reset completed for user #{$targetUser['id']}; all sessions invalidated.", 'warning', (int)$targetUser['id']);
                @sendEmail((string)$targetUser['email'], 'Security Alert: Your Password Was Reset', '<p>Your PayHub password was reset and all active sessions have been signed out. If you did not perform this reset, contact support immediately.</p>');
                $success_msg = "Your password has been updated and all previous sessions have been signed out.";
            } catch (\Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $error_msg = "This reset link has already been used or expired.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set New Password - Payhub</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>body { font-family: 'Inter', sans-serif; }</style>
    <?php echo payhub_render_head_device_guard(); ?>
    <script defer src="assets/js/upload-shield.js?v=1.3.5"></script>
    <script defer src="<?php echo BASE_URL; ?>assets/js/instant-nav.js?v=1.3.5"></script>
</head>
<body class="bg-slate-50 text-slate-900 min-h-screen flex items-center justify-center p-4">
    <div class="max-w-md w-full">
        <div class="text-center mb-10">
            <a href="index.php" class="inline-flex items-center justify-center gap-3 mb-8 w-full">
                <?php $logo = getConfig('site_logo'); ?>
                <?php if ($logo): ?>
                    <img src="<?php echo BASE_URL; ?>uploads/<?php echo htmlspecialchars((string)$logo, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars((string)getConfig('site_name','PayHub'), ENT_QUOTES,'UTF-8'); ?>" class="h-24 sm:h-28 max-h-[112px] sm:max-h-[132px] w-auto max-w-[360px] sm:max-w-[420px] object-contain drop-shadow-sm">
                <?php else: ?>
                    <span class="inline-flex items-center gap-2"><span class="w-10 h-10 bg-indigo-600 rounded-xl flex items-center justify-center shrink-0"><i data-lucide="credit-card" class="text-white w-6 h-6"></i></span><span class="text-2xl font-bold tracking-tight text-slate-900"><?php echo htmlspecialchars((string)getConfig('site_name', 'Payhub'), ENT_QUOTES, 'UTF-8'); ?></span></span>
                <?php endif; ?>
            </a>
            <h1 class="text-2xl font-bold text-slate-900">Set new password</h1>
            <p class="text-slate-500 mt-2">Choose a strong password (8+ chars, upper, lower, number/symbol)</p>
        </div>

        <div class="bg-white p-8 rounded-[2.5rem] border border-slate-200 shadow-xl shadow-slate-200/50">
            <?php if ($success_msg): ?>
                <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 text-sm font-medium">
                    <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <a href="login.php" class="w-full bg-slate-900 text-white py-4 rounded-2xl font-bold hover:bg-slate-800 transition-all shadow-lg flex items-center justify-center gap-2">
                    Sign In Now
                </a>
            <?php elseif (!$tokenRow || !$targetUser): ?>
                <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 text-sm font-medium">
                    <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <a href="forgot-password.php" class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold hover:bg-indigo-700 transition-all flex items-center justify-center gap-2">
                    Request New Reset Link
                </a>
            <?php else: ?>
                <?php if ($error_msg): ?>
                    <div class="mb-6 p-4 bg-red-50 text-red-700 rounded-2xl border border-red-100 text-sm font-medium">
                        <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <form method="POST" class="space-y-5">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($rawToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <div>
                        <label class="block text-xs font-bold text-slate-500 uppercase tracking-widest mb-2">New Password</label>
                        <input type="password" name="password" minlength="8" required placeholder="••••••••" class="w-full px-4 py-4 bg-slate-50 border border-slate-200 rounded-2xl outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-500 uppercase tracking-widest mb-2">Confirm Password</label>
                        <input type="password" name="confirm_password" minlength="8" required placeholder="••••••••" class="w-full px-4 py-4 bg-slate-50 border border-slate-200 rounded-2xl outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all">
                    </div>
                    <?php if ($adminRequiresPin): ?>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase tracking-widest mb-2">Admin 4-Digit Security PIN</label>
                            <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="••••" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl text-center font-mono text-xl font-bold tracking-[0.4em]">
                        </div>
                    <?php endif; ?>
                    <?php if ($userRequiresTotp): ?>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase tracking-widest mb-2">Google Authenticator Code</label>
                            <input type="text" name="totp_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="000000" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl text-center font-mono text-xl font-bold tracking-[0.4em]">
                        </div>
                    <?php endif; ?>
                    <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">
                        Update Password
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <script>lucide.createIcons();</script>
</body>
</html>
