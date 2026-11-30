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

        // All gateway & global API switches require Security PIN (+ Google Auth when configured)
        if (in_array($action, ['update_keys', 'update_test_keys', 'toggle_global_api', 'toggle_payout_api', 'revoke_all_merchant_keys'], true)) {
            $pin = trim((string)($_POST['security_pin'] ?? ''));
            $totp = preg_replace('/\s+/', '', (string)($_POST['auth_code'] ?? ''));
            if ($hasPin) {
                $stepup = verify_admin_stepup($user, $pin, $totp, $has2fa);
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
                log_security_event('payout_api_toggled', 'Admin set payout_api_enabled=' . $enable, 'critical', (int)$user['id']);
                $success_msg = $enable === '1'
                    ? 'Merchant Payout API endpoint enabled (requests still require Admin Google Authenticator approval).'
                    : 'Merchant Payout API endpoint (/api/payout/initialize.php) has been TURNED OFF.';
            } elseif ($action === 'toggle_merchant_api') {
                $merchantId = (int)($_POST['merchant_id'] ?? 0);
                $enable = ((int)($_POST['enable'] ?? 0) === 1) ? 1 : 0;
                if ($merchantId > 0) {
                    $db->prepare("UPDATE users SET api_access_enabled = ? WHERE id = ? AND role = 'merchant'")
                       ->execute([$enable, $merchantId]);
                    log_security_event('merchant_api_toggled', "Admin set api_access_enabled={$enable} for merchant #{$merchantId}", 'warning', (int)$user['id']);
                    $success_msg = $enable === 1
                        ? "API access re-enabled for merchant #{$merchantId}."
                        : "API access turned OFF for merchant #{$merchantId}.";
                }
            } elseif ($action === 'rotate_merchant_keys') {
                $merchantId = (int)($_POST['merchant_id'] ?? 0);
                if ($merchantId > 0) {
                    $pk = 'pk_live_' . bin2hex(random_bytes(16));
                    $sk = 'sk_live_' . bin2hex(random_bytes(16));
                    $tpk = 'pk_test_' . bin2hex(random_bytes(16));
                    $tsk = 'sk_test_' . bin2hex(random_bytes(16));
                    $db->prepare("UPDATE users SET public_key = ?, secret_key = ?, test_public_key = ?, test_secret_key = ?, api_key_rotated_at = NOW() WHERE id = ? AND role = 'merchant'")
                       ->execute([$pk, $sk, $tpk, $tsk, $merchantId]);
                    log_security_event('admin_rotated_merchant_keys', "Admin forcibly rotated API keys for merchant #{$merchantId}", 'critical', (int)$user['id']);
                    $success_msg = "All Live & Test API keys for merchant #{$merchantId} have been revoked and rotated.";
                }
            }
        }
    }
}

$sk = (string)getConfig('paystack_secret_key', '');
$pk = (string)getConfig('paystack_public_key', '');
$tsk = (string)getConfig('paystack_test_secret_key', '');
$tpk = (string)getConfig('paystack_test_public_key', '');
$merchantApiEnabled = (getConfig('merchant_api_enabled', '1') === '1');
$payoutApiEnabled = (getConfig('payout_api_enabled', '1') === '1');

$merchantsStmt = $db->query("SELECT id, business_name, email, is_kyc_verified, is_suspended, COALESCE(api_access_enabled, 1) AS api_access_enabled, api_key_rotated_at FROM users WHERE role = 'merchant' AND COALESCE(is_deleted, 0) = 0 ORDER BY id DESC");
$merchants = $merchantsStmt->fetchAll(PDO::FETCH_ASSOC);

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
                                <?php echo $payoutApiEnabled ? 'Turn OFF Payout API Endpoint' : 'Enable Payout API Endpoint'; ?>
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Per-Merchant API Access Controls -->
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                    <div class="px-6 py-5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="font-bold text-slate-900">Per-Merchant API Access Control</h3>
                            <p class="text-xs text-slate-500">Disable API access or rotate compromised API keys for individual merchants without suspending their dashboard login.</p>
                        </div>
                        <span class="text-xs font-bold text-slate-400"><?php echo count($merchants); ?> Merchant(s)</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left">
                            <thead class="bg-slate-50 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                <tr>
                                    <th class="px-6 py-3.5">Merchant</th>
                                    <th class="px-6 py-3.5">KYC / Account</th>
                                    <th class="px-6 py-3.5">API Status</th>
                                    <th class="px-6 py-3.5">Last Key Rotation</th>
                                    <th class="px-6 py-3.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 text-sm">
                                <?php foreach ($merchants as $m): ?>
                                    <?php $mApiOn = ((int)$m['api_access_enabled'] === 1); ?>
                                    <tr class="hover:bg-slate-50/60">
                                        <td class="px-6 py-4">
                                            <div class="font-bold text-slate-900"><?php echo htmlspecialchars((string)($m['business_name'] ?: 'Merchant #' . $m['id']), ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="text-xs text-slate-500"><?php echo htmlspecialchars((string)$m['email'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td class="px-6 py-4 text-xs">
                                            <span class="px-2 py-0.5 rounded-full font-bold <?php echo (int)$m['is_kyc_verified'] === 1 ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'; ?>">
                                                <?php echo (int)$m['is_kyc_verified'] === 1 ? 'KYC Verified' : 'Unverified'; ?>
                                            </span>
                                            <?php if (!empty($m['is_suspended'])): ?>
                                                <span class="ml-1 px-2 py-0.5 rounded-full font-bold bg-rose-100 text-rose-700">Suspended</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-6 py-4">
                                            <span class="px-2.5 py-1 rounded-full text-[11px] font-bold uppercase <?php echo ($mApiOn && $merchantApiEnabled) ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'; ?>">
                                                <?php echo !$merchantApiEnabled ? 'Blocked (Global OFF)' : ($mApiOn ? 'API Enabled' : 'API Disabled'); ?>
                                            </span>
                                        </td>
                                        <td class="px-6 py-4 text-xs text-slate-500">
                                            <?php echo !empty($m['api_key_rotated_at']) ? htmlspecialchars((string)$m['api_key_rotated_at'], ENT_QUOTES, 'UTF-8') : 'Original'; ?>
                                        </td>
                                        <td class="px-6 py-4 text-right">
                                            <div class="inline-flex items-center gap-2">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_merchant_api">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <input type="hidden" name="enable" value="<?php echo $mApiOn ? '0' : '1'; ?>">
                                                    <button type="submit" class="px-3 py-1.5 rounded-xl text-xs font-bold transition-all <?php echo $mApiOn ? 'bg-rose-50 text-rose-700 border border-rose-200 hover:bg-rose-100' : 'bg-emerald-50 text-emerald-700 border border-emerald-200 hover:bg-emerald-100'; ?>">
                                                        <?php echo $mApiOn ? 'Turn OFF API' : 'Turn ON API'; ?>
                                                    </button>
                                                </form>
                                                <form method="POST" class="inline" onsubmit="return confirm('Revoke and rotate all Live and Test API keys for this merchant immediately?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="rotate_merchant_keys">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <button type="submit" class="px-3 py-1.5 rounded-xl text-xs font-bold bg-slate-100 text-slate-700 hover:bg-slate-200 transition-all">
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
                    <div class="bg-white p-8 rounded-3xl border border-slate-200 shadow-sm">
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
