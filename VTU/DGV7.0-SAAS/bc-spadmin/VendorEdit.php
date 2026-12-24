<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-spadmin-config.php");

    // Gate VendorEdit behind the super-admin security unlock (Google Authenticator
    // or configured Action Verification Policy: Security PIN / Email OTP, 10-minute window).
    $vendor_edit_scope = 'spadmin_vendor_edit';
    if (function_exists('bc_gauth_settings_gate')) {
        bc_gauth_settings_gate($vendor_edit_scope, 'sas_super_admin', $get_logged_spadmin_details, array('gauth-unlock', 'gauth-lock', 'send_settings_code'));
    }
    $vendor_edit_unlocked = function_exists('bc_gauth_unlocked_until') && bc_gauth_unlocked_until($vendor_edit_scope) > 0;
    if (function_exists('bc_ensure_vendor_pin_only_column')) {
        bc_ensure_vendor_pin_only_column();
    }

    $vendor_id_number = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/", "", trim(strip_tags((string)($_GET["vendorID"] ?? "")))));
    $select_vendor = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id_number'");
    if($select_vendor && mysqli_num_rows($select_vendor) > 0){
        $get_vendor_details = mysqli_fetch_array($select_vendor);
    }

    if($vendor_edit_unlocked && isset($_POST["update-profile"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $first = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["first"]))));
        $last = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["last"]))));
        $address = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["address"]))));
        $email = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["email"]))));
        $phone = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["phone"]))));
        $bank_code = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["bank-code"])));
        $account_number = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["account-number"])));
        $bvn = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["bvn"]))));
        $nin = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["nin"]))));
        $force_pin = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["force-pin"])));
        $force_2fa = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["force-2fa"])));
        $force_google = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["force-google"])));
        $google_client_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["google-client-id"])));
        $daily_payout_limit = mysqli_real_escape_string($connection_server, (int)$_POST["daily-payout-limit"]);
        $min_with = mysqli_real_escape_string($connection_server, (float)$_POST["min-withdrawal"]);
        $max_with = mysqli_real_escape_string($connection_server, (float)$_POST["max-withdrawal"]);
        $trans_email = isset($_POST["trans-email"]) ? 1 : 0;
        $crypto_approval = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["crypto-approval"])));
        $approve_withdrawal = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["approve-withdrawal"])));
        $withdrawal_fee = (float)$_POST["withdrawal-fee"];
        $crypto_swap_fee = (float)$_POST["crypto-swap-fee"];
        $unrefined_website_url = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["website-url"]))));
        $refined_website_url = trim(str_replace(["https","http",":/","/","www."," "],"",$unrefined_website_url));
        $website_url = $refined_website_url;
        if (bc_is_temporary_vendor_host($website_url)) {
            $_SESSION["product_purchase_response"] = "This domain is reserved for temporary vendor access. Please choose a different website domain.";
            header("Location: ".$_SERVER["REQUEST_URI"]);
            exit();
        }
        
        if(!empty($first) && !empty($last) && !empty($address) && !empty($email) && !empty($phone) && !empty($website_url)){
            if(filter_var($email, FILTER_VALIDATE_EMAIL)){
                $check_vendor_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='".$vendor_id_number."'");
                if(mysqli_num_rows($check_vendor_details) == 1){
                    $get_vendor_details = mysqli_fetch_array($check_vendor_details);
                    $check_vendor_new_email = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE email='$email'");
                    $check_vendor_new_website = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE website_url='$website_url'");
                    $proceed_to_email_check = false;

                    if((mysqli_num_rows($check_vendor_new_website) == 1) || (mysqli_num_rows($check_vendor_new_website) < 1)){
                        if(mysqli_num_rows($check_vendor_new_website) == 1){
                            $get_new_vendor_details = mysqli_fetch_array($check_vendor_new_website);
                            if($get_new_vendor_details["id"] == $get_vendor_details["id"]){
                                mysqli_query($connection_server, "UPDATE sas_vendors SET firstname='$first', lastname='$last', home_address='$address', email='$email', phone_number='$phone' WHERE id='".$vendor_id_number."'");
                                $proceed_to_email_check = true;
                            }else{
                                //Website Address Taken By Another Vendor
                                $json_response_array = array("desc" => "Website Address Taken By Another Vendor");
                                $json_response_encode = json_encode($json_response_array,true);
                            }
                        }else{
                            if(mysqli_num_rows($check_vendor_new_website) < 1){
                                $proceed_to_email_check = true;
                            }
                        }
                    }else{
                        if(mysqli_num_rows($check_vendor_new_website) > 1){
                            //Duplicated Vendor Website Address, Contact Developer
                            $json_response_array = array("desc" => "Duplicated Vendor Website Address, Contact Developer");
                            $json_response_encode = json_encode($json_response_array,true);
                        }
                    }
                    if($proceed_to_email_check == true){
                        $email_check_verified = false;
                        if((mysqli_num_rows($check_vendor_new_email) == 1) || (mysqli_num_rows($check_vendor_new_email) < 1)){
                            if(mysqli_num_rows($check_vendor_new_email) == 1){
                                $get_new_vendor_details = mysqli_fetch_array($check_vendor_new_email);
                                if($get_new_vendor_details["id"] == $get_vendor_details["id"]){
                                    $email_check_verified = true;
                                }else{
                                    //Email Taken By Another Vendor
                                    $json_response_array = array("desc" => "Email Taken By Another Vendor");
                                    $json_response_encode = json_encode($json_response_array,true);
                                }
                            }else{
                                if(mysqli_num_rows($check_vendor_new_email) < 1){
                                    $email_check_verified = true;
                                }
                            }
                        }else{
                            if(mysqli_num_rows($check_vendor_new_email) > 1){
                                //Duplicated Vendor Email, Contact Developer
                                $json_response_array = array("desc" => "Duplicated Vendor Email, Contact Developer");
                                $json_response_encode = json_encode($json_response_array,true);
                            }
                        }
                    }

                    if($email_check_verified == true){
                    	if(!empty($bank_code) && is_numeric($bank_code) && (strlen($bank_code) >= 1)){
                    		$refined_bank_code = $bank_code;
                    	}else{
                    		$refined_bank_code = "";
                    	}
                    	
                    	if(!empty($account_number) && is_numeric($account_number) && (strlen($account_number) == 10)){
                    		$refined_account_number = $account_number;
                    	}else{
                    		$refined_account_number = "";
                    	}

                        if(!empty($bvn) && is_numeric($bvn) && (strlen($bvn) == 11)){
                    		$refined_bvn = $bvn;
                    	}else{
                    		$refined_bvn = "";
                    	}

                        if(!empty($nin) && is_numeric($nin) && (strlen($nin) == 11)){
                    		$refined_nin = $nin;
                    	}else{
                    		$refined_nin = "";
                    	}

                        // cPanel Domain Update Logic
                        $old_website_url = $get_vendor_details['website_url'];
                        if ($old_website_url != $website_url) {
                            include_once(__DIR__ . "/../func/cpanel-func.php");
                            cpanel_remove_addon_domain($old_website_url);
                            cpanel_add_addon_domain($website_url);
                        }

                        mysqli_query($connection_server, "UPDATE sas_vendors SET firstname='$first', lastname='$last', home_address='$address', bank_code='$refined_bank_code', account_number='$refined_account_number', bvn='$refined_bvn', nin='$refined_nin', email='$email', phone_number='$phone', website_url='$website_url', force_security_pin='$force_pin', force_2fa='$force_2fa', force_google_sso='$force_google', google_client_id='$google_client_id', crypto_withdrawal_approval='$crypto_approval', approve_withdrawal='$approve_withdrawal', withdrawal_fee='$withdrawal_fee', crypto_swap_fee='$crypto_swap_fee', daily_payout_limit='$daily_payout_limit', min_withdrawal_amount='$min_with', max_withdrawal_amount='$max_with', trans_email_enabled='$trans_email' WHERE id='".$vendor_id_number."'");
                        // Email Beginning
                        $log_template_encoded_text_array = array("{firstname}" => $first, "{lastname}" => $last, "{email}" => $email, "{phone}" => $phone, "{address}" => $address, "{website}" => $website_url);
                        $raw_log_template_subject = getSuperAdminEmailTemplate('vendor-account-update','subject');
                        $raw_log_template_body = getSuperAdminEmailTemplate('vendor-account-update','body');
                        foreach($log_template_encoded_text_array as $array_key => $array_val){
                        	$raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
                        	$raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
                        }
                        sendSuperAdminEmail($get_vendor_details["email"], $raw_log_template_subject, $raw_log_template_body);
                        // Email End
                        //Profile Information Updated Successfully
                        $json_response_array = array("desc" => "Profile Information Updated Successfully");
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }else{
                    if(mysqli_num_rows($check_vendor_details) == 0){
                        //Vendor Not Exists
                        $json_response_array = array("desc" => "Vendor Not Exists");
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        if(mysqli_num_rows($check_vendor_details) > 1){
                            //Duplicated Details, Contact Admin
                            $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                            $json_response_encode = json_encode($json_response_array,true);
                        }
                    }
                }
            }else{
                //Invalid Email
                $json_response_array = array("desc" => "Invalid Email");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            if(empty($first)){
                //Firstname Field Empty
                $json_response_array = array("desc" => "Firstname Field Empty");
                $json_response_encode = json_encode($json_response_array,true);
            }else{
                if(empty($last)){
                    //Lastname Field Empty
                    $json_response_array = array("desc" => "Lastname Field Empty");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    if(empty($address)){
                        //Home Address Field Empty
                        $json_response_array = array("desc" => "Home Address Field Empty");
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        if(empty($email)){
                            //Email Field Empty
                            $json_response_array = array("desc" => "Email Field Empty");
                            $json_response_encode = json_encode($json_response_array,true);
                        }else{
                            if(empty($phone)){
                                //Phone Number Field Empty
                                $json_response_array = array("desc" => "Phone Number Field Empty");
                                $json_response_encode = json_encode($json_response_array,true);
                            }else{
                                if(empty($website_url)){
                                    //Website Url Field Empty
                                    $json_response_array = array("desc" => "Website Url Field Empty");
                                    $json_response_encode = json_encode($json_response_array,true);
                                }
                            }
                        }
                    }
                }
            }
        }

        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }
    
    if($vendor_edit_unlocked && isset($_POST["update-subscription"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $new_expiry = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["expiry-date"])));
        if(!empty($new_expiry)){
            mysqli_query($connection_server, "UPDATE sas_vendors SET expiry_date='$new_expiry', status=1 WHERE id='$vendor_id_number'");
            $_SESSION["product_purchase_response"] = "Subscription updated successfully";
        }else{
            $_SESSION["product_purchase_response"] = "Please select an expiry date";
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["update-app-orders"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $apk = isset($_POST["apk_ordered"]) ? 1 : 0;
        $ios = isset($_POST["ios_ordered"]) ? 1 : 0;
        $ps = isset($_POST["playstore_ordered"]) ? 1 : 0;
        $sms = isset($_POST["sms_bridge_ordered"]) ? 1 : 0;

        mysqli_query($connection_server, "UPDATE sas_vendors SET apk_ordered='$apk', ios_ordered='$ios', playstore_ordered='$ps', sms_bridge_ordered='$sms' WHERE id='$vendor_id_number'");
        $_SESSION["product_purchase_response"] = "App service order status updated successfully";
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["toggle-nin-card"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $nin_enabled = isset($_POST["nin_card_enabled"]) ? 1 : 0;
        mysqli_query($connection_server, "UPDATE sas_vendors SET nin_card_enabled='$nin_enabled' WHERE id='$vendor_id_number'");
        $_SESSION["product_purchase_response"] = $nin_enabled ? "NIN Card Service enabled for this vendor." : "NIN Card Service disabled for this vendor.";
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["update-ai-settings"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $ai_status = isset($_POST["ai_status"]) ? 1 : 0;
        $tokens = (int)$_POST["ai_token_balance"];
        $price_1k = (float)$_POST["ai_price_per_1k"];
        $model = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["ai_model"])));
        $req_status = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["ai_request_status"])));

        mysqli_query($connection_server, "UPDATE sas_vendors SET ai_status='$ai_status', ai_token_balance='$tokens', ai_price_per_1k_tokens='$price_1k', ai_model_assigned='$model', ai_request_status='$req_status' WHERE id='$vendor_id_number'");
        $_SESSION["product_purchase_response"] = "AI settings updated for this vendor";
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["reset-security-pin"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $new_pin = trim((string)($_POST["new-pin"] ?? ""));
        $con_new_pin = trim((string)($_POST["con-new-pin"] ?? ""));

        if ($new_pin === "" || $con_new_pin === "") {
            $_SESSION["product_purchase_response"] = ($new_pin === "") ? "New Security PIN Field Empty" : "Confirm Security PIN Field Empty";
        } elseif (!preg_match('/\A[0-9]{4}\z/D', $new_pin)) {
            $_SESSION["product_purchase_response"] = "Security PIN must be exactly 4 digits";
        } elseif (!hash_equals($new_pin, $con_new_pin)) {
            $_SESSION["product_purchase_response"] = "New & Confirm Security PIN Not Match";
        } else {
            $check_vendor_details = mysqli_query($connection_server, "SELECT id, email FROM sas_vendors WHERE id='".$vendor_id_number."' LIMIT 1");
            if ($check_vendor_details && mysqli_num_rows($check_vendor_details) == 1) {
                $target_vendor = mysqli_fetch_assoc($check_vendor_details);
                $new_pin_hash = password_hash($new_pin, PASSWORD_DEFAULT);
                $saved = function_exists('bc_q')
                    ? bc_q("UPDATE sas_vendors SET security_pin=?, failed_pin_count=0, last_failed_pin=NULL WHERE id=?", array($new_pin_hash, (int)$vendor_id_number))
                    : mysqli_query($connection_server, "UPDATE sas_vendors SET security_pin='".mysqli_real_escape_string($connection_server, $new_pin_hash)."', failed_pin_count=0, last_failed_pin=NULL WHERE id='".$vendor_id_number."'");
                if ($saved) {
                    if (function_exists('bc_web_session_revoke_actor')) {
                        bc_web_session_revoke_actor('admin', (int)$vendor_id_number, (int)$vendor_id_number, 'spadmin_pin_reset');
                    }
                    if (function_exists('bc_sec_audit')) {
                        bc_sec_audit(0, 'spadmin', (string)($get_logged_spadmin_details['email'] ?? ''), 'vendor_security_pin_reset', 'vendor#' . (int)$vendor_id_number, 'Super admin reset vendor security PIN for ' . (string)($target_vendor['email'] ?? ''));
                    }
                    $_SESSION["product_purchase_response"] = "Vendor Security PIN Updated Successfully";
                } else {
                    $_SESSION["product_purchase_response"] = "Could not update Vendor Security PIN. Please try again.";
                }
            } else {
                $_SESSION["product_purchase_response"] = "Vendor Not Exists";
            }
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["clear-security-pin"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $check_vendor_details = mysqli_query($connection_server, "SELECT id, email FROM sas_vendors WHERE id='".$vendor_id_number."' LIMIT 1");
        if ($check_vendor_details && mysqli_num_rows($check_vendor_details) == 1) {
            $target_vendor = mysqli_fetch_assoc($check_vendor_details);
            $cleared = function_exists('bc_q')
                ? bc_q("UPDATE sas_vendors SET security_pin=NULL, failed_pin_count=0, last_failed_pin=NULL WHERE id=?", array((int)$vendor_id_number))
                : mysqli_query($connection_server, "UPDATE sas_vendors SET security_pin=NULL, failed_pin_count=0, last_failed_pin=NULL WHERE id='".$vendor_id_number."'");
            if ($cleared) {
                if (function_exists('bc_web_session_revoke_actor')) {
                    bc_web_session_revoke_actor('admin', (int)$vendor_id_number, (int)$vendor_id_number, 'spadmin_pin_cleared');
                }
                if (function_exists('bc_sec_audit')) {
                    bc_sec_audit(0, 'spadmin', (string)($get_logged_spadmin_details['email'] ?? ''), 'vendor_security_pin_cleared', 'vendor#' . (int)$vendor_id_number, 'Super admin cleared vendor security PIN for ' . (string)($target_vendor['email'] ?? ''));
                }
        $_SESSION["product_purchase_response"] = "Vendor Security PIN Cleared. Vendor will set a new PIN on next login.";
            } else {
                $_SESSION["product_purchase_response"] = "Could not clear Vendor Security PIN. Please try again.";
            }
        } else {
            $_SESSION["product_purchase_response"] = "Vendor Not Exists";
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["enable-pin-only"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $pin_new = trim((string)($_POST["pin_only_new_pin"] ?? ""));
        $pin_con = trim((string)($_POST["pin_only_con_pin"] ?? ""));
        $check_vendor_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='".$vendor_id_number."' LIMIT 1");
        if (!$check_vendor_details || mysqli_num_rows($check_vendor_details) !== 1) {
            $_SESSION["product_purchase_response"] = "Vendor Not Exists";
        } else {
            $target_vendor = mysqli_fetch_assoc($check_vendor_details);
            $has_existing_pin = !empty($target_vendor["security_pin"]);
            $pin_err = "";
            $pin_hash_to_set = null;
            if ($pin_new !== "" || $pin_con !== "") {
                if (!preg_match('/\A[0-9]{4}\z/D', $pin_new)) {
                    $pin_err = "Security PIN must be exactly 4 digits.";
                } elseif (!hash_equals($pin_new, $pin_con)) {
                    $pin_err = "New & Confirm Security PIN do not match.";
                } else {
                    $pin_hash_to_set = password_hash($pin_new, PASSWORD_DEFAULT);
                }
            } elseif (!$has_existing_pin) {
                $pin_err = "Enter and confirm a 4-digit Security PIN because this vendor has no Security PIN set yet.";
            }

            if ($pin_err !== "") {
                $_SESSION["product_purchase_response"] = $pin_err;
            } else {
                $vid_int = (int)$vendor_id_number;
                $pin_only_ready = function_exists('bc_ensure_vendor_pin_only_column') ? bc_ensure_vendor_pin_only_column() : false;
                $pin_only_sql = $pin_only_ready ? ", pin_only_mode=1" : "";
                $pin_sql = ($pin_hash_to_set !== null)
                    ? ", security_pin='" . mysqli_real_escape_string($connection_server, $pin_hash_to_set) . "'"
                    : "";
                // Reset vendor security settings so bc-admin signs in, saves settings, and completes
                // transactions using their 4-digit Security PIN only without waiting for Email OTP.
                $upd_vendor = mysqli_query(
                    $connection_server,
                    "UPDATE sas_vendors SET login_otp_enabled='0', force_2fa=0, two_factor_type='none', totp_secret='', totp_last_step=0, force_google_sso=0, failed_login_count=0, last_failed_login=NULL, failed_pin_count=0, last_failed_pin=NULL{$pin_only_sql}{$pin_sql} WHERE id='$vid_int' LIMIT 1"
                );
                $pin_only_policy = '{"google":false,"email":false}';
                $policy_esc = mysqli_real_escape_string($connection_server, $pin_only_policy);
                $q_cnt = mysqli_query($connection_server, "SELECT COUNT(*) AS cnt FROM sas_settings WHERE vendor_id=$vid_int AND setting_name='action_security_channels'");
                $r_cnt = $q_cnt ? mysqli_fetch_assoc($q_cnt) : null;
                if ($r_cnt && (int)$r_cnt['cnt'] > 1) {
                    $q_id_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_settings LIKE 'id'");
                    if ($q_id_col && mysqli_num_rows($q_id_col) === 1) {
                        $q_dup = mysqli_query($connection_server, "SELECT id FROM sas_settings WHERE vendor_id=$vid_int AND setting_name='action_security_channels' ORDER BY id DESC LIMIT 1");
                        $keep = $q_dup ? mysqli_fetch_assoc($q_dup) : null;
                        $keep_id = (int)($keep['id'] ?? 0);
                        if ($keep_id > 0) mysqli_query($connection_server, "DELETE FROM sas_settings WHERE vendor_id=$vid_int AND setting_name='action_security_channels' AND id<>$keep_id");
                    } else {
                        mysqli_query($connection_server, "DELETE FROM sas_settings WHERE vendor_id=$vid_int AND setting_name='action_security_channels'");
                    }
                }
                $q_exists = mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id=$vid_int AND setting_name='action_security_channels' LIMIT 1");
                if ($q_exists && mysqli_num_rows($q_exists) > 0) {
                    $upd_policy = mysqli_query($connection_server, "UPDATE sas_settings SET setting_value='$policy_esc' WHERE vendor_id=$vid_int AND setting_name='action_security_channels'");
                } else {
                    $upd_policy = mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES ($vid_int, 'action_security_channels', '$policy_esc')");
                }

                if ($upd_vendor && $upd_policy) {
                    if (function_exists('bc_web_session_revoke_actor')) {
                        bc_web_session_revoke_actor('admin', $vid_int, $vid_int, 'spadmin_pin_only_enabled');
                    }
                    if (function_exists('bc_sec_audit')) {
                        bc_sec_audit(0, 'spadmin', (string)($get_logged_spadmin_details['email'] ?? ''), 'vendor_pin_only_enabled', 'vendor#' . $vid_int, 'Super admin enabled Security PIN-only mode and reset vendor security settings for ' . (string)($target_vendor['email'] ?? ''));
                    }
                    $_SESSION["product_purchase_response"] = "Security PIN-Only Mode Enabled! Vendor security settings were reset (Login OTP, Email OTP, Google Authenticator, and SSO disabled). The vendor can now access their console, settings, and transactions using their Security PIN only.";
                } else {
                    $_SESSION["product_purchase_response"] = "Could not enable Security PIN-Only mode. Please try again.";
                }
            }
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["disable-pin-only"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $vid_int = (int)$vendor_id_number;
        $check_vendor_details = mysqli_query($connection_server, "SELECT id, email FROM sas_vendors WHERE id='$vid_int' LIMIT 1");
        if (!$check_vendor_details || mysqli_num_rows($check_vendor_details) !== 1) {
            $_SESSION["product_purchase_response"] = "Vendor Not Exists";
        } else {
            $target_vendor = mysqli_fetch_assoc($check_vendor_details);
            $pin_only_ready = function_exists('bc_ensure_vendor_pin_only_column') ? bc_ensure_vendor_pin_only_column() : false;
            $pin_only_sql = $pin_only_ready ? ", pin_only_mode=0" : "";
            $upd_vendor = mysqli_query($connection_server, "UPDATE sas_vendors SET login_otp_enabled=NULL{$pin_only_sql} WHERE id='$vid_int' LIMIT 1");
            $q_exists = mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id=$vid_int AND setting_name='action_security_channels' LIMIT 1");
            $upd_policy = true;
            if ($q_exists && mysqli_num_rows($q_exists) > 0) {
                $upd_policy = mysqli_query($connection_server, "UPDATE sas_settings SET setting_value='' WHERE vendor_id=$vid_int AND setting_name='action_security_channels'");
            }
            if ($upd_vendor && $upd_policy) {
                if (function_exists('bc_sec_audit')) {
                    bc_sec_audit(0, 'spadmin', (string)($get_logged_spadmin_details['email'] ?? ''), 'vendor_pin_only_disabled', 'vendor#' . $vid_int, 'Super admin restored standard 2FA/Email OTP defaults for ' . (string)($target_vendor['email'] ?? ''));
                }
                $_SESSION["product_purchase_response"] = "Vendor restored to standard platform 2FA / Email OTP security policy.";
            } else {
                $_SESSION["product_purchase_response"] = "Could not restore standard security policy. Please try again.";
            }
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if($vendor_edit_unlocked && isset($_POST["change-password"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $new_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["new-pass"])));
        $con_new_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["con-new-pass"])));
        
        if(!empty($new_pass) && !empty($con_new_pass)){
            $check_vendor_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='".$vendor_id_number."'");
            if(mysqli_num_rows($check_vendor_details) == 1){
                $new_vendor_pass_hash = mysqli_real_escape_string($connection_server, bc_hash_password($new_pass));
                $new_pass_matches_confirm = ($new_pass === $con_new_pass);
                
                if($new_pass_matches_confirm){
                    mysqli_query($connection_server, "UPDATE sas_vendors SET password='$new_vendor_pass_hash' WHERE id='".$vendor_id_number."'");
                    //Account Password Updated Successfully
                    $json_response_array = array("desc" => "Account Password Updated Successfully");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    //New & Confirm Password Not Match
                    $json_response_array = array("desc" => "New & Confirm Password Not Match");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                if(mysqli_num_rows($check_vendor_details) == 0){
                    //Vendor Not Exists
                    $json_response_array = array("desc" => "Vendor Not Exists");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    if(mysqli_num_rows($check_vendor_details) > 1){
                    //Duplicated Details, Contact Admin
                        $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }
            }
        }else{
            if(empty($new_pass)){
                //New Password Field Empty
                $json_response_array = array("desc" => "New Password Field Empty");
                $json_response_encode = json_encode($json_response_array,true);
            }else{
                if(empty($con_new_pass)){
                    //Confirm New Password Field Empty
                    $json_response_array = array("desc" => "Confirm New Password Field Empty");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }
        }
    
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }    
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head('', array("area" => "spadmin"));
?>
<link href="../assets-2/vendor/quill/quill.snow.css" rel="stylesheet">
<link href="../assets-2/vendor/quill/quill.bubble.css" rel="stylesheet">
<?php bc_adm_sidebar(array("area" => "spadmin")); ?>
<?php bc_adm_topbar(array("area" => "spadmin", "title" => "EDIT VENDOR", "crumb" => "Home / Edit Vendor")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row justify-content-center">
        <div class="col-lg-10">
    <?php
        echo function_exists('bc_gauth_settings_banner') ? bc_gauth_settings_banner($vendor_edit_scope, $get_logged_spadmin_details) : '';
        $vendor_edit_channels = array('google' => true, 'email' => true);
        if (function_exists('bc_action_channels')) {
            try { $vendor_edit_channels = bc_action_channels('sas_super_admin', $get_logged_spadmin_details); } catch (Throwable $e) { $vendor_edit_channels = array('google' => true, 'email' => true); }
        }
    ?>

    <?php if(!$vendor_edit_unlocked){ ?>
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-body text-center py-5 px-4">
                <div class="bg-warning bg-opacity-10 rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width: 76px; height: 76px;">
                    <i class="bi bi-shield-lock-fill text-warning fs-1"></i>
                </div>
                <h4 class="fw-bold mb-2">Vendor Editor Locked</h4>
                <p class="text-muted mx-auto mb-4" style="max-width: 560px;">
                    Complete the security verification above to unlock vendor profile edits, password resets, and security PIN resets for 10 minutes.
                </p>
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <?php if(!empty($vendor_edit_channels['google']) && function_exists('bc_gauth_enrolled') && !bc_gauth_enrolled($get_logged_spadmin_details)): ?>
                        <a href="AccountSettings.php#tab-security" class="btn btn-primary rounded-pill px-4 fw-bold">
                            <i class="bi bi-shield-check me-2"></i>Enrol Google Authenticator in Account Settings
                        </a>
                    <?php else: ?>
                        <a href="<?php echo htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? 'Vendors.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary rounded-pill px-4 fw-bold">
                            <i class="bi bi-arrow-clockwise me-2"></i>Refresh After Unlocking
                        </a>
                    <?php endif; ?>
                    <a href="Vendors.php" class="btn btn-light rounded-pill px-4 fw-bold">Back to Vendors</a>
                </div>
            </div>
        </div>
    <?php }elseif(!empty($get_vendor_details['id'])){ ?>
        <?php if(empty($vendor_edit_channels['google']) && function_exists('bc_csrf_field')): ?>
            <div class="d-flex justify-content-end mb-3">
                <form method="post" class="m-0">
                    <?php echo bc_csrf_field(); ?>
                    <button type="submit" name="gauth-lock" value="1" class="btn btn-sm btn-outline-dark rounded-pill px-3">
                        <i class="bi bi-lock-fill me-1"></i>Lock Vendor Editor Now
                    </button>
                </form>
            </div>
        <?php endif; ?>
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-4 border-0 text-center">
                <div class="bg-primary bg-opacity-10 rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width: 80px; height: 80px;">
                    <i class="bi bi-pencil-square text-dark-primary fs-1"></i>
                </div>
                <h4 class="fw-bold mb-0">Vendor Profile Editor</h4>
                <p class="text-muted small">Modify vendor's account, contact and settlement information</p>
            </div>
            <div class="card-body p-4 p-md-5">
                <form method="post">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="row g-4 mb-5">
                        <div class="col-12"><h6 class="fw-bold text-uppercase small text-primary border-bottom pb-2">Personal & Business Info</h6></div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">FIRST NAME</label>
                            <input name="first" type="text" value="<?php echo $get_vendor_details['firstname']; ?>" class="form-control rounded-3" required/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">LAST NAME</label>
                            <input name="last" type="text" value="<?php echo $get_vendor_details['lastname']; ?>" class="form-control rounded-3" required/>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">RESIDENTIAL ADDRESS</label>
                            <input name="address" type="text" value="<?php echo $get_vendor_details['home_address']; ?>" class="form-control rounded-3" required/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">EMAIL ADDRESS</label>
                            <input name="email" type="email" value="<?php echo $get_vendor_details['email']; ?>" class="form-control rounded-3" required/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">PHONE NUMBER</label>
                            <input name="phone" type="text" value="<?php echo $get_vendor_details['phone_number']; ?>" class="form-control rounded-3" pattern="[0-9]{11}" required/>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">WEBSITE URL</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 rounded-start-3">https://</span>
                                <input name="website-url" type="text" value="<?php echo $get_vendor_details['website_url']; ?>" class="form-control rounded-end-3" required/>
                            </div>
                        </div>
                    </div>

                    <div class="row g-4 mb-5">
                        <div class="col-12"><h6 class="fw-bold text-uppercase small text-warning border-bottom pb-2">Platform Security Settings</h6></div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">FORCE SECURITY PIN</label>
                            <select name="force-pin" class="form-select rounded-3">
                                <option value="0" <?php echo ($get_vendor_details['force_security_pin'] == 0) ? 'selected' : ''; ?>>No</option>
                                <option value="1" <?php echo ($get_vendor_details['force_security_pin'] == 1) ? 'selected' : ''; ?>>Yes</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">FORCE 2FA (EMAIL)</label>
                            <select name="force-2fa" class="form-select rounded-3">
                                <option value="0" <?php echo ($get_vendor_details['force_2fa'] == 0) ? 'selected' : ''; ?>>No</option>
                                <option value="1" <?php echo ($get_vendor_details['force_2fa'] == 1) ? 'selected' : ''; ?>>Yes</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">FORCE GOOGLE SSO</label>
                            <select name="force-google" class="form-select rounded-3">
                                <option value="0" <?php echo ($get_vendor_details['force_google_sso'] == 0) ? 'selected' : ''; ?>>No</option>
                                <option value="1" <?php echo ($get_vendor_details['force_google_sso'] == 1) ? 'selected' : ''; ?>>Yes</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">CRYPTO WITHDRAWAL APPROVAL</label>
                            <select name="crypto-approval" class="form-select rounded-3">
                                <option value="0" <?php echo ($get_vendor_details['crypto_withdrawal_approval'] == 0) ? 'selected' : ''; ?>>Instant</option>
                                <option value="1" <?php echo ($get_vendor_details['crypto_withdrawal_approval'] == 1) ? 'selected' : ''; ?>>Requires Admin Approval</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">NGN WITHDRAWAL APPROVAL</label>
                            <select name="approve-withdrawal" class="form-select rounded-3">
                                <option value="0" <?php echo ($get_vendor_details['approve_withdrawal'] == 0) ? 'selected' : ''; ?>>Instant</option>
                                <option value="1" <?php echo ($get_vendor_details['approve_withdrawal'] == 1) ? 'selected' : ''; ?>>Requires Admin Approval</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">TRANSACTION EMAIL</label>
                            <select name="trans-email" class="form-select rounded-3">
                                <option value="1" <?php echo ($get_vendor_details['trans_email_enabled'] ?? 1) == 1 ? 'selected' : ''; ?>>Enabled</option>
                                <option value="0" <?php echo ($get_vendor_details['trans_email_enabled'] ?? 1) == 0 ? 'selected' : ''; ?>>Disabled</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">WITHDRAWAL FEE (NGN)</label>
                            <input name="withdrawal-fee" type="number" step="0.01" value="<?php echo $get_vendor_details['withdrawal_fee']; ?>" class="form-control rounded-3" placeholder="0.00" />
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">CRYPTO SWAP FEE (%)</label>
                            <input name="crypto-swap-fee" type="number" step="0.01" value="<?php echo $get_vendor_details['crypto_swap_fee'] ?? 0; ?>" class="form-control rounded-3" placeholder="0.00" />
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">DAILY PAYOUT LIMIT (REQ COUNT)</label>
                            <input name="daily-payout-limit" type="number" value="<?php echo $get_vendor_details['daily_payout_limit'] ?? 10; ?>" class="form-control rounded-3" required />
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">MIN WITHDRAWAL (₦)</label>
                            <input name="min-withdrawal" type="number" min="100" value="<?php echo $get_vendor_details['min_withdrawal_amount'] ?? 1000; ?>" class="form-control rounded-3" required />
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">MAX WITHDRAWAL (₦)</label>
                            <input name="max-withdrawal" type="number" value="<?php echo $get_vendor_details['max_withdrawal_amount'] ?? 50000; ?>" class="form-control rounded-3" required />
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-bold">GOOGLE CLIENT ID</label>
                            <input name="google-client-id" type="text" value="<?php echo $get_vendor_details['google_client_id']; ?>" class="form-control rounded-3" placeholder="Paste Google Client ID here"/>
                        </div>
                    </div>

                    <div class="row g-4 mb-5">
                        <div class="col-12"><h6 class="fw-bold text-uppercase small text-success border-bottom pb-2">Settlement & Verification</h6></div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">SETTLEMENT BANK</label>
                            <select name="bank-code" class="form-select rounded-3">
                                <option value="">Choose Bank</option>
                                <?php
                                    $get_monnify_access_token_2 = json_decode(getSuperAdminMonnifyAccessToken(), true);
                                    if($get_monnify_access_token_2["status"] == "success"){
                                        $get_monnify_bank_lists = json_decode(getMonnifyBanks($get_monnify_access_token_2["token"]), true);
                                        if($get_monnify_bank_lists["status"] == "success"){
                                            foreach($get_monnify_bank_lists["banks"] as $bank){
                                                $selected = ($bank["code"] == $get_vendor_details["bank_code"]) ? "selected" : "";
                                                echo '<option value="'.$bank["code"].'" '.$selected.'>'.$bank["name"].'</option>';
                                            }
                                        }
                                    }
                                ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">ACCOUNT NUMBER</label>
                            <input name="account-number" type="text" value="<?php echo $get_vendor_details['account_number']; ?>" class="form-control rounded-3" pattern="[0-9]{10}"/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">BVN (11 DIGITS)</label>
                            <input name="bvn" type="text" value="<?php echo $get_vendor_details['bvn']; ?>" class="form-control rounded-3" pattern="[0-9]{11}"/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">NIN (11 DIGITS)</label>
                            <input name="nin" type="text" value="<?php echo $get_vendor_details['nin']; ?>" class="form-control rounded-3" pattern="[0-9]{11}"/>
                        </div>
                    </div>

                    <button name="update-profile" type="submit" class="btn btn-primary btn-lg w-100 rounded-pill fw-bold shadow-sm py-3">
                        <i class="bi bi-check2-circle me-2"></i>SAVE CHANGES
                    </button>
                </form>
            </div>
        </div>

        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0 text-primary"><i class="bi bi-phone me-2"></i>Mobile App Add-ons</h5></div>
            <div class="card-body p-4">
                <form method="post">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="row g-3">
                        <div class="col-md-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="apk_ordered" value="1" id="apk_o" <?php echo ($get_vendor_details['apk_ordered'] ?? 0) ? 'checked' : ''; ?>>
                                <label class="form-check-label small fw-bold" for="apk_o">Android APK</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="ios_ordered" value="1" id="ios_o" <?php echo ($get_vendor_details['ios_ordered'] ?? 0) ? 'checked' : ''; ?>>
                                <label class="form-check-label small fw-bold" for="ios_o">iOS App</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="playstore_ordered" value="1" id="ps_o" <?php echo ($get_vendor_details['playstore_ordered'] ?? 0) ? 'checked' : ''; ?>>
                                <label class="form-check-label small fw-bold" for="ps_o">Play Store Listing</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="sms_bridge_ordered" value="1" id="sms_o" <?php echo ($get_vendor_details['sms_bridge_ordered'] ?? 0) ? 'checked' : ''; ?>>
                                <label class="form-check-label small fw-bold" for="sms_o">PrintHub APP APK</label>
                            </div>
                        </div>
                    </div>
                    <button name="update-app-orders" type="submit" class="btn btn-primary mt-3 rounded-pill px-4 fw-bold">Update App Orders</button>
                </form>
            </div>
        </div>

        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0 text-success"><i class="bi bi-calendar-check me-2"></i>Manual Renewal</h5></div>
            <div class="card-body p-4">
                <form method="post">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="row g-3 align-items-end">
                        <div class="col-md-8">
                            <label class="form-label small fw-bold">SUBSCRIPTION EXPIRY DATE</label>
                            <input name="expiry-date" type="date" value="<?php echo $get_vendor_details['expiry_date']; ?>" class="form-control rounded-3" required/>
                        </div>
                        <div class="col-md-4">
                            <button name="update-subscription" type="submit" class="btn btn-success w-100 rounded-pill fw-bold">Update Expiry</button>
                        </div>
                    </div>
                    <div class="mt-2 small text-muted">Updating this will automatically set the vendor status to <b>Active</b>.</div>
                </form>
            </div>
        </div>

        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="fw-bold mb-0 text-info"><i class="bi bi-person-badge me-2"></i>NIN Card Service</h5>
            </div>
            <div class="card-body p-4">
                <form method="post" class="d-flex align-items-center gap-3 flex-wrap">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="flex-grow-1">
                        <h6 class="fw-bold mb-1">Enable NIN Card Service</h6>
                        <p class="text-muted small mb-0">Toggle whether this vendor's users can generate Digital NIN Slips. Normally activated by the vendor via the wallet payment, but you can grant or revoke it manually here.</p>
                    </div>
                    <div class="form-check form-switch fs-3">
                        <input class="form-check-input" type="checkbox" role="switch" name="nin_card_enabled" value="1" id="nin-card-toggle"
                            <?php echo ($get_vendor_details['nin_card_enabled'] ?? 0) ? 'checked' : ''; ?>>
                    </div>
                    <button name="toggle-nin-card" type="submit" class="btn btn-info rounded-pill px-4 fw-bold text-white">
                        <i class="bi bi-save2 me-1"></i> Save
                    </button>
                </form>
            </div>
        </div>
        
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="fw-bold mb-0" style="color:#7c3aed;"><i class="bi bi-cpu-fill me-2"></i>AI Suite Control</h5>
            </div>
            <div class="card-body p-4">
                <form method="post">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">AI FEATURE STATUS</label>
                            <div class="form-check form-switch fs-4">
                                <input class="form-check-input" type="checkbox" role="switch" name="ai_status" value="1" <?php echo ($get_vendor_details['ai_status'] ?? 0) ? 'checked' : ''; ?>>
                                <label class="form-check-label small" for="ai_status"><?php echo ($get_vendor_details['ai_status'] ?? 0) ? 'Active' : 'Inactive'; ?></label>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">TOKEN BALANCE</label>
                            <input name="ai_token_balance" type="number" value="<?php echo $get_vendor_details['ai_token_balance'] ?? 0; ?>" class="form-control rounded-3" required />
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">PRICE PER 1K TOKENS (₦)</label>
                            <input name="ai_price_per_1k" type="number" step="0.01" value="<?php echo $get_vendor_details['ai_price_per_1k_tokens'] ?? 100.00; ?>" class="form-control rounded-3" required />
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">ASSIGNED AI MODEL</label>
                            <select name="ai_model" class="form-select rounded-3">
                                <option value="gemini-1.5-flash" <?php echo ($get_vendor_details['ai_model_assigned'] ?? '') == 'gemini-1.5-flash' ? 'selected' : ''; ?>>Gemini 1.5 Flash (Default)</option>
                                <option value="gemini-1.5-pro" <?php echo ($get_vendor_details['ai_model_assigned'] ?? '') == 'gemini-1.5-pro' ? 'selected' : ''; ?>>Gemini 1.5 Pro (Intelligent)</option>
                                <option value="deepseek-chat" <?php echo ($get_vendor_details['ai_model_assigned'] ?? '') == 'deepseek-chat' ? 'selected' : ''; ?>>DeepSeek Chat (Balanced)</option>
                                <option value="llama3-70b-8192" <?php echo ($get_vendor_details['ai_model_assigned'] ?? '') == 'llama3-70b-8192' ? 'selected' : ''; ?>>Llama 3 70B (Powerful)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">ACTIVATION REQUEST STATUS</label>
                            <select name="ai_request_status" class="form-select rounded-3">
                                <option value="" <?php echo empty($get_vendor_details['ai_request_status']) ? 'selected' : ''; ?>>None (No Request)</option>
                                <option value="pending" <?php echo ($get_vendor_details['ai_request_status'] ?? '') == 'pending' ? 'selected' : ''; ?>>Pending Approval</option>
                                <option value="approved" <?php echo ($get_vendor_details['ai_request_status'] ?? '') == 'approved' ? 'selected' : ''; ?>>Approved</option>
                                <option value="rejected" <?php echo ($get_vendor_details['ai_request_status'] ?? '') == 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                            </select>
                        </div>
                    </div>
                    <button name="update-ai-settings" type="submit" class="btn mt-4 rounded-pill px-5 fw-bold text-white" style="background:#7c3aed;">
                        <i class="bi bi-lightning-charge me-1"></i> Update AI Configuration
                    </button>
                </form>
            </div>
        </div>

        <?php
            $target_channels = array('google' => true, 'email' => true);
            if (function_exists('bc_action_channels') && !empty($get_vendor_details['id'])) {
                try { $target_channels = bc_action_channels('sas_vendors', $get_vendor_details); } catch (Throwable $e) { $target_channels = array('google' => true, 'email' => true); }
            }
            $target_is_pin_only = !empty($get_vendor_details['pin_only_mode']) || (empty($target_channels['google']) && empty($target_channels['email']));
        ?>
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 border-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <h5 class="fw-bold mb-0 text-primary"><i class="bi bi-shield-lock-fill me-2"></i>Security PIN-Only Access &amp; Auth Reset</h5>
                <?php if($target_is_pin_only): ?>
                    <span class="badge bg-warning text-dark rounded-pill px-3 py-2">Security PIN-Only Active</span>
                <?php else: ?>
                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3 py-2">Standard 2FA / Email OTP Active</span>
                <?php endif; ?>
            </div>
            <div class="card-body p-4">
                <p class="small text-muted mb-3">
                    Use this if the vendor is not receiving Email OTPs. Enabling <strong>Security PIN-Only Mode</strong> resets the vendor's Login OTP, Email OTP, Google Authenticator, and Google SSO settings so the vendor can sign in to <code>bc-admin</code>, save settings, and complete transactions using only their 4-digit Security PIN. The vendor can choose to update or re-enable other authentication methods later in Account Settings.
                </p>
                <form method="post" class="mb-3" onsubmit="return confirm('Reset this vendor\'s security settings and switch their admin account to Security PIN-Only mode?');">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">SET / REPLACE 4-DIGIT SECURITY PIN <?php echo !empty($get_vendor_details['security_pin']) ? '(OPTIONAL — LEAVE BLANK TO KEEP CURRENT)' : '(REQUIRED)'; ?></label>
                            <input name="pin_only_new_pin" type="password" maxlength="4" pattern="[0-9]{4}" inputmode="numeric" autocomplete="new-password" placeholder="<?php echo !empty($get_vendor_details['security_pin']) ? 'Leave blank to keep existing PIN' : 'Enter 4-digit PIN'; ?>" class="form-control rounded-3" <?php echo empty($get_vendor_details['security_pin']) ? 'required' : ''; ?>/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">CONFIRM SECURITY PIN</label>
                            <input name="pin_only_con_pin" type="password" maxlength="4" pattern="[0-9]{4}" inputmode="numeric" autocomplete="new-password" placeholder="<?php echo !empty($get_vendor_details['security_pin']) ? 'Repeat only if changing PIN' : 'Confirm 4-digit PIN'; ?>" class="form-control rounded-3" <?php echo empty($get_vendor_details['security_pin']) ? 'required' : ''; ?>/>
                        </div>
                    </div>
                    <button name="enable-pin-only" type="submit" class="btn btn-primary mt-4 rounded-pill px-4 fw-bold">
                        <i class="bi bi-unlock-fill me-1"></i> Reset Security Settings &amp; Allow Security PIN Only
                    </button>
                </form>
                <?php if($target_is_pin_only): ?>
                    <hr class="my-3">
                    <form method="post" class="d-flex flex-wrap align-items-center justify-content-between gap-2 m-0">
                        <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                        <div class="small text-muted">Want to revert this vendor back to standard platform 2FA / Email OTP enforcement?</div>
                        <button name="disable-pin-only" type="submit" class="btn btn-outline-secondary rounded-pill px-4 fw-bold" onclick="return confirm('Restore standard 2FA / Email OTP defaults for this vendor?');">Restore Standard 2FA / Email OTP</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 border-0 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <h5 class="fw-bold mb-0 text-warning"><i class="bi bi-key-fill me-2"></i>Reset Security PIN</h5>
                <?php if(!empty($get_vendor_details['security_pin'])): ?>
                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3 py-2">PIN Configured</span>
                <?php else: ?>
                    <span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-3 py-2">Not Set (Vendor Prompted on Next Login)</span>
                <?php endif; ?>
            </div>
            <div class="card-body p-4">
                <form method="post" class="mb-3">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">NEW 4-DIGIT SECURITY PIN</label>
                            <input name="new-pin" type="password" maxlength="4" pattern="[0-9]{4}" inputmode="numeric" autocomplete="new-password" placeholder="4 digits" class="form-control rounded-3" required/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">CONFIRM SECURITY PIN</label>
                            <input name="con-new-pin" type="password" maxlength="4" pattern="[0-9]{4}" inputmode="numeric" autocomplete="new-password" placeholder="4 digits" class="form-control rounded-3" required/>
                        </div>
                    </div>
                    <button name="reset-security-pin" type="submit" class="btn btn-warning text-dark mt-4 rounded-pill px-5 fw-bold">Update Security PIN</button>
                </form>
                <hr class="my-3">
                <form method="post" class="d-flex flex-wrap align-items-center justify-content-between gap-2 m-0">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="small text-muted">Or clear the existing PIN so the vendor is prompted to choose a fresh 4-digit PIN on their next admin login.</div>
                    <button name="clear-security-pin" type="submit" class="btn btn-outline-warning text-dark rounded-pill px-4 fw-bold" onclick="return confirm('Clear this vendor\'s Security PIN? They will be prompted to set a new 4-digit PIN on their next admin login.');">Clear Security PIN</button>
                </form>
            </div>
        </div>
        
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
            <div class="card-header bg-white py-3 border-0"><h5 class="fw-bold mb-0 text-danger">Reset Password</h5></div>
            <div class="card-body p-4">
                <form method="post">
                    <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">NEW PASSWORD</label>
                            <input name="new-pass" type="password" class="form-control rounded-3" required/>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">CONFIRM PASSWORD</label>
                            <input name="con-new-pass" type="password" class="form-control rounded-3" required/>
                        </div>
                    </div>
                    <button name="change-password" type="submit" class="btn btn-outline-danger mt-4 rounded-pill px-5 fw-bold">Update Password</button>
                </form>
            </div>
        </div>

    <?php }else{ ?>
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden py-5">
            <div class="card-body text-center py-5">
                <img src="<?php echo $web_http_host; ?>/asset/ooops.gif" class="img-fluid mb-4" style="max-height: 200px;"/>
                <h3 class="fw-bold text-primary">Ooops!</h3>
                <p class="text-muted">Vendor account not found in our records.</p>
                <a href="Vendors.php" class="btn btn-primary px-5 rounded-pill fw-bold mt-3">Back to Vendors</a>
            </div>
        </div>
    <?php } ?>
        </div>
    </div>
  </section>
    
    


<?php bc_adm_foot(array("area" => "spadmin")); ?>
