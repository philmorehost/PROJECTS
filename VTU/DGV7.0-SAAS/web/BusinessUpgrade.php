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

$bc_message = '';
$bc_message_type = 'info';
// Re-render the form with what the user typed when validation fails; never re-fill on success.
$bc_old = ['business_name' => '', 'registration_no' => '', 'category' => ''];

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
    } else {
        $bc_old = [
            'business_name'   => trim((string)($_POST['business_name'] ?? '')),
            'registration_no' => trim((string)($_POST['registration_no'] ?? '')),
            'category'        => trim((string)($_POST['category'] ?? '')),
        ];

        // ── document upload ────────────────────────────────────────────────────
        $doc_filename = '';
        $upload_ok = false;
        if (!empty($_FILES['kyb_document']['name'])) {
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
        } else {
            $bc_message = 'Upload your business registration document.';
            $bc_message_type = 'danger';
        }

        if ($upload_ok) {
            $inline_kyc_res = ['ok' => true, 'kyc_status' => $bc_kyc_status, 'changed' => false];
            if ($bc_need_inline_kyc && function_exists('bc_fintech_kyb_save_inline_kyc')) {
                $inline_kyc_res = bc_fintech_kyb_save_inline_kyc($connection_server, $bc_merged_user, $bc_upgrade_vendor, $_POST, $_FILES);
            }
            if (empty($inline_kyc_res['ok'])) {
                if ($doc_filename !== '') @unlink(rtrim($_SERVER['DOCUMENT_ROOT'], '/') . "/uploads/kyb/" . $doc_filename);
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
                    'business_name'   => $bc_old['business_name'],
                    'registration_no' => $bc_old['registration_no'],
                    'category'        => $bc_old['category'],
                    'document'        => $doc_filename,
                ]);

                if ($result === true) {
                    // Run AI KYB Compliance Review & Document Rating for Admin Report (when AI is enabled)
                    $ai_gate = bc_kyc_is_ai_enabled($connection_server, $bc_upgrade_vendor);
                    $kyb_stored_path = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . "/uploads/kyb/" . basename($doc_filename);
                    $applicant_name = trim((string)($bc_upgrade_user['firstname'] ?? '') . ' ' . (string)($bc_upgrade_user['lastname'] ?? ''));
                    $kyb_ai_report = [];
                    if (!empty($ai_gate['enabled']) && is_file($kyb_stored_path)) {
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
                        'registration_no' => $bc_old['registration_no'],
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
                    $bc_old = ['business_name' => '', 'registration_no' => '', 'category' => ''];
                    $bc_message = !empty($inline_kyc_res['changed'])
                        ? 'Your personal KYC and business upgrade request passed security checks and have been submitted for review.'
                        : 'Your business upgrade request has passed security scanning and been submitted for review.';
                    $bc_message_type = 'success';
                } else {
                    // Validation failed: remove the orphaned file so retries do not litter the folder.
                    if ($doc_filename !== '') @unlink(rtrim($_SERVER['DOCUMENT_ROOT'], '/') . "/uploads/kyb/" . $doc_filename);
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
          <li class="mb-2">Developer API, docs, keys and webhooks become available.</li>
          <li class="mb-2">Business accounts are used on the <strong>website only</strong>; the mobile apps stay personal.</li>
          <li>Your pricing level is not changed by this upgrade.</li>
        </ul>
      </div>
    </div>

    <div class="col-lg-8">
      <div class="card upgrade-card p-4">
        <h5 class="fw-bold mb-1">Upgrade to a Business account</h5>
        <p class="text-muted small mb-4">
          Business accounts are for registered companies. Tell us about the business and upload the
          registration document; a reviewer will approve or reject the request.
        </p>

        <?php if ($bc_message !== ''): ?>
          <div class="alert alert-<?php echo htmlspecialchars($bc_message_type); ?> py-2 small" role="alert">
            <?php echo htmlspecialchars($bc_message); ?>
          </div>
        <?php endif; ?>

        <?php if ($bc_current_type === 'business'): ?>
          <div class="alert alert-success small mb-0">
            This account is already a business account. Your merchant tools and developer dashboard are on the website.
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
          <table class="table table-sm small mb-0">
            <tr><th class="text-muted fw-normal" style="width:45%">Submitted</th><td><?php echo htmlspecialchars((string)($bc_kyb_row['kyb_submitted_at'] ?? '—')); ?></td></tr>
            <tr><th class="text-muted fw-normal">Registration number</th><td><?php echo htmlspecialchars((string)($bc_kyb_row['kyb_registration_no'] ?? '—')); ?></td></tr>
            <tr><th class="text-muted fw-normal">Category</th><td><?php echo htmlspecialchars($bc_categories[$bc_kyb_row['kyb_category'] ?? ''] ?? '—'); ?></td></tr>
            <tr><th class="text-muted fw-normal">Document</th><td><?php echo !empty($bc_kyb_row['kyb_document']) ? 'Received' : 'Missing'; ?></td></tr>
          </table>
          <p class="small text-muted mt-3 mb-0">Your account stays personal until the review is complete. No fee has been charged.</p>

        <?php elseif ($bc_kyb_status === 2): ?>
          <div class="alert alert-success small mb-0">
            Your business has been approved. Business features are available on the website.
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

        <?php if ($bc_show_form): ?>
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

            <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="business_details" data-step-label="Business Details">
              <div class="row g-3">
                <div class="col-md-7">
                  <label class="form-label" for="business_name">REGISTERED BUSINESS NAME</label>
                  <input id="business_name" name="business_name" type="text" maxlength="200" required class="form-control"
                         value="<?php echo htmlspecialchars($bc_old['business_name']); ?>" />
                </div>
                <div class="col-md-5">
                  <label class="form-label" for="registration_no">REGISTRATION NUMBER</label>
                  <input id="registration_no" name="registration_no" type="text" maxlength="80" required class="form-control"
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
              </div>
              <div class="mt-3 text-end">
                <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-4 fw-bold" data-step-next>Continue to Document Upload &rarr;</button>
              </div>
            </div>
            <div class="p-3 border rounded-4 mb-3" data-kyc-step data-step-key="kyb_document" data-step-label="Registration Document">
              <label class="form-label" for="kyb_document">REGISTRATION DOCUMENT</label>
              <input id="kyb_document" name="kyb_document" type="file" required
                     accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control" />
              <div class="form-text text-muted" style="font-size:0.75rem;">
                Certificate of incorporation or equivalent. PDF or image, 8MB max. Selecting a valid file auto-submits when Guided Mode is active.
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
