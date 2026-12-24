<?php
require_once __DIR__ . '/../func/bc-live-capture.php';
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");
include_once(__DIR__ . "/../func/bc-kyc-ai-analyzer.php");
include_once(__DIR__ . "/../func/bc-kyc-av-scanner.php");
include_once(__DIR__ . "/../func/bc-compliance-notifications.php");

/**
 * DGV7: Personal -> Business upgrade request (KYB).
 *
 * WHAT THIS PAGE DOES NOT DO
 *   It never sets account_type. Submitting only records a request (kyb_status = 1); a reviewer in
 *   bc-admin/BusinessKYB.php makes the decision. That ordering is the blueprint's requirement and
 *   it is why a user cannot self-promote to a business account.
 *
 * MONEY
 *   No fee is charged here. Account levels are strictly Personal and Business; Business upgrade
 *   requires KYB review and approval by an administrator in bc-admin/BusinessKYB.php.
 *
 * Auth: bc-config.php has already redirected anyone who is not signed in.
 */

$bc_upgrade_user   = $get_logged_user_details;
$bc_upgrade_vendor = (int)($bc_upgrade_user['vendor_id'] ?? 0);
$bc_upgrade_uid    = (int)($bc_upgrade_user['id'] ?? 0);
if (function_exists('isServiceEnabled') && !isServiceEnabled('business_upgrade', $bc_upgrade_vendor)) {
    header("Location: Dashboard.php");
    exit();
}

