<?php
// php-version/merchant/api-keys.php
require_once '../includes/functions.php';

if (!isLoggedIn()) redirect('../login.php');
requireCompliance();

$user = getAuthUser(true);
$pageTitle = 'API Keys & Vault - Payhub';
$db = Database::connect();

$globalApiEnabled = (getConfig('merchant_api_enabled', '1') === '1');
$merchantApiEnabled = ((int)($user['api_access_enabled'] ?? 1) === 1);
$apiAvailable = ($globalApiEnabled && $merchantApiEnabled);

$globalPayoutApiEnabled = (getConfig('payout_api_enabled', '0') === '1');
$merchantPayoutApiEnabled = ((int)($user['payout_api_enabled'] ?? 0) === 1);
$payoutApiAvailable = ($apiAvailable && $globalPayoutApiEnabled && $merchantPayoutApiEnabled);

$error_msg = '';
$success_msg = '';
$revealedLiveSk = null;
$revealedTestSk = null;

$isImpersonating = !empty($_SESSION['admin_id']) && (int)$_SESSION['admin_id'] !== (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = 'Invalid security token. Reload and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');

        // Step-up check (Security PIN + Google Auth / Email OTP)
        $stepPin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
        $stepCode = trim((string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? '')));
        $stepCheck = verify_user_stepup($user, $stepPin, $stepCode, false);

        if (!$stepCheck['ok']) {
            $error_msg = $stepCheck['error'];
        } elseif ($isImpersonating) {
            $error_msg = 'API secret keys cannot be revealed, rotated, or modified from an impersonation session.';
        } elseif (!$apiAvailable) {
            $error_msg = 'API access is currently disabled by platform administration.';
        } elseif ($action === 'reveal_keys') {
            if ((int)$user['is_kyc_verified'] === 1) {
                $revealedLiveSk = payhub_decrypt_secret((string)($user['secret_key'] ?? ''));
            }
            $revealedTestSk = payhub_decrypt_secret((string)($user['test_secret_key'] ?? ''));
            log_security_event('merchant_revealed_api_keys', "Merchant #{$user['id']} unlocked API secret keys via PIN + 2FA step-up.", 'info', (int)$user['id']);
            $success_msg = 'Secret keys unlocked for this view only. Never share or expose secret keys in frontend code.';
        } elseif ($action === 'regenerate') {
            if (!password_verify((string)($_POST['current_password'] ?? ''), (string)$user['password_hash'])) {
                security_rate_limit_record('merchant_key_rotate_fail', (string)$user['email']);
                $error_msg = 'Incorrect current account password. API keys were not regenerated.';
            } else {
                $freshKeys = rotate_merchant_api_keys_encrypted((int)$user['id'], $db);
                if ((int)$user['is_kyc_verified'] === 1) {
                    $revealedLiveSk = $freshKeys['secret_key'];
                }
                $revealedTestSk = $freshKeys['test_secret_key'];
                log_security_event('merchant_rotated_api_keys', "Merchant #{$user['id']} rotated encrypted Live & Test API keys.", 'warning', (int)$user['id']);
                $success_msg = 'API keys regenerated and encrypted in the vault! Copy your new Secret Key now and update your server — old keys are permanently revoked.';
                @sendEmail($user['email'], 'Security Alert: API Keys Regenerated', '<p>Your PayHub Live and Test API keys were just regenerated using Security PIN + 2FA verification. If you did not perform this action, change your password and contact support immediately.</p>');
                $user = getAuthUser(true);
            }
        } elseif ($action === 'update_ip_allowlist') {
            $rawIps = trim((string)($_POST['api_allowed_ips'] ?? ''));
            $cleanRules = [];
            $invalidRule = '';
            if ($rawIps !== '') {
                foreach (preg_split('/[\s,;]+/', $rawIps) ?: [] as $candidate) {
                    $candidate = trim($candidate);
                    if ($candidate === '') continue;
                    if (strpos($candidate, '/') !== false) {
                        [$netPart, $prefixPart] = explode('/', $candidate, 2);
                        if (!filter_var($netPart, FILTER_VALIDATE_IP) || !ctype_digit($prefixPart)) {
                            $invalidRule = $candidate;
                            break;
                        }
                    } elseif (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                        $invalidRule = $candidate;
                        break;
                    }
                    $cleanRules[] = $candidate;
                }
            }
            if ($invalidRule !== '') {
                $error_msg = 'Invalid IP or CIDR entry: ' . $invalidRule;
            } else {
                $finalAllowlist = implode(', ', array_values(array_unique($cleanRules)));
                $db->prepare("UPDATE users SET api_allowed_ips = ? WHERE id = ?")
                   ->execute([$finalAllowlist !== '' ? $finalAllowlist : null, (int)$user['id']]);
                log_security_event('merchant_updated_api_allowlist', "Merchant #{$user['id']} updated API IP allowlist.", 'info', (int)$user['id']);
                $success_msg = $finalAllowlist !== ''
                    ? 'Server IP allowlist updated! Only the specified server IPs can authenticate with your API keys.'
                    : 'Server IP allowlist cleared — your website can connect from any hosting server IP.';
                $user = getAuthUser(true);
            }
        }
    }
}

