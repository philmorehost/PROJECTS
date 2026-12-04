<?php
// php-version/merchant/settings.php
require_once '../includes/functions.php';
require_once '../includes/totp.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'send_settings_otp' && !isLoggedIn()) {
    http_response_code(401);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['status' => false, 'message' => 'Session expired.']);
    exit;
}

if (!isLoggedIn()) {
    redirect('../login.php');
}
requireCompliance();

$user = getAuthUser(true);
$db = Database::connect();
// Unified delegation: sub-accounts use master's security (PIN/TOTP/OTP) for settlement & settings
$isSubAccount = function_exists('payhub_is_subaccount') ? payhub_is_subaccount($user) : !empty($user['parent_id']);
$masterUser = function_exists('payhub_effective_security_user') ? payhub_effective_security_user($user) : $user;
$masterInfo = function_exists('payhub_master_display_info') ? payhub_master_display_info($user) : ['master_email'=>($masterUser['email'] ?? $user['email'])];
$merchantHas2fa = !empty($masterUser['two_factor_enabled']) && !empty($masterUser['two_factor_secret']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_settings_otp') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Invalid security token.']);
        exit;
    }
    $effectiveEmail = (string)($masterUser['email'] ?? $user['email']);
    if (!email_send_allowed($effectiveEmail, 'merchant_settings_change')) {
        http_response_code(429);
        echo json_encode(['status' => false, 'message' => 'Too many verification codes requested. Wait before trying again.']);
        exit;
    }
    $ok = generate_and_send_otp($effectiveEmail, 'merchant_settings_change');
    echo json_encode([
        'status' => (bool)$ok,
        'message' => $ok ? ('6-digit code sent to ' . mask_email_address($effectiveEmail)) : 'Could not send verification email.')
    ]);
    exit;
}

