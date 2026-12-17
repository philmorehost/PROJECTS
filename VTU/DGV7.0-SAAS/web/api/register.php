<?php
require_once __DIR__ . '/../../func/bc-secure-session.php';
 bc_secure_session_start();
header("Content-Type: application/json");
include_once("../../func/bc-connect.php");

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(["status" => "error", "message" => "Method not allowed"]);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$user = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($input["user"] ?? ''))));
$pass = mysqli_real_escape_string($connection_server, trim(strip_tags($input["pass"] ?? '')));
$first = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($input["first"] ?? ''))));
$last = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($input["last"] ?? ''))));
$email = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($input["email"] ?? ''))));
$country_raw = trim(strip_tags((string)($input["country"] ?? '')));
$country_info = ($country_raw !== '' && function_exists('bc_world_country_lookup')) ? bc_world_country_lookup($country_raw) : null;
$country = mysqli_real_escape_string($connection_server, $country_info ? $country_info['name'] : '');
$phone_raw = trim(strip_tags((string)($input["phone"] ?? '')));
$phone_norm = function_exists('bc_normalize_world_phone')
    ? bc_normalize_world_phone($phone_raw, $country_info ? $country_info['code'] : $country_raw)
    : (is_numeric($phone_raw) && strlen($phone_raw) == 11 ? $phone_raw : '');
$phone = mysqli_real_escape_string($connection_server, $phone_norm);
$address = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($input["address"] ?? ''))));
$referral = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($input["referral"] ?? ''))));

$input_otp   = preg_replace('/\D/', '', (string)($input["otp"] ?? ''));
$input_reg_token = trim((string)($input["registration_token"] ?? ''));
$is_otp_verification = ($input_otp !== '' && $input_reg_token !== '');

// A verification request only needs the token + code; the account is rebuilt from the saved
// payload, so it is not required (or trusted) to resend the whole form.
if (!$is_otp_verification && (empty($user) || empty($pass) || empty($first) || empty($last) || empty($email) || empty($phone_raw))) {
    echo json_encode(["status" => "error", "message" => "Missing required fields"]);
    exit;
}

$vendor_id = resolveVendorID();
$get_vendor = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id' AND status=1 LIMIT 1"));
if (!$get_vendor) {
    echo json_encode(["status" => "error", "message" => "Vendor not found"]);
    exit;
}

// §33: registration switch (Service Control) applies to the App/API too.
if (file_exists(__DIR__ . '/../../func/bc-stepup.php')) { include_once(__DIR__ . '/../../func/bc-stepup.php'); }
if (function_exists('bc_registration_enabled') && !bc_registration_enabled($vendor_id)) {
    echo json_encode(["status" => "error", "code" => "registration_disabled", "message" => "Registration is currently closed."]);
    exit;
}

if (function_exists('isIPBlocked') && ($ipBlkMsg = isIPBlocked($_SERVER['REMOTE_ADDR'] ?? '', (int)$vendor_id))) {
    echo json_encode(["status" => "error", "message" => "Registration restricted: " . $ipBlkMsg]);
    exit;
}

// Validation (form fields only — a verify request is validated against the saved payload)
if (!$is_otp_verification) {
    if (strlen($user) < 6) {
        echo json_encode(["status" => "error", "message" => "Username must be at least 6 characters"]);
        exit;
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(["status" => "error", "message" => "Invalid email address"]);
        exit;
    }
    if (function_exists('bc_mod_is_domain_blocked') && ($domBlk = bc_mod_is_domain_blocked($connection_server, $email, (int)$vendor_id, 'user'))) {
        echo json_encode(["status" => "error", "message" => "Registrations from @" . ($domBlk['domain'] ?? 'this domain') . " are blocked."]);
        exit;
    }

    if ($country_raw !== '' && $country_info === null) {
        echo json_encode(["status" => "error", "message" => "Invalid country"]);
        exit;
    }

    if ($phone === '') {
        echo json_encode(["status" => "error", "message" => "Invalid phone number. Enter a valid local or international number (7–15 digits)"]);
        exit;
    }

    $check_user = mysqli_query($connection_server, "SELECT id FROM sas_users WHERE vendor_id='$vendor_id' AND (username='$user' OR email='$email')");
    if (mysqli_num_rows($check_user) > 0) {
        echo json_encode(["status" => "error", "message" => "Username or Email already exists"]);
        exit;
    }
}

$referral_id = function_exists('bc_resolve_referral_id')
    ? bc_resolve_referral_id($connection_server, $vendor_id, $referral)
    : "";

