<?php
// php-version/admin/compliance.php
require_once '../includes/functions.php';

if (!isLoggedIn() || !isAdmin()) redirect('../login.php');

$user = getAuthUser();
$pageTitle = 'Compliance Queue - Admin Hub';

$db = Database::connect();

// Handle Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token.";
    } elseif ($_POST['action'] === 'process_kyc') {
        $merchantId = (int)$_POST['merchant_id'];
        $rawStatus = (string)($_POST['status'] ?? '');
        $isRejectAndBan = ($rawStatus === 'reject_ban' || $rawStatus === '4' || !empty($_POST['reject_and_ban']));
        $status = $isRejectAndBan ? 3 : (int)$rawStatus;
        $notes = sanitize($_POST['notes']);
        $pin = $_POST['security_pin'] ?? '';

        if (empty($user['security_pin'])) {
            $error_msg = "Security PIN not set. Please set it in Security Settings.";
        } elseif (!password_verify($pin, $user['security_pin'])) {
            $error_msg = "Invalid Security PIN.";
        } else {

        if ($isRejectAndBan) {
            $selStmt = $db->prepare("SELECT * FROM users WHERE id = ? AND role = 'merchant'");
            $selStmt->execute([$merchantId]);
            $targetMerchant = $selStmt->fetch(PDO::FETCH_ASSOC);

            if (!$targetMerchant) {
                $error_msg = "Merchant not found for rejection and termination.";
            } else {
                $banReason = 'Compliance rejection & automatic ban: ' . ($notes !== '' ? $notes : 'Compliance violation / Fraudulent submission');
                $banResult = payhub_apply_merchant_delete_blocks([$targetMerchant], [
                    'block_domain'         => true,
                    'allow_public_domains' => false,
                    'block_device'         => true,
                    'block_ip'             => true,
                    'reason'               => $banReason,
                ], (int)$user['id']);

                // Terminate and permanently purge the merchant account
                payhub_permanently_delete_merchant($db, $merchantId);

                $banSummary = [];
                if (!empty($banResult['domains_blocked'])) {
                    $banSummary[] = 'Domain(s) banned: ' . implode(', ', $banResult['domains_blocked']);
                }
                if ($banResult['devices_blocked'] > 0) {
                    $banSummary[] = "{$banResult['devices_blocked']} registration device(s) banned";
                }
                if (!empty($banResult['ips_blocked'])) {
                    $banSummary[] = 'IP / Subnet pool(s) banned: ' . implode(', ', $banResult['ips_blocked']);
                }
                $summaryText = !empty($banSummary) ? ' (' . implode('; ', $banSummary) . ')' : '';

                log_security_event(
                    'merchant_compliance_rejected_and_banned',
                    "Admin #{$user['id']} rejected, terminated, and banned merchant #{$merchantId} ({$targetMerchant['email']}){$summaryText}.",
                    'critical',
                    (int)$user['id']
                );

                // Notify Merchant of rejection & termination
                try {
                    if (!empty($targetMerchant['email'])) {
                        sendEmail($targetMerchant['email'], "Compliance Verification Rejected & Account Terminated", "
                            <div style='font-family: sans-serif; max-width: 600px;'>
                                <h2 style='color: #ef4444;'>Compliance Verification Rejected</h2>
                                <p>Hello <strong>" . htmlspecialchars((string)($targetMerchant['business_name'] ?? 'Merchant'), ENT_QUOTES, 'UTF-8') . "</strong>,</p>
                                <p>Your business compliance verification has been <strong>rejected</strong> and your account has been terminated due to compliance policy violations.</p>
                                <div style='background: #fef2f2; border-left: 4px solid #ef4444; padding: 16px; margin: 20px 0;'>
                                    <p style='margin: 0; font-size: 11px; color: #991b1b; text-transform: uppercase; font-weight: bold;'>Reason for Rejection:</p>
                                    <p style='margin-top: 8px; color: #7f1d1d;'>" . nl2br(htmlspecialchars($notes ?: 'Compliance violation', ENT_QUOTES, 'UTF-8')) . "</p>
                                </div>
                                <p style='color: #64748b; font-size: 13px;'>Your merchant account has been terminated and access to PayHub has been permanently blocked.</p>
                            </div>
                        ");
                    }
                } catch (\Throwable $emailErr) {
                    error_log("KYC Email Notification Failure (ID: $merchantId): " . $emailErr->getMessage());
                }

                $_SESSION['compliance_banner_msg'] = "Merchant {$targetMerchant['business_name']} was rejected and account terminated. {$summaryText}";
                header("Location: compliance.php?banned=1");
                exit;
            }
        } else {
        $db->beginTransaction();
        try {
            // 1. Update KYC status and notes
            // If approved (status = 1), also turn off test mode
            $test_mode_sql = ($status == 1) ? ", is_test_mode = 0" : "";
            $stmt = $db->prepare("UPDATE users SET is_kyc_verified = ?, kyc_notes = ? $test_mode_sql WHERE id = ?");
            $stmt->execute([$status, $notes, $merchantId]);

            // 2. Fetch merchant details for notification
            $stmt = $db->prepare("SELECT email, business_name FROM users WHERE id = ?");
            $stmt->execute([$merchantId]);
            $m = $stmt->fetch();

            if (!$m) throw new Exception("Merchant not found during processing.");

            $db->commit();

            // 3. Notify Merchant (Outside transaction to prevent long holds if SMTP is slow)
            $status_text = $status == 1 ? 'Approved' : 'Rejected';
            try {
                // Ensure email exists before trying to send
                if (!empty($m['email'])) {
                    sendEmail($m['email'], "KYC Status: $status_text", "
                        <div style='font-family: sans-serif; max-width: 600px;'>
                            <h2 style='color: #4f46e5;'>KYC Update from Payhub</h2>
                            <p>Hello <strong>{$m['business_name']}</strong>,</p>
                            <p>Your business compliance verification has been <strong>$status_text</strong>.</p>
                            <div style='background: #f8fafc; padding: 20px; border-radius: 12px; margin: 20px 0;'>
                                <p style='margin: 0; font-size: 12px; color: #64748b; text-transform: uppercase; font-weight: bold;'>Admin Notes:</p>
                                <p style='margin-top: 10px; color: #1e293b;'>" . nl2br($notes) . "</p>
                            </div>
                            " . ($status == 1 ? "<p>Your account is now active and in <strong>Live Mode</strong>. You can start receiving real payments.</p>" : "<p>Please address the issues noted above and resubmit your documents.</p>") . "
                        </div>
                    ");
                }
            } catch (\Throwable $emailErr) {
                error_log("KYC Email Notification Failure (ID: $merchantId): " . $emailErr->getMessage());
            }

            header("Location: compliance.php?success=1");
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log("KYC Processing Crash (ID: $merchantId): " . $e->getMessage());
            $error_msg = "Critical error during compliance processing. Please check system logs.";
        }
        }
        }
    } elseif (in_array($_POST['action'], ['bulk_soft_delete', 'bulk_permanent_delete'], true)) {
        $stepPin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
        $stepCode = trim((string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? ($_POST['auth_code'] ?? ($_POST['otp_code'] ?? '')))));
        $stepVerdict = verify_admin_stepup($user, $stepPin, $stepCode);
        if (!$stepVerdict['ok']) {
            $error_msg = $stepVerdict['error'];
        } else {
            $rawIds = explode(',', (string)($_POST['merchant_ids'] ?? ''));
            $targetIds = [];
            foreach ($rawIds as $rid) {
                $cid = (int)trim($rid);
                if ($cid > 0 && $cid !== (int)$user['id']) {
                    $targetIds[$cid] = $cid;
                }
            }
            $targetIds = array_values($targetIds);

            if (empty($targetIds)) {
                $error_msg = "Select at least one merchant account to delete.";
            } elseif ($_POST['action'] === 'bulk_permanent_delete' && empty($_POST['confirm_irreversible'])) {
                $error_msg = "Please confirm irreversible permanent deletion before continuing.";
            } else {
                $ph = implode(',', array_fill(0, count($targetIds), '?'));
                $selStmt = $db->prepare("SELECT * FROM users WHERE id IN ({$ph}) AND role = 'merchant'");
                $selStmt->execute($targetIds);
                $targetRows = $selStmt->fetchAll(PDO::FETCH_ASSOC);

                if (empty($targetRows)) {
                    $error_msg = "No matching merchant accounts found.";
                } else {
                    $banResult = payhub_apply_merchant_delete_blocks($targetRows, [
                        'block_domain'         => !empty($_POST['block_domain']),
                        'allow_public_domains' => !empty($_POST['allow_public_domains']),
                        'extra_domains'        => (string)($_POST['extra_domains'] ?? ''),
                        'block_device'         => !empty($_POST['block_device']),
                        'block_ip'             => !empty($_POST['block_ip']),
                        'reason'               => trim((string)($_POST['ban_reason'] ?? '')),
                    ], (int)$user['id']);

                    if ($_POST['action'] === 'bulk_soft_delete') {
                        $verifiedIds = array_map(static function (array $r): int {
                            return (int)$r['id'];
                        }, $targetRows);
                        $vPh = implode(',', array_fill(0, count($verifiedIds), '?'));
                        $db->prepare("UPDATE users SET is_deleted = 1, is_suspended = 1, api_access_enabled = 0, payout_api_enabled = 0 WHERE id IN ({$vPh}) AND role = 'merchant'")
                           ->execute($verifiedIds);
                        $cnt = count($verifiedIds);
                        log_security_event(
                            $cnt > 1 ? 'merchants_bulk_soft_deleted' : 'merchant_soft_deleted',
                            "Admin soft-deleted {$cnt} merchant account(s) from Compliance Queue [" . implode(',', $verifiedIds) . "].",
                            'warning',
                            (int)$user['id']
                        );
                        $bulk_deleted_msg = "{$cnt} merchant account(s) moved to Deleted Accounts.";
                    } else {
                        $purged = 0;
                        foreach ($targetRows as $mRow) {
                            if (payhub_permanently_delete_merchant($db, (int)$mRow['id'])) {
                                $purged++;
                            }
                        }
                        log_security_event(
                            'admin_permanent_delete_merchant',
                            "Admin permanently purged {$purged} merchant account(s) from Compliance Queue.",
                            'warning',
                            (int)$user['id']
                        );
                        $bulk_deleted_msg = "{$purged} merchant account(s) permanently purged.";
                    }
                }
            }
        }
    }
}

