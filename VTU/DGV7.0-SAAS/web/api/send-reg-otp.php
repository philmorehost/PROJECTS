<?php
require_once __DIR__ . '/../../func/bc-secure-session.php';

bc_secure_session_start();
header("Content-Type: application/json");
include_once("../../func/bc-connect.php");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["status" => "error", "message" => "Invalid request"]);
    exit;
}

bc_validate_csrf(true);
header('Cache-Control: no-store');
$current_reg_vendor=(int)resolveVendorID();
$reg_vendor_query=mysqli_query($connection_server,"SELECT id FROM sas_vendors WHERE id=$current_reg_vendor AND status=1 LIMIT 1");
if(!$reg_vendor_query || mysqli_num_rows($reg_vendor_query)!==1){echo json_encode(['status'=>'error','message'=>'Registration is unavailable.']);exit;}

if($current_reg_vendor<1 || !bc_registration_enabled($current_reg_vendor)){echo json_encode(['status'=>'error','message'=>'Registration is unavailable.']);exit;}
$vendor_id        = resolveVendorID();
$select_vendor_table = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id' AND status=1 LIMIT 1"));
$user     = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["user"]   ?? ""))));
$pass     = trim(strip_tags($_POST["pass"]    ?? ""));
$first    = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["first"]   ?? ""))));
$last     = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["last"]    ?? ""))));
$other    = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["other"]   ?? ""))));
$email    = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["email"]  ?? ""))));
$country_raw = trim(strip_tags((string)($_POST["country"] ?? "NG")));
$country_info = function_exists('bc_world_country_lookup') ? bc_world_country_lookup($country_raw) : null;
$country  = mysqli_real_escape_string($connection_server, $country_info ? $country_info['name'] : '');
$phone_raw = trim(strip_tags((string)($_POST["phone"] ?? "")));
$phone_norm = function_exists('bc_normalize_world_phone')
    ? bc_normalize_world_phone($phone_raw, $country_info ? $country_info['code'] : $country_raw)
    : (is_numeric($phone_raw) && strlen($phone_raw) == 11 ? $phone_raw : '');
$phone    = mysqli_real_escape_string($connection_server, $phone_norm);
$address  = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["address"] ?? ""))));
$referral = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["referral"] ?? ""))));
// Field validations
if (empty($user))    { echo json_encode(["status" => "error", "message" => "Username Field Empty"]);      exit; }
if (empty($pass))    { echo json_encode(["status" => "error", "message" => "Password Field Empty"]);      exit; }
if (empty($first))   { echo json_encode(["status" => "error", "message" => "Firstname Field Empty"]);     exit; }
if (empty($last))    { echo json_encode(["status" => "error", "message" => "Lastname Field Empty"]);      exit; }
if (empty($email))   { echo json_encode(["status" => "error", "message" => "Email Field Empty"]);         exit; }
if (empty($phone_raw)) { echo json_encode(["status" => "error", "message" => "Phone Number Field Empty"]); exit; }
if (empty($address)) { echo json_encode(["status" => "error", "message" => "Home Address Field Empty"]);  exit; }

