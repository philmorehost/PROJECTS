<?php
/**
 * Merchant Security Center:
 *  - Configure 4-Digit Security PIN
 *  - Configure Google Authenticator (TOTP) OR Verified Email OTP 2FA
 *  - Satisfies Admin-Forced Security Setup Gate to unlock Portal & API operations
 */
require_once '../includes/functions.php';
require_once '../includes/totp.php';

if (!isLoggedIn()) {
    redirect('../login.php');
}
if (isAdmin()) {
    redirect('../admin/security.php');
}

$user = getAuthUser(true);
$db = Database::connect();
$pageTitle = 'Security PIN & 2FA - Payhub';

$success_msg = '';
$error_msg = '';

// Unified Security Delegation: resolve master for sub-accounts
$isSubAccount = function_exists('payhub_is_subaccount') ? payhub_is_subaccount($user) : !empty($user['parent_id']);
$masterUser = function_exists('payhub_effective_security_user') ? payhub_effective_security_user($user) : $user;
$masterInfo = function_exists('payhub_master_display_info') ? payhub_master_display_info($user) : ['master_email'=>($masterUser['email'] ?? $user['email'])];

$hasPin = !empty($masterUser['security_pin']);
$hasTotp = !empty($masterUser['two_factor_enabled']) && !empty($masterUser['two_factor_secret']);
$hasEmail2fa = !empty($masterUser['email_otp_2fa_enabled']);
$setupComplete = has_completed_security_setup($user);
$isForced = merchant_security_setup_forced($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = 'Security token expired. Please reload and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        // When setup is already complete, modifying PIN or 2FA requires full step-up (enforced by portal guard + double-checked here)
        if ($setupComplete && !in_array($action, ['send_email_2fa_setup_otp'], true)) {
            $stepPin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
            $stepCode = trim((string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? '')));
            $chk = verify_user_stepup($user, $stepPin, $stepCode, false);
            if (!$chk['ok']) {
                $error_msg = $chk['error'];
                $action = '';
            }
        }

        if ($isSubAccount) {
            $error_msg = 'Security is managed by your primary master account (' . htmlspecialchars($masterInfo['master_email'] ?? $masterUser['email'] ?? '', ENT_QUOTES, 'UTF-8') . '). Please switch to your master account to manage the Security PIN and 2FA — all sub-accounts share the same credentials.';
            $action = '';
        }

        if ($action === 'set_pin') {
            $currentPassword = (string)($_POST['current_password'] ?? '');
            $newPin = trim((string)($_POST['new_pin'] ?? ''));
            $confirmPin = trim((string)($_POST['confirm_pin'] ?? ''));

            // Current password is always verified against the acting user's own password (sub or master)
            if (!password_verify($currentPassword, (string)$user['password_hash'])) {
                $error_msg = 'Incorrect account password.';
            } elseif (!preg_match('/^\d{4}$/', $newPin)) {
                $error_msg = 'Security PIN must be an exact 4-digit number.';
            } elseif (in_array($newPin, ['0000', '1111', '1234', '2222', '3333', '4444', '5555', '6666', '7777', '8888', '9999'], true)) {
                $error_msg = 'Choose a stronger 4-digit PIN (avoid sequential or repeated digits like 1234 or 0000).';
            } elseif ($newPin !== $confirmPin) {
                $error_msg = 'PIN confirmation does not match.';
            } else {
                $pinHash = password_hash($newPin, PASSWORD_DEFAULT);
                $masterIdForUpdate = (int)($masterUser['id'] ?? $user['id']);
                $db->prepare("UPDATE users SET security_pin = ? WHERE id = ?")->execute([$pinHash, $masterIdForUpdate]);
                log_security_event('merchant_pin_configured', "Merchant #{$user['id']} configured/updated their 4-digit Security PIN.", 'info', (int)$user['id']);
                $success_msg = '4-digit Security PIN saved successfully!';
                $user = getAuthUser(true);
            }
        } elseif ($action === 'enable_totp') {
            $pendingSecret = (string)($_SESSION['merchant_pending_totp_secret'] ?? '');
            $verifyCode = preg_replace('/\s+/', '', (string)($_POST['verify_totp_code'] ?? ''));

            if ($pendingSecret === '') {
                $error_msg = '2FA setup session expired. Please scan the new QR code and try again.';
            } elseif (!preg_match('/^\d{6}$/', $verifyCode) || !TOTP::verifyCode($pendingSecret, $verifyCode)) {
                $error_msg = 'Invalid 6-digit Google Authenticator code. Check your phone clock and try again.';
            } else {
                $masterIdForUpdate = (int)($masterUser['id'] ?? $user['id']);
                $db->prepare("UPDATE users SET two_factor_secret = ?, two_factor_enabled = 1 WHERE id = ?")
                   ->execute([$pendingSecret, $masterIdForUpdate]);
                unset($_SESSION['merchant_pending_totp_secret']);
                log_security_event('merchant_totp_enabled', "Merchant #{$user['id']} enabled Google Authenticator 2FA.", 'info', (int)$user['id']);
                $success_msg = 'Google Authenticator 2FA enabled successfully!';
                $user = getAuthUser(true);
            }
        } elseif ($action === 'disable_totp') {
            if (!$hasEmail2fa && $isForced) {
                $error_msg = 'Enable Verified Email OTP 2FA first before turning off Google Authenticator while mandatory 2FA is active.';
            } else {
                $masterIdForUpdate = (int)($masterUser['id'] ?? $user['id']);
                $db->prepare("UPDATE users SET two_factor_enabled = 0, two_factor_secret = NULL WHERE id = ?")
                   ->execute([$masterIdForUpdate]);
                log_security_event('merchant_totp_disabled', "Merchant #{$user['id']} disabled Google Authenticator 2FA.", 'warning', (int)$user['id']);
                $success_msg = 'Google Authenticator has been turned off.';
                $user = getAuthUser(true);
            }
        } elseif ($action === 'enable_email_2fa') {
            $emailCode = preg_replace('/\s+/', '', (string)($_POST['email_setup_code'] ?? ''));
            if (!verify_otp((string)$user['email'], $emailCode, 'email_2fa_setup') && !verify_otp((string)$user['email'], $emailCode, 'action_stepup')) {
                $error_msg = 'Invalid or expired 6-digit email verification code. Click "Send Setup Code" and enter the fresh code.';
            } else {
                $masterIdForUpdate = (int)($masterUser['id'] ?? $user['id']);
                $db->prepare("UPDATE users SET email_otp_2fa_enabled = 1 WHERE id = ?")
                   ->execute([$masterIdForUpdate]);
                log_security_event('merchant_email_2fa_enabled', "Merchant #{$user['id']} enrolled Verified Email OTP 2FA.", 'info', (int)$user['id']);
                $success_msg = 'Verified Email OTP 2FA enabled successfully!';
                $user = getAuthUser(true);
            }
        }
    }
}

