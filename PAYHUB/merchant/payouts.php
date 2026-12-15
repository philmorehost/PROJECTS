<?php
// php-version/merchant/payouts.php
require_once '../includes/functions.php';
require_once '../includes/totp.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'send_payout_otp' && !isLoggedIn()) {
    http_response_code(401);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['status' => false, 'message' => 'Session expired. Please sign in again.']);
    exit;
}

if (!isLoggedIn()) {
    redirect('../login.php');
}
requireCompliance();

$user = getAuthUser(true);
$db = Database::connect();
// Unified delegation for payouts: sub-accounts use master's PIN/TOTP/OTP
$isSubAccount = function_exists('payhub_is_subaccount') ? payhub_is_subaccount($user) : !empty($user['parent_id']);
$masterUser = function_exists('payhub_effective_security_user') ? payhub_effective_security_user($user) : $user;
$masterInfo = function_exists('payhub_master_display_info') ? payhub_master_display_info($user) : ['master_email'=>($masterUser['email'] ?? $user['email'])];
$merchantHas2fa = !empty($masterUser['two_factor_enabled']) && !empty($masterUser['two_factor_secret']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_payout_otp') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Invalid security token. Reload and try again.']);
        exit;
    }
    $effEmail = (string)($masterUser['email'] ?? $user['email']);
    if (!email_send_allowed($effEmail, 'merchant_payout_request')) {
        http_response_code(429);
        echo json_encode(['status' => false, 'message' => 'Too many OTP emails requested. Please wait before requesting another code.']);
        exit;
    }
    $ok = generate_and_send_otp($effEmail, 'merchant_payout_request');
    echo json_encode([
        'status' => (bool)$ok,
        'message' => $ok ? ('6-digit code sent to ' . mask_email_address($effEmail)) : 'Could not send verification email. Try again shortly.'
    ]);
    exit;
}

$success_msg = '';
$error_msg = '';

$manualPayoutGlobalEnabled = getConfig('manual_payout_enabled', '1') === '1';
$payoutServiceEnabled = getConfig('payout_enabled', '1') === '1';

// Fetch 24h Payout Limit stats for display and validation
$max_daily = max(1, (int)getConfig('max_manual_payouts_limit', '1'));
$cutoff24h = date('Y-m-d H:i:s', time() - 86400);
$stmt = $db->prepare("SELECT COUNT(*) as daily_count FROM payouts WHERE user_id = ? AND request_date >= ?");
$stmt->execute([$user['id'], $cutoff24h]);
$daily_count = (int)$stmt->fetch()['daily_count'];

