<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-spadmin-config.php");
require_once __DIR__.'/../func/bc-admin-inline-otp.php';
bc_admin_inline_otp_dispatch($get_logged_spadmin_details,true,'vendor_registration_action');
    include_once("../func/whmp-func.php");
require_once __DIR__.'/../func/bc-vendor-registration.php';
require_once __DIR__.'/../func/bc-vendor-registration-commerce.php';

    // §33/§9: vendor registration actions (verify payment / approve /
    // decline) are POST + CSRF + step-up only. Approving a new vendor and
    // confirming payment need Security PIN + authenticator/email code;
    // declining needs the PIN. Bare GET links no longer perform them.
    $sec33_gate_ok = false;
    if (isset($_POST['sec33_send_code'])) {
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $sec33_send_err = function_exists('bc_stepup_send_email_otp')
            ? bc_stepup_send_email_otp(0, (string)$get_logged_spadmin_details['email'], (string)$get_logged_spadmin_details['email'], 'vendor_registration_action', 'Vendor Registration Action')
            : 'Verification is unavailable.';
        $_SESSION["page_alert"] = $sec33_send_err === '' ? "Verification code sent to your email." : "Error: $sec33_send_err";
        header("Location: VendorRegistrations.php");
        exit();
    }
    if (isset($_POST['vr_action']) && isset($_POST['vr_id'])) {
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $sec33_action = (string)$_POST['vr_action'];
        $sec33_factor = (string)($_POST['sec_factor'] ?? '');
        if ($sec33_action === 'decline') {
            $sec33_input = ['factor_method'=>(string)($_POST['factor_method']??'auto'), 'pin' => (string)($_POST['sec_pin'] ?? ''), 'otp_code' => (string)($_POST['sec_factor'] ?? ''), 'totp_code' => (string)($_POST['sec_factor'] ?? '')];
        } else {
            $sec33_input = ['factor_method'=>(string)($_POST['factor_method']??'auto'), 'pin' => (string)($_POST['sec_pin'] ?? ''), 'otp_code' => $sec33_factor, 'totp_code' => $sec33_factor];
        }
        $sec33_err = function_exists('bc_stepup_spadmin_verify')
            ? bc_stepup_spadmin_verify($get_logged_spadmin_details, $sec33_input, 'vendor_registration_action')
            : 'Verification is unavailable.';
        if ($sec33_err !== '') {
            $_SESSION["page_alert"] = "Error: " . $sec33_err;
            header("Location: VendorRegistrations.php");
            exit();
        }
        $sec33_gate_ok = true;
        if (function_exists('bc_sec_audit')) bc_sec_audit(0, 'spadmin', (string)$get_logged_spadmin_details['email'], 'vendor_registration_' . $sec33_action, 'pending#' . (int)$_POST['vr_id'], '');
        $_GET['action'] = $sec33_action;
        $_GET['id'] = (string)(int)$_POST['vr_id'];
    }
    if (!$sec33_gate_ok && isset($_GET['action']) && isset($_GET['id'])) {
        $_SESSION["page_alert"] = "Error: that action now needs the secure confirmation form (PIN + authenticator code).";
        header("Location: VendorRegistrations.php");
        exit();
    }

    // Handle actions
    if(isset($_GET['action']) && isset($_GET['id'])) {
        $action = $_GET['action'];
        $pending_id = mysqli_real_escape_string($connection_server, $_GET['id']);
        if(!in_array($action,['approve','decline','mark_paid','verify_paystack','review_compliance'],true)){http_response_code(400);exit('Invalid action.');}
        // Serialize decisions and policy changes before reading the applicant or compliance requirements.
        foreach(['bc_vendor_registration_settings','bc_vreg_pending_'.(int)$pending_id] as $decision_lock){
            $acquired=bc_q_row('SELECT GET_LOCK(?,2) AS acquired',[$decision_lock]);
            if((int)($acquired['acquired']??0)!==1){http_response_code(409);exit('Registration review is busy. Refresh before retrying.');}
            register_shutdown_function(function()use($decision_lock){bc_q_row('SELECT RELEASE_LOCK(?) AS released',[$decision_lock]);});
        }


        // Mark as Paid for manual deposit
        if($action == 'mark_paid') {
            try{
                $manual_input = $_POST;
                if (isset($manual_input['deposit_amount']) && is_string($manual_input['deposit_amount'])) {
                    $clean_amt = preg_replace('/[^\d.]/', '', str_replace(',', '', trim($manual_input['deposit_amount'])));
                    if ($clean_amt !== '' && strpos($clean_amt, '.') !== false) {
                        $parts = explode('.', $clean_amt, 2);
                        $clean_amt = $parts[0] . '.' . substr($parts[1], 0, 2);
                    }
                    $manual_input['deposit_amount'] = $clean_amt;
                }
                if (isset($manual_input['deposit_reference']) && is_string($manual_input['deposit_reference'])) {
                    $manual_input['deposit_reference'] = trim($manual_input['deposit_reference']);
                }
                $GLOBALS['bc_vreg_verified_payment_actor']=['actor'=>(int)$get_logged_spadmin_details['id'],'pending'=>(int)$pending_id];
                bc_vreg_manual_receipt((int)$pending_id,$get_logged_spadmin_details,$manual_input);
                $_SESSION['page_alert']='Manual payment verified, matched to the server invoice, and audited. You can now approve this vendor.';
            }catch(Throwable $e){$_SESSION['page_alert']='Payment not confirmed: '.$e->getMessage();}
            header('Location: VendorRegistrations.php');exit;
        }

        // Verify Paystack payment directly from Super Admin queue
        if($action == 'verify_paystack') {
            try{
                $pv_row = bc_q_row('SELECT * FROM sas_pending_vendors WHERE id=? AND status=0 LIMIT 1', [(int)$pending_id]);
                if(!$pv_row || ($pv_row['payment_method'] ?? '') !== 'paystack' || empty($pv_row['paystack_reference'])) {
                    throw new RuntimeException('No Paystack reference found for this pending registration.');
                }
                $ref = (string)$pv_row['paystack_reference'];
                $gw_res = mysqli_query($connection_server, "SELECT secret_key FROM sas_super_admin_payment_gateways WHERE gateway_name='paystack' LIMIT 1");
                $gw = $gw_res ? mysqli_fetch_assoc($gw_res) : null;
                $secret_key = trim((string)($gw['secret_key'] ?? ''));
                if($secret_key === '') {
                    throw new RuntimeException('Paystack secret key is not configured.');
                }
                $curl = curl_init();
                curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
                curl_setopt($curl, CURLOPT_TIMEOUT, 30);
                curl_setopt_array($curl, [
                    CURLOPT_URL => "https://api.paystack.co/transaction/verify/" . rawurlencode($ref),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => [
                        "Authorization: Bearer " . $secret_key,
                        "Cache-Control: no-cache",
                    ],
                ]);
                $response = curl_exec($curl);
                $verify_http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
                $err = curl_error($curl);
                curl_close($curl);
                if ($err) {
                    throw new RuntimeException('Paystack connection error: ' . $err);
                }
                $decoded = json_decode((string)$response, true);
                if ($verify_http !== 200 || empty($decoded['status']) || ($decoded['data']['status'] ?? '') !== 'success') {
                    $gw_msg = (string)($decoded['data']['gateway_response'] ?? ($decoded['message'] ?? 'Transaction not successful on Paystack'));
                    throw new RuntimeException($gw_msg);
                }
                if (!bc_vreg_online_receipt($decoded['data'], $ref)) {
                    throw new RuntimeException('Paystack transaction did not match the server registration invoice.');
                }
                if (function_exists('bc_sec_audit')) {
                    bc_sec_audit(0, 'spadmin', (string)$get_logged_spadmin_details['id'], 'vendor_paystack_verify', 'pending#' . (int)$pending_id, 'ref=' . $ref);
                }
                $_SESSION['page_alert'] = 'Paystack payment verified and matched to the server invoice. You can now approve this vendor.';
            }catch(Throwable $e){$_SESSION['page_alert']='Payment not confirmed: '.$e->getMessage();}
            header('Location: VendorRegistrations.php');exit;
        }

        $result = mysqli_query($connection_server, "SELECT * FROM sas_pending_vendors WHERE id='$pending_id' AND status=0");
        if (!$result) {
            error_log("[VendorReg] Error fetching pending vendor: " . mysqli_error($connection_server));
            $_SESSION["page_alert"] = "An error occurred. Please try again.";
            header("Location: VendorRegistrations.php"); exit;
        }
        if(mysqli_num_rows($result) > 0) {
            $pending_vendor = mysqli_fetch_assoc($result);


            if($action === 'review_compliance'){
                try{
                    $policy=bc_vreg_policy();
                    if(empty($pending_vendor['email_verified_at']))throw new RuntimeException('Mailbox must be verified before compliance review. Legacy applications must be resubmitted.');
                    if(!is_string($_POST['review_snapshot']??null)||!hash_equals(bc_vreg_compliance_digest($pending_vendor,$policy),$_POST['review_snapshot']))throw new RuntimeException('Applicant details or policy changed. Refresh and review again.');
                    $proof=['digest'=>bc_vreg_compliance_digest($pending_vendor,$policy),'reviewer'=>(int)$get_logged_spadmin_details['id'],'at'=>gmdate('c')];
                    foreach(['kyc','kyb'] as $type){
                        $ref=$_POST[$type.'_case_reference']??'';
                        if(!is_string($ref)||strlen($ref)>190||(($policy[$type]||$ref!=='')&&!preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._:\/-]{7,189}\z/D',$ref)))throw new RuntimeException('Supply the completed verification case reference for each required check.');
                        $proof[$type]=$ref;
                    }
                    if($policy['kyb']&&(empty($pending_vendor['business_name'])||empty($pending_vendor['business_registration_no'])))throw new RuntimeException('Applicant business details are missing. Request a complete application.');
                    if(empty($_POST['compliance_confirmed']))throw new RuntimeException('Confirm you reviewed the required evidence.');
                    // Bind review to the exact identity snapshot; any identity edit invalidates it.
                    $encoded=json_encode($proof,JSON_THROW_ON_ERROR);
                    bc_security_ensure_schema();
                    $review_engine=bc_q_row("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sas_pending_vendors'");
                    if(strtolower($review_engine['ENGINE']??'')!=='innodb')throw new RuntimeException('Compliance review requires InnoDB storage.');
                    $connection_server->begin_transaction();
                    if(bc_q('UPDATE sas_pending_vendors SET compliance_review=? WHERE id=?',[$encoded,(int)$pending_id])!==true)throw new RuntimeException('Review could not be saved.');
                    if(!bc_sec_audit(0,'spadmin',(string)$get_logged_spadmin_details['id'],'vendor_compliance_review','pending#'.(int)$pending_id,'snapshot='.$proof['digest'].';kyc='.$proof['kyc'].';kyb='.$proof['kyb']))throw new RuntimeException('Review audit unavailable.');
                    $connection_server->commit();
                    $_SESSION['page_alert']='Compliance review recorded. Approval still requires verified payment and the current policy checks.';
                }catch(Throwable $e){$connection_server->rollback();$_SESSION['page_alert']='Review not confirmed. Refresh, check the evidence references and retry.';}
                header('Location: VendorRegistrations.php');exit;
            }
            if($action == 'approve') {
                if (function_exists('bc_mod_is_domain_blocked')) {
                    if (bc_mod_is_domain_blocked($connection_server, (string)($pending_vendor['email'] ?? ''), 0, 'vendor')
                        || bc_mod_is_domain_blocked($connection_server, (string)($pending_vendor['website_url'] ?? ''), 0, 'vendor')
                        || (!empty($pending_vendor['app_base_url']) && bc_mod_is_domain_blocked($connection_server, (string)$pending_vendor['app_base_url'], 0, 'vendor'))) {
                        $_SESSION['page_alert'] = 'Approval refused: applicant email or website domain is on the platform blocklist.';
                        header('Location: VendorRegistrations.php'); exit;
                    }
                }
                if (!empty($pending_vendor['reg_ip']) && function_exists('bc_mod_is_ip_pool_blocked')
                    && bc_mod_is_ip_pool_blocked($connection_server, (string)$pending_vendor['reg_ip'], 0, 'vendor')) {
                    $_SESSION['page_alert'] = 'Approval refused: applicant registration IP pool is on the platform blocklist.';
                    header('Location: VendorRegistrations.php'); exit;
                }
                try{$approval_error=bc_vreg_approval_error($pending_vendor,bc_vreg_policy());}
                catch(Throwable $e){$approval_error='Registration compliance policy unavailable. Approval refused.';}
                if($approval_error!==''){$_SESSION['page_alert']=$approval_error;header('Location: VendorRegistrations.php');exit;}

                if(strtolower(trim((string)($pending_vendor['payment_status'] ?? ''))) == 'paid') {
                    if (function_exists('bc_vreg_ensure_commerce_schema')) {
                        bc_vreg_ensure_commerce_schema();
                    }
                    // 1. Get package details
                    $package_id = (int)$pending_vendor['billing_package_id'];
                    $package_result = mysqli_query($connection_server, "SELECT * FROM sas_billing_packages WHERE id='$package_id'");
                    if (!$package_result) { error_log("[VendorReg] Error fetching package: " . mysqli_error($connection_server)); $_SESSION["page_alert"] = "An error occurred. Please try again."; header("Location: VendorRegistrations.php"); exit; }
                    $package = mysqli_fetch_assoc($package_result);
                    $trusted_invoice=bc_vreg_invoice($pending_vendor);
                    $duration_days = $trusted_invoice['duration_days'];

                    // 2. Insert into main vendors table
                    $email = (string)$pending_vendor['email'];
                    $password = (string)$pending_vendor['password'];
                    $firstname = (string)$pending_vendor['firstname'];
                    $lastname = (string)$pending_vendor['lastname'];
                    $phone_number = (string)$pending_vendor['phone_number'];
                    $website_url = (string)$pending_vendor['website_url'];
                    $home_address = (string)$pending_vendor['home_address'];
                    $min_with = is_numeric($pending_vendor['min_withdrawal_amount'] ?? null) ? (string)$pending_vendor['min_withdrawal_amount'] : '1000.00';
                    $max_with = is_numeric($pending_vendor['max_withdrawal_amount'] ?? null) ? (string)$pending_vendor['max_withdrawal_amount'] : '50000.00';
                    $payout_limit = (string)(int)($pending_vendor['daily_payout_limit'] ?? 10);

                    $app_base_url = (string)($pending_vendor['app_base_url'] ?? '');
                    $apk_ordered = (string)(int)($pending_vendor['order_apk'] ?? 0);
                    $ios_ordered = (string)(int)($pending_vendor['order_ios'] ?? 0);
                    $playstore_ordered = (string)(int)($pending_vendor['order_playstore'] ?? 0);
                    $sms_bridge_ordered = (string)(int)($pending_vendor['order_sms_bridge'] ?? 0);
                    $selected_addons = (string)($pending_vendor['selected_addons'] ?? '');

                    $dup_vendor = bc_q_row("SELECT id FROM sas_vendors WHERE email=? OR website_url=? LIMIT 1", [$email, $website_url]);
                    if ($dup_vendor) {
                        $_SESSION['page_alert'] = 'Error: A vendor account with this email or website domain already exists (Vendor #' . (int)$dup_vendor['id'] . ').';
                        header("Location: VendorRegistrations.php");
                        exit;
                    }
                    
                    // Generate unique access hash for the order portal
                    $access_hash = bin2hex(random_bytes(32));

                    $insert_sql = "INSERT INTO sas_vendors (email_verified_at,onboarding_compliance_review,kyc_status,email, access_hash, password, firstname, lastname, phone_number, website_url, home_address, balance, status, min_withdrawal_amount, max_withdrawal_amount, daily_payout_limit, app_base_url, apk_ordered, ios_ordered, playstore_ordered, sms_bridge_ordered, selected_addons)
                                   VALUES (NOW(),?,?,?, ?, ?, ?, ?, ?, ?, ?, '0.00', '1', ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $onboarding_proof=json_encode(['price_snapshot'=>json_decode($pending_vendor['price_snapshot']??'',true),'payment_evidence'=>json_decode($pending_vendor['payment_evidence']??'',true),'mailbox_verified_at'=>$pending_vendor['email_verified_at']??null,'review'=>json_decode($pending_vendor['compliance_review']??'',true),'business_name'=>$pending_vendor['business_name']??'','business_registration_no'=>$pending_vendor['business_registration_no']??'','pending_id'=>(int)$pending_id],JSON_THROW_ON_ERROR);
                    $onboarding_kyc=bc_vreg_policy()['kyc']?'2':'0';
                    $insert_stmt = mysqli_prepare($connection_server, $insert_sql);
                    if (!$insert_stmt) {
                        error_log("[VendorReg] Could not prepare vendor insert: " . mysqli_error($connection_server));
                        $_SESSION["page_alert"] = "An error occurred. Please try again.";
                        header("Location: VendorRegistrations.php");
                        exit;
                    }
                    mysqli_stmt_bind_param(
                        $insert_stmt,
                        "sssssssssssssssssss",
                        $onboarding_proof,$onboarding_kyc,$email, $access_hash, $password, $firstname, $lastname, $phone_number, $website_url, $home_address,
                        $min_with, $max_with, $payout_limit, $app_base_url, $apk_ordered, $ios_ordered, $playstore_ordered,
                        $sms_bridge_ordered, $selected_addons
                    );

                        if(mysqli_stmt_execute($insert_stmt)) {
                        mysqli_stmt_close($insert_stmt);
                        $new_vendor_id = mysqli_insert_id($connection_server);
                        if (!empty($pending_vendor['reg_ip']) && function_exists('bc_mod_record_account_ip')) {
                            bc_mod_record_account_ip($connection_server, 'sas_vendors', (int)$new_vendor_id, (string)$pending_vendor['reg_ip'], true);
                        }
                        $domain_registration_warning = '';
                        $addon_domain_warning = '';

                        // Vendor registration uses WHMP exclusively. A failed or unconfigured
                        // provider registration is reported for follow-up; no alternate registrar is called.
                        if ((float)$pending_vendor['domain_registration_fee'] > 0 && !empty($pending_vendor['app_base_url'])) {
                            if (whmp_is_configured()) {
                                $whmp_result = whmp_register_domain($pending_vendor['app_base_url']);
                                if (($whmp_result['status'] ?? '') === 'success') {
                                    error_log('[WHMP] Domain registered on approval: ' . $pending_vendor['app_base_url']);
                                } else {
                                    $domain_registration_warning = 'WHMP could not register ' . $pending_vendor['app_base_url'] . ': ' . ($whmp_result['message'] ?? 'Unknown error');
                                    error_log('[WHMP] ' . $domain_registration_warning);
                                }
                            } else {
                                $domain_registration_warning = 'WHMP is not configured, so ' . $pending_vendor['app_base_url'] . ' was not registered.';
                                error_log('[WHMP] ' . $domain_registration_warning);
                            }
                        }

                        // 3. Set subscription dates
                        $start_date = date("Y-m-d");
                        $expiry_date = date('Y-m-d', strtotime("+$duration_days days"));

                        // 4. Update vendor with subscription info
                        $update_sql = "UPDATE sas_vendors SET start_date='$start_date', expiry_date='$expiry_date', current_billing_id='$package_id' WHERE id='$new_vendor_id'";
                        if (!mysqli_query($connection_server, $update_sql)) { error_log("[VendorReg] Error updating subscription: " . mysqli_error($connection_server)); $_SESSION["page_alert"] = "An error occurred. Please try again."; header("Location: VendorRegistrations.php"); exit; }

                        // 5. Log this initial subscription to the history table
                        $price = bc_vreg_decimal($trusted_invoice['total']);
                        $purchase_date = date('Y-m-d H:i:s');
                        $log_sql = "INSERT INTO sas_vendor_subscriptions (vendor_id, package_id, purchase_date, expiry_date, amount_paid) VALUES ('$new_vendor_id', '$package_id', '$purchase_date', '$expiry_date', '$price')";
                        if (!mysqli_query($connection_server, $log_sql)) { error_log("[VendorReg] Error logging subscription: " . mysqli_error($connection_server)); }

                        // 6. Archive the application; retain invoice, identity and payment evidence.
                        if (!mysqli_query($connection_server, "UPDATE sas_pending_vendors SET status=1 WHERE id='$pending_id' AND status=0")) { error_log("[VendorReg] Error deleting pending vendor: " . mysqli_error($connection_server)); }

                        // 6b. Add the platform's actual host (app_base_url), falling back to the
                        // legacy website_url only for older pending-vendor records.
                        include_once(__DIR__ . "/../func/cpanel-func.php");
                        $addon_domain = !empty($app_base_url) ? $app_base_url : $website_url;
                        $cpanel_add_result = cpanel_add_addon_domain($addon_domain);
                        if (empty($cpanel_add_result['success'])) {
                            $addon_domain_warning = 'cPanel could not add ' . $addon_domain . ': ' . ($cpanel_add_result['message'] ?? 'unknown cPanel error');
                            error_log('[VendorReg] ' . $addon_domain_warning);
                        }

                        // Fetch domain settings to include in the welcome email
                        $nameservers = '';
                        $ip_address = '';
                        $registrar_url = '';
                        $sql_fetch_settings = "SELECT * FROM sas_super_admin_options WHERE option_name IN ('domain_nameservers', 'domain_ip_address', 'domain_registrar_url')";
                        $settings_result = mysqli_query($connection_server, $sql_fetch_settings);
                        while($row = mysqli_fetch_assoc($settings_result)) {
                            if($row['option_name'] == 'domain_nameservers') {
                                $nameservers = nl2br(htmlspecialchars($row['option_value']));
                            }
                            if($row['option_name'] == 'domain_ip_address') {
                                $ip_address = htmlspecialchars($row['option_value']);
                            }
                            if($row['option_name'] == 'domain_registrar_url') {
                                $registrar_url = htmlspecialchars($row['option_value']);
                            }
                        }

                        // Portal Link
                        $portal_link = bc_temporary_vendor_portal_url($access_hash);

                        // Send welcome email
                        $template_includes_portal_link = strpos(getSuperAdminEmailTemplate('vendor-welcome-activated', 'body'), '{portal_link}') !== false;
                        $email_placeholders = array(
                            "{firstname}" => $firstname,
                            "{lastname}" => $lastname,
                            "{expiry_date}" => date('F j, Y', strtotime($expiry_date)),
                            "{domain_nameservers}" => $nameservers,
                            "{domain_ip_address}" => $ip_address,
                            "{domain_registrar_url}" => $registrar_url,
                            "{portal_link}" => $portal_link !== ''
                                ? '<a href="' . htmlspecialchars($portal_link, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($portal_link, ENT_QUOTES, 'UTF-8') . '</a>'
                                : 'Temporary vendor access is not configured yet. Please contact the super admin for assistance.'
                        );
                        $email_subject = getSuperAdminEmailTemplate('vendor-welcome-activated', 'subject');
                        $email_body = getSuperAdminEmailTemplate('vendor-welcome-activated', 'body');
                        foreach($email_placeholders as $key => $val) {
                            $email_subject = str_replace($key, $val, $email_subject);
                            $email_body = str_replace($key, $val, $email_body);
                        }

                        // Append instructions for the temporary URL
                        $expiry_days = max(1, min(30, (int)getSuperAdminOption('tmp_url_expiry_days', '3')));
                        $tmp_instructions = $portal_link !== '' ? "
                        <br><br>
                        <strong>Temporary Dashboard Access:</strong><br>
                        While your domain name (<strong>{$website_url}</strong>) is propagating, you can access your temporary admin dashboard through your Portal Link above. This temporary access will be valid for <strong>{$expiry_days} days</strong>.
                        " : "
                        <br><br><strong>Temporary Dashboard Access:</strong><br>
                        Temporary vendor access has not been configured yet. Please contact the super admin for help.
                        ";
                        if ($portal_link !== '' && !$template_includes_portal_link && strpos($email_body, 'Portal Link') === false) {
                           // if {portal_link} was missing from the template, ensure they get it
                           $email_body .= "<br><br><strong>Portal Link:</strong> <a href=\"{$portal_link}\">{$portal_link}</a>";
                        }
                        $email_body .= $tmp_instructions;
                        $domain_setup_warnings = array_filter([$domain_registration_warning, $addon_domain_warning]);
                        if (!empty($domain_setup_warnings)) {
                            $email_body .= '<br><br><strong>Domain setup needs attention:</strong> ' . htmlspecialchars(implode(' ', $domain_setup_warnings), ENT_QUOTES, 'UTF-8') . ' Please resolve this before relying on the requested custom domain.';
                        }

                        sendVendorEmail($email, $email_subject, $email_body);

                        if (!empty($domain_setup_warnings)) {
                            $_SESSION['page_alert'] = "Vendor account activated, but domain setup needs attention: " . implode(' ', $domain_setup_warnings);
                        } elseif ((float)$pending_vendor['domain_registration_fee'] > 0 && !empty($pending_vendor['app_base_url'])) {
                            $_SESSION['page_alert'] = "Vendor approved and account activated. WHMP registration and cPanel addon-domain setup completed successfully.";
                        } else {
                            $_SESSION['page_alert'] = "Vendor approved and account activated. cPanel addon-domain setup completed successfully.";
                        }
                    } else {
                        $_SESSION['page_alert'] = "Error approving vendor: " . mysqli_error($connection_server);
                    }
                } else {
                    $_SESSION['page_alert'] = "Cannot approve vendor. Payment has not been confirmed.";
                }

            } elseif($action == 'decline') {
                $email = $pending_vendor['email'];
                $firstname = $pending_vendor['firstname'];
                $lastname = $pending_vendor['lastname'];

                if (!mysqli_query($connection_server, "UPDATE sas_pending_vendors SET status=2 WHERE id='$pending_id' AND status=0")) { error_log("[VendorReg] Error declining vendor: " . mysqli_error($connection_server)); $_SESSION["page_alert"] = "An error occurred. Please try again."; header("Location: VendorRegistrations.php"); exit; }

                // Send rejection email
                $email_placeholders = array(
                    "{firstname}" => $firstname,
                    "{lastname}" => $lastname
                );
                $email_subject = getSuperAdminEmailTemplate('vendor-rejection', 'subject');
                $email_body = getSuperAdminEmailTemplate('vendor-rejection', 'body');
                foreach($email_placeholders as $key => $val) {
                    $email_subject = str_replace($key, $val, $email_subject);
                    $email_body = str_replace($key, $val, $email_body);
                }
                sendVendorEmail($email, $email_subject, $email_body);

                $_SESSION['page_alert'] = "Vendor registration declined and archived; evidence retained.";
            }
        } else {
            $_SESSION['page_alert'] = "Invalid registration ID.";
        }
        header("Location: VendorRegistrations.php");
        exit();
    }
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Pending Vendor Registrations", array("area" => "spadmin"));
?>
<?php bc_adm_sidebar(array("area" => "spadmin")); ?>
<?php bc_adm_topbar(array("area" => "spadmin", "title" => "Pending Registrations", "crumb" => "Home / Pending Registrations")); ?>

    <section class="section dashboard">
        <div class="row g-4">
            <div class="col-12">
                <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
                    <div class="card-header bg-white py-4 border-0">
                        <?php
                            $active_vr_tab = (($_GET['tab'] ?? '') === 'blocked') ? 'blocked' : 'pending';
                            $vr_policy = null;
                            try { $vr_policy = bc_vreg_policy(); } catch (Throwable $e) { $vr_policy = ['blocked' => '']; }
                            $blocked_domains_list = preg_split('/[\s,;]+/', strtolower('uploading.com mail.tm mailinator.com guerrillamail.com 10minutemail.com temp-mail.org yopmail.com ' . ($vr_policy['blocked'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);

                            $sql = "SELECT pv.*, bp.name as package_name
                                    FROM sas_pending_vendors pv
                                    LEFT JOIN sas_billing_packages bp ON pv.billing_package_id = bp.id
                                    WHERE pv.status IN (0, 2)
                                    ORDER BY pv.reg_date DESC";
                            $result = mysqli_query($connection_server, $sql);
                            if (!$result) { error_log("[VendorReg] Error fetching registrations: " . mysqli_error($connection_server)); }

                            $pending_rows = [];
                            $blocked_rows = [];
                            if ($result && mysqli_num_rows($result) > 0) {
                                while ($r = mysqli_fetch_assoc($result)) {
                                    $block_reason = '';
                                    if ((int)($r['status'] ?? 0) === 2) {
                                        $block_reason = 'Declined / Archived';
                                    } else {
                                        $invoice_ok = true;
                                        try { bc_vreg_invoice($r); } catch (Throwable $e) { $invoice_ok = false; }

                                        $email_domain = '';
                                        $email_str = strtolower(trim((string)($r['email'] ?? '')));
                                        if (strpos($email_str, '@') !== false) {
                                            $email_domain = substr(strrchr($email_str, '@'), 1);
                                        }
                                        $domain_blocked = false;
                                        if ($email_domain !== '') {
                                            foreach ($blocked_domains_list as $bad_dom) {
                                                if ($email_domain === $bad_dom || substr($email_domain, -strlen('.' . $bad_dom)) === '.' . $bad_dom) {
                                                    $domain_blocked = true;
                                                    break;
                                                }
                                            }
                                        }

                                        if (!$invoice_ok) {
                                            $block_reason = 'Untrusted / Legacy Invoice';
                                        } elseif (empty($r['email_verified_at'])) {
                                            $block_reason = 'Unverified Email';
                                        } elseif ($domain_blocked) {
                                            $block_reason = 'Blocked Email Domain';
                                        }
                                    }

                                    if ($block_reason !== '') {
                                        $r['_block_reason'] = $block_reason;
                                        $blocked_rows[] = $r;
                                    } else {
                                        $pending_rows[] = $r;
                                    }
                                }
                            }
                        ?>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                            <div>
                                <h5 class="fw-bold mb-0 text-primary">Vendor Registrations</h5>
                                <p class="text-muted small mb-0">Review and authorize new vendor registration requests</p>
                                <a href="VendorRegistrationSettings.php" class="small">Vendor registration ON/OFF &amp; security</a>
                            </div>
                            <ul class="nav nav-pills gap-2" id="vrTabs" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <a href="VendorRegistrations.php?tab=pending" data-vr-tab="pending" class="nav-link rounded-pill fw-semibold <?php echo $active_vr_tab === 'pending' ? 'active' : ''; ?>">
                                        Pending Vendor Approval <span class="badge <?php echo $active_vr_tab === 'pending' ? 'bg-white text-primary' : 'bg-primary text-white'; ?> ms-1"><?php echo count($pending_rows); ?></span>
                                    </a>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <a href="VendorRegistrations.php?tab=blocked" data-vr-tab="blocked" class="nav-link rounded-pill fw-semibold <?php echo $active_vr_tab === 'blocked' ? 'active bg-danger text-white' : 'text-danger border border-danger-subtle'; ?>">
                                        Blocked Vendor Registrations <span class="badge <?php echo $active_vr_tab === 'blocked' ? 'bg-white text-danger' : 'bg-danger text-white'; ?> ms-1"><?php echo count($blocked_rows); ?></span>
                                    </a>
                                </li>
                            </ul>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <?php if(isset($_SESSION['page_alert'])):
                            $__pa = (string)$_SESSION['page_alert'];
                            unset($_SESSION['page_alert']);
                            $__pa_low = strtolower($__pa);
                            $__pa_cls = 'alert-info';
                            $__pa_icon = 'bi-info-circle';
                            if (strpos($__pa_low, 'error:') === 0 || strpos($__pa_low, 'payment not confirmed:') === 0 || strpos($__pa_low, 'approval refused:') === 0 || strpos($__pa_low, 'cannot approve') === 0 || strpos($__pa_low, 'review not confirmed') === 0) {
                                $__pa_cls = 'alert-danger';
                                $__pa_icon = 'bi-exclamation-triangle-fill';
                            } elseif (strpos($__pa_low, 'verified') !== false || strpos($__pa_low, 'approved') !== false || strpos($__pa_low, 'sent') !== false || strpos($__pa_low, 'recorded') !== false) {
                                $__pa_cls = 'alert-success';
                                $__pa_icon = 'bi-check-circle-fill';
                            }
                        ?>
                            <div class="px-4 pt-3">
                                <div class="alert <?php echo $__pa_cls; ?> alert-dismissible fade show rounded-3 border-0 shadow-sm" role="alert">
                                    <i class="bi <?php echo $__pa_icon; ?> me-2"></i><?php echo htmlspecialchars($__pa, ENT_QUOTES, 'UTF-8'); ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php
                            $vr_render_table = function ($rows, $is_blocked_tab) use ($connection_server, $vr_policy) {
                        ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="bg-light">
                                    <tr class="small text-uppercase text-muted">
                                        <th class="ps-4">#</th>
                                        <th>Vendor Identity</th>
                                        <th>Subscription</th>
                                        <th>Order Summary</th>
                                        <th>Payment Verification</th>
                                        <?php if ($is_blocked_tab): ?><th>Block Status</th><?php endif; ?>
                                        <th>Date</th>
                                        <th class="text-end pe-4">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                        $count = 1;
                                        if(count($rows) > 0):
                                            foreach($rows as $row):
                                    ?>
                                    <tr>
                                        <td class="ps-4 text-muted"><?php echo $count++; ?></td>
                                        <td>
                                            <div class="fw-bold text-dark"><?php echo htmlspecialchars($row['firstname'] . ' ' . $row['lastname']); ?></div>
                                            <div class="small text-primary"><i class="bi bi-link-45deg"></i> <?php echo htmlspecialchars($row['website_url']); ?></div>
                                            <div class="small text-muted mt-1"><?php echo htmlspecialchars($row['email']); ?> | <?php echo htmlspecialchars($row['phone_number']); ?></div>
                                        </td>
                                        <td>
                                            <span class="badge bg-primary bg-opacity-10 text-dark-primary rounded-pill px-3"><?php echo htmlspecialchars((string)$row['package_name']); ?></span>
                                        </td>
                                        <td>
                                            <div class="small">
                                                <ul class="list-unstyled mb-0">
                                                    <li><i class="bi bi-check2-circle text-success me-1"></i> <?php echo htmlspecialchars((string)$row['package_name']); ?></li>
                                                    <?php 
                                                        if($row['order_apk']): ?><li><i class="bi bi-plus-circle text-primary me-1"></i> Android APK</li><?php endif; 
                                                        if($row['order_ios']): ?><li><i class="bi bi-plus-circle text-primary me-1"></i> iOS App</li><?php endif; 
                                                        if($row['order_playstore']): ?><li><i class="bi bi-plus-circle text-primary me-1"></i> Playstore Listing</li><?php endif; 
                                                        if($row['order_sms_bridge']): ?><li><i class="bi bi-plus-circle text-primary me-1"></i> PrintHub APP</li><?php endif;
                                                        
                                                        if(!empty($row['selected_addons'])) {
                                                            $addon_ids = explode(',', $row['selected_addons']);
                                                            $addon_ids_clean = array_map('intval', $addon_ids);
                                                            $addon_ids_str = implode(',', $addon_ids_clean);
                                                            $addons_res = mysqli_query($connection_server, "SELECT name FROM sas_billing_addons WHERE id IN ($addon_ids_str)");
                                                            if($addons_res) {
                                                                while($addon_row = mysqli_fetch_assoc($addons_res)) {
                                                                    echo "<li><i class='bi bi-plus-circle text-primary me-1'></i>".htmlspecialchars($addon_row['name'])."</li>";
                                                                }
                                                            }
                                                        }

                                                        if($row['domain_registration_fee'] > 0): ?><li><i class="bi bi-plus-circle text-primary me-1"></i> Domain (₦<?php echo number_format($row['domain_registration_fee'], 0); ?>)</li><?php endif; 
                                                    ?>
                                                </ul>
                                                <div class="mt-2 pt-2 border-top">
                                                    <strong class="text-primary">Total: ₦<?php echo number_format($row['total_amount'], 2); ?></strong><?php try{bc_vreg_invoice($row);}catch(Throwable $e){echo '<div class="text-danger small fw-bold">Untrusted / legacy invoice — approval blocked. Preserve evidence for review.</div>';} ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <?php
                                                $vr_pay_status = strtolower(trim((string)($row['payment_status'] ?? '')));
                                                $vr_receipt_ok = ($vr_pay_status === 'paid') && function_exists('bc_vreg_receipt_matches') && bc_vreg_receipt_matches($row);
                                                $vr_approval_err = '';
                                                try { $vr_approval_err = bc_vreg_approval_error($row, $vr_policy); }
                                                catch (Throwable $e) { $vr_approval_err = 'Approval check unavailable.'; }
                                                $vr_expected_amt = '';
                                                try {
                                                    $vr_q = bc_vreg_invoice($row);
                                                    $vr_expected_amt = bc_vreg_decimal($vr_q['total']);
                                                } catch (Throwable $e) {
                                                    $vr_expected_amt = number_format((float)($row['total_amount'] ?? 0), 2, '.', '');
                                                }
                                            ?>
                                            <div class="small"><strong>Method:</strong> <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', (string)$row['payment_method'])), ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="mt-1">
                                                <?php if($vr_pay_status === 'paid' && $vr_receipt_ok): ?>
                                                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-2">Verified Paid</span>
                                                <?php elseif($vr_pay_status === 'paid'): ?>
                                                    <span class="badge bg-warning bg-opacity-10 text-warning rounded-pill px-2">Paid — Receipt Unverified</span>
                                                <?php else: ?>
                                                    <span class="badge bg-warning bg-opacity-10 text-warning rounded-pill px-2">Pending Confirmation</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if(!empty($row['paystack_reference'])): ?>
                                                <div class="small text-muted mt-1"><i class="bi bi-hash"></i> <?php echo htmlspecialchars($row['paystack_reference']); ?></div>
                                            <?php endif; ?>
                                            <?php if(!empty($row['payment_proof_path'])): ?>
                                                <div class="mt-1"><a href="/<?php echo htmlspecialchars($row['payment_proof_path']); ?>" target="_blank" class="btn btn-link btn-sm p-0 fw-bold"><i class="bi bi-image me-1"></i>View Proof</a></div>
                                            <?php endif; ?>
                                        </td>
                                        <?php if ($is_blocked_tab): ?>
                                        <td>
                                            <span class="badge bg-danger bg-opacity-10 text-danger rounded-pill px-2"><?php echo htmlspecialchars((string)($row['_block_reason'] ?? 'Blocked'), ENT_QUOTES, 'UTF-8'); ?></span>
                                        </td>
                                        <?php endif; ?>
                                        <td class="small text-muted"><?php echo date('M d, Y', strtotime($row['reg_date'])); ?></td>
                                        <td class="text-end pe-4">
                                            <div class="d-flex flex-column gap-1 align-items-end">
                                                <span class="small"><?php echo empty($row['email_verified_at'])?'Email: NOT VERIFIED':'Email ownership verified'; ?></span>
                                                <span class="small"><?php echo htmlspecialchars(($row['business_name']??'').' / '.($row['business_registration_no']??''),ENT_QUOTES,'UTF-8'); ?></span>
                                                <?php if ((int)($row['status'] ?? 0) === 0): ?>
                                                <details class="text-start"><summary>KYC / KYB review</summary><form method="post" class="border p-3">
                                                <?php echo bc_csrf_field(); ?><input type="hidden" name="vr_action" value="review_compliance"><input type="hidden" name="vr_id" value="<?php echo (int)$row['id']; ?>">
                                                <input type="hidden" name="review_snapshot" value="<?php try{echo bc_vreg_compliance_digest($row,bc_vreg_policy());}catch(Throwable $e){echo 'unavailable';} ?>">
                                                <p>Complete the platform-required checks using the approved secure verification process first. Record case references only, not raw ID numbers or documents. A payment receipt is not compliance evidence.</p>
                                                <label>KYC verification case reference<input class="form-control" name="kyc_case_reference" maxlength="190"></label><label>KYB verification case reference<input class="form-control" name="kyb_case_reference" maxlength="190"></label>
                                                <label><input type="checkbox" name="compliance_confirmed" value="1" required> I reviewed the applicant identity and all currently required evidence and approved the required checks.</label>
                                                <label>Security PIN<input name="sec_pin" type="password" class="form-control" required autocomplete="off"></label><label>Authenticator / email code<input name="sec_factor" class="form-control" inputmode="numeric" pattern="[0-9]{6}"></label><button name="sec33_send_code" value="1" class="btn btn-link" type="button" formnovalidate>Email me a code</button>
                                                <button class="btn btn-outline-primary" type="submit">Record completed compliance review</button></form></details>

                                                <?php if($row['payment_method'] === 'bank_deposit' && $vr_pay_status !== 'paid' && !$is_blocked_tab): ?>
                                                    <button type="button" class="btn btn-info btn-sm rounded-pill px-3 fw-bold shadow-sm" onclick="sec33VrAction('mark_paid', <?php echo (int)$row['id']; ?>, 'Verify manual payment', 'Confirm cleared bank transfer matching the server invoice (₦<?php echo htmlspecialchars($vr_expected_amt, ENT_QUOTES, 'UTF-8'); ?>). Requires PIN + authenticator/email code.', 'Verify Payment', '<?php echo htmlspecialchars($vr_expected_amt, ENT_QUOTES, 'UTF-8'); ?>')">Verify Payment</button>
                                                    <?php if (($vr_policy['payment_mode'] ?? 'online') !== 'both'): ?>
                                                        <div class="small text-danger" style="max-width:240px;">Manual deposits are disabled in <a href="VendorRegistrationSettings.php">Registration Security</a> (Online only).</div>
                                                    <?php endif; ?>
                                                <?php elseif($row['payment_method'] === 'paystack' && ($vr_pay_status !== 'paid' || !$vr_receipt_ok) && !empty($row['paystack_reference']) && !$is_blocked_tab): ?>
                                                    <button type="button" class="btn btn-info btn-sm rounded-pill px-3 fw-bold shadow-sm" onclick="sec33VrAction('verify_paystack', <?php echo (int)$row['id']; ?>, 'Verify Paystack payment', 'Re-query Paystack for reference <?php echo htmlspecialchars((string)$row['paystack_reference'], ENT_QUOTES, 'UTF-8'); ?> and bind the verified receipt.', 'Verify Paystack')">Verify Paystack</button>
                                                <?php endif; ?>
                                                
                                                <div class="btn-group btn-group-sm mt-1">
                                                    <button type="button" class="btn btn-outline-primary rounded-start-pill px-3 send-invoice" data-id="<?php echo $row['id']; ?>" title="Send Invoice Email">
                                                        <i class="bi bi-envelope-paper"></i> Invoice
                                                    </button>
                                                    <a href="EditVendorOrder.php?id=<?php echo $row['id']; ?>" class="btn btn-outline-secondary rounded-end-pill px-3" title="Edit Order Details">
                                                        <i class="bi bi-pencil-square"></i> Edit
                                                    </a>
                                                </div>

                                                <?php if ($vr_pay_status === 'paid' && $vr_approval_err !== '' && !$is_blocked_tab): ?>
                                                    <div class="small text-danger mt-1" style="max-width:240px;"><i class="bi bi-exclamation-circle me-1"></i><?php echo htmlspecialchars($vr_approval_err, ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php endif; ?>

                                                <div class="btn-group btn-group-sm mt-1">
                                                    <button type="button" class="btn btn-primary rounded-start-pill px-3 fw-bold" <?php if($vr_pay_status !== 'paid' || $vr_approval_err !== '') echo 'disabled aria-disabled="true"'; ?> onclick="sec33VrAction('approve', <?php echo (int)$row['id']; ?>, 'Approve new vendor?', 'Approve and activate this vendor account? This needs your PIN + authenticator code and is audited.', 'Approve Vendor')">Approve</button>
                                                    <button type="button" class="btn btn-outline-danger rounded-end-pill px-3" onclick="sec33VrAction('decline', <?php echo (int)$row['id']; ?>, 'Decline registration?', 'Decline and archive this registration? This needs your Security PIN and is audited.', 'Decline')">Decline</button>
                                                </div>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-3 mt-1">Archived Evidence</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; else: ?>
                                    <tr><td colspan="<?php echo $is_blocked_tab ? '8' : '7'; ?>" class="text-center py-5 text-muted"><?php echo $is_blocked_tab ? 'No blocked or declined registrations at the moment' : 'No pending registrations at the moment'; ?></td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php }; ?>

                        <div id="vrPanePending" class="vr-tab-pane<?php echo $active_vr_tab === 'pending' ? '' : ' d-none'; ?>">
                            <?php $vr_render_table($pending_rows, false); ?>
                        </div>
                        <div id="vrPaneBlocked" class="vr-tab-pane<?php echo $active_vr_tab === 'blocked' ? '' : ' d-none'; ?>">
                            <?php $vr_render_table($blocked_rows, true); ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <script>
        document.querySelectorAll('[data-vr-tab]').forEach(function (tabLink) {
            tabLink.addEventListener('click', function (e) {
                e.preventDefault();
                var target = this.getAttribute('data-vr-tab');
                var pendingPane = document.getElementById('vrPanePending');
                var blockedPane = document.getElementById('vrPaneBlocked');
                if (pendingPane) pendingPane.classList.toggle('d-none', target !== 'pending');
                if (blockedPane) blockedPane.classList.toggle('d-none', target !== 'blocked');
                document.querySelectorAll('[data-vr-tab]').forEach(function (el) {
                    var isPendingLink = el.getAttribute('data-vr-tab') === 'pending';
                    var active = el.getAttribute('data-vr-tab') === target;
                    if (isPendingLink) {
                        el.classList.toggle('active', active);
                    } else {
                        el.classList.toggle('active', active);
                        el.classList.toggle('bg-danger', active);
                        el.classList.toggle('text-white', active);
                        el.classList.toggle('text-danger', !active);
                    }
                });
                if (window.history && window.history.replaceState) {
                    window.history.replaceState(null, '', 'VendorRegistrations.php?tab=' + encodeURIComponent(target));
                }
            });
        });
    </script>

    

    <script>
        document.querySelectorAll('.send-invoice').forEach(button => {
            button.addEventListener('click', function() {
                const id = this.getAttribute('data-id');
                const btn = this;
                const originalText = btn.innerHTML;
                
                if(!confirm('Send professional invoice to this vendor?')) return;

                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Sending...';

                fetch('ajax-send-invoice.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'id=' + id + '&_csrf_token=<?php echo bc_generate_csrf_token(); ?>'
                })
                .then(response => response.json())
                .then(data => {
                    if(data.status === 'success') {
                        alert('Invoice successfully sent to vendor.');
                    } else {
                        alert('Error: ' + data.message);
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('A system error occurred while sending the invoice.');
                })
                .finally(() => {
                    btn.disabled = false;
                    btn.innerHTML = originalText;
                });
            });
        });
    </script>



    <!-- §33: step-up confirmation for vendor registration actions -->
    <div class="modal fade" id="sec33VrModal" tabindex="-1" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content rounded-4 border-0">
          <div class="modal-header border-0"><h5 class="modal-title fw-bold" id="sec33VrTitle">Confirm action</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
          <div class="modal-body">
            <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
            <input type="hidden" name="vr_action" id="sec33VrAction" value="">
            <input type="hidden" name="vr_id" id="sec33VrId" value="">
            <p class="text-muted small" id="sec33VrText"></p>
            <div id="manual-deposit-fields" hidden class="border rounded-3 p-3 bg-light mb-3">
              <div class="small fw-bold text-primary mb-2" id="sec33ExpectedAmtBanner"></div>
              <div class="mb-2">
                <label class="form-label small fw-bold text-muted mb-1">AMOUNT ACTUALLY RECEIVED (NGN)</label>
                <input class="form-control rounded-3" name="deposit_amount" inputmode="decimal" placeholder="Exact NGN amount (e.g. 50000.00)">
              </div>
              <div class="mb-2">
                <label class="form-label small fw-bold text-muted mb-1">UNIQUE BANK STATEMENT REFERENCE</label>
                <input class="form-control rounded-3" name="deposit_reference" maxlength="100" minlength="6" placeholder="e.g. NIP/20261118/001 or bank session ID">
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="deposit_confirmed" value="1" id="sec33DepositConfirmed">
                <label class="form-check-label small" for="sec33DepositConfirmed">I verified cleared funds on the platform bank statement, not only the applicant's screenshot.</label>
              </div>
            </div>
            <div class="mb-3"><label class="form-label small fw-bold text-muted">SECURITY PIN</label><input type="password" name="sec_pin" class="form-control rounded-3" required autocomplete="off"></div>
            <div class="mb-1"><label class="form-label small fw-bold text-muted">AUTHENTICATOR / EMAIL CODE <span class="fw-normal">(approve &amp; verify-payment)</span></label><input name="sec_factor" class="form-control rounded-3" placeholder="6-digit code"></div>
            <button type="button" name="sec33_send_code" class="btn btn-link btn-sm p-0" formnovalidate>Email me a code instead</button>
          </div>
          <div class="modal-footer border-0"><button type="button" class="btn btn-outline-secondary rounded-pill" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold" id="sec33VrBtn">Confirm</button></div>
        </form>
      </div>
    </div>
    <script>
    function sec33VrAction(action, id, title, text, btn, expectedAmt) {
        var modal = document.getElementById('sec33VrModal');
        var depositBox = document.getElementById('manual-deposit-fields');
        var isManual = (action === 'mark_paid');
        depositBox.hidden = !isManual;
        var amtBanner = document.getElementById('sec33ExpectedAmtBanner');
        if (amtBanner) {
            amtBanner.textContent = (isManual && expectedAmt) ? ('Expected Server Invoice: ₦' + expectedAmt) : '';
        }
        var amtInput = depositBox.querySelector('input[name="deposit_amount"]');
        var refInput = depositBox.querySelector('input[name="deposit_reference"]');
        var chkInput = depositBox.querySelector('input[name="deposit_confirmed"]');
        [amtInput, refInput, chkInput].forEach(function (el) {
            if (!el) return;
            el.disabled = !isManual;
            el.required = isManual;
        });
        if (amtInput) amtInput.value = (isManual && expectedAmt) ? expectedAmt : '';
        if (refInput) refInput.value = '';
        if (chkInput) chkInput.checked = false;

        document.getElementById('sec33VrAction').value = action;
        document.getElementById('sec33VrId').value = id;
        document.getElementById('sec33VrTitle').textContent = title;
        document.getElementById('sec33VrText').textContent = text;
        document.getElementById('sec33VrBtn').textContent = btn;
        if (modal) {
            var pinEl = modal.querySelector('input[name="sec_pin"]');
            var factorEl = modal.querySelector('input[name="sec_factor"]');
            var sendBtn = modal.querySelector('button[name="sec33_send_code"]');
            var statusEl = modal.querySelector('[data-bc-inline-otp-status="1"]');
            if (pinEl) pinEl.value = '';
            if (factorEl) factorEl.value = '';
            if (sendBtn) sendBtn.textContent = 'Email me a code instead';
            if (statusEl) { statusEl.textContent = ''; statusEl.className = ''; }
        }
        new bootstrap.Modal(modal).show();
    }
    </script>

<script src="../asset/bc-admin-inline-otp.js?v=<?php echo substr(hash_file('sha256', __DIR__ . '/../asset/bc-admin-inline-otp.js'), 0, 12); ?>" defer></script>
<?php bc_adm_foot(array("area" => "spadmin")); ?>
