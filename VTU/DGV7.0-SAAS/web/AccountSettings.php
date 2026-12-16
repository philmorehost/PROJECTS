<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-config.php");
require_once __DIR__.'/../func/bc-totp-setup.php';
bc_totp_setup_handle('sas_users', $get_logged_user_details);

        
    if(isset($_POST["update-profile"])){
        $first = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["first"]))));
    	$last = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["last"]))));
        $other = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["other"]))));
    	$quest = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["quest"])));
    	$answer = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["answer"]))));
    	$address = mysqli_real_escape_string($connection_server, trim(strip_tags(ucwords($_POST["address"]))));
        $country_raw = trim(strip_tags((string)($_POST["country"] ?? ($get_logged_user_details['country'] ?? ''))));
        $country_info = ($country_raw !== '' && function_exists('bc_world_country_lookup')) ? bc_world_country_lookup($country_raw) : null;
        $country = mysqli_real_escape_string($connection_server, $country_info ? $country_info['name'] : '');
        $phone_raw = trim(strip_tags((string)($_POST["phone"] ?? '')));
        $phone_norm = function_exists('bc_normalize_world_phone')
            ? bc_normalize_world_phone($phone_raw, $country_info ? $country_info['code'] : $country_raw)
            : (is_numeric($phone_raw) && strlen($phone_raw) == 11 ? $phone_raw : '');
        $phone = mysqli_real_escape_string($connection_server, $phone_norm);
        
        if(!empty($first) && !empty($last) && !empty($quest) && is_numeric($quest) && !empty($answer) && !empty($address) && !empty($phone_raw)){
            $check_user_details = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='".$get_logged_user_details["vendor_id"]."' && username='".$get_logged_user_details["username"]."'");
            if($check_user_details && mysqli_num_rows($check_user_details) == 1){
                if((strlen($answer) >= 3) && (strlen($answer) <= 20)){
                    if($phone !== ''){
                    	$has_country_col = function_exists('bc_ensure_user_country_column') && bc_ensure_user_country_column($connection_server);
                    	$country_upd_sql = ($has_country_col && $country !== '') ? ", country='$country'" : "";
                    	mysqli_query($connection_server, "UPDATE sas_users SET security_quest='$quest', security_answer='$answer', firstname='$first', lastname='$last', othername='$other', home_address='$address', phone_number='$phone'{$country_upd_sql} WHERE vendor_id='".$get_logged_user_details["vendor_id"]."' && username='".$get_logged_user_details["username"]."'");
                		// Email Beginning
               			$log_template_encoded_text_array = array("{firstname}" => $first, "{lastname}" => $last, "{email}" => $get_logged_user_details["email"], "{phone}" => $phone, "{address}" => $address, "{security_answer}" => $answer);
               			$raw_log_template_subject = getUserEmailTemplate('user-account-update','subject');
               			$raw_log_template_body = getUserEmailTemplate('user-account-update','body');
               			foreach($log_template_encoded_text_array as $array_key => $array_val){
              				$raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
               				$raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
               			}
               			sendVendorEmail($get_logged_user_details["email"], $raw_log_template_subject, $raw_log_template_body);
               			// Email End
               			
               			//Profile Information Updated Successfully
               			$json_response_array = array("desc" => "Profile Information Updated Successfully");
               			$json_response_encode = json_encode($json_response_array,true);
                	}else{
                		//Invalid phone number
                		$json_response_array = array("desc" => "Enter a valid local or international phone number (7-15 digits)");
                		$json_response_encode = json_encode($json_response_array,true);
                	}
                }else{
                    //Security Answer Must Be Between 3-20 Charaters Without Special Charaters
                    $json_response_array = array("desc" => "Security Answer Must Be Between 3-20 Charaters Without Special Charaters");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                if($check_user_details && mysqli_num_rows($check_user_details) == 0){
                    //User Not Exists
                    $json_response_array = array("desc" => "User Not Exists");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    if($check_user_details && mysqli_num_rows($check_user_details) > 1){
                        //Duplicated Details, Contact Admin
                        $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }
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
                    if(empty($quest)){
                        //Security Question Field Empty
                        $json_response_array = array("desc" => "Security Question Field Empty");
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        if(!is_numeric($quest)){
                            //Security Question Cannot Be String
                            $json_response_array = array("desc" => "Security Question Cannot Be String");
                            $json_response_encode = json_encode($json_response_array,true);
                        }else{
                            if(empty($answer)){
                                //Security Answer Field Empty
                                $json_response_array = array("desc" => "Security Answer Field Empty");
                                $json_response_encode = json_encode($json_response_array,true);
                            }else{
                                if(empty($address)){
                                    //Home Address Field Empty
                                    $json_response_array = array("desc" => "Home Address Field Empty");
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
    }
    
    
    // §29: Google Authenticator (TOTP) enrolment + forced-change completion.
    if (isset($_POST["totp-disable"])) {
    $mandate = bc_enrollment_policy($get_logged_user_details['vendor_id']);
    if ($mandate['user']) { http_response_code(403); exit('Your administrator requires Google Authenticator. It cannot be disabled.'); }
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $pin_ok = function_exists('verifyUserPIN') && verifyUserPIN((string)($_POST["pin"] ?? ''), $get_logged_user_details);
        $ok = $pin_ok && function_exists('bc_totp_disable') && bc_totp_disable('sas_users', (int)$get_logged_user_details['id']);
        if ($ok && function_exists('bc_sec_audit')) bc_sec_audit((int)$get_logged_user_details['vendor_id'], 'user', $get_logged_user_details['username'], 'totp_disabled', $get_logged_user_details['username'], 'Authenticator app disabled');
        $_SESSION["product_purchase_response"] = $ok ? "Authenticator app disabled." : "Error: Enter your current PIN to disable the authenticator.";
        header("Location: " . $_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["change-password"])){
        $old_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["old-pass"])));
    	$new_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["new-pass"])));
        $con_new_pass = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["con-new-pass"])));
        
        if(!empty($old_pass) && !empty($new_pass) && !empty($con_new_pass)){
            $check_user_details = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='".$get_logged_user_details["vendor_id"]."' && username='".$get_logged_user_details["username"]."'");
            if($check_user_details && mysqli_num_rows($check_user_details) == 1){
                $md5_old_pass = md5($old_pass);
                $md5_new_pass = md5($new_pass);
                $md5_con_new_pass = md5($con_new_pass);
                
                // §29: stored hash may be bcrypt (new) or legacy MD5.
                $sec29_old_ok = function_exists('bc_verify_password') ? bc_verify_password($old_pass, (string)$get_logged_user_details["password"]) : hash_equals((string)$get_logged_user_details["password"], $md5_old_pass);
                if($sec29_old_ok){
                    if($md5_new_pass !== $get_logged_user_details["password"]){
                        if($md5_new_pass == $md5_con_new_pass){
                            // §29: store bcrypt (login accepts legacy MD5 too), clear
                            // any forced-change flag and audit the event.
                            $sec29_hash = function_exists('bc_hash_password') ? bc_hash_password($new_pass) : $md5_new_pass;
                            if (function_exists('bc_q')) {
                                bc_q("UPDATE sas_users SET password=? WHERE vendor_id=? AND username=?", array($sec29_hash, (int)$get_logged_user_details["vendor_id"], (string)$get_logged_user_details["username"]));
                            } else {
                                mysqli_query($connection_server, "UPDATE sas_users SET password='" . mysqli_real_escape_string($connection_server, $sec29_hash) . "' WHERE vendor_id='" . (int)$get_logged_user_details["vendor_id"] . "' && username='" . mysqli_real_escape_string($connection_server, (string)$get_logged_user_details["username"]) . "'");
                            }
                            if (function_exists('bc_sec_audit')) bc_sec_audit((int)$get_logged_user_details["vendor_id"], 'user', (string)$get_logged_user_details["username"], 'password_changed', (string)$get_logged_user_details["username"], !empty($get_logged_user_details['force_password_change']) ? 'Forced password change completed' : 'Password changed in settings');
                            // Email Beginning
                            $log_template_encoded_text_array = array("{firstname}" => $get_logged_user_details["firstname"], "{lastname}" => $get_logged_user_details["lastname"]);
                            $raw_log_template_subject = getUserEmailTemplate('user-pass-update','subject');
                            $raw_log_template_body = getUserEmailTemplate('user-pass-update','body');
                            foreach($log_template_encoded_text_array as $array_key => $array_val){
                            	$raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
                            	$raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
                            }
                            sendVendorEmail($get_logged_user_details["email"], $raw_log_template_subject, $raw_log_template_body);
                            // Email End
                            
                            //Account Password Updated Successfully
                            $json_response_array = array("desc" => "Account Password Updated Successfully");
                            $json_response_encode = json_encode($json_response_array,true);
                        }else{
                            //New & Confirm Password Not Match
                            $json_response_array = array("desc" => "New & Confirm Password Not Match");
                            $json_response_encode = json_encode($json_response_array,true);
                        }
                    }else{
                        //New & Old Password Must Be Different
                        $json_response_array = array("desc" => "New & Old Password Must Be Different");
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }else{
                    //Incorrect Old Password
                    $json_response_array = array("desc" => "Incorrect Old Password");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                if($check_user_details && mysqli_num_rows($check_user_details) == 0){
                    //User Not Exists
                    $json_response_array = array("desc" => "User Not Exists");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    if($check_user_details && mysqli_num_rows($check_user_details) > 1){
                    //Duplicated Details, Contact Admin
                        $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }
            }
        }else{
            if(empty($old_pass)){
                //Old Password Field Empty
                $json_response_array = array("desc" => "Old Password Field Empty");
                $json_response_encode = json_encode($json_response_array,true);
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
        }
    
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
    }

if (isset($_POST["update-user-security"])) {
    bc_validate_csrf();
    $new_pin = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["new_pin"] ?? '')));
    $con_pin = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["con_pin"] ?? '')));
    $old_pin = trim(strip_tags($_POST["old_pin"] ?? ''));

    if (!empty($new_pin)) {
        if (is_numeric($new_pin) && strlen($new_pin) == 4) {
            if ($new_pin === $con_pin) {
                // Replacing an existing PIN requires the current one: a hijacked session must not
                // be able to install its own PIN and empty the wallet.
                $has_existing_pin = !empty($get_logged_user_details['security_pin']) || !empty($get_logged_user_details['transaction_pin']);
                if ($has_existing_pin && !bc_verify_pin_secure($old_pin, $get_logged_user_details, 'set_pin')) {
                    $_SESSION["product_purchase_response"] = "Current PIN is incorrect.";
                } elseif (in_array($new_pin, array('0000','1111','2222','3333','4444','5555','6666','7777','8888','9999','1234','4321'), true)) {
                    $_SESSION["product_purchase_response"] = "That PIN is too easy to guess. Please choose another.";
                } else {
                    $hashed_pin = password_hash($new_pin, PASSWORD_DEFAULT);
                    mysqli_query($connection_server, "UPDATE sas_users SET transaction_pin='$new_pin', security_pin='$hashed_pin' WHERE id='".$get_logged_user_details['id']."'");
                    $_SESSION["product_purchase_response"] = "Security settings and PIN updated successfully";
                }
            } else {
                $_SESSION["product_purchase_response"] = "PIN and Confirm PIN do not match";
            }
        } else {
            $_SESSION["product_purchase_response"] = "PIN must be 4 digits";
        }
    } else {
         $_SESSION["product_purchase_response"] = "Security settings updated successfully";
    }

    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

