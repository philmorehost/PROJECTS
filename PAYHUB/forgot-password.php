<?php
// php-version/forgot-password.php
require_once 'includes/functions.php';

$success_msg = '';
$error_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token. Please reload the page and try again.";
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $ip = getClientIp();

        if (security_rate_limit_exceeded('pwd_reset_ip', $ip, 10, 3600)) {
            $error_msg = "Too many password recovery attempts. Please try again later.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_msg = "Please enter a valid email address.";
        } else {
            security_rate_limit_record('pwd_reset_ip', $ip);
            ensure_security_guard_table();
            $db = Database::connect();
            $stmt = $db->prepare("SELECT id, email, business_name, is_deleted FROM users WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && (int)($user['is_deleted'] ?? 0) === 0 && email_send_allowed($email, 'password_reset')) {
                // Invalidate previous unused reset tokens for this user
                $db->prepare("UPDATE password_reset_tokens SET used = 1 WHERE user_id = ? AND used = 0")
                   ->execute([(int)$user['id']]);

                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = date('Y-m-d H:i:s', time() + 1800); // 30 minutes

                $ins = $db->prepare("INSERT INTO password_reset_tokens (user_id, token_hash, expires_at, used, ip_address) VALUES (?, ?, ?, 0, ?)");
                $ins->execute([(int)$user['id'], $tokenHash, $expiresAt, substr($ip, 0, 64)]);

                $resetUrl = BASE_URL . "reset-password.php?token=" . rawurlencode($rawToken);
                $safeResetUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
                $siteName = htmlspecialchars((string)getConfig('site_name', 'Payhub'), ENT_QUOTES, 'UTF-8');
                $body = "
                    <h2 style='color:#0f172a;margin:0 0 12px'>Password Reset Request</h2>
                    <p style='color:#475569;margin:0 0 20px'>We received a request to reset your {$siteName} password. Click the secure button below within 30 minutes to set a new password:</p>
                    <p style='margin:0 0 24px'>
                        <a href='{$safeResetUrl}' style='display:inline-block;padding:14px 26px;background:#4f46e5;color:#ffffff;text-decoration:none;border-radius:12px;font-weight:700;'>Reset Password</a>
                    </p>
                    <p style='color:#94a3b8;font-size:13px;margin:0'>If you did not request this reset, you can safely ignore this email — your password will remain unchanged.</p>";
                @sendEmail($email, "Password Reset Instructions - " . getConfig('site_name', 'Payhub'), $body);
                log_security_event('password_reset_requested', "Password reset link issued for user #{$user['id']}", 'info', (int)$user['id']);
            }

            // Always return identical message to prevent account enumeration
            $success_msg = "If an account exists with this email, you will receive password reset instructions shortly.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - Payhub</title>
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
            <h1 class="text-2xl font-bold text-slate-900">Reset your password</h1>
            <p class="text-slate-500 mt-2">Enter your email and we'll send you a secure recovery link</p>
        </div>

        <div class="bg-white p-8 rounded-[2.5rem] border border-slate-200 shadow-xl shadow-slate-200/50">
            <?php if ($success_msg): ?>
                <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 text-sm font-medium">
                    <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            <?php if ($error_msg): ?>
                <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 text-sm font-medium">
                    <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="space-y-6">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                <div>
                    <label class="block text-xs font-bold text-slate-500 uppercase tracking-widest mb-2">Email Address</label>
                    <div class="relative">
                        <i data-lucide="mail" class="w-5 h-5 text-slate-400 absolute left-4 top-1/2 -translate-y-1/2"></i>
                        <input type="email" name="email" required placeholder="name@company.com" class="w-full pl-12 pr-4 py-4 bg-slate-50 border border-slate-200 rounded-2xl outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all">
                    </div>
                </div>
                <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 flex items-center justify-center gap-2">
                    Send Reset Link
                    <i data-lucide="arrow-right" class="w-5 h-5"></i>
                </button>
            </form>

            <div class="mt-8 pt-8 border-t border-slate-100 text-center">
                <a href="login.php" class="text-sm font-bold text-indigo-600 hover:text-indigo-700 flex items-center justify-center gap-2">
                    <i data-lucide="arrow-left" class="w-4 h-4"></i>
                    Back to Sign In
                </a>
            </div>
        </div>
    </div>
    <script>lucide.createIcons();</script>
</body>
</html>
