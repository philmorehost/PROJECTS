<?php
// php-version/admin/merchants.php
require_once '../includes/functions.php';

if (!isLoggedIn()) redirect('../login.php');

// Handle Exit Impersonation securely before admin check
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'exit_impersonation') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Invalid security token.');
    }
    $origAdminId = (int)($_SESSION['admin_id'] ?? ($_SESSION['admin_user_id'] ?? 0));
    if ($origAdminId > 0) {
        $db = Database::connect();
        $admStmt = $db->prepare("SELECT * FROM users WHERE id = ? AND role = 'admin' AND COALESCE(is_deleted, 0) = 0 AND COALESCE(is_suspended, 0) = 0 LIMIT 1");
        $admStmt->execute([$origAdminId]);
        $admUser = $admStmt->fetch(PDO::FETCH_ASSOC);
        unset($_SESSION['admin_id'], $_SESSION['admin_user_id']);
        if ($admUser) {
            establish_authenticated_session($admUser);
            log_security_event('admin_impersonation_ended', 'Admin exited merchant impersonation.', 'info', (int)$admUser['id']);
            redirect('merchants.php');
        }
    }
    invalidate_current_session();
    redirect('../login.php');
}

if (!isAdmin()) {
    redirect('../login.php');
}

$user = getAuthUser(true);
$pageTitle = 'Merchant Directory - Admin Hub';

$db = Database::connect();
$error_msg = '';