$success_msg = '';
$error_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token.";
    } elseif ($_POST['action'] === 'update_profile') {
        $business_name = sanitize($_POST['business_name'] ?? '');
        $phone = sanitize($_POST['phone_number'] ?? '');
        $rawWebhook = trim((string)($_POST['webhook_url'] ?? ''));
        $currentWebhook = trim((string)($user['webhook_url'] ?? ''));
        $webhookChanged = ($rawWebhook !== $currentWebhook);
        $validWebhook = $rawWebhook === '' ? '' : safe_webhook_url($rawWebhook, true);

        if ($rawWebhook !== '' && $validWebhook === '') {
            $error_msg = "Webhook URL must be a valid public HTTPS URL (localhost and private IP addresses are blocked).";
        } else {
            // Require password verification if changing webhook URL
            if ($webhookChanged) {
                $currPass = (string)($_POST['current_password'] ?? '');
                if (!password_verify($currPass, (string)$user['password_hash'])) {
                    $error_msg = "Enter your current account password to modify your Webhook URL.";
                }
            }
            if ($error_msg === '') {
                try {
                    // Login email is immutable here to prevent session-hijack account takeover
                    $stmt = $db->prepare("UPDATE users SET business_name = ?, phone_number = ?, webhook_url = ? WHERE id = ?");
                    $stmt->execute([$business_name, $phone, $validWebhook, $user['id']]);
                    if ($webhookChanged) {
                        log_security_event('merchant_webhook_updated', "Merchant #{$user['id']} updated webhook_url.", 'info', (int)$user['id']);
                    }
                    $success_msg = "Profile updated successfully!";
                    $user = getAuthUser(true);
                } catch (\Throwable $e) {
                    error_log('[PayHub Settings] ' . $e->getMessage());
                    $error_msg = "Failed to update profile.";
                }
            }
        }
    } elseif ($_POST['action'] === 'update_settlement') {
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $otpCode = preg_replace('/\s+/', '', (string)($_POST['verification_code'] ?? ''));
        $bank_data = explode('|', (string)($_POST['bank_data'] ?? ''));
        $bank_name = sanitize($bank_data[0] ?? '');
        $bank_code = preg_replace('/[^0-9A-Za-z_-]/', '', (string)($bank_data[1] ?? ''));
        $account_number = preg_replace('/\D+/', '', (string)($_POST['account_number'] ?? ''));
        $account_name = sanitize($_POST['account_name'] ?? '');
        $payout_method = in_array($_POST['payout_method'] ?? 'manual', ['manual', 'automated'], true) ? $_POST['payout_method'] : 'manual';
        $currency = in_array($_POST['settlement_currency'] ?? 'NGN', ['NGN', 'USD'], true) ? $_POST['settlement_currency'] : 'NGN';

        if (!password_verify($currentPassword, (string)$user['password_hash'])) {
            security_rate_limit_record('merchant_settings_auth', (string)$user['email']);
            $error_msg = "Incorrect current password. Settlement bank details were not changed.";
        } elseif (!preg_match('/^\d{10}$/', $account_number) || $bank_code === '' || $bank_name === '') {
            $error_msg = "Valid settlement bank and 10-digit account number are required.";
        } else {
            $otpOk = $merchantHas2fa
                ? TOTP::verifyCode((string)$masterUser['two_factor_secret'], $otpCode)
                : verify_otp((string)($masterUser['email'] ?? $user['email']), $otpCode, 'merchant_settings_change');

            if (!$otpOk) {
                $error_msg = $merchantHas2fa
                    ? "Invalid 6-digit Google Authenticator code."
                    : "Invalid or expired 6-digit Email OTP code. Click 'Send OTP' in the Settlement form first.";
            } else {
                try {
                    $bankChanged = ($bank_code !== (string)($user['settlement_bank_code'] ?? ''))
                        || ($account_number !== (string)($user['settlement_account_number'] ?? ''));

                    $db->beginTransaction();
                    // Whenever bank details change, flag merchant for mandatory manual payout review & mark any pending payouts
                    $reviewFlag = $bankChanged ? 1 : (int)($user['require_payout_review'] ?? 1);
                    if ($payout_method !== $user['payout_method']) {
                        $stmt = $db->prepare("UPDATE users SET settlement_bank = ?, settlement_bank_code = ?, settlement_account_number = ?, settlement_account_name = ?, payout_method_status = 'pending_switch', pending_payout_method = ?, settlement_currency = ?, require_payout_review = ? WHERE id = ?");
                        $stmt->execute([$bank_name, $bank_code, $account_number, $account_name, $payout_method, $currency, $reviewFlag, $user['id']]);
                        $success_msg = "Settlement details updated. Payout method switch to " . ucfirst($payout_method) . " is pending admin review.";
                    } else {
                        $stmt = $db->prepare("UPDATE users SET settlement_bank = ?, settlement_bank_code = ?, settlement_account_number = ?, settlement_account_name = ?, settlement_currency = ?, require_payout_review = ? WHERE id = ?");
                        $stmt->execute([$bank_name, $bank_code, $account_number, $account_name, $currency, $reviewFlag, $user['id']]);
                        $success_msg = "Settlement details updated successfully!";
                    }

                    if ($bankChanged) {
                        $db->prepare("UPDATE payouts SET status_details = CONCAT(COALESCE(status_details, ''), ' | Bank details changed after reservation') WHERE user_id = ? AND status = 'pending'")
                           ->execute([$user['id']]);
                    }
                    $db->commit();

                    if ($bankChanged) {
                        log_security_event('merchant_bank_changed', "Merchant #{$user['id']} updated settlement bank to {$bank_name} / {$account_number}.", 'warning', (int)$user['id']);
                        @sendEmail($user['email'], 'Security Alert: Settlement Bank Account Updated', "<p>Your settlement bank account was updated to <strong>" . htmlspecialchars($bank_name, ENT_QUOTES, 'UTF-8') . " (" . htmlspecialchars($account_number, ENT_QUOTES, 'UTF-8') . ")</strong>. Future payouts require security review.</p>");
                    }
                    $user = getAuthUser(true);
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    error_log('[PayHub Settlement Update] ' . $e->getMessage());
                    $error_msg = "Failed to update settlement details.";
                }
            }
        }
    } elseif ($_POST['action'] === 'change_password') {
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');
        $pwErr = validate_strong_password($newPassword);

        if (!password_verify($currentPassword, (string)$user['password_hash'])) {
            $error_msg = "Incorrect current password.";
        } elseif ($pwErr !== null) {
            $error_msg = $pwErr;
        } elseif ($newPassword !== $confirmPassword) {
            $error_msg = "New password confirmation does not match.";
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$newHash, $user['id']]);
            $user = getAuthUser(true);
            $user['password_hash'] = $newHash;
            establish_authenticated_session($user);
            log_security_event('merchant_password_changed', "Merchant #{$user['id']} rotated password.", 'info', (int)$user['id']);
            $success_msg = "Password updated and all other active sessions have been signed out.";
            @sendEmail($user['email'], 'Account Password Changed', '<p>Your PayHub account password was changed and all other active sessions were signed out.</p>');
        }
    }
}

