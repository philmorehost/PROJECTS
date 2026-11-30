<?php
// php-version/admin/security.php
require_once '../includes/functions.php';
require_once '../includes/totp.php';

if (!isLoggedIn() || !isAdmin()) redirect('../login.php');

$user = getAuthUser(true);
$pageTitle = 'Security Settings - Admin Hub';
$db = Database::connect();
$error = '';
$success = '';

$hasPin = !empty($user['security_pin']);
$has2fa = !empty($user['two_factor_enabled']) && !empty($user['two_factor_secret']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Refresh the page and try again.';
    } elseif (payout_approval_locked_out((string)$user['email'])) {
        $error = 'Too many failed security verification attempts. Please wait 15 minutes.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'update_pin') {
            $currentPassword = (string)($_POST['current_password'] ?? '');
            $pin = trim((string)($_POST['security_pin'] ?? ''));
            $confirm_pin = trim((string)($_POST['confirm_pin'] ?? ''));
            $totpCode = preg_replace('/\s+/', '', (string)($_POST['totp_code'] ?? ''));

            if (!password_verify($currentPassword, (string)$user['password_hash'])) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Incorrect current admin password.';
            } elseif ($has2fa && (!preg_match('/^\d{6}$/', $totpCode) || !TOTP::verifyCode((string)$user['two_factor_secret'], $totpCode))) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Valid 6-digit Google Authenticator code is required to change your Security PIN.';
            } elseif (!preg_match('/^\d{4}$/', $pin)) {
                $error = 'Security PIN must be exactly 4 digits.';
            } elseif ($pin !== $confirm_pin) {
                $error = 'Security PIN confirmation does not match.';
            } else {
                clear_payout_approval_failures((string)$user['email']);
                $hashed_pin = password_hash($pin, PASSWORD_DEFAULT);
                $stmt = $db->prepare("UPDATE users SET security_pin = ? WHERE id = ?");
                $stmt->execute([$hashed_pin, $user['id']]);
                log_security_event('admin_pin_updated', 'Admin Security PIN updated.', 'warning', (int)$user['id']);
                $success = '4-digit Security PIN updated successfully.';
                $user = getAuthUser(true);
                $hasPin = !empty($user['security_pin']);

                @sendEmail($user['email'], 'Security PIN Updated', '<p>Your Admin 4-digit Security PIN has been updated. If you did not authorize this change, reset your password immediately.</p>');
            }
        } elseif ($action === 'enable_2fa') {
            $currentPassword = (string)($_POST['current_password'] ?? '');
            $secret = (string)($_SESSION['pending_admin_2fa_secret'] ?? '');
            $code = preg_replace('/\s+/', '', (string)($_POST['code'] ?? ''));

            if (empty($user['security_pin'])) {
                $error = 'Please configure your 4-digit Security PIN first before enabling Google Authenticator.';
            } elseif ($secret === '') {
                $error = '2FA setup session expired. Reload the page to scan a fresh QR code.';
            } elseif (!password_verify($currentPassword, (string)$user['password_hash'])) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Incorrect current admin password.';
            } elseif (!preg_match('/^\d{6}$/', $code) || !TOTP::verifyCode($secret, $code)) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Invalid 6-digit Google Authenticator code. Please scan the QR code and try again.';
            } else {
                clear_payout_approval_failures((string)$user['email']);
                $stmt = $db->prepare("UPDATE users SET two_factor_secret = ?, two_factor_enabled = 1 WHERE id = ?");
                $stmt->execute([$secret, $user['id']]);
                unset($_SESSION['pending_admin_2fa_secret']);
                log_security_event('admin_2fa_enabled', 'Google Authenticator 2FA enabled on admin account.', 'info', (int)$user['id']);
                $success = 'Google Authenticator 2FA enabled! It is now active for login and payout approvals.';
                $user = getAuthUser(true);
                $has2fa = true;

                @sendEmail($user['email'], 'Google Authenticator 2FA Enabled', '<p>Google Authenticator two-factor authentication has been enabled on your admin account.</p>');
            }
        } elseif ($action === 'disable_2fa') {
            $currentPassword = (string)($_POST['current_password'] ?? '');
            $pin = trim((string)($_POST['security_pin'] ?? ''));
            $code = preg_replace('/\s+/', '', (string)($_POST['code'] ?? ''));

            if (!password_verify($currentPassword, (string)$user['password_hash'])) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Incorrect current admin password.';
            } else {
                $stepup = verify_admin_stepup($user, $pin, $code, true);
                if (!$stepup['ok']) {
                    $error = $stepup['error'];
                } else {
                    $stmt = $db->prepare("UPDATE users SET two_factor_enabled = 0, two_factor_secret = NULL WHERE id = ?");
                    $stmt->execute([$user['id']]);
                    log_security_event('admin_2fa_disabled', 'Google Authenticator 2FA disabled on admin account.', 'critical', (int)$user['id']);
                    $success = 'Google Authenticator 2FA has been disabled. Note: Payout approvals will remain blocked until Google Authenticator is re-enabled.';
                    $user = getAuthUser(true);
                    $has2fa = false;

                    @sendEmail($user['email'], 'Security Alert: Google Authenticator Disabled', '<p>Google Authenticator 2FA was disabled on your admin account. Payout approvals are blocked until 2FA is re-enabled.</p>');
                }
            }
        } elseif ($action === 'change_password') {
            $currentPassword = (string)($_POST['current_password'] ?? '');
            $newPassword = (string)($_POST['new_password'] ?? '');
            $confirmPassword = (string)($_POST['confirm_password'] ?? '');
            $pin = trim((string)($_POST['security_pin'] ?? ''));
            $totpCode = preg_replace('/\s+/', '', (string)($_POST['totp_code'] ?? ''));

            $pwPolicyErr = validate_strong_password($newPassword);
            if (!password_verify($currentPassword, (string)$user['password_hash'])) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Incorrect current admin password.';
            } elseif ($pwPolicyErr !== null) {
                $error = $pwPolicyErr;
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'New password confirmation does not match.';
            } elseif ($hasPin && (!preg_match('/^\d{4}$/', $pin) || !password_verify($pin, (string)$user['security_pin']))) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Invalid 4-digit Security PIN.';
            } elseif ($has2fa && (!preg_match('/^\d{6}$/', $totpCode) || !TOTP::verifyCode((string)$user['two_factor_secret'], $totpCode))) {
                record_payout_approval_failure((string)$user['email']);
                $error = 'Invalid 6-digit Google Authenticator code.';
            } else {
                clear_payout_approval_failures((string)$user['email']);
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$newHash, $user['id']]);
                $user = getAuthUser(true);
                $user['password_hash'] = $newHash;
                establish_authenticated_session($user);
                log_security_event('admin_password_changed', 'Admin password rotated; all other active sessions invalidated.', 'warning', (int)$user['id']);
                $success = 'Admin password updated and all other active sessions have been revoked.';
                @sendEmail($user['email'], 'Admin Password Changed', '<p>Your administrator password was just changed and all other active sessions were signed out.</p>');
            }
        } elseif ($action === 'toggle_force_merchant_security') {
            $stepPin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
            $stepCode = trim((string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? '')));
            $stepCheck = verify_admin_stepup($user, $stepPin, $stepCode, false);
            if (!$stepCheck['ok']) {
                $error = $stepCheck['error'];
            } else {
                $enable = ((string)($_POST['enable'] ?? '0') === '1') ? '1' : '0';
                setConfig('force_merchant_security_setup', $enable);
                log_security_event('force_merchant_security_toggled', 'Admin set force_merchant_security_setup=' . $enable, 'critical', (int)$user['id']);
                $success = $enable === '1'
                    ? 'Mandatory Security PIN + 2FA Setup is now ENFORCED for all merchants.'
                    : 'Global Mandatory Merchant Security Setup enforcement turned OFF.';
            }
        }
    }
}

