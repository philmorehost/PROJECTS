<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-admin-config.php");
require_once __DIR__.'/../func/bc-admin-inline-otp.php';
bc_admin_inline_otp_dispatch($get_logged_admin_details,false,'kyc_decision');
// AI KYC Compliance Engine + Pre-Upload Antivirus Scanner + Notifications
include_once(__DIR__ . "/../func/bc-kyc-ai-analyzer.php");
include_once(__DIR__ . "/../func/bc-kyc-av-scanner.php");
include_once(__DIR__ . "/../func/bc-compliance-notifications.php");

$vid = (int)$get_logged_admin_details['id'];

// KYC status model - identical to web/api/kyc.php and the mobile app's KYCVerification screen:
//   0 = Unverified, 1 = Under review (pending), 2 = Verified, 3 = Rejected.
$kyc_status_labels = [0 => 'Unverified', 1 => 'Under review', 2 => 'Verified', 3 => 'Rejected'];
$kyc_status_badges = [0 => 'secondary', 1 => 'warning', 2 => 'success', 3 => 'danger'];

// The manual (non-API) evidence a user can send. These are the columns the submission paths write:
// web/KYCVerification.php, web/api/kyc.php (mobile app) and the AI interview flow.
$kyc_doc_columns = [
    'id'     => ['col' => 'govt_id_card',     'label' => 'Government ID'],
    'selfie' => ['col' => 'kyc_face_image',   'label' => 'Selfie / live photo'],
    'poa'    => ['col' => 'proof_of_address', 'label' => 'Proof of address'],
    'video'  => ['col' => 'liveliness_video', 'label' => 'Liveliness video'],
];

// Which column satisfies which check, and the labels shown in the UI, live in func/bc-security.php
// (bc_kyc_check_map / bc_kyc_check_satisfied / bc_kyc_check_label) so that the user pages, the mobile
// endpoint and both review consoles cannot drift apart.

// This vendor's enabled KYC checks, so the reviewer can see whether a submission is complete.
// Read through the shared helper: a plain SELECT appended one entry per row, so once the settings
// table accumulated duplicate rows this list held dozens of copies of the same three checks and the
// console rendered a badge per copy. The cap is belt and braces - the page stays a fixed size even
// if the table is fed junk again.
$vendor_kyc_checks = bc_kyc_enabled_checks($connection_server, $vid);
if (count($vendor_kyc_checks) > 12) $vendor_kyc_checks = array_slice($vendor_kyc_checks, 0, 12);

// ── Reviewer decision ────────────────────────────────────────────────────────────────────────────
// POST + CSRF. These were GET links, so any page the signed-in admin loaded (or a link prefetch)
// could approve or reject a user without their knowledge. The reject path also wrote kyc_status 0
// (Unverified) rather than 3 (Rejected) and stored no reason, which made a rejected submission
// indistinguishable from an account that never submitted anything.
if (isset($_POST['sec33_send_code'])) {
    bc_validate_csrf();
    $sec33_send_err = function_exists('bc_stepup_send_email_otp')
        ? bc_stepup_send_email_otp((int)$vid, (string)$get_logged_admin_details['email'], (string)$get_logged_admin_details['email'], 'kyc_decision', 'KYC Decision')
        : 'Verification is unavailable.';
    $_SESSION['product_purchase_response'] = $sec33_send_err === '' ? 'Verification code sent to your email.' : 'Error: ' . $sec33_send_err;
    header("Location: KYCManagement.php?status=" . (int)($_POST['return_status'] ?? 1));
    exit();
}

if (isset($_POST['toggle_kyc_ai'])) {
    bc_validate_csrf();
    if (function_exists('bc_kyc_ai_ensure_schema')) bc_kyc_ai_ensure_schema($connection_server);
    $new_kyc_ai = (int)($_POST['kyc_ai_enabled'] ?? 0) === 1 ? 1 : 0;
    mysqli_query($connection_server, "UPDATE sas_vendors SET kyc_ai_enabled='$new_kyc_ai' WHERE id='$vid'");
    $gate_after = bc_kyc_is_ai_enabled($connection_server, (int)$vid);
    if ($new_kyc_ai === 1 && empty($gate_after['enabled'])) {
        $_SESSION['product_purchase_response'] = 'KYC/KYB AI preference enabled, but note: ' . ($gate_after['reason'] ?? 'Global AI or Vision key is not active yet. Standard antivirus remains active.');
    } else {
        $_SESSION['product_purchase_response'] = $new_kyc_ai === 1
            ? 'AI Compliance & AI Antivirus Scanning enabled for KYC/KYB.'
            : 'KYC/KYB AI disabled. Standard deterministic antivirus & blank-file scanner remains active.';
    }
    header("Location: KYCManagement.php?status=" . (int)($_POST['return_status'] ?? 1)
        . (!empty($_POST['return_view']) ? "&view=" . (int)$_POST['return_view'] : ''));
    exit();
}

if (isset($_POST['run_kyc_ai_report'])) {
    bc_validate_csrf();
    $uid = (int)($_POST['uid'] ?? 0);
    $ai_gate = bc_kyc_is_ai_enabled($connection_server, (int)$vid);
    $q_target = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$uid' AND vendor_id='$vid' LIMIT 1");
    $target_user = $q_target ? mysqli_fetch_assoc($q_target) : null;
    if (!$target_user) {
        $_SESSION['product_purchase_response'] = 'Error: account not found for this vendor.';
    } elseif (empty($ai_gate['enabled'])) {
        $_SESSION['product_purchase_response'] = 'Error: ' . ($ai_gate['reason'] ?? 'AI KYC analysis is not enabled.');
    } else {
        $analysis = bc_kyc_ai_analyze_all($target_user, $vendor_kyc_checks);
        $analysis['username'] = $target_user['username'] ?? '';
        $store_result = bc_kyc_ai_store_result($connection_server, $uid, $vid, $analysis, false);
        bc_compliance_notify_event($connection_server, 'user_kyc_ai_screened', [
            'vendor_id'          => (int)$vid,
            'user'               => $target_user,
            'ai_status'          => $store_result['decision']['status'] ?? 'review',
            'overall_rating'     => (int)($store_result['decision']['overall_rating'] ?? 0),
            'overall_grade'      => (string)($store_result['decision']['overall_grade'] ?? 'C'),
            'reason'             => (string)($store_result['decision']['reason'] ?? ''),
            'notify_admin_email' => false,
        ]);
        $_SESSION['product_purchase_response'] = 'AI Compliance Report generated. Overall Rating: '
            . (int)($store_result['decision']['overall_rating'] ?? 0) . '/100 ('
            . ($store_result['decision']['overall_grade'] ?? 'C') . ') — '
            . ($store_result['decision']['reason'] ?? 'Complete.');
    }
    header("Location: KYCManagement.php?status=" . (int)($_POST['return_status'] ?? 1) . "&view=" . $uid);
    exit();
}