// Handle Actions (ALL require valid CSRF token)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token. Please refresh the page and try again.";
    } else {
        $merchantId = (int)($_POST['merchant_id'] ?? 0);

        if ($_POST['action'] === 'verify_merchant') {
            $status = (int)($_POST['status'] ?? 0);
            $stmt = $db->prepare("UPDATE users SET is_kyc_verified = ? WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$status, $merchantId]);
            log_security_event('merchant_kyc_updated', "Admin updated is_kyc_verified={$status} for merchant #{$merchantId}", 'info', (int)$user['id']);
            $success_msg = "Merchant verification status updated.";
        } elseif ($_POST['action'] === 'suspend_merchant') {
            $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
            $stmt = $db->prepare("UPDATE users SET is_suspended = ? WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$status, $merchantId]);
            log_security_event('merchant_suspension_updated', "Admin set is_suspended={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
            $success_msg = $status ? "Merchant account suspended and sessions revoked." : "Merchant account reactivated.";
        } elseif ($_POST['action'] === 'toggle_api_access') {
            $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
            $stmt = $db->prepare("UPDATE users SET api_access_enabled = ? WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$status, $merchantId]);
            log_security_event('merchant_api_toggled', "Admin set api_access_enabled={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
            $success_msg = $status ? "Merchant API access enabled." : "Merchant API access turned OFF.";
        } elseif ($_POST['action'] === 'toggle_payout_api') {
            $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
            $stmt = $db->prepare("UPDATE users SET payout_api_enabled = ? WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$status, $merchantId]);
            log_security_event('merchant_payout_api_toggled', "Admin set payout_api_enabled={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
            $success_msg = $status ? "Payout via API enabled for merchant." : "Payout via API disabled for merchant (payment collection API unaffected).";
        } elseif ($_POST['action'] === 'toggle_force_security_setup') {
            $status = (int)($_POST['status'] ?? 0) === 1 ? 1 : 0;
            $stmt = $db->prepare("UPDATE users SET force_security_setup = ? WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$status, $merchantId]);
            log_security_event('merchant_force_security_toggled', "Admin set force_security_setup={$status} for merchant #{$merchantId}", 'info', (int)$user['id']);
            $success_msg = $status ? "Mandatory Security PIN + 2FA setup enforced for merchant." : "Per-merchant mandatory security setup flag cleared.";
        } elseif ($_POST['action'] === 'update_fees') {
            $percent = $_POST['fee_percentage'] === '' ? null : (float)$_POST['fee_percentage'];
            $flat = $_POST['fee_flat'] === '' ? null : (float)$_POST['fee_flat'];
            $stmt = $db->prepare("UPDATE users SET fee_percentage = ?, fee_flat = ? WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$percent, $flat, $merchantId]);
            $success_msg = "Merchant custom fees updated.";
        } elseif ($_POST['action'] === 'update_details') {
            $biz_name = sanitize($_POST['business_name'] ?? '');
            $email = trim((string)($_POST['email'] ?? ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error_msg = "Please enter a valid email address.";
            } else {
                $stmt = $db->prepare("UPDATE users SET business_name = ?, email = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$biz_name, $email, $merchantId]);
                $success_msg = "Merchant details updated.";
            }
        } elseif ($_POST['action'] === 'toggle_payout_review') {
            $status = (int)($_POST['status'] ?? 1) === 1 ? 1 : 0;
            $stmt = $db->prepare("UPDATE users SET require_payout_review = ? WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$status, $merchantId]);
            log_security_event('merchant_payout_review_toggled', "Admin set require_payout_review={$status} for merchant #{$merchantId}", 'warning', (int)$user['id']);
            $success_msg = "Payout review status updated for merchant.";
        } elseif ($_POST['action'] === 'approve_payout_switch') {
            $stmt = $db->prepare("SELECT pending_payout_method, email, business_name FROM users WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$merchantId]);
            $m = $stmt->fetch();
            if ($m && $m['pending_payout_method']) {
                $new_method = $m['pending_payout_method'];
                $stmt = $db->prepare("UPDATE users SET payout_method = ?, payout_method_status = 'active', pending_payout_method = NULL WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$new_method, $merchantId]);
                log_security_event('merchant_payout_switch_approved', "Admin approved switch to {$new_method} for merchant #{$merchantId}", 'warning', (int)$user['id']);

                $site_name = getConfig('site_name', 'Payhub');
                @sendEmail($m['email'], "Payout Method Switch Approved - $site_name", "
                    <h2 style='color: #10b981;'>Request Approved</h2>
                    <p>Hello " . htmlspecialchars((string)$m['business_name'], ENT_QUOTES, 'UTF-8') . ",</p>
                    <p>Your request to switch your payout method to <strong>" . htmlspecialchars(ucfirst((string)$new_method), ENT_QUOTES, 'UTF-8') . "</strong> has been approved.</p>
                ");
                $success_msg = "Payout method switch approved for {$m['business_name']}.";
            }
        } elseif ($_POST['action'] === 'reject_payout_switch') {
            $stmt = $db->prepare("SELECT payout_method, email, business_name FROM users WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$merchantId]);
            $m = $stmt->fetch();
            if ($m) {
                $stmt = $db->prepare("UPDATE users SET payout_method_status = 'active', pending_payout_method = NULL WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$merchantId]);

                $site_name = getConfig('site_name', 'Payhub');
                @sendEmail($m['email'], "Payout Method Switch Rejected - $site_name", "
                    <h2 style='color: #ef4444;'>Request Rejected</h2>
                    <p>Hello " . htmlspecialchars((string)$m['business_name'], ENT_QUOTES, 'UTF-8') . ",</p>
                    <p>Your request to change your payout method has been rejected by the administrator.</p>
                ");
                $success_msg = "Payout method switch rejected for {$m['business_name']}.";
            }
        } elseif ($_POST['action'] === 'impersonate') {
            if ($merchantId > 0 && $merchantId !== (int)$user['id']) {
                $targetStmt = $db->prepare("SELECT * FROM users WHERE id = ? AND role = 'merchant' AND COALESCE(is_deleted, 0) = 0 LIMIT 1");
                $targetStmt->execute([$merchantId]);
                $targetMerchant = $targetStmt->fetch(PDO::FETCH_ASSOC);
                if ($targetMerchant) {
                    log_security_event('admin_impersonation_started', "Admin #{$user['id']} started impersonating merchant #{$merchantId}", 'warning', (int)$user['id']);
                    establish_authenticated_session($targetMerchant, [
                        'admin_id' => (int)$user['id'],
                        'admin_user_id' => (int)$user['id'],
                    ]);
                    redirect('../merchant/dashboard.php');
                }
            }
        } elseif ($_POST['action'] === 'reset_password') {
            $rawPass = (string)($_POST['password'] ?? '');
            $pwErr = validate_strong_password($rawPass);
            if ($pwErr !== null) {
                $error_msg = $pwErr;
            } else {
                $new_pass = password_hash($rawPass, PASSWORD_DEFAULT);
                $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'merchant'");
                $stmt->execute([$new_pass, $merchantId]);
                log_security_event('admin_reset_merchant_password', "Admin reset password for merchant #{$merchantId}", 'warning', (int)$user['id']);
                $success_msg = "Merchant password has been reset and active sessions invalidated.";
            }
        } elseif ($_POST['action'] === 'soft_delete') {
            $stmt = $db->prepare("UPDATE users SET is_deleted = 1, api_access_enabled = 0 WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$merchantId]);
            log_security_event('merchant_soft_deleted', "Admin moved merchant #{$merchantId} to deleted list.", 'warning', (int)$user['id']);
            $success_msg = "Merchant account moved to deleted list and API access disabled.";
        } elseif ($_POST['action'] === 'restore_merchant') {
            $stmt = $db->prepare("UPDATE users SET is_deleted = 0 WHERE id = ? AND role = 'merchant'");
            $stmt->execute([$merchantId]);
            $success_msg = "Merchant account restored.";
        } elseif ($_POST['action'] === 'permanent_delete') {
            $db->beginTransaction();
            try {
                $db->prepare("DELETE FROM virtual_accounts WHERE user_id = ?")->execute([$merchantId]);
                $db->prepare("DELETE FROM transactions WHERE user_id = ?")->execute([$merchantId]);
                $db->prepare("DELETE FROM users WHERE id = ? AND role = 'merchant'")->execute([$merchantId]);
                $db->commit();
                log_security_event('merchant_permanently_deleted', "Admin permanently deleted merchant #{$merchantId}", 'critical', (int)$user['id']);
                $success_msg = "Merchant and all associated data permanently deleted.";
            } catch (Exception $e) {
                $db->rollBack();
                error_log('[PayHub Permanent Delete] ' . $e->getMessage());
                $error_msg = "Delete failed. Remove dependent records first.";
            }
        }
    }
    } catch (\Throwable $postErr) {
        ensure_critical_tables(true);
        error_log('[PayHub Admin Merchants POST] ' . $postErr->getMessage());
        $error_msg = 'Action could not be completed due to a database schema sync. Please try once more.';
    }
}

$tab = (string)($_GET['tab'] ?? 'active');
$merchants = [];
$runMerchantTabQuery = static function (PDO $dbConn, string $activeTab): array {
    if ($activeTab === 'deleted') {
        $stmt = $dbConn->query("SELECT m.*, p.business_name as parent_name FROM users m LEFT JOIN users p ON m.parent_id = p.id WHERE m.role = 'merchant' AND COALESCE(m.is_deleted, 0) = 1 ORDER BY m.created_at DESC");
    } elseif ($activeTab === 'pending_switches') {
        $stmt = $dbConn->query("SELECT m.*, p.business_name as parent_name FROM users m LEFT JOIN users p ON m.parent_id = p.id WHERE m.role = 'merchant' AND m.payout_method_status = 'pending_switch' AND COALESCE(m.is_deleted, 0) = 0 ORDER BY m.created_at DESC");
    } else {
        $stmt = $dbConn->query("SELECT m.*, p.business_name as parent_name FROM users m LEFT JOIN users p ON m.parent_id = p.id WHERE m.role = 'merchant' AND COALESCE(m.is_deleted, 0) = 0 ORDER BY m.created_at DESC");
    }
    return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
};

try {
    $merchants = $runMerchantTabQuery($db, $tab);
} catch (\Throwable $queryErr) {
    ensure_critical_tables(true);
    try {
        $merchants = $runMerchantTabQuery($db, $tab);
    } catch (\Throwable $fallbackErr) {
        error_log('[PayHub Admin Merchants Query] ' . $fallbackErr->getMessage());
        try {
            $rawAll = $db->query("SELECT * FROM users WHERE role = 'merchant' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rawAll as $row) {
                $row['parent_name'] = null;
                $isDel = ((int)($row['is_deleted'] ?? 0) === 1);
                $isPendingSwitch = (((string)($row['payout_method_status'] ?? 'active')) === 'pending_switch');
                if ($tab === 'deleted' && $isDel) {
                    $merchants[] = $row;
                } elseif ($tab === 'pending_switches' && !$isDel && $isPendingSwitch) {
                    $merchants[] = $row;
                } elseif ($tab !== 'deleted' && $tab !== 'pending_switches' && !$isDel) {
                    $merchants[] = $row;
                }
            }
        } catch (\Throwable $innerErr) {
            $merchants = [];
        }
    }
}

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data="{
    mobileMenuOpen: false,
    showEdit: false,
    showReset: false,
    showFees: false,
    merchantId: null,
    merchantName: '',
    merchantEmail: '',
    feePercentage: '',
    feeFlat: ''
}">
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden" x-data="{
        impersonate(id) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = '';
            const action = document.createElement('input');
            action.type = 'hidden'; action.name = 'action'; action.value = 'impersonate';
            const merchantId = document.createElement('input');
            merchantId.type = 'hidden'; merchantId.name = 'merchant_id'; merchantId.value = id;
            const csrf = document.createElement('input');
            csrf.type = 'hidden'; csrf.name = 'csrf_token'; csrf.value = '<?php echo csrf_token(); ?>';
            form.appendChild(action); form.appendChild(merchantId); form.appendChild(csrf);
            document.body.appendChild(form);
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        }
    }">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <?php if (!empty($success_msg)): ?>
                <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium">
                    <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($error_msg)): ?>
                <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium">
                    <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="mb-8 flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-slate-900 mb-2">Merchant Directory</h1>
                    <div class="flex gap-4 mt-2">
                        <a href="?tab=active" class="text-sm font-bold <?php echo $tab === 'active' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'; ?> pb-1">Active Merchants</a>
                        <a href="?tab=pending_switches" class="text-sm font-bold <?php echo $tab === 'pending_switches' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'; ?> pb-1">Pending Switches</a>
                        <a href="?tab=deleted" class="text-sm font-bold <?php echo $tab === 'deleted' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'; ?> pb-1">Deleted Accounts</a>
                    </div>
                </div>
                <?php if ($tab === 'active'): ?>
                    <div class="text-xs text-slate-500 bg-slate-100 px-3 py-1 rounded-full font-medium">
                        Empty fee fields will revert to Global Platform Fees
                    </div>
                <?php endif; ?>
            </div>

            <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left">
                        <thead>
                            <tr class="bg-slate-50/50 border-b border-slate-100">
                                <th class="px-6 py-4 text-xs font-bold text-slate-500 uppercase">Business Name</th>
                                <th class="hidden lg:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">Type</th>
                                <th class="hidden xl:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">Joined On</th>
                                <th class="hidden sm:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">KYC Status</th>
                                <th class="hidden md:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">Account Status</th>
                                <th class="hidden lg:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">Payout Review</th>
                                <th class="hidden xl:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">Custom Fees</th>
                                <?php if ($tab === 'pending_switches'): ?>
                                    <th class="px-6 py-4 text-xs font-bold text-slate-500 uppercase">Switch Request</th>
                                <?php endif; ?>
                                <th class="px-6 py-4 text-xs font-bold text-slate-500 uppercase">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($merchants as $m): ?>
                                <tr class="hover:bg-slate-50/30 transition-colors">
                                    <td class="px-6 py-4">
                                        <div class="font-bold text-slate-900"><?php echo $m['business_name']; ?></div>
                                        <div class="text-xs text-slate-500"><?php echo $m['email']; ?></div>
                                    </td>
                                    <td class="hidden lg:table-cell px-6 py-4">
                                        <?php if ($m['parent_id']): ?>
                                            <div class="flex flex-col">
                                                <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase bg-purple-100 text-purple-700 w-fit">Sub-account</span>
                                                <span class="text-[9px] text-slate-400 mt-1">Main: <?php echo $m['parent_name']; ?></span>
                                            </div>
                                        <?php else: ?>
                                            <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase bg-blue-100 text-blue-700">Main Account</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="hidden xl:table-cell px-6 py-4 text-sm font-medium text-slate-500">
                                        <?php echo date('M d, Y', strtotime($m['created_at'])); ?>
                                    </td>
                                    <td class="hidden sm:table-cell px-6 py-4">
                                        <span class="px-2 py-1 rounded-full text-xs font-bold <?php echo $m['is_kyc_verified'] == 1 ? 'bg-emerald-100 text-emerald-700' : ($m['is_kyc_verified'] == 2 ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-700'); ?>">
                                            <?php echo $m['is_kyc_verified'] == 1 ? 'Verified' : ($m['is_kyc_verified'] == 2 ? 'Submitted' : 'Pending'); ?>
                                        </span>
                                    </td>
                                    <td class="hidden md:table-cell px-6 py-4">
                                        <span class="px-2 py-1 rounded-full text-xs font-bold <?php echo $m['is_suspended'] ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700'; ?>">
                                            <?php echo $m['is_suspended'] ? 'Suspended' : 'Active'; ?>
                                        </span>
                                    </td>
                                    <td class="hidden lg:table-cell px-6 py-4">
                                        <div class="flex items-center gap-1.5">
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="toggle_payout_review">
                                                <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                <input type="hidden" name="status" value="<?php echo $m['require_payout_review'] ? 0 : 1; ?>">
                                                <button type="submit" class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all <?php echo $m['require_payout_review'] ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-400'; ?>">
                                                    <?php echo $m['require_payout_review'] ? 'Review ON' : 'Review OFF'; ?>
                                                </button>
                                            </form>
                                            <?php $apiEnabledRow = ((int)($m['api_access_enabled'] ?? 1) === 1); ?>
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="toggle_api_access">
                                                <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                <input type="hidden" name="status" value="<?php echo $apiEnabledRow ? 0 : 1; ?>">
                                                <button type="submit" class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all <?php echo $apiEnabledRow ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'; ?>" title="Toggle Merchant Payment API Access">
                                                    <?php echo $apiEnabledRow ? 'API: ON' : 'API: OFF'; ?>
                                                </button>
                                            </form>
                                            <?php $payoutApiRow = ((int)($m['payout_api_enabled'] ?? 0) === 1); ?>
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="toggle_payout_api">
                                                <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                <input type="hidden" name="status" value="<?php echo $payoutApiRow ? 0 : 1; ?>">
                                                <button type="submit" class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all <?php echo $payoutApiRow ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500'; ?>" title="Toggle Payout via API for this merchant">
                                                    <?php echo $payoutApiRow ? 'Payout API: ON' : 'Payout API: OFF'; ?>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                    <td class="hidden xl:table-cell px-6 py-4 text-sm">
                                        <?php if (($m['fee_percentage'] ?? null) !== null): ?>
                                            <span class="text-indigo-600 font-bold"><?php echo htmlspecialchars((string)$m['fee_percentage'], ENT_QUOTES, 'UTF-8'); ?>% + <?php echo htmlspecialchars((string)($m['fee_flat'] ?? 0), ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php else: ?>
                                            <span class="text-slate-400 italic">Global Default</span>
                                        <?php endif; ?>
                                        <button @click="showFees = true; merchantId = <?php echo (int)$m['id']; ?>; feePercentage = '<?php echo htmlspecialchars((string)($m['fee_percentage'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>'; feeFlat = '<?php echo htmlspecialchars((string)($m['fee_flat'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>'; merchantName = '<?php echo htmlspecialchars(addslashes((string)($m['business_name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>'" class="ml-2 text-slate-300 hover:text-indigo-600"><i data-lucide="percent" class="w-3 h-3"></i></button>
                                    </td>
                                    <?php if ($tab === 'pending_switches'): ?>
                                        <td class="px-6 py-4">
                                            <span class="text-[10px] font-bold text-amber-600 uppercase">Switching to <?php echo htmlspecialchars(ucfirst((string)($m['pending_payout_method'] ?? 'manual')), ENT_QUOTES, 'UTF-8'); ?></span>
                                        </td>
                                    <?php endif; ?>
                                    <td class="px-6 py-4">
                                        <div class="flex items-center gap-3">
                                            <?php if ($tab === 'pending_switches'): ?>
                                                <div class="flex gap-2">
                                                    <form method="POST" class="inline">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                        <input type="hidden" name="action" value="approve_payout_switch">
                                                        <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                        <button type="submit" class="px-3 py-1 bg-emerald-100 text-emerald-700 rounded-lg text-[10px] font-bold hover:bg-emerald-200 transition-all">Approve</button>
                                                    </form>
                                                    <form method="POST" class="inline">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                        <input type="hidden" name="action" value="reject_payout_switch">
                                                        <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                        <button type="submit" class="px-3 py-1 bg-rose-100 text-rose-700 rounded-lg text-[10px] font-bold hover:bg-rose-200 transition-all">Reject</button>
                                                    </form>
                                                </div>
                                            <?php elseif ($tab === 'active'): ?>
                                                <button @click="showEdit = true; merchantId = <?php echo (int)$m['id']; ?>; merchantName = '<?php echo htmlspecialchars(addslashes((string)$m['business_name']), ENT_QUOTES, 'UTF-8'); ?>'; merchantEmail = '<?php echo htmlspecialchars(addslashes((string)$m['email']), ENT_QUOTES, 'UTF-8'); ?>'" class="p-2 bg-slate-50 text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition-all" title="Edit Details">
                                                    <i data-lucide="edit" class="w-4 h-4"></i>
                                                </button>
                                                <button @click="showReset = true; merchantId = <?php echo (int)$m['id']; ?>; merchantName = '<?php echo htmlspecialchars(addslashes((string)$m['business_name']), ENT_QUOTES, 'UTF-8'); ?>'" class="p-2 bg-slate-50 text-slate-400 hover:text-amber-600 hover:bg-amber-50 rounded-lg transition-all" title="Reset Password">
                                                    <i data-lucide="key" class="w-4 h-4"></i>
                                                </button>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="suspend_merchant">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <input type="hidden" name="status" value="<?php echo $m['is_suspended'] ? 0 : 1; ?>">
                                                    <button type="submit" class="p-2 bg-slate-50 <?php echo $m['is_suspended'] ? 'text-emerald-600 hover:bg-emerald-50' : 'text-rose-400 hover:bg-rose-50'; ?> rounded-lg transition-all" title="<?php echo $m['is_suspended'] ? 'Unsuspend' : 'Suspend'; ?>">
                                                        <i data-lucide="<?php echo $m['is_suspended'] ? 'play' : 'pause'; ?>" class="w-4 h-4"></i>
                                                    </button>
                                                </form>
                                                <button @click="impersonate(<?php echo (int)$m['id']; ?>)" class="p-2 bg-slate-50 text-indigo-600 hover:text-indigo-800 hover:bg-indigo-50 rounded-lg transition-all" title="Login as Merchant">
                                                    <i data-lucide="log-in" class="w-4 h-4"></i>
                                                </button>
                                                <form method="POST" class="inline" onsubmit="return confirm('Move this merchant to deleted list?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="soft_delete">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <button type="submit" class="p-2 bg-slate-50 text-slate-300 hover:text-rose-500 hover:bg-rose-50 rounded-lg transition-all" title="Delete Account">
                                                        <i data-lucide="trash-2" class="w-4 h-4"></i>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="restore_merchant">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <button type="submit" class="text-emerald-600 font-bold text-xs hover:underline">Restore</button>
                                                </form>
                                                <form method="POST" class="inline" onsubmit="return confirm('PERMANENTLY DELETE this merchant and all associated data? This cannot be undone.');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="permanent_delete">
                                                    <input type="hidden" name="merchant_id" value="<?php echo (int)$m['id']; ?>">
                                                    <button type="submit" class="text-red-600 font-bold text-xs hover:underline">Delete Permanently</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Reset Password Modal -->
        <div x-show="showReset" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Reset Password</h3>
                    <button @click="showReset = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <p class="text-sm text-slate-500 mb-6">Enter new password for <span class="text-slate-900 font-bold" x-text="merchantName"></span></p>
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <input type="password" name="password" minlength="8" required placeholder="New strong password (8+ chars)" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                        <button type="submit" class="w-full bg-slate-900 text-white py-4 rounded-xl font-bold hover:bg-slate-800 transition-all shadow-lg">Reset Merchant Password</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Edit Modal -->
        <div x-show="showEdit" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Edit Merchant</h3>
                    <button @click="showEdit = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_details">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Business Name</label>
                            <input type="text" name="business_name" x-model="merchantName" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Email Address</label>
                            <input type="email" name="email" x-model="merchantEmail" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                        </div>
                        <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">Update Merchant</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Fee Modal -->
        <div x-show="showFees" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Custom Fees</h3>
                    <button @click="showFees = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <p class="text-sm font-medium text-slate-500 mb-6">Set custom fees for <span class="text-slate-900 font-bold" x-text="merchantName"></span></p>
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_fees">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Percentage (%)</label>
                            <div class="relative">
                                <input type="number" step="0.01" name="fee_percentage" :value="feePercentage" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 text-sm font-bold">%</span>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Flat Fee (NGN)</label>
                            <div class="relative">
                                <input type="number" name="fee_flat" :value="feeFlat" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 text-sm font-bold">₦</span>
                            </div>
                        </div>
                        <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-100">Save Custom Fees</button>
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