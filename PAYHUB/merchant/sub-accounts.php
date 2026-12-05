<?php
// php-version/merchant/sub-accounts.php
require_once '../includes/functions.php';

if (!isLoggedIn()) redirect('../login.php');
requireCompliance();

$user = getAuthUser();
$pageTitle = 'Sub-accounts - Payhub';

$db = Database::connect();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token. Please refresh and try again.";
    } elseif (!empty($_SESSION['admin_id'])) {
        $error_msg = "Sub-account modifications are disabled during admin impersonation.";
    } elseif ($_POST['action'] === 'create_subaccount' && $user['parent_id'] === null) {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $biz_name = sanitize($_POST['business_name'] ?? '');

        if ($biz_name === '' || mb_strlen($biz_name) < 2) {
            $error_msg = "Please provide a business name (at least 2 characters).";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_msg = "Please provide a valid contact email.";
        } elseif (($blockedSubDom = payhub_check_blocked_registration_domain($email)) !== null) {
            $blockedDomName = (string)($blockedSubDom['domain'] ?? payhub_normalize_domain($email));
            $error_msg = "Registration from @{$blockedDomName} is restricted by the administrator.";
            log_security_event('blocked_domain_registration_attempt', "Blocked sub-account creation on restricted domain @{$blockedDomName} ({$email})", 'warning', (int)$user['id']);
        } else {
            // No merchant-supplied password: sub-accounts are never logged into directly.
            // Generate a strong internal locked password automatically.
            $autoRaw = bin2hex(random_bytes(24)) . 'Aa1!Xy9#';
            $password = password_hash($autoRaw, PASSWORD_DEFAULT);
            $pk = generateApiKey('pk_live_');
            $sk = generateApiKey('sk_live_');
            $testPk = generateApiKey('pk_test_');
            $testSk = generateApiKey('sk_test_');
            $encSk = payhub_encrypt_secret($sk);
            $encTestSk = payhub_encrypt_secret($testSk);
            $skHash = hash('sha256', $sk);
            $tskHash = hash('sha256', $testSk);

            try {
                $stmt = $db->prepare("INSERT INTO users (email, business_name, password_hash, public_key, secret_key, secret_key_hash, test_public_key, test_secret_key, test_secret_key_hash, parent_id, role, is_test_mode, require_payout_review, api_access_enabled, payout_api_enabled) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'merchant', 1, 1, 1, 0)");
                $stmt->execute([$email, $biz_name, $password, $pk, $encSk, $skHash, $testPk, $encTestSk, $tskHash, $user['id']]);
                $success_msg = "Sub-account created successfully! Complete KYC/KYB for this business to unlock access.";
            } catch (Exception $e) {
                error_log("Sub-account creation error: " . $e->getMessage());
                $error_msg = "Sub-account creation failed (email may already exist).";
            }
        }
    } elseif ($_POST['action'] === 'switch_account') {
        $targetId = (int)$_POST['sub_id'];
        $mainId = $user['parent_id'] ?: $user['id'];

        $stmt = $db->prepare("SELECT * FROM users WHERE id = ? AND (id = ? OR parent_id = ?) AND role = 'merchant' AND COALESCE(is_suspended, 0) = 0 AND COALESCE(is_deleted, 0) = 0 LIMIT 1");
        $stmt->execute([$targetId, $mainId, $mainId]);
        $targetAcc = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($targetAcc) {
            // Compliance gate: KYC/KYB must be completed before the sub-account can be used
            if ((int)($targetAcc['is_kyc_verified'] ?? 0) !== 1) {
                establish_authenticated_session($targetAcc);
                $_SESSION['compliance_notice'] = "Complete KYC/KYB for \"" . ($targetAcc['business_name'] ?? $targetAcc['email']) . "\" to unlock this business. All sub-accounts require verification before use.";
                redirect(BASE_URL . 'merchant/compliance.php');
            }
            establish_authenticated_session($targetAcc);
            redirect('dashboard.php');
        }
    }
}

