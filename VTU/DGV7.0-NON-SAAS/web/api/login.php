<?php
require_once __DIR__ . '/../../func/bc-secure-session.php';
 bc_secure_session_start();
header("Content-Type: application/json");
include_once("../../func/bc-connect.php");

$input = json_decode(file_get_contents('php://input'), true);
if (empty($input)) {
    $input = $_REQUEST;
}

$user = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($input["user"]))));
$pass = mysqli_real_escape_string($connection_server, trim(strip_tags($input["pass"])));

if (empty($user) || empty($pass)) {
    echo json_encode(["status" => "error", "message" => "Username and Password are required"]);
    exit;
}

$vendor_id = resolveVendorID();
$get_vendor = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id' AND status=1 LIMIT 1"));
if (!$get_vendor) {
    echo json_encode(["status" => "error", "message" => "Vendor not found"]);
    exit;
}
$ip = $_SERVER['REMOTE_ADDR'];

// Anti-BruteForce Check
if ($msg = isIPBlocked($ip, $vendor_id)) {
    echo json_encode(["status" => "error", "message" => "Access Denied: $msg"]);
    exit;
}
if ($msg = isAccountLocked($user, $vendor_id)) {
    echo json_encode(["status" => "error", "message" => "Account Locked: $msg"]);
    exit;
}

