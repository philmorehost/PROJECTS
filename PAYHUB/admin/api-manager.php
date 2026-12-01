<?php
// php-version/admin/api-manager.php
require_once '../includes/functions.php';

if (!isLoggedIn() || !isAdmin()) redirect('../login.php');

$user = getAuthUser(true);
$pageTitle = 'API & Gateway Manager - Admin Hub';
$db = Database::connect();

$hasPin = !empty($user['security_pin']);
$has2fa = !empty($user['two_factor_enabled']) && !empty($user['two_factor_secret']);
$success_msg = '';
$error_msg = '';

function mask_secret_key_preview(string $key): string {
    $key = trim($key);
    if ($key === '') {
        return 'Not configured';
    }
    if (strlen($key) <= 12) {
        return str_repeat('•', strlen($key));
    }
    return substr($key, 0, 8) . '••••••••••••' . substr($key, -4);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = 'Invalid security token. Refresh the page and try again.';
    } else {
        $action = (string)($_POST['action'] ?? 'update_keys');

        // All gateway & global API switches require Security PIN (+ Google Auth / Email OTP)
        if (in_array($action, ['update_keys', 'update_test_keys', 'toggle_global_api', 'toggle_payout_api', 'toggle_force_merchant_security', 'revoke_all_merchant_keys'], true)) {
            $pin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
            $totp = preg_replace('/\s+/', '', (string)($_POST['stepup_code'] ?? ($_POST['auth_code'] ?? '')));
            if ($hasPin) {
                $stepup = verify_admin_stepup($user, $pin, $totp, false);
                if (!$stepup['ok']) {
                    $error_msg = $stepup['error'];
                }
            }
        }

        if ($error_msg === '') {
            if ($action === 'update_keys') {
                $newSk = trim((string)($_POST['paystack_secret_key'] ?? ''));
                $newPk = trim((string)($_POST['paystack_public_key'] ?? ''));

                if ($newPk !== '') {
                    setConfig('paystack_public_key', $newPk);
                }
                if ($newSk !== '') {
                    setConfig('paystack_secret_key', $newSk);
                }
                log_security_event('gateway_live_keys_updated', 'Admin updated Paystack Live API configuration.', 'critical', (int)$user['id']);
                $success_msg = "Live Paystack gateway credentials updated securely.";
            } elseif ($action === 'update_test_keys') {
                $newTestSk = trim((string)($_POST['paystack_test_secret_key'] ?? ''));
                $newTestPk = trim((string)($_POST['paystack_test_public_key'] ?? ''));

                if ($newTestPk !== '') {
                    setConfig('paystack_test_public_key', $newTestPk);
                }
                if ($newTestSk !== '') {
                    setConfig('paystack_test_secret_key', $newTestSk);
                }
                log_security_event('gateway_test_keys_updated', 'Admin updated Paystack Test API configuration.', 'warning', (int)$user['id']);
                $success_msg = "Test Paystack gateway credentials updated securely.";
            } elseif ($action === 'toggle_global_api') {
                $enable = ((string)($_POST['enable'] ?? '0') === '1') ? '1' : '0';
                setConfig('merchant_api_enabled', $enable);
                log_security_event('global_merchant_api_toggled', 'Admin set global merchant_api_enabled=' . $enable, 'critical', (int)$user['id']);
                $success_msg = $enable === '1'
                    ? 'Global Merchant API access has been ENABLED.'
                    : 'Global Merchant API access has been TURNED OFF. All merchant /api/* requests are now blocked.';
            } elseif ($action === 'toggle_payout_api') {
                $enable = ((string)($_POST['enable'] ?? '0') === '1') ? '1' : '0';
                setConfig('payout_api_enabled', $enable);
                log_security_event('payout_api_toggled', 'Admin set global payout_api_enabled=' . $enable, 'critical', (int)$user['id']);
                $success_msg = $enable === '1'
                    ? 'Global Payout API endpoint enabled (only merchants explicitly enabled for Payout API can initiate queued requests).'
                    : 'Global Payout API (/api/payout/initialize.php) has been DISABLED. Website payment collection APIs remain active.';
            } elseif ($action === 'toggle_force_merchant_security') {
                $enable = ((string)($_POST['enable'] ?? '0') === '1') ? '1' : '0';
                setConfig('force_merchant_security_setup', $enable);
                log_security_event('force_merchant_security_toggled', 'Admin set force_merchant_security_setup=' . $enable, 'critical', (int)$user['id']);
                $success_msg = $enable === '1'
                    ? 'Mandatory Security PIN + 2FA Setup is now ENFORCED for all merchants. Unconfigured accounts cannot perform actions or use APIs until setup is completed.'
                    : 'Global Mandatory Merchant Security Setup enforcement turned OFF.';
            } elseif ($action === 'toggle_merchant_api') {
                $merchantId = (int)($_POST['merchant_id'] ?? 0);
                $enable = ((int)($_POST['enable'] ?? 0) === 1) ? 1 : 0;
                if ($merchantId > 0) {
                    $db->prepare("UPDATE users SET api_access_enabled = ? WHERE id = ? AND role = 'merchant'")
                       ->execute([$enable, $merchantId]);
                    log_security_event('merchant_api_toggled', "Admin set api_access_enabled={$enable} for merchant #{$merchantId}", 'warning', (int)$user['id']);
                    $success_msg = $enable === 1
                        ? "Payment API access re-enabled for merchant #{$merchantId}."
                        : "All API access turned OFF for merchant #{$merchantId}.";
                }
            } elseif ($action === 'toggle_merchant_payout_api') {
                $merchantId = (int)($_POST['merchant_id'] ?? 0);
                $enable = ((int)($_POST['enable'] ?? 0) === 1) ? 1 : 0;
                if ($merchantId > 0) {
                    $db->prepare("UPDATE users SET payout_api_enabled = ? WHERE id = ? AND role = 'merchant'")
                       ->execute([$enable, $merchantId]);
                    log_security_event('merchant_payout_api_toggled', "Admin set payout_api_enabled={$enable} for merchant #{$merchantId}", 'warning', (int)$user['id']);
                    $success_msg = $enable === 1
                        ? "Payout via API enabled for merchant #{$merchantId}."
                        : "Payout via API DISABLED for merchant #{$merchantId} (website payment collection API remains unaffected).";
                }
            } elseif ($action === 'toggle_merchant_force_setup') {
                $merchantId = (int)($_POST['merchant_id'] ?? 0);
                $enable = ((int)($_POST['enable'] ?? 0) === 1) ? 1 : 0;
                if ($merchantId > 0) {
                    $db->prepare("UPDATE users SET force_security_setup = ? WHERE id = ? AND role = 'merchant'")
                       ->execute([$enable, $merchantId]);
                    log_security_event('merchant_force_security_toggled', "Admin set force_security_setup={$enable} for merchant #{$merchantId}", 'info', (int)$user['id']);
                    $success_msg = $enable === 1
                        ? "Mandatory Security PIN + 2FA setup enforced for merchant #{$merchantId}."
                        : "Per-merchant mandatory security setup flag cleared for merchant #{$merchantId}.";
                }
            } elseif ($action === 'rotate_merchant_keys') {
                $merchantId = (int)($_POST['merchant_id'] ?? 0);
                if ($merchantId > 0) {
                    rotate_merchant_api_keys_encrypted($merchantId, $db);
                    log_security_event('admin_rotated_merchant_keys', "Admin forcibly rotated encrypted API keys for merchant #{$merchantId}", 'critical', (int)$user['id']);
                    $success_msg = "All Live & Test API keys for merchant #{$merchantId} have been revoked and rotated in the AES-256 vault.";
                }
            }
        }
    }
}