if (isset($_GET['banned'])) {
    $success_msg = $_SESSION['compliance_banner_msg'] ?? "Merchant application rejected, account terminated, and domain, devices & IP pool banned.";
    unset($_SESSION['compliance_banner_msg']);
} else {
    $success_msg = $bulk_deleted_msg ?? (isset($_GET['success']) ? "Compliance processed successfully." : "");
}

// Pagination
$limit = 20;
$page = max(1, isset($_GET['page']) ? (int)$_GET['page'] : 1);
$offset = ($page - 1) * $limit;

$status_filter = isset($_GET['status_filter']) ? (int)$_GET['status_filter'] : 2; // Default to '2' (Submitted / Pending Review)

if ($status_filter === 1) {
    $where_sql = "WHERE role = 'merchant' AND is_kyc_verified = 1 AND is_deleted = 0";
} elseif ($status_filter === 0) {
    $where_sql = "WHERE role = 'merchant' AND is_kyc_verified = 0 AND is_deleted = 0";
} elseif ($status_filter === 3) {
    $where_sql = "WHERE role = 'merchant' AND is_kyc_verified = 3 AND is_deleted = 0";
} else {
    // Default: Show Submitted applications needing review (is_kyc_verified = 2)
    $where_sql = "WHERE role = 'merchant' AND is_kyc_verified = 2 AND is_deleted = 0";
}