$forceMerchantSec = (getConfig('force_merchant_security_setup', '0') === '1');

// Generate & session-bind 2FA secret when not yet enabled
$new_secret = '';
$qrCodeUrl = '';
if (!$has2fa) {
    if (empty($_SESSION['pending_admin_2fa_secret'])) {
        $_SESSION['pending_admin_2fa_secret'] = TOTP::generateSecret(16);
    }
    $new_secret = (string)$_SESSION['pending_admin_2fa_secret'];
    $issuer = getConfig('site_name', 'Payhub') . ' Admin';
    if (class_exists('\Sonata\GoogleAuthenticator\GoogleQrUrl')) {
        $qrCodeUrl = \Sonata\GoogleAuthenticator\GoogleQrUrl::generate((string)$user['email'], $new_secret, $issuer);
    } else {
        $otpauth = TOTP::getOtpAuthUrl((string)$user['email'], $new_secret, $issuer);
        $qrCodeUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . rawurlencode($otpauth);
    }
}

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="max-w-5xl mx-auto space-y-8">
                <div>
                    <h1 class="text-2xl font-bold text-slate-900 mb-2">Security Settings</h1>
                    <p class="text-slate-500">Both your <strong>4-digit Security PIN</strong> and <strong>Google Authenticator</strong> are required to approve any payout.</p>
                </div>

                <?php if ($error): ?>
                    <div class="p-4 bg-red-50 text-red-700 rounded-2xl border border-red-200 font-semibold text-sm">
                        <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-200 font-semibold text-sm">
                        <?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <div class="grid md:grid-cols-2 gap-8">
                    <!-- Security PIN -->
                    <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                        <div class="flex items-center justify-between gap-3 mb-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 bg-indigo-50 rounded-xl flex items-center justify-center text-indigo-600">
                                    <i data-lucide="lock" class="w-5 h-5"></i>
                                </div>
                                <h3 class="font-bold text-slate-900">4-Digit Security PIN</h3>
                            </div>
                            <span class="px-2.5 py-1 rounded-full text-[10px] font-bold uppercase <?php echo $hasPin ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-amber-50 text-amber-700 border border-amber-200'; ?>">
                                <?php echo $hasPin ? 'Configured' : 'Not Set'; ?>
                            </span>
                        </div>
                        <p class="text-sm text-slate-500 mb-6">Required alongside Google Authenticator for payout approvals, gateway key updates, and merchant risk overrides.</p>

                        <form method="POST" class="space-y-4">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="update_pin">
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Current Admin Password</label>
                                <input type="password" name="current_password" required autocomplete="current-password" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-sm">
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">New 4-Digit PIN</label>
                                    <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-center text-xl tracking-widest">
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Confirm PIN</label>
                                    <input type="password" name="confirm_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-center text-xl tracking-widest">
                                </div>
                            </div>
                            <?php if ($has2fa): ?>
                                <div>
                                    <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Google Authenticator Code</label>
                                    <input type="text" name="totp_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="000000" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-center font-mono text-lg font-bold tracking-[0.4em]">
                                </div>
                            <?php endif; ?>
                            <button type="submit" class="w-full bg-slate-900 text-white py-3 rounded-xl font-bold hover:bg-slate-800 transition-all">Save Security PIN</button>
                        </form>
                    </div>

                    <!-- Google Authenticator 2FA -->
                    <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                        <div class="flex items-center justify-between gap-3 mb-4">
                            <div class="flex items-center gap-3">
                                <div class="w-10 h-10 bg-indigo-50 rounded-xl flex items-center justify-center text-indigo-600">
                                    <i data-lucide="shield-check" class="w-5 h-5"></i>
                                </div>
                                <h3 class="font-bold text-slate-900">Google Authenticator</h3>
                            </div>
                            <span class="px-2.5 py-1 rounded-full text-[10px] font-bold uppercase <?php echo $has2fa ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'; ?>">
                                <?php echo $has2fa ? 'Active' : 'Required for Payouts'; ?>
                            </span>
                        </div>

                        <?php if ($has2fa): ?>
                            <div class="bg-emerald-50 p-4 rounded-2xl border border-emerald-100 flex items-center gap-3 mb-6">
                                <i data-lucide="check-circle" class="text-emerald-600 w-5 h-5 shrink-0"></i>
                                <span class="text-sm font-bold text-emerald-700">Google Authenticator is active on your account.</span>
                            </div>
                            <form method="POST" class="space-y-4 border-t border-slate-100 pt-5" onsubmit="return confirm('Disabling Google Authenticator will block all payout approvals until re-enabled. Continue?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="disable_2fa">
                                <p class="text-xs text-slate-500">To disable 2FA, confirm your password, 4-digit PIN, and current Authenticator code:</p>
                                <input type="password" name="current_password" required placeholder="Current Admin Password" class="w-full px-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none">
                                <div class="grid grid-cols-2 gap-3">
                                    <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="w-full px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono font-bold">
                                    <input type="text" name="code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="6-Digit 2FA" class="w-full px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono font-bold">
                                </div>
                                <button type="submit" class="w-full bg-red-50 text-red-600 py-3 rounded-xl font-bold hover:bg-red-100 transition-all border border-red-200">Disable Google Authenticator</button>
                            </form>
                        <?php else: ?>
                            <div class="space-y-4">
                                <div class="text-center">
                                    <div class="p-3 bg-white border border-slate-200 rounded-2xl shadow-inner inline-block">
                                        <img src="<?php echo htmlspecialchars($qrCodeUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Google Authenticator QR Code" class="w-40 h-40">
                                    </div>
                                    <p class="mt-2 text-[11px] text-slate-500">Manual Setup Key: <code class="px-2 py-0.5 bg-slate-100 rounded font-mono font-bold text-slate-800"><?php echo htmlspecialchars($new_secret, ENT_QUOTES, 'UTF-8'); ?></code></p>
                                </div>
                                <p class="text-xs text-slate-500">1. Scan the QR code with Google Authenticator.<br>2. Enter your admin password and the 6-digit code below.</p>
                                <form method="POST" class="space-y-3">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="enable_2fa">
                                    <input type="password" name="current_password" placeholder="Current Admin Password" required <?php echo !$hasPin ? 'disabled' : ''; ?> class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none disabled:opacity-50">
                                    <input type="text" name="code" inputmode="numeric" maxlength="6" pattern="\d{6}" placeholder="000000" required <?php echo !$hasPin ? 'disabled' : ''; ?> class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-center text-xl font-bold tracking-[0.5em] disabled:opacity-50">

                                    <?php if (!$hasPin): ?>
                                        <p class="text-[11px] text-rose-600 font-bold">Set your 4-Digit Security PIN on the left first.</p>
                                    <?php endif; ?>

                                    <button type="submit" <?php echo !$hasPin ? 'disabled' : ''; ?> class="w-full bg-indigo-600 text-white py-3 rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 disabled:opacity-50 disabled:shadow-none">Enable Google Authenticator</button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Rotate Admin Password & Revoke Sessions -->
                <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                    <div class="flex items-center gap-3 mb-2">
                        <div class="w-10 h-10 bg-rose-50 rounded-xl flex items-center justify-center text-rose-600">
                            <i data-lucide="key-round" class="w-5 h-5"></i>
                        </div>
                        <div>
                            <h3 class="font-bold text-slate-900">Rotate Admin Password &amp; Revoke Active Sessions</h3>
                            <p class="text-xs text-slate-500">Changing your password immediately signs out all other browsers and sessions.</p>
                        </div>
                    </div>
                    <form method="POST" class="grid md:grid-cols-3 gap-4 mt-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="change_password">
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Current Password</label>
                            <input type="password" name="current_password" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">New Strong Password</label>
                            <input type="password" name="new_password" minlength="8" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Confirm New Password</label>
                            <input type="password" name="confirm_password" minlength="8" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                        </div>
                        <?php if ($hasPin): ?>
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">4-Digit Security PIN</label>
                                <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono font-bold">
                            </div>
                        <?php endif; ?>
                        <?php if ($has2fa): ?>
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Google Authenticator Code</label>
                                <input type="text" name="totp_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="000000" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono font-bold">
                            </div>
                        <?php endif; ?>
                        <div class="flex items-end">
                            <button type="submit" class="w-full bg-slate-900 text-white py-3 px-6 rounded-xl font-bold hover:bg-slate-800 transition-all">Rotate Password</button>
                        </div>
                    </form>
                </div>

                <!-- Mandatory Merchant Security PIN + 2FA Enforcement Policy -->
                <div class="bg-white p-8 rounded-[2rem] border <?php echo $forceMerchantSec ? 'border-indigo-300 bg-indigo-50/20' : 'border-slate-200'; ?> shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-6">
                    <div class="space-y-1.5">
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-extrabold uppercase tracking-wider text-indigo-600">Platform Merchant Policy</span>
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase <?php echo $forceMerchantSec ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'; ?>">
                                <?php echo $forceMerchantSec ? 'Enforced Globally' : 'Off'; ?>
                            </span>
                        </div>
                        <h3 class="font-bold text-slate-900 text-lg">Force Security PIN + Google Auth / Email OTP Setup for All Merchants</h3>
                        <p class="text-xs text-slate-500 max-w-2xl leading-relaxed">
                            When enabled, merchants who have not configured their 4-digit Security PIN + 2FA are locked to the Security Setup screen and their API stops until setup is finished. Compliant merchants continue receiving website payments seamlessly.
                        </p>
                    </div>
                    <form method="POST" class="shrink-0">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="toggle_force_merchant_security">
                        <input type="hidden" name="enable" value="<?php echo $forceMerchantSec ? '0' : '1'; ?>">
                        <button type="submit" class="px-6 py-3.5 rounded-xl font-bold text-sm transition-all <?php echo $forceMerchantSec ? 'bg-slate-900 text-white hover:bg-slate-800' : 'bg-indigo-600 text-white hover:bg-indigo-700 shadow-lg shadow-indigo-600/20'; ?>">
                            <?php echo $forceMerchantSec ? 'Disable Forced Merchant Setup' : 'Force PIN + 2FA for All Merchants'; ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </main>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        });
    </script>
</body>
</html>