$sk = (string)getConfig('paystack_secret_key', '');
$pk = (string)getConfig('paystack_public_key', '');
$tsk = (string)getConfig('paystack_test_secret_key', '');
$tpk = (string)getConfig('paystack_test_public_key', '');
$skHealth = function_exists('payhub_secret_health_status') ? payhub_secret_health_status('paystack_secret_key') : ($sk !== '' ? 'ok' : 'empty');
$liveGatewayCheck = $sk !== '' ? paystack_call('balance', 'GET', [], false) : ['status' => false, 'message' => ($skHealth === 'unreadable_ciphertext' ? 'Paystack live secret key needs to be re-saved once below to bind to your permanent server config vault.' : 'Paystack live secret key is not configured yet.')];
$liveGatewayOk = is_array($liveGatewayCheck) && !empty($liveGatewayCheck['status']);
$liveGatewayMsg = $liveGatewayOk ? 'Connected to Paystack Live API' : (string)($liveGatewayCheck['message'] ?? 'Paystack connection check failed');
$merchantApiEnabled = (getConfig('merchant_api_enabled', '1') === '1');
$payoutApiEnabled = (getConfig('payout_api_enabled', '0') === '1');
$forceMerchantSec = (getConfig('force_merchant_security_setup', '0') === '1');