$maskedLiveSk = payhub_mask_key((string)($user['secret_key'] ?? ''));
$maskedTestSk = payhub_mask_key((string)($user['test_secret_key'] ?? ''));

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="max-w-4xl mx-auto">
                <div class="mb-8 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-slate-900 mb-2">Encrypted API Keys &amp; Server Security</h1>
                        <p class="text-slate-500 text-sm">Secret keys are AES-256-GCM encrypted at rest and never embedded in page HTML unless unlocked with PIN + 2FA.</p>
                    </div>
                    <?php if ($apiAvailable && !$isImpersonating && $revealedTestSk === null): ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="reveal_keys">
                            <button type="submit" class="inline-flex items-center gap-2 px-5 py-3 bg-slate-900 text-white rounded-2xl text-xs font-bold hover:bg-slate-800 transition-colors shadow-lg">
                                <i data-lucide="unlock" class="w-4 h-4"></i>
                                Unlock Secret Keys (PIN + 2FA)
                            </button>
                        </form>
                    <?php endif; ?>
                </div>

                <?php if ($success_msg): ?>
                    <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium text-sm"><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <?php if ($error_msg): ?>
                    <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium text-sm"><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>

                <?php if (!$apiAvailable): ?>
                    <div class="mb-8 p-6 bg-rose-50 border border-rose-200 rounded-3xl flex items-start gap-4">
                        <i data-lucide="shield-off" class="w-6 h-6 text-rose-600 shrink-0 mt-0.5"></i>
                        <div>
                            <h3 class="font-bold text-rose-900">API Access Disabled</h3>
                            <p class="text-sm text-rose-700 mt-1">
                                <?php echo !$globalApiEnabled
                                    ? 'Platform Merchant API access is currently turned off by the administrator.'
                                    : 'API access has been disabled for your merchant account by the administrator. Contact support for assistance.'; ?>
                            </p>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="grid lg:grid-cols-3 gap-8">
                    <div class="lg:col-span-2 space-y-6">
                        <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm space-y-8">
                            <?php if (!$apiAvailable): ?>
                                <p class="text-sm text-slate-500">Secret keys are hidden while API access is turned off.</p>
                            <?php else: ?>
                                <?php if ((int)$user['is_kyc_verified'] === 1): ?>
                                    <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                        <div class="flex justify-between items-center mb-3">
                                            <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Live Public Key</p>
                                            <span class="text-[10px] bg-emerald-100 text-emerald-700 px-2 py-0.5 rounded font-bold uppercase">Live</span>
                                        </div>
                                        <input readonly value="<?php echo htmlspecialchars((string)$user['public_key'], ENT_QUOTES, 'UTF-8'); ?>" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                    </div>

                                    <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                        <div class="flex justify-between items-center mb-3">
                                            <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Live Secret Key (AES-256 Vault)</p>
                                            <span class="text-[10px] bg-rose-100 text-rose-700 px-2 py-0.5 rounded font-bold uppercase"><?php echo $revealedLiveSk !== null ? 'Unlocked Once' : 'Vault Masked'; ?></span>
                                        </div>
                                        <input readonly value="<?php echo htmlspecialchars($revealedLiveSk ?? $maskedLiveSk, ENT_QUOTES, 'UTF-8'); ?>" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                    </div>
                                <?php else: ?>
                                    <div class="p-6 bg-amber-50 rounded-2xl border border-amber-100">
                                        <div class="flex gap-3">
                                            <i data-lucide="lock" class="text-amber-600 shrink-0"></i>
                                            <div>
                                                <p class="text-sm font-bold text-amber-900">Live API access is restricted</p>
                                                <p class="text-xs text-amber-700 mt-1">Complete your compliance review to unlock live payment collection. You can use Test Keys below for sandbox integration.</p>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>

                                <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                    <div class="flex justify-between items-center mb-3">
                                        <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Test Public Key</p>
                                        <span class="text-[10px] bg-blue-100 text-blue-700 px-2 py-0.5 rounded font-bold uppercase">Test</span>
                                    </div>
                                    <input readonly value="<?php echo htmlspecialchars((string)$user['test_public_key'], ENT_QUOTES, 'UTF-8'); ?>" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                </div>

                                <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                    <div class="flex justify-between items-center mb-3">
                                        <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Test Secret Key (AES-256 Vault)</p>
                                        <span class="text-[10px] bg-slate-200 text-slate-700 px-2 py-0.5 rounded font-bold uppercase"><?php echo $revealedTestSk !== null ? 'Unlocked Once' : 'Vault Masked'; ?></span>
                                    </div>
                                    <input readonly value="<?php echo htmlspecialchars($revealedTestSk ?? $maskedTestSk, ENT_QUOTES, 'UTF-8'); ?>" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                </div>

                                <!-- Optional Server IP Allowlist -->
                                <div class="pt-6 border-t border-slate-100 space-y-3">
                                    <div class="flex items-center justify-between">
                                        <h4 class="font-bold text-slate-900 text-sm">Optional Website Server IP Allowlist</h4>
                                        <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full <?php echo !empty($user['api_allowed_ips']) ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'; ?>">
                                            <?php echo !empty($user['api_allowed_ips']) ? 'IP Restricted' : 'All Hosting IPs Allowed'; ?>
                                        </span>
                                    </div>
                                    <p class="text-xs text-slate-500">Leave blank so your website can receive payments from any hosting/cloud server IP, or list comma-separated server IPs/CIDRs (e.g. <code>203.0.113.10, 198.51.100.0/24</code>) so stolen keys cannot be used from outside your server.</p>
                                    <form method="POST" class="flex flex-col sm:flex-row gap-3">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="update_ip_allowlist">
                                        <input type="text" name="api_allowed_ips" value="<?php echo htmlspecialchars((string)($user['api_allowed_ips'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                               placeholder="Leave blank for any server, or e.g. 203.0.113.10"
                                               class="flex-1 px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl font-mono text-xs">
                                        <button type="submit" class="px-5 py-3 bg-slate-900 text-white rounded-xl font-bold text-xs hover:bg-slate-800 transition-colors">Save Allowlist</button>
                                    </form>
                                </div>

                                <!-- Rotate & Revoke API Keys -->
                                <div class="pt-6 border-t border-slate-100">
                                    <h4 class="font-bold text-slate-900 text-sm mb-1">Rotate &amp; Revoke API Keys</h4>
                                    <p class="text-xs text-slate-400 mb-4">Confirm your account password + Security PIN &amp; 2FA to permanently revoke current keys and issue new encrypted ones.</p>
                                    <form method="POST" class="flex flex-col sm:flex-row gap-3" onsubmit="return confirm('Regenerate your API keys? Existing website integrations will need the new key immediately.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="regenerate">
                                        <input type="password" name="current_password" required autocomplete="current-password" placeholder="Current Account Password" class="flex-1 px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                                        <button type="submit" class="bg-red-50 text-red-600 px-6 py-3 rounded-xl font-bold text-sm hover:bg-red-100 transition-all border border-red-200">Regenerate Keys</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="lg:col-span-1 space-y-6">
                        <div class="bg-white p-6 rounded-[2rem] border border-slate-200 shadow-sm space-y-4">
                            <h3 class="font-bold text-slate-900 text-sm">API Capability Status</h3>
                            <div class="space-y-3 text-xs">
                                <div class="flex items-center justify-between p-3 rounded-xl bg-slate-50">
                                    <span class="font-semibold text-slate-600">Website Payment Collection</span>
                                    <span class="px-2.5 py-0.5 rounded-full font-bold <?php echo $apiAvailable ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'; ?>">
                                        <?php echo $apiAvailable ? 'ACTIVE' : 'PAUSED'; ?>
                                    </span>
                                </div>
                                <div class="flex items-center justify-between p-3 rounded-xl bg-slate-50">
                                    <span class="font-semibold text-slate-600">Payouts via API</span>
                                    <span class="px-2.5 py-0.5 rounded-full font-bold <?php echo $payoutApiAvailable ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'; ?>">
                                        <?php echo $payoutApiAvailable ? 'ENABLED' : 'DISABLED'; ?>
                                    </span>
                                </div>
                            </div>
                            <p class="text-[11px] text-slate-500 leading-relaxed">
                                Receiving customer payments on your website works automatically with your Bearer Secret Key — no interactive OTP is required from your customers.
                            </p>
                        </div>

                        <div class="bg-indigo-600 p-8 rounded-[2rem] text-white shadow-xl shadow-indigo-200">
                            <i data-lucide="book-open" size="32" class="mb-4 opacity-80"></i>
                            <h3 class="font-bold mb-2">Integration Guide</h3>
                            <p class="text-sm text-indigo-100 mb-6">Read our documentation to accept payments and verify webhooks securely.</p>
                            <a href="../docs.php" class="inline-block bg-white/20 hover:bg-white/30 px-6 py-3 rounded-xl text-sm font-bold transition-all">View Docs</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php include "../includes/merchant-quick-actions.php"; ?>
</main>
<script>
    document.addEventListener('DOMContentLoaded', () => {
        if (typeof lucide !== 'undefined') lucide.createIcons();
    });
</script>
</body>
</html>