// §29: bcrypt at rest (field name kept for the pending payload shape).
$md5_pass = function_exists('bc_hash_password') ? bc_hash_password($pass) : md5($pass);
$api_key = function_exists('bc_api_key_generate_personal_stored')
    ? bc_api_key_generate_personal_stored()
    : (function_exists('bc_stepup_seal_secret') ? bc_stepup_seal_secret(bin2hex(random_bytes(25))) : bin2hex(random_bytes(25)));
$personal_key_secs = defined('BC_PERSONAL_API_KEY_ROTATE_SECONDS') ? max(60, (int)BC_PERSONAL_API_KEY_ROTATE_SECONDS) : 300;
$last_login = date('Y-m-d H:i:s.u');

// ── Email verification gate ───────────────────────────────────────────────────
// Previously this endpoint created the account straight away, so any string that merely
// looked like an address (@gmail.con, @test.test) produced a usable account. The website
// already proves the address with an emailed code; the apps now must too.
if (($get_vendor["reg_otp_enabled"] ?? 1) == 1) {
    $otp          = $input_otp;
    $reg_token    = $input_reg_token;

    if ($otp === '' || $reg_token === '') {
        $reg_ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (bc_is_rate_limited('app_reg_otp', $vendor_id . ':' . strtolower($user), 5, 900)
            || ($reg_ip !== '' && bc_is_rate_limited('app_reg_otp_ip', $reg_ip, 15, 900))) {
            echo json_encode(["status" => "error", "message" => "Too many verification requests. Please try again later."]);
            exit;
        }
        $pending = bc_reg_pending_create((int)$vendor_id, [
            'username' => $user, 'pass_md5' => (function_exists('bc_hash_password') ? bc_hash_password($pass) : md5($pass)), 'first' => $first, 'last' => $last,
            'email' => $email, 'phone' => $phone, 'address' => $address, 'country' => $country,
            'referral_id' => $referral_id, 'api_key' => $api_key,
        ]);
        if ($pending['token'] === '' || $pending['otp'] === '') {
            echo json_encode(["status" => "error", "message" => "Could not send the verification code. Please try again."]);
            exit;
        }

        $body = "Hello <strong>" . htmlspecialchars($first, ENT_QUOTES, 'UTF-8') . "</strong>,<br><br>"
              . "Use the code below to finish creating your account.<br><br>"
              . "<div style=\"font-size:34px;font-weight:bold;letter-spacing:10px;text-align:center;background:#f0f4ff;padding:18px 10px;border-radius:8px;\">"
              . $pending['otp'] . "</div><br>"
              . "It expires in <strong>10 minutes</strong>.<br><br>"
              . "If you did not try to register, ignore this email.";
        sendVendorEmail($email, "Verify Your Email Address", $body);

        echo json_encode([
            "status" => "otp_required",
            "registration_token" => $pending['token'],
            "message" => "A 6-digit verification code has been sent to $email. Enter it to complete your registration.",
        ]);
        exit;
    }

    // The account is only created from the SAVED payload, never from the fields re-sent by
    // the client, so a caller cannot verify one address and register another.
    $pending = bc_reg_pending_consume($reg_token, $otp);
    if (!$pending || (int)($pending['vendor_id'] ?? 0) !== (int)$vendor_id) {
        echo json_encode(["status" => "error", "message" => "Invalid or expired verification code."]);
        exit;
    }

    $user    = mysqli_real_escape_string($connection_server, $pending['username']);
    $md5_pass = mysqli_real_escape_string($connection_server, (string)$pending['pass_md5']);
    $first   = mysqli_real_escape_string($connection_server, $pending['first']);
    $last    = mysqli_real_escape_string($connection_server, $pending['last']);
    $email   = mysqli_real_escape_string($connection_server, $pending['email']);
    $phone   = mysqli_real_escape_string($connection_server, $pending['phone']);
    $address = mysqli_real_escape_string($connection_server, $pending['address']);
    $country = mysqli_real_escape_string($connection_server, (string)($pending['country'] ?? ''));
    $raw_pending_key = trim((string)($pending['api_key'] ?? ''));
    $api_key = preg_match('/\Agcm:[A-Za-z0-9+\/=]+\z/', $raw_pending_key)
        ? $raw_pending_key
        : (function_exists('bc_api_key_generate_personal_stored') ? bc_api_key_generate_personal_stored() : $api_key);
    $api_key_sql = mysqli_real_escape_string($connection_server, $api_key);
    $referral_id = mysqli_real_escape_string($connection_server, (string)($pending['referral_id'] ?? ''));

    $recheck = mysqli_query($connection_server, "SELECT id FROM sas_users WHERE vendor_id='$vendor_id' AND (username='$user' OR email='$email')");
    if ($recheck && mysqli_num_rows($recheck) > 0) {
        echo json_encode(["status" => "error", "message" => "That username or email was just registered. Please start again."]);
        exit;
    }
}

