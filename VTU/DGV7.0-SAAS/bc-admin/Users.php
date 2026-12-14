<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
header('Cache-Control: no-store, private');
require_once __DIR__ . '/../func/bc-user-action-confirm.php';
    include("../func/bc-admin-config.php");

    /**
     * Identify one of THIS vendor's users the way the Users table rows are identified: by
     * primary key when the browser sends it, otherwise by username.
     *
     * The account-status buttons used to lean on alterUser(), which re-derives the vendor from
     * the request host (resolveVendorID()) and then refuses to write unless
     * "SELECT ... WHERE vendor_id=<host vendor> && username=<name>" returns EXACTLY one row.
     * When the host does not resolve to the admin's vendor, or the browser had to re-encode a
     * username (whitespace, '+', a quote), that returns "failed" on every click - so Block and
     * Delete behaved like dead buttons while no error was ever shown.
     *
     * @return array|false  the sas_users row, or false when this vendor has no such user
     */
    function bc_admin_find_user($user_id, $raw_username)
    {
        global $connection_server, $get_logged_admin_details;

        $vendor_id = (int) ($get_logged_admin_details["id"] ?? 0);
        if ($vendor_id <= 0) {
            return false;
        }

        $user_id = (int) $user_id;
        if ($user_id > 0) {
            $match = "id='$user_id'";
        } else {
            $username = mysqli_real_escape_string($connection_server, trim(strip_tags((string) $raw_username)));
            if ($username === "") {
                return false;
            }
            $match = "username='$username'";
        }

        $query = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vendor_id' && $match LIMIT 1");
        if (!$query || mysqli_num_rows($query) === 0) {
            return false;
        }
        return mysqli_fetch_array($query);
    }

    /**
     * Write one whitelisted column on one of this vendor's users, scoped by primary key.
     * Returns true on success; on failure $error carries mysqli_error() so the admin sees the
     * real reason instead of a generic "cannot be deleted".
     */
    function bc_admin_set_user_column($user_id, $column, $value, &$error)
    {
        global $connection_server, $get_logged_admin_details;

        $error = "";
        if (!in_array($column, array("status", "api_status"), true)) {
            $error = "Unsupported field";
            return false;
        }

        $vendor_id = (int) ($get_logged_admin_details["id"] ?? 0);
        $user_id = (int) $user_id;
        if ($vendor_id <= 0 || $user_id <= 0) {
            $error = "User not found for this vendor";
            return false;
        }

        if ($column === 'api_status') {
            require_once __DIR__ . '/../func/bc-user-api-status.php';
            return bc_user_api_status_save($connection_server,$vendor_id,$user_id,'',$value,$error);
        }
        $value = (int) $value;
        $update = mysqli_query($connection_server, "UPDATE sas_users SET $column='$value' WHERE vendor_id='$vendor_id' && id='$user_id'");
        if (!$update) {
            $error = mysqli_error($connection_server);
            return false;
        }
        return true;
    }

    if(isset($_POST["import-users"])){
        if(isset($_FILES['user-csv']) && $_FILES['user-csv']['error'] == 0){
            $file_tmp = $_FILES['user-csv']['tmp_name'];

            $file = fopen($file_tmp, "r");
            fgetcsv($file); // Skip header row

            while (($column = fgetcsv($file, 10000, ",")) !== FALSE) {
                $fullname = explode(" ", $column[1]);
                $firstname = $fullname[0] ?? '';
                $lastname = $fullname[1] ?? '';
                $othername = $fullname[2] ?? '';

                $username = $column[2];
                $level_map = array("personal" => 1, "business" => 3, "smart earner" => 1, "agent vendor" => 1, "api vendor" => 3);
                $level = $level_map[strtolower(trim($column[3]))] ?? 1;
                $balance = $column[4];
                $phone = $column[5];
                $address = $column[6];
                $referral_username = $column[7];
                $api_status = (strtolower($column[8]) == 'enabled') ? 1 : 0;
                $api_key = $column[9];
                if ((int)$level !== 3) {
                    $api_key = function_exists('bc_api_key_generate_personal_stored')
                        ? bc_api_key_generate_personal_stored()
                        : (function_exists('bc_stepup_seal_secret') ? bc_stepup_seal_secret((string)$api_key !== '' ? (string)$api_key : bin2hex(random_bytes(25))) : bin2hex(random_bytes(25)));
                }
                $security_answer = $column[10];
                $reg_date = date("Y-m-d H:i:s", strtotime($column[11]));

                $referral_id = 0;
                if($referral_username != "Not Referred"){
                    $get_referral = mysqli_fetch_array(mysqli_query($connection_server, "SELECT id FROM sas_users WHERE username = '$referral_username' AND vendor_id = '".$get_logged_admin_details["id"]."'"));
                    if($get_referral){
                        $referral_id = $get_referral['id'];
                    }
                }

                // For simplicity, let's assume email is the same as username and set a default password
                $email = $username;
                $password = password_hash("password123", PASSWORD_DEFAULT);

                $firstname = mysqli_real_escape_string($connection_server, $firstname);
                $lastname = mysqli_real_escape_string($connection_server, $lastname);
                $othername = mysqli_real_escape_string($connection_server, $othername);
                $username = mysqli_real_escape_string($connection_server, $username);
                $email = mysqli_real_escape_string($connection_server, $email);
                $level = mysqli_real_escape_string($connection_server, $level);
                $balance = mysqli_real_escape_string($connection_server, $balance);
                $phone = mysqli_real_escape_string($connection_server, $phone);
                $address = mysqli_real_escape_string($connection_server, $address);
                $api_key = mysqli_real_escape_string($connection_server, $api_key);
                $security_answer = mysqli_real_escape_string($connection_server, $security_answer);

                $sql = "INSERT INTO sas_users (vendor_id, firstname, lastname, othername, username, email, password, account_level, balance, phone_number, home_address, referral_id, api_status, api_key, security_answer, reg_date, status) VALUES ('".$get_logged_admin_details["id"]."', '$firstname', '$lastname', '$othername', '$username', '$email', '$password', '$level', '$balance', '$phone', '$address', '$referral_id', '$api_status', '$api_key', '$security_answer', '$reg_date', '1')";
                mysqli_query($connection_server, $sql);
            }

            fclose($file);
            $_SESSION["product_purchase_response"] = "Users imported successfully.";
        }else{
            $_SESSION["product_purchase_response"] = "Error uploading file.";
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["export-users"])){
        $status = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["status"])));

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=users.csv');
        $output = fopen('php://output', 'w');
        fputcsv($output, array('S/N', 'Fullname', 'Username ID', 'Level', 'Balance', 'Phone number', 'Address', 'Referral', 'API Status', 'APIKey', 'Security Answer', 'Reg Date'));

        $sql = "SELECT * FROM sas_users WHERE vendor_id='".$get_logged_admin_details["id"]."'";
        if($status != 'all'){
            $sql .= " && status='$status'";
        }
        $result = mysqli_query($connection_server, $sql);
        $sn = 1;
        while($row = mysqli_fetch_assoc($result)){
            $fullname = $row['firstname'] . ' ' . $row['lastname'] . ' ' . $row['othername'];
            $referral_username = "Not Referred";
            if(!empty($row["referral_id"]) && is_numeric($row["referral_id"])){
                $get_user_referral_details = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='".$get_logged_admin_details["id"]."' && id='".$row["referral_id"]."'"));
                $referral_username = $get_user_referral_details["username"];
            }

            $api_status = ($row['api_status'] == 1) ? 'Enabled' : 'Disabled';
            $is_biz_export = function_exists('bc_fintech_developer_api_allowed')
                ? bc_fintech_developer_api_allowed($row)
                : ((int)($row['account_level'] ?? 1) === 3);

            fputcsv($output, array(
                $sn++,
                $fullname,
                $row['username'],
                accountLevel($row['account_level']),
                $row['balance'],
                $row['phone_number'],
                $row['home_address'],
                $referral_username,
                $api_status,
                $is_biz_export ? $row['api_key'] : 'Encrypted (App-only)',
                $row['security_answer'],
                formDate($row['reg_date'])
            ));
        }
        fclose($output);
        exit();
    }

    // §33/§10: user account actions (activate / block / delete, API status,
    // permanent delete, "login as user") are POST + CSRF + step-up only.
    // Activations, API enablement, deletes and impersonation need Security
    // PIN + authenticator/email code for every action, including API disable.
    $sec33_gate_ok = false;
    if (isset($_POST['sec33_user_action']) || isset($_POST['sec33_send_code'])) {
        $mode = (string)($_POST['sec33_user_action'] ?? '');
        $status = (string)($_POST['sec33_status'] ?? '');
        if (!in_array($mode, ['status', 'api', 'log', 'permanent'], true)
            || ($mode === 'status' && !in_array($status, ['1', '2', '3'], true))
            || ($mode === 'api' && !in_array($status, ['1', '2'], true))) {
            http_response_code(400); exit('Invalid user action.');
        }
    }
    if (isset($_POST['sec33_send_code'])) {
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        try{$channels=bc_action_channels('sas_vendors',$get_logged_admin_details);}catch(Throwable $e){$channels=['email'=>false];}
        $sec33_send_err = !empty($channels['email']) && function_exists('bc_stepup_send_email_otp')
            ? bc_stepup_send_email_otp((int)$get_logged_admin_details['id'], (string)$get_logged_admin_details['email'], (string)$get_logged_admin_details['email'], 'user_account_action', 'User Account Action')
            : 'Verification is unavailable.';
        bc_user_action_otp_ajax($sec33_send_err);
        $_SESSION["product_purchase_response"] = $sec33_send_err === '' ? "Verification code sent to your email." : "Error: $sec33_send_err";
        header("Location: " . bc_user_action_confirmation_url($_POST));
        exit();
    }
    if (isset($_POST['sec33_user_action'])) {
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $sec33_mode = (string)$_POST['sec33_user_action'];
        $sec33_status = (string)($_POST['sec33_status'] ?? '');
        $sec33_factor = (string)($_POST['sec_factor'] ?? '');
        $sec33_input = ['pin' => (string)($_POST['sec_pin'] ?? ''), 'otp_code' => $sec33_factor, 'totp_code' => $sec33_factor, 'factor_method'=>(string)($_POST['factor_method']??'auto')];
        $sec33_err = function_exists('bc_stepup_admin_verify')
            ? bc_stepup_admin_verify($get_logged_admin_details, $sec33_input, 'user_account_action')
            : 'Verification is unavailable.';
        if ($sec33_err !== '') {
            $_SESSION["product_purchase_response"] = "Error: " . $sec33_err;
            header("Location: " . bc_user_action_confirmation_url($_POST));
            exit();
        }
        unset($_GET['account-status'], $_GET['account-api-status'], $_GET['account-log'], $_GET['login-as']);
        unset($_POST['permanent-delete-user']); // Only the verified permanent mode may set this.
        $sec33_gate_ok = true;
        $GLOBALS['sec33_verified'] = true;
        if (function_exists('bc_sec_audit')) bc_sec_audit((int)$get_logged_admin_details['id'], 'admin', (string)$get_logged_admin_details['email'], 'user_' . $sec33_mode . '_action', 'user#' . (int)($_POST['account-user-id'] ?? 0), $sec33_mode . ' ' . $sec33_status);
        if ($sec33_mode === 'status') {
            $_GET['account-status'] = $sec33_status;
            $_GET['account-user-id'] = $_POST['account-user-id'] ?? '';
            $_GET['account-username'] = $_POST['account-username'] ?? '';
        } elseif ($sec33_mode === 'api') {
            $_GET['account-api-status'] = $sec33_status;
            $_GET['account-user-id'] = $_POST['account-user-id'] ?? '';
            $_GET['account-username'] = $_POST['account-username'] ?? '';
        } elseif ($sec33_mode === 'log') {
            $_GET['account-log'] = $_POST['account-user-id'] ?? '';
        } elseif ($sec33_mode === 'permanent') {
            $_POST['permanent-delete-user'] = '1';
        }
    }
    if (!$sec33_gate_ok && (isset($_GET["account-status"]) || isset($_GET["account-api-status"]) || isset($_GET["account-log"]))) {
        $_SESSION["product_purchase_response"] = "Error: that action now needs the secure confirmation form (PIN + authenticator code).";
        header("Location: /bc-admin/Users.php");
        exit();
    }

    if(isset($_GET["account-status"])){
        $status = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-status"])));
        $account_user = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-username"] ?? "")));
        $account_user_id = isset($_GET["account-user-id"]) ? (int) $_GET["account-user-id"] : 0;
        $statusArray = array(1, 2, 3);
        $statusVerbArray = array(1 => "activated", 2 => "deactivated", 3 => "deleted");
        $json_response_array = array("desc" => "Unexpected error");
        if(is_numeric($status)){
            if(in_array($status, $statusArray)){
                $send_mail_to_user = false;
                // Resolve the row the same way the table listed it - by id when the browser sends
                // it, otherwise by username - inside THIS vendor. Never via alterUser(), which
                // re-derives the vendor from the request host and needs exactly one matching row.
                $get_user_details = bc_admin_find_user($account_user_id, $_GET["account-username"] ?? "");
                if(!$get_user_details){
                    $json_response_array = array("desc" => "User not found for this vendor");
                }else{
                    $account_user = $get_user_details["username"];
                    $account_update_error = "";
                    $status_updated = false;
                    if ((int)$status === 3 && function_exists('bc_mod_soft_delete_user')) {
                        $softRes = bc_mod_soft_delete_user($connection_server, (int)$get_logged_admin_details["id"], (int)$get_user_details["id"]);
                        $status_updated = !empty($softRes['ok']);
                        $account_update_error = $softRes['message'] ?? '';
                    } else {
                        $status_updated = bc_admin_set_user_column($get_user_details["id"], "status", $status, $account_update_error);
                    }
                    if($status_updated){
                        $send_mail_to_user = true;
                        $msg = ucwords($account_user." account ".$statusVerbArray[$status]." successfully");
                        if (in_array((int)$status, array(2, 3), true) && function_exists('bc_mod_apply_account_blocks')
                            && (!empty($_POST['mod_block_domain']) || !empty($_POST['mod_block_ip_pool'])
                                || trim((string)($_POST['mod_extra_domains'] ?? '')) !== ''
                                || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '')) {
                            $modRes = bc_mod_apply_account_blocks(
                                $connection_server,
                                (int)$get_logged_admin_details["id"],
                                'user',
                                $get_user_details,
                                array(
                                    'block_domain' => !empty($_POST['mod_block_domain']) || trim((string)($_POST['mod_extra_domains'] ?? '')) !== '',
                                    'allow_public_domain' => !empty($_POST['mod_allow_public_domain']),
                                    'extra_domains' => (string)($_POST['mod_extra_domains'] ?? ''),
                                    'block_ip_pool' => !empty($_POST['mod_block_ip_pool']) || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '',
                                    'extra_cidrs' => (string)($_POST['mod_extra_cidrs'] ?? ''),
                                    'reason' => (string)($_POST['mod_reason'] ?? ''),
                                ),
                                (string)($get_logged_admin_details['email'] ?? ''),
                                (string)($_SERVER['REMOTE_ADDR'] ?? '')
                            );
                            if (!empty($modRes['notes'])) {
                                $msg .= '. ' . implode('; ', $modRes['notes']);
                            }
                            if (!empty($modRes['warnings'])) {
                                $msg .= ' (' . implode('; ', $modRes['warnings']) . ')';
                            }
                        }
                        $json_response_array = array("desc" => $msg);
                    }else{
                        $json_response_array = array("desc" => ucwords($account_user." account cannot be ".$statusVerbArray[$status]).($account_update_error !== "" ? " - ".$account_update_error : ""));
                    }

                    if($send_mail_to_user == true){
                        // Email Beginning
                        $log_template_encoded_text_array = array("{firstname}" => $get_user_details["firstname"], "{lastname}" => $get_user_details["lastname"], "{account_status}" => accountStatus($status));
                        $raw_log_template_subject = getUserEmailTemplate('user-account-status','subject');
                        $raw_log_template_body = getUserEmailTemplate('user-account-status','body');
                        foreach($log_template_encoded_text_array as $array_key => $array_val){
                            $raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
                            $raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
                        }
                        sendVendorEmail($get_user_details["email"], $raw_log_template_subject, $raw_log_template_body);
                        // Email End
                    }
                }
            }else{
                //Invalid Status Code
                $json_response_array = array("desc" => "Invalid Status Code");
            }
        }else{
            //Non-numeric string
            $json_response_array = array("desc" => "Non-numeric string");
        }
        $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Unexpected error";
        header("Location: /bc-admin/Users.php");
        exit;
    }

    // §29: force one user to change password at next sign-in (CSRF-protected;
    // the module also revokes their app sessions and writes the audit event).
    if(isset($_POST["force-user-password-change"])){
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $force_uid = isset($_POST["account-user-id"]) ? (int) $_POST["account-user-id"] : 0;
        $get_user_details = bc_admin_find_user($force_uid, $_POST["account-username"] ?? "");
        if ($get_user_details && function_exists('bc_force_password_change') && bc_force_password_change((int)$get_logged_admin_details["id"], (int)$get_user_details["id"])) {
            $_SESSION["product_purchase_response"] = ucwords($get_user_details["username"]." must change their password and security PIN at next sign-in; their app sessions were revoked.");
        } else {
            $_SESSION["product_purchase_response"] = "Error: Could not force a password change for that account.";
        }
        header("Location: /bc-admin/Users.php");
        exit();
    }

    // Stop forced password + security PIN change for a single user so they can log in normally.
    if(isset($_POST["clear-user-password-change"])){
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $clear_uid = isset($_POST["account-user-id"]) ? (int) $_POST["account-user-id"] : 0;
        $get_user_details = bc_admin_find_user($clear_uid, $_POST["account-username"] ?? "");
        if ($get_user_details && function_exists('bc_clear_force_password_change') && bc_clear_force_password_change((int)$get_logged_admin_details["id"], (int)$get_user_details["id"])) {
            $_SESSION["product_purchase_response"] = ucwords($get_user_details["username"]." is no longer required to complete a forced password and security PIN change and can log in normally.");
        } else {
            $_SESSION["product_purchase_response"] = "Error: Could not clear forced password and security PIN change for that account.";
        }
        header("Location: /bc-admin/Users.php");
        exit();
    }

    // §29: force EVERY user of this vendor to change password — high-impact,
    // so it needs CSRF + admin PIN + authenticator/email step-up.
    if(isset($_POST["force-all-password-change"])){
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $sec29_err = function_exists('bc_stepup_admin_verify') ? bc_stepup_admin_verify($get_logged_admin_details, $_POST, 'force_password_change_all') : 'Verification is unavailable.';
        if ($sec29_err === '' && function_exists('bc_force_password_change') && bc_force_password_change((int)$get_logged_admin_details["id"], 0)) {
            $_SESSION["product_purchase_response"] = "All users must now change their password and security PIN at next sign-in; app sessions were revoked.";
        } else {
            $_SESSION["product_purchase_response"] = "Error: " . ($sec29_err !== '' ? $sec29_err : "Could not force password changes.");
        }
        header("Location: /bc-admin/Users.php");
        exit();
    }

    // Stop forced password + security PIN change for ALL pending users of this vendor
    // (CSRF + admin PIN + authenticator/email step-up).
    if(isset($_POST["clear-all-password-change"])){
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $sec29_err = function_exists('bc_stepup_admin_verify') ? bc_stepup_admin_verify($get_logged_admin_details, $_POST, 'force_password_change_all') : 'Verification is unavailable.';
        if ($sec29_err === '' && function_exists('bc_clear_force_password_change') && bc_clear_force_password_change((int)$get_logged_admin_details["id"], 0)) {
            $_SESSION["product_purchase_response"] = "Forced password and security PIN change has been stopped for all pending users; they can now log in normally.";
        } else {
            $_SESSION["product_purchase_response"] = "Error: " . ($sec29_err !== '' ? $sec29_err : "Could not stop forced password and security PIN changes.");
        }
        header("Location: /bc-admin/Users.php");
        exit();
    }

    // §29: emailed step-up code for the force-all action.
    if(isset($_POST["send_stepup_code"])){
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $send_err = function_exists('bc_stepup_send_email_otp') ? bc_stepup_send_email_otp((int)$get_logged_admin_details['id'], (string)$get_logged_admin_details['email'], (string)$get_logged_admin_details['email'], 'force_password_change_all', 'Force Password Change') : 'Verification is unavailable.';
        $_SESSION["product_purchase_response"] = $send_err === '' ? "Verification code sent to your email." : "Error: $send_err";
        header("Location: /bc-admin/Users.php");
        exit();
    }

    if(isset($_POST["permanent-delete-user"])){
        // §33: permanent deletion only via the step-up gate above.
        if (empty($GLOBALS['sec33_verified'])) {
            $_SESSION["product_purchase_response"] = "Error: permanent deletion needs the secure confirmation form (PIN + authenticator code).";
            header("Location: /bc-admin/Users.php");
            exit();
        }
        $account_user_id = isset($_POST["account-user-id"]) ? (int) $_POST["account-user-id"] : 0;
        $account_user = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["account-username"] ?? "")));
        $get_user_details = bc_admin_find_user($account_user_id, $_POST["account-username"] ?? "");

        if($get_user_details){
            $modNotes = array();
            $modWarnings = array();
            if (function_exists('bc_mod_apply_account_blocks')
                && (!empty($_POST['mod_block_domain']) || !empty($_POST['mod_block_ip_pool'])
                    || trim((string)($_POST['mod_extra_domains'] ?? '')) !== ''
                    || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '')) {
                $modRes = bc_mod_apply_account_blocks(
                    $connection_server,
                    (int)$get_logged_admin_details["id"],
                    'user',
                    $get_user_details,
                    array(
                        'block_domain' => !empty($_POST['mod_block_domain']) || trim((string)($_POST['mod_extra_domains'] ?? '')) !== '',
                        'allow_public_domain' => !empty($_POST['mod_allow_public_domain']),
                        'extra_domains' => (string)($_POST['mod_extra_domains'] ?? ''),
                        'block_ip_pool' => !empty($_POST['mod_block_ip_pool']) || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '',
                        'extra_cidrs' => (string)($_POST['mod_extra_cidrs'] ?? ''),
                        'reason' => (string)($_POST['mod_reason'] ?? ''),
                    ),
                    (string)($get_logged_admin_details['email'] ?? ''),
                    (string)($_SERVER['REMOTE_ADDR'] ?? '')
                );
                $modNotes = $modRes['notes'] ?? array();
                $modWarnings = $modRes['warnings'] ?? array();
            }

            $delRes = function_exists('bc_mod_permanently_delete_user')
                ? bc_mod_permanently_delete_user($connection_server, (int)$get_logged_admin_details["id"], (int)$get_user_details["id"], false)
                : array('ok' => (mysqli_query($connection_server, "DELETE FROM sas_users WHERE vendor_id='".$get_logged_admin_details["id"]."' && id='".(int) $get_user_details["id"]."'") && mysqli_affected_rows($connection_server) > 0));
            if(!empty($delRes['ok'])){
                $msg = ucwords($get_user_details["username"]." account permanently deleted successfully");
                if (!empty($modNotes)) $msg .= '. ' . implode('; ', $modNotes);
                if (!empty($modWarnings)) $msg .= ' (' . implode('; ', $modWarnings) . ')';
                $_SESSION["product_purchase_response"] = $msg;
            } else {
                $_SESSION["product_purchase_response"] = "Error: Could not permanently delete ".$get_user_details["username"].(!empty($delRes['message']) ? ' — '.$delRes['message'] : '');
            }
        } else {
            $_SESSION["product_purchase_response"] = "Error: Could not permanently delete ".($account_user !== "" ? $account_user : "user");
        }
        header("Location: /bc-admin/Users.php");
        exit();
    }

    if(isset($_POST["mod-user-block"])){
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $mod_uid = isset($_POST["account-user-id"]) ? (int) $_POST["account-user-id"] : 0;
        $get_user_details = bc_admin_find_user($mod_uid, $_POST["account-username"] ?? "");
        if (!$get_user_details) {
            $_SESSION["product_purchase_response"] = "Error: User not found for this vendor.";
        } elseif (function_exists('bc_mod_apply_account_blocks')) {
            $modRes = bc_mod_apply_account_blocks(
                $connection_server,
                (int)$get_logged_admin_details["id"],
                'user',
                $get_user_details,
                array(
                    'block_domain' => !empty($_POST['mod_block_domain']) || trim((string)($_POST['mod_extra_domains'] ?? '')) !== '',
                    'allow_public_domain' => !empty($_POST['mod_allow_public_domain']),
                    'extra_domains' => (string)($_POST['mod_extra_domains'] ?? ''),
                    'block_ip_pool' => !empty($_POST['mod_block_ip_pool']) || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '',
                    'extra_cidrs' => (string)($_POST['mod_extra_cidrs'] ?? ''),
                    'reason' => (string)($_POST['mod_reason'] ?? ''),
                ),
                (string)($get_logged_admin_details['email'] ?? ''),
                (string)($_SERVER['REMOTE_ADDR'] ?? '')
            );
            $parts = array_merge($modRes['notes'] ?? array(), $modRes['warnings'] ?? array());
            $_SESSION["product_purchase_response"] = !empty($parts) ? implode('. ', $parts) : "No domain or IP pool was selected to block.";
            if (function_exists('bc_sec_audit') && !empty($modRes['notes'])) {
                bc_sec_audit((int)$get_logged_admin_details['id'], 'admin', (string)$get_logged_admin_details['email'], 'user_moderation_block', 'user#' . (int)$get_user_details['id'], implode('; ', $modRes['notes']));
            }
        }
        header("Location: /bc-admin/Users.php");
        exit();
    }

    if(isset($_POST["bulk-user-action"])){
        $bulk_action = isset($_POST["bulk-user-action"]) ? trim(strip_tags($_POST["bulk-user-action"])) : "";
        // Closed set of actions; the request never names a column or a value directly.
        if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification is unavailable.'); }
        bc_validate_csrf();
        $bulk_actions = array(
            "activate"         => array("column" => "status", "value" => 1, "label" => "activated"),
            "block"            => array("column" => "status", "value" => 2, "label" => "blocked"),
            "delete"           => array("column" => "status", "value" => 3, "label" => "deleted"),
            "permanent-delete" => array("column" => "", "value" => "", "label" => "permanently deleted"),
            "force-password-change" => array("column" => "", "value" => "", "label" => "flagged for a forced password change"),
            "clear-password-change" => array("column" => "", "value" => "", "label" => "cleared from forced password & security PIN change"),
        );

        // Only ids, deduplicated, and only this vendor's rows are ever touched.
        $bulk_ids = array();
        if (isset($_POST["bulk-user-ids"]) && is_array($_POST["bulk-user-ids"])) {
            foreach ($_POST["bulk-user-ids"] as $raw_bulk_id) {
                $clean_bulk_id = (int) $raw_bulk_id;
                if ($clean_bulk_id > 0) {
                    $bulk_ids[$clean_bulk_id] = $clean_bulk_id;
                }
            }
        }
        $bulk_ids = array_values($bulk_ids);

        if (!isset($bulk_actions[$bulk_action])) {
            $_SESSION["product_purchase_response"] = "Please choose an action to apply.";
        } elseif (count($bulk_ids) === 0) {
            $_SESSION["product_purchase_response"] = "No accounts were selected.";
        } elseif (count($bulk_ids) > 500) {
            $_SESSION["product_purchase_response"] = "Too many accounts selected at once (".count($bulk_ids)."). Please select 500 or fewer.";
        } else {
            $action_details = $bulk_actions[$bulk_action];
            $bulk_vendor_id = (int) $get_logged_admin_details["id"];
            $bulk_id_list = implode(",", $bulk_ids);
            $bulk_selection = mysqli_query($connection_server, "SELECT id, status FROM sas_users WHERE vendor_id='$bulk_vendor_id' && id IN ($bulk_id_list)");

            $bulk_applied = 0;
            $bulk_failed = 0;
            $bulk_skipped = 0;
            if ($bulk_selection) {
                while ($bulk_row = mysqli_fetch_assoc($bulk_selection)) {
                    $bulk_row_id = (int) $bulk_row["id"];
                    if ($bulk_action === "force-password-change") {
                        // §29: flag + app-token revocation + audit per account.
                        if (function_exists('bc_force_password_change') && bc_force_password_change($bulk_vendor_id, $bulk_row_id)) {
                            $bulk_applied++;
                        } else {
                            $bulk_failed++;
                        }
                        continue;
                    }
                    if ($bulk_action === "clear-password-change") {
                        if (function_exists('bc_clear_force_password_change') && bc_clear_force_password_change($bulk_vendor_id, $bulk_row_id)) {
                            $bulk_applied++;
                        } else {
                            $bulk_failed++;
                        }
                        continue;
                    }
                    if ($bulk_action === "permanent-delete") {
                        $delRes = function_exists('bc_mod_permanently_delete_user')
                            ? bc_mod_permanently_delete_user($connection_server, $bulk_vendor_id, $bulk_row_id, false)
                            : array('ok' => (mysqli_query($connection_server, "DELETE FROM sas_users WHERE vendor_id='$bulk_vendor_id' && id='$bulk_row_id'") && mysqli_affected_rows($connection_server) > 0));
                        if (!empty($delRes['ok'])) {
                            $bulk_applied++;
                        } else {
                            $bulk_failed++;
                        }
                    } elseif ($bulk_action === "delete" && function_exists('bc_mod_soft_delete_user')) {
                        $softRes = bc_mod_soft_delete_user($connection_server, $bulk_vendor_id, $bulk_row_id);
                        if (!empty($softRes['ok'])) {
                            $bulk_applied++;
                        } else {
                            $bulk_failed++;
                        }
                    } else {
                        $bulk_error = "";
                        if (bc_admin_set_user_column($bulk_row_id, $action_details["column"], $action_details["value"], $bulk_error)) {
                            $bulk_applied++;
                        } else {
                            $bulk_failed++;
                        }
                    }
                }
            }

            // Note: unlike the single-row status buttons this sends no email per user - one SMTP
            // round trip per account would make a large selection time out mid-request.
            $bulk_message = $bulk_applied . " of " . count($bulk_ids) . " selected account(s) " . $action_details["label"] . ".";
            if ($bulk_skipped > 0) {
                $bulk_message .= " " . $bulk_skipped . " skipped because they are not in the Deleted state.";
            }
            if ($bulk_failed > 0) {
                $bulk_message .= " " . $bulk_failed . " could not be updated.";
            }
            $_SESSION["product_purchase_response"] = $bulk_message;
        }
        header("Location: /bc-admin/Users.php");
        exit();
    }

    if(isset($_GET["account-api-status"])){
        $status = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-api-status"])));
        $account_user = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-username"] ?? "")));
        $account_user_id = isset($_GET["account-user-id"]) ? (int) $_GET["account-user-id"] : 0;
        $statusArray = array(1, 2);
        $statusArrayValue = array(1 => "Activated", 2 => "Deactivated");
        $json_response_array = array("desc" => "Unexpected error");

        if(is_numeric($status)){
            if(in_array($status, $statusArray)){
                $send_mail_to_user = false;
                $get_user_details = bc_admin_find_user($account_user_id, $_GET["account-username"] ?? "");
                if(!$get_user_details){
                    $json_response_array = array("desc" => "User not found for this vendor");
                }else{
                    $account_user = $get_user_details["username"];
                    $account_update_error = "";
                    if(bc_admin_set_user_column($get_user_details["id"], "api_status", $status, $account_update_error)){
                        $send_mail_to_user = true;
                        $json_response_array = array("desc" => ucwords($account_user." API access ".strtolower($statusArrayValue[$status])." and confirmed saved. Existing KYC, tenant service and API-key expiry policies still apply."));
                    }else{
                        $json_response_array = array("desc" => ucwords($account_user." API access cannot be ".strtolower($statusArrayValue[$status])).($account_update_error !== "" ? " - ".$account_update_error : ""));
                    }

                    if($send_mail_to_user == true){
                        // Email Beginning
                        $log_template_encoded_text_array = array("{firstname}" => $get_user_details["firstname"], "{lastname}" => $get_user_details["lastname"], "{api_status}" => $statusArrayValue[$status]);
                        $raw_log_template_subject = getUserEmailTemplate('user-api-status','subject');
                        $raw_log_template_body = getUserEmailTemplate('user-api-status','body');
                        foreach($log_template_encoded_text_array as $array_key => $array_val){
                            $raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
                            $raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
                        }
                        sendVendorEmail($get_user_details["email"], $raw_log_template_subject, $raw_log_template_body);
                        // Email End
                    }
                }
            }else{
                //Invalid Status Code
                $json_response_array = array("desc" => "Invalid Status Code");
            }
        }else{
            //Non-numeric string
            $json_response_array = array("desc" => "Non-numeric string");
        }
        $_SESSION["product_purchase_response"] = $json_response_array["desc"] ?? "Unexpected error";
        header("Location: /bc-admin/Users.php");
        exit;
    }

    if(isset($_GET["account-log"])){
        $account_log = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-log"])));
        if(is_numeric($account_log)){
            if($account_log >= 1){
			    $get_logged_user_query = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='".$get_logged_admin_details["id"]."' && id='$account_log'");
                if(mysqli_num_rows($get_logged_user_query) == 1){
                    $get_user_info = mysqli_fetch_array($get_logged_user_query);
                    $_SESSION["user_session"] = $get_user_info["username"];
                    session_regenerate_id(true);bc_browser_binding_stamp('user',$get_user_info);bc_auth_epoch_stamp();
                    $_SESSION["admin_to_user_redirect"] = true;
                    $json_response_array = array("desc" => "Redirecting to user dashboard...");
                    $json_response_encode = json_encode($json_response_array, true);
                }else{
                    if(mysqli_num_rows($get_logged_user_query) < 1){
                        $json_response_array = array("desc" => "Error: User not Exists");
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        if(mysqli_num_rows($get_logged_user_query) > 1){
                            $json_response_array = array("desc" => "Error: Duplicate User Accounts");
                            $json_response_encode = json_encode($json_response_array,true);
                        }
                    }
                }
            }else{
                //Invalid Account ID
                $json_response_array = array("desc" => "Invalid Account ID");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            //Non-numeric string
            $json_response_array = array("desc" => "Non-numeric string");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: /bc-admin/Users.php");
        exit;
    }

?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Users | " . ($get_all_super_admin_site_details["site_title"] ?? 'DGV7 Platform'), array("area" => "admin"));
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

.pk-app__wrap .avatar,.pk-app__wrap .user-avatar{box-shadow:inset 0 1px 0 rgba(255,255,255,.25)}
</style>
<?php
    	//Redirect To User Page
    	if(isset($_SESSION["admin_to_user_redirect"]) && ($_SESSION["admin_to_user_redirect"] == true)){
    		echo '<script>	window.onload = function(){	window.open("'.$web_http_host.'/web/Dashboard.php","_blank");	}	</script>';
    	}
    ?>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "USERS", "crumb" => "Home / Users")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row">
        <!-- Stats Summary Cards -->
        <div class="col-xxl-3 col-md-6 mb-4">
          <div class="card info-card sales-card shadow-sm border-0 rounded-4">
            <div class="card-body">
              <h5 class="card-title">Total Users <span>| Platform</span></h5>
              <div class="d-flex align-items-center">
                <div class="card-icon rounded-circle d-flex align-items-center justify-content-center bg-primary bg-opacity-10 text-primary">
                  <i class="bi bi-people"></i>
                </div>
                <div class="ps-3">
                  <h6 id="stat-total-users">0</h6>
                  <span class="text-muted small pt-2">Registered</span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="col-xxl-3 col-md-6 mb-4">
          <div class="card info-card revenue-card shadow-sm border-0 rounded-4">
            <div class="card-body">
              <h5 class="card-title">Active <span>| Accounts</span></h5>
              <div class="d-flex align-items-center">
                <div class="card-icon rounded-circle d-flex align-items-center justify-content-center bg-success bg-opacity-10 text-success">
                  <i class="bi bi-check-circle"></i>
                </div>
                <div class="ps-3">
                  <h6 id="stat-active-users">0</h6>
                  <span class="text-muted small pt-2">Enabled</span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="col-xxl-3 col-md-6 mb-4">
          <div class="card info-card customers-card shadow-sm border-0 rounded-4">
            <div class="card-body">
              <h5 class="card-title">Blocked <span>| Restrictions</span></h5>
              <div class="d-flex align-items-center">
                <div class="card-icon rounded-circle d-flex align-items-center justify-content-center bg-warning bg-opacity-10 text-warning">
                  <i class="bi bi-exclamation-triangle"></i>
                </div>
                <div class="ps-3">
                  <h6 id="stat-blocked-users">0</h6>
                  <span class="text-muted small pt-2">Suspended</span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="col-xxl-3 col-md-6 mb-4">
          <div class="card info-card customers-card shadow-sm border-0 rounded-4">
            <div class="card-body">
              <h5 class="card-title">Deleted <span>| Archived</span></h5>
              <div class="d-flex align-items-center">
                <div class="card-icon rounded-circle d-flex align-items-center justify-content-center bg-danger bg-opacity-10 text-danger">
                  <i class="bi bi-trash"></i>
                </div>
                <div class="ps-3">
                  <h6 id="stat-deleted-users">0</h6>
                  <span class="text-muted small pt-2">Removed</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="col-12">
        <div class="card shadow-sm border-0 rounded-4 mb-4">
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0">Admin Tools</h5>
                    <div class="d-flex gap-2">
                        <button class="btn btn-outline-primary btn-sm rounded-pill px-3" type="button" data-bs-toggle="collapse" data-bs-target="#importExportCollapse">
                            <i class="bi bi-tools me-1"></i> Import/Export
                        </button>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="input-group">
                            <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                            <input id="user-search-input" type="text" placeholder="Search by Email, Username, Phone, Name..." class="form-control border-start-0" />
                        </div>
                    </div>
                    <div class="col-md-3">
                        <select id="user-status-filter" class="form-select">
                            <option value="1">Active Accounts</option>
                            <option value="2">Blocked Accounts</option>
                            <option value="3">Deleted Accounts</option>
                            <option value="pending_reset">Pending Password &amp; PIN Reset</option>
                            <option value="complied_reset">Complied (Password &amp; PIN Ready)</option>
                            <option value="all">All Accounts</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <input id="user-name-filter" type="text" placeholder="Filter by name (A-Z)" class="form-control" />
                    </div>
                </div>
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <div class="input-group">
                            <span class="input-group-text bg-white">Wallet</span>
                            <input id="user-wallet-min" type="number" min="0" step="0.01" placeholder="From" class="form-control" />
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="input-group">
                            <span class="input-group-text bg-white">Wallet</span>
                            <input id="user-wallet-max" type="number" min="0" step="0.01" placeholder="To" class="form-control" />
                        </div>
                    </div>
                    <div class="col-md-3">
                        <select id="user-sort-filter" class="form-select">
                            <option value="newest">Sort: Newest first</option>
                            <option value="oldest">Sort: Oldest first</option>
                            <option value="name_az">Sort: Name A-Z</option>
                            <option value="name_za">Sort: Name Z-A</option>
                            <option value="username_az">Sort: Username A-Z</option>
                            <option value="username_za">Sort: Username Z-A</option>
                            <option value="wallet_high">Sort: Wallet 9-0 (high to low)</option>
                            <option value="wallet_low">Sort: Wallet 0-9 (low to high)</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button type="button" onclick="fetchUsers(1)" class="btn btn-primary flex-fill">Apply Filter</button>
                        <button type="button" onclick="resetUserFilters()" class="btn btn-outline-secondary" title="Clear all filters"><i class="bi bi-arrow-counterclockwise"></i></button>
                    </div>
                </div>

                <div class="collapse" id="importExportCollapse">
                    <div class="row g-4 pt-3 border-top">
                        <div class="col-md-6 border-end">
                            <h6 class="fw-bold small text-muted text-uppercase mb-3">Import Users (CSV)</h6>
                            <form method="post" action="Users.php" enctype="multipart/form-data">
                                <div class="input-group">
                                    <input type="file" name="user-csv" class="form-control" accept=".csv" required>
                                    <button name="import-users" type="submit" class="btn btn-primary">Import</button>
                                </div>
                            </form>
                        </div>
                        <div class="col-md-6">
                            <h6 class="fw-bold small text-muted text-uppercase mb-3">Export Users</h6>
                            <form method="post" action="Users.php" class="d-flex gap-2">
                                <select name="status" class="form-select">
                                    <option value="all">All Status</option>
                                    <option value="1">Active Only</option>
                                    <option value="2">Blocked Only</option>
                                    <option value="3">Deleted Only</option>
                                </select>
                                <button name="export-users" type="submit" class="btn btn-primary text-nowrap">Export CSV</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-primary" id="user-table-header">Users List</h6>
                <div id="pagination-top"></div>
            </div>
            <div id="bulk-action-bar" class="d-none align-items-center justify-content-between gap-2 px-4 py-2 border-bottom bg-primary bg-opacity-10">
                <div class="small fw-bold text-primary"><span id="bulk-selected-count">0</span> account(s) selected</div>
                <div class="d-flex align-items-center gap-2">
                    <select id="bulk-action-select" class="form-select form-select-sm" style="width: 230px;">
                        <option value="">Choose an action...</option>
                        <option value="activate">Activate accounts</option>
                        <option value="block">Block accounts</option>
                        <option value="delete">Delete accounts</option>
                        <option value="permanent-delete">Permanently delete</option>
                        <option value="force-password-change">Force password change</option>
                        <option value="clear-password-change">Stop force password &amp; PIN change</option>
                    </select>
                    <button type="button" class="btn btn-sm btn-danger" onclick="applyBulkAction()">Apply to selected</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="clearUserSelection()">Clear</button>
                </div>
            </div>
            <?php $sec29_compliance = function_exists('bc_force_password_compliance_stats') ? bc_force_password_compliance_stats((int)$get_logged_admin_details["id"]) : array('total' => 0, 'pending' => 0, 'complied' => 0, 'pin_ready' => 0, 'completed_forced' => 0); ?>
            <div class="px-4 py-2 border-bottom bg-warning bg-opacity-10">
                <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="small fw-bold text-dark"><i class="bi bi-shield-check me-1 text-success"></i>Password &amp; Security PIN Compliance:</span>
                        <span class="badge bg-success text-white px-2 py-1">Complied: <span id="stat-forced-complied"><?php echo (int)$sec29_compliance['complied']; ?></span></span>
                        <span class="badge bg-warning text-dark px-2 py-1">Pending Reset: <span id="stat-forced-pending"><?php echo (int)$sec29_compliance['pending']; ?></span></span>
                        <span class="badge bg-primary bg-opacity-10 text-primary px-2 py-1">PIN Ready (No Reset Pending): <span id="stat-pin-ready"><?php echo (int)$sec29_compliance['pin_ready']; ?></span></span>
                    </div>
                    <span class="small text-muted">Users forced to reset cannot log in until they complete password + security PIN setup or you stop it below.</span>
                </div>
                <form method="post" class="d-flex align-items-center gap-2 flex-wrap m-0">
                    <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                    <span class="small fw-bold text-dark"><i class="bi bi-shield-lock me-1"></i>Security:</span>
                    <span class="small text-muted">Force or stop password &amp; security PIN change for all users:</span>
                    <input type="password" name="pin" maxlength="4" inputmode="numeric" placeholder="PIN" class="form-control form-control-sm" style="width:80px;">
                    <input type="text" name="otp_code" maxlength="6" inputmode="numeric" placeholder="2FA code" class="form-control form-control-sm" style="width:110px;">
                    <input type="hidden" name="totp_code" value="">
                    <button type="submit" name="send_stepup_code" value="1" formnovalidate class="btn btn-sm btn-outline-primary">Email me a code</button>
                    <button type="submit" name="force-all-password-change" value="1" class="btn btn-sm btn-warning" onclick="return confirm('Force ALL users to change their password and security PIN at next sign-in?')">Force for all users</button>
                    <button type="submit" name="clear-all-password-change" value="1" class="btn btn-sm btn-success" onclick="return confirm('Stop forced password and security PIN change for all pending users so they can log in normally?')">Stop force change for all users</button>
                </form>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" style="font-size: 0.85rem;">
                    <thead class="bg-light">
                      <tr>
                          <th class="ps-3" style="width: 36px;"><input class="form-check-input" type="checkbox" id="user-select-all" title="Select every account on this page" /></th>
                          <th class="ps-4">S/N</th><th>User Info</th><th>Account Details</th><th>Financials</th><th>Security & API</th><th>Dates</th><th class="pe-4">Actions</th>
                      </tr>
                    </thead>
                    <tbody id="user-table-body">
                        <!-- Content loaded via AJAX -->
                        <tr><td colspan="8" class="text-center py-5"><div class="spinner-border text-primary"></div></td></tr>
                    </tbody>
                </table>
                </div>
            </div>
            <div class="card-footer bg-white py-3">
                <div id="pagination-bottom" class="d-flex justify-content-center gap-2"></div>
            </div>
        </div>

        </div>
      </div>
    </section>



    <script>
    (function () {
    // Accounts ticked for a bulk action. Kept across pages of the same filter so a larger batch
    // can be assembled, and dropped whenever the filter itself changes.
    let selectedUserIds = new Set();
    let usersFetchController = null;
    let usersFetchSeq = 0;
    let usersPageInitialized = false;

    function initUsersPage() {
        if (usersPageInitialized) return;
        usersPageInitialized = true;
        fetchUsers(1);

        // Any free-text filter re-queries after a pause.
        let filterTimeout = null;
        const onFilterTyped = function() {
            clearTimeout(filterTimeout);
            filterTimeout = setTimeout(() => {
                clearUserSelection();
                fetchUsers(1);
            }, 500);
        };
        ["user-search-input", "user-name-filter", "user-wallet-min", "user-wallet-max"].forEach((id) => {
            const el = document.getElementById(id);
            if (el) el.addEventListener("input", onFilterTyped);
        });

        ["user-status-filter", "user-sort-filter"].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener("change", function() {
                    clearUserSelection();
                    fetchUsers(1);
                });
            }
        });

        const selectAllEl = document.getElementById("user-select-all");
        if (selectAllEl) {
            selectAllEl.addEventListener("change", function() {
                toggleSelectAll(this.checked);
            });
        }
    }

    if (window.__pkAdmSpaMounting || document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initUsersPage);
    } else {
        initUsersPage();
    }

    // Every filter the table sends to ajax-users.php. The status and sort values come from closed
    // <select> sets, and the server whitelists them again.
    function currentUserFilters() {
        return {
            searchq: (document.getElementById("user-search-input")?.value || "").trim(),
            name: (document.getElementById("user-name-filter")?.value || "").trim(),
            status: document.getElementById("user-status-filter")?.value || "1",
            wallet_min: (document.getElementById("user-wallet-min")?.value || "").trim(),
            wallet_max: (document.getElementById("user-wallet-max")?.value || "").trim(),
            sort: document.getElementById("user-sort-filter")?.value || "newest"
        };
    }

    function resetUserFilters() {
        document.getElementById("user-search-input").value = "";
        document.getElementById("user-name-filter").value = "";
        document.getElementById("user-wallet-min").value = "";
        document.getElementById("user-wallet-max").value = "";
        document.getElementById("user-status-filter").value = "1";
        document.getElementById("user-sort-filter").value = "newest";
        clearUserSelection();
        fetchUsers(1);
    }

    function fetchUsers(page) {
        const query = new URLSearchParams(Object.assign({ page: page }, currentUserFilters()));
        const body = document.getElementById("user-table-body");
        if (!body) return;

        // Show loading state
        body.innerHTML = `<tr><td colspan="8" class="text-center py-5"><div class="spinner-border text-primary"></div></td></tr>`;

        if (usersFetchController) {
            try { usersFetchController.abort(); } catch (e) {}
        }
        const seq = ++usersFetchSeq;
        const controller = typeof AbortController !== "undefined" ? new AbortController() : null;
        usersFetchController = controller;
        const timeoutId = controller ? setTimeout(() => controller.abort(), 25000) : null;

        fetch(`ajax-users.php?${query.toString()}`, {
            credentials: "same-origin",
            headers: { "X-Requested-With": "XMLHttpRequest" },
            signal: controller ? controller.signal : undefined
        })
            .then(r => r.text().then(txt => {
                if (!r.ok) {
                    throw new Error(`HTTP ${r.status}`);
                }
                try {
                    return JSON.parse(txt);
                } catch (parseErr) {
                    throw new Error("Invalid server response");
                }
            }))
            .then(res => {
                if (seq !== usersFetchSeq) return;
                if (res && res.status === 'success') {
                    renderTable(Array.isArray(res.users) ? res.users : [], (res.pagination && res.pagination.current_page) || page);
                    renderPagination(res.pagination || { current_page: page, total_pages: 1 });
                    if (res.stats) updateStats(res.stats);
                } else {
                    const msg = (res && res.message) ? jsStr(res.message) : "Unable to load users.";
                    body.innerHTML = `<tr><td colspan="8" class="text-center py-5 text-danger">${msg} <button type="button" class="btn btn-sm btn-outline-primary ms-2" onclick="fetchUsers(${Number(page) || 1})">Retry</button></td></tr>`;
                }
            })
            .catch(e => {
                if (seq !== usersFetchSeq) return;
                if (e && e.name === "AbortError" && usersFetchController !== controller) return;
                const label = (e && e.name === "AbortError") ? "Request timed out loading users." : "Network Error loading users.";
                body.innerHTML = `<tr><td colspan="8" class="text-center py-5 text-danger">${label} <button type="button" class="btn btn-sm btn-outline-primary ms-2" onclick="fetchUsers(${Number(page) || 1})">Retry</button></td></tr>`;
            })
            .finally(() => {
                if (timeoutId) clearTimeout(timeoutId);
                if (usersFetchController === controller) usersFetchController = null;
            });
    }

    function renderTable(users, currentPage) {
        const body = document.getElementById("user-table-body");
        if (users.length === 0) {
            body.innerHTML = `<tr><td colspan="8" class="text-center py-5 text-muted">No users found matching criteria.</td></tr>`;
            updateBulkActionBar();
            return;
        }

        let html = '';
        users.forEach((u, i) => {
            const sn = ((currentPage - 1) * 10) + (i + 1);

            let statusActions = '';
            if (u.status == '1') {
                statusActions = `<button class="btn btn-sm btn-light border text-danger" onclick="updateUserAccountStatus('2','${jsStr(u.username)}','${jsStr(u.id)}')" title="Block User"><i class="bi bi-ban"></i></button>
                                 <button class="btn btn-sm btn-light border text-warning" onclick="updateUserAccountStatus('3','${jsStr(u.username)}','${jsStr(u.id)}')" title="Archive / Delete User"><i class="bi bi-trash"></i></button>
                                 <button class="btn btn-sm btn-light border text-danger" onclick="permanentlyDeleteUser('${jsStr(u.username)}','${jsStr(u.id)}')" title="Permanently Delete"><i class="bi bi-x-octagon-fill"></i></button>`;
            } else if (u.status == '2') {
                statusActions = `<button class="btn btn-sm btn-light border text-primary" onclick="updateUserAccountStatus('1','${jsStr(u.username)}','${jsStr(u.id)}')" title="Activate User"><i class="bi bi-check-circle"></i></button>
                                 <button class="btn btn-sm btn-light border text-warning" onclick="updateUserAccountStatus('3','${jsStr(u.username)}','${jsStr(u.id)}')" title="Archive / Delete User"><i class="bi bi-trash"></i></button>
                                 <button class="btn btn-sm btn-light border text-danger" onclick="permanentlyDeleteUser('${jsStr(u.username)}','${jsStr(u.id)}')" title="Permanently Delete"><i class="bi bi-x-octagon-fill"></i></button>`;
            } else {
                statusActions = `<button class="btn btn-sm btn-light border text-primary" onclick="updateUserAccountStatus('1','${jsStr(u.username)}','${jsStr(u.id)}')" title="Activate User"><i class="bi bi-check-circle"></i></button>
                                 <button class="btn btn-sm btn-light border text-danger" onclick="permanentlyDeleteUser('${jsStr(u.username)}','${jsStr(u.id)}')" title="Permanently Delete"><i class="bi bi-trash-fill"></i></button>`;
            }
            statusActions += ` <button class="btn btn-sm btn-light border text-dark" onclick="openUserModerationModal('${jsStr(u.id)}','${jsStr(u.username)}','${jsStr(u.email)}')" title="Block Domain / IP Pool"><i class="bi bi-shield-slash-fill"></i></button>`;

            if (Number(u.force_password_change) === 1) {
                statusActions += ` <button class="btn btn-sm btn-light border text-success" onclick="clearUserPasswordChange('${jsStr(u.username)}','${jsStr(u.id)}')" title="Stop Force Password &amp; PIN Change"><i class="bi bi-unlock-fill"></i></button>`;
            } else {
                statusActions += ` <button class="btn btn-sm btn-light border text-warning" onclick="forceUserPasswordChange('${jsStr(u.username)}','${jsStr(u.id)}')" title="Force Password Change"><i class="bi bi-key-fill"></i></button>`;
            }

            const apiBadge = (u.api_status == '1')
                ? `<button type="button" class="badge border-0 bg-success bg-opacity-10 text-success rounded-pill px-2 py-1" onclick="updateUserAccountAPIStatus('2','${jsStr(u.username)}','${jsStr(u.id)}')">API Enabled <i class="bi bi-toggle-on ms-1"></i></button>`
                : `<button type="button" class="badge border-0 bg-secondary bg-opacity-10 text-secondary rounded-pill px-2 py-1" onclick="updateUserAccountAPIStatus('1','${jsStr(u.username)}','${jsStr(u.id)}')">API Disabled <i class="bi bi-toggle-off ms-1"></i></button>`;

            const resetBadge = (Number(u.force_password_change) === 1)
                ? `<span class="badge bg-warning text-dark rounded-pill px-2 py-1">Reset Pending</span>`
                : ((Number(u.pin_set) === 1)
                    ? `<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-2 py-1">Password &amp; PIN Complied</span>`
                    : `<span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-2 py-1">No PIN Set</span>`);

            html += `
                <tr>
                    <td class="ps-3">
                        <input class="form-check-input user-row-check" type="checkbox" data-user-id="${jsStr(u.id)}"${selectedUserIds.has(String(u.id)) ? ' checked' : ''} onchange="toggleUserSelection(this)" />
                    </td>
                    <td class="ps-4 fw-bold">${sn}</td>
                    <td>
                        <div class="fw-bold text-dark">${u.fullname}</div>
                        <div class="small text-muted">@${u.username} <button class="btn p-0 text-primary small" onclick="customJsRedirect('/bc-admin/UserEdit.php?userID=${u.id}', 'Edit @${jsStr(u.username)}?')"><i class="bi bi-pencil-square ms-1"></i></button></div>
                        <div class="small text-muted text-break" style="max-width: 150px;">${u.email}</div>
                        <div class="small text-muted"><i class="bi bi-telephone me-1"></i>${u.phone_number}</div>
                    </td>
                    <td>
                        <div class="small fw-bold">${u.level_name} <button class="btn p-0 text-primary small" onclick="customJsRedirect('/bc-admin/UserUpgrade.php?userID=${u.id}', 'Upgrade @${jsStr(u.username)}?')"><i class="bi bi-arrow-down-up ms-1"></i></button></div>
                        <div class="small text-muted">Ref: ${u.referral_username}</div>
                        <div class="small text-muted text-truncate" style="max-width: 150px;" title="${u.home_address}"><i class="bi bi-geo-alt me-1"></i>${u.home_address}</div>
                    </td>
                    <td>
                        <div class="h6 fw-bold mb-1">₦${u.balance_formatted}</div>
                        <div class="small text-muted">Wallet Balance</div>
                    </td>
                    <td>
                        <div class="mb-1">${resetBadge}</div>
                        <div class="mb-2">${apiBadge}</div>
                        <div class="small text-muted">Ans: <span class="fw-bold text-dark">${u.security_answer || 'N/A'}</span></div>
                        <div class="small text-muted">Key: ${u.api_key ? `<span class="fw-bold text-dark">${jsStr(u.api_key).substring(0,8)}...</span> <i class="bi bi-copy text-primary a-cursor" onclick="copyText('API Key copied','${jsStr(u.api_key)}')"></i>` : `<span class="text-muted">Encrypted (Auto-rotating)</span>`}</div>
                    </td>
                    <td>
                        <div class="small"><span class="text-muted">Reg:</span> ${u.reg_date_formatted}</div>
                        <div class="small"><span class="text-muted">Last:</span> ${u.last_login_formatted}</div>
                    </td>
                    <td>
                        <div class="d-flex gap-2 justify-content-end pe-3 mb-2">
                            ${statusActions}
                            <button class="btn btn-sm btn-light border text-primary" onclick="loginUserAccount('${jsStr(u.id)}', '${jsStr(u.username)}')" title="Login as User"><i class="bi bi-box-arrow-in-right"></i></button>
                        </div>
                        <div class="d-flex gap-2 justify-content-end pe-3">
                            <a href="Transactions.php?searchq=${u.username}" class="btn btn-sm btn-outline-info" title="View Transactions"><i class="bi bi-list-task"></i></a>
                            <a href="ShareFund.php?searchq=${u.username}" class="btn btn-sm btn-outline-success" title="Fund User"><i class="bi bi-plus-circle"></i></a>
                        </div>
                    </td>
                </tr>`;
        });
        body.innerHTML = html;
        updateBulkActionBar();
    }

    function renderPagination(p) {
        const container = document.getElementById("pagination-bottom");
        if (p.total_pages <= 1) {
            container.innerHTML = '';
            return;
        }

        let html = '';
        if (p.current_page > 1) {
            html += `<button class="btn btn-outline-primary btn-sm" onclick="fetchUsers(${p.current_page - 1})">Prev</button>`;
        }

        // Show max 5 page numbers
        let start = Math.max(1, p.current_page - 2);
        let end = Math.min(p.total_pages, start + 4);
        if (end - start < 4) start = Math.max(1, end - 4);

        for (let i = start; i <= end; i++) {
            html += `<button class="btn btn-sm ${i === p.current_page ? 'btn-primary' : 'btn-outline-primary'}" onclick="fetchUsers(${i})">${i}</button>`;
        }

        if (p.current_page < p.total_pages) {
            html += `<button class="btn btn-outline-primary btn-sm" onclick="fetchUsers(${p.current_page + 1})">Next</button>`;
        }
        container.innerHTML = html;
    }

    function updateStats(s) {
        document.getElementById("stat-total-users").textContent = s.total;
        document.getElementById("stat-active-users").textContent = s.active;
        document.getElementById("stat-blocked-users").textContent = s.blocked;
        document.getElementById("stat-deleted-users").textContent = s.deleted;
        if (typeof s.force_reset_complied !== 'undefined') {
            document.getElementById("stat-forced-complied").textContent = s.force_reset_complied;
        }
        if (typeof s.force_reset_pending !== 'undefined') {
            document.getElementById("stat-forced-pending").textContent = s.force_reset_pending;
        }
        if (typeof s.force_reset_pin_ready !== 'undefined') {
            document.getElementById("stat-pin-ready").textContent = s.force_reset_pin_ready;
        }
    }

    function toggleUserSelection(checkbox) {
        const userId = String(checkbox.getAttribute("data-user-id"));
        if (checkbox.checked) {
            selectedUserIds.add(userId);
        } else {
            selectedUserIds.delete(userId);
        }
        updateBulkActionBar();
    }

    function toggleSelectAll(checked) {
        document.querySelectorAll(".user-row-check").forEach(function(box) {
            box.checked = checked;
            const userId = String(box.getAttribute("data-user-id"));
            if (checked) {
                selectedUserIds.add(userId);
            } else {
                selectedUserIds.delete(userId);
            }
        });
        updateBulkActionBar();
    }

    function clearUserSelection() {
        selectedUserIds.clear();
        document.querySelectorAll(".user-row-check").forEach(function(box) {
            box.checked = false;
        });
        updateBulkActionBar();
    }

    function updateBulkActionBar() {
        const bar = document.getElementById("bulk-action-bar");
        const count = selectedUserIds.size;
        document.getElementById("bulk-selected-count").textContent = count;
        if (count > 0) {
            bar.classList.remove("d-none");
            bar.classList.add("d-flex");
        } else {
            bar.classList.add("d-none");
            bar.classList.remove("d-flex");
        }

        // The header box reflects the rows on screen only - selection can span pages.
        const boxes = Array.from(document.querySelectorAll(".user-row-check"));
        const selectAll = document.getElementById("user-select-all");
        const allOnPageChecked = boxes.length > 0 && boxes.every(b => b.checked);
        selectAll.checked = allOnPageChecked;
        selectAll.indeterminate = !allOnPageChecked && boxes.some(b => b.checked);
    }

    function applyBulkAction() {
        const action = document.getElementById("bulk-action-select").value;
        if (!action) {
            Swal.fire("No action chosen", "Pick an action to apply to the selected accounts.", "info");
            return;
        }
        if (selectedUserIds.size === 0) {
            Swal.fire("Nothing selected", "Tick at least one account first.", "info");
            return;
        }

        const actionLabels = {
            "activate": "Activate",
            "block": "Block",
            "delete": "Delete",
            "permanent-delete": "Permanently delete",
            "force-password-change": "Force password change",
            "clear-password-change": "Stop force password & PIN change for"
        };
        const isDestructive = (action === "permanent-delete");

        Swal.fire({
            title: actionLabels[action] + " " + selectedUserIds.size + " account(s)?",
            text: isDestructive
                ? "Deleted accounts are removed from the database for good. This cannot be undone!"
                : "This will " + actionLabels[action].toLowerCase() + " every selected account.",
            icon: isDestructive ? "warning" : "question",
            showCancelButton: true,
            confirmButtonColor: isDestructive ? "#d33" : "#3085d6",
            confirmButtonText: "Yes, proceed"
        }).then((result) => {
            if (!result.isConfirmed) {
                return;
            }
            const form = document.createElement("form");
            form.method = "POST";
            form.action = "Users.php";

            const csrfInput = document.createElement("input");
            csrfInput.type = "hidden";
            csrfInput.name = "_csrf_token";
            csrfInput.value = BC_CSRF_TOKEN;
            form.appendChild(csrfInput);

            const actionInput = document.createElement("input");
            actionInput.type = "hidden";
            actionInput.name = "bulk-user-action";
            actionInput.value = action;
            form.appendChild(actionInput);

            selectedUserIds.forEach(function(userId) {
                const idInput = document.createElement("input");
                idInput.type = "hidden";
                idInput.name = "bulk-user-ids[]";
                idInput.value = userId;
                form.appendChild(idInput);
            });

            document.body.appendChild(form);
            form.submit();
        });
    }

    // Escape a value for use inside a single-quoted JS string in an inline onclick attribute.
    // A backslash or quote (some sas_users rows literally contain them) otherwise ends the
    // string early and the button stops working with a silent SyntaxError.
    function jsStr(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/\\/g, '\\\\')
            .replace(/'/g, "\\'")
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    function updateUserAccountStatus(status, username, id) {
        const action = ({1: 'Activate', 2: 'Block', 3: 'Archive'})[status] || 'Update';
        sec33OpenUserModal('status', status, id, username, action + ' Account?', `Are you sure you want to ${action.toLowerCase()} account for @${username}? Security PIN + verification code required. Audited.`, 'Yes, proceed');
    }

    function updateUserAccountAPIStatus(status, username, id) {
        const action = status == 1 ? 'Enable' : 'Disable';
        sec33OpenUserModal('api', status, id, username, action + ' API?', `Are you sure you want to ${action.toLowerCase()} API access for @${username}? Security PIN + verification code required. Audited.`, 'Yes, proceed');
    }

    function loginUserAccount(id, username) {
        sec33OpenUserModal('log', '', id, username, 'Login as User?', `You are about to login to @${username}'s account. Security PIN + verification code required. Audited.`, 'Yes, login');
    }

    const BC_CSRF_TOKEN = '<?php echo function_exists("bc_generate_csrf_token") ? htmlspecialchars(bc_generate_csrf_token(), ENT_QUOTES, "UTF-8") : ""; ?>';
    function forceUserPasswordChange(username, id) {
        Swal.fire({
            title: 'Force password change?',
            text: "@" + username + " must set a new password and security PIN at next sign-in and will be signed out of the app.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, force it'
        }).then((result) => {
            if (!result.isConfirmed) return;
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'Users.php';
            const fields = { '_csrf_token': BC_CSRF_TOKEN, 'force-user-password-change': '1', 'account-user-id': id, 'account-username': username };
            Object.keys(fields).forEach(function (k) {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = k; i.value = fields[k];
                form.appendChild(i);
            });
            document.body.appendChild(form);
            form.submit();
        });
    }

    function clearUserPasswordChange(username, id) {
        Swal.fire({
            title: 'Stop forced password & PIN change?',
            text: "@" + username + " will no longer be required to complete a forced password and security PIN reset and can log in normally.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, allow normal login'
        }).then((result) => {
            if (!result.isConfirmed) return;
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'Users.php';
            const fields = { '_csrf_token': BC_CSRF_TOKEN, 'clear-user-password-change': '1', 'account-user-id': id, 'account-username': username };
            Object.keys(fields).forEach(function (k) {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = k; i.value = fields[k];
                form.appendChild(i);
            });
            document.body.appendChild(form);
            form.submit();
        });
    }

    function permanentlyDeleteUser(username, id) {
        sec33OpenUserModal('permanent', '', id, username, 'Permanently delete?', "This will permanently delete the account for @" + username + ". This cannot be undone! Security PIN + verification code required. Audited.", 'Delete permanently');
    }

    function openUserModerationModal(id, username, email) {
        const domain = (email && email.indexOf('@') !== -1) ? email.split('@').pop().toLowerCase() : '';
        Swal.fire({
            title: 'Block Domain / IP Pool for @' + username,
            html: `<div class="text-start small">
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="sw-blk-dom" ${domain ? 'checked' : ''}><label class="form-check-label fw-bold" for="sw-blk-dom">Block email domain ${domain ? '(' + domain + ')' : ''}</label></div>
                <div class="form-check mb-2 ms-3"><input class="form-check-input" type="checkbox" id="sw-allow-pub"><label class="form-check-label" for="sw-allow-pub">Allow blocking even if public provider</label></div>
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="sw-blk-pool" checked><label class="form-check-label fw-bold" for="sw-blk-pool">Block detected IP pool (/24 IPv4 / /64 IPv6 CIDR)</label></div>
                <label class="form-label fw-bold mt-2">Extra Domain(s) (optional)</label>
                <input id="sw-extra-dom" class="form-control form-control-sm mb-2" placeholder="e.g. spamdomain.com">
                <label class="form-label fw-bold">Extra IP / CIDR Pool (optional)</label>
                <input id="sw-extra-cidr" class="form-control form-control-sm mb-2" placeholder="e.g. 198.51.100.0/24">
                <label class="form-label fw-bold">Reason (optional)</label>
                <input id="sw-mod-reason" class="form-control form-control-sm" placeholder="Abuse / Fraud">
            </div>`,
            showCancelButton: true,
            confirmButtonText: 'Apply Block',
            confirmButtonColor: '#dc3545',
            preConfirm: () => ({
                blockDomain: document.getElementById('sw-blk-dom').checked ? '1' : '',
                allowPublic: document.getElementById('sw-allow-pub').checked ? '1' : '',
                blockPool: document.getElementById('sw-blk-pool').checked ? '1' : '',
                extraDomains: document.getElementById('sw-extra-dom').value.trim(),
                extraCidrs: document.getElementById('sw-extra-cidr').value.trim(),
                reason: document.getElementById('sw-mod-reason').value.trim()
            })
        }).then((result) => {
            if (!result.isConfirmed) return;
            const d = result.value;
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'Users.php';
            const fields = {
                '_csrf_token': BC_CSRF_TOKEN,
                'mod-user-block': '1',
                'account-user-id': id,
                'account-username': username,
                'mod_block_domain': d.blockDomain,
                'mod_allow_public_domain': d.allowPublic,
                'mod_block_ip_pool': d.blockPool,
                'mod_extra_domains': d.extraDomains,
                'mod_extra_cidrs': d.extraCidrs,
                'mod_reason': d.reason
            };
            Object.keys(fields).forEach(function (k) {
                if (!fields[k]) return;
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = k; i.value = fields[k];
                form.appendChild(i);
            });
            document.body.appendChild(form);
            form.submit();
        });
    }

    window.fetchUsers = fetchUsers;
    window.resetUserFilters = resetUserFilters;
    window.toggleUserSelection = toggleUserSelection;
    window.toggleSelectAll = toggleSelectAll;
    window.clearUserSelection = clearUserSelection;
    window.applyBulkAction = applyBulkAction;
    window.updateUserAccountStatus = updateUserAccountStatus;
    window.updateUserAccountAPIStatus = updateUserAccountAPIStatus;
    window.loginUserAccount = loginUserAccount;
    window.forceUserPasswordChange = forceUserPasswordChange;
    window.clearUserPasswordChange = clearUserPasswordChange;
    window.permanentlyDeleteUser = permanentlyDeleteUser;
    window.openUserModerationModal = openUserModerationModal;
    })();
    </script>




    <script>
    (function () {
    function sec33OpenUserModal(mode, status, id, username, title, text, btn) {
        // A full document avoids modal clipping, unsupported dialog APIs and stale shell CSS.
        const query = new URLSearchParams({ mode: mode, status: status || '', id: id || '', username: username || '' });
        window.location.assign('UserAction.php?' + query.toString());
    }
    window.sec33OpenUserModal = sec33OpenUserModal;

    <?php $sec33_draft = $_SESSION['sec33_user_draft'] ?? null; unset($_SESSION['sec33_user_draft']); ?>
    const sec33Draft = <?php echo json_encode($sec33_draft, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    if (sec33Draft) {
        sec33OpenUserModal(sec33Draft.sec33_user_action, sec33Draft.sec33_status,
            sec33Draft['account-user-id'], sec33Draft['account-username'],
            'Verify user action', 'Confirm ' + sec33Draft.sec33_user_action + ' for @' + sec33Draft['account-username'] + '. Enter your Security PIN and verification code.', 'Confirm');
    }
    })();
    </script>

<?php bc_adm_foot(array("area" => "admin")); ?>