if (isset($_POST['kyc_decision'])) {
    bc_validate_csrf();
    $uid      = (int)($_POST['uid'] ?? 0);
    $reason   = trim(strip_tags($_POST['reason'] ?? ''));
    $decision = bc_kyc_decision($_POST['kyc_decision'] ?? '', $reason);

    $owned_q = mysqli_query($connection_server, "SELECT username, email, firstname, lastname FROM sas_users WHERE id='$uid' AND vendor_id='$vid' LIMIT 1");
    $owned   = $owned_q ? mysqli_fetch_assoc($owned_q) : null;

    if (!$decision || !$owned) {
        $_SESSION['product_purchase_response'] = 'Error: unknown action, or that account is not one of your users.';
    } elseif ($decision['status'] === 3 && $reason === '') {
        $_SESSION['product_purchase_response'] = 'Error: a rejection needs a reason, so the user knows what to fix.';
    } else {
        // §33/§8: compliance decisions are step-up gated — approvals need the
        // full PIN + authenticator/email code; other decisions need the PIN.
        $sec33_factor = (string)($_POST['sec_factor'] ?? '');
        $sec33_input = ((int)$decision['status'] === 2)
            ? ['factor_method'=>(string)($_POST['factor_method']??'auto'), 'pin' => (string)($_POST['sec_pin'] ?? ''), 'otp_code' => $sec33_factor, 'totp_code' => $sec33_factor]
            : ['factor_method'=>(string)($_POST['factor_method']??'auto'), 'pin' => (string)($_POST['sec_pin'] ?? ''), 'otp_code' => (string)($_POST['sec_factor'] ?? ''), 'totp_code' => (string)($_POST['sec_factor'] ?? '')];
        $sec33_err = function_exists('bc_stepup_admin_verify')
            ? bc_stepup_admin_verify($get_logged_admin_details, $sec33_input, 'kyc_decision')
            : 'Verification is unavailable.';
        if ($sec33_err !== '') {
            $_SESSION['product_purchase_response'] = 'Error: ' . $sec33_err;
            header("Location: KYCManagement.php?status=" . (int)($_POST['return_status'] ?? 1)
                . "&page=" . max(1, (int)($_POST['return_page'] ?? 1))
                . "&per_page=" . (int)($_POST['return_per_page'] ?? 25));
            exit();
        }
        if (function_exists('bc_sec_audit')) bc_sec_audit((int)$vid, 'admin', (string)$get_logged_admin_details['email'], 'kyc_decision_' . (int)$decision['status'], 'user#' . $uid, (string)($decision['label'] ?? ''));

        $reason_esc = mysqli_real_escape_string($connection_server, $decision['reason']);
        mysqli_query($connection_server, "UPDATE sas_users SET
                kyc_status='" . (int)$decision['status'] . "',
                kyc_approved_date=" . ($decision['approved_date'] ? "NOW()" : "NULL") . ",
                kyc_reject_reason='$reason_esc',
                kyc_refresh_required='" . (int)$decision['refresh_required'] . "',
                kyc_reviewed_at=NOW()
            WHERE id='$uid' AND vendor_id='$vid'");
        $flash = 'KYC ' . $decision['label'] . ' for @' . $owned['username'] . '.';

        // Tell the user. Without this a rejection is only discovered if they happen to reopen the KYC
        // page, so a rejected submission looked like nothing had happened at all. The wording can be
        // overridden with an email template of type kyc_decision.
        if (!empty($owned['email'])) {
            list($mail_subject, $mail_body) = bc_kyc_notification_message(
                $decision,
                $owned,
                (string) getUserEmailTemplate('kyc_decision', 'subject'),
                (string) getUserEmailTemplate('kyc_decision', 'body'),
                (string) ($get_all_super_admin_site_details['site_title'] ?? '')
            );
            $flash .= sendVendorEmail($owned['email'], $mail_subject, $mail_body)
                ? ' The user has been emailed.'
                : ' The email to the user could not be sent.';
        }
        bc_compliance_notify_event($connection_server, 'user_kyc_decision', [
            'vendor_id' => (int)$vid,
            'user_id'   => (int)$uid,
            'user'      => $owned,
            'status'    => (int)$decision['status'],
            'label'     => (string)$decision['label'],
            'reason'    => (string)$decision['reason'],
        ]);
        $_SESSION['product_purchase_response'] = $flash;
    }
    header("Location: KYCManagement.php?status=" . (int)($_POST['return_status'] ?? 1)
        . "&page=" . max(1, (int)($_POST['return_page'] ?? 1))
        . "&per_page=" . (int)($_POST['return_per_page'] ?? 25));
    exit();
}

// ── Evidence viewer ──────────────────────────────────────────────────────────────────────────────
// ID documents and selfies sit in /uploads/kyc, which is denied at the web server (the upload paths
// write an .htaccess there), so this is the only way a vendor can read them - and it is scoped to a
// user that belongs to this vendor.
if (isset($_GET['doc'], $_GET['uid'])) {
    $uid  = (int)$_GET['uid'];
    $kind = (string)$_GET['doc'];
    if (!isset($kyc_doc_columns[$kind])) { http_response_code(400); exit('Unknown document'); }

    $col = $kyc_doc_columns[$kind]['col'];
    $q_doc = mysqli_query($connection_server, "SELECT `$col` AS f FROM sas_users WHERE id='$uid' AND vendor_id='$vid' LIMIT 1");
    $row_doc = $q_doc ? mysqli_fetch_assoc($q_doc) : null;
    $file = trim($row_doc['f'] ?? '');
    if ($file === '') { http_response_code(404); exit('No such document'); }

    $base = realpath($_SERVER['DOCUMENT_ROOT'] . '/uploads/kyc/');
    $path = realpath($_SERVER['DOCUMENT_ROOT'] . '/uploads/kyc/' . basename($file));
    if (!$base || !$path || strpos($path, $base) !== 0 || !is_file($path)) {
        http_response_code(404); exit('Document missing on disk');
    }

    $mimes = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'pdf' => 'application/pdf',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska',
    ];
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

    // Streaming a large video used to keep BOTH the PHP worker and the session file lock busy for as
    // long as the browser felt like downloading. Every other page in the same admin session then
    // blocked on session_start() and Chrome reported the tab as hung (RESULT_CODE_HUNG). So: release
    // the session first, advertise byte ranges, and send the file in chunks so a seek/scrub request
    // finishes immediately instead of pulling tens of megabytes. The session is no longer needed here
    // - authorisation above has already been decided.
    session_write_close();

    $file_size = (int)filesize($path);
    $mime = $mimes[$ext] ?? 'application/octet-stream';

    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    header('Accept-Ranges: bytes');

    $start = 0;
    $end   = $file_size - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') {
            $start = max(0, $file_size - (int)$m[2]);
        } else {
            $start = (int)($m[1] !== '' ? $m[1] : 0);
            if ($m[2] !== '') $end = min($end, (int)$m[2]);
        }
        if ($file_size === 0 || $start > $end || $start >= $file_size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $file_size);
            exit();
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $file_size);
    }

    $remaining = $end - $start + 1;
    header('Content-Length: ' . $remaining);

    while (ob_get_level() > 0) { ob_end_clean(); }

    $fp = fopen($path, 'rb');
    if ($fp === false) { http_response_code(500); exit(); }
    if ($start > 0) fseek($fp, $start);

    while ($remaining > 0 && !feof($fp) && !connection_aborted()) {
        $chunk = fread($fp, (int)min(262144, $remaining));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        $remaining -= strlen($chunk);
        flush();
    }
    fclose($fp);
    exit();
}