$check_user = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vendor_id' AND username='$user' LIMIT 1");
if (mysqli_num_rows($check_user) == 1) {
    $user_detail = mysqli_fetch_assoc($check_user);
    // §29: accept bcrypt and legacy MD5 (bc_verify_password handles both).
    $sec29_pass_ok = function_exists('bc_verify_password')
        ? bc_verify_password($pass, (string)$user_detail['password'])
        : hash_equals((string)$user_detail['password'], md5($pass));
    if ($sec29_pass_ok) {
            // §29: transparent MD5 -> bcrypt upgrade on successful login.
            if (function_exists('bc_password_is_legacy') && function_exists('bc_hash_password') && bc_password_is_legacy((string)$user_detail['password'])) {
                $sec29_rehash = mysqli_real_escape_string($connection_server, bc_hash_password($pass));
                mysqli_query($connection_server, "UPDATE sas_users SET password='$sec29_rehash' WHERE vendor_id='" . (int)$vendor_id . "' AND username='" . mysqli_real_escape_string($connection_server, (string)$user_detail['username']) . "'");
            }

        if ($user_detail["status"] == 1) {
            if (function_exists('bc_mod_is_domain_blocked') && ($domBlk = bc_mod_is_domain_blocked($connection_server, (string)($user_detail['email'] ?? ''), (int)$vendor_id, 'user'))) {
                recordLoginAttempt($user, $ip, 0, $vendor_id);
                echo json_encode(["status" => "error", "message" => "Access Denied: Email domain @" . ($domBlk['domain'] ?? '') . " is blocked."]);
                exit;
            }
            recordLoginAttempt($user, $ip, 1, $vendor_id);

            // Ensure Personal internal DB key is encrypted and auto-rotated every 5 minutes (never returned).
            if (function_exists('bc_api_key_ensure_personal_fresh') && (!function_exists('bc_fintech_developer_api_allowed') || !bc_fintech_developer_api_allowed($user_detail))) {
                bc_api_key_ensure_personal_fresh($user_detail);
            } elseif (empty($user_detail['api_key'])) {
                $new_key = function_exists('bc_api_key_generate_personal_stored')
                    ? bc_api_key_generate_personal_stored()
                    : bin2hex(random_bytes(25));
                $new_key_esc = mysqli_real_escape_string($connection_server, $new_key);
                $secs = defined('BC_PERSONAL_API_KEY_ROTATE_SECONDS') ? max(60, (int)BC_PERSONAL_API_KEY_ROTATE_SECONDS) : 300;
                mysqli_query($connection_server, "UPDATE sas_users SET api_key='$new_key_esc', api_key_created_at=NOW(), api_key_expires_at=DATE_ADD(NOW(), INTERVAL $secs SECOND) WHERE id='".(int)$user_detail['id']."'");
                $user_detail['api_key'] = $new_key;
            }

            $is_kyc_compliant = ($user_detail['kyc_status'] == 2);
            $pin_set = !empty($user_detail['security_pin']);

            // DGV7: mobile apps are personal-account only. Refused before any credential,
            // balance or app session is returned.
            $bc_app_decision = bc_fintech_app_access($user_detail);
            if (!$bc_app_decision['allowed']) {
                recordLoginAttempt($user, $ip, 0, $vendor_id);
                bc_fintech_send_app_denial($bc_app_decision);
            }

            $kyc_enforced = false;
            $kyc_gate_locked = false;
            $pending_checks = [];
            try {
                if (function_exists('isKYCEnforced')) {
                    $kyc_enforced = (bool)isKYCEnforced((int)$vendor_id);
                }
                if (function_exists('bc_kyc_app_confinement_required')) {
                    $kyc_gate_locked = (bool)bc_kyc_app_confinement_required($user_detail);
                }
                if (function_exists('bc_kyc_enabled_checks') && function_exists('bc_kyc_checks_pending')) {
                    $enabled_chk = bc_kyc_enabled_checks($connection_server, (int)$vendor_id);
                    $pending_checks = array_values(bc_kyc_checks_pending($user_detail, $enabled_chk));
                }
            } catch (Throwable $e) {
                $kyc_gate_locked = !$is_kyc_compliant && $kyc_enforced;
            }

            $onboarding_extra = function_exists('bc_app_onboarding_fields')
                ? bc_app_onboarding_fields($connection_server, $user_detail, (int)$vendor_id, $get_vendor)
                : [];
            $bc_login_payload = [
                "status" => "success",
                "message" => "Login successful",
                "data" => array_merge([
                    "username" => $user_detail['username'],
                    "firstname" => $user_detail['firstname'],
                    "lastname" => $user_detail['lastname'],
                    // §29: the developer api_key is never returned to the app (daily app_token below).
                    "api_key" => "",
                    "balance" => $user_detail['balance'],
                    "account_level" => $user_detail['account_level'],
                    "level_name" => accountLevel($user_detail['account_level']),
                    "email" => $user_detail['email'],
                    "phone" => $user_detail['phone_number'],
                    "kyc_verified" => $is_kyc_compliant ? "Yes" : "No",
                    "kyc_status" => (int)$user_detail['kyc_status'],
                    "kyc_enforced" => $kyc_enforced,
                    "kyc_gate_locked" => $kyc_gate_locked,
                    "kyc_reject_reason" => (string)($user_detail['kyc_reject_reason'] ?? ''),
                    "pending_checks" => $pending_checks,
                    "security_pin_set" => $pin_set,
                    "force_password_change" => !empty($user_detail['force_password_change']) ? 1 : 0,
                    "totp_enabled" => (($user_detail['two_factor_type'] ?? 'none') === 'totp') ? 1 : 0,
                    "ai_status" => (int)$get_vendor['ai_status']
                ], $onboarding_extra)
            ];
            // Revocable first-party app session; api_key is never returned and remains encrypted in DB.
            $bc_app_session = bc_app_token_issue($user_detail, $vendor_id, $input['platform'] ?? 'android', $input['device_label'] ?? null);
            if ($bc_app_session) {
                $bc_login_payload['data']['app_token'] = $bc_app_session['token'];
                $bc_login_payload['data']['app_token_expires_at'] = $bc_app_session['expires_at'];
            }
            echo json_encode($bc_login_payload);
        } else {
            recordLoginAttempt($user, $ip, 0, $vendor_id);
            echo json_encode(["status" => "error", "message" => "Account is not active. Status: " . accountStatus($user_detail['status'])]);
        }
    } else {
        recordLoginAttempt($user, $ip, 0, $vendor_id);
        echo json_encode(["status" => "error", "message" => "Incorrect Password"]);
    }
} else {
    recordLoginAttempt($user, $ip, 0, $vendor_id);
    echo json_encode(["status" => "error", "message" => "User does not exist"]);
}

mysqli_close($connection_server);