if (!isset($api_key_sql)) {
    $api_key_sql = mysqli_real_escape_string($connection_server, $api_key);
}
if (function_exists('bc_ensure_security_tables')) { bc_ensure_security_tables(); }
$has_country_col = function_exists('bc_ensure_user_country_column') && bc_ensure_user_country_column($connection_server);
$country_col_sql = $has_country_col ? ", country" : "";
$country_val_sql = $has_country_col ? ", '$country'" : "";
$query = "INSERT INTO sas_users (vendor_id, email, username, password, phone_number, balance, firstname, lastname, home_address{$country_col_sql}, referral_id, account_level, api_key, api_key_created_at, api_key_expires_at, last_login, api_status, status, email_verified)
          VALUES ('$vendor_id', '$email', '$user', '$md5_pass', '$phone', '0', '$first', '$last', '$address'{$country_val_sql}, '$referral_id', '1', '$api_key_sql', NOW(), DATE_ADD(NOW(), INTERVAL $personal_key_secs SECOND), '$last_login', '2', '1', '" . ((($get_vendor["reg_otp_enabled"] ?? 1) == 1) ? '1' : '0') . "')";

if (mysqli_query($connection_server, $query)) {
    $new_id = (int)mysqli_insert_id($connection_server);
    if ($new_id > 0 && function_exists('bc_mod_record_account_ip')) {
        bc_mod_record_account_ip($connection_server, 'sas_users', $new_id, bc_mod_client_ip(), true);
    }
    // Email Notification
    $raw_reg_template_subject = getUserEmailTemplate('user-reg','subject');
    $raw_reg_template_body = getUserEmailTemplate('user-reg','body');
    $tokens = ["{firstname}" => $first, "{lastname}" => $last, "{username}" => $user, "{email}" => $email];
    foreach($tokens as $k => $v) {
        $raw_reg_template_subject = str_replace($k, $v, $raw_reg_template_subject);
        $raw_reg_template_body = str_replace($k, $v, $raw_reg_template_body);
    }
    sendVendorEmail($email, $raw_reg_template_subject, $raw_reg_template_body);

    $new_user_q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$new_id' LIMIT 1");
    $new_user = ($new_user_q && mysqli_num_rows($new_user_q) === 1)
        ? mysqli_fetch_assoc($new_user_q)
        : [
            'id' => $new_id,
            'vendor_id' => (int)$vendor_id,
            'username' => $user,
            'firstname' => $first,
            'lastname' => $last,
            'email' => $email,
            'phone_number' => $phone,
            'balance' => '0.00',
            'account_level' => '1',
            'api_key' => $api_key,
            'kyc_status' => 0,
            'two_factor_type' => 'none',
            'security_pin' => '',
            'security_quest' => '',
            'security_answer' => '',
        ];

    $onboarding_extra = function_exists('bc_app_onboarding_fields')
        ? bc_app_onboarding_fields($connection_server, $new_user, (int)$vendor_id, $get_vendor)
        : [];
    $bc_reg_payload = [
        "status" => "success",
        "message" => "Registration successful",
        "data" => array_merge([
            "username" => $new_user['username'] ?? $user,
            "firstname" => $new_user['firstname'] ?? $first,
            "lastname" => $new_user['lastname'] ?? $last,
            "api_key" => "",
            "balance" => $new_user['balance'] ?? "0.00",
            "account_level" => (string)($new_user['account_level'] ?? "1"),
            "level_name" => function_exists('accountLevel') ? accountLevel($new_user['account_level'] ?? "1") : "Smart User",
            "email" => $new_user['email'] ?? $email,
            "phone" => $new_user['phone_number'] ?? $phone,
            "kyc_verified" => ((int)($new_user['kyc_status'] ?? 0) === 2) ? "Yes" : "No",
            "kyc_status" => (int)($new_user['kyc_status'] ?? 0),
            "ai_status" => (int)($get_vendor['ai_status'] ?? 0),
        ], $onboarding_extra)
    ];
    if (function_exists('bc_app_token_issue')) {
        $bc_app_session = bc_app_token_issue($new_user, $vendor_id, $input['platform'] ?? 'android', $input['device_label'] ?? null);
        if ($bc_app_session) {
            $bc_reg_payload['data']['app_token'] = $bc_app_session['token'];
            $bc_reg_payload['data']['app_token_expires_at'] = $bc_app_session['expires_at'];
        }
    }
    echo json_encode($bc_reg_payload);
} else {
    echo json_encode(["status" => "error", "message" => "Database error: " . mysqli_error($connection_server)]);
}

mysqli_close($connection_server);