// ── Listing ──────────────────────────────────────────────────────────────────────────────────────
$status_filter = isset($_GET['status']) ? max(0, min(3, (int)$_GET['status'])) : 1;
$partial_only  = isset($_GET['partial']) && (string)$_GET['partial'] === '1';
if ($partial_only) {
    $status_filter = 0;
}
$search        = trim(strip_tags($_GET['q'] ?? ''));

$partial_sql = "(COALESCE(govt_id_card,'')<>'' OR COALESCE(kyc_face_image,'')<>'' OR COALESCE(proof_of_address,'')<>'' OR COALESCE(liveliness_video,'')<>'' OR COALESCE(bvn,'')<>'' OR COALESCE(nin,'')<>'')";
$where = "vendor_id='$vid' AND kyc_status='" . (int)$status_filter . "'";
if ($partial_only) {
    $where .= " AND $partial_sql";
}
if ($search !== '') {
    $s_esc = mysqli_real_escape_string($connection_server, $search);
    $where .= " AND (firstname LIKE '%$s_esc%' OR lastname LIKE '%$s_esc%' OR username LIKE '%$s_esc%'
                     OR email LIKE '%$s_esc%' OR phone_number LIKE '%$s_esc%')";
}
// If the kyc_submitted_at column has not been migrated yet, fall back to reg_date ordering rather
// than letting the whole list fail.
$order = "reg_date DESC";
$has_submitted_col = false;
$q_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_users LIKE 'kyc_submitted_at'");
if ($q_col && mysqli_num_rows($q_col) > 0) {
    $has_submitted_col = true;
    // NULLs sort last in a DESC order, so the old "kyc_submitted_at IS NULL" first key was doing
    // nothing except forcing MySQL to filesort every matching row before it could apply the LIMIT.
    $order = "kyc_submitted_at DESC, reg_date DESC";
}
if ($status_filter === 0 && !$partial_only) {
    $order = "(CASE WHEN $partial_sql THEN 0 ELSE 1 END) ASC, " . $order;
}

// ── Paging ────────────────────────────────────────────────────────────────────────────────────────
// This queue used to render the newest 300 rows in one request: thousands of table cells, one PHP
// request per evidence link, and every row's checks evaluated in between. On a real user base the
// tab itself dies (Chrome RESULT_CODE_HUNG). Anything that is "too many" is now a page size, so the
// page stays the same size whoever is in the queue.
$per_page = (int)($_GET['per_page'] ?? 25);
if (!in_array($per_page, array(25, 50, 100, 200), true)) $per_page = 25;
$page = max(1, (int)($_GET['page'] ?? 1));

$total_rows = 0;
$q_total = mysqli_query($connection_server, "SELECT COUNT(*) AS c FROM sas_users WHERE $where");
if ($q_total && ($r_total = mysqli_fetch_assoc($q_total))) $total_rows = (int)$r_total['c'];

$total_pages = max(1, (int)ceil($total_rows / $per_page));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $per_page;
$first_on_page = $total_rows > 0 ? $offset + 1 : 0;
$last_on_page  = min($offset + $per_page, $total_rows);

$q_list = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE $where ORDER BY $order LIMIT $per_page OFFSET $offset");

// Counts per status, for the tabs - one grouped query, not one per tab.
$counts = [0 => 0, 1 => 0, 2 => 0, 3 => 0];
$q_counts = mysqli_query($connection_server, "SELECT kyc_status, COUNT(*) AS c FROM sas_users WHERE vendor_id='$vid' GROUP BY kyc_status");
while ($q_counts && $r = mysqli_fetch_assoc($q_counts)) {
    $counts[(int)$r['kyc_status']] = (int)$r['c'];
}
$partial_count = 0;
$q_partial = mysqli_query($connection_server, "SELECT COUNT(*) AS c FROM sas_users WHERE vendor_id='$vid' AND kyc_status=0 AND $partial_sql");
if ($q_partial && ($r_p = mysqli_fetch_assoc($q_partial))) $partial_count = (int)$r_p['c'];

// Keeps the current filter, search and page size on every link this page builds, so paging or
// opening a user never silently loses the filter you are working in.
$kyc_link = function (array $over = array()) use ($status_filter, $partial_only, $search, $per_page) {
    $qs = array_merge(array('status' => $status_filter, 'per_page' => $per_page), $over);
    if ($partial_only && !array_key_exists('partial', $over)) $qs['partial'] = '1';
    if ($search !== '') $qs['q'] = $search;
    foreach ($qs as $k => $v) { if ($v === null || $v === '') unset($qs[$k]); }
    return 'KYCManagement.php?' . http_build_query($qs);
};

// The single user being reviewed, when the reviewer opened the detail view.
$review_user = null;
if (isset($_GET['view'])) {
    $v_uid = (int)$_GET['view'];
    $q_view = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$v_uid' AND vendor_id='$vid' LIMIT 1");
    if ($q_view && mysqli_num_rows($q_view) == 1) $review_user = mysqli_fetch_assoc($q_view);
}