$mainId = $user['parent_id'] ?: $user['id'];
$stmt = $db->prepare("SELECT * FROM users WHERE (id = ? OR parent_id = ?) AND id != ?");
$stmt->execute([$mainId, $mainId, $user['id']]);
$otherAccounts = $stmt->fetchAll();

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden" x-data="{ showAdd: false }">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-4 mb-8">
                <div>
                    <h1 class="text-2xl sm:text-3xl font-bold text-slate-900 mb-2">Accounts & Branches</h1>
                    <p class="text-slate-500">Manage and switch between your different business units</p>
                </div>
                <?php if ($user['parent_id'] === null): ?>
                <button @click="showAdd = true" class="bg-indigo-600 text-white px-6 py-3 rounded-xl font-bold flex items-center gap-2 hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">
                    <i data-lucide="plus" class="w-5 h-5"></i> Create Sub-account
                </button>
                <?php endif; ?>
            </div>

            <?php if (isset($error_msg) && $error_msg !== ''): ?>
                <div class="mb-6 p-4 bg-red-50 text-red-700 rounded-2xl border border-red-100 font-medium flex items-center gap-3">
                    <i data-lucide="alert-triangle" class="w-5 h-5 text-red-600 shrink-0"></i>
                    <span><?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>
            <?php if (isset($success_msg) && $success_msg !== ''): ?>
                <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium flex items-center gap-3">
                    <i data-lucide="check-circle-2" class="w-5 h-5 text-emerald-600 shrink-0"></i>
                    <span><?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <?php if ($user['parent_id'] === null): ?>
                <?php
                $mainSubCount = 0;
                try { $cntStmt = $db->prepare("SELECT COUNT(*) FROM users WHERE parent_id = ? AND COALESCE(is_deleted,0)=0 AND COALESCE(is_suspended,0)=0"); $cntStmt->execute([(int)$user['id']]); $mainSubCount = (int)$cntStmt->fetchColumn(); } catch (\Throwable $e) {}
                ?>
                <?php if ($mainSubCount > 0): ?>
                    <div class="mb-6 p-4 bg-indigo-50 text-indigo-800 rounded-2xl border border-indigo-100 flex gap-3 items-start">
                        <i data-lucide="info" class="w-5 h-5 text-indigo-600 shrink-0 mt-0.5"></i>
                        <div class="text-sm leading-relaxed">
                            <p class="font-bold">Sub-accounts use your main login & unified security</p>
                            <p class="text-indigo-700/80 mt-1">Your businesses share one login: <strong><?php echo htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?></strong>. Sub-accounts cannot sign in directly — after logging in as the main account, switch to any business from the account switcher (top bar) or the cards below. Security is centrally managed on your master account: one PIN and one Authenticator/Email OTP protect all companies.</p>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="mb-6 p-4 bg-slate-50 text-slate-600 rounded-2xl border border-slate-200 flex gap-3 items-start">
                        <i data-lucide="shield" class="w-5 h-5 text-slate-400 shrink-0 mt-0.5"></i>
                        <p class="text-xs leading-relaxed">Create additional businesses here. Each sub-account will be accessible only after logging in with your main account (<strong><?php echo htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?></strong>) — sub-accounts do not have separate logins.</p>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="mb-6 p-4 bg-amber-50 text-amber-800 rounded-2xl border border-amber-200 flex gap-3 items-start">
                    <i data-lucide="arrow-right-left" class="w-5 h-5 text-amber-600 shrink-0 mt-0.5"></i>
                    <div class="text-sm leading-relaxed">
                        <p class="font-bold">You are viewing a sub-account</p>
                        <?php
                        $mainEmailForSub = '';
                        try { $mStmt = $db->prepare("SELECT email FROM users WHERE id = ? LIMIT 1"); $mStmt->execute([(int)$user['parent_id']]); $mRow = $mStmt->fetch(PDO::FETCH_ASSOC); if ($mRow) $mainEmailForSub = (string)$mRow['email']; } catch (\Throwable $e) {}
                        ?>
                        <p class="text-amber-700 mt-1">This business is protected under your primary master account<?php echo $mainEmailForSub !== '' ? ' (<strong>' . htmlspecialchars($mainEmailForSub, ENT_QUOTES, 'UTF-8') . '</strong>)' : ''; ?> — one PIN &amp; one Authenticator/Email OTP for all companies. Verification codes are delivered to your master email. Next time, log in with your main account and switch here.</p>
                    </div>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                <?php foreach ($otherAccounts as $acc): ?>
                    <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm hover:border-indigo-600 transition-all group">
                        <div class="flex justify-between items-start mb-6">
                            <div class="w-12 h-12 bg-slate-50 rounded-2xl flex items-center justify-center text-slate-400 group-hover:bg-indigo-50 group-hover:text-indigo-600 transition-all">
                                <i data-lucide="building" class="w-6 h-6"></i>
                            </div>
                            <div class="flex flex-col items-end gap-2">
                                <?php if ($acc['parent_id'] === null): ?>
                                    <span class="px-2 py-0.5 bg-slate-100 text-slate-600 rounded-lg text-[10px] font-bold uppercase tracking-wider">Main Account</span>
                                <?php endif; ?>
                                <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase tracking-wider <?php echo $acc['is_kyc_verified'] == 1 ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'; ?>">
                                    <?php echo $acc['is_kyc_verified'] == 1 ? 'Verified' : 'Unverified'; ?>
                                </span>
                            </div>
                        </div>
                        <h3 class="font-bold text-xl text-slate-900 mb-1"><?php echo $acc['business_name']; ?></h3>
                        <p class="text-sm text-slate-400 mb-8"><?php echo $acc['email']; ?></p>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                            <input type="hidden" name="action" value="switch_account">
                            <input type="hidden" name="sub_id" value="<?php echo $acc['id']; ?>">
                            <button type="submit" class="w-full py-3 font-bold rounded-xl transition-all text-sm <?php echo (int)($acc['is_kyc_verified'] ?? 0) !== 1 ? 'bg-amber-500 text-white hover:bg-amber-600' : 'bg-slate-50 text-slate-600 hover:bg-indigo-600 hover:text-white'; ?>"><?php echo (int)($acc['is_kyc_verified'] ?? 0) !== 1 ? 'Complete KYC/KYB →' : 'Switch to Account'; ?></button>
                        </form>
                        <p class="text-[11px] text-center mt-3 <?php echo (int)($acc['is_kyc_verified'] ?? 0) !== 1 ? 'text-amber-600 font-semibold' : 'text-slate-400'; ?>"><?php echo (int)($acc['is_kyc_verified'] ?? 0) !== 1 ? 'Verification required — you\'ll be redirected to KYC.' : 'Protected by master PIN & 2FA — access via main login.'; ?></p>
                    </div>
                <?php endforeach; ?>
                <?php if (empty($otherAccounts) && $user['parent_id'] !== null): ?>
                    <!-- Should not happen if data is consistent, but for safety -->
                <?php elseif (empty($otherAccounts)): ?>
                    <div class="md:col-span-2 lg:col-span-3 text-center py-20 bg-white rounded-[2rem] border border-dashed border-slate-300">
                        <i data-lucide="layers" class="w-12 h-12 text-slate-200 mx-auto mb-4"></i>
                        <p class="text-slate-500 font-medium">You haven't created any sub-accounts yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Add Modal -->
        <div x-show="showAdd" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4">
            <div class="bg-white rounded-[2rem] w-full max-w-md overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">New Sub-account</h3>
                    <button @click="showAdd = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="action" value="create_subaccount">
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Business / Company Name</label>
                            <input type="text" name="business_name" required placeholder="e.g. MainStreet Retail Ltd" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Contact Email</label>
                            <input type="email" name="email" required placeholder="business@example.com" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20">
                        </div>
                        <div class="p-3.5 bg-indigo-50 border border-indigo-100 rounded-xl flex gap-3 items-start text-indigo-900">
                            <i data-lucide="lock" class="w-4 h-4 text-indigo-500 shrink-0 mt-0.5"></i>
                            <p class="text-[11px] leading-relaxed font-medium text-indigo-800/90">No password needed — this business is accessed only via your main login (<strong><?php echo htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?></strong>) and is protected by your master PIN & 2FA. An internal secure lock is generated automatically.</p>
                        </div>
                        <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100 flex items-center justify-center gap-2"><i data-lucide="plus" class="w-5 h-5"></i> Create Company Account</button>
                    </form>
                    <p class="text-[11px] text-slate-400 text-center mt-4 leading-relaxed">After creation you'll complete KYC/KYB for this company before it can receive payouts or go live.</p>
                </div>
            </div>
        </div>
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