try { $total_stmt = $db->query("SELECT COUNT(*) FROM users $where_sql"); $total_rows = $total_stmt->fetchColumn(); } catch (Throwable $e) { error_log('[PayHub] compliance count fallback: '.$e->getMessage()); $where_sql = str_replace(' AND is_deleted = 0','',$where_sql); $total_stmt = $db->query("SELECT COUNT(*) FROM users $where_sql"); $total_rows = $total_stmt->fetchColumn(); }
$total_pages = ceil($total_rows / $limit);

// Fetch compliance submissions matching filter
$stmt = $db->prepare("SELECT id, email, business_name, business_type, country, is_kyc_verified, created_at,
                      registration_number, rc_number, bn_number, tin, id_type, id_expiry_date, bvn,
                      residential_address, id_card_path, utility_bill_path, liveliness_path,
                      cac_cert_path, cac_form_path, memart_path, bn_cert_path, bn_form_path,
                      ngo_form_path, ngo_constitution_path, gov_auth_letter_path, gov_gazette_path,
                      business_address_proof_path, kyc_notes
                      FROM users $where_sql
                      ORDER BY created_at DESC LIMIT ? OFFSET ?");
try { $stmt->bindValue(1, $limit, PDO::PARAM_INT); $stmt->bindValue(2, $offset, PDO::PARAM_INT); $stmt->execute(); $pending = $stmt->fetchAll(); } catch (Throwable $e) { error_log('[PayHub] compliance fetch fallback: '.$e->getMessage()); $pending = []; $total_rows = 0; }

$compliancePageIds = array_values(array_map(static function (array $r): int {
    return (int)$r['id'];
}, $pending));

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden"
          x-data="complianceQueueController()">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <?php if (isset($error_msg) && $error_msg): ?>
                <div class="mb-6 p-4 bg-red-50 text-red-700 rounded-2xl border border-red-100 font-medium">
                    <?php echo htmlspecialchars($error_msg); ?>
                </div>
            <?php endif; ?>
            <?php if (isset($success_msg) && $success_msg): ?>
                <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium">
                    <?php echo $success_msg; ?>
                </div>
            <?php endif; ?>

            <div class="mb-8 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-slate-900 mb-2">Compliance Queue</h1>
                    <p class="text-slate-500">Review uploaded KYC documents and approve or reject applications</p>
                </div>
                <div class="flex items-center gap-2 bg-white p-1.5 rounded-2xl border border-slate-200 shadow-sm text-xs font-bold shrink-0">
                    <a href="?status_filter=2" class="px-3 py-1.5 rounded-xl transition-all <?php echo $status_filter === 2 ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-500 hover:text-slate-900'; ?>">Submitted (Review Queue)</a>
                    <a href="?status_filter=3" class="px-3 py-1.5 rounded-xl transition-all <?php echo $status_filter === 3 ? 'bg-rose-600 text-white shadow-sm' : 'text-slate-500 hover:text-slate-900'; ?>">Rejected</a>
                    <a href="?status_filter=1" class="px-3 py-1.5 rounded-xl transition-all <?php echo $status_filter === 1 ? 'bg-emerald-600 text-white shadow-sm' : 'text-slate-500 hover:text-slate-900'; ?>">Approved</a>
                    <a href="?status_filter=0" class="px-3 py-1.5 rounded-xl transition-all <?php echo $status_filter === 0 ? 'bg-slate-800 text-white shadow-sm' : 'text-slate-500 hover:text-slate-900'; ?>">Unsubmitted</a>
                </div>
            </div>

            <!-- Always-Visible Multi-Select & Bulk Delete Bar on Compliance Queue -->
            <?php if (!empty($pending)): ?>
            <div :class="selectedIds.length > 0 ? 'bg-slate-900 text-white border-slate-800 shadow-lg' : 'bg-white text-slate-800 border-slate-200 shadow-sm'"
                 class="mb-5 p-3.5 sm:p-4 rounded-2xl border transition-all flex flex-col lg:flex-row lg:items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-2.5">
                    <button type="button"
                            role="checkbox"
                            :aria-checked="areAllPageSelected ? 'true' : 'false'"
                            @click="toggleSelectPage(!areAllPageSelected)"
                            :class="selectedIds.length > 0 ? 'bg-white/10 hover:bg-white/15 text-white border-white/20' : 'bg-slate-50 hover:bg-indigo-50 text-slate-800 border-slate-300'"
                            class="inline-flex items-center gap-2.5 px-3 py-2 rounded-xl border text-xs font-extrabold transition-colors cursor-pointer">
                        <span class="w-4 h-4 rounded flex items-center justify-center border-2 transition-colors shrink-0"
                              :class="areAllPageSelected ? 'bg-indigo-600 border-indigo-600 text-white' : (selectedIds.length > 0 ? 'border-slate-300 bg-slate-800' : 'border-slate-400 bg-white')">
                            <svg x-show="areAllPageSelected" xmlns="http://www.w3.org/2000/svg" class="w-3 h-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                        </span>
                        <span x-text="areAllPageSelected ? ('Unselect Page (' + pageIds.length + ')') : ('Select Page (' + pageIds.length + ')')"></span>
                    </button>
                    <button type="button"
                            x-show="selectedIds.length > 0"
                            x-cloak
                            @click="clearSelection()"
                            class="px-3 py-2 rounded-xl bg-white/10 hover:bg-white/20 text-slate-200 text-xs font-bold transition-colors">
                        Clear Selection
                    </button>
                    <span class="text-xs font-bold px-2.5 py-1 rounded-full"
                          :class="selectedIds.length > 0 ? 'bg-indigo-500/25 border border-indigo-400/30 text-indigo-200' : 'bg-slate-100 text-slate-500'"
                          x-text="selectedIds.length > 0 ? (selectedIds.length + ' merchant(s) selected') : 'Tick checkboxes to select multiple merchants for bulk deletion'"></span>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button"
                            :disabled="selectedIds.length === 0"
                            @click="openBulkDelete('soft', selectedIds)"
                            :class="selectedIds.length > 0 ? 'bg-amber-500 hover:bg-amber-600 text-slate-950 shadow-sm cursor-pointer' : 'bg-slate-100 text-slate-400 border border-slate-200 cursor-not-allowed'"
                            class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all">
                        <span x-text="selectedIds.length > 0 ? ('Delete Selected (' + selectedIds.length + ')') : 'Delete Selected'"></span>
                    </button>
                    <button type="button"
                            :disabled="selectedIds.length === 0"
                            @click="openBulkDelete('permanent', selectedIds)"
                            :class="selectedIds.length > 0 ? 'bg-rose-600 hover:bg-rose-700 text-white shadow-sm cursor-pointer' : 'bg-rose-50/70 text-rose-300 border border-rose-200/70 cursor-not-allowed'"
                            class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all">
                        <span x-text="selectedIds.length > 0 ? ('Delete Permanently (' + selectedIds.length + ')') : 'Delete Permanently'"></span>
                    </button>
                    <button type="button"
                            :disabled="selectedIds.length === 0"
                            @click="openBulkDelete('permanent', selectedIds, true)"
                            :class="selectedIds.length > 0 ? 'bg-slate-950 hover:bg-black text-white border border-rose-500/50 shadow-md cursor-pointer' : 'bg-slate-800/40 text-slate-400 border border-slate-500 cursor-not-allowed'"
                            class="px-4 py-2 rounded-xl text-xs font-extrabold transition-all inline-flex items-center gap-1.5 border">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 text-rose-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                        <span x-text="selectedIds.length > 0 ? ('Delete Permanently & Block Domain/Device/IP (' + selectedIds.length + ')') : 'Delete Permanently & Block Domain/Device/IP'"></span>
                    </button>
                </div>
            </div>
            <?php endif; ?>

            <div class="bg-white rounded-3xl border border-slate-200 shadow-sm overflow-hidden">
                <div class="p-6 border-b border-slate-100 font-bold flex justify-between items-center">
                    <div>
                        <span>KYC Applications</span>
                        <p class="text-[10px] text-slate-400 font-normal">Page <?php echo $page; ?> of <?php echo max(1, $total_pages); ?></p>
                    </div>
                    <span class="text-xs font-normal text-slate-500"><?php echo $total_rows; ?> applications in current view</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left">
                        <thead>
                            <tr class="bg-slate-50/50">
                                <th class="pl-5 pr-3 py-4 w-24">
                                    <button type="button"
                                            role="checkbox"
                                            :aria-checked="areAllPageSelected ? 'true' : 'false'"
                                            @click="toggleSelectPage(!areAllPageSelected)"
                                            class="inline-flex items-center gap-2 text-xs font-bold text-slate-600 hover:text-indigo-700 uppercase cursor-pointer select-none">
                                        <span class="w-5 h-5 rounded-md border-2 flex items-center justify-center transition-all shadow-sm shrink-0"
                                              :class="areAllPageSelected ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-slate-400 hover:border-indigo-500'">
                                            <svg x-show="areAllPageSelected" xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                                        </span>
                                        <span>Select</span>
                                    </button>
                                </th>
                                <th class="px-4 sm:px-6 py-4 text-xs font-bold text-slate-500 uppercase">Merchant</th>
                                <th class="hidden sm:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">Business Type</th>
                                <th class="hidden md:table-cell px-6 py-4 text-xs font-bold text-slate-500 uppercase">Status</th>
                                <th class="px-4 sm:px-6 py-4 text-xs font-bold text-slate-500 uppercase">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($pending)): ?>
                                <tr>
                                    <td colspan="5" class="px-6 py-12 text-center text-slate-400 text-sm">
                                        No applications found for this filter status.
                                    </td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($pending as $m): ?>
                                <?php $rowMid = (int)$m['id']; ?>
                                <tr class="hover:bg-slate-50/30 transition-colors"
                                    :class="isSelected(<?php echo $rowMid; ?>) ? 'bg-indigo-50/50' : ''">
                                    <td class="pl-5 pr-3 py-4 align-middle">
                                        <button type="button"
                                                role="checkbox"
                                                :aria-checked="isSelected(<?php echo $rowMid; ?>) ? 'true' : 'false'"
                                                @click="toggleMerchantSelection(<?php echo $rowMid; ?>, $event)"
                                                class="inline-flex items-center gap-2 py-1 pr-2 rounded-lg focus:outline-none cursor-pointer select-none group">
                                            <span class="w-5 h-5 rounded-md border-2 flex items-center justify-center transition-all shadow-sm shrink-0"
                                                  :class="isSelected(<?php echo $rowMid; ?>) ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-slate-400 group-hover:border-indigo-500'">
                                                <svg x-show="isSelected(<?php echo $rowMid; ?>)" xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
                                            </span>
                                            <span class="text-[11px] font-bold"
                                                  :class="isSelected(<?php echo $rowMid; ?>) ? 'text-indigo-700' : 'text-slate-400 group-hover:text-slate-700'">#<?php echo $rowMid; ?></span>
                                        </button>
                                    </td>
                                    <td class="px-4 sm:px-6 py-4">
                                        <div class="font-bold text-slate-900 truncate max-w-[150px] sm:max-w-none"><?php echo htmlspecialchars($m['business_name'] ?: 'N/A'); ?></div>
                                        <div class="text-xs text-slate-500 truncate max-w-[150px] sm:max-w-none"><?php echo htmlspecialchars($m['email']); ?></div>
                                    </td>
                                    <td class="hidden sm:table-cell px-6 py-4 text-sm font-medium text-slate-700"><?php echo htmlspecialchars($m['business_type'] ?: 'Not selected'); ?></td>
                                    <td class="hidden md:table-cell px-6 py-4">
                                        <?php
                                            $st = (int)$m['is_kyc_verified'];
                                            $badge_class = 'bg-slate-100 text-slate-600';
                                            $badge_text = 'Pending';
                                            if ($st === 1) {
                                                $badge_class = 'bg-emerald-100 text-emerald-700';
                                                $badge_text = 'Approved';
                                            } elseif ($st === 2) {
                                                $badge_class = 'bg-indigo-100 text-indigo-700';
                                                $badge_text = 'Submitted';
                                            } elseif ($st === 3) {
                                                $badge_class = 'bg-rose-100 text-rose-700';
                                                $badge_text = 'Rejected';
                                            }
                                        ?>
                                        <span class="px-2 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider <?php echo $badge_class; ?>">
                                            <?php echo $badge_text; ?>
                                        </span>
                                    </td>
                                    <td class="px-6 py-4">
                                        <div class="inline-flex items-center gap-2">
                                            <button type="button" @click="openReview(<?php echo htmlspecialchars(json_encode($m), ENT_QUOTES, 'UTF-8'); ?>)" class="bg-indigo-600 text-white px-4 py-2 rounded-xl text-xs font-bold hover:bg-indigo-700 transition-colors">Review Docs</button>
                                            <button type="button"
                                                    @click="openBulkDelete('soft', [<?php echo $rowMid; ?>])"
                                                    title="Delete Merchant"
                                                    class="p-2 rounded-xl bg-slate-50 text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition-colors">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination UI -->
                <?php if ($total_pages > 1): ?>
                    <div class="p-6 border-t border-slate-100 flex items-center justify-between bg-slate-50/30">
                        <p class="text-xs text-slate-500">Showing <?php echo $offset + 1; ?> to <?php echo min($offset + $limit, $total_rows); ?> of <?php echo $total_rows; ?> entries</p>
                        <div class="flex gap-2">
                            <a href="?status_filter=<?php echo (int)$status_filter; ?>&page=<?php echo max(1, $page - 1); ?>" class="px-4 py-2 bg-white border border-slate-200 rounded-xl text-xs font-bold hover:bg-slate-50 transition-all <?php echo $page <= 1 ? 'opacity-50 pointer-events-none' : ''; ?>">Previous</a>
                            <a href="?status_filter=<?php echo (int)$status_filter; ?>&page=<?php echo min($total_pages, $page + 1); ?>" class="px-4 py-2 bg-white border border-slate-200 rounded-xl text-xs font-bold hover:bg-slate-50 transition-all <?php echo $page >= $total_pages ? 'opacity-50 pointer-events-none' : ''; ?>">Next</a>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Review Modal -->
        <div x-show="showReview" x-cloak class="fixed inset-0 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center z-[100] p-4">
            <div class="bg-white rounded-[2rem] w-full max-w-5xl overflow-hidden shadow-2xl border border-slate-200 flex flex-col h-[90vh]">
                <div class="p-6 border-b border-slate-100 flex justify-between items-center bg-slate-50/50">
                    <div>
                        <h3 class="font-bold text-slate-900 text-lg">KYC Document Review</h3>
                        <p class="text-xs text-slate-500" x-text="merchant.business_name"></p>
                    </div>
                    <button @click="showReview = false" class="p-2 text-slate-500 hover:text-slate-900 hover:bg-slate-100 rounded-full transition-all">
                        <i data-lucide="x" class="w-5 h-5"></i>
                    </button>
                </div>
                <div class="flex-1 overflow-y-auto p-8">
                    <div class="grid lg:grid-cols-3 gap-12">
                        <div class="lg:col-span-1 space-y-8">
                            <div>
                                <h4 class="text-[10px] font-bold text-slate-400 uppercase mb-4 tracking-widest">Business Information</h4>
                                <div class="space-y-4">
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">Business Type</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="merchant.business_type || 'N/A'"></p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">Country</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="merchant.country || 'Nigeria'"></p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">Registration / RC Number</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="merchant.registration_number || merchant.rc_number || 'N/A'"></p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">BN Number</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="merchant.bn_number || 'N/A'"></p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">TIN (Tax ID)</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="merchant.tin || 'N/A'"></p>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <h4 class="text-[10px] font-bold text-slate-400 uppercase mb-4 tracking-widest">Identification</h4>
                                <div class="space-y-4">
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">ID Type</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="merchant.id_type || 'N/A'"></p>
                                    </div>
                                    <div x-show="merchant.id_expiry_date">
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">ID Expiry</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="merchant.id_expiry_date"></p>
                                    </div>
                                    <div>
                                        <p class="text-[10px] font-bold text-slate-400 uppercase">BVN/NIN</p>
                                        <p class="text-sm font-bold text-slate-900" x-text="maskValue(merchant.bvn)"></p>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <h4 class="text-[10px] font-bold text-slate-400 uppercase mb-4 tracking-widest">Address</h4>
                                <p class="text-sm font-bold text-slate-900" x-text="merchant.residential_address || 'N/A'"></p>
                            </div>
                        </div>

                        <div class="lg:col-span-2 space-y-8" x-data="{ previewUrl: null }">
                            <h4 class="text-[10px] font-bold text-slate-400 uppercase mb-4 tracking-widest">Uploaded Documents</h4>
                            <div class="grid grid-cols-2 md:grid-cols-3 gap-6">
                                <template x-for="(doc, key) in {
                                    id_card_path: {label: 'Gov\'t ID', icon: 'credit-card'},
                                    utility_bill_path: {label: 'Utility Bill', icon: 'file-text'},
                                    liveliness_path: {label: 'Liveliness', icon: 'user'},
                                    cac_cert_path: {label: 'CAC Cert', icon: 'award'},
                                    cac_form_path: {label: 'CAC Form', icon: 'file-check'},
                                    memart_path: {label: 'MEMART', icon: 'book-open'},
                                    bn_cert_path: {label: 'BN Cert', icon: 'award'},
                                    bn_form_path: {label: 'BN Form', icon: 'file-check'},
                                    ngo_form_path: {label: 'NGO Form', icon: 'file-check'},
                                    ngo_constitution_path: {label: 'Constitution', icon: 'book-open'},
                                    gov_auth_letter_path: {label: 'Auth Letter', icon: 'mail'}
                                }" :key="key">
                                    <template x-if="merchant[key]">
                                        <div class="space-y-2">
                                            <div class="w-full aspect-square bg-slate-100 rounded-2xl border border-slate-200 overflow-hidden hover:ring-2 hover:ring-indigo-500 transition-all group relative shadow-sm flex flex-col items-center justify-center">
                                                <!-- Image Thumbnail -->
                                                <template x-if="merchant[key] && (merchant[key].match(/\.(jpg|jpeg|png|webp|jfif|pjpeg|pjp)$/i) || merchant[key].includes('liveliness'))">
                                                    <img :src="'../uploads/' + merchant[key]" class="w-full h-full object-cover cursor-pointer"
                                                         @click="previewUrl = '../uploads/' + merchant[key]"
                                                         @error="$event.target.src='https://placehold.co/400?text=Document+Error'">
                                                </template>
                                                <!-- PDF Icon -->
                                                <template x-if="merchant[key].match(/\.pdf$/i)">
                                                    <div class="flex flex-col items-center gap-2 cursor-pointer" @click="window.open('../uploads/' + merchant[key], '_blank')">
                                                        <i data-lucide="file-text" class="text-red-500 w-8 h-8"></i>
                                                        <span class="text-[8px] font-bold text-slate-400">PDF Document</span>
                                                    </div>
                                                </template>

                                                <div class="absolute inset-0 bg-indigo-900/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center pointer-events-none">
                                                    <span class="text-[10px] font-bold text-white uppercase">Click to Preview</span>
                                                </div>
                                            </div>
                                            <p class="text-[10px] font-bold text-slate-500 uppercase text-center" x-text="doc.label"></p>
                                        </div>
                                    </template>
                                </template>
                            </div>

                            <!-- Document Preview Modal (Inner) -->
                            <div x-show="previewUrl" x-cloak class="fixed inset-0 bg-slate-900/90 z-[110] flex items-center justify-center p-4 md:p-12">
                                <button @click="previewUrl = null" class="absolute top-6 right-6 text-white hover:text-slate-300">
                                    <i data-lucide="x" class="w-8 h-8"></i>
                                </button>
                                <img :src="previewUrl" class="max-w-full max-h-full object-contain rounded-xl shadow-2xl">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="p-8 border-t border-slate-100 bg-slate-50/50">
                    <form method="POST" id="kycForm">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="action" value="process_kyc">
                        <input type="hidden" name="merchant_id" :value="merchant.id">
                        <input type="hidden" name="status" id="kycStatus">
                        <div class="flex flex-col md:flex-row gap-6 items-end">
                            <div class="w-full md:w-32">
                                <label class="block text-[10px] font-bold text-slate-400 uppercase mb-2 tracking-widest">Security PIN</label>
                                <input type="password" name="security_pin" maxlength="4" pattern="\d{4}" required placeholder="0000" class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none text-center text-lg font-bold tracking-widest">
                            </div>
                            <div class="flex-1 w-full">
                                <label class="block text-[10px] font-bold text-slate-400 uppercase mb-2 tracking-widest">Admin Decision Notes</label>
                                <textarea name="notes" placeholder="Enter rejection reason or approval notes..." class="w-full px-4 py-3 bg-white border border-slate-200 rounded-xl focus:ring-2 focus:ring-indigo-500/20 outline-none h-20 text-sm"></textarea>
                            </div>
                            <div class="flex gap-2.5 shrink-0 flex-wrap sm:flex-nowrap">
                                <button type="button"
                                        :disabled="processing"
                                        @click="submitKYC(3)"
                                        title="Reject compliance submission and request resubmission"
                                        class="px-4 py-3 bg-red-50 text-red-600 border border-red-200 rounded-xl font-bold hover:bg-red-100 disabled:opacity-50 transition-all text-xs flex items-center gap-1.5">
                                    <span x-show="processing && document.getElementById('kycStatus').value == 3" class="w-3 h-3 border-2 border-red-600 border-t-transparent rounded-full animate-spin"></span>
                                    Reject Only
                                </button>
                                <button type="button"
                                        :disabled="processing"
                                        @click="submitKYC('reject_ban')"
                                        title="Reject submission, terminate &amp; permanently delete merchant account, ban merchant domain, ban registration computer/phone, and ban /24 IP pool"
                                        class="px-4 py-3 bg-slate-950 text-white border border-rose-500/60 rounded-xl font-extrabold hover:bg-black hover:border-rose-400 disabled:opacity-50 transition-all text-xs flex items-center gap-1.5 shadow-lg shadow-rose-950/20">
                                    <span x-show="processing && document.getElementById('kycStatus').value == 'reject_ban'" class="w-3 h-3 border-2 border-rose-400 border-t-transparent rounded-full animate-spin"></span>
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5 text-rose-400 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>
                                    Reject, Terminate &amp; Ban Domain / Device / IP Pool
                                </button>
                                <button type="button"
                                        :disabled="processing"
                                        @click="submitKYC(1)"
                                        class="px-5 py-3 bg-indigo-600 text-white rounded-xl font-bold hover:bg-indigo-700 disabled:opacity-50 transition-all shadow-lg shadow-indigo-100 text-xs flex items-center gap-1.5">
                                    <span x-show="processing && document.getElementById('kycStatus').value == 1" class="w-3 h-3 border-2 border-white border-t-transparent rounded-full animate-spin"></span>
                                    Approve KYC
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Bulk Delete + Anti-Fraud Block Modal on Compliance Queue -->
        <div x-show="showDeleteModal" x-cloak class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center z-[105] p-4 overflow-y-auto" @click.self="showDeleteModal = false">
            <div class="bg-white rounded-3xl w-full max-w-lg overflow-hidden shadow-2xl border border-slate-200 my-auto">
                <div class="px-6 py-5 border-b border-slate-100 flex justify-between items-center"
                     :class="deleteMode === 'permanent' ? 'bg-rose-950 text-white' : 'bg-slate-900 text-white'">
                    <div>
                        <h3 class="font-bold text-base leading-tight"
                            x-text="deleteMode === 'permanent' ? ('Permanently Purge ' + deleteTargetIds.length + ' Merchant(s)') : ('Delete ' + deleteTargetIds.length + ' Merchant(s)')"></h3>
                        <p class="text-[11px] text-slate-300">Protected by Admin 4-Digit Security PIN + 2FA Step-Up</p>
                    </div>
                    <button type="button" @click="showDeleteModal = false" class="p-2 text-slate-300 hover:text-white rounded-lg">
                        <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>
                <form method="POST" class="p-6 space-y-4">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" :value="deleteMode === 'permanent' ? 'bulk_permanent_delete' : 'bulk_soft_delete'">
                    <input type="hidden" name="merchant_ids" :value="deleteTargetIds.join(',')">

                    <div class="flex items-center justify-between p-3 rounded-2xl bg-slate-50 border border-slate-200 text-xs">
                        <span class="font-bold text-slate-700" x-text="deleteTargetIds.length + ' merchant(s) targeted'"></span>
                        <div class="inline-flex rounded-lg bg-slate-200/70 p-0.5 text-[11px] font-bold">
                            <button type="button" @click="deleteMode = 'soft'"
                                    :class="deleteMode === 'soft' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600'"
                                    class="px-2.5 py-1 rounded-md transition-all">Soft Delete</button>
                            <button type="button" @click="deleteMode = 'permanent'"
                                    :class="deleteMode === 'permanent' ? 'bg-rose-600 text-white shadow-sm' : 'text-slate-600'"
                                    class="px-2.5 py-1 rounded-md transition-all">Permanent Purge</button>
                        </div>
                    </div>

                    <div class="p-3 rounded-xl bg-slate-900 text-white border border-slate-800 space-y-2 text-xs">
                        <div class="flex items-start gap-2.5">
                            <div class="w-7 h-7 rounded-lg bg-rose-500/20 border border-rose-400/30 text-rose-300 flex items-center justify-center shrink-0">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/></svg>
                            </div>
                            <div>
                                <p class="text-[11px] font-extrabold uppercase tracking-wider text-rose-300">Delete & Block — System Will No Longer Access Website</p>
                                <p class="text-[11px] leading-relaxed text-slate-300 mt-1">Blocked merchants see <strong class="text-white">403 Forbidden</strong> — PayHub <strong class="text-white">will not load</strong> on their device, IP or domain, even in Incognito/VPN.</p>
                            </div>
                        </div>
                        <label class="flex items-center gap-2 p-2 rounded-lg bg-white/10 border border-white/10 cursor-pointer">
                            <input type="checkbox" :checked="compBanBlockDomain && compBanBlockDevice && compBanBlockIp" @change="toggleCompBlockAll($event.target.checked)" class="w-4 h-4 rounded">
                            <span class="font-bold text-white text-xs">Block Domain + Device + IP together (recommended)</span>
                        </label>
                    </div>
                    <div class="space-y-2.5 text-xs">
                        <label class="flex items-start gap-2.5 p-3 rounded-xl border cursor-pointer transition-all" :class="compBanBlockDomain ? 'bg-indigo-50 border-indigo-300' : 'bg-white border-slate-200 hover:bg-slate-50'">
                            <input type="checkbox" name="block_domain" value="1" x-model="compBanBlockDomain" class="mt-0.5 w-4 h-4 rounded">
                            <span><strong>Block custom email/webhook domain(s)</strong> — system will no longer access website from this domain <span class="text-rose-700 font-bold">(no new registrations)</span></span>
                        </label>
                        <label class="flex items-start gap-2.5 p-3 rounded-xl border cursor-pointer transition-all" :class="compBanBlockDevice ? 'bg-rose-50 border-rose-300' : 'bg-white border-slate-200 hover:bg-slate-50'">
                            <input type="checkbox" name="block_device" value="1" x-model="compBanBlockDevice" class="mt-0.5 w-4 h-4 rounded">
                            <span><strong>Block merchant device(s)</strong> — refuse to load PayHub on their hardware <span class="text-rose-700 font-bold">(system will no longer access website)</span></span>
                        </label>
                        <label class="flex items-start gap-2.5 p-3 rounded-xl border cursor-pointer transition-all" :class="compBanBlockIp ? 'bg-rose-50 border-rose-300' : 'bg-white border-slate-200 hover:bg-slate-50'">
                            <input type="checkbox" name="block_ip" value="1" x-model="compBanBlockIp" class="mt-0.5 w-4 h-4 rounded">
                            <span><strong>Block merchant IP address(es)</strong> <span class="text-rose-700 font-bold">(system will no longer access website — 403 Forbidden)</span></span>
                        </label>
                        <input type="text" name="ban_reason" maxlength="220" x-model="compBanReason" placeholder="Audit / block reason (optional) — e.g. Fraudulent KYC"
                               class="w-full px-3.5 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs outline-none focus:border-indigo-500">
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <div>
                            <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1">Admin 4-Digit Security PIN</label>
                            <input type="password" name="stepup_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="\u2022\u2022\u2022\u2022"
                                   class="w-full px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl text-center font-mono text-lg tracking-[0.5em] font-bold focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1">Google Authenticator / Email OTP (6 digits)</label>
                            <input type="text" name="stepup_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="000000"
                                   class="w-full px-3.5 py-2.5 bg-white border border-slate-200 rounded-xl text-center font-mono text-lg tracking-[0.5em] font-bold focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
                        </div>
                    </div>

                    <template x-if="deleteMode === 'permanent'">
                        <div class="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-900 text-xs space-y-2">
                            <p class="font-extrabold">IRREVERSIBLE PERMANENT PURGE</p>
                            <label class="flex items-center gap-2 font-bold cursor-pointer">
                                <input type="checkbox" name="confirm_irreversible" value="1" x-model="confirmIrreversible" required class="w-4 h-4 rounded">
                                <span>I confirm permanent deletion cannot be undone</span>
                            </label>
                        </div>
                    </template>

                    <div class="flex items-center gap-3 pt-1">
                        <button type="button" @click="showDeleteModal = false"
                                class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold text-sm hover:bg-slate-200">
                            Cancel
                        </button>
                        <button type="submit"
                                :disabled="deleteMode === 'permanent' && !confirmIrreversible"
                                :class="deleteMode === 'permanent' ? 'bg-rose-600 hover:bg-rose-700 disabled:opacity-50' : 'bg-slate-900 hover:bg-slate-800'"
                                class="flex-1 py-3 text-white rounded-xl font-bold text-sm shadow-lg">
                            <span x-text="deleteMode === 'permanent' ? ('Permanently Delete (' + deleteTargetIds.length + ')') : ('Delete (' + deleteTargetIds.length + ')')"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </main>
    <script>
        function complianceQueueController() {
            return {
                pageIds: <?php echo json_encode($compliancePageIds); ?>,
                selectedIds: [],
                lastToggledId: null,
                showDeleteModal: false,
                deleteMode: 'soft',
                deleteTargetIds: [],
                compBanBlockDomain: false,
                compBanBlockDevice: false,
                compBanBlockIp: false,
                compBanReason: '',
                confirmIrreversible: false,
                showReview: false,
                processing: false,
                merchant: {},

                get areAllPageSelected() {
                    if (this.pageIds.length === 0) return false;
                    for (let i = 0; i < this.pageIds.length; i++) {
                        if (!this.selectedIds.includes(this.pageIds[i])) return false;
                    }
                    return true;
                },

                isSelected(id) {
                    return this.selectedIds.includes(Number(id));
                },

                toggleMerchantSelection(id, ev) {
                    const numId = Number(id);
                    const willSelect = !this.selectedIds.includes(numId);
                    if (ev && ev.shiftKey && this.lastToggledId !== null && this.lastToggledId !== numId) {
                        const idxA = this.pageIds.indexOf(this.lastToggledId);
                        const idxB = this.pageIds.indexOf(numId);
                        if (idxA !== -1 && idxB !== -1) {
                            const range = this.pageIds.slice(Math.min(idxA, idxB), Math.max(idxA, idxB) + 1);
                            if (willSelect) {
                                this.selectedIds = Array.from(new Set([...this.selectedIds, ...range]));
                            } else {
                                const rm = new Set(range);
                                this.selectedIds = this.selectedIds.filter((x) => !rm.has(x));
                            }
                            this.lastToggledId = numId;
                            return;
                        }
                    }
                    if (willSelect) {
                        this.selectedIds = [...this.selectedIds, numId];
                    } else {
                        this.selectedIds = this.selectedIds.filter((x) => x !== numId);
                    }
                    this.lastToggledId = numId;
                },

                toggleSelectPage(checked) {
                    if (checked) {
                        this.selectedIds = Array.from(new Set([...this.selectedIds, ...this.pageIds]));
                    } else {
                        const rm = new Set(this.pageIds);
                        this.selectedIds = this.selectedIds.filter((x) => !rm.has(x));
                    }
                },

                clearSelection() {
                    this.selectedIds = [];
                    this.lastToggledId = null;
                },

                toggleCompBlockAll(checked) {
                    this.compBanBlockDomain = checked;
                    this.compBanBlockDevice = checked;
                    this.compBanBlockIp = checked;
                },

                openBulkDelete(mode, ids, blockAll = null) {
                    const clean = Array.from(new Set((ids || []).map((x) => Number(x)).filter((x) => x > 0)));
                    if (clean.length === 0) return;
                    this.deleteMode = mode === 'permanent' ? 'permanent' : 'soft';
                    this.deleteTargetIds = clean;
                    const shouldBlock = blockAll !== null ? !!blockAll : (this.deleteMode === 'permanent');
                    this.compBanBlockDomain = shouldBlock;
                    this.compBanBlockDevice = shouldBlock;
                    this.compBanBlockIp = shouldBlock;
                    this.compBanReason = '';
                    this.confirmIrreversible = false;
                    this.showDeleteModal = true;
                },

                maskValue(val) {
                    if (!val) return 'Not provided';
                    const s = String(val);
                    if (s.length <= 4) return s;
                    return '*'.repeat(s.length - 4) + s.slice(-4);
                },

                openReview(m) {
                    this.merchant = m;
                    this.showReview = true;
                    this.$nextTick(() => { if (typeof lucide !== 'undefined') lucide.createIcons(); });
                },

                submitKYC(status) {
                    if (status === 'reject_ban') {
                        const mName = this.merchant && this.merchant.business_name ? this.merchant.business_name : 'this merchant';
                        if (!confirm('Are you sure you want to REJECT, AUTOMATICALLY DELETE & BAN ' + mName + '?\n\n- Merchant account will be terminated and permanently deleted\n- Merchant domain will be banned from registration & access\n- Computer/phone devices used for registration will be banned\n- Pool of IPs (e.g. /24 subnet) will be banned\n\nThis action is irreversible.')) {
                            return;
                        }
                    }
                    this.processing = true;
                    document.getElementById('kycStatus').value = status;
                    const f = document.getElementById('kycForm');
                    if (typeof f.requestSubmit === 'function') {
                        f.requestSubmit();
                    } else {
                        f.submit();
                    }
                }
            };
        }
        window.complianceQueueController = complianceQueueController;

        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        });
    </script>
</body>
</html>