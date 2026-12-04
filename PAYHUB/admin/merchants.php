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

$initialTab = (string)($_GET['tab'] ?? 'active');
if (!in_array($initialTab, ['active', 'pending_switches', 'deleted'], true)) {
    $initialTab = 'active';
}
$initialSearch = trim((string)($_GET['q'] ?? ''));

$rawMerchants = [];
$fetchAllMerchants = static function (PDO $dbConn): array {
    $stmt = $dbConn->query("SELECT m.*, p.business_name as parent_name FROM users m LEFT JOIN users p ON m.parent_id = p.id WHERE m.role = 'merchant' ORDER BY m.created_at DESC");
    return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
};

try {
    $rawMerchants = $fetchAllMerchants($db);
} catch (\Throwable $queryErr) {
    ensure_critical_tables(true);
    try {
        $rawMerchants = $fetchAllMerchants($db);
    } catch (\Throwable $fallbackErr) {
        error_log('[PayHub Admin Merchants Query] ' . $fallbackErr->getMessage());
        try {
            $rawMerchants = $db->query("SELECT * FROM users WHERE role = 'merchant' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $innerErr) {
            $rawMerchants = [];
        }
    }
}

// Project ONLY safe non-sensitive display fields for instant client-side search & responsive pagination
$merchantDirectoryPayload = [];
foreach ($rawMerchants as $row) {
    $kycVal = (int)($row['is_kyc_verified'] ?? 0);
    $kycLabel = $kycVal === 1 ? 'Verified' : ($kycVal === 2 ? 'Submitted' : 'Pending');
    $suspended = ((int)($row['is_suspended'] ?? 0) === 1);
    $deleted = ((int)($row['is_deleted'] ?? 0) === 1);
    $parentId = !empty($row['parent_id']) ? (int)$row['parent_id'] : null;
    $parentName = (string)($row['parent_name'] ?? '');
    $createdAt = (string)($row['created_at'] ?? '');
    $createdTs = $createdAt !== '' ? strtotime($createdAt) : false;

    $feePct = ($row['fee_percentage'] ?? null) !== null && $row['fee_percentage'] !== '' ? (string)$row['fee_percentage'] : null;
    $feeFlat = ($row['fee_flat'] ?? null) !== null && $row['fee_flat'] !== '' ? (string)$row['fee_flat'] : null;

    $bizName = (string)($row['business_name'] ?? '');
    $emailStr = (string)($row['email'] ?? '');
    $phoneStr = (string)($row['phone_number'] ?? '');
    $countryStr = (string)($row['country'] ?? '');
    $rcNum = (string)($row['rc_number'] ?? ($row['registration_number'] ?? ($row['bn_number'] ?? '')));

    $searchBlob = strtolower(implode(' ', [
        '#' . (int)$row['id'],
        (string)(int)$row['id'],
        $bizName,
        $emailStr,
        $parentName,
        $parentId ? 'sub-account subaccount' : 'main account',
        $kycLabel,
        $suspended ? 'suspended' : 'active',
        $phoneStr,
        $countryStr,
        $rcNum,
    ]));

    $merchantDirectoryPayload[] = [
        'id'                    => (int)$row['id'],
        'business_name'         => $bizName !== '' ? $bizName : ('Merchant #' . (int)$row['id']),
        'email'                 => $emailStr,
        'parent_id'             => $parentId,
        'parent_name'           => $parentName,
        'created_label'         => $createdTs ? date('M d, Y', $createdTs) : ($createdAt ?: '—'),
        'is_kyc_verified'       => $kycVal,
        'kyc_label'             => $kycLabel,
        'is_suspended'          => $suspended ? 1 : 0,
        'is_deleted'            => $deleted ? 1 : 0,
        'require_payout_review' => ((int)($row['require_payout_review'] ?? 1) === 1) ? 1 : 0,
        'api_access_enabled'    => ((int)($row['api_access_enabled'] ?? 1) === 1) ? 1 : 0,
        'payout_api_enabled'    => ((int)($row['payout_api_enabled'] ?? 0) === 1) ? 1 : 0,
        'fee_percentage'        => $feePct,
        'fee_flat'              => $feeFlat,
        'payout_method_status'  => (string)($row['payout_method_status'] ?? 'active'),
        'pending_payout_method' => ucfirst((string)($row['pending_payout_method'] ?? 'manual')),
        'search_blob'           => $searchBlob,
    ];
}

$csrfVal = csrf_token();

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data="merchantDirectoryController()">
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8" x-ref="directoryScroller">
            <div class="max-w-7xl mx-auto">
                <?php if (!empty($success_msg)): ?>
                    <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium text-sm">
                        <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>
                <?php if (!empty($error_msg)): ?>
                    <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium text-sm">
                        <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <!-- Header & Instant Tabs -->
                <div class="mb-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl sm:text-3xl font-bold text-slate-900">Merchant Directory</h1>
                        <div class="flex flex-wrap items-center gap-4 sm:gap-6 mt-3 border-b border-slate-200/80">
                            <button type="button" @click="setTab('active')"
                                    :class="currentTab === 'active' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'"
                                    class="text-xs sm:text-sm font-bold pb-2.5 inline-flex items-center gap-2 transition-colors">
                                <span>Active Merchants</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold"
                                      :class="currentTab === 'active' ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500'"
                                      x-text="tabCounts.active"></span>
                            </button>
                            <button type="button" @click="setTab('pending_switches')"
                                    :class="currentTab === 'pending_switches' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'"
                                    class="text-xs sm:text-sm font-bold pb-2.5 inline-flex items-center gap-2 transition-colors">
                                <span>Pending Switches</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold"
                                      :class="tabCounts.pending_switches > 0 ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'"
                                      x-text="tabCounts.pending_switches"></span>
                            </button>
                            <button type="button" @click="setTab('deleted')"
                                    :class="currentTab === 'deleted' ? 'text-indigo-600 border-b-2 border-indigo-600' : 'text-slate-400 hover:text-slate-600'"
                                    class="text-xs sm:text-sm font-bold pb-2.5 inline-flex items-center gap-2 transition-colors">
                                <span>Deleted Accounts</span>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold"
                                      :class="currentTab === 'deleted' ? 'bg-rose-100 text-rose-700' : 'bg-slate-100 text-slate-500'"
                                      x-text="tabCounts.deleted"></span>
                            </button>
                        </div>
                    </div>
                    <div x-show="currentTab === 'active'" class="text-xs text-slate-500 bg-slate-100 px-3.5 py-1.5 rounded-full font-medium self-start md:self-auto">
                        Empty fee fields revert to Global Platform Fees
                    </div>
                </div>

                <!-- Automated Instant Search & Filter Bar (Zero Page Reload) -->
                <div class="mb-5 bg-white p-4 rounded-2xl border border-slate-200 shadow-sm">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-[minmax(260px,1fr)_165px_165px_135px] gap-3 items-center">
                        <div class="relative sm:col-span-2 lg:col-span-1">
                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            <input type="search"
                                   x-ref="merchantSearchInput"
                                   x-model="searchQuery"
                                   @input="onFilterChange()"
                                   @keydown.escape="searchQuery = ''; onFilterChange()"
                                   aria-label="Search merchants automatically"
                                   placeholder="Type to search business name, email, #ID, parent, phone..."
                                   class="w-full pl-10 pr-9 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm text-slate-900 placeholder:text-slate-400 focus:bg-white focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/15 outline-none transition-all">
                            <button type="button"
                                    x-show="searchQuery !== ''"
                                    x-cloak
                                    @click="searchQuery = ''; onFilterChange(); $refs.merchantSearchInput.focus()"
                                    aria-label="Clear search"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 rounded-full text-slate-400 hover:text-slate-700 hover:bg-slate-200/70 transition-colors">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                            </button>
                        </div>

                        <select x-model="kycFilter" @change="onFilterChange()" aria-label="Filter by KYC status"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:bg-white focus:border-indigo-500 outline-none">
                            <option value="">All KYC Statuses</option>
                            <option value="1">KYC Verified</option>
                            <option value="2">KYC Submitted</option>
                            <option value="0">KYC Pending</option>
                        </select>

                        <select x-model="statusFilter" @change="onFilterChange()" aria-label="Filter by account status"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:bg-white focus:border-indigo-500 outline-none">
                            <option value="">All Account States</option>
                            <option value="active">Active Only</option>
                            <option value="suspended">Suspended Only</option>
                        </select>

                        <select x-model.number="perPage" @change="onFilterChange()" aria-label="Merchants per page"
                                class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700 focus:bg-white focus:border-indigo-500 outline-none">
                            <option :value="10">10 / page</option>
                            <option :value="25">25 / page</option>
                            <option :value="50">50 / page</option>
                            <option :value="100">100 / page</option>
                        </select>
                    </div>
                </div>

                <!-- Directory Card (Desktop Table + Mobile Responsive Cards + Responsive Pagination) -->
                <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">

                    <!-- Empty State -->
                    <template x-if="filteredMerchants.length === 0">
                        <div class="px-6 py-16 text-center">
                            <div class="w-12 h-12 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mx-auto mb-3">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                            </div>
                            <p class="text-sm font-bold text-slate-800">No matching merchants found</p>
                            <p class="text-xs text-slate-500 mt-1">Try adjusting your search keywords or status filters.</p>
                            <button type="button"
                                    x-show="hasActiveFilters"
                                    @click="resetFilters()"
                                    class="mt-4 px-4 py-2 rounded-xl bg-indigo-50 text-indigo-700 text-xs font-bold hover:bg-indigo-100 transition-colors">
                                Clear Search &amp; Filters
                            </button>
                        </div>
                    </template>

                    <!-- Desktop / Tablet Table View (md and up) -->
                    <div class="hidden md:block overflow-x-auto" x-show="filteredMerchants.length > 0">
                        <table class="w-full text-left">
                            <thead>
                                <tr class="bg-slate-50/70 border-b border-slate-100">
                                    <th class="px-6 py-4 text-xs font-bold text-slate-500 uppercase">Business Name</th>
                                    <th class="hidden lg:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Type</th>
                                    <th class="hidden xl:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Joined On</th>
                                    <th class="px-5 py-4 text-xs font-bold text-slate-500 uppercase">KYC Status</th>
                                    <th class="px-5 py-4 text-xs font-bold text-slate-500 uppercase">Account Status</th>
                                    <th class="hidden lg:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Payout &amp; API</th>
                                    <th class="hidden xl:table-cell px-5 py-4 text-xs font-bold text-slate-500 uppercase">Custom Fees</th>
                                    <th x-show="currentTab === 'pending_switches'" class="px-5 py-4 text-xs font-bold text-slate-500 uppercase">Switch Request</th>
                                    <th class="px-6 py-4 text-xs font-bold text-slate-500 uppercase text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <template x-for="m in paginatedMerchants" :key="'row-' + m.id">
                                    <tr class="hover:bg-slate-50/50 transition-colors">
                                        <td class="px-6 py-4">
                                            <div class="font-bold text-slate-900" x-text="m.business_name"></div>
                                            <div class="text-xs text-slate-500" x-text="m.email"></div>
                                        </td>
                                        <td class="hidden lg:table-cell px-5 py-4">
                                            <template x-if="m.parent_id">
                                                <div class="flex flex-col">
                                                    <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase bg-purple-100 text-purple-700 w-fit">Sub-account</span>
                                                    <span class="text-[10px] text-slate-400 mt-1" x-text="'Main: ' + (m.parent_name || ('#' + m.parent_id))"></span>
                                                </div>
                                            </template>
                                            <template x-if="!m.parent_id">
                                                <span class="px-2 py-0.5 rounded-lg text-[10px] font-bold uppercase bg-blue-100 text-blue-700">Main Account</span>
                                            </template>
                                        </td>
                                        <td class="hidden xl:table-cell px-5 py-4 text-sm font-medium text-slate-500 whitespace-nowrap" x-text="m.created_label"></td>
                                        <td class="px-5 py-4">
                                            <span class="px-2.5 py-1 rounded-full text-xs font-bold"
                                                  :class="m.is_kyc_verified === 1 ? 'bg-emerald-100 text-emerald-700' : (m.is_kyc_verified === 2 ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-700')"
                                                  x-text="m.kyc_label"></span>
                                        </td>
                                        <td class="px-5 py-4">
                                            <span class="px-2.5 py-1 rounded-full text-xs font-bold"
                                                  :class="m.is_suspended ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700'"
                                                  x-text="m.is_suspended ? 'Suspended' : 'Active'"></span>
                                        </td>
                                        <td class="hidden lg:table-cell px-5 py-4">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_payout_review">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <input type="hidden" name="status" :value="m.require_payout_review ? 0 : 1">
                                                    <button type="submit"
                                                            class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all"
                                                            :class="m.require_payout_review ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-400'"
                                                            x-text="m.require_payout_review ? 'Review ON' : 'Review OFF'"></button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_api_access">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <input type="hidden" name="status" :value="m.api_access_enabled ? 0 : 1">
                                                    <button type="submit"
                                                            title="Toggle Merchant Payment API Access"
                                                            class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all"
                                                            :class="m.api_access_enabled ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'"
                                                            x-text="m.api_access_enabled ? 'API: ON' : 'API: OFF'"></button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="toggle_payout_api">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <input type="hidden" name="status" :value="m.payout_api_enabled ? 0 : 1">
                                                    <button type="submit"
                                                            title="Toggle Payout via API for this merchant"
                                                            class="px-2.5 py-1 rounded-xl text-[10px] font-bold transition-all"
                                                            :class="m.payout_api_enabled ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500'"
                                                            x-text="m.payout_api_enabled ? 'Payout API: ON' : 'Payout API: OFF'"></button>
                                                </form>
                                            </div>
                                        </td>
                                        <td class="hidden xl:table-cell px-5 py-4 text-sm whitespace-nowrap">
                                            <template x-if="m.fee_percentage !== null">
                                                <span class="text-indigo-600 font-bold" x-text="m.fee_percentage + '% + ' + (m.fee_flat || 0)"></span>
                                            </template>
                                            <template x-if="m.fee_percentage === null">
                                                <span class="text-slate-400 italic">Global Default</span>
                                            </template>
                                            <button type="button" @click="openFeesModal(m)" class="ml-2 text-slate-400 hover:text-indigo-600 align-middle" title="Edit Custom Fees">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 inline" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" x2="5" y1="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg>
                                            </button>
                                        </td>
                                        <td x-show="currentTab === 'pending_switches'" class="px-5 py-4">
                                            <span class="text-[10px] font-bold text-amber-600 uppercase" x-text="'Switching to ' + m.pending_payout_method"></span>
                                        </td>
                                        <td class="px-6 py-4 text-right">
                                            <div class="inline-flex items-center justify-end gap-2">
                                                <template x-if="currentTab === 'pending_switches'">
                                                    <div class="flex gap-2">
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="approve_payout_switch">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="px-3 py-1.5 bg-emerald-100 text-emerald-700 rounded-lg text-[10px] font-bold hover:bg-emerald-200 transition-all">Approve</button>
                                                        </form>
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="reject_payout_switch">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="px-3 py-1.5 bg-rose-100 text-rose-700 rounded-lg text-[10px] font-bold hover:bg-rose-200 transition-all">Reject</button>
                                                        </form>
                                                    </div>
                                                </template>

                                                <template x-if="currentTab === 'active'">
                                                    <div class="flex items-center gap-1.5">
                                                        <button type="button" @click="openEditModal(m)" class="p-2 bg-slate-50 text-slate-500 hover:text-indigo-600 hover:bg-indigo-50 rounded-lg transition-all" title="Edit Details">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.376 3.622a1 1 0 0 1 3.002 3.002L7.368 18.635a2 2 0 0 1-.855.506l-2.872.838a.5.5 0 0 1-.62-.62l.838-2.872a2 2 0 0 1 .506-.854z"/></svg>
                                                        </button>
                                                        <button type="button" @click="openResetModal(m)" class="p-2 bg-slate-50 text-slate-500 hover:text-amber-600 hover:bg-amber-50 rounded-lg transition-all" title="Reset Password">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>
                                                        </button>
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="suspend_merchant">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <input type="hidden" name="status" :value="m.is_suspended ? 0 : 1">
                                                            <button type="submit"
                                                                    class="p-2 bg-slate-50 rounded-lg transition-all"
                                                                    :class="m.is_suspended ? 'text-emerald-600 hover:bg-emerald-50' : 'text-rose-400 hover:bg-rose-50'"
                                                                    :title="m.is_suspended ? 'Unsuspend' : 'Suspend'">
                                                                <template x-if="m.is_suspended">
                                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="6 3 20 12 6 21 6 3"/></svg>
                                                                </template>
                                                                <template x-if="!m.is_suspended">
                                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="14" y="4" width="4" height="16" rx="1"/><rect x="6" y="4" width="4" height="16" rx="1"/></svg>
                                                                </template>
                                                            </button>
                                                        </form>
                                                        <button type="button" @click="impersonate(m.id)" class="p-2 bg-slate-50 text-indigo-600 hover:text-indigo-800 hover:bg-indigo-50 rounded-lg transition-all" title="Login as Merchant">
                                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" x2="3" y1="12" y2="12"/></svg>
                                                        </button>
                                                        <form method="POST" class="inline" onsubmit="return confirm('Move this merchant to deleted list?');">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="soft_delete">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="p-2 bg-slate-50 text-slate-400 hover:text-rose-500 hover:bg-rose-50 rounded-lg transition-all" title="Delete Account">
                                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </template>

                                                <template x-if="currentTab === 'deleted'">
                                                    <div class="flex items-center gap-3">
                                                        <form method="POST" class="inline">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="restore_merchant">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="text-emerald-600 font-bold text-xs hover:underline">Restore</button>
                                                        </form>
                                                        <form method="POST" class="inline" onsubmit="return confirm('PERMANENTLY DELETE this merchant and all associated data? This cannot be undone.');">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <input type="hidden" name="action" value="permanent_delete">
                                                            <input type="hidden" name="merchant_id" :value="m.id">
                                                            <button type="submit" class="text-red-600 font-bold text-xs hover:underline">Delete Permanently</button>
                                                        </form>
                                                    </div>
                                                </template>
                                            </div>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    <!-- Mobile Responsive Card List (< md) -->
                    <div class="md:hidden divide-y divide-slate-100" x-show="filteredMerchants.length > 0">
                        <template x-for="m in paginatedMerchants" :key="'card-' + m.id">
                            <div class="p-4 space-y-3.5">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="font-bold text-slate-900 truncate" x-text="m.business_name"></p>
                                        <p class="text-xs text-slate-500 truncate" x-text="m.email"></p>
                                        <p class="text-[11px] text-slate-400 mt-0.5" x-text="'#' + m.id + ' · Joined ' + m.created_label"></p>
                                    </div>
                                    <div class="flex flex-col items-end gap-1 shrink-0">
                                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold"
                                              :class="m.is_suspended ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700'"
                                              x-text="m.is_suspended ? 'Suspended' : 'Active'"></span>
                                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold"
                                              :class="m.is_kyc_verified === 1 ? 'bg-emerald-100 text-emerald-700' : (m.is_kyc_verified === 2 ? 'bg-indigo-100 text-indigo-700' : 'bg-amber-100 text-amber-700')"
                                              x-text="'KYC: ' + m.kyc_label"></span>
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-2 text-xs bg-slate-50 rounded-xl px-3 py-2">
                                    <div>
                                        <template x-if="m.parent_id">
                                            <span class="font-bold text-purple-700" x-text="'Sub-account (' + (m.parent_name || ('#' + m.parent_id)) + ')'"></span>
                                        </template>
                                        <template x-if="!m.parent_id">
                                            <span class="font-bold text-blue-700">Main Account</span>
                                        </template>
                                    </div>
                                    <button type="button" @click="openFeesModal(m)" class="font-bold text-indigo-600 hover:underline">
                                        <span x-text="m.fee_percentage !== null ? ('Fees: ' + m.fee_percentage + '% + ' + (m.fee_flat || 0)) : 'Fees: Global Default'"></span>
                                    </button>
                                </div>

                                <!-- Quick API & Payout Toggles on Mobile -->
                                <div class="flex flex-wrap items-center gap-1.5" x-show="currentTab !== 'deleted'">
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_payout_review">
                                        <input type="hidden" name="merchant_id" :value="m.id">
                                        <input type="hidden" name="status" :value="m.require_payout_review ? 0 : 1">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-xl text-[10px] font-bold"
                                                :class="m.require_payout_review ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-500'"
                                                x-text="m.require_payout_review ? 'Review ON' : 'Review OFF'"></button>
                                    </form>
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_api_access">
                                        <input type="hidden" name="merchant_id" :value="m.id">
                                        <input type="hidden" name="status" :value="m.api_access_enabled ? 0 : 1">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-xl text-[10px] font-bold"
                                                :class="m.api_access_enabled ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'"
                                                x-text="m.api_access_enabled ? 'API: ON' : 'API: OFF'"></button>
                                    </form>
                                    <form method="POST" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_payout_api">
                                        <input type="hidden" name="merchant_id" :value="m.id">
                                        <input type="hidden" name="status" :value="m.payout_api_enabled ? 0 : 1">
                                        <button type="submit"
                                                class="px-2.5 py-1 rounded-xl text-[10px] font-bold"
                                                :class="m.payout_api_enabled ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-500'"
                                                x-text="m.payout_api_enabled ? 'Payout API: ON' : 'Payout API: OFF'"></button>
                                    </form>
                                </div>

                                <!-- Mobile Action Buttons -->
                                <div class="pt-1 flex flex-wrap items-center justify-between gap-2">
                                    <template x-if="currentTab === 'pending_switches'">
                                        <div class="flex items-center justify-between w-full gap-2">
                                            <span class="text-[11px] font-bold text-amber-600 uppercase" x-text="'Switch -> ' + m.pending_payout_method"></span>
                                            <div class="flex gap-2">
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="approve_payout_switch">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <button type="submit" class="px-3 py-1.5 bg-emerald-100 text-emerald-700 rounded-lg text-xs font-bold">Approve</button>
                                                </form>
                                                <form method="POST" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <input type="hidden" name="action" value="reject_payout_switch">
                                                    <input type="hidden" name="merchant_id" :value="m.id">
                                                    <button type="submit" class="px-3 py-1.5 bg-rose-100 text-rose-700 rounded-lg text-xs font-bold">Reject</button>
                                                </form>
                                            </div>
                                        </div>
                                    </template>

                                    <template x-if="currentTab === 'active'">
                                        <div class="flex flex-wrap items-center gap-2 w-full">
                                            <button type="button" @click="openEditModal(m)" class="px-3 py-1.5 bg-slate-100 text-slate-700 rounded-xl text-xs font-bold">Edit</button>
                                            <button type="button" @click="openResetModal(m)" class="px-3 py-1.5 bg-amber-50 text-amber-700 rounded-xl text-xs font-bold">Reset Pass</button>
                                            <button type="button" @click="impersonate(m.id)" class="px-3 py-1.5 bg-indigo-50 text-indigo-700 rounded-xl text-xs font-bold">Login As</button>
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="suspend_merchant">
                                                <input type="hidden" name="merchant_id" :value="m.id">
                                                <input type="hidden" name="status" :value="m.is_suspended ? 0 : 1">
                                                <button type="submit"
                                                        class="px-3 py-1.5 rounded-xl text-xs font-bold"
                                                        :class="m.is_suspended ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-600'"
                                                        x-text="m.is_suspended ? 'Unsuspend' : 'Suspend'"></button>
                                            </form>
                                            <form method="POST" class="inline ml-auto" onsubmit="return confirm('Move this merchant to deleted list?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="soft_delete">
                                                <input type="hidden" name="merchant_id" :value="m.id">
                                                <button type="submit" class="px-3 py-1.5 bg-slate-100 text-rose-600 rounded-xl text-xs font-bold">Delete</button>
                                            </form>
                                        </div>
                                    </template>

                                    <template x-if="currentTab === 'deleted'">
                                        <div class="flex items-center justify-between w-full gap-3">
                                            <form method="POST" class="inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="restore_merchant">
                                                <input type="hidden" name="merchant_id" :value="m.id">
                                                <button type="submit" class="px-3.5 py-1.5 bg-emerald-50 text-emerald-700 rounded-xl text-xs font-bold">Restore</button>
                                            </form>
                                            <form method="POST" class="inline" onsubmit="return confirm('PERMANENTLY DELETE this merchant and all associated data? This cannot be undone.');">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="action" value="permanent_delete">
                                                <input type="hidden" name="merchant_id" :value="m.id">
                                                <button type="submit" class="px-3.5 py-1.5 bg-rose-50 text-rose-700 rounded-xl text-xs font-bold">Delete Permanently</button>
                                            </form>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>

                    <!-- Responsive Pagination Footer (All Devices) -->
                    <nav aria-label="Merchant directory pagination"
                         x-show="filteredMerchants.length > 0"
                         class="border-t border-slate-100 bg-slate-50/70 px-4 sm:px-6 py-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <p class="text-xs text-slate-500 text-center sm:text-left">
                            Showing <strong class="text-slate-800" x-text="pageRangeStart"></strong>&ndash;<strong class="text-slate-800" x-text="pageRangeEnd"></strong>
                            of <strong class="text-slate-800" x-text="filteredMerchants.length"></strong> merchant(s)
                            <span x-show="hasActiveFilters" class="text-indigo-600 font-semibold" x-text="'(filtered from ' + tabMerchants.length + ')'"></span>
                        </p>

                        <!-- Mobile Compact Touch Controls (< sm) -->
                        <div class="flex sm:hidden items-center justify-between gap-2">
                            <button type="button"
                                    @click="goToPage(safePage - 1)"
                                    :disabled="safePage <= 1"
                                    class="flex-1 min-h-[40px] px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 disabled:opacity-40 active:bg-slate-100">
                                &larr; Prev
                            </button>
                            <span class="px-3 text-xs font-bold text-slate-600 whitespace-nowrap" x-text="'Page ' + safePage + ' / ' + totalPages"></span>
                            <button type="button"
                                    @click="goToPage(safePage + 1)"
                                    :disabled="safePage >= totalPages"
                                    class="flex-1 min-h-[40px] px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 disabled:opacity-40 active:bg-slate-100">
                                Next &rarr;
                            </button>
                        </div>

                        <!-- Tablet & Desktop Numbered Windowed Pagination (sm and up) -->
                        <div class="hidden sm:flex items-center gap-1.5 flex-wrap justify-end">
                            <button type="button"
                                    @click="goToPage(safePage - 1)"
                                    :disabled="safePage <= 1"
                                    class="px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-40 transition-colors">
                                Previous
                            </button>
                            <template x-for="(item, idx) in visiblePageItems" :key="'pg-' + idx + '-' + item">
                                <div>
                                    <template x-if="item === '...'">
                                        <span class="px-2 text-xs font-bold text-slate-400">&hellip;</span>
                                    </template>
                                    <template x-if="item !== '...'">
                                        <button type="button"
                                                @click="goToPage(item)"
                                                :aria-current="item === safePage ? 'page' : null"
                                                :class="item === safePage ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'"
                                                class="min-w-[34px] h-[34px] px-2.5 rounded-xl border text-xs font-bold transition-colors"
                                                x-text="item"></button>
                                    </template>
                                </div>
                            </template>
                            <button type="button"
                                    @click="goToPage(safePage + 1)"
                                    :disabled="safePage >= totalPages"
                                    class="px-3 py-1.5 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-40 transition-colors">
                                Next
                            </button>
                        </div>
                    </nav>
                </div>
            </div>
        </div>

        <!-- Reset Password Modal -->
        <div x-show="showReset" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4" @click.self="showReset = false">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Reset Password</h3>
                    <button type="button" @click="showReset = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <p class="text-sm text-slate-500 mb-6">Enter new password for <span class="text-slate-900 font-bold" x-text="merchantName"></span></p>
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <input type="password" name="password" minlength="8" required placeholder="New strong password (8+ chars)" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                        <button type="submit" class="w-full bg-slate-900 text-white py-4 rounded-xl font-bold hover:bg-slate-800 transition-all shadow-lg">Reset Merchant Password</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Edit Modal -->
        <div x-show="showEdit" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4" @click.self="showEdit = false">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Edit Merchant</h3>
                    <button type="button" @click="showEdit = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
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
        <div x-show="showFees" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4" @click.self="showFees = false">
            <div class="bg-white rounded-3xl w-full max-w-sm overflow-hidden shadow-2xl border border-slate-200">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <h3 class="font-bold text-slate-900">Custom Fees</h3>
                    <button type="button" @click="showFees = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="p-8">
                    <p class="text-sm font-medium text-slate-500 mb-6">Set custom fees for <span class="text-slate-900 font-bold" x-text="merchantName"></span></p>
                    <form method="POST" class="space-y-6">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfVal, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_fees">
                        <input type="hidden" name="merchant_id" :value="merchantId">
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Percentage (%)</label>
                            <div class="relative">
                                <input type="number" step="0.01" name="fee_percentage" x-model="feePercentage" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
                                <span class="absolute right-4 top-1/2 -translate-y-1/2 text-slate-400 text-sm font-bold">%</span>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Flat Fee (NGN)</label>
                            <div class="relative">
                                <input type="number" name="fee_flat" x-model="feeFlat" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none">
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
        function merchantDirectoryController() {
            return {
                allMerchants: <?php echo json_encode($merchantDirectoryPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
                currentTab: <?php echo json_encode($initialTab); ?>,
                searchQuery: <?php echo json_encode($initialSearch); ?>,
                kycFilter: '',
                statusFilter: '',
                currentPage: 1,
                perPage: 10,

                showEdit: false,
                showReset: false,
                showFees: false,
                merchantId: null,
                merchantName: '',
                merchantEmail: '',
                feePercentage: '',
                feeFlat: '',

                get tabCounts() {
                    let active = 0, pending = 0, deleted = 0;
                    for (let i = 0; i < this.allMerchants.length; i++) {
                        const m = this.allMerchants[i];
                        if (m.is_deleted === 1) {
                            deleted++;
                        } else {
                            active++;
                            if (m.payout_method_status === 'pending_switch') {
                                pending++;
                            }
                        }
                    }
                    return { active: active, pending_switches: pending, deleted: deleted };
                },

                get tabMerchants() {
                    return this.allMerchants.filter((m) => {
                        if (this.currentTab === 'deleted') {
                            return m.is_deleted === 1;
                        }
                        if (this.currentTab === 'pending_switches') {
                            return m.is_deleted === 0 && m.payout_method_status === 'pending_switch';
                        }
                        return m.is_deleted === 0;
                    });
                },

                get hasActiveFilters() {
                    return this.searchQuery.trim() !== '' || this.kycFilter !== '' || this.statusFilter !== '';
                },

                get filteredMerchants() {
                    const tokens = this.searchQuery.toLowerCase().trim().split(/\s+/).filter(Boolean);
                    return this.tabMerchants.filter((m) => {
                        if (this.kycFilter !== '' && String(m.is_kyc_verified) !== String(this.kycFilter)) {
                            return false;
                        }
                        if (this.statusFilter === 'active' && m.is_suspended === 1) {
                            return false;
                        }
                        if (this.statusFilter === 'suspended' && m.is_suspended === 0) {
                            return false;
                        }
                        if (tokens.length > 0) {
                            for (let t = 0; t < tokens.length; t++) {
                                if (m.search_blob.indexOf(tokens[t]) === -1) {
                                    return false;
                                }
                            }
                        }
                        return true;
                    });
                },

                get totalPages() {
                    return Math.max(1, Math.ceil(this.filteredMerchants.length / this.perPage));
                },

                get safePage() {
                    return Math.min(Math.max(1, this.currentPage), this.totalPages);
                },

                get paginatedMerchants() {
                    const start = (this.safePage - 1) * this.perPage;
                    return this.filteredMerchants.slice(start, start + this.perPage);
                },

                get pageRangeStart() {
                    if (this.filteredMerchants.length === 0) return 0;
                    return (this.safePage - 1) * this.perPage + 1;
                },

                get pageRangeEnd() {
                    return Math.min(this.safePage * this.perPage, this.filteredMerchants.length);
                },

                get visiblePageItems() {
                    const total = this.totalPages;
                    const cur = this.safePage;
                    if (total <= 7) {
                        const all = [];
                        for (let p = 1; p <= total; p++) all.push(p);
                        return all;
                    }
                    const items = [1];
                    const left = Math.max(2, cur - 1);
                    const right = Math.min(total - 1, cur + 1);
                    if (left > 2) items.push('...');
                    for (let p = left; p <= right; p++) items.push(p);
                    if (right < total - 1) items.push('...');
                    items.push(total);
                    return items;
                },

                setTab(tab) {
                    this.currentTab = tab;
                    this.currentPage = 1;
                    this.syncUrlState();
                },

                onFilterChange() {
                    this.currentPage = 1;
                    this.syncUrlState();
                },

                resetFilters() {
                    this.searchQuery = '';
                    this.kycFilter = '';
                    this.statusFilter = '';
                    this.currentPage = 1;
                    this.syncUrlState();
                },

                goToPage(p) {
                    const target = Math.min(Math.max(1, Number(p) || 1), this.totalPages);
                    if (target === this.currentPage) return;
                    this.currentPage = target;
                    if (this.$refs && this.$refs.directoryScroller) {
                        this.$refs.directoryScroller.scrollTo({ top: 0, behavior: 'smooth' });
                    }
                },

                syncUrlState() {
                    try {
                        const url = new URL(window.location.href);
                        if (this.currentTab && this.currentTab !== 'active') {
                            url.searchParams.set('tab', this.currentTab);
                        } else {
                            url.searchParams.delete('tab');
                        }
                        if (this.searchQuery.trim() !== '') {
                            url.searchParams.set('q', this.searchQuery.trim());
                        } else {
                            url.searchParams.delete('q');
                        }
                        window.history.replaceState({ phInstant: true, url: url.href }, '', url.href);
                    } catch (e) {}
                },

                openEditModal(m) {
                    this.merchantId = m.id;
                    this.merchantName = m.business_name;
                    this.merchantEmail = m.email;
                    this.showEdit = true;
                },

                openResetModal(m) {
                    this.merchantId = m.id;
                    this.merchantName = m.business_name;
                    this.showReset = true;
                },

                openFeesModal(m) {
                    this.merchantId = m.id;
                    this.merchantName = m.business_name;
                    this.feePercentage = m.fee_percentage !== null ? m.fee_percentage : '';
                    this.feeFlat = m.fee_flat !== null ? m.fee_flat : '';
                    this.showFees = true;
                },

                impersonate(id) {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = '';
                    const action = document.createElement('input');
                    action.type = 'hidden'; action.name = 'action'; action.value = 'impersonate';
                    const merchantId = document.createElement('input');
                    merchantId.type = 'hidden'; merchantId.name = 'merchant_id'; merchantId.value = id;
                    const csrf = document.createElement('input');
                    csrf.type = 'hidden'; csrf.name = 'csrf_token'; csrf.value = <?php echo json_encode($csrfVal); ?>;
                    form.appendChild(action);
                    form.appendChild(merchantId);
                    form.appendChild(csrf);
                    document.body.appendChild(form);
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.submit();
                    }
                }
            };
        }
        window.merchantDirectoryController = merchantDirectoryController;

        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        });
    </script>
</body>
</html>