$hasPin = !empty($masterUser['security_pin']);
$hasTotp = !empty($masterUser['two_factor_enabled']) && !empty($masterUser['two_factor_secret']);
$hasEmail2fa = !empty($masterUser['email_otp_2fa_enabled']);
$setupComplete = has_completed_security_setup($user);
$isSubAccount = function_exists('payhub_is_subaccount') ? payhub_is_subaccount($user) : !empty($user['parent_id']);

$pendingTotpSecret = '';
$totpQrUrl = '';
if (!$hasTotp) {
    if (empty($_SESSION['merchant_pending_totp_secret'])) {
        $_SESSION['merchant_pending_totp_secret'] = TOTP::generateSecret();
    }
    $pendingTotpSecret = (string)$_SESSION['merchant_pending_totp_secret'];
    $issuer = getConfig('site_name', 'Payhub');
    $effectiveEmailForTotp = (string)($masterUser['email'] ?? $user['email']);
    $totpQrUrl = TOTP::getQRCodeUrl($effectiveEmailForTotp, $pendingTotpSecret, $issuer);
}

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="max-w-5xl mx-auto space-y-8">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-slate-900">Security PIN &amp; Two-Factor Authentication</h1>
                        <p class="text-slate-500 text-sm mt-1">Protect every account action, payout, and API credential with your 4-digit PIN + Google Authenticator or Email OTP.</p>
                    </div>
                    <?php if ($setupComplete): ?>
                        <span class="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-bold">
                            <i data-lucide="shield-check" class="w-4 h-4"></i>
                            Security Setup Complete &amp; Active
                        </span>
                    <?php else: ?>
                        <span class="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-bold">
                            <i data-lucide="shield-alert" class="w-4 h-4"></i>
                            Action Required: Complete Setup Below
                        </span>
                    <?php endif; ?>
                </div>

                <?php if (!$setupComplete && $isForced): ?>
                    <div class="p-6 rounded-3xl bg-rose-600 text-white shadow-xl shadow-rose-600/20 flex items-start gap-4">
                        <i data-lucide="lock" class="w-7 h-7 shrink-0 mt-0.5"></i>
                        <div>
                            <h2 class="text-lg font-bold">Mandatory Security Setup Required by Platform Administration</h2>
                            <p class="text-sm text-rose-100 mt-1">
                                Your dashboard actions and API operations are temporarily paused until you complete <strong>both Step 1 (4-Digit Security PIN)</strong> and <strong>Step 2 (Google Authenticator OR Email OTP 2FA)</strong> below. Once both are active, your portal and website payment API will resume automatically.
                            </p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($success_msg !== ''): ?>
                    <div class="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm font-bold flex items-center gap-3">
                        <i data-lucide="check-circle-2" class="w-5 h-5 text-emerald-600 shrink-0"></i>
                        <span><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($error_msg !== ''): ?>
                    <div class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-sm font-bold flex items-center gap-3">
                        <i data-lucide="alert-triangle" class="w-5 h-5 text-rose-600 shrink-0"></i>
                        <span><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($isSubAccount): ?>
                    <div class="p-6 rounded-3xl bg-indigo-900 text-white shadow-xl relative overflow-hidden flex gap-4 items-start">
                        <div class="w-10 h-10 rounded-2xl bg-white/10 flex items-center justify-center shrink-0 mt-0.5"><i data-lucide="shield-check" class="w-5 h-5 text-indigo-200"></i></div>
                        <div>
                            <h3 class="font-bold text-base">Unified Master Account Security</h3>
                            <p class="text-sm text-indigo-100 mt-1 leading-relaxed">This company (<strong><?php echo htmlspecialchars($user['business_name'] ?? $user['email'], ENT_QUOTES, 'UTF-8'); ?></strong>) is protected under your primary master account's single Security PIN and Email OTP / Authenticator (<strong><?php echo htmlspecialchars($masterInfo['master_email'], ENT_QUOTES, 'UTF-8'); ?></strong>). Any verification code requested while managing this sub-account is delivered to your master email, and the 6-digit code from your master Authenticator app validates across all companies. Unlocking step-up for the master unlocks all sub-account views within this session — no redundant prompts when switching. Rate limiting &amp; lockouts are centrally managed on the master.</p>
                            <p class="text-xs text-indigo-200 mt-3">Need to update PIN or 2FA? <a href="<?php echo BASE_URL; ?>merchant/sub-accounts.php" class="underline font-bold">Switch to your master account</a> and manage it in Security Settings — changes apply instantly to all sub-accounts.</p>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="grid lg:grid-cols-2 gap-8 <?php echo $isSubAccount ? 'opacity-60 pointer-events-none select-none' : ''; ?>">
                    <!-- Step 1: 4-Digit Security PIN -->
                    <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm space-y-6">
                        <div class="flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <div class="w-11 h-11 rounded-2xl bg-indigo-50 text-indigo-600 flex items-center justify-center">
                                    <i data-lucide="key-round" class="w-5 h-5"></i>
                                </div>
                                <div>
                                    <span class="text-[10px] font-bold uppercase tracking-widest text-indigo-600">Step 1 of 2</span>
                                    <h3 class="text-lg font-bold text-slate-900">4-Digit Security PIN</h3>
                                </div>
                            </div>
                            <span class="px-3 py-1 rounded-full text-[11px] font-bold <?php echo $hasPin ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'; ?>">
                                <?php echo $hasPin ? 'Configured' : 'Not Set'; ?>
                            </span>
                        </div>

                        <p class="text-xs text-slate-500 leading-relaxed">
                            Your 4-digit Security PIN is required alongside your 6-digit 2FA/OTP code whenever you initiate payouts, update settlement banks, reveal or rotate API keys, or change account settings.
                        </p>

                        <form method="POST" class="space-y-4">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="set_pin">

                            <div>
                                <label class="block text-xs font-bold text-slate-600 uppercase tracking-wider mb-1.5">Current Account Password</label>
                                <input type="password" name="current_password" required autocomplete="current-password"
                                       placeholder="Enter your login password"
                                       class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                            </div>

                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs font-bold text-slate-600 uppercase tracking-wider mb-1.5"><?php echo $hasPin ? 'New 4-Digit PIN' : 'Create 4-Digit PIN'; ?></label>
                                    <input type="password" name="new_pin" required inputmode="numeric" maxlength="4" pattern="\d{4}" autocomplete="new-password"
                                           placeholder="••••"
                                           class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-lg tracking-[0.4em] font-bold">
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-slate-600 uppercase tracking-wider mb-1.5">Confirm PIN</label>
                                    <input type="password" name="confirm_pin" required inputmode="numeric" maxlength="4" pattern="\d{4}" autocomplete="new-password"
                                           placeholder="••••"
                                           class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-lg tracking-[0.4em] font-bold">
                                </div>
                            </div>

                            <button type="submit" class="w-full py-3.5 bg-indigo-600 text-white rounded-xl font-bold text-sm hover:bg-indigo-700 transition-colors shadow-lg shadow-indigo-600/20">
                                <?php echo $hasPin ? 'Update 4-Digit Security PIN' : 'Save 4-Digit Security PIN'; ?>
                            </button>
                        </form>
                    </div>

                    <!-- Step 2: Second Factor (Google Authenticator OR Email OTP) -->
                    <div class="space-y-6">
                        <!-- Option A: Google Authenticator -->
                        <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm space-y-5">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="w-11 h-11 rounded-2xl bg-emerald-50 text-emerald-600 flex items-center justify-center">
                                        <i data-lucide="smartphone" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <span class="text-[10px] font-bold uppercase tracking-widest text-emerald-600">Step 2 — Option A (Recommended)</span>
                                        <h3 class="text-lg font-bold text-slate-900">Google Authenticator (TOTP)</h3>
                                    </div>
                                </div>
                                <span class="px-3 py-1 rounded-full text-[11px] font-bold <?php echo $hasTotp ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'; ?>">
                                    <?php echo $hasTotp ? 'Active' : 'Inactive'; ?>
                                </span>
                            </div>

                            <?php if (!$hasTotp): ?>
                                <div class="flex flex-col sm:flex-row items-center gap-5 p-4 bg-slate-50 rounded-2xl border border-slate-100">
                                    <img src="<?php echo htmlspecialchars($totpQrUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Google Authenticator QR Code" class="w-36 h-36 rounded-xl border border-slate-200 bg-white p-2 shrink-0">
                                    <div class="space-y-2 text-xs text-slate-600">
                                        <p class="font-bold text-slate-900">Scan with Google Authenticator or Authy</p>
                                        <p>Or enter setup key manually:</p>
                                        <code class="block px-3 py-2 bg-white border border-slate-200 rounded-lg font-mono font-bold text-slate-800 break-all"><?php echo htmlspecialchars($pendingTotpSecret, ENT_QUOTES, 'UTF-8'); ?></code>
                                    </div>
                                </div>

                                <form method="POST" class="flex flex-col sm:flex-row gap-3">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="enable_totp">
                                    <input type="text" name="verify_totp_code" required inputmode="numeric" maxlength="6" pattern="\d{6}"
                                           placeholder="Enter 6-digit app code"
                                           class="flex-1 px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-center font-bold tracking-widest">
                                    <button type="submit" class="px-6 py-3 bg-emerald-600 text-white rounded-xl font-bold text-sm hover:bg-emerald-700 transition-colors">
                                        Verify &amp; Enable
                                    </button>
                                </form>
                            <?php else: ?>
                                <p class="text-xs text-slate-500">Google Authenticator is active on your account and protects logins and all sensitive actions.</p>
                                <form method="POST" onsubmit="return confirm('Disable Google Authenticator on this account?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="disable_totp">
                                    <button type="submit" class="px-5 py-2.5 bg-rose-50 text-rose-600 border border-rose-200 rounded-xl font-bold text-xs hover:bg-rose-100 transition-colors">
                                        Turn Off Google Authenticator
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>

                        <!-- Option B: Verified Email OTP 2FA -->
                        <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm space-y-4">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="w-11 h-11 rounded-2xl bg-blue-50 text-blue-600 flex items-center justify-center">
                                        <i data-lucide="mail-check" class="w-5 h-5"></i>
                                    </div>
                                    <div>
                                        <span class="text-[10px] font-bold uppercase tracking-widest text-blue-600">Step 2 — Option B</span>
                                        <h3 class="text-lg font-bold text-slate-900">Verified Email OTP 2FA</h3>
                                    </div>
                                </div>
                                <span class="px-3 py-1 rounded-full text-[11px] font-bold <?php echo $hasEmail2fa ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'; ?>">
                                    <?php echo $hasEmail2fa ? 'Verified & Active' : 'Not Verified'; ?>
                                </span>
                            </div>

                            <p class="text-xs text-slate-500">
                                Verify <strong><?php echo htmlspecialchars((string)$user['email'], ENT_QUOTES, 'UTF-8'); ?></strong> to receive one-time 6-digit verification codes when confirming actions.
                            </p>

                            <?php if (!$hasEmail2fa): ?>
                                <div id="email2faAlert" class="hidden p-3 rounded-xl text-xs font-bold"></div>
                                <form method="POST" class="space-y-3">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="enable_email_2fa">
                                    <div class="flex flex-col sm:flex-row gap-3">
                                        <button type="button" id="btnSendEmailSetupOtp"
                                                class="px-4 py-3 bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-xl font-bold text-xs transition-colors shrink-0">
                                            Send Setup Code
                                        </button>
                                        <input type="text" name="email_setup_code" required inputmode="numeric" maxlength="6" pattern="\d{6}"
                                               placeholder="6-digit email code"
                                               class="flex-1 px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-center font-bold tracking-widest text-sm">
                                        <button type="submit" class="px-5 py-3 bg-blue-600 text-white rounded-xl font-bold text-xs hover:bg-blue-700 transition-colors shrink-0">
                                            Verify Email OTP
                                        </button>
                                    </div>
                                </form>
                            <?php else: ?>
                                <div class="p-3.5 rounded-xl bg-emerald-50 border border-emerald-100 text-emerald-700 text-xs font-bold">
                                    ✓ Email OTP 2FA is verified and active for <?php echo htmlspecialchars((string)$user['email'], ENT_QUOTES, 'UTF-8'); ?>.
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') lucide.createIcons();
            const sendBtn = document.getElementById('btnSendEmailSetupOtp');
            const alertEl = document.getElementById('email2faAlert');
            if (sendBtn) {
                sendBtn.addEventListener('click', async () => {
                    sendBtn.disabled = true;
                    sendBtn.textContent = 'Sending...';
                    try {
                        const body = new URLSearchParams();
                        body.set('csrf_token', <?php echo json_encode(csrf_token()); ?>);
                        body.set('purpose', 'email_2fa_setup');
                        const r = await fetch(<?php echo json_encode(BASE_URL . 'ajax-stepup-otp.php'); ?>, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: body.toString()
                        });
                        const data = await r.json();
                        if (alertEl) {
                            alertEl.textContent = data.message || 'Verification code sent.';
                            alertEl.className = data.status
                                ? 'p-3 rounded-xl text-xs font-bold bg-emerald-50 border border-emerald-200 text-emerald-700'
                                : 'p-3 rounded-xl text-xs font-bold bg-rose-50 border border-rose-200 text-rose-700';
                        }
                    } catch (e) {
                        if (alertEl) {
                            alertEl.textContent = 'Could not send email code. Try again.';
                            alertEl.className = 'p-3 rounded-xl text-xs font-bold bg-rose-50 border border-rose-200 text-rose-700';
                        }
                    } finally {
                        sendBtn.disabled = false;
                        sendBtn.textContent = 'Send Setup Code';
                    }
                });
            }
        });
    </script>
</body>
</html>