?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("KYC Management | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>
<style data-pkx="page-redesign">
/* Modern fintech redesign layer (2026-11) */
.pk-app__wrap .card{border-radius:20px}
.pk-app__wrap .card-header{background:linear-gradient(135deg,color-mix(in srgb,var(--brand) 10%,var(--surface)),var(--surface));font-weight:800}
.pk-app__wrap .table thead th{letter-spacing:.04em;text-transform:uppercase;font-size:.72rem}
.pk-app__wrap .form-control,.pk-app__wrap .form-select{border-radius:12px}
.pk-app__wrap .form-label{letter-spacing:.05em}
.pk-app__wrap .btn{border-radius:12px;font-weight:700}
.pk-app__wrap .badge{border-radius:999px}
.pk-app__wrap .nav-pills .nav-link{border-radius:999px;font-weight:700}
.pk-app__wrap .modal-content{border-radius:20px;overflow:hidden}

.pk-app__wrap .nav-tabs .nav-link{font-weight:700}
.pk-app__wrap .badge{padding:.45rem .75rem}
</style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "KYC MANAGEMENT", "crumb" => "Home / KYC Management")); ?>

    <section class="section dashboard">
      <div class="row">
        <div class="col-12">

        <?php if ($review_user): ?>
          <?php
            $ru_status = (int)$review_user['kyc_status'];
            $ru_evidence = [];
            foreach ($kyc_doc_columns as $kind => $meta) {
                if (!empty($review_user[$meta['col']])) { $ru_evidence[$kind] = $review_user[$meta['col']]; }
            }
            $ru_id_label = trim((string)($review_user['kyc_id_type'] ?? ''));
            if ($ru_id_label === '') {
                $ru_id_label = !empty($review_user['bvn']) ? 'BVN' : (!empty($review_user['nin']) ? 'NIN' : 'Not stated');
            }
            $ru_id_value = !empty($review_user['bvn']) ? $review_user['bvn'] : (!empty($review_user['nin']) ? $review_user['nin'] : '');
          ?>
          <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-4 border-0 d-flex justify-content-between align-items-start flex-wrap gap-2">
              <div>
                <h5 class="fw-bold mb-1 text-primary">Reviewing <?php echo htmlspecialchars($review_user['firstname'] . ' ' . $review_user['lastname']); ?></h5>
                <p class="text-muted small mb-0">
                  @<?php echo htmlspecialchars($review_user['username']); ?>
                  &middot; <?php echo htmlspecialchars($review_user['email']); ?>
                  &middot; <?php echo htmlspecialchars($review_user['phone_number']); ?>
                </p>
                <?php if ((int)($review_user['kyb_status'] ?? 0) === 1): ?>
                  <div class="alert alert-info py-2 px-3 small mt-2 mb-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <span><i class="bi bi-briefcase me-1"></i>This user also has a pending <strong>Business Upgrade</strong> request. Approve Personal KYC here first, then review Business KYB.</span>
                    <a href="BusinessKYB.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-0">Business KYB Queue &rarr;</a>
                  </div>
                <?php endif; ?>
              </div>
              <div class="text-end">
                <span class="badge bg-<?php echo $kyc_status_badges[$ru_status] ?? 'secondary'; ?> px-3 py-2">
                  <?php echo $kyc_status_labels[$ru_status] ?? 'Unknown'; ?>
                </span>
                <div class="mt-2"><a href="<?php echo htmlspecialchars($kyc_link(array('view' => null, 'page' => $page))); ?>" class="btn btn-sm btn-outline-secondary rounded-pill">&larr; Back to the queue</a></div>
              </div>
            </div>
            <div class="card-body">
              <div class="row g-4">
                <div class="col-lg-7">
                  <h6 class="fw-bold mb-3">Submitted evidence</h6>
                  <?php if (empty($ru_evidence)): ?>
                    <div class="alert alert-warning mb-0">
                      <strong>Nothing uploaded.</strong> This account has no ID document, selfie, proof of address or video on file
                      <?php echo $ru_id_value !== '' ? '- only the ID number below.' : 'and no ID number either.'; ?>
                      Ask them to submit through the app or the website KYC page.
                    </div>
                  <?php else: ?>
                    <div class="row g-3">
                      <?php foreach ($ru_evidence as $kind => $fname): ?>
                        <?php
                          $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
                          $is_img = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
                          $is_vid = in_array($ext, ['mp4', 'mov', 'webm', 'mkv'], true);
                          $doc_url = 'KYCManagement.php?uid=' . (int)$review_user['id'] . '&doc=' . urlencode($kind);
                        ?>
                        <div class="col-md-6">
                          <div class="border rounded-4 p-2 h-100" style="background:#f8f9fa;">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                              <span class="small fw-bold"><?php echo htmlspecialchars($kyc_doc_columns[$kind]['label']); ?><?php echo ($kind === 'selfie' && !empty($review_user['liveliness_picture'])) ? ' <span class="badge bg-success">live capture</span>' : ''; ?></span>
                              <a href="<?php echo $doc_url; ?>" target="_blank" rel="noopener" class="small">Open full size</a>
                            </div>
                            <?php if ($is_img): ?>
                              <a href="<?php echo $doc_url; ?>" target="_blank" rel="noopener">
                                <img src="<?php echo $doc_url; ?>" alt="<?php echo htmlspecialchars($kyc_doc_columns[$kind]['label']); ?>"
                                     loading="lazy" decoding="async"
                                     class="img-fluid rounded-3 border" style="max-height:230px; object-fit:contain; width:100%; background:#fff;">
                              </a>
                            <?php elseif ($is_vid): ?>
                              <!-- preload="none": a liveliness video is tens of megabytes, and letting the browser
                                   fetch it while the admin is still reading the page is what pinned a PHP worker
                                   (and the session lock) for minutes. -->
                              <video src="<?php echo $doc_url; ?>" controls preload="none" class="w-100 rounded-3 border" style="max-height:230px; background:#000;"></video>
                              <div class="small text-muted mt-2">Click play to load the video, or open it in a new tab.</div>
                            <?php else: ?>
                              <a href="<?php echo $doc_url; ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-file-earmark-text"></i> Open <?php echo strtoupper($ext) ?: 'file'; ?>
                              </a>
                              <div class="small text-muted mt-2"><?php echo htmlspecialchars($fname); ?></div>
                            <?php endif; ?>
                          </div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                    <p class="small text-muted mt-3 mb-0">
                      Compare the face in the selfie with the photo on the government ID before approving.
                    </p>
                  <?php endif; ?>

                  <!-- AI Analysis Results & Document Rating Report -->
                  <?php
                  $ai_decision = bc_kyc_ai_get_decision($connection_server, (int)$review_user['id']);
                  $ai_gate_review = bc_kyc_is_ai_enabled($connection_server, (int)$vid);
                  ?>
                  <div class="d-flex justify-content-between align-items-center mt-4 mb-2 flex-wrap gap-2">
                    <h6 class="fw-bold mb-0"><i class="bi bi-cpu me-1 text-primary"></i>AI Compliance &amp; Document Rating Report</h6>
                    <?php if (!empty($ai_gate_review['enabled']) && !empty($ru_evidence)): ?>
                      <form method="post" action="KYCManagement.php" class="d-inline">
                        <?php echo bc_csrf_field(); ?>
                        <input type="hidden" name="uid" value="<?php echo (int)$review_user['id']; ?>">
                        <input type="hidden" name="return_status" value="<?php echo (int)$status_filter; ?>">
                        <button type="submit" name="run_kyc_ai_report" value="1" class="btn btn-sm btn-outline-primary rounded-pill">
                          <i class="bi bi-arrow-repeat me-1"></i><?php echo ($ai_decision && $ai_decision['status'] !== '') ? 'Refresh AI Report' : 'Run AI Report'; ?>
                        </button>
                      </form>
                    <?php endif; ?>
                  </div>
                  <?php
                  if ($ai_decision && $ai_decision['status'] !== ''):
                      $ai_status_badge = [
                          'approve' => 'success',
                          'reject'  => 'danger',
                          'review'  => 'warning',
                          'error'   => 'secondary',
                      ];
                      $ai_status_label = [
                          'approve' => 'AI Recommends Approval',
                          'reject'  => 'AI Recommends Rejection',
                          'review'  => 'AI: Needs Review',
                          'error'   => 'AI: Analysis Error',
                      ];
                      $ai_badge = $ai_status_badge[$ai_decision['status']] ?? 'secondary';
                      $ai_label = $ai_status_label[$ai_decision['status']] ?? 'AI: Unknown';
                      $ai_results = $ai_decision['results'] ?? [];
                      $ai_dec_meta = $ai_decision['decision'] ?? [];
                      $ai_ratings = $ai_dec_meta['ratings'] ?? [];
                      $overall_rating = (int)($ai_dec_meta['overall_rating'] ?? 0);
                      $overall_grade = (string)($ai_dec_meta['overall_grade'] ?? '');
                      $av_scans = $ai_dec_meta['av_scans'] ?? [];
                  ?>
                      <div class="border rounded-4 p-3 bg-light mb-3">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                          <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="badge bg-<?php echo $ai_badge; ?> px-3 py-2">
                              <i class="bi bi-cpu me-1"></i><?php echo $ai_label; ?>
                            </span>
                            <?php if ($overall_rating > 0): ?>
                              <span class="badge bg-dark px-3 py-2">
                                Rating: <?php echo $overall_rating; ?>/100<?php echo $overall_grade !== '' ? ' (Grade ' . htmlspecialchars($overall_grade) . ')' : ''; ?>
                              </span>
                            <?php endif; ?>
                            <?php if ($ai_decision['confidence'] > 0): ?>
                              <span class="small text-muted">Confidence: <?php echo (int)$ai_decision['confidence']; ?>%</span>
                            <?php endif; ?>
                          </div>
                          <?php if ($ai_decision['analyzed_at']): ?>
                            <span class="small text-muted"><?php echo date('M d, Y H:i', strtotime($ai_decision['analyzed_at'])); ?></span>
                          <?php endif; ?>
                        </div>
                        <?php if ($ai_decision['reason']): ?>
                          <div class="alert alert-<?php echo $ai_badge === 'danger' ? 'danger' : ($ai_badge === 'warning' ? 'warning' : 'info'); ?> small mb-2 py-2">
                            <strong>AI Summary:</strong> <?php echo nl2br(htmlspecialchars($ai_decision['reason'])); ?>
                          </div>
                        <?php endif; ?>
                        <?php if (!empty($av_scans)): ?>
                          <div class="small text-success mb-2">
                            <i class="bi bi-shield-check me-1"></i>
                            <strong>Pre-Upload Antivirus &amp; Blank-File Scan:</strong> Passed for <?php echo count($av_scans); ?> file(s)
                            (<?php
                              $modes = array_unique(array_map(function ($x) { return $x['scan_mode'] ?? 'standard'; }, $av_scans));
                              echo htmlspecialchars(implode(', ', $modes));
                            ?>).
                          </div>
                        <?php endif; ?>
                        <?php if (!empty($ai_results)): ?>
                          <div class="table-responsive mt-2">
                            <table class="table table-sm table-bordered bg-white mb-0 small align-middle">
                              <thead class="table-light">
                                <tr>
                                  <th>Document</th>
                                  <th>Rating</th>
                                  <th>AI Findings &amp; Accuracy Checks</th>
                                </tr>
                              </thead>
                              <tbody>
                                <?php
                                  $ai_check_labels = [
                                      'govt_id'          => 'Government ID',
                                      'selfie'           => 'Live Selfie vs ID',
                                      'proof_of_address' => 'Proof of Address (< 3 Months)',
                                      'liveliness_video' => 'Liveliness Video vs ID',
                                  ];
                                  foreach ($ai_check_labels as $key => $label_title):
                                      if (!isset($ai_results[$key])) continue;
                                      $r = $ai_results[$key];
                                      $rat = $ai_ratings[$key] ?? (function_exists('bc_kyc_ai_rate_document') ? bc_kyc_ai_rate_document($key, $r) : ['score' => 0, 'grade' => 'N/A', 'verdict' => 'review', 'highlights' => []]);
                                      $v_badge = $rat['verdict'] === 'pass' ? 'success' : ($rat['verdict'] === 'fail' ? 'danger' : 'warning');
                                      $details = [];
                                      if ($key === 'govt_id' && ($r['status'] ?? '') === 'success') {
                                          if (!empty($r['document_type'])) $details[] = 'Type: ' . $r['document_type'];
                                          if (!empty($r['full_name'])) $details[] = 'Name: ' . $r['full_name'] . (($r['name_matches'] ?? null) === false ? ' (MISMATCH)' : (($r['name_matches'] ?? null) === true ? ' (Matched)' : ''));
                                          if (!empty($r['id_number'])) $details[] = 'ID#: ' . $r['id_number'];
                                          if (!empty($r['expiry_date'])) $details[] = 'Exp: ' . $r['expiry_date'] . (!empty($r['is_expired']) ? ' (EXPIRED)' : '');
                                      } elseif ($key === 'selfie' && ($r['status'] ?? '') === 'success') {
                                          $details[] = 'Face detected: ' . (!empty($r['face_detected']) ? 'Yes' : 'No');
                                          $details[] = 'Live photo: ' . (!empty($r['is_live_photo']) ? 'Yes' : 'No');
                                          if (($r['face_matches_id'] ?? null) !== null) {
                                              $details[] = 'Matches ID: ' . ($r['face_matches_id'] ? 'Yes' : 'NO') . (isset($r['face_similarity']) ? ' (' . (int)$r['face_similarity'] . '%)' : '');
                                          }
                                      } elseif ($key === 'proof_of_address' && ($r['status'] ?? '') === 'success') {
                                          if (!empty($r['service_provider'])) $details[] = 'Issuer: ' . $r['service_provider'];
                                          if (!empty($r['bill_date'])) {
                                              $ageStr = isset($r['bill_age_days']) && is_numeric($r['bill_age_days']) ? ' (' . (int)$r['bill_age_days'] . 'd)' : '';
                                              $details[] = 'Date: ' . $r['bill_date'] . $ageStr . ' · <3m: ' . (!empty($r['is_under_3_months']) ? 'Yes' : 'NO');
                                          }
                                          if (!empty($r['address_on_document'])) {
                                              $details[] = 'Addr: ' . $r['address_on_document'] . (($r['address_matches'] ?? null) === false ? ' (MISMATCH)' : (($r['address_matches'] ?? null) === true ? ' (Matched)' : ''));
                                          }
                                      } elseif ($key === 'liveliness_video' && ($r['status'] ?? '') === 'success') {
                                          $details[] = 'Face detected: ' . (!empty($r['face_detected']) ? 'Yes' : 'No');
                                          $details[] = 'Live motion: ' . (!empty($r['is_live_video']) ? 'Yes' : 'No');
                                          if (($r['face_matches_id'] ?? null) !== null) {
                                              $details[] = 'Matches ID: ' . ($r['face_matches_id'] ? 'Yes' : 'NO') . (!empty($r['face_match_score']) ? ' (' . (int)$r['face_match_score'] . '%)' : '');
                                          }
                                      }
                                      if (!empty($rat['highlights'])) {
                                          foreach ($rat['highlights'] as $hl) {
                                              if (!in_array($hl, $details, true)) $details[] = $hl;
                                          }
                                      }
                                ?>
                                  <tr>
                                    <td class="fw-bold"><?php echo htmlspecialchars($label_title); ?></td>
                                    <td>
                                      <span class="badge bg-<?php echo $v_badge; ?>">
                                        <?php echo (int)$rat['score']; ?>/100 (<?php echo htmlspecialchars($rat['grade']); ?>)
                                      </span>
                                    </td>
                                    <td><?php echo htmlspecialchars(implode(' · ', $details) ?: ($r['reason'] ?? 'Checked')); ?></td>
                                  </tr>
                                <?php endforeach; ?>
                              </tbody>
                            </table>
                          </div>
                        <?php endif; ?>
                      </div>
                  <?php else: ?>
                      <div class="alert alert-light border small mb-3">
                        <?php if (!empty($ai_gate_review['enabled'])): ?>
                          No AI report recorded yet for this submission. Click <strong>Run AI Report</strong> above to generate document ratings and face/address checks.
                        <?php else: ?>
                          <i class="bi bi-shield-check text-success me-1"></i>
                          <?php echo htmlspecialchars($ai_gate_review['reason'] ?? 'AI Compliance is currently disabled; standard antivirus upload scanner protected this submission.'); ?>
                        <?php endif; ?>
                      </div>
                  <?php endif; ?>

                  <h6 class="fw-bold mt-4 mb-2">Identity number</h6>
                  <p class="mb-1">
                    <span class="badge bg-light text-dark border"><?php echo htmlspecialchars($ru_id_label); ?></span>
                    <span class="ms-2 fw-bold"><?php echo $ru_id_value !== '' ? htmlspecialchars($ru_id_value) : '<span class="text-muted">not provided</span>'; ?></span>
                  </p>
                  <?php if (!empty($review_user['kyc_api_verified'])): ?>
                    <p class="small text-success mb-1">
                      <i class="bi bi-patch-check-fill"></i>
                      Verified with <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', (string)($review_user['kyc_provider'] ?? '')))); ?>
                      <?php echo !empty($review_user['kyc_api_verified_at']) ? 'on ' . date('M d, Y H:i', strtotime($review_user['kyc_api_verified_at'])) : ''; ?>
                      <?php if (!empty($review_user['kyc_provider_ref'])): ?>&middot; ref <?php echo htmlspecialchars($review_user['kyc_provider_ref']); ?><?php endif; ?>
                      &mdash; the provider matched this number to this account holder, so it needs no second look.
                    </p>
                  <?php elseif ($ru_id_value !== ''): ?>
                    <p class="small text-warning mb-1">
                      <i class="bi bi-exclamation-triangle"></i>
                      Typed in by the user and <strong>not</strong> checked with an identity provider. Confirm it against the document before approving.
                    </p>
                  <?php endif; ?>
                  <p class="small text-muted">
                    A missing number is not a rejection on its own: an ID document can carry the number instead.
                  </p>
                </div>

                <div class="col-lg-5">
                  <h6 class="fw-bold mb-3">Your required checks</h6>
                  <?php if (empty($vendor_kyc_checks)): ?>
                    <p class="small text-muted">No checks are enabled for this vendor, so this submission is optional.</p>
                  <?php else: ?>
                    <ul class="list-unstyled mb-4">
                      <?php foreach ($vendor_kyc_checks as $chk): ?>
                        <?php $ok = bc_kyc_check_satisfied($chk, $review_user); ?>
                        <li class="mb-2">
                          <i class="bi <?php echo $ok ? 'bi-check-circle-fill text-success' : 'bi-dash-circle text-muted'; ?> me-2"></i>
                          <?php echo htmlspecialchars(bc_kyc_check_label($chk)); ?>
                          <span class="small text-muted"><?php echo $ok ? '- submitted' : '- missing'; ?></span>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>

                  <h6 class="fw-bold mb-2">Timeline</h6>
                  <ul class="list-unstyled small text-muted mb-4">
                    <li class="mb-1">Registered: <?php echo date('M d, Y H:i', strtotime($review_user['reg_date'])); ?></li>
                    <li class="mb-1">Submitted for review:
                      <?php echo !empty($review_user['kyc_submitted_at']) ? date('M d, Y H:i', strtotime($review_user['kyc_submitted_at'])) : '<em>not recorded</em>'; ?>
                    </li>
                    <li class="mb-1">Last reviewed:
                      <?php echo !empty($review_user['kyc_reviewed_at']) ? date('M d, Y H:i', strtotime($review_user['kyc_reviewed_at'])) : '<em>not reviewed yet</em>'; ?>
                    </li>
                    <li>Approved on:
                      <?php echo !empty($review_user['kyc_approved_date']) ? date('M d, Y H:i', strtotime($review_user['kyc_approved_date'])) : '<em>&mdash;</em>'; ?>
                    </li>
                  </ul>

                  <?php if ($ru_status === 3 && !empty($review_user['kyc_reject_reason'])): ?>
                    <div class="alert alert-danger small">
                      <strong>Rejection reason sent to the user:</strong><br/>
                      <?php echo nl2br(htmlspecialchars($review_user['kyc_reject_reason'])); ?>
                    </div>
                  <?php endif; ?>

                  <h6 class="fw-bold mb-2">Decision</h6>
                  <form method="post" action="KYCManagement.php">
                    <?php echo bc_csrf_field(); ?>
                    <input type="hidden" name="uid" value="<?php echo (int)$review_user['id']; ?>">
                    <input type="hidden" name="return_status" value="<?php echo $status_filter; ?>">
                    <div class="mb-2">
                      <textarea name="reason" class="form-control" rows="2"
                        placeholder="Reason (required when rejecting) - the user is shown this."><?php echo htmlspecialchars($ru_status === 3 ? (string)$review_user['kyc_reject_reason'] : ''); ?></textarea>
                    </div>
                    <div class="row g-2 mb-2">
                      <div class="col-md-6"><input type="password" name="sec_pin" class="form-control" placeholder="Your Security PIN" autocomplete="off"></div>
                      <div class="col-md-6"><input name="sec_factor" class="form-control" placeholder="Authenticator / email code (approve)"></div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                      <button type="submit" name="kyc_decision" value="approve" class="btn btn-success rounded-pill px-4"
                        onclick="return confirm('Approve this user\'s KYC?');">Approve</button>
                      <button type="submit" name="kyc_decision" value="reject" class="btn btn-danger rounded-pill px-4">Reject</button>
                      <button type="submit" name="kyc_decision" value="reopen" class="btn btn-outline-primary rounded-pill px-4">Re-open</button>
                      <button type="submit" name="kyc_decision" value="unverify" class="btn btn-outline-secondary rounded-pill px-4">Reset to unverified</button>
                    </div>
                  </form>
                  <p class="small text-muted mt-2 mb-0">
                    Approving gives the user full access (kyc_status = Verified) and needs your Security PIN + authenticator code (or an emailed code). Rejecting needs the PIN and a reason the user can act on.
                  </p>
                  <form method="post" action="KYCManagement.php" class="mt-2">
                    <?php echo bc_csrf_field(); ?>
                    <input type="hidden" name="return_status" value="<?php echo $status_filter; ?>">
                    <button type="button" name="sec33_send_code" class="btn btn-outline-secondary btn-sm rounded-pill">Email me a verification code</button>
                  </form>
                </div>
              </div>
            </div>
          </div>
        <?php endif; ?>

            <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
                <div class="card-header bg-white py-4 border-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h5 class="fw-bold mb-1 text-primary">Identity Verifications</h5>
                        <p class="text-muted small mb-0">
                            Manual (non-API) KYC: review the ID document, live photo/video, AI ratings, and antivirus checks, then approve or reject.
                        </p>
                    </div>
                    <?php
                      if (function_exists('bc_kyc_ai_ensure_schema')) bc_kyc_ai_ensure_schema($connection_server);
                      $q_vai = @mysqli_query($connection_server, "SELECT kyc_ai_enabled FROM sas_vendors WHERE id='$vid' LIMIT 1");
                      $vai_row = $q_vai ? mysqli_fetch_assoc($q_vai) : null;
                      $kyc_ai_pref = (int)($vai_row['kyc_ai_enabled'] ?? 0) === 1;
                      $ai_gate_hdr = bc_kyc_is_ai_enabled($connection_server, (int)$vid);
                    ?>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="badge bg-<?php echo !empty($ai_gate_hdr['enabled']) ? 'success' : 'secondary'; ?> bg-opacity-10 text-<?php echo !empty($ai_gate_hdr['enabled']) ? 'success' : 'secondary'; ?>">
                            <i class="bi <?php echo !empty($ai_gate_hdr['enabled']) ? 'bi-robot' : 'bi-shield-check'; ?> me-1"></i>
                            <?php echo !empty($ai_gate_hdr['enabled']) ? 'AI + Antivirus Active' : 'Standard Antivirus Active'; ?>
                        </span>
                        <form method="post" action="KYCManagement.php" class="d-inline">
                            <?php echo bc_csrf_field(); ?>
                            <input type="hidden" name="return_status" value="<?php echo (int)$status_filter; ?>">
                            <input type="hidden" name="kyc_ai_enabled" value="<?php echo $kyc_ai_pref ? 0 : 1; ?>">
                            <button type="submit" name="toggle_kyc_ai" value="1" class="btn btn-sm btn-<?php echo $kyc_ai_pref ? 'outline-danger' : 'outline-primary'; ?> rounded-pill">
                                <?php echo $kyc_ai_pref ? 'Disable KYC/KYB AI' : 'Enable KYC/KYB AI'; ?>
                            </button>
                        </form>
                    </div>
                </div>
                <div class="card-body border-bottom">
                    <ul class="nav nav-pills gap-2 mb-3">
                        <?php foreach ([1, 2, 3, 0] as $st): ?>
                            <li class="nav-item">
                                <a class="nav-link rounded-pill <?php echo (!$partial_only && $status_filter === $st) ? 'active' : 'text-dark'; ?>"
                                   href="<?php echo htmlspecialchars($kyc_link(array('status' => $st, 'partial' => null, 'page' => null))); ?>">
                                    <?php echo $kyc_status_labels[$st]; ?>
                                    <span class="badge bg-<?php echo (!$partial_only && $status_filter === $st) ? 'light text-dark' : $kyc_status_badges[$st]; ?> ms-1"><?php echo $counts[$st]; ?></span>
                                </a>
                            </li>
                            <?php if ($st === 1): ?>
                            <li class="nav-item">
                                <a class="nav-link rounded-pill <?php echo $partial_only ? 'active' : 'text-dark'; ?>"
                                   href="<?php echo htmlspecialchars($kyc_link(array('status' => 0, 'partial' => '1', 'page' => null))); ?>">
                                    Partial / Evidence Saved
                                    <span class="badge bg-<?php echo $partial_only ? 'light text-dark' : 'info text-dark'; ?> ms-1"><?php echo $partial_count; ?></span>
                                </a>
                            </li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($status_filter === 1 && !$partial_only && $partial_count > 0): ?>
                    <div class="alert alert-info py-2 px-3 small rounded-3 d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <span><strong><?php echo number_format($partial_count); ?></strong> user<?php echo $partial_count === 1 ? ' has' : 's have'; ?> uploaded partial KYC evidence or an ID number while awaiting remaining checks.</span>
                        <a href="<?php echo htmlspecialchars($kyc_link(array('status' => 0, 'partial' => '1', 'page' => null))); ?>" class="btn btn-sm btn-outline-primary rounded-pill">View Partial Submissions</a>
                    </div>
                    <?php endif; ?>
                    <form method="get" action="KYCManagement.php" class="row g-2 align-items-center">
                        <input type="hidden" name="status" value="<?php echo (int)$status_filter; ?>">
                        <?php if ($partial_only): ?><input type="hidden" name="partial" value="1"><?php endif; ?>
                        <input type="hidden" name="per_page" value="<?php echo (int)$per_page; ?>">
                        <div class="col-md-5">
                            <input type="text" name="q" class="form-control rounded-pill" placeholder="Search name, username, email or phone"
                                   value="<?php echo htmlspecialchars($search); ?>">
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary rounded-pill w-100">Search</button>
                        </div>
                        <?php if ($search !== ''): ?>
                        <div class="col-md-2">
                            <a href="<?php echo htmlspecialchars($kyc_link(array('q' => null, 'page' => null))); ?>" class="btn btn-outline-secondary rounded-pill w-100">Clear</a>
                        </div>
                        <?php endif; ?>
                        <div class="col-md-3 ms-auto">
                            <label class="small text-muted d-block mb-1">Rows per page</label>
                            <select class="form-select form-select-sm rounded-pill" onchange="if(this.value){location.href=this.value;}">
                                <?php foreach ([25, 50, 100, 200] as $pp): ?>
                                    <option value="<?php echo htmlspecialchars($kyc_link(array('per_page' => $pp, 'page' => null))); ?>" <?php echo $per_page === $pp ? 'selected' : ''; ?>><?php echo $pp; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <p class="small text-muted mb-0 mt-2">
                                <?php if ($total_rows > 0): ?>
                                    Showing <strong><?php echo $first_on_page; ?>&ndash;<?php echo $last_on_page; ?></strong> of
                                    <strong><?php echo number_format($total_rows); ?></strong>
                                    <?php echo strtolower($kyc_status_labels[$status_filter]); ?> account<?php echo $total_rows === 1 ? '' : 's'; ?>
                                    <?php if ($search !== '') echo ' matching &ldquo;' . htmlspecialchars($search) . '&rdquo;'; ?>
                                    <?php if ($total_pages > 1) echo ' &middot; page ' . (int)$page . ' of ' . (int)$total_pages; ?>
                                <?php else: ?>
                                    No <?php echo strtolower($kyc_status_labels[$status_filter]); ?> accounts<?php echo $search !== '' ? ' matching that search' : ''; ?>.
                                <?php endif; ?>
                            </p>
                        </div>
                    </form>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light">
                                <tr>
                                    <th class="ps-4">User</th>
                                    <th>ID</th>
                                    <th>Evidence</th>
                                    <th>Checks</th>
                                    <th>Submitted</th>
                                    <th class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($q_list && mysqli_num_rows($q_list) > 0): ?>
                                    <?php while ($user = mysqli_fetch_assoc($q_list)): ?>
                                    <?php
                                        $u_status = (int)$user['kyc_status'];
                                        $u_docs = [];
                                        foreach ($kyc_doc_columns as $kind => $meta) {
                                            if (!empty($user[$meta['col']])) $u_docs[$kind] = $user[$meta['col']];
                                        }
                                        $u_id_label = trim((string)($user['kyc_id_type'] ?? ''));
                                        if ($u_id_label === '') {
                                            $u_id_label = !empty($user['bvn']) ? 'BVN' : (!empty($user['nin']) ? 'NIN' : '');
                                        }
                                        $u_id_value = !empty($user['bvn']) ? $user['bvn'] : (!empty($user['nin']) ? $user['nin'] : '');
                                    ?>
                                    <tr>
                                        <td class="ps-4">
                                            <div class="fw-bold"><?php echo htmlspecialchars($user['firstname'] . ' ' . $user['lastname']); ?></div>
                                            <div class="small text-muted">@<?php echo htmlspecialchars($user['username']); ?></div>
                                        </td>
                                        <td>
                                            <?php if ($u_id_label !== ''): ?><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($u_id_label); ?></span><?php endif; ?>
                                            <div class="fw-bold small"><?php echo $u_id_value !== '' ? htmlspecialchars($u_id_value) : '<span class="text-muted">no number</span>'; ?><?php if (!empty($user['kyc_api_verified'])): ?><span class="badge bg-success ms-1" title="Checked with <?php echo htmlspecialchars((string)($user['kyc_provider'] ?? 'the provider')); ?>">API</span><?php elseif ($u_id_value !== ''): ?><span class="badge bg-warning text-dark ms-1" title="Not checked with an identity provider">unverified</span><?php endif; ?></div>
                                        </td>
                                        <td>
                                            <?php if (empty($u_docs)): ?>
                                                <span class="badge bg-secondary">None uploaded</span>
                                            <?php else: ?>
                                                <?php foreach ($u_docs as $kind => $fname): ?>
                                                    <?php $doc_url = 'KYCManagement.php?uid=' . (int)$user['id'] . '&doc=' . urlencode($kind); ?>
                                                    <a href="<?php echo $doc_url; ?>" target="_blank" rel="noopener"
                                                       class="badge bg-primary text-decoration-none">
                                                        <?php echo htmlspecialchars($kyc_doc_columns[$kind]['label']); ?><?php echo ($kind === 'selfie' && !empty($user['liveliness_picture'])) ? ' &middot; live' : ''; ?>
                                                    </a>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (empty($vendor_kyc_checks)): ?>
                                                <span class="small text-muted">optional</span>
                                            <?php else: ?>
                                                <?php foreach ($vendor_kyc_checks as $chk): ?>
                                                    <?php $ok = bc_kyc_check_satisfied($chk, $user); ?>
                                                    <span class="badge bg-<?php echo $ok ? 'success' : 'light text-muted border'; ?>" title="<?php echo htmlspecialchars(bc_kyc_check_label($chk)); ?>">
                                                        <?php echo htmlspecialchars(bc_kyc_check_label($chk)); ?>
                                                    </span>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($user['kyc_submitted_at'])): ?>
                                                <div><?php echo date('M d, Y', strtotime($user['kyc_submitted_at'])); ?></div>
                                                <div class="small text-muted"><?php echo date('H:i', strtotime($user['kyc_submitted_at'])); ?></div>
                                            <?php else: ?>
                                                <div class="small text-muted">not recorded</div>
                                                <div class="small text-muted">(profile <?php echo date('M d, Y', strtotime($user['reg_date'])); ?>)</div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center text-nowrap">
                                            <a href="<?php echo htmlspecialchars($kyc_link(array('view' => (int)$user['id'], 'page' => $page))); ?>"
                                               class="btn btn-outline-primary btn-sm rounded-pill px-3">Review</a>
                                            <?php if ($u_status === 1): ?>
                                            <form method="post" action="KYCManagement.php" class="d-inline">
                                                <?php echo bc_csrf_field(); ?>
                                                <input type="hidden" name="uid" value="<?php echo (int)$user['id']; ?>">
                                                <input type="hidden" name="return_status" value="<?php echo (int)$status_filter; ?>">
                                                <input type="hidden" name="return_page" value="<?php echo (int)$page; ?>">
                                                <input type="hidden" name="return_per_page" value="<?php echo (int)$per_page; ?>">
                                                <input type="password" name="sec_pin" class="form-control form-control-sm d-inline-block" style="width:110px" placeholder="PIN" autocomplete="off">
                                                <input name="sec_factor" class="form-control form-control-sm d-inline-block" style="width:130px" placeholder="Auth code">
                                                <button type="submit" name="kyc_decision" value="approve" class="btn btn-success btn-sm rounded-pill px-3"
                                                        onclick="return confirm('Approve @<?php echo htmlspecialchars($user['username']); ?> without opening the file?');">Approve</button>
                                            </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="text-center py-5 text-muted">
                                        No <?php echo strtolower($kyc_status_labels[$status_filter]); ?> accounts<?php echo $search !== '' ? ' matching that search' : ''; ?>.
                                    </td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($total_pages > 1): ?>
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-4 py-3 border-top">
                        <div class="small text-muted">
                            Page <strong><?php echo (int)$page; ?></strong> of <?php echo (int)$total_pages; ?>
                            &middot; <?php echo number_format($total_rows); ?> account<?php echo $total_rows === 1 ? '' : 's'; ?>
                        </div>
                        <nav>
                            <ul class="pagination pagination-sm mb-0">
                                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?php echo htmlspecialchars($kyc_link(array('page' => 1))); ?>">&laquo; First</a>
                                </li>
                                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?php echo htmlspecialchars($kyc_link(array('page' => $page - 1))); ?>">Prev</a>
                                </li>
                                <?php
                                    // Five page numbers centred on the current page, so the strip stays short
                                    // however many pages the queue has.
                                    $win_start = max(1, $page - 2);
                                    $win_end   = min($total_pages, $win_start + 4);
                                    $win_start = max(1, $win_end - 4);
                                    for ($p = $win_start; $p <= $win_end; $p++):
                                ?>
                                <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                                    <a class="page-link" href="<?php echo htmlspecialchars($kyc_link(array('page' => $p))); ?>"><?php echo $p; ?></a>
                                </li>
                                <?php endfor; ?>
                                <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?php echo htmlspecialchars($kyc_link(array('page' => min($total_pages, $page + 1)))); ?>">Next</a>
                                </li>
                                <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?php echo htmlspecialchars($kyc_link(array('page' => $total_pages))); ?>">Last &raquo;</a>
                                </li>
                            </ul>
                        </nav>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
      </div>
    </section>

    


<script src="../asset/bc-admin-inline-otp.js?v=<?php echo substr(hash_file('sha256', __DIR__ . '/../asset/bc-admin-inline-otp.js'), 0, 12); ?>" defer></script>
<?php bc_adm_foot(array("area" => "admin")); ?>
