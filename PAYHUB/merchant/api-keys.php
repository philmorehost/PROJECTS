<?php
// php-version/merchant/api-keys.php
require_once '../includes/functions.php';

if (!isLoggedIn()) redirect('../login.php');
requireCompliance();

$user = getAuthUser(true);
$pageTitle = 'API Keys - Payhub';
$db = Database::connect();

$globalApiEnabled = (getConfig('merchant_api_enabled', '1') === '1');
$merchantApiEnabled = ((int)($user['api_access_enabled'] ?? 1) === 1);
$apiAvailable = ($globalApiEnabled && $merchantApiEnabled);

$error_msg = '';
$success_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'regenerate') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = 'Invalid security token. Reload and try again.';
    } elseif (!$apiAvailable) {
        $error_msg = 'API access is currently disabled by platform administration.';
    } elseif (!empty($_SESSION['admin_id']) && (int)$_SESSION['admin_id'] !== (int)$user['id']) {
        $error_msg = 'API keys cannot be regenerated from an impersonation session.';
    } elseif (!password_verify((string)($_POST['current_password'] ?? ''), (string)$user['password_hash'])) {
        security_rate_limit_record('merchant_key_rotate_fail', (string)$user['email']);
        $error_msg = 'Incorrect current password. API keys were not regenerated.';
    } else {
        $pk = generateApiKey('pk_live_');
        $sk = generateApiKey('sk_live_');
        $tpk = generateApiKey('pk_test_');
        $tsk = generateApiKey('sk_test_');
        $stmt = $db->prepare("UPDATE users SET public_key = ?, secret_key = ?, test_public_key = ?, test_secret_key = ?, api_key_rotated_at = NOW() WHERE id = ?");
        $stmt->execute([$pk, $sk, $tpk, $tsk, $user['id']]);
        log_security_event('merchant_rotated_api_keys', "Merchant #{$user['id']} rotated Live & Test API keys.", 'warning', (int)$user['id']);
        $success_msg = "API keys regenerated! Update your application immediately — previous keys are now permanently revoked.";
        @sendEmail($user['email'], 'Security Alert: API Keys Regenerated', '<p>Your PayHub Live and Test API keys were just regenerated. If you did not perform this action, change your password and contact support immediately.</p>');
        $user = getAuthUser(true);
    }
}

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data="{ showLiveSk: false, showTestSk: false }">
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="max-w-4xl mx-auto">
                <div class="mb-8">
                    <h1 class="text-2xl sm:text-3xl font-bold text-slate-900 mb-2">API Keys &amp; Webhooks</h1>
                    <p class="text-slate-500">Access your Public and Secret keys to integrate Payhub into your applications</p>
                </div>

                <?php if ($success_msg): ?>
                    <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium"><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <?php if ($error_msg): ?>
                    <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium"><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></div>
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
                        <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                            <?php if (!$apiAvailable): ?>
                                <p class="text-sm text-slate-500">Secret keys are hidden while API access is turned off.</p>
                            <?php else: ?>
                                <div class="space-y-8">
                                    <?php if ((int)$user['is_kyc_verified'] === 1): ?>
                                        <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                            <div class="flex justify-between items-center mb-4">
                                                <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Live Public Key</p>
                                                <span class="text-[10px] bg-emerald-100 text-emerald-700 px-2 py-0.5 rounded font-bold uppercase">Live</span>
                                            </div>
                                            <div class="flex gap-2">
                                                <input readonly value="<?php echo htmlspecialchars((string)$user['public_key'], ENT_QUOTES, 'UTF-8'); ?>" class="flex-1 px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                            </div>
                                        </div>

                                        <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                            <div class="flex justify-between items-center mb-4">
                                                <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Live Secret Key</p>
                                                <span class="text-[10px] bg-red-100 text-red-700 px-2 py-0.5 rounded font-bold uppercase">Confidential</span>
                                            </div>
                                            <div class="flex gap-2">
                                                <input :type="showLiveSk ? 'text' : 'password'" readonly value="<?php echo htmlspecialchars((string)$user['secret_key'], ENT_QUOTES, 'UTF-8'); ?>" class="flex-1 px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                                <button type="button" @click="showLiveSk = !showLiveSk" class="px-4 py-3 bg-white border border-slate-200 rounded-xl text-xs font-bold hover:bg-slate-50" x-text="showLiveSk ? 'Hide' : 'Show'"></button>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <div class="p-6 bg-amber-50 rounded-2xl border border-amber-100 mb-8">
                                            <div class="flex gap-3">
                                                <i data-lucide="lock" class="text-amber-600"></i>
                                                <div>
                                                    <p class="text-sm font-bold text-amber-900">Live API access is restricted</p>
                                                    <p class="text-xs text-amber-700 mt-1">Complete your compliance review to unlock live payments. You can use Test Keys for integration testing.</p>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                        <div class="flex justify-between items-center mb-4">
                                            <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Test Public Key</p>
                                            <span class="text-[10px] bg-blue-100 text-blue-700 px-2 py-0.5 rounded font-bold uppercase">Test</span>
                                        </div>
                                        <div class="flex gap-2">
                                            <input readonly value="<?php echo htmlspecialchars((string)$user['test_public_key'], ENT_QUOTES, 'UTF-8'); ?>" class="flex-1 px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                        </div>
                                    </div>

                                    <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100">
                                        <div class="flex justify-between items-center mb-4">
                                            <p class="text-xs font-bold text-slate-400 uppercase tracking-widest">Test Secret Key</p>
                                            <span class="text-[10px] bg-slate-200 text-slate-700 px-2 py-0.5 rounded font-bold uppercase">Test</span>
                                        </div>
                                        <div class="flex gap-2">
                                            <input :type="showTestSk ? 'text' : 'password'" readonly value="<?php echo htmlspecialchars((string)$user['test_secret_key'], ENT_QUOTES, 'UTF-8'); ?>" class="flex-1 px-4 py-3 bg-white border border-slate-200 rounded-xl font-mono text-sm focus:outline-none">
                                            <button type="button" @click="showTestSk = !showTestSk" class="px-4 py-3 bg-white border border-slate-200 rounded-xl text-xs font-bold hover:bg-slate-50" x-text="showTestSk ? 'Hide' : 'Show'"></button>
                                        </div>
                                    </div>

                                    <div class="pt-6 border-t border-slate-100">
                                        <h4 class="font-bold text-slate-900 text-sm mb-1">Rotate &amp; Revoke API Keys</h4>
                                        <p class="text-xs text-slate-400 mb-4">Confirm your account password to permanently revoke current keys and issue new ones.</p>
                                        <form method="POST" class="flex flex-col sm:flex-row gap-3" onsubmit="return confirm('Are you sure you want to regenerate your keys? Existing integrations will stop working until updated.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="regenerate">
                                            <input type="password" name="current_password" required autocomplete="current-password" placeholder="Current Account Password" class="flex-1 px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                                            <button type="submit" class="bg-red-50 text-red-600 px-6 py-3 rounded-xl font-bold text-sm hover:bg-red-100 transition-all border border-red-200">Regenerate Keys</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="lg:col-span-1 space-y-6">
                        <div class="bg-indigo-600 p-8 rounded-[2rem] text-white shadow-xl shadow-indigo-200">
                            <i data-lucide="book-open" size="32" class="mb-4 opacity-80"></i>
                            <h3 class="font-bold mb-2">Integration Guide</h3>
                            <p class="text-sm text-indigo-100 mb-6">Read our documentation to learn how to accept payments using these keys.</p>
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