// Business rule validations
if (filter_var($user, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(["status" => "error", "message" => "Username Cannot Be Email"]);
    exit;
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(["status" => "error", "message" => "Invalid Email Address"]);
    exit;
}
if (function_exists('isIPBlocked') && ($ipBlkMsg = isIPBlocked($_SERVER['REMOTE_ADDR'] ?? '', (int)$vendor_id))) {
    echo json_encode(["status" => "error", "message" => "Registration restricted: " . $ipBlkMsg]);
    exit;
}
if (function_exists('bc_mod_is_domain_blocked') && ($domBlk = bc_mod_is_domain_blocked($connection_server, $email, (int)$vendor_id, 'user'))) {
    echo json_encode(["status" => "error", "message" => "Registrations from @" . ($domBlk['domain'] ?? 'this domain') . " are blocked."]);
    exit;
}
if ($country_info === null) {
    echo json_encode(["status" => "error", "message" => "Please select a valid country"]);
    exit;
}
if ($phone === '') {
    echo json_encode(["status" => "error", "message" => "Invalid phone number. Enter a valid local or international number (7–15 digits)"]);
    exit;
}

// Username / email uniqueness
$check_user = mysqli_query($connection_server, "SELECT id FROM sas_users WHERE vendor_id='$vendor_id' AND username='$user' LIMIT 1");
if (mysqli_num_rows($check_user) > 0) {
    echo json_encode(["status" => "error", "message" => "Username already exists"]);
    exit;
}
$check_email = mysqli_query($connection_server, "SELECT id FROM sas_users WHERE vendor_id='$vendor_id' AND email='$email' LIMIT 1");
if (mysqli_num_rows($check_email) > 0) {
    echo json_encode(["status" => "error", "message" => "Email already registered"]);
    exit;
}

// Rate-limit: one OTP per 60 seconds per email
$otp_last_sent  = $_SESSION['reg_otp_last_sent'] ?? 0;
$otp_email_for  = $_SESSION['reg_otp_email']     ?? '';
if ((time() - $otp_last_sent) < 60) {
    echo json_encode(["status" => "error", "message" => "Please wait 60 seconds before requesting another OTP"]);
    exit;
}

// Generate 6-digit OTP
$otp         = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
$otp_expires = time() + 600; // 10 minutes

// Persist pending registration data and OTP in session (server-side only)
$_SESSION['reg_pending'] = [
    'vendor_id' => $vendor_id,
    'user'      => $user,
    'pass'      => (function_exists('bc_hash_password') ? bc_hash_password($pass) : md5($pass)), // §29 bcrypt
    'first'     => $first,
    'last'      => $last,
    'other'     => $other,
    'email'     => $email,
    'phone'     => $phone,
    'address'   => $address,
    'country'   => $country,
    'referral'  => $referral,
    'api_key'   => (function_exists('bc_api_key_generate_personal_stored')
        ? bc_api_key_generate_personal_stored()
        : (function_exists('bc_stepup_seal_secret') ? bc_stepup_seal_secret(bin2hex(random_bytes(25))) : bin2hex(random_bytes(25)))),
];
$_SESSION['reg_otp_attempts'] = 0;
$_SESSION['reg_otp']          = $otp;
$_SESSION['reg_otp_expires']  = $otp_expires;
$_SESSION['reg_otp_email']    = $email;
$_SESSION['reg_otp_last_sent'] = time();

// Branch DG6.87: Check if OTP is enabled for this vendor
if (($select_vendor_table["reg_otp_enabled"] ?? 1) == 0) {
    // ── OTP is DISABLED — create the account immediately ──────────────────
    $p = $_SESSION['reg_pending'];
    $pass_md5 = $p['pass'];
    $api_key  = mysqli_real_escape_string($connection_server, (string)$p['api_key']);
    $personal_key_secs = defined('BC_PERSONAL_API_KEY_ROTATE_SECONDS') ? max(60, (int)BC_PERSONAL_API_KEY_ROTATE_SECONDS) : 300;
    $last_login = date('Y-m-d H:i:s.u');

    // Resolve referral
    $referral_edited = function_exists('bc_resolve_referral_id')
        ? bc_resolve_referral_id($connection_server, $vendor_id, $referral)
        : "";

    $has_country_col = function_exists('bc_ensure_user_country_column') && bc_ensure_user_country_column($connection_server);
    $country_col_sql = $has_country_col ? ", country" : "";
    $country_val_sql = $has_country_col ? ", '$country'" : "";
    $q = "INSERT INTO sas_users (vendor_id, email, username, password, phone_number, balance, firstname, lastname, othername, home_address{$country_col_sql}, referral_id, account_level, api_key, api_key_created_at, api_key_expires_at, last_login, api_status, status, email_verified) VALUES ('$vendor_id', '$email', '$user', '$pass_md5', '$phone', '0', '$first', '$last', '$other', '$address'{$country_val_sql}, '$referral_edited', '1', '$api_key', NOW(), DATE_ADD(NOW(), INTERVAL $personal_key_secs SECOND), '$last_login', '2', '1', '0')";

    if (mysqli_query($connection_server, $q)) {
        $reg_new_uid = (int)mysqli_insert_id($connection_server);
        if ($reg_new_uid > 0 && function_exists('bc_mod_record_account_ip')) {
            bc_mod_record_account_ip($connection_server, 'sas_users', $reg_new_uid, bc_mod_client_ip(), true);
        }
        // Send welcome email
        $reg_tpl_vars = ["{firstname}" => $first, "{lastname}" => $last, "{username}" => $user, "{address}" => $address, "{email}" => $email, "{phone}" => $phone];
        $reg_subject = getUserEmailTemplate('user-reg', 'subject');
        $reg_body    = getUserEmailTemplate('user-reg', 'body');
        foreach ($reg_tpl_vars as $k => $v) {
            $reg_subject = str_replace($k, $v, $reg_subject);
            $reg_body    = str_replace($k, $v, $reg_body);
        }
        sendVendorEmail($email, $reg_subject, $reg_body);

        // Clean up session
        unset($_SESSION['reg_pending'], $_SESSION['reg_otp'], $_SESSION['reg_otp_expires'], $_SESSION['reg_otp_email']);

        // Log user in
        session_regenerate_id(true);
        $_SESSION["user_session"] = $user;
        if (function_exists('bc_auth_epoch_stamp')) bc_auth_epoch_stamp();
        bc_browser_binding_new_user($vendor_id,stripslashes($user));

        $new_u_q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vendor_id' AND username='$user' LIMIT 1");
        $new_u_row = ($new_u_q && mysqli_num_rows($new_u_q) === 1) ? mysqli_fetch_assoc($new_u_q) : ['vendor_id' => $vendor_id, 'username' => $user, 'kyc_status' => 0];
        $next_url = function_exists('bc_web_next_onboarding_url') ? bc_web_next_onboarding_url($connection_server, $new_u_row, $vendor_id) : '/web/SecurityPIN.php';
        $next_rel = '/web/' . ltrim(str_replace('/web/', '', $next_url), '/');

        echo json_encode(["status" => "immediate", "message" => "Account created successfully!", "redirect" => $next_rel]);
        exit;
    } else {
        echo json_encode(["status" => "error", "message" => "Database error during account creation."]);
        exit;
    }
}

// §46: copy-friendly code email — code first in the subject and preview so
// it can be copied from the inbox list; digit boxes in the body.
$otp_mail = function_exists('bc_otp_email') ? bc_otp_email($otp, 'registration', $first) : null;
$subject = $otp_mail ? $otp_mail['subject'] : "Your Email Verification Code";
$body    = $otp_mail ? $otp_mail['body']
    : "Hello <strong>" . htmlspecialchars($first) . "</strong>,<br><br>"
    . "To complete your registration please enter the verification code below.<br><br>"
    . "<div style=\"font-size:36px;font-weight:bold;letter-spacing:12px;text-align:center;background:#f0f4ff;padding:20px 10px;border-radius:8px;margin:10px 0;\">"
    . $otp
    . "</div><br>"
    . "This code expires in <strong>10 minutes</strong>.<br><br>"
    . "If you did not attempt to register, please ignore this email.";
if(!sendVendorEmail($email, $subject, $body)){
    unset($_SESSION['reg_pending'],$_SESSION['reg_otp'],$_SESSION['reg_otp_expires']);
    echo json_encode(['status'=>'error','message'=>'Could not send the verification code. Please wait before retrying.']);exit;
}

echo json_encode(["status" => "success", "message" => "Verification code sent to " . htmlspecialchars($email)]);
exit;