if (isset($_POST["apply-ai-voice"])) {
    $uid = $get_logged_user_details['id'];
    // Re-verify the count
    $tx_count_q = mysqli_query($connection_server, "SELECT COUNT(*) as c FROM sas_transactions WHERE username='".$get_logged_user_details["username"]."' AND status=1");
    $tx_count = ($tx_count_q && $row_c = mysqli_fetch_assoc($tx_count_q)) ? (int)$row_c['c'] : 0;
    
    // Get vendor limit
    $v_limit_q = mysqli_query($connection_server, "SELECT voice_tx_threshold, ai_voice_fee_tokens FROM sas_vendors WHERE id='".$get_logged_user_details["vendor_id"]."'");
    $v_limit_row = ($v_limit_q) ? mysqli_fetch_assoc($v_limit_q) : null;
    $v_limit = $v_limit_row['voice_tx_threshold'] ?? 50;
    $v_fee = $v_limit_row['ai_voice_fee_tokens'] ?? 0;

    if ($tx_count >= $v_limit) {
        if ((int)$get_logged_user_details['ai_token_balance'] >= $v_fee) {
            $new_token_bal = (int)$get_logged_user_details['ai_token_balance'] - $v_fee;
            mysqli_query($connection_server, "UPDATE sas_users SET ai_status=1, ai_voice_status=1, ai_token_balance='$new_token_bal' WHERE id='$uid'");
            $_SESSION["product_purchase_response"] = "✅ AI Assistant enabled! " . ($v_fee > 0 ? "$v_fee tokens deducted. " : "") . "Your Zero-Click Voice access is now pending admin review.";
        } else {
            $_SESSION["product_purchase_response"] = "❌ You need at least $v_fee AI tokens to activate this feature.";
        }
    } else {
        $_SESSION["product_purchase_response"] = "You have not met the transaction requirement ($v_limit) to apply.";
    }
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

if (isset($_POST["buy-user-ai-tokens"])) {
    $uid = $get_logged_user_details['id'];
    $vid = $get_logged_user_details['vendor_id'];
    $token_amount = (int)($_POST["token_amount"] ?? 0);
    
    // Get vendor's token price for users
    $v_q = mysqli_query($connection_server, "SELECT ai_user_token_price, ai_status FROM sas_vendors WHERE id='$vid'");
    $v_data = ($v_q && $v_q !== false) ? mysqli_fetch_assoc($v_q) : null;
    $price_per_1k = (float)($v_data['ai_user_token_price'] ?? 150.00);
    $cost = ($token_amount / 1000) * $price_per_1k;

    if ($token_amount >= 100 && $get_logged_user_details['balance'] >= $cost) {
        $ref = "AI_TKN_" . time() . rand(10, 99);
        $desc = "Purchase of $token_amount AI Tokens";
        
        // Use the platform's chargeUser logic or manual query
        $new_bal = $get_logged_user_details['balance'] - $cost;
        $new_token_bal = $get_logged_user_details['ai_token_balance'] + $token_amount;
        
        $upd = mysqli_query($connection_server, "UPDATE sas_users SET balance = balance - $cost, ai_token_balance = ai_token_balance + $token_amount WHERE id='$uid' AND balance >= $cost");
        if ($upd && mysqli_affected_rows($connection_server) > 0) {
            mysqli_query($connection_server, "UPDATE sas_vendors SET ai_token_balance = ai_token_balance - $token_amount WHERE id='$vid'");
            mysqli_query($connection_server, "INSERT INTO sas_transactions (vendor_id, product_unique_id, type_alternative, reference, username, amount, discounted_amount, balance_before, balance_after, description, mode, api_website, status, date) VALUES ('$vid', 'AI_TOKEN', 'AI Token Purchase', '$ref', '".$get_logged_user_details['username']."', '$token_amount', '$cost', '".$get_logged_user_details['balance']."', '$new_bal', '$desc', 'web', '".bc_safe_host_sql($connection_server)."', 1, NOW())");
            $_SESSION["product_purchase_response"] = "✅ $token_amount AI Tokens purchased successfully!";
        } else {
            $_SESSION["product_purchase_response"] = "❌ Insufficient balance or invalid amount.";
        }
    } else {
        $_SESSION["product_purchase_response"] = "❌ Insufficient balance or invalid amount.";
    }
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Account Settings | " . ($get_all_site_details["site_title"]));
?>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "USER ACCOUNT SETTINGS", "crumb" => "Home / Account Settings")); ?><!-- End Page Title -->
<?php
$acct_first = trim((string)($get_logged_user_details['firstname'] ?? ''));
$acct_last = trim((string)($get_logged_user_details['lastname'] ?? ''));
$acct_fullname = trim($acct_first . ' ' . $acct_last);
if ($acct_fullname === '') $acct_fullname = (string)($get_logged_user_details['username'] ?? 'Account');
$acct_initials = strtoupper(substr($acct_first !== '' ? $acct_first : $acct_fullname, 0, 1) . substr($acct_last, 0, 1));
if ($acct_initials === '') $acct_initials = 'U';
$acct_pin_set = !empty($get_logged_user_details['security_pin']) || !empty($get_logged_user_details['transaction_pin']);
$sec29_q = mysqli_query($connection_server, "SELECT two_factor_type, totp_secret FROM sas_users WHERE id='" . (int)$get_logged_user_details['id'] . "' LIMIT 1");
$sec29_row = $sec29_q ? mysqli_fetch_assoc($sec29_q) : array('two_factor_type' => 'none', 'totp_secret' => '');
$sec29_state = (string)($sec29_row['two_factor_type'] ?? 'none');
$acct_2fa_on = ($sec29_state === 'totp');
?>
<style data-pkx="account-settings">
.pk-app__wrap .acct-hero {
    background: linear-gradient(135deg, color-mix(in srgb, var(--brand) 10%, var(--surface)) 0%, var(--surface) 65%);
    border: 1px solid color-mix(in srgb, var(--brand) 18%, var(--line));
    border-radius: 20px;
    padding: 20px 22px;
}
.pk-app__wrap .acct-avatar {
    width: 56px; height: 56px; flex: 0 0 56px; border-radius: 16px;
    display: inline-flex; align-items: center; justify-content: center;
    background: linear-gradient(135deg, var(--brand), var(--brand-dark));
    color: var(--brand-fg, #fff); font-weight: 800; font-size: 1.2rem; letter-spacing: .04em;
    box-shadow: 0 10px 22px -10px color-mix(in srgb, var(--brand) 75%, transparent);
}
.pk-app__wrap .acct-card {
    border-radius: 20px;
    border: 1px solid var(--line);
    background: var(--surface);
    box-shadow: 0 2px 6px rgba(15, 23, 42, .04), 0 14px 32px -18px rgba(15, 23, 42, .16);
    overflow: hidden;
}
.pk-app__wrap .acct-card__head {
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
    padding: 18px 22px;
    border-bottom: 1px solid var(--line);
    background: linear-gradient(180deg, color-mix(in srgb, var(--wash) 75%, var(--surface)) 0%, var(--surface) 100%);
}
.pk-app__wrap .acct-card__titlegrp { display: flex; align-items: center; gap: 12px; min-width: 0; }
.pk-app__wrap .acct-card__body { padding: 22px; }
.pk-app__wrap .acct-icon {
    width: 42px; height: 42px; flex: 0 0 42px; border-radius: 12px;
    display: inline-flex; align-items: center; justify-content: center; font-size: 1.15rem;
    background: color-mix(in srgb, var(--brand) 12%, var(--surface)); color: var(--brand-ink);
}
.pk-app__wrap .acct-icon--danger { background: rgba(220, 38, 38, .1); color: var(--bad); }
.pk-app__wrap .acct-icon--warning { background: rgba(217, 119, 6, .12); color: var(--warn); }
.pk-app__wrap .acct-icon--success { background: rgba(21, 128, 61, .12); color: var(--ok); }
.pk-app__wrap .acct-subpanel {
    background: var(--wash); border: 1px solid var(--line); border-radius: 14px; padding: 16px;
}
.pk-app__wrap .acct-pin-input {
    text-align: center; font-weight: 800; letter-spacing: .38em; font-size: 1.05rem;
}
.pk-app__wrap .acct-help-card {
    background: linear-gradient(135deg, var(--brand) 0%, var(--brand-dark) 100%);
    color: var(--brand-fg, #fff);
    border: 0; border-radius: 20px; padding: 22px;
    box-shadow: 0 18px 36px -18px color-mix(in srgb, var(--brand) 75%, transparent);
}
.pk-app__wrap .acct-help-card .acct-help-icon {
    width: 42px; height: 42px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center;
    background: rgba(255, 255, 255, .18); color: #fff; font-size: 1.2rem;
}
.pk-app__wrap .acct-bio-card {
    border: 1px solid color-mix(in srgb, var(--brand) 20%, var(--line));
    background: linear-gradient(135deg, color-mix(in srgb, var(--brand) 5%, var(--surface)) 0%, var(--surface) 70%);
}
.pk-app__wrap .acct-bio-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.pk-app__wrap .bc-totp-setup {
    background: var(--wash); border: 1px solid var(--line) !important; border-radius: 14px !important; padding: 16px !important; margin: 0 !important;
}
.pk-app__wrap .bc-totp-setup h5 { font-size: .95rem; font-weight: 700; margin-bottom: 6px; }
.pk-app__wrap .bc-totp-setup p { font-size: .82rem; color: var(--muted); }
.pk-app__wrap .bc-totp-setup code { background: var(--surface); border: 1px solid var(--line); border-radius: 10px; font-size: .84rem; word-break: break-all; }
.pk-app__wrap .bc-totp-setup .btn { width: 100%; }
@media (max-width: 575.98px) {
    .pk-app__wrap .acct-hero { padding: 16px; }
    .pk-app__wrap .acct-card__head { padding: 15px 16px; flex-wrap: wrap; }
    .pk-app__wrap .acct-card__body { padding: 16px; }
    .pk-app__wrap .acct-bio-actions .btn { width: 100%; }
}
</style>

    <section class="section dashboard">
      <div class="card acct-hero mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
          <div class="d-flex align-items-center gap-3" style="min-width:0;">
            <div class="acct-avatar" aria-hidden="true"><?php echo htmlspecialchars($acct_initials, ENT_QUOTES, 'UTF-8'); ?></div>
            <div style="min-width:0;">
              <h5 class="fw-bold mb-1 text-truncate"><?php echo htmlspecialchars($acct_fullname, ENT_QUOTES, 'UTF-8'); ?></h5>
              <div class="small text-muted text-truncate">@<?php echo htmlspecialchars((string)($get_logged_user_details['username'] ?? ''), ENT_QUOTES, 'UTF-8'); ?> &middot; <?php echo htmlspecialchars((string)($get_logged_user_details['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2">
            <span class="badge <?php echo $acct_pin_set ? 'bg-success' : 'bg-warning'; ?>">
              <i class="bi bi-shield-lock me-1"></i><?php echo $acct_pin_set ? 'PIN Active' : 'PIN Not Set'; ?>
            </span>
            <span class="badge <?php echo $acct_2fa_on ? 'bg-success' : 'bg-secondary'; ?>">
              <i class="bi bi-phone-lock me-1"></i><?php echo $acct_2fa_on ? '2FA Enabled' : '2FA Off'; ?>
            </span>
          </div>
        </div>
      </div>

      <div class="row g-4 align-items-start">
        <div class="col-lg-8">
            <div class="card acct-card mb-4">
                <div class="acct-card__head">
                    <div class="acct-card__titlegrp">
                        <span class="acct-icon"><i class="bi bi-person-badge"></i></span>
                        <div>
                            <h5 class="fw-bold mb-0">Personal Profile</h5>
                            <p class="small text-muted mb-0">Update your identity, contact details and recovery question.</p>
                        </div>
                    </div>
                </div>
                <div class="acct-card__body">
                    <form method="post" action="">
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label">First Name</label>
                                <input name="first" type="text" value="<?php echo htmlspecialchars((string)$get_logged_user_details['firstname'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control" required/>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Last Name</label>
                                <input name="last" type="text" value="<?php echo htmlspecialchars((string)$get_logged_user_details['lastname'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control" required/>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Other Name</label>
                                <input name="other" type="text" value="<?php echo htmlspecialchars((string)$get_logged_user_details['othername'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control" placeholder="Optional" />
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Phone Number</label>
                                <input name="phone" type="tel" value="<?php echo htmlspecialchars((string)$get_logged_user_details['phone_number'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control" required/>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Country</label>
                                <select name="country" class="form-select">
                                    <option value="">Select Country</option>
                                    <?php
                                        if (function_exists('bc_world_countries')) {
                                            $acct_country_info = bc_world_country_lookup((string)($get_logged_user_details['country'] ?? ''));
                                            $acct_country_code = $acct_country_info ? $acct_country_info['code'] : '';
                                            foreach (bc_world_countries() as $c) {
                                                $sel = ($acct_country_code !== '' && $c['code'] === $acct_country_code) ? 'selected' : '';
                                                echo '<option value="'.htmlspecialchars($c['code'], ENT_QUOTES, 'UTF-8').'" '.$sel.'>'.htmlspecialchars($c['name'].' (+'.$c['dial'].')', ENT_QUOTES, 'UTF-8').'</option>';
                                            }
                                        }
                                    ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Home Address</label>
                                <input name="address" type="text" value="<?php echo htmlspecialchars((string)$get_logged_user_details['home_address'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control" required/>
                            </div>
                        </div>

                        <div class="acct-subpanel mb-4">
                            <div class="d-flex align-items-center gap-2 mb-3">
                                <i class="bi bi-patch-question-fill text-primary"></i>
                                <h6 class="fw-bold mb-0">Account Recovery Question</h6>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label">Security Question</label>
                                    <select name="quest" class="form-select" required>
                                        <option value="" default hidden selected>Choose Question</option>
                                        <?php
                                            $get_security_quest_details = mysqli_query($connection_server, "SELECT * FROM sas_security_quests");
                                            while($security_details = mysqli_fetch_assoc($get_security_quest_details)){
                                                $selected = ($security_details["id"] == $get_logged_user_details['security_quest']) ? 'selected' : '';
                                                echo '<option value="'.$security_details["id"].'" '.$selected.'>'.htmlspecialchars((string)$security_details["quest"], ENT_QUOTES, 'UTF-8').'</option>';
                                            }
                                        ?>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Secret Answer</label>
                                    <input name="answer" type="text" value="<?php echo htmlspecialchars((string)$get_logged_user_details['security_answer'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control" placeholder="Your secret answer" required/>
                                </div>
                            </div>
                        </div>

                        <button name="update-profile" type="submit" class="btn btn-primary btn-lg w-100 py-3 fw-bold">
                            <i class="bi bi-check2-circle me-1"></i>Update Profile
                        </button>
                    </form>
                </div>
            </div>

            <div class="card acct-card acct-bio-card mb-4" id="biometric-settings-card">
                <div class="acct-card__head">
                    <div class="acct-card__titlegrp">
                        <span class="acct-icon"><i class="bi bi-fingerprint"></i></span>
                        <div>
                            <h5 class="fw-bold mb-0">Biometric / Passkey Login</h5>
                            <p class="small text-muted mb-0">Sign in faster with your device fingerprint or face recognition.</p>
                        </div>
                    </div>
                    <span class="badge bg-secondary" id="biometric-status-badge">Checking</span>
                </div>
                <div class="acct-card__body">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                        <p class="small text-muted mb-0" id="biometric-status-text">Checking device biometric availability…</p>
                        <div class="acct-bio-actions">
                            <button type="button" id="btn-enable-biometric" class="btn btn-primary fw-bold" style="display:none;"><i class="bi bi-plus-circle me-1"></i>Enable Biometric Login</button>
                            <button type="button" id="btn-remove-biometric" class="btn btn-outline-danger fw-bold" style="display:none;"><i class="bi bi-trash3 me-1"></i>Remove Passkeys</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card acct-card mb-4">
                <div class="acct-card__head">
                    <div class="acct-card__titlegrp">
                        <span class="acct-icon acct-icon--danger"><i class="bi bi-shield-lock"></i></span>
                        <div>
                            <h5 class="fw-bold mb-0">Security PIN Setup</h5>
                            <p class="small text-muted mb-0">4-digit transaction authorization PIN</p>
                        </div>
                    </div>
                </div>
                <div class="acct-card__body">
                    <form method="post" action="">
                        <?php echo bc_csrf_field(); ?>
                        <?php if (!empty($get_logged_user_details['security_pin']) || !empty($get_logged_user_details['transaction_pin'])): ?>
                        <div class="mb-3">
                            <label class="form-label">Current PIN</label>
                            <input name="old_pin" type="password" maxlength="4" pattern="[0-9]{4}" class="form-control acct-pin-input" placeholder="••••" inputmode="numeric"/>
                        </div>
                        <?php endif; ?>
                        <div class="mb-3">
                            <label class="form-label">New 4-Digit PIN</label>
                            <input name="new_pin" type="password" maxlength="4" pattern="[0-9]{4}" class="form-control acct-pin-input" placeholder="••••" inputmode="numeric"/>
                        </div>
                        <div class="mb-4">
                            <label class="form-label">Confirm PIN</label>
                            <input name="con_pin" type="password" maxlength="4" pattern="[0-9]{4}" class="form-control acct-pin-input" placeholder="••••" inputmode="numeric"/>
                        </div>
                        <button name="update-user-security" type="submit" class="btn btn-danger btn-lg w-100 py-3 fw-bold">
                            <i class="bi bi-shield-check me-1"></i>Save Security Settings
                        </button>
                    </form>
                </div>
            </div>

            <?php if (function_exists('bc_password_change_required') && bc_password_change_required($get_logged_user_details)): ?>
            <div class="alert alert-danger mb-4"><i class="bi bi-exclamation-triangle-fill me-2"></i><strong>Password change required.</strong> An administrator requires you to set a new password now. Use the Change Password form below before doing anything else.</div>
            <?php endif; ?>

            <div class="card acct-card mb-4">
                <div class="acct-card__head">
                    <div class="acct-card__titlegrp">
                        <span class="acct-icon"><i class="bi bi-phone-lock"></i></span>
                        <div>
                            <h5 class="fw-bold mb-0">Authenticator App (2FA)</h5>
                            <p class="small text-muted mb-0">Two-step transfer protection</p>
                        </div>
                    </div>
                    <span class="badge <?php echo $acct_2fa_on ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $acct_2fa_on ? 'Enabled' : 'Off'; ?></span>
                </div>
                <div class="acct-card__body">
                    <?php if ($sec29_state === 'totp'): ?>
                        <p class="small text-success fw-bold mb-3"><i class="bi bi-check-circle-fill me-1"></i>Enabled — a code is required with your PIN for transfers and withdrawals.</p>
                        <form method="post" action="">
                            <?php echo bc_csrf_field(); ?>
                            <div class="mb-3">
                                <label class="form-label">PIN (Required to Disable)</label>
                                <input name="pin" type="password" maxlength="4" pattern="[0-9]{4}" class="form-control acct-pin-input" placeholder="••••" inputmode="numeric" required/>
                            </div>
                            <button name="totp-disable" type="submit" class="btn btn-outline-danger w-100 fw-bold" onclick="return confirm('Disable authenticator protection?')">Disable Authenticator</button>
                        </form>
                    <?php else: ?>
<?php bc_totp_setup_widget(); ?>
<?php endif; ?>
                </div>
            </div>

            <div class="card acct-card mb-4">
                <div class="acct-card__head">
                    <div class="acct-card__titlegrp">
                        <span class="acct-icon acct-icon--warning"><i class="bi bi-key"></i></span>
                        <div>
                            <h5 class="fw-bold mb-0">Change Password</h5>
                            <p class="small text-muted mb-0">Use a strong, unique password</p>
                        </div>
                    </div>
                </div>
                <div class="acct-card__body">
                    <form method="post" action="">
                        <div class="mb-3">
                            <label class="form-label">Current Password</label>
                            <input name="old-pass" type="password" class="form-control" required/>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">New Password</label>
                            <input name="new-pass" type="password" class="form-control" required/>
                        </div>
                        <div class="mb-4">
                            <label class="form-label">Confirm Password</label>
                            <input name="con-new-pass" type="password" class="form-control" required/>
                        </div>
                        <button name="change-password" type="submit" class="btn btn-warning btn-lg w-100 py-3 fw-bold">
                            <i class="bi bi-lock-fill me-1"></i>Update Password
                        </button>
                    </form>
                </div>
            </div>

            <div class="acct-help-card">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="acct-help-icon"><i class="bi bi-headset"></i></span>
                    <div>
                        <h6 class="fw-bold mb-0 text-white">Need Help?</h6>
                        <span class="small" style="opacity:.82;">Support team is ready to assist</span>
                    </div>
                </div>
                <p class="small mb-3" style="opacity:.86;">If you're having trouble updating your profile or KYC details, please reach out to our support team.</p>
                <?php
                    $get_support_phone_q = mysqli_query($connection_server, "SELECT phone_number FROM sas_admin_payments WHERE vendor_id='".$get_logged_user_details["vendor_id"]."' LIMIT 1");
                    $get_support_phone = $get_support_phone_q ? mysqli_fetch_array($get_support_phone_q) : null;
                    $support_phone = !empty($get_support_phone['phone_number']) ? $get_support_phone['phone_number'] : ($select_vendor_table['phone_number'] ?? '');
                    $wa_phone = (substr($support_phone, 0, 1) == '0') ? "234" . substr($support_phone, 1) : $support_phone;
                ?>
                <a href="https://wa.me/<?php echo htmlspecialchars((string)$wa_phone, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-light btn-sm fw-bold rounded-pill px-3">
                    <i class="bi bi-whatsapp me-1 text-success"></i>Contact Support
                </a>
            </div>
        </div>
      </div>
    </section>

    <script src="/asset/biometric-handler.js" defer></script>
    <script>
    (function(){
        var statusEl = document.getElementById('biometric-status-text');
        var badgeEl = document.getElementById('biometric-status-badge');
        var enableBtn = document.getElementById('btn-enable-biometric');
        var removeBtn = document.getElementById('btn-remove-biometric');
        function setBioBadge(label, cls) {
            if (!badgeEl) return;
            badgeEl.textContent = label;
            badgeEl.className = 'badge ' + cls;
        }
        function refreshBioStatus() {
            if (!window.PublicKeyCredential || !window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable) {
                if (statusEl) statusEl.textContent = 'This browser or device does not support platform biometrics.';
                setBioBadge('Unavailable', 'bg-secondary');
                return;
            }
            window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().then(function(avail){
                if (!avail) {
                    if (statusEl) statusEl.textContent = 'No fingerprint or face recognition sensor is available on this device.';
                    setBioBadge('Unavailable', 'bg-secondary');
                    return null;
                }
                return fetch('biometric-ajax.php?action=status', { credentials: 'same-origin' }).then(function(r){ return r.json(); });
            }).then(function(d){
                if (!d || d.status !== 'success') return;
                if (d.registered) {
                    if (statusEl) statusEl.innerHTML = '<span class="text-success fw-bold">Enabled</span> — You can sign in using fingerprint or face recognition.';
                    setBioBadge('Enabled', 'bg-success');
                    if (enableBtn) { enableBtn.innerHTML = '<i class="bi bi-plus-circle me-1"></i>Add Another Passkey'; enableBtn.style.display = 'inline-flex'; }
                    if (removeBtn) removeBtn.style.display = 'inline-flex';
                } else {
                    if (statusEl) statusEl.textContent = 'Not yet enabled on this account. Enable fingerprint or face sign-in for faster access.';
                    setBioBadge('Not Set', 'bg-warning');
                    if (enableBtn) { enableBtn.innerHTML = '<i class="bi bi-fingerprint me-1"></i>Enable Biometric Login'; enableBtn.style.display = 'inline-flex'; }
                    if (removeBtn) removeBtn.style.display = 'none';
                }
            }).catch(function(){});
        }
        if (enableBtn) {
            enableBtn.addEventListener('click', async function(){
                var ok = await registerBiometric();
                if (ok) refreshBioStatus();
            });
        }
        if (removeBtn) {
            removeBtn.addEventListener('click', function(){
                fetch('biometric-ajax.php?action=remove', { method: 'POST', credentials: 'same-origin' })
                    .then(function(r){ return r.json(); })
                    .then(function(d){
                        if (d && d.status === 'success') {
                            try { localStorage.removeItem('biometric_registered'); } catch(e) {}
                            if (window.Swal) Swal.fire('Removed', 'Biometric passkeys removed.', 'success');
                            refreshBioStatus();
                        }
                    });
            });
        }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', refreshBioStatus);
        } else {
            refreshBioStatus();
        }
    })();
    </script>
	
	<?php bc_app_foot(); ?>