// Read this user's own row fresh: the session copy is not guaranteed to carry the kyb_* or kyc_* columns.
$bc_kyb_row = [];
$q_kyb_self = mysqli_query($connection_server, "SELECT account_type, kyb_status, kyb_business_name, kyb_registration_no,
        kyb_category, kyb_document, kyb_reference, kyb_note, kyb_submitted_at, kyb_reviewed_at,
        kyc_status, kyc_refresh_required, kyc_id_expiry, kyc_reject_reason, kyc_id_type,
        govt_id_card, kyc_face_image, proof_of_address, liveliness_video, liveliness_picture, bvn, nin
    FROM sas_users WHERE id='$bc_upgrade_uid' LIMIT 1");
if (!$q_kyb_self) {
    $q_kyb_self = mysqli_query($connection_server, "SELECT account_type, kyb_status, kyb_business_name, kyb_registration_no,
            kyb_category, kyb_document, kyb_reference, kyb_note, kyb_submitted_at, kyb_reviewed_at
        FROM sas_users WHERE id='$bc_upgrade_uid' LIMIT 1");
}
if ($q_kyb_self) $bc_kyb_row = mysqli_fetch_assoc($q_kyb_self) ?: [];

$bc_merged_user  = array_merge($bc_upgrade_user, $bc_kyb_row);
$bc_current_type = bc_fintech_account_type($bc_merged_user);
$bc_kyb_status   = (int)($bc_kyb_row['kyb_status'] ?? 0);
$bc_kyc_approved = function_exists('bc_kyc_approval_current') ? bc_kyc_approval_current($bc_merged_user) : ((int)($bc_merged_user['kyc_status'] ?? 0) === 2);
$bc_kyc_status   = (int)($bc_merged_user['kyc_status'] ?? 0);
$bc_kyc_settings = function_exists('bc_kyc_effective_statuses') ? bc_kyc_effective_statuses($connection_server, $bc_upgrade_vendor) : [];
$bc_enabled_checks = function_exists('bc_kyc_enabled_checks') ? bc_kyc_enabled_checks($connection_server, $bc_upgrade_vendor) : [];
$bc_kyc_still_needed = ($bc_enabled_checks && function_exists('bc_kyc_checks_pending'))
    ? bc_kyc_checks_pending($bc_merged_user, $bc_enabled_checks)
    : ((empty($bc_merged_user['govt_id_card']) && empty($bc_merged_user['kyc_api_verified'])) ? ['govt_id'] : []);
$bc_need_inline_kyc = (!$bc_kyc_approved && $bc_kyc_status !== 1);

$bc_kyb_policy = function_exists('bc_fintech_kyb_settings')
    ? bc_fintech_kyb_settings($bc_upgrade_vendor)
    : ['min_funding' => 0.0, 'funding_mode' => 'total_funding', 'allow_no_cac' => true];
$bc_funding_status = function_exists('bc_fintech_kyb_funding_status')
    ? bc_fintech_kyb_funding_status($bc_merged_user, $bc_upgrade_vendor)
    : ['required' => 0.0, 'current' => 0.0, 'shortfall' => 0.0, 'met' => true, 'mode' => 'total_funding'];
$bc_funding_met  = !empty($bc_funding_status['met']);
$bc_allow_no_cac = !empty($bc_kyb_policy['allow_no_cac']);
$bc_saved_sole_prop = ($bc_kyb_status === 1 || $bc_kyb_status === 3) && function_exists('bc_fintech_kyb_get_sole_prop_profile')
    ? bc_fintech_kyb_get_sole_prop_profile($bc_upgrade_vendor, $bc_upgrade_uid)
    : null;

$bc_message = '';
$bc_message_type = 'info';
// Re-render the form with what the user typed when validation fails; never re-fill on success.
$bc_old = [
    'registration_type'    => 'registered',
    'business_name'        => '',
    'registration_no'      => '',
    'category'             => '',
    'business_address'     => '',
    'business_description' => '',
    'alt_doc_type'         => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $bc_message = "Your upload exceeded the server's maximum request size (" . ini_get('post_max_size') . '). Please upload a smaller file (8MB max).';
    $bc_message_type = 'danger';
}

if (isset($_POST['submit_business_kyb'])) {
    bc_validate_csrf();
    if(bc_is_rate_limited('kyb_submit',(int)$bc_upgrade_vendor.':'.(int)$bc_upgrade_uid,5,300)){http_response_code(429);exit('Too many submission attempts. Please wait.');}
    if ($bc_current_type === 'business') {
        $bc_message = 'This account is not eligible for a business upgrade.';
        $bc_message_type = 'danger';
    } elseif ($bc_kyb_status === 1) {
        $bc_message = 'Your request is already under review.';
        $bc_message_type = 'warning';
    } elseif (!$bc_funding_met) {
        $bc_message = sprintf(
            'Stage 1 required: Please fund at least ₦%s (minimum ₦%s required) before submitting your Business Upgrade.',
            number_format((float)$bc_funding_status['shortfall'], 2),
            number_format((float)$bc_funding_status['required'], 2)
        );
        $bc_message_type = 'danger';
    } else {
        $posted_reg_type = trim((string)($_POST['registration_type'] ?? 'registered'));
        $reg_type = ($bc_allow_no_cac && $posted_reg_type === 'unregistered') ? 'unregistered' : 'registered';
        $bc_old = [
            'registration_type'    => $reg_type,
            'business_name'        => trim((string)($_POST['business_name'] ?? '')),
            'registration_no'      => trim((string)($_POST['registration_no'] ?? '')),
            'category'             => trim((string)($_POST['category'] ?? '')),
            'business_address'     => trim((string)($_POST['business_address'] ?? '')),
            'business_description' => trim((string)($_POST['business_description'] ?? '')),
            'alt_doc_type'         => trim((string)($_POST['alt_doc_type'] ?? '')),
        ];

        $precheck_ok = true;
        if ($reg_type === 'unregistered') {
            if (strlen($bc_old['business_address']) < 5) {
                $bc_message = 'Enter your business / operating address (at least 5 characters).';
                $bc_message_type = 'danger';
                $precheck_ok = false;
            } elseif (strlen($bc_old['business_description']) < 10) {
                $bc_message = 'Describe your business activities (at least 10 characters).';
                $bc_message_type = 'danger';
                $precheck_ok = false;
            }
        }

        // ── document upload ────────────────────────────────────────────────────
        $doc_filename = '';
        $upload_ok = false;
        if ($precheck_ok && !empty($_FILES['kyb_document']['name'])) {
            $upload_dir = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . "/uploads/kyb/";
            if (!is_dir($upload_dir)) @mkdir($upload_dir, 0755, true);

            // Registration documents are private evidence, exactly like KYC IDs: deny direct HTTP
            // access and serve them only through the authenticated reviewer.
            $htaccess_file = $upload_dir . '.htaccess';
            if (is_dir($upload_dir) && !file_exists($htaccess_file)) {
                @file_put_contents($htaccess_file, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
            }

            $tmp  = $_FILES['kyb_document']['tmp_name'];
            $err  = $_FILES['kyb_document']['error'] ?? UPLOAD_ERR_NO_FILE;
            $size = (int)($_FILES['kyb_document']['size'] ?? 0);
            $ext  = strtolower(pathinfo((string)$_FILES['kyb_document']['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                $bc_message = 'The document exceeds the server upload limit (' . ini_get('upload_max_filesize') . '). Please upload a smaller file.';
                $bc_message_type = 'danger';
            } elseif ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                $bc_message = 'The document did not upload. Please try again.';
                $bc_message_type = 'danger';
            } elseif ($size > 8 * 1024 * 1024) {
                $bc_message = 'The document must be 8MB or smaller.';
                $bc_message_type = 'danger';
            } elseif (!in_array($ext, $allowed, true)) {
                $bc_message = 'Upload a PDF or an image (jpg, png, webp).';
                $bc_message_type = 'danger';
            } elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && @getimagesize($tmp) === false) {
                // The extension is attacker-controlled, so confirm an image really is one.
                $bc_message = 'That file is not a valid image.';
                $bc_message_type = 'danger';
            } else {
                // Pre-upload Antivirus, Trojan & Blank-File Scanner BEFORE storing onto server
                $av_scan = bc_kyc_av_scan_upload($tmp, (string)$_FILES['kyb_document']['name'], $ext, [
                    'connection' => $connection_server,
                    'vendor_id'  => $bc_upgrade_vendor,
                    'user_id'    => $bc_upgrade_uid,
                    'doc_kind'   => 'kyb_document',
                ]);
                if (empty($av_scan['allowed'])) {
                    $bc_message = 'Security Scanner blocked this upload: ' . ($av_scan['reason'] ?? 'Invalid or blank file.');
                    $bc_message_type = 'danger';
                } else {
                    $doc_filename = 'kyb_' . $bc_upgrade_uid . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    if (move_uploaded_file($tmp, $upload_dir . $doc_filename)) {
                        $upload_ok = true;
                    } else {
                        $bc_message = 'Could not store the document. Please contact support.';
                        $bc_message_type = 'danger';
                    }
                }
            }
        } elseif ($precheck_ok && $reg_type === 'unregistered') {
            $doc_filename = 'NO-CAC-DECLARATION';
            $upload_ok = true;
        } elseif ($precheck_ok) {
            $bc_message = 'Upload your business registration document.';
            $bc_message_type = 'danger';
        }

        if ($upload_ok) {
            $inline_kyc_res = ['ok' => true, 'kyc_status' => $bc_kyc_status, 'changed' => false];
            if ($bc_need_inline_kyc && function_exists('bc_fintech_kyb_save_inline_kyc')) {
                $inline_kyc_res = bc_fintech_kyb_save_inline_kyc($connection_server, $bc_merged_user, $bc_upgrade_vendor, $_POST, $_FILES);
            }
            if (empty($inline_kyc_res['ok'])) {
                if ($doc_filename !== '' && $doc_filename !== 'NO-CAC-DECLARATION') @unlink(rtrim($_SERVER['DOCUMENT_ROOT'], '/') . "/uploads/kyb/" . $doc_filename);
                $bc_message = (string)($inline_kyc_res['message'] ?? 'Complete your personal KYC alongside your business upgrade request.');
                $bc_message_type = 'danger';
                // Refresh KYC status in case partial KYC documents were saved cleanly.
                $q_kref = mysqli_query($connection_server, "SELECT account_type, kyb_status, kyc_status, kyc_refresh_required, kyc_id_expiry, kyc_reject_reason, kyc_id_type, govt_id_card, kyc_face_image, proof_of_address, liveliness_video, liveliness_picture, bvn, nin FROM sas_users WHERE id='$bc_upgrade_uid' LIMIT 1");
                if ($q_kref && ($kr = mysqli_fetch_assoc($q_kref))) {
                    $bc_kyb_row = array_merge($bc_kyb_row, $kr);
                    $bc_merged_user = array_merge($bc_upgrade_user, $bc_kyb_row);
                    $bc_kyc_approved = function_exists('bc_kyc_approval_current') ? bc_kyc_approval_current($bc_merged_user) : ((int)($bc_merged_user['kyc_status'] ?? 0) === 2);
                    $bc_kyc_status = (int)($bc_merged_user['kyc_status'] ?? 0);
                    $bc_kyc_still_needed = ($bc_enabled_checks && function_exists('bc_kyc_checks_pending'))
                        ? bc_kyc_checks_pending($bc_merged_user, $bc_enabled_checks)
                        : ((empty($bc_merged_user['govt_id_card']) && empty($bc_merged_user['kyc_api_verified'])) ? ['govt_id'] : []);
                    $bc_need_inline_kyc = (!$bc_kyc_approved && $bc_kyc_status !== 1);
                }
            } else {
                $result = bc_fintech_kyb_submit($bc_upgrade_user, $bc_upgrade_vendor, [
                    'registration_type'    => $reg_type,
                    'business_name'        => $bc_old['business_name'],
                    'registration_no'      => $bc_old['registration_no'],
                    'category'             => $bc_old['category'],
                    'document'             => $doc_filename,
                    'business_address'     => $bc_old['business_address'],
                    'business_description' => $bc_old['business_description'],
                    'alt_doc_type'         => $bc_old['alt_doc_type'],
                ]);

                if ($result === true) {
                    // Run AI KYB Compliance Review & Document Rating for Admin Report (when AI is enabled)
                    $ai_gate = bc_kyc_is_ai_enabled($connection_server, $bc_upgrade_vendor);
                    $kyb_stored_path = ($doc_filename !== 'NO-CAC-DECLARATION')
                        ? (rtrim($_SERVER['DOCUMENT_ROOT'], '/') . "/uploads/kyb/" . basename($doc_filename))
                        : '';
                    $applicant_name = trim((string)($bc_upgrade_user['firstname'] ?? '') . ' ' . (string)($bc_upgrade_user['lastname'] ?? ''));
                    $kyb_ai_report = [];
                    if ($reg_type === 'unregistered') {
                        if (function_exists('bc_kyb_ai_store_report')) {
                            $kyb_ai_report = [
                                'status'         => 'sole_prop_manual',
                                'ai_status'      => 'kyb_review',
                                'recommendation' => 'Sole Proprietor (No CAC) — Manual Admin Review',
                                'reason'         => ($kyb_stored_path !== '')
                                    ? 'Sole Proprietor application with optional supporting document (' . ($bc_old['alt_doc_type'] !== '' ? $bc_old['alt_doc_type'] : 'Supporting file') . ') passed security scan.'
                                    : 'Sole Proprietor declaration submitted without CAC certificate. Verify Personal KYC and business activity details.',
                                'rating'         => (int)($av_scan['security_score'] ?? 85),
                                'grade'          => 'B',
                                'confidence'     => 0,
                                'av_scan'        => $av_scan ?? [],
                                'analyzed_at'    => date('Y-m-d H:i:s'),
                            ];
                            bc_kyb_ai_store_report($connection_server, $bc_upgrade_uid, $bc_upgrade_vendor, (string)($bc_upgrade_user['username'] ?? ''), $kyb_ai_report);
                        }
                    } elseif (!empty($ai_gate['enabled']) && $kyb_stored_path !== '' && is_file($kyb_stored_path)) {
                        $kyb_ai_report = bc_kyb_ai_analyze_document(
                            $kyb_stored_path,
                            $bc_old['business_name'],
                            $bc_old['registration_no'],
                            $bc_old['category'],
                            $applicant_name,
                            $av_scan ?? []
                        );
                        if (function_exists('bc_kyb_ai_store_report')) {
                            bc_kyb_ai_store_report($connection_server, $bc_upgrade_uid, $bc_upgrade_vendor, (string)($bc_upgrade_user['username'] ?? ''), $kyb_ai_report);
                        }
                    } elseif (function_exists('bc_kyb_ai_store_report')) {
                        // Record standard antivirus verification even when AI is disabled
                        $kyb_ai_report = [
                            'status'         => 'standard_scan',
                            'ai_status'      => 'kyb_review',
                            'recommendation' => 'Standard Antivirus Passed (AI Disabled)',
                            'reason'         => 'Document passed pre-upload antivirus & blank-file checks. Manual admin review required.',
                            'rating'         => (int)($av_scan['security_score'] ?? 90),
                            'grade'          => 'B',
                            'confidence'     => 0,
                            'av_scan'        => $av_scan ?? [],
                            'analyzed_at'    => date('Y-m-d H:i:s'),
                        ];
                        bc_kyb_ai_store_report($connection_server, $bc_upgrade_uid, $bc_upgrade_vendor, (string)($bc_upgrade_user['username'] ?? ''), $kyb_ai_report);
                    }

                    bc_compliance_notify_event($connection_server, 'user_kyb_submitted', [
                        'vendor_id'       => $bc_upgrade_vendor,
                        'user'            => $bc_upgrade_user,
                        'business_name'   => $bc_old['business_name'],
                        'registration_no' => ($reg_type === 'unregistered' ? 'NO-CAC' : $bc_old['registration_no']),
                        'ai_report'       => $kyb_ai_report,
                    ]);

                    // Re-read so the page shows the new state immediately.
                    $q_refresh = mysqli_query($connection_server, "SELECT account_type, kyb_status, kyb_business_name, kyb_registration_no,
                            kyb_category, kyb_document, kyb_reference, kyb_note, kyb_submitted_at, kyb_reviewed_at,
                            kyc_status, kyc_refresh_required, kyc_id_expiry, kyc_reject_reason, kyc_id_type,
                            govt_id_card, kyc_face_image, proof_of_address, liveliness_video, liveliness_picture, bvn, nin
                        FROM sas_users WHERE id='$bc_upgrade_uid' LIMIT 1");
                    if ($q_refresh) $bc_kyb_row = mysqli_fetch_assoc($q_refresh) ?: $bc_kyb_row;
                    $bc_merged_user  = array_merge($bc_upgrade_user, $bc_kyb_row);
                    $bc_kyb_status   = (int)($bc_kyb_row['kyb_status'] ?? 1);
                    $bc_kyc_approved = function_exists('bc_kyc_approval_current') ? bc_kyc_approval_current($bc_merged_user) : ((int)($bc_merged_user['kyc_status'] ?? 0) === 2);
                    $bc_kyc_status   = (int)($bc_merged_user['kyc_status'] ?? 0);
                    $bc_need_inline_kyc = (!$bc_kyc_approved && $bc_kyc_status !== 1);
                    $bc_saved_sole_prop = ($reg_type === 'unregistered' && function_exists('bc_fintech_kyb_get_sole_prop_profile'))
                        ? bc_fintech_kyb_get_sole_prop_profile($bc_upgrade_vendor, $bc_upgrade_uid)
                        : null;
                    $bc_old = [
                        'registration_type'    => 'registered',
                        'business_name'        => '',
                        'registration_no'      => '',
                        'category'             => '',
                        'business_address'     => '',
                        'business_description' => '',
                        'alt_doc_type'         => '',
                    ];
                    $bc_message = !empty($inline_kyc_res['changed'])
                        ? 'Your personal KYC and business upgrade request passed security checks and have been submitted for review.'
                        : 'Your business upgrade request has passed security scanning and been submitted for review.';
                    $bc_message_type = 'success';
                } else {
                    // Validation failed: remove the orphaned file so retries do not litter the folder.
                    if ($doc_filename !== '' && $doc_filename !== 'NO-CAC-DECLARATION') @unlink(rtrim($_SERVER['DOCUMENT_ROOT'], '/') . "/uploads/kyb/" . $doc_filename);
                    $bc_message = is_string($result) ? $result : 'Could not save the request.';
                    $bc_message_type = 'danger';
                }
            }
        }
    }
}

$bc_categories = bc_fintech_kyb_categories();
$bc_kyb_badges = [0 => 'secondary', 1 => 'warning', 2 => 'success', 3 => 'danger'];
$bc_kyb_badge  = $bc_kyb_badges[$bc_kyb_status] ?? 'secondary';
$bc_show_form  = ($bc_current_type === 'personal' && ($bc_kyb_status === 0 || $bc_kyb_status === 3));
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Business Upgrade | " . ($get_all_site_details["site_title"] ?? 'Account'));
?>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "BUSINESS ACCOUNT UPGRADE", "crumb" => "Home / Business Upgrade")); ?>

<section class="section">
  <div class="row g-4">

    <div class="col-lg-4">
      <div class="card upgrade-card p-4 text-center">
        <div class="mb-3">
          <?php if ($bc_current_type === 'business'): ?>
            <i class="bi bi-briefcase-fill text-success display-1"></i>
            <h4 class="fw-bold mt-2">Business account</h4>
            <p class="text-muted small mb-0">Web-only access to developer tools, invoicing, POS and cross-border payouts.</p>
          <?php elseif ($bc_kyb_status === 1): ?>
            <i class="bi bi-hourglass-split text-warning display-1"></i>
            <h4 class="fw-bold mt-2">Under review</h4>
            <p class="text-muted small mb-0">A reviewer is checking your registration document.</p>
          <?php elseif ($bc_kyb_status === 3): ?>
            <i class="bi bi-x-octagon text-danger display-1"></i>
            <h4 class="fw-bold mt-2">Not approved</h4>
            <p class="text-muted small mb-0">Correct the details below and submit again.</p>
          <?php else: ?>
            <i class="bi bi-person-badge text-secondary display-1"></i>
            <h4 class="fw-bold mt-2">Personal account</h4>
            <p class="text-muted small mb-0">Individual services and the mobile apps.</p>
          <?php endif; ?>
        </div>
        <span class="badge bg-<?php echo $bc_kyb_badge; ?> bg-opacity-10 text-<?php echo $bc_kyb_badge; ?> py-2">
          Business verification: <?php echo htmlspecialchars(bc_fintech_kyb_status_label($bc_kyb_status)); ?>
        </span>
        <?php
          $bc_kyc_badge_cls = $bc_kyc_approved ? 'success' : ($bc_kyc_status === 1 ? 'warning' : ($bc_kyc_status === 3 ? 'danger' : 'secondary'));
          $bc_kyc_badge_txt = $bc_kyc_approved ? 'Verified' : ($bc_kyc_status === 1 ? 'Under review' : ($bc_kyc_status === 3 ? 'Needs attention' : 'Not completed'));
        ?>
        <div class="mt-2">
          <span class="badge bg-<?php echo $bc_kyc_badge_cls; ?> bg-opacity-10 text-<?php echo $bc_kyc_badge_cls; ?> py-2">
            Personal KYC: <?php echo htmlspecialchars($bc_kyc_badge_txt); ?>
          </span>
        </div>
        <?php if (!empty($bc_kyb_row['kyb_reference'])): ?>
          <div class="small text-muted mt-3">Reference<br><code><?php echo htmlspecialchars($bc_kyb_row['kyb_reference']); ?></code></div>
        <?php endif; ?>
      </div>

      <div class="card upgrade-card p-4 mt-4">
        <h6 class="fw-bold mb-3">What changes</h6>
        <ul class="small text-muted ps-3 mb-0">
          <li class="mb-2">Unlocks invoicing, POS, bulk payouts and cross-border tools.</li>
          <li class="mb-2">Developer API docs become available; verify your domain on the API page to unlock your API key and webhooks.</li>
          <li class="mb-2">Business accounts are used on the <strong>website only</strong>; the mobile apps stay personal.</li>
          <li>Your pricing level is not changed by this upgrade.</li>
        </ul>
      </div>
    </div>

    <div class="col-lg-8">
      <div class="card upgrade-card p-4">
        <h5 class="fw-bold mb-1">Upgrade to a Business account</h5>
        <p class="text-muted small mb-3">
          <?php if ($bc_allow_no_cac): ?>
            For registered companies and sole proprietors. Complete the stages below so an administrator can review and approve your upgrade.
          <?php else: ?>
            Business accounts are for registered companies. Complete the stages below and upload your registration document for review.
          <?php endif; ?>
        </p>

        <?php if ($bc_current_type !== 'business'): ?>
          <?php
            $s1_done = $bc_funding_met;
            $s2_done = ($bc_kyb_status === 1 || $bc_kyb_status === 2);
            $s3_done = ($bc_kyb_status === 2);
            $s3_active = ($bc_kyb_status === 1);
            $s2_active = ($s1_done && !$s2_done);
            $s1_active = (!$s1_done);
          ?>
          <div class="row g-2 mb-4">
            <div class="col-md-4">
              <div class="p-2 px-3 rounded-3 border <?php echo $s1_done ? 'border-success bg-success bg-opacity-10' : ($s1_active ? 'border-primary bg-primary bg-opacity-10' : 'bg-light'); ?>">
                <div class="d-flex justify-content-between align-items-center">
                  <span class="small fw-bold">1. Fund Wallet</span>
                  <span class="badge <?php echo $s1_done ? 'bg-success' : 'bg-primary'; ?>"><?php echo $s1_done ? 'Done' : 'Required'; ?></span>
                </div>
                <div class="text-muted" style="font-size:11px;">
                  <?php if ((float)$bc_funding_status['required'] > 0): ?>
                    Min ₦<?php echo number_format((float)$bc_funding_status['required'], 2); ?>
                  <?php else: ?>
                    No minimum required
                  <?php endif; ?>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="p-2 px-3 rounded-3 border <?php echo $s2_done ? 'border-success bg-success bg-opacity-10' : ($s2_active ? 'border-primary bg-primary bg-opacity-10' : 'bg-light opacity-75'); ?>">
                <div class="d-flex justify-content-between align-items-center">
                  <span class="small fw-bold">2. KYC &amp; KYB</span>
                  <span class="badge <?php echo $s2_done ? 'bg-success' : ($s2_active ? 'bg-primary' : 'bg-secondary'); ?>"><?php echo $s2_done ? 'Submitted' : ($s2_active ? 'Active' : 'Locked'); ?></span>
                </div>
                <div class="text-muted" style="font-size:11px;">Personal ID &amp; business info</div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="p-2 px-3 rounded-3 border <?php echo $s3_done ? 'border-success bg-success bg-opacity-10' : ($s3_active ? 'border-warning bg-warning bg-opacity-10' : 'bg-light opacity-75'); ?>">
                <div class="d-flex justify-content-between align-items-center">
                  <span class="small fw-bold">3. Admin Review</span>
                  <span class="badge <?php echo $s3_done ? 'bg-success' : ($s3_active ? 'bg-warning text-dark' : 'bg-secondary'); ?>"><?php echo $s3_done ? 'Approved' : ($s3_active ? 'Pending' : 'Waiting'); ?></span>
                </div>
                <div class="text-muted" style="font-size:11px;">Account activation</div>
              </div>
            </div>
          </div>
        <?php endif; ?>

        <?php if ($bc_message !== ''): ?>
          <div class="alert alert-<?php echo htmlspecialchars($bc_message_type); ?> py-2 small" role="alert">
            <?php echo htmlspecialchars($bc_message); ?>
          </div>
        <?php endif; ?>

        <?php if ($bc_current_type === 'business'): ?>
          <?php
            $bc_domain_ok = function_exists('bc_api_domain_is_verified') && bc_api_domain_is_verified($bc_merged_user);
            $bc_api_active = ((int)($bc_merged_user['api_status'] ?? 0) === 1);
          ?>
          <div class="alert alert-success small mb-0">
            <div>This account is already a business account. Your merchant tools and developer dashboard are on the website.</div>
            <?php if (!function_exists('isServiceEnabled') || isServiceEnabled('developer_api', $bc_upgrade_vendor)): ?>
              <?php if ($bc_domain_ok && $bc_api_active): ?>
                <div class="mt-2 text-success fw-semibold"><i class="bi bi-patch-check-fill me-1"></i>Domain verified (<?php echo htmlspecialchars((string)($bc_merged_user['api_domain'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>) — API Key unlocked.</div>
                <div class="mt-2">
                  <a href="APIDocs.php#authentication" class="btn btn-primary btn-sm rounded-pill px-3 fw-bold"><i class="bi bi-braces me-1"></i>Open API Documentation</a>
                </div>
              <?php elseif (!$bc_domain_ok): ?>
                <div class="mt-2 text-dark fw-semibold"><i class="bi bi-globe me-1"></i>Next step: Verify your business domain on the API Documentation page to unlock your Private API Key.</div>
                <div class="mt-2">
                  <a href="APIDocs.php#authentication" class="btn btn-dark btn-sm rounded-pill px-3 fw-bold"><i class="bi bi-shield-lock me-1"></i>Verify Domain &amp; Unlock API Key</a>
                </div>
              <?php else: ?>
                <div class="mt-2">
                  <a href="APIDocs.php#authentication" class="btn btn-primary btn-sm rounded-pill px-3 fw-bold"><i class="bi bi-braces me-1"></i>Open API Documentation</a>
                </div>
              <?php endif; ?>
            <?php endif; ?>
          </div>

        <?php elseif ($bc_kyb_status === 1): ?>
          <?php if (!$bc_kyc_approved): ?>
            <?php if ($bc_kyc_status === 1): ?>
              <div class="alert alert-info small mb-3">
                <strong>Personal KYC under review:</strong> Your personal KYC documents have been submitted. An administrator will approve your personal KYC first, then approve your Business upgrade.
              </div>
            <?php else: ?>
              <div class="alert alert-danger small mb-3">
                <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Action required: Complete your Personal KYC</div>
                <div>
                  Your business registration has been received, but personal identity verification (KYC) must be completed and approved before an administrator can approve your Business upgrade.
                  <?php if ($bc_kyc_status === 3 && !empty($bc_kyb_row['kyc_reject_reason'])): ?>
                    <div class="mt-1"><strong>KYC note:</strong> <?php echo htmlspecialchars((string)$bc_kyb_row['kyc_reject_reason']); ?></div>
                  <?php endif; ?>
                </div>
                <div class="mt-2">
                  <a href="KYCVerification.php?next=BusinessUpgrade.php" class="btn btn-danger btn-sm rounded-pill px-3 fw-bold">
                    Complete Personal KYC Now &rarr;
                  </a>
                </div>
              </div>
            <?php endif; ?>
          <?php endif; ?>
          <div class="alert alert-warning small mb-2">
            Your request for <strong><?php echo htmlspecialchars((string)($bc_kyb_row['kyb_business_name'] ?? 'your business')); ?></strong>
            is under review.
          </div>
          <?php
            $is_pending_no_cac = (strpos((string)($bc_kyb_row['kyb_registration_no'] ?? ''), 'NO-CAC') === 0 || (string)($bc_kyb_row['kyb_document'] ?? '') === 'NO-CAC-DECLARATION');
          ?>
          <table class="table table-sm small mb-0">
            <tr><th class="text-muted fw-normal" style="width:45%">Submitted</th><td><?php echo htmlspecialchars((string)($bc_kyb_row['kyb_submitted_at'] ?? '—')); ?></td></tr>
            <tr><th class="text-muted fw-normal">Registration type</th><td><?php echo $is_pending_no_cac ? 'Sole Proprietor (No CAC)' : 'Registered Business (CAC)'; ?></td></tr>
            <?php if (!$is_pending_no_cac): ?>
              <tr><th class="text-muted fw-normal">Registration number</th><td><?php echo htmlspecialchars((string)($bc_kyb_row['kyb_registration_no'] ?? '—')); ?></td></tr>
            <?php endif; ?>
            <tr><th class="text-muted fw-normal">Category</th><td><?php echo htmlspecialchars($bc_categories[$bc_kyb_row['kyb_category'] ?? ''] ?? '—'); ?></td></tr>
            <?php if ($is_pending_no_cac && is_array($bc_saved_sole_prop)): ?>
              <tr><th class="text-muted fw-normal">Operating address</th><td><?php echo htmlspecialchars((string)($bc_saved_sole_prop['business_address'] ?? '—')); ?></td></tr>
              <tr><th class="text-muted fw-normal">Business activities</th><td><?php echo htmlspecialchars((string)($bc_saved_sole_prop['business_description'] ?? '—')); ?></td></tr>
            <?php endif; ?>
            <tr>
              <th class="text-muted fw-normal">Document</th>
              <td>
                <?php if (($bc_kyb_row['kyb_document'] ?? '') === 'NO-CAC-DECLARATION'): ?>
                  Sole Proprietor Declaration (No CAC)
                <?php else: ?>
                  <?php echo !empty($bc_kyb_row['kyb_document']) ? 'Received' : 'Missing'; ?>
                <?php endif; ?>
              </td>
            </tr>
          </table>
          <p class="small text-muted mt-3 mb-0">Your account stays personal until the review is complete. No fee has been charged.</p>

        <?php elseif ($bc_kyb_status === 2): ?>
          <div class="alert alert-success small mb-0">
            <div>Your business has been approved. Business features are available on the website.</div>
            <?php if (!function_exists('isServiceEnabled') || isServiceEnabled('developer_api', $bc_upgrade_vendor)): ?>
              <div class="mt-2">
                <a href="APIDocs.php" class="btn btn-primary btn-sm rounded-pill px-3 fw-bold"><i class="bi bi-braces me-1"></i>Open API Documentation</a>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ($bc_kyb_status === 3): ?>
          <div class="alert alert-danger small">
            Your previous request was not approved.
            <?php if (!empty($bc_kyb_row['kyb_note'])): ?>
              <div class="mt-2"><strong>Reason:</strong> <?php echo htmlspecialchars($bc_kyb_row['kyb_note']); ?></div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if ($bc_show_form && !$bc_funding_met): ?>
          <?php
            $fund_shortfall = max(1, (float)$bc_funding_status['shortfall']);
            $fund_mode_label = (($bc_funding_status['mode'] ?? '') === 'current_balance') ? 'Current wallet balance' : 'Total confirmed wallet funding';
            $fund_url = 'Fund.php?amount=' . urlencode(number_format($fund_shortfall, 2, '.', '')) . '&next=BusinessUpgrade.php';
          ?>
          <div class="border border-primary rounded-4 p-4 bg-primary bg-opacity-10 mt-2">
            <div class="d-flex align-items-center gap-2 mb-2">
              <i class="bi bi-wallet2 text-primary fs-4"></i>
              <h6 class="fw-bold mb-0">Stage 1: Fund Your Wallet to Unlock Business Upgrade</h6>
            </div>
            <p class="small text-muted mb-3">
              A minimum wallet funding of <strong>₦<?php echo number_format((float)$bc_funding_status['required'], 2); ?></strong> is required before submitting your Personal KYC &amp; Business KYB upgrade request. This money stays in your wallet for your transactions.
            </p>
            <div class="row g-2 mb-3">
              <div class="col-sm-4">
                <div class="bg-white rounded-3 p-2 px-3 border">
                  <div class="text-muted" style="font-size:11px;">Required Minimum</div>
                  <div class="fw-bold">₦<?php echo number_format((float)$bc_funding_status['required'], 2); ?></div>
                </div>
              </div>
              <div class="col-sm-4">
                <div class="bg-white rounded-3 p-2 px-3 border">
                  <div class="text-muted" style="font-size:11px;"><?php echo htmlspecialchars($fund_mode_label); ?></div>
                  <div class="fw-bold">₦<?php echo number_format((float)$bc_funding_status['current'], 2); ?></div>
                </div>
              </div>
              <div class="col-sm-4">
                <div class="bg-white rounded-3 p-2 px-3 border">
                  <div class="text-muted" style="font-size:11px;">Remaining to Fund</div>
                  <div class="fw-bold text-primary">₦<?php echo number_format((float)$bc_funding_status['shortfall'], 2); ?></div>
                </div>
              </div>
            </div>
            <a href="<?php echo htmlspecialchars($fund_url); ?>" class="btn btn-primary rounded-pill px-4 fw-bold">
              Fund ₦<?php echo number_format($fund_shortfall, 2); ?> Now &amp; Continue &rarr;
            </a>
            <div class="small text-muted mt-2">
              Once your payment confirms, you will be returned here automatically to complete Stage 2.
            </div>
          </div>
        <?php elseif ($bc_show_form): ?>
          <?php if ((float)$bc_funding_status['required'] > 0): ?>
            <div class="alert alert-success small py-2 mb-2">
              <i class="bi bi-check-circle-fill me-1"></i>Stage 1 complete: Wallet funding requirement (₦<?php echo number_format((float)$bc_funding_status['required'], 2); ?>) satisfied.
            </div>
          <?php endif; ?>
          <?php if ($bc_kyc_approved): ?>
            <div class="alert alert-success small py-2 mb-3">
              <i class="bi bi-patch-check-fill me-1"></i>Personal KYC verified — complete your business details below.
            </div>
          <?php elseif ($bc_kyc_status === 1): ?>
            <div class="alert alert-warning small py-2 mb-3">
              <i class="bi bi-clock-history me-1"></i>Personal KYC is already submitted and awaiting review — complete your business details below so both can be reviewed.
            </div>
          <?php else: ?>
            <div class="alert alert-info small py-2 mb-3">
              <i class="bi bi-shield-check me-1"></i><strong>Personal KYC + Business KYB together:</strong> Approved personal KYC is required for a Business account. Complete your personal verification and business registration together below so your upgrade can be approved without delay.
              <?php if ($bc_kyc_status === 3 && !empty($bc_kyb_row['kyc_reject_reason'])): ?>
                <div class="mt-1 text-danger"><strong>Previous KYC note:</strong> <?php echo htmlspecialchars((string)$bc_kyb_row['kyc_reject_reason']); ?></div>
              <?php endif; ?>
            </div>
          <?php endif; ?>
          <form method="post" action="" enctype="multipart/form-data" class="mt-2" data-kyc-wizard="kyb"><?php echo bc_csrf_field(); ?>
            <?php if ($bc_need_inline_kyc): ?>
              <?php
                $need_bvn     = in_array('bvn', $bc_kyc_still_needed, true);
                $need_nin     = in_array('nin', $bc_kyc_still_needed, true);
                $show_bvn_nin = $need_bvn || $need_nin;
                $need_govt_id = in_array('govt_id', $bc_kyc_still_needed, true);
                $need_selfie  = in_array('liveliness_picture', $bc_kyc_still_needed, true);
                $need_poa     = in_array('proof_of_address', $bc_kyc_still_needed, true);
                $need_video   = in_array('liveliness_video', $bc_kyc_still_needed, true);
                $GLOBALS['bc_live_capture_required_fields'] = [
                    'selfie'           => $need_selfie,
                    'liveliness_video' => $need_video,
                ];
              ?>
              <?php if ($show_bvn_nin): ?>
              <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="kyc_id_number" data-step-label="Personal BVN / NIN">
                <div class="row g-3">
                  <?php if ($need_bvn): ?>
                  <div class="<?php echo $need_nin ? 'col-md-6' : 'col-12'; ?>">
                    <label class="form-label small fw-bold" for="kyc_bvn">11-DIGIT BVN</label>
                    <input id="kyc_bvn" name="kyc_bvn" type="text" maxlength="11" inputmode="numeric" pattern="[0-9]{10,11}" class="form-control" placeholder="Enter 11-digit BVN" required />
                  </div>
                  <?php endif; ?>
                  <?php if ($need_nin): ?>
                  <div class="<?php echo $need_bvn ? 'col-md-6' : 'col-12'; ?>">
                    <label class="form-label small fw-bold" for="kyc_nin">11-DIGIT NIN</label>
                    <input id="kyc_nin" name="kyc_nin" type="text" maxlength="11" inputmode="numeric" pattern="[0-9]{10,11}" class="form-control" placeholder="Enter 11-digit NIN" required />
                  </div>
                  <?php endif; ?>
                </div>
                <div class="mt-3 text-end">
                  <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-4 fw-bold" data-step-next>Continue &rarr;</button>
                </div>
              </div>
              <?php endif; ?>

              <?php if ($need_govt_id): ?>
              <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="govt_id" data-step-label="Personal Government ID">
                <div class="row g-3">
                  <div class="col-md-4">
                    <label class="form-label small fw-bold" for="doc_type">PERSONAL ID TYPE</label>
                    <select id="doc_type" name="doc_type" class="form-select" required>
                      <option value="">Select...</option>
                      <?php foreach (['BVN', 'NIN', 'Passport', "Driver's Licence", "Voter's Card", 'National ID'] as $dt): ?>
                        <option value="<?php echo htmlspecialchars($dt); ?>" <?php echo (($bc_merged_user['kyc_id_type'] ?? '') === $dt) ? 'selected' : ''; ?>><?php echo htmlspecialchars($dt); ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="col-md-8">
                    <label class="form-label small fw-bold" for="govt_id">GOVERNMENT ID (PHOTO OR PDF, MAX 8MB)</label>
                    <input id="govt_id" name="govt_id" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control" required />
                  </div>
                </div>
              </div>
              <?php endif; ?>

              <?php if ($need_selfie): ?>
              <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="selfie" data-step-label="Personal Live Selfie">
                <label class="form-label small fw-bold">PERSONAL LIVE PHOTO (SELFIE)</label>
                <?php bc_live_capture_widget('selfie'); ?>
              </div>
              <?php endif; ?>

              <?php if ($need_poa): ?>
              <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="proof_of_address" data-step-label="Proof of Address">
                <label class="form-label small fw-bold" for="proof_of_address">PROOF OF ADDRESS (UTILITY BILL / STATEMENT, MAX 8MB)</label>
                <input id="proof_of_address" name="proof_of_address" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control" required />
              </div>
              <?php endif; ?>

              <?php if ($need_video): ?>
              <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="liveliness_video" data-step-label="Personal Live Video">
                <label class="form-label small fw-bold">PERSONAL LIVELINESS VIDEO (SAY &ldquo;HI&rdquo;)</label>
                <?php bc_live_capture_widget('liveliness_video', true); ?>
              </div>
              <?php endif; ?>
            <?php endif; ?>

            <?php
              $is_unreg_old = ($bc_allow_no_cac && ($bc_old['registration_type'] ?? 'registered') === 'unregistered');
            ?>
            <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="business_details" data-step-label="Business Details">
              <?php if ($bc_allow_no_cac): ?>
              <div class="mb-3">
                <label class="form-label small fw-bold d-block">BUSINESS REGISTRATION STATUS</label>
                <div class="row g-2">
                  <div class="col-md-6">
                    <label class="border rounded-3 p-2 px-3 d-flex align-items-start gap-2 w-100 cursor-pointer bg-light">
                      <input type="radio" name="registration_type" value="registered" class="form-check-input mt-1" <?php echo !$is_unreg_old ? 'checked' : ''; ?>>
                      <span>
                        <span class="fw-bold small d-block">Registered Business (CAC)</span>
                        <span class="text-muted" style="font-size:11px;">I have a CAC / RC / BN number &amp; certificate.</span>
                      </span>
                    </label>
                  </div>
                  <div class="col-md-6">
                    <label class="border rounded-3 p-2 px-3 d-flex align-items-start gap-2 w-100 cursor-pointer bg-light">
                      <input type="radio" name="registration_type" value="unregistered" class="form-check-input mt-1" <?php echo $is_unreg_old ? 'checked' : ''; ?>>
                      <span>
                        <span class="fw-bold small d-block">Sole Proprietor (No CAC)</span>
                        <span class="text-muted" style="font-size:11px;">Trading without CAC registration yet.</span>
                      </span>
                    </label>
                  </div>
                </div>
              </div>
              <?php else: ?>
                <input type="hidden" name="registration_type" value="registered" />
              <?php endif; ?>

              <div class="row g-3">
                <div class="col-md-7" id="wrap_business_name">
                  <label class="form-label" for="business_name" id="lbl_business_name"><?php echo $is_unreg_old ? 'BUSINESS / TRADING NAME' : 'REGISTERED BUSINESS NAME'; ?></label>
                  <input id="business_name" name="business_name" type="text" maxlength="200" required class="form-control"
                         placeholder="<?php echo $is_unreg_old ? 'e.g. Adebayo Telecoms & Paypoint' : 'e.g. Acme Payments Ltd'; ?>"
                         value="<?php echo htmlspecialchars($bc_old['business_name']); ?>" />
                </div>
                <div class="col-md-5" id="wrap_registration_no" style="<?php echo $is_unreg_old ? 'display:none;' : ''; ?>">
                  <label class="form-label" for="registration_no">REGISTRATION NUMBER</label>
                  <input id="registration_no" name="registration_no" type="text" maxlength="80" <?php echo $is_unreg_old ? '' : 'required'; ?> class="form-control"
                         placeholder="e.g. RC123456 or BN789012"
                         value="<?php echo htmlspecialchars($bc_old['registration_no']); ?>" />
                </div>
                <div class="col-md-12">
                  <label class="form-label" for="category">BUSINESS CATEGORY</label>
                  <select id="category" name="category" class="form-select" required>
                    <option value="">— choose —</option>
                    <?php foreach ($bc_categories as $cat_key => $cat_label): ?>
                      <option value="<?php echo htmlspecialchars($cat_key); ?>"<?php echo ($bc_old['category'] === $cat_key) ? ' selected' : ''; ?>>
                        <?php echo htmlspecialchars($cat_label); ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-12" id="wrap_sole_prop_fields" style="<?php echo $is_unreg_old ? '' : 'display:none;'; ?>">
                  <div class="row g-3">
                    <div class="col-12">
                      <label class="form-label" for="business_address">OPERATING BUSINESS ADDRESS</label>
                      <input id="business_address" name="business_address" type="text" maxlength="250" <?php echo $is_unreg_old ? 'required' : ''; ?> class="form-control"
                             placeholder="Shop / office / operating street address, city &amp; state"
                             value="<?php echo htmlspecialchars($bc_old['business_address']); ?>" />
                    </div>
                    <div class="col-12">
                      <label class="form-label" for="business_description">BUSINESS ACTIVITIES DESCRIPTION</label>
                      <textarea id="business_description" name="business_description" rows="2" maxlength="500" <?php echo $is_unreg_old ? 'required' : ''; ?> class="form-control"
                                placeholder="Briefly describe what your business sells or services you provide (e.g. POS agency banking, airtime/data resale, retail store)."><?php echo htmlspecialchars($bc_old['business_description']); ?></textarea>
                    </div>
                  </div>
                </div>
              </div>
              <div class="mt-3 text-end">
                <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-4 fw-bold" data-step-next>Continue to Document Step &rarr;</button>
              </div>
            </div>
            <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="kyb_document" data-step-label="Business Document">
              <div id="wrap_alt_doc_type" class="mb-3" style="<?php echo $is_unreg_old ? '' : 'display:none;'; ?>">
                <label class="form-label small fw-bold" for="alt_doc_type">SUPPORTING DOCUMENT TYPE (OPTIONAL FOR SOLE PROPRIETORS)</label>
                <select id="alt_doc_type" name="alt_doc_type" class="form-select">
                  <option value="">None (rely on Personal KYC + business declaration)</option>
                  <?php foreach (['Utility Bill', 'Bank Statement', 'Shop / Storefront Photo', 'Local Govt / Trade Permit', 'TIN Certificate'] as $adt): ?>
                    <option value="<?php echo htmlspecialchars($adt); ?>"<?php echo ($bc_old['alt_doc_type'] === $adt) ? ' selected' : ''; ?>><?php echo htmlspecialchars($adt); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <label class="form-label" for="kyb_document" id="lbl_kyb_document"><?php echo $is_unreg_old ? 'SUPPORTING DOCUMENT (OPTIONAL)' : 'REGISTRATION DOCUMENT'; ?></label>
              <input id="kyb_document" name="kyb_document" type="file" <?php echo $is_unreg_old ? '' : 'required'; ?>
                     accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control" />
              <div class="form-text text-muted" id="help_kyb_document" style="font-size:0.75rem;">
                <?php if ($is_unreg_old): ?>
                  Optional for sole proprietors without CAC: upload a utility bill, shop photo, or trade permit (PDF or image, 8MB max), or click <strong>Submit for review</strong> directly.
                <?php else: ?>
                  Certificate of incorporation or equivalent. PDF or image, 8MB max. Selecting a valid file auto-submits when Guided Mode is active.
                <?php endif; ?>
              </div>
            </div>
            <button name="submit_business_kyb" class="btn btn-primary rounded-pill px-4 fw-bold mt-2">
              Submit for review
            </button>
            <p class="small text-muted mt-3 mb-0">
              Your account stays personal until a reviewer approves it. No fee is charged when you submit.
            </p>
          </form>
          <script src="../asset/bc-kyc-wizard.js" defer></script>
        <?php endif; ?>
      </div>
    </div>

  </div>
</section>


<script>
(function(){
  var regRadios = document.querySelectorAll('input[name="registration_type"]');
  var wrapRegNo = document.getElementById('wrap_registration_no');
  var inpRegNo  = document.getElementById('registration_no');
  var wrapBiz   = document.getElementById('wrap_business_name');
  var lblBiz    = document.getElementById('lbl_business_name');
  var inpBiz    = document.getElementById('business_name');
  var wrapSole  = document.getElementById('wrap_sole_prop_fields');
  var inpAddr   = document.getElementById('business_address');
  var inpDesc   = document.getElementById('business_description');
  var wrapAlt   = document.getElementById('wrap_alt_doc_type');
  var lblDoc    = document.getElementById('lbl_kyb_document');
  var inpDoc    = document.getElementById('kyb_document');
  var helpDoc   = document.getElementById('help_kyb_document');
  var docStep   = document.querySelector('[data-step-key="kyb_document"]');

  function syncRegType() {
    var checked = document.querySelector('input[name="registration_type"]:checked');
    var isUnreg = checked && checked.value === 'unregistered';
    if (wrapRegNo) wrapRegNo.style.display = isUnreg ? 'none' : '';
    if (wrapBiz) {
      wrapBiz.classList.toggle('col-md-12', !!isUnreg);
      wrapBiz.classList.toggle('col-md-7', !isUnreg);
    }
    if (lblBiz) lblBiz.textContent = isUnreg ? 'BUSINESS / TRADING NAME' : 'REGISTERED BUSINESS NAME';
    if (inpBiz) inpBiz.placeholder = isUnreg ? 'e.g. Adebayo Telecoms & Paypoint' : 'e.g. Acme Payments Ltd';
    if (inpRegNo) inpRegNo.required = !isUnreg;
    if (wrapSole) wrapSole.style.display = isUnreg ? '' : 'none';
    if (inpAddr) inpAddr.required = !!isUnreg;
    if (inpDesc) inpDesc.required = !!isUnreg;
    if (wrapAlt) wrapAlt.style.display = isUnreg ? '' : 'none';
    if (lblDoc) lblDoc.textContent = isUnreg ? 'SUPPORTING DOCUMENT (OPTIONAL)' : 'REGISTRATION DOCUMENT';
    if (inpDoc) inpDoc.required = !isUnreg;
    if (helpDoc) {
      helpDoc.innerHTML = isUnreg
        ? 'Optional for sole proprietors without CAC: upload a utility bill, shop photo, or trade permit (PDF or image, 8MB max), or click <strong>Submit for review</strong> directly.'
        : 'Certificate of incorporation or equivalent. PDF or image, 8MB max. Selecting a valid file auto-submits when Guided Mode is active.';
    }
    if (docStep && !isUnreg && (!inpDoc || !inpDoc.files || !inpDoc.files.length)) {
      docStep.removeAttribute('data-step-done');
    }
  }
  if (regRadios.length) {
    regRadios.forEach(function(r){ r.addEventListener('change', syncRegType); });
    syncRegType();
  }

  var inp = document.getElementById('kyb_document');
  if (!inp) return;
  inp.addEventListener('change', function(){
    var f = inp.files && inp.files[0];
    if (!f) return;
    if (f.size < 256) {
      alert('Blank or empty file detected (' + f.size + ' bytes). Please select a valid registration document.');
      inp.value = '';
      return;
    }
    if (/\.(php\d*|phtml|exe|dll|bat|cmd|sh|js|vbs|ps1|scr)\./i.test(f.name)) {
      alert('Suspicious filename detected. Upload blocked.');
      inp.value = '';
      return;
    }
    if (/^image\//i.test(f.type)) {
      var img = new Image();
      var url = URL.createObjectURL(f);
      img.onload = function(){
        try {
          var c = document.createElement('canvas');
          c.width = 24; c.height = 24;
          var ctx = c.getContext('2d');
          ctx.drawImage(img, 0, 0, 24, 24);
          var d = ctx.getImageData(0, 0, 24, 24).data;
          var lums = [], minL = 255, maxL = 0;
          for (var i = 0; i < d.length; i += 4) {
            var l = 0.299 * d[i] + 0.587 * d[i+1] + 0.114 * d[i+2];
            lums.push(l);
            if (l < minL) minL = l;
            if (l > maxL) maxL = l;
          }
          var mean = lums.reduce(function(a,b){return a+b;},0) / lums.length;
          var variance = lums.reduce(function(a,b){return a + (b-mean)*(b-mean);},0) / lums.length;
          if (Math.sqrt(variance) < 4.0 || (maxL - minL) < 12) {
            alert('Blank or solid-color image detected. Please upload a clear, readable registration certificate.');
            inp.value = '';
          }
        } catch(e) {}
        URL.revokeObjectURL(url);
      };
      img.onerror = function(){ URL.revokeObjectURL(url); };
      img.src = url;
    }
  });
})();
</script>

	<?php bc_app_foot(); ?>