// Fetch bank list from Paystack
$banks_response = paystack_call('bank?currency=NGN');
$banks = $banks_response['data'] ?? [];

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data="{ mobileMenuOpen: false }">
    <?php include '../includes/sidebar.php'; ?>

    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>

        <div class="flex-1 overflow-y-auto p-8">
            <div class="max-w-4xl mx-auto">
                <div class="mb-8">
                    <h1 class="text-2xl font-bold text-slate-900 mb-2">Settings</h1>
                    <p class="text-slate-500">Manage your business profile and settlement preferences</p>
                </div>

                <?php if ($success_msg): ?>
                    <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium"><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <?php if ($error_msg): ?>
                    <div class="mb-6 p-4 bg-red-50 text-red-700 rounded-2xl border border-red-100 font-medium"><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <?php if ($isSubAccount): ?>
                    <div class="p-6 rounded-3xl bg-indigo-900 text-white shadow-xl relative overflow-hidden flex gap-4 items-start">
                        <div class="w-10 h-10 rounded-2xl bg-white/10 flex items-center justify-center shrink-0 mt-0.5"><i data-lucide="shield-check" class="w-5 h-5 text-indigo-200"></i></div>
                        <div>
                            <h3 class="font-bold text-base">Unified Master Account Security</h3>
                            <p class="text-sm text-indigo-100 mt-1 leading-relaxed">This company (<strong><?php echo htmlspecialchars($user['business_name'] ?? $user['email'], ENT_QUOTES, 'UTF-8'); ?></strong>) is protected under your primary master account's single Security PIN and Email OTP / Authenticator (<strong><?php echo htmlspecialchars($masterInfo['master_email'], ENT_QUOTES, 'UTF-8'); ?></strong>). Verification codes requested here are delivered to your master email and the 6-digit code from your master Authenticator validates across all companies. Unlocking step-up once covers all sub-accounts in this session.</p>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="grid lg:grid-cols-3 gap-8">
                    <div class="lg:col-span-2 space-y-8">
                        <!-- Profile Settings -->
                        <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                            <h3 class="text-lg font-bold text-slate-900 mb-6 flex items-center gap-2">
                                <i data-lucide="user" class="text-indigo-600 w-5 h-5"></i>
                                Business Profile
                            </h3>
                            <form method="POST" class="space-y-6">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="update_profile">
                                <div class="grid md:grid-cols-2 gap-6">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Business Name</label>
                                        <input type="text" name="business_name" value="<?php echo htmlspecialchars((string)$user['business_name'], ENT_QUOTES, 'UTF-8'); ?>" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Account Login Email (Locked)</label>
                                        <input type="email" value="<?php echo htmlspecialchars((string)$user['email'], ENT_QUOTES, 'UTF-8'); ?>" readonly class="w-full px-4 py-3 bg-slate-100 border border-slate-200 rounded-xl text-slate-500 cursor-not-allowed">
                                    </div>
                                </div>
                                <div class="grid md:grid-cols-2 gap-6">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Phone Number</label>
                                        <input type="text" name="phone_number" value="<?php echo htmlspecialchars((string)($user['phone_number'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="+234..." class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Webhook URL (HTTPS Only)</label>
                                        <input type="url" name="webhook_url" value="<?php echo htmlspecialchars((string)($user['webhook_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="https://your-api.com/webhook" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20">
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Current Password (Required if changing Webhook URL)</label>
                                    <input type="password" name="current_password" autocomplete="current-password" placeholder="Enter password to confirm webhook changes" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20">
                                </div>
                                <button type="submit" class="w-full bg-slate-900 text-white py-4 rounded-xl font-bold hover:bg-slate-800 transition-all shadow-lg">Save Profile Changes</button>
                            </form>
                        </div>

                        <!-- Settlement Settings -->
                        <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                            <h3 class="text-lg font-bold text-slate-900 mb-6 flex items-center gap-2">
                                <i data-lucide="wallet" class="text-indigo-600 w-5 h-5"></i>
                                Settlement Bank Account
                            </h3>
                            <p class="text-xs text-slate-500 mb-8 italic">Protected by Password + OTP verification. Changing your bank account automatically places future payouts under security review.</p>
                            <form method="POST" class="space-y-6" x-data="{ sending: false, otpNotice: '' }">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="update_settlement">
                                <div class="grid md:grid-cols-2 gap-6">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Settlement Bank</label>
                                        <select name="bank_data" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 font-medium">
                                            <option value="">Select Bank</option>
                                            <?php foreach ($banks as $bank): ?>
                                                <option value="<?php echo $bank['name'] . '|' . $bank['code']; ?>" <?php echo $user['settlement_bank'] === $bank['name'] ? 'selected' : ''; ?>>
                                                    <?php echo $bank['name']; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Account Number</label>
                                        <input type="text" name="account_number" value="<?php echo $user['settlement_account_number']; ?>" placeholder="0123456789" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 font-mono">
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Account Name</label>
                                    <input type="text" name="account_name" value="<?php echo $user['settlement_account_name']; ?>" placeholder="Business or Personal Name" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20">
                                </div>
                                <div class="grid md:grid-cols-2 gap-6">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">
                                            Payout Method
                                            <?php if ($user['payout_method_status'] === 'pending_switch'): ?>
                                                <span class="text-[10px] text-amber-500 normal-case">(Pending switch to <?php echo ucfirst($user['pending_payout_method']); ?>)</span>
                                            <?php endif; ?>
                                        </label>
                                        <select name="payout_method" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 font-medium <?php echo $user['payout_method_status'] === 'pending_switch' ? 'opacity-50 cursor-not-allowed' : ''; ?>" <?php echo $user['payout_method_status'] === 'pending_switch' ? 'disabled' : ''; ?>>
                                            <option value="manual" <?php echo $user['payout_method'] === 'manual' ? 'selected' : ''; ?>>Manual Request</option>
                                            <option value="automated" <?php echo $user['payout_method'] === 'automated' ? 'selected' : ''; ?>>Automated Next Day</option>
                                        </select>
                                        <?php if ($user['payout_method_status'] === 'pending_switch'): ?>
                                            <input type="hidden" name="payout_method" value="<?php echo $user['payout_method']; ?>">
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Settlement Currency</label>
                                        <select name="settlement_currency" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 font-medium">
                                            <option value="NGN" <?php echo $user['settlement_currency'] === 'NGN' ? 'selected' : ''; ?>>Naira (NGN)</option>
                                            <option value="USD" <?php echo $user['settlement_currency'] === 'USD' ? 'selected' : ''; ?>>US Dollar (USD)</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="p-4 bg-indigo-50/50 rounded-2xl border border-indigo-100 grid md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-600 uppercase mb-1.5">Current Password</label>
                                        <input type="password" name="current_password" required autocomplete="current-password" placeholder="Account password" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl text-sm outline-none focus:border-indigo-500">
                                    </div>
                                    <div>
                                        <div class="flex items-center justify-between mb-1.5">
                                            <label class="block text-xs font-bold text-slate-600 uppercase"><?php echo $merchantHas2fa ? 'Google Auth Code' : '6-Digit Email OTP'; ?></label>
                                            <?php if (!$merchantHas2fa): ?>
                                                <button type="button" :disabled="sending" @click="sending = true; otpNotice = ''; fetch('settings.php', { method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: 'action=send_settings_otp&csrf_token=<?php echo urlencode(csrf_token()); ?>' }).then(r => r.json()).then(d => { otpNotice = d.message || ''; sending = false; }).catch(() => { otpNotice = 'Could not send OTP.'; sending = false; });" class="text-[11px] font-bold text-indigo-600 hover:underline disabled:opacity-50">
                                                    <span x-text="sending ? 'Sending...' : 'Send OTP'"></span>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                        <input type="text" name="verification_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="000000" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl text-center font-mono font-bold tracking-[0.3em] outline-none focus:border-indigo-500">
                                        <p x-show="otpNotice" x-text="otpNotice" class="mt-1 text-[11px] font-semibold text-indigo-700"></p>
                                    </div>
                                </div>
                                <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">Verify &amp; Update Settlement Details</button>
                            </form>
                        </div>

                        <!-- Password Rotation -->
                        <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                            <h3 class="text-lg font-bold text-slate-900 mb-2 flex items-center gap-2">
                                <i data-lucide="lock" class="text-rose-600 w-5 h-5"></i>
                                Change Account Password
                            </h3>
                            <p class="text-xs text-slate-500 mb-6">Updating your password immediately revokes all other active sessions.</p>
                            <form method="POST" class="space-y-4">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="change_password">
                                <div class="grid md:grid-cols-3 gap-4">
                                    <input type="password" name="current_password" required placeholder="Current Password" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                                    <input type="password" name="new_password" minlength="8" required placeholder="New Strong Password" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                                    <input type="password" name="confirm_password" minlength="8" required placeholder="Confirm New Password" class="px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                                </div>
                                <button type="submit" class="w-full bg-slate-900 text-white py-3.5 rounded-xl font-bold hover:bg-slate-800 transition-all">Update Password</button>
                            </form>
                        </div>
                    </div>

                    <div class="lg:col-span-1 space-y-6">
                        <div class="bg-indigo-900 p-8 rounded-[2rem] text-white shadow-xl relative overflow-hidden">
                            <div class="absolute top-0 right-0 w-32 h-32 bg-white/5 rounded-full -mr-16 -mt-16 blur-2xl"></div>
                            <h4 class="font-bold mb-6 flex items-center gap-2 relative z-10">
                                <i data-lucide="shield-check" class="text-indigo-400"></i>
                                Security Info
                            </h4>
                            <div class="space-y-6 relative z-10">
                                <div class="p-4 bg-white/10 rounded-2xl border border-white/10">
                                    <p class="text-[10px] font-bold text-indigo-300 uppercase tracking-widest mb-1">Account ID</p>
                                    <p class="text-sm font-mono"><?php echo str_pad($user['id'], 6, '0', STR_PAD_LEFT); ?></p>
                                </div>
                                <div class="p-4 bg-white/10 rounded-2xl border border-white/10">
                                    <p class="text-[10px] font-bold text-indigo-300 uppercase tracking-widest mb-1">Role</p>
                                    <p class="text-sm font-bold capitalize"><?php echo $user['role']; ?></p>
                                </div>
                                <a href="../reset-password.php" class="block w-full text-center py-3 bg-white text-indigo-900 rounded-xl font-bold text-sm hover:bg-indigo-50 transition-all">Change Password</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <?php include '../includes/merchant-quick-actions.php'; ?>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        });
    </script>
</body>
</html>