// T+1 settlement for manual merchants: today's collections only available tomorrow 10:00 WAT (same as automated)
$manualAvailable = function_exists('payhub_get_manual_available_balance') ? payhub_get_manual_available_balance((int)$user['id'], (bool)$user['is_test_mode']) : (float)$user['wallet_balance'];
$manualUnsettled = max(0.0, (float)$user['wallet_balance'] - $manualAvailable);
$settlementCutoffStr = function_exists('payhub_settlement_cutoff_timestamp') ? date('Y-m-d H:i:s', payhub_settlement_cutoff_timestamp()) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token.";
    } else {
        if ($_POST['action'] === 'submit_consent') {
            $stmt = $db->prepare("UPDATE users SET has_payout_consent = 1, payout_consent_date = CURRENT_TIMESTAMP WHERE id = ?");
            $stmt->execute([$user['id']]);
            $success_msg = "Manual payout consent recorded. You can now request payouts.";
            $user = getAuthUser();
        } elseif ($_POST['action'] === 'request_payout') {
            // Check for Global Payout Service Status
            if (!$payoutServiceEnabled) {
                $error_msg = "The payout service is currently unavailable. Please try again later.";
                goto skip_payout;
            }

            // Check for Test Mode
            if ($user['is_test_mode']) {
                $error_msg = "Payouts are not available in Test Mode. Please switch to Live Mode to withdraw real funds.";
                goto skip_payout;
            }

            // Check for pending payout switch
            if ($user['payout_method_status'] === 'pending_switch') {
                $error_msg = "Your payout requests are currently on hold pending admin review of your payout method change.";
                goto skip_payout;
            }

            // Check for global disable vs individual consent
            if (!$manualPayoutGlobalEnabled && !$user['has_payout_consent']) {
                $error_msg = "Manual payouts are currently disabled by the admin. Please sign the consent form to proceed.";
                goto skip_payout;
            }

            // Check for suspension
            if ($user['is_suspended']) {
                $error_msg = "Your account is suspended. Payout requests are disabled.";
            } else {
                if ($daily_count >= $max_daily) {
                    $error_msg = "You have reached the 24-hour limit of $max_daily manual payout request(s) set by the administrator.";

                    // Trigger notifications
                    $admin_email = getConfig('smtp_user');
                    $site_name = getConfig('site_name', 'Payhub');

                    sendEmail($user['email'], "Payout Limit Reached - $site_name", "
                        <h2 style='color: #ef4444;'>24-Hour Payout Limit Hit</h2>
                        <p>Hello {$user['business_name']},</p>
                        <p>You have reached the maximum number of manual payout requests allowed within a 24-hour period ($max_daily).</p>
                        <p>Please wait for the automated settlement or try again later.</p>
                    ");

                    sendEmail($admin_email, "Merchant Payout Limit Hit: {$user['business_name']}", "
                        <h2>Merchant Alert</h2>
                        <p><strong>Merchant:</strong> {$user['business_name']} ({$user['email']})</p>
                        <p>This merchant has hit their manual payout limit of <strong>$max_daily</strong> requests within 24 hours.</p>
                        <p>Time: " . date('Y-m-d H:i:s') . "</p>
                    ");
                } else {
                    $rawAmount = $_POST['amount'] ?? null;
                    $currentPassword = (string)($_POST['current_password'] ?? '');
                    $otpOrTotp = preg_replace('/\s+/', '', (string)($_POST['verification_code'] ?? ''));
                    $amount = is_numeric($rawAmount) ? round((float)$rawAmount, 2) : 0.0;
                    $min_payout = (float)getConfig('min_payout_amount', '1000');
                    $max_payout = (float)getConfig('max_single_payout_amount', '50000000');

                    if (!empty($_SESSION['admin_id']) && (int)$_SESSION['admin_id'] !== (int)$user['id']) {
                        $error_msg = "Payouts cannot be requested while impersonating a merchant account.";
                    } elseif (security_rate_limit_exceeded('merchant_payout_auth', (string)($masterUser['email'] ?? $user['email']), 5, 900)) {
                        $error_msg = "Too many failed payout verification attempts. Please wait 15 minutes.";
                    } elseif (!is_finite($amount) || $amount < $min_payout) {
                        $error_msg = "Minimum payout amount is " . formatCurrency($min_payout);
                    } elseif ($max_payout > 0 && $amount > $max_payout) {
                        $error_msg = "Maximum single payout amount is " . formatCurrency($max_payout);
                    } elseif ((int)($user['is_kyc_verified'] ?? 0) !== 1) {
                        $error_msg = "Approved KYC compliance is required before requesting payouts.";
                    } elseif (!password_verify($currentPassword, (string)$user['password_hash'])) {
                        security_rate_limit_record('merchant_payout_auth', (string)($masterUser['email'] ?? $user['email']));
                        $error_msg = "Incorrect account password. Payout request was rejected.";
                    } elseif (!preg_match('/^\d{6}$/', $otpOrTotp)) {
                        $error_msg = "Enter a valid 6-digit verification code.";
                    } else {
                        $codeValid = $merchantHas2fa
                            ? TOTP::verifyCode((string)$masterUser['two_factor_secret'], $otpOrTotp)
                            : verify_otp((string)($masterUser['email'] ?? $user['email']), $otpOrTotp, 'merchant_payout_request');

                        if (!$codeValid) {
                            security_rate_limit_record('merchant_payout_auth', (string)($masterUser['email'] ?? $user['email']));
                            $error_msg = $merchantHas2fa
                                ? "Invalid Google Authenticator code."
                                : "Invalid or expired 6-digit Email OTP code. Click 'Send OTP' to request a fresh code.";
                        } elseif (empty($user['settlement_bank']) || empty($user['settlement_account_number'])) {
                            $error_msg = "Please set up your settlement bank details in settings first.";
                        } else {
                            security_rate_limit_clear('merchant_payout_auth', (string)($masterUser['email'] ?? $user['email']));
                            $fee = round((float)calculate_payout_fee($amount), 2);
                            $total_deduction = round($amount + $fee, 2);

                            $db->beginTransaction();
                            try {
                                // Lock merchant row FOR UPDATE to eliminate race-condition double withdrawals
                                $lockStmt = $db->prepare("SELECT * FROM users WHERE id = ? FOR UPDATE");
                                $lockStmt->execute([$user['id']]);
                                $lockedMerchant = $lockStmt->fetch(PDO::FETCH_ASSOC);

                                $cntStmt = $db->prepare("SELECT COUNT(*) FROM payouts WHERE user_id = ? AND request_date >= ?");
                                $cntStmt->execute([$user['id'], date('Y-m-d H:i:s', time() - 86400)]);
                                $lockedDailyCount = (int)$cntStmt->fetchColumn();

                                if (!$lockedMerchant || (int)$lockedMerchant['is_suspended'] === 1 || (int)$lockedMerchant['is_test_mode'] === 1) {
                                    throw new RuntimeException('Account is ineligible for live payouts.');
                                }
                                if ($lockedDailyCount >= $max_daily) {
                                    throw new RuntimeException("You have reached the 24-hour limit of {$max_daily} manual payout request(s).");
                                }
                                if ((float)$lockedMerchant['wallet_balance'] < $total_deduction) {
                                    throw new RuntimeException("Insufficient balance. You need " . formatCurrency($total_deduction) . " (Amount + Fees) but your balance is " . formatCurrency((float)$lockedMerchant['wallet_balance']));
                                }
                                // T+1 enforcement for manual merchants
                                if (($lockedMerchant['payout_method'] ?? 'manual') === 'manual' && function_exists('payhub_get_manual_available_balance')) {
                                    $availableNow = payhub_get_manual_available_balance((int)$user['id'], (bool)$lockedMerchant['is_test_mode']);
                                    if ($availableNow < $total_deduction) {
                                        $unsettledNow = max(0.0, (float)$lockedMerchant['wallet_balance'] - $availableNow);
                                        throw new RuntimeException("Insufficient settled balance. Available for withdrawal is " . formatCurrency($availableNow) . " (T+1 settlement at 10:00 Africa/Lagos). Today's collections of " . formatCurrency($unsettledNow) . " will be available tomorrow. Total wallet: " . formatCurrency((float)$lockedMerchant['wallet_balance']));
                                    }
                                }

                                $reference = 'PO_' . bin2hex(random_bytes(8));
                                log_ledger_entry($user['id'], $total_deduction, 'debit', 'payout', "Payout request ({$reference} | Net: " . formatCurrency($amount) . ") to " . $lockedMerchant['settlement_bank'], false);

                                $balCheck = $db->prepare("SELECT wallet_balance FROM users WHERE id = ?");
                                $balCheck->execute([$user['id']]);
                                if ((float)$balCheck->fetchColumn() < -0.001) {
                                    throw new RuntimeException('Insufficient wallet balance.');
                                }

                                $stmt = $db->prepare("INSERT INTO payouts (user_id, amount, fee_amount, net_amount, bank_name, account_number, status, status_details, gateway_reference) VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
                                $stmt->execute([
                                    $user['id'],
                                    $total_deduction,
                                    $fee,
                                    $amount,
                                    $lockedMerchant['settlement_bank'],
                                    $lockedMerchant['settlement_account_number'],
                                    'Merchant Dashboard Request — Awaiting Admin Security PIN & Google Authenticator Approval',
                                    $reference
                                ]);
                                $newPayoutId = (int)$db->lastInsertId();

                                $db->commit();
                                log_security_event('merchant_payout_requested', "Merchant #{$user['id']} requested payout #{$newPayoutId} ({$reference}) for net " . formatCurrency($amount), 'warning', (int)$user['id']);
                                $success_msg = "Payout request submitted and queued for administrator Google Authenticator approval.";

                                $safeBank = htmlspecialchars((string)$lockedMerchant['settlement_bank'], ENT_QUOTES, 'UTF-8');
                                $safeAcc = htmlspecialchars((string)$lockedMerchant['settlement_account_number'], ENT_QUOTES, 'UTF-8');
                                $safeBiz = htmlspecialchars((string)($lockedMerchant['business_name'] ?? $lockedMerchant['email']), ENT_QUOTES, 'UTF-8');
                                @sendEmail($user['email'], "Payout Requested ({$reference})", "
                                    <p>A new payout request has been submitted from your dashboard and awaits security approval.</p>
                                    <ul>
                                        <li><strong>Reference:</strong> {$reference}</li>
                                        <li><strong>Net Amount:</strong> " . formatCurrency($amount) . "</li>
                                        <li><strong>Fee:</strong> " . formatCurrency($fee) . "</li>
                                        <li><strong>Bank:</strong> {$safeBank}</li>
                                        <li><strong>Account:</strong> {$safeAcc}</li>
                                    </ul>
                                ");
                                @notifyAdmins(
                                    "Action Required: Payout Request #{$newPayoutId} (" . formatCurrency($amount) . ")",
                                    "<p>Merchant <strong>{$safeBiz}</strong> submitted payout request <strong>#{$newPayoutId}</strong> ({$reference}) for <strong>" . formatCurrency($amount) . "</strong> to {$safeBank} ({$safeAcc}).</p><p>Approve with your Security PIN and Google Authenticator in <a href='" . htmlspecialchars(BASE_URL . 'admin/settlements.php', ENT_QUOTES, 'UTF-8') . "'>Settlements</a>.</p>"
                                );
                                $user = getAuthUser(true);
                                $daily_count++;
                            } catch (\RuntimeException $re) {
                                if ($db->inTransaction()) $db->rollBack();
                                $error_msg = $re->getMessage();
                            } catch (\Throwable $e) {
                                if ($db->inTransaction()) $db->rollBack();
                                error_log('[PayHub Merchant Payout] ' . $e->getMessage());
                                $error_msg = "Payout request could not be completed. Please try again.";
                            }
                        }
                    }
                }
            }
        }
    }
}

skip_payout:
$stmt = $db->prepare("SELECT * FROM payouts WHERE user_id = ? ORDER BY request_date DESC");
$stmt->execute([$user['id']]);
$payouts = $stmt->fetchAll();

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">

            <?php if ($success_msg): ?>
                <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium flex items-center gap-3">
                    <i data-lucide="check-circle" class="w-5 h-5"></i>
                    <?php echo $success_msg; ?>
                </div>
            <?php endif; ?>

            <?php if ($error_msg): ?>
                <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium flex items-center gap-3">
                    <i data-lucide="alert-circle" class="w-5 h-5"></i>
                    <?php echo $error_msg; ?>
                </div>
            <?php endif; ?>

            <div class="grid lg:grid-cols-3 gap-8">
                <div class="lg:col-span-1 space-y-6">
                    <?php if (!$payoutServiceEnabled): ?>
                        <div class="mb-8 p-8 bg-rose-50 border-2 border-rose-100 rounded-[2.5rem] flex flex-col items-center text-center">
                            <div class="w-16 h-16 bg-rose-100 text-rose-600 rounded-full flex items-center justify-center mb-6">
                                <i data-lucide="alert-octagon" class="w-8 h-8"></i>
                            </div>
                            <h3 class="text-xl font-bold text-rose-900 mb-2">Payout Service Offline</h3>
                            <p class="text-rose-600 max-w-md mx-auto leading-relaxed">
                                The platform's payout service is currently undergoing maintenance or has been disabled by the administrator. Manual requests are temporarily suspended.
                            </p>
                        </div>
                    <?php endif; ?>

                    <?php if ($payoutServiceEnabled && !$manualPayoutGlobalEnabled && !$user['has_payout_consent']): ?>
                        <div class="bg-white p-8 rounded-[2.5rem] border-2 border-amber-200 shadow-xl shadow-amber-900/5 bg-gradient-to-br from-amber-50/50 to-white">
                            <div class="w-12 h-12 bg-amber-100 text-amber-600 rounded-2xl flex items-center justify-center mb-6">
                                <i data-lucide="shield-alert" class="w-6 h-6"></i>
                            </div>
                            <h3 class="text-xl font-bold text-slate-900 mb-4">Manual Payout Consent</h3>
                            <p class="text-sm text-slate-600 leading-relaxed mb-6">
                                The administrator has disabled manual payouts globally to prioritize automated daily settlements. To request a manual payout, you must agree to the following:
                            </p>
                            <div class="space-y-4 mb-8 bg-white/50 p-4 rounded-2xl border border-amber-100">
                                <div class="flex gap-3">
                                    <i data-lucide="check-circle-2" class="w-4 h-4 text-amber-500 shrink-0 mt-1"></i>
                                    <p class="text-xs text-slate-600">I acknowledge that I am choosing to operate manual payout despite the global automated policy.</p>
                                </div>
                                <div class="flex gap-3">
                                    <i data-lucide="check-circle-2" class="w-4 h-4 text-amber-500 shrink-0 mt-1"></i>
                                    <p class="text-xs text-slate-600">I understand that manual payouts are limited to <?php echo $max_daily; ?> request(s) every 24 hours.</p>
                                </div>
                            </div>
                            <form method="POST">
                                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                <input type="hidden" name="action" value="submit_consent">
                                <button type="submit" class="w-full bg-slate-900 text-white py-4 rounded-2xl font-bold shadow-lg hover:bg-slate-800 transition-all flex items-center justify-center gap-2">
                                    I Agree & Consent
                                </button>
                            </form>
                        </div>
                    <?php endif; ?>

                    <div class="bg-white p-8 rounded-[2.5rem] border border-slate-200 shadow-sm <?php echo (!$payoutServiceEnabled) || (!$manualPayoutGlobalEnabled && !$user['has_payout_consent']) || $user['is_test_mode'] ? 'opacity-50 pointer-events-none grayscale' : ''; ?>">
                        <h3 class="text-xl font-bold text-slate-900 mb-6">Withdraw Funds</h3>
                        <div class="mb-8 p-6 bg-indigo-50 rounded-3xl border border-indigo-100">
                            <p class="text-xs text-indigo-600 uppercase font-bold mb-1 tracking-widest"><?php echo ($user['payout_method'] ?? 'manual') === 'manual' ? 'Available for Withdrawal (T+1)' : 'Available Balance'; ?></p>
                            <p class="text-3xl font-bold text-indigo-700 tracking-tight"><?php echo formatCurrency($user['payout_method'] === 'manual' ? $manualAvailable : $user['wallet_balance']); ?></p>
                            <?php if (($user['payout_method'] ?? 'manual') === 'manual' && $manualUnsettled > 0.01): ?>
                                <p class="text-[11px] text-indigo-600 mt-2 leading-relaxed">Includes T+1 settlement: <strong><?php echo formatCurrency($manualUnsettled); ?></strong> received since <?php echo htmlspecialchars($settlementCutoffStr, ENT_QUOTES, 'UTF-8'); ?> will be available tomorrow 10:00 WAT. Total wallet: <?php echo formatCurrency($user['wallet_balance']); ?></p>
                            <?php elseif (($user['payout_method'] ?? 'manual') === 'manual'): ?>
                                <p class="text-[11px] text-slate-500 mt-2">Settlement at 10:00 Africa/Lagos — today's sales available tomorrow.</p>
                            <?php endif; ?>
                        </div>

                        <div class="mb-8 p-6 bg-slate-50 rounded-3xl border border-slate-100">
                            <div class="flex justify-between items-center mb-4">
                                <p class="text-[10px] text-slate-400 uppercase font-bold tracking-widest">Daily Limit</p>
                                <div class="w-8 h-8 <?php echo $daily_count >= $max_daily ? 'bg-rose-100 text-rose-600' : 'bg-amber-100 text-amber-600'; ?> rounded-xl flex items-center justify-center transition-colors">
                                    <i data-lucide="send" class="w-4 h-4"></i>
                                </div>
                            </div>
                            <div class="flex items-baseline gap-2">
                                <p class="text-2xl font-bold <?php echo $daily_count >= $max_daily ? 'text-rose-600' : 'text-slate-900'; ?>">
                                    <?php echo $daily_count; ?> / <?php echo $max_daily; ?>
                                </p>
                                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Used</span>
                            </div>
                            <div class="mt-4 w-full h-1 bg-slate-200 rounded-full overflow-hidden">
                                <div class="h-full transition-all duration-500 <?php echo $daily_count >= $max_daily ? 'bg-rose-500' : 'bg-amber-500'; ?>" style="width: <?php echo $max_daily > 0 ? min(100, ($daily_count / $max_daily) * 100) : 0; ?>%"></div>
                            </div>
                            <?php if ($daily_count >= $max_daily): ?>
                                <p class="text-[10px] text-rose-500 font-bold uppercase mt-2 flex items-center gap-1">
                                    <i data-lucide="alert-circle" class="w-3 h-3"></i> Limit Reached
                                </p>
                            <?php endif; ?>
                        </div>

                        <div class="mb-8 p-6 bg-slate-50 rounded-3xl border border-slate-100">
                            <p class="text-[10px] text-slate-400 uppercase font-bold mb-3 tracking-widest">Settlement Destination</p>
                            <?php if ($user['settlement_bank']): ?>
                                <div class="flex items-center gap-3">
                                    <div class="w-12 h-12 bg-white rounded-2xl border border-slate-200 flex items-center justify-center text-indigo-600 shadow-sm">
                                        <i data-lucide="wallet" class="w-6 h-6"></i>
                                    </div>
                                    <div>
                                        <p class="text-sm font-bold text-slate-900"><?php echo $user['settlement_bank']; ?></p>
                                        <p class="text-xs text-slate-500 font-mono"><?php echo $user['settlement_account_number']; ?></p>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-4">
                                    <p class="text-sm text-amber-600 font-bold mb-3">No bank account set</p>
                                    <a href="settings.php" class="text-xs bg-amber-100 text-amber-700 px-4 py-2 rounded-xl font-bold hover:bg-amber-200 transition-colors">Set Up Now</a>
                                </div>
                            <?php endif; ?>
                        </div>

                        <form method="POST" class="space-y-6" x-data="{
                            amount: 0,
                            get fee() {
                                if (this.amount <= 0) return 0;
                                let a = parseFloat(this.amount);
                                let t1_max = <?php echo getConfig('payout_tier1_max', '5000'); ?>;
                                let t1_fee = <?php echo getConfig('payout_tier1_fee', '10'); ?>;
                                let t2_max = <?php echo getConfig('payout_tier2_max', '50000'); ?>;
                                let t2_fee = <?php echo getConfig('payout_tier2_fee', '25'); ?>;
                                let t3_fee = <?php echo getConfig('payout_tier3_fee', '50'); ?>;
                                let s_threshold = <?php echo getConfig('stamp_duty_threshold', '10000'); ?>;
                                let s_fee = <?php echo getConfig('stamp_duty_fee', '50'); ?>;
                                let markupFlat = <?php echo (float)getConfig('payout_markup', '5'); ?>;
                                let markupPercent = <?php echo (float)getConfig('payout_markup_percent', '0'); ?>;

                                let transferFee = (a <= t1_max) ? t1_fee : (a <= t2_max ? t2_fee : t3_fee);
                                let stampDuty = (a >= s_threshold) ? s_fee : 0;
                                return transferFee + stampDuty + markupFlat + (a * markupPercent / 100);
                            }
                        }">
                            <input type="hidden" name="action" value="request_payout">
                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                            <div>
                                <label class="block text-sm font-bold text-slate-700 mb-2">Amount to Withdraw</label>
                                <div class="relative">
                                    <span class="absolute left-4 top-1/2 -translate-y-1/2 text-slate-400 font-bold">₦</span>
                                    <input 
                                        type="number" 
                                        name="amount"
                                        required
                                        step="0.01"
                                        x-model="amount"
                                        class="w-full pl-8 pr-4 py-4 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all font-bold text-slate-900" 
                                        placeholder="0.00" 
                                    >
                                </div>
                            </div>

                            <div class='p-4 bg-slate-50 rounded-2xl border border-slate-100 space-y-2' x-show='amount > 0'>
                                <div class='flex justify-between text-xs'>
                                    <span class='text-slate-500'>Transaction Fee & Stamp Duty</span>
                                    <span class='font-bold text-slate-700'>₦<span x-text='fee.toFixed(2)'></span></span>
                                </div>
                                <div class='flex justify-between text-sm pt-2 border-t border-slate-200'>
                                    <span class='font-bold text-slate-900'>Total Deduction</span>
                                    <span class='font-bold text-indigo-600'>₦<span x-text='(parseFloat(amount) + fee).toFixed(2)'></span></span>
                                </div>
                                <p class='text-[10px] text-slate-400 leading-tight'>Fees are inclusive of NIBSS charges and statutory Stamp Duty where applicable.</p>
                            </div>

                            <!-- Mandatory Password + OTP / 2FA Verification on Merchant Payout -->
                            <div class="p-4 bg-indigo-50/50 rounded-2xl border border-indigo-100 space-y-3" x-data="{ sending: false, otpNotice: '' }">
                                <p class="text-[11px] font-bold uppercase tracking-wider text-indigo-800">Security Verification Required</p>
                                <div>
                                    <label class="block text-xs font-bold text-slate-600 mb-1">Current Password</label>
                                    <input type="password" name="current_password" required autocomplete="current-password" placeholder="Enter your account password" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl text-sm outline-none focus:border-indigo-500">
                                </div>
                                <div>
                                    <div class="flex items-center justify-between mb-1">
                                        <label class="block text-xs font-bold text-slate-600"><?php echo $merchantHas2fa ? 'Google Authenticator Code' : '6-Digit Email OTP'; ?></label>
                                        <?php if (!$merchantHas2fa): ?>
                                            <button type="button" :disabled="sending" @click="sending = true; otpNotice = ''; fetch('payouts.php', { method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: 'action=send_payout_otp&csrf_token=<?php echo urlencode(csrf_token()); ?>' }).then(r => r.json()).then(d => { otpNotice = d.message || ''; sending = false; }).catch(() => { otpNotice = 'Failed to send OTP.'; sending = false; });" class="text-[11px] font-bold text-indigo-600 hover:underline disabled:opacity-50">
                                                <span x-text="sending ? 'Sending...' : 'Send Email OTP'"></span>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                    <input type="text" name="verification_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="000000" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl text-center font-mono text-lg font-bold tracking-[0.4em] outline-none focus:border-indigo-500">
                                    <p x-show="otpNotice" x-text="otpNotice" class="mt-1 text-[11px] font-semibold text-indigo-700"></p>
                                </div>
                            </div>

                            <button 
                                type="submit" 
                                <?php echo (!$payoutServiceEnabled || !$user['settlement_bank'] || $user['is_suspended'] || $user['payout_method_status'] === 'pending_switch' || $user['is_test_mode'] || $daily_count >= $max_daily) ? 'disabled' : ''; ?>
                                class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold shadow-lg shadow-indigo-200 hover:bg-indigo-700 transition-all disabled:opacity-50 disabled:shadow-none"
                            >
                                <?php
                                if (!$payoutServiceEnabled) echo 'Service Offline';
                                elseif ($user['is_test_mode']) echo 'Live Mode Only';
                                elseif ($user['payout_method_status'] === 'pending_switch') echo 'Payouts on Hold';
                                elseif ($daily_count >= $max_daily) echo 'Limit Reached';
                                else echo 'Confirm Withdrawal';
                                ?>
                            </button>
                        </form>
                    </div>
                </div>

                <div class="lg:col-span-2 bg-white rounded-[2.5rem] border border-slate-200 shadow-sm overflow-hidden">
                    <div class="p-8 border-b border-slate-100 flex items-center justify-between bg-slate-50/50">
                        <h3 class="text-xl font-bold text-slate-900">Payout History</h3>
                        <div class="flex items-center gap-2 text-xs font-bold text-slate-400 uppercase tracking-widest">
                            <i data-lucide="activity" class="w-4 h-4"></i>
                            Real-time
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left">
                            <thead class="bg-slate-50">
                                <tr>
                                    <th class="px-4 sm:px-8 py-5 text-[10px] font-bold text-slate-500 uppercase tracking-widest">Amount</th>
                                    <th class="hidden md:table-cell px-8 py-5 text-[10px] font-bold text-slate-500 uppercase tracking-widest">Fee / Net</th>
                                    <th class="px-4 sm:px-8 py-5 text-[10px] font-bold text-slate-500 uppercase tracking-widest">Status</th>
                                    <th class="hidden sm:table-cell px-8 py-5 text-[10px] font-bold text-slate-500 uppercase tracking-widest">Date</th>
                                    <th class="hidden md:table-cell px-8 py-5 text-[10px] font-bold text-slate-500 uppercase tracking-widest">Destination</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <?php foreach ($payouts as $p): ?>
                                    <tr class="hover:bg-slate-50/50 transition-colors">
                                        <td class="px-4 sm:px-8 py-5 font-bold text-slate-900"><?php echo formatCurrency($p['amount']); ?></td>
                                        <td class="hidden md:table-cell px-8 py-5">
                                            <div class="text-[10px] text-slate-400 font-medium">Fee: <?php echo formatCurrency($p['fee_amount'] ?? 0); ?></div>
                                            <div class="text-xs font-bold text-emerald-600">Net: <?php echo formatCurrency($p['net_amount'] ?? $p['amount']); ?></div>
                                        </td>
                                        <td class="px-4 sm:px-8 py-5">
                                            <span class="px-3 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider <?php echo $p['status'] === 'processed' ? 'bg-emerald-100 text-emerald-700' : ($p['status'] === 'pending' ? 'bg-amber-100 text-amber-700' : 'bg-red-100 text-red-700'); ?>">
                                                <?php echo $p['status']; ?>
                                            </span>
                                        </td>
                                        <td class="hidden sm:table-cell px-8 py-5 text-sm text-slate-500 font-medium"><?php echo date('M d, Y H:i', strtotime($p['request_date'])); ?></td>
                                        <td class="hidden md:table-cell px-8 py-5">
                                            <p class="text-xs font-bold text-slate-700"><?php echo $p['bank_name']; ?></p>
                                            <p class="text-[10px] text-slate-400 font-mono"><?php echo $p['account_number']; ?></p>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (empty($payouts)): ?>
                                    <tr>
                                        <td colspan="5" class="px-8 py-16 text-center text-slate-400 italic">No payout history found.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    <!-- Bulk Payouts — A9 CSV + VTU -->
<div id="bulkPayouts" class="mt-8 bg-white p-6 rounded-3xl border border-slate-200 shadow-sm">
<h3 class="font-bold text-slate-900">Bulk Payouts — A9 <span class="text-xs bg-indigo-100 text-indigo-700 px-2 py-1 rounded-full">CSV up to 500</span></h3>
<p class="text-xs text-slate-500 mt-1">Upload CSV (bank_code,account_number,amount,narration) — charged from wallet, queued per active provider. API POST /api/payout/bulk</p>
<div class="mt-4 flex flex-wrap gap-2">
<label class="bg-slate-900 text-white px-4 py-2.5 rounded-xl text-sm font-bold cursor-pointer">Choose CSV <input type="file" id="bulkCsv" accept=".csv" class="hidden"></label>
<button id="bulkSubmit" class="bg-indigo-600 text-white px-5 py-2.5 rounded-xl text-sm font-bold">Queue Bulk Payout</button>
<a href="data:text/csv,bank_code,account_number,amount,narration%0A057,0123456789,5000,Vendor%20A" download="payhub_bulk_template.csv" class="text-xs font-bold text-slate-600 px-3 py-2.5">Download template CSV</a>
</div>
<div id="bulkPreview" class="mt-4 hidden"><p class="text-xs font-bold">Preview (<span id="bulkCount">0</span> rows)</p><div class="overflow-x-auto max-h-64 mt-2 border rounded-xl"><table class="w-full text-xs" id="bulkTable"><thead><tr class="bg-slate-50 text-slate-400"><th class="text-left p-2">Bank</th><th>Account</th><th>Amount</th><th>Narration</th></tr></thead><tbody></tbody></table></div></div>
<div id="bulkMsg" class="mt-3 text-xs font-semibold"></div>
</div>
<script>
let bulkRows=[];
document.getElementById('bulkCsv')?.addEventListener('change', e=>{
  const f=e.target.files[0]; if(!f) return;
  const reader=new FileReader();
  reader.onload=()=>{
    const lines=reader.result.split(/\r?\n/).filter(l=>l.trim());
    const header=lines[0].toLowerCase();
    const start = header.includes('bank_code') ? 1 : 0;
    bulkRows=[];
    for(let i=start;i<lines.length;i++){
      const cols=lines[i].split(',').map(s=>s.trim().replace(/^"|"$/g,''));
      if(cols.length<3) continue;
      bulkRows.push({bank_code:cols[0], account_number:cols[1].replace(/\D/g,''), amount:cols[2], narration:cols[3]||'Bulk payout'});
    }
    const tb=document.querySelector('#bulkTable tbody'); tb.innerHTML='';
    bulkRows.slice(0,50).forEach(r=>{
      const tr=document.createElement('tr'); tr.className='border-b';
      tr.innerHTML=`<td class="p-2 font-mono">${r.bank_code}</td><td class="p-2 font-mono">${r.account_number}</td><td class="p-2">${r.amount}</td><td class="p-2">${r.narration}</td>`;
      tb.appendChild(tr);
    });
    document.getElementById('bulkCount').textContent=bulkRows.length;
    document.getElementById('bulkPreview').classList.remove('hidden');
  };
  reader.readAsText(f);
});
document.getElementById('bulkSubmit')?.addEventListener('click', async ()=>{
  const msg=document.getElementById('bulkMsg'); msg.textContent='';
  if(bulkRows.length===0){ msg.textContent='Choose a CSV first.'; msg.className='mt-3 text-xs font-semibold text-amber-700'; return; }
  msg.textContent='Queuing...';
  try{
    const sk=localStorage.getItem('payhub_sk')||'';
    const r=await fetch('../api/payout/bulk.php',{method:'POST', headers:{'Content-Type':'application/json','Authorization':'Bearer '+sk}, body: JSON.stringify({payouts: bulkRows})});
    const j=await r.json();
    if(j.status){ msg.textContent='Queued '+j.data.queued+' payouts — batch '+j.data.batch_id; msg.className='mt-3 text-xs font-semibold text-emerald-700'; }
    else { msg.textContent=j.message||'Failed'; msg.className='mt-3 text-xs font-semibold text-rose-600'; }
  }catch(e){ msg.textContent='Error: '+e.message; msg.className='mt-3 text-xs font-semibold text-rose-600'; }
});
</script>

<?php include "../includes/merchant-quick-actions.php"; ?>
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