$merchants = [];
$apiMgrSql = "SELECT id, business_name, email, is_kyc_verified, is_suspended, security_pin, two_factor_enabled, two_factor_secret, COALESCE(email_otp_2fa_enabled, 0) AS email_otp_2fa_enabled, COALESCE(force_security_setup, 0) AS force_security_setup, COALESCE(api_access_enabled, 1) AS api_access_enabled, COALESCE(payout_api_enabled, 0) AS payout_api_enabled, api_key_rotated_at FROM users WHERE role = 'merchant' AND COALESCE(is_deleted, 0) = 0 ORDER BY id DESC";
try {
    $merchantsStmt = $db->query($apiMgrSql);
    $merchants = $merchantsStmt ? $merchantsStmt->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (\Throwable $apiMgrErr) {
    ensure_critical_tables(true);
    try {
        $merchantsStmt = $db->query($apiMgrSql);
        $merchants = $merchantsStmt ? $merchantsStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (\Throwable $apiMgrFallbackErr) {
        error_log('[PayHub API Manager Query] ' . $apiMgrFallbackErr->getMessage());
        try {
            $rawRows = $db->query("SELECT * FROM users WHERE role = 'merchant' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rawRows as $r) {
                if ((int)($r['is_deleted'] ?? 0) === 1) continue;
                $r['email_otp_2fa_enabled'] = (int)($r['email_otp_2fa_enabled'] ?? 0);
                $r['force_security_setup'] = (int)($r['force_security_setup'] ?? 0);
                $r['api_access_enabled'] = (int)($r['api_access_enabled'] ?? 1);
                $r['payout_api_enabled'] = (int)($r['payout_api_enabled'] ?? 0);
                $r['api_key_rotated_at'] = $r['api_key_rotated_at'] ?? null;
                $merchants[] = $r;
            }
        } catch (\Throwable $inner) {
            $merchants = [];
        }
    }
}

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data="{ mobileMenuOpen: false }">
    <?php include '../includes/sidebar.php'; ?>

    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>

        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="max-w-5xl mx-auto space-y-8">
                <div class="flex flex-wrap justify-between items-center gap-4">
                    <div>
                        <h1 class="text-2xl font-bold text-slate-900 mb-1">API &amp; Gateway Security Center</h1>
                        <p class="text-slate-500 text-sm">Control Merchant API access switches, revoke compromised keys, and manage masked Paystack credentials</p>
                    </div>
                    <a href="api-logs.php" class="bg-white border border-slate-200 px-5 py-2.5 rounded-xl font-bold text-sm text-slate-700 hover:bg-slate-50 transition-all flex items-center gap-2 shadow-sm">
                        <i data-lucide="file-text" class="w-4 h-4"></i>
                        View API Logs
                    </a>
                </div>

                <?php if ($success_msg): ?>
                    <div class="p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-200 font-semibold text-sm">
                        <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <?php if ($error_msg): ?>
                    <div class="p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-200 font-semibold text-sm">
                        <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <div class="p-5 rounded-3xl border flex flex-col sm:flex-row sm:items-center justify-between gap-4 <?php echo $liveGatewayOk ? 'bg-emerald-50/70 border-emerald-200 text-emerald-900' : 'bg-amber-50 border-amber-200 text-amber-950'; ?>">
                    <div class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl <?php echo $liveGatewayOk ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-200/70 text-amber-800'; ?>">
                            <i data-lucide="<?php echo $liveGatewayOk ? 'check-circle-2' : 'alert-triangle'; ?>" class="w-5 h-5"></i>
                        </span>
                        <div>
                            <p class="font-bold text-sm"><?php echo $liveGatewayOk ? 'Paystack Live Gateway Connected' : 'Paystack Live Gateway Attention Required'; ?></p>
                            <p class="text-xs mt-0.5 opacity-90"><?php echo htmlspecialchars($liveGatewayMsg, ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                    </div>
                    <?php if (!$liveGatewayOk): ?>
                        <a href="#livePaystackCredentials" class="shrink-0 inline-flex items-center gap-1.5 rounded-xl bg-amber-600 px-4 py-2 text-xs font-bold text-white hover:bg-amber-700 transition-colors">
                            Update Live Key Below &darr;
                        </a>
                    <?php endif; ?>
                </div>

                <!-- Global Merchant API Kill-Switches -->
                <div class="grid md:grid-cols-2 gap-6">
                    <!-- Master Merchant API Switch -->
                    <div class="bg-white p-6 rounded-3xl border <?php echo $merchantApiEnabled ? 'border-emerald-200' : 'border-rose-300 bg-rose-50/30'; ?> shadow-sm flex flex-col justify-between gap-5">
                        <div>
                            <div class="flex items-center justify-between gap-2 mb-3">
                                <span class="text-xs font-extrabold uppercase tracking-wider text-slate-500">Master Merchant API Switch</span>
                                <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase <?php echo $merchantApiEnabled ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'; ?>">
                                    <?php echo $merchantApiEnabled ? 'API Online' : 'API Turned OFF'; ?>
                                </span>
                            </div>
                            <h3 class="text-lg font-bold text-slate-900 mb-1">All Merchant API Endpoints</h3>
                            <p class="text-xs text-slate-500 leading-relaxed">
                                Turning this OFF immediately blocks every merchant API request (<code>/api/transaction/*</code>, <code>/api/payout/*</code>, <code>/api/virtual-accounts.php</code>, <code>/api/bank/*</code>) across the platform.
                            </p>
                        </div>
                        <form method="POST" class="space-y-3 pt-4 border-t border-slate-100">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="toggle_global_api">
                            <input type="hidden" name="enable" value="<?php echo $merchantApiEnabled ? '0' : '1'; ?>">
                            <?php if ($hasPin): ?>
                                <div class="grid <?php echo $has2fa ? 'grid-cols-2' : 'grid-cols-1'; ?> gap-2">
                                    <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php if ($has2fa): ?>
                                        <input type="text" name="auth_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="Google Auth" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <button type="submit" class="w-full py-3 rounded-xl font-bold text-sm transition-all <?php echo $merchantApiEnabled ? 'bg-rose-600 text-white hover:bg-rose-700' : 'bg-emerald-600 text-white hover:bg-emerald-700'; ?>">
                                <?php echo $merchantApiEnabled ? 'Turn OFF Merchant API Globally' : 'Turn ON Merchant API Globally'; ?>
                            </button>
                        </form>
                    </div>

                    <!-- Dedicated Payout API Switch -->
                    <div class="bg-white p-6 rounded-3xl border <?php echo $payoutApiEnabled ? 'border-slate-200' : 'border-amber-300 bg-amber-50/30'; ?> shadow-sm flex flex-col justify-between gap-5">
                        <div>
                            <div class="flex items-center justify-between gap-2 mb-3">
                                <span class="text-xs font-extrabold uppercase tracking-wider text-slate-500">Payout API Endpoint</span>
                                <span class="px-3 py-1 rounded-full text-[11px] font-bold uppercase <?php echo $payoutApiEnabled ? 'bg-indigo-100 text-indigo-800' : 'bg-amber-100 text-amber-800'; ?>">
                                    <?php echo $payoutApiEnabled ? 'Queue Only (Approval Req.)' : 'Payout API Disabled'; ?>
                                </span>
                            </div>
                            <h3 class="text-lg font-bold text-slate-900 mb-1">API Payout Initiation (<code>/api/payout/initialize.php</code>)</h3>
                            <p class="text-xs text-slate-500 leading-relaxed">
                                Turn OFF to completely disable payout requests via API while keeping payment collections active. Even when enabled, API payouts never auto-send — they strictly require Admin Google Authenticator approval.
                            </p>
                        </div>
                        <form method="POST" class="space-y-3 pt-4 border-t border-slate-100">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="toggle_payout_api">
                            <input type="hidden" name="enable" value="<?php echo $payoutApiEnabled ? '0' : '1'; ?>">
                            <?php if ($hasPin): ?>
                                <div class="grid <?php echo $has2fa ? 'grid-cols-2' : 'grid-cols-1'; ?> gap-2">
                                    <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php if ($has2fa): ?>
                                        <input type="text" name="auth_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="Google Auth" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <button type="submit" class="w-full py-3 rounded-xl font-bold text-sm transition-all <?php echo $payoutApiEnabled ? 'bg-amber-600 text-white hover:bg-amber-700' : 'bg-indigo-600 text-white hover:bg-indigo-700'; ?>">
                                <?php echo $payoutApiEnabled ? 'Disable Payout via API Globally' : 'Enable Payout via API Globally'; ?>
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Force Merchant Security PIN + 2FA Setup Policy Card -->
                <div class="bg-white p-6 rounded-3xl border <?php echo $forceMerchantSec ? 'border-indigo-300 bg-indigo-50/30' : 'border-slate-200'; ?> shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-6">
                    <div class="space-y-1">
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-extrabold uppercase tracking-wider text-indigo-600">Mandatory Account Security Policy</span>
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase <?php echo $forceMerchantSec ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'; ?>">
                                <?php echo $forceMerchantSec ? 'Enforced Globally' : 'Optional / Per-Merchant'; ?>
                            </span>
                        </div>
                        <h3 class="text-lg font-bold text-slate-900">Force Security PIN + Google Auth / Email OTP Setup for All Merchants</h3>
                        <p class="text-xs text-slate-500 max-w-2xl leading-relaxed">
                            When enabled, any merchant who has not configured their 4-digit Security PIN + 2FA cannot perform portal functions, make changes, or run API calls until setup is completed. Merchants who have completed setup continue receiving website payments without interruption.
                        </p>
                    </div>
                    <form method="POST" class="shrink-0">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="toggle_force_merchant_security">
                        <input type="hidden" name="enable" value="<?php echo $forceMerchantSec ? '0' : '1'; ?>">
                        <button type="submit" class="px-6 py-3.5 rounded-xl font-bold text-sm transition-all <?php echo $forceMerchantSec ? 'bg-slate-900 text-white hover:bg-slate-800' : 'bg-indigo-600 text-white hover:bg-indigo-700 shadow-lg shadow-indigo-600/20'; ?>">
                            <?php echo $forceMerchantSec ? 'Turn OFF Global Forced Setup' : 'Force PIN + 2FA Setup for All Merchants'; ?>
                        </button>
                    </form>
                </div>

                <!-- Per-Merchant API & Payout API Access Controls -->
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="font-bold text-slate-900">Per-Merchant API, Payout API &amp; Security Gate Control</h3>
                            <p class="text-xs text-slate-500">Disable Payout via API per merchant (keeping website payment collection active), toggle full API access, force PIN+2FA setup, or rotate keys.</p>
                        </div>
                        <span class="text-xs font-bold text-slate-400"><?php echo count($merchants); ?> Merchant(s)</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left">
                            <thead class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                <tr>
                                    <th class="px-6 py-3.5">Merchant</th>
                                    <th class="px-6 py-3.5">Security PIN + 2FA</th>
                                    <th class="px-6 py-3.5">Payment API</th>
                                    <th class="px-6 py-3.5">Payout via API</th>
                                    <th class="px-6 py-3.5 text-right">Controls</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 text-sm">
                                <?php foreach ($merchants as $m): ?>
                                    <?php
                                        $mApiOn = ((int)$m['api_access_enabled'] === 1);
                                        $mPayoutApiOn = ((int)$m['payout_api_enabled'] === 1);
                                        $mSecReady = has_completed_security_setup($m);
                                        $mForceSec = ((int)$m['force_security_setup'] === 1);
                                    ?>
                                    <tr class="hover:bg-slate-50/60">
                                        <td class="px-6 py-4">
                                            <div class="font-bold text-slate-900"><?php echo htmlspecialchars((string)($m['business_name'] ?: 'Merchant #' . $m['id']), ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="text-xs text-slate-500"><?php echo htmlspecialchars((string)$m['email'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td class="px-6 py-4 text-xs">
                                            <span class="px-2.5 py-0.5 rounded-full font-bold <?php echo $mSecReady ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'; ?>">
                                                <?php echo $mSecReady ? 'PIN + 2FA Ready' : 'Not Configured'; ?>
                                            </span>
                                            <?php if ($forceMerchantSec || $mForceSec): ?>
                                                <span class="ml-1 px-2 py-0.5 rounded-full font-bold bg-indigo-100 text-indigo-700">Forced</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4">
                                            <span class="px-2.5 py-1 rounded-full text-[11px] font-bold uppercase <?php echo ($mApiOn && $merchantApiEnabled) ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'; ?>">
                                                <?php echo !$merchantApiEnabled ? 'Global OFF' : ($mApiOn ? 'Payments ON' : 'API OFF'); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4">
                                            <span class="px-2.5 py-1 rounded-full text-[11px] font-bold uppercase <?php echo ($mPayoutApiOn && $payoutApiEnabled) ? 'bg-indigo-50 text-indigo-700 border border-indigo-200' : 'bg-amber-50 text-amber-800 border border-amber-200'; ?>">
                                                <?php echo !$payoutApiEnabled ? 'Disabled Globally' : ($mPayoutApiOn ? 'Payout API ON' : 'Payout API OFF'); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-right">
                                            <div class="inline-flex flex-wrap justify-end items-center gap-1.5">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_merchant_payout_api">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <input type="hidden" name="enable" value="<?php echo $mPayoutApiOn ? '0' : '1'; ?>">
                                                    <button type="submit" class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold transition-all <?php echo $mPayoutApiOn ? 'bg-amber-50 text-amber-800 border border-amber-200 hover:bg-amber-100' : 'bg-indigo-50 text-indigo-700 border border-indigo-200 hover:bg-indigo-100'; ?>">
                                                        <?php echo $mPayoutApiOn ? 'Disable Payout API' : 'Allow Payout API'; ?>
                                                    </button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_merchant_api">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <input type="hidden" name="enable" value="<?php echo $mApiOn ? '0' : '1'; ?>">
                                                    <button type="submit" class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold transition-all <?php echo $mApiOn ? 'bg-rose-50 text-rose-700 border border-rose-200 hover:bg-rose-100' : 'bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100'; ?>">
                                                        <?php echo $mApiOn ? 'Turn OFF API' : 'Turn ON API'; ?>
                                                    </button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_merchant_force_setup">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <input type="hidden" name="enable" value="<?php echo $mForceSec ? '0' : '1'; ?>">
                                                    <button type="submit" class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold bg-slate-100 text-slate-700 hover:bg-slate-200 transition-all">
                                                        <?php echo $mForceSec ? 'Unforce Setup' : 'Force PIN+2FA'; ?>
                                                    </button>
                                                </form>
                                                <form method="POST" class="inline" onsubmit="return confirm('Revoke and rotate all Live and Test API keys for this merchant immediately?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="rotate_merchant_keys">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <button type="submit" class="px-2.5 py-1.5 rounded-xl text-[11px] font-bold bg-slate-900 text-white hover:bg-slate-800 transition-all">
                                                        Revoke Keys
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Masked Paystack Gateway Credentials -->
                <div class="grid md:grid-cols-2 gap-8">
                    <!-- Live Keys -->
                    <div id="livePaystackCredentials" class="bg-white p-8 rounded-3xl border border-slate-200 shadow-sm">
                        <div class="flex items-center gap-3 mb-6">
                            <div class="w-10 h-10 bg-indigo-50 rounded-xl flex items-center justify-center text-indigo-600">
                                <i data-lucide="shield-check" class="w-5 h-5"></i>
                            </div>
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Paystack Live Credentials</h3>
                                <p class="text-xs text-slate-500">Secret key is masked in HTML: <code class="font-mono font-bold text-slate-700"><?php echo htmlspecialchars(mask_secret_key_preview($sk), ENT_QUOTES, 'UTF-8'); ?></code></p>
                            </div>
                        </div>

                        <form method="POST" class="space-y-4">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="update_keys">
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Live Public Key</label>
                                <input type="text" name="paystack_public_key" value="<?php echo htmlspecialchars($pk, ENT_QUOTES, 'UTF-8'); ?>" placeholder="pk_live_..." class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Replace Live Secret Key (Leave blank to keep existing)</label>
                                <input type="password" name="paystack_secret_key" value="" autocomplete="new-password" placeholder="sk_live_... (hidden for security)" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-sm">
                            </div>
                            <?php if ($hasPin): ?>
                                <div class="grid <?php echo $has2fa ? 'grid-cols-2' : 'grid-cols-1'; ?> gap-2">
                                    <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php if ($has2fa): ?>
                                        <input type="text" name="auth_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="Google Auth" class="px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <button type="submit" class="w-full bg-indigo-600 text-white py-3.5 rounded-xl font-bold hover:bg-indigo-700 transition-all">Save Live Credentials</button>
                        </form>
                    </div>

                    <!-- Test Keys -->
                    <div class="bg-white p-8 rounded-3xl border border-slate-200 shadow-sm">
                        <div class="flex items-center gap-3 mb-6">
                            <div class="w-10 h-10 bg-amber-50 rounded-xl flex items-center justify-center text-amber-600">
                                <i data-lucide="flask-conical" class="w-5 h-5"></i>
                            </div>
                            <div>
                                <h3 class="text-lg font-bold text-slate-900">Paystack Test Credentials</h3>
                                <p class="text-xs text-slate-500">Test secret: <code class="font-mono font-bold text-slate-700"><?php echo htmlspecialchars(mask_secret_key_preview($tsk), ENT_QUOTES, 'UTF-8'); ?></code></p>
                            </div>
                        </div>

                        <form method="POST" class="space-y-4">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="update_test_keys">
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Test Public Key</label>
                                <input type="text" name="paystack_test_public_key" value="<?php echo htmlspecialchars($tpk, ENT_QUOTES, 'UTF-8'); ?>" placeholder="pk_test_..." class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1.5">Replace Test Secret Key (Leave blank to keep existing)</label>
                                <input type="password" name="paystack_test_secret_key" value="" autocomplete="new-password" placeholder="sk_test_... (hidden for security)" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-sm">
                            </div>
                            <?php if ($hasPin): ?>
                                <div class="grid <?php echo $has2fa ? 'grid-cols-2' : 'grid-cols-1'; ?> gap-2">
                                    <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php if ($has2fa): ?>
                                        <input type="text" name="auth_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="Google Auth" class="px-3 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <button type="submit" class="w-full bg-amber-600 text-white py-3.5 rounded-xl font-bold hover:bg-amber-700 transition-all">Save Test Credentials</button>
                        </form>
                    </div>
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
