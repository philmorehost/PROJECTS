<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-admin-config.php");
	// §28: commercialised fintech API access. NON-SAAS includes all three APIs;
	// SAAS vendors buy each one here, charged to the vendor wallet. Prices are set
	// by the super admin in bc-spadmin → Payment Gateway (default ₦50,000).
	include_once(__DIR__ . "/../func/bc-fintech-api-access.php");
    require_once __DIR__.'/../func/bc-paid-security.php';
    require_once __DIR__.'/../func/bc-gateway-api-settings.php';
    require_once __DIR__.'/../func/bc-payment-gateway-settlement.php';
    bc_pg_ensure_tables($connection_server);
    $paid_contexts=['paid_gateway_klasha'];
    foreach(array_keys(bc_fintech_api_providers()) as $slug)$paid_contexts[]='paid_module_'.$slug;
    bc_paid_otp_dispatch($get_logged_admin_details,'admin',$paid_contexts);
    if(isset($_POST['buy-fintech-api']) || isset($_POST['save-paid-gateway'])){
        bc_validate_csrf();
        $buy=isset($_POST['buy-fintech-api']);
        $slug=$buy?$_POST['buy-fintech-api']:$_POST['save-paid-gateway'];
        $context=is_string($slug)?($buy?'paid_module_':'paid_gateway_').$slug:'';
        $error=in_array($context,$paid_contexts,true)?bc_paid_verify($get_logged_admin_details,'admin',$context,$_POST):'Invalid gateway.';
        $result=$error;
        if($error==='')$result=$buy?bc_paid_module_purchase($connection_server,(int)$get_logged_admin_details['id'],$slug,$_POST['paid_quote']??''):bc_gateway_api_save($connection_server,$get_logged_admin_details,$slug,$_POST);
        $_SESSION['product_purchase_response']=in_array($result,['success','already_active'],true)?($buy?'API access confirmed. Service and compliance restrictions still apply.':'Encrypted API settings saved. No service was enabled and no provider call was made.'):'Not completed: '.$result.'. Refresh prices/settings before retrying.';
        bc_paid_reply(in_array($result,['success','already_active'],true),$_SESSION['product_purchase_response']);
        header('Location: PaymentGateway.php');exit;
    }
    if(isset($_POST['test-klasha-auth'])){
        bc_validate_csrf();
        $vid=(int)$get_logged_admin_details['id'];
        unset($GLOBALS['bc_klasha_bearer_tokens'][$vid],$GLOBALS['bc_klasha_auth_errors'][$vid]);
        $tok=function_exists('bc_klasha_bearer_token')?bc_klasha_bearer_token($vid):'';
        if($tok===''){
            $err=$GLOBALS['bc_klasha_auth_errors'][$vid]['detail']??'No token returned (check credentials & Klasha Diagnostic Log below).';
            $_SESSION['product_purchase_response']='Klasha Auth Test failed: '.$err;
        }else{
            $qRes=function_exists('bc_klasha_quote')?bc_klasha_quote($vid,['sourceCurrency'=>'NGN','destinationCurrency'=>'USD','sourceAmount'=>'1000','mode'=>'SOURCE']):['ok'=>false,'status'=>0,'error'=>'Klasha adapter unavailable'];
            if(!empty($qRes['ok'])){
                $_SESSION['product_purchase_response']='Klasha Connection Test succeeded (HTTP '.(int)($qRes['status']??200).').';
            }else{
                $qErr=trim((string)($qRes['json']['message']??$qRes['json']['error']??$qRes['error']??'HTTP '.(int)($qRes['status']??0)));
                $_SESSION['product_purchase_response']='Klasha Token OK, API test returned: '.$qErr.' (see Klasha Diagnostic Log below).';
            }
        }
        header('Location: PaymentGateway.php#klashaDiagnosticLog');exit;
    }
    if(isset($_POST['clear-klasha-log'])){
        bc_validate_csrf();
        if(function_exists('bc_klasha_clear_debug_log'))bc_klasha_clear_debug_log((int)$get_logged_admin_details['id']);
        $_SESSION['product_purchase_response']='Klasha diagnostic log cleared.';
        header('Location: PaymentGateway.php#klashaDiagnosticLog');exit;
    }

	
	$kyc_verification_array = array("bvn", "nin", "liveliness_video", "liveliness_picture", "govt_id", "proof_of_address");
    $payment_gateway_array = array("monnify", "flutterwave", "paystack", "payvessel", "beewave", "payhub", "platnova");
	$payment_gateway_webhook_array = array("monnify" => $web_http_host . "/users-monnify.php", "flutterwave" => $web_http_host . "/users-flutterwave.php", "paystack" => $web_http_host . "/users-paystack.php", "payvessel" => $web_http_host . "/users-payvessel.php", "beewave" => $web_http_host . "/users-beewave.php", "payhub" => $web_http_host . "/users-payhub.php");
	

	
	$kyc_verification_array = array("bvn", "nin", "liveliness_video", "liveliness_picture", "govt_id", "proof_of_address");
    $payment_gateway_array = array("monnify", "flutterwave", "paystack", "payvessel", "payhub", "beewave", "platnova");
	$payment_gateway_webhook_array = array("monnify" => $web_http_host . "/users-monnify.php", "flutterwave" => $web_http_host . "/users-flutterwave.php", "paystack" => $web_http_host . "/users-paystack.php", "payvessel" => $web_http_host . "/users-payvessel.php", "payhub" => $web_http_host . "/users-payhub.php", "beewave" => $web_http_host . "/web/api/beewave-webhook.php");
	
	if(isset($_POST["update-kyc-details"])){
        $force_kyc = isset($_POST["force_kyc"]) ? 1 : 0;
        $vendor_id = $get_logged_admin_details["id"];
        mysqli_query($connection_server, "UPDATE sas_vendors SET force_kyc='$force_kyc' WHERE id='$vendor_id'");

        $verification_names = $_POST["verification-name"] ?? [];
        
        if(count($verification_names) > 0){
            foreach($verification_names as $name){
                $each_verification_name = mysqli_real_escape_string($connection_server, trim(strip_tags($name)));
                $each_verification_status = isset($_POST["verification-status-".$each_verification_name]) ? "1" : "2";
                
                if(in_array($each_verification_name, $kyc_verification_array)){
                    // UPDATE + INSERT IGNORE instead of SELECT/UPDATE/INSERT: with uniq_vendor_check on
                    // (vendor_id, verification_name) this is one idempotent pair of statements and can
                    // never leave a second row behind for the same check.
                    mysqli_query($connection_server, "UPDATE sas_kyc_verifications SET status='$each_verification_status' WHERE vendor_id='$vendor_id' && verification_name='$each_verification_name'");
                    mysqli_query($connection_server, "INSERT IGNORE INTO sas_kyc_verifications (vendor_id, verification_name, status) VALUES ('$vendor_id', '$each_verification_name', '$each_verification_status')");
                }
            }
            $_SESSION["product_purchase_response"] = "KYC Verification Information Updated Successfully";
        }else{
            $_SESSION["product_purchase_response"] = "Verification Field Not Available";
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

	
    if(isset($_POST["update-withdrawal-settings"])){
        require_once __DIR__ . "/../func/bc-withdrawal-eligibility.php";
        $withdrawal_fee = mysqli_real_escape_string($connection_server, (float)$_POST["withdrawal_fee"]);
        $crypto_swap_fee = mysqli_real_escape_string($connection_server, (float)$_POST["crypto_swap_fee"]);
        $approve_withdrawal = isset($_POST["approve_withdrawal"]) ? 1 : 0;
        $payout_provider = mysqli_real_escape_string($connection_server, trim($_POST["payout_provider"]));

        mysqli_query($connection_server, "UPDATE sas_vendors SET withdrawal_fee='$withdrawal_fee', crypto_swap_fee='$crypto_swap_fee', approve_withdrawal='$approve_withdrawal', payout_provider='$payout_provider' WHERE id='".$get_logged_admin_details["id"]."'");
        $elig_msg = "";
        if (isset($_POST["min_withdrawal_tx_amount"]) || isset($_POST["min_withdrawal_tx_count"])) {
            $elig_save = bc_withdrawal_save_eligibility_settings(
                $connection_server,
                (int)$get_logged_admin_details["id"],
                $_POST["min_withdrawal_tx_amount"] ?? '',
                $_POST["min_withdrawal_tx_count"] ?? ''
            );
            if (empty($elig_save["ok"])) {
                $elig_msg = " " . ($elig_save["message"] ?? "Invalid eligibility threshold values.");
            }
        }
        $_SESSION["product_purchase_response"] = $elig_msg !== "" ? ("Withdrawal settings saved, but eligibility thresholds were not updated:" . $elig_msg) : "Settings Updated Successfully";
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    // STANDALONE: Payout activation fee removed
    // STANDALONE: Plisio activation fee removed


    if(isset($_POST["update-withdrawal-gateway-details"])){
        $gateway_name = $_POST["gateway-name"];
        $public_key = $_POST["public-key"];
        $secret_key = $_POST["secret-key"];
        $encrypt_key = $_POST["encrypt-key"];
        $withdrawal_gateway_array = array("payhub", "paystack");
        $withdrawal_gateway_warnings = array();

        if(count($gateway_name) > 0){
            foreach($gateway_name as $index => $name){
                $each_gateway_name = mysqli_real_escape_string($connection_server, trim(strip_tags($gateway_name[$index])));
                $each_public_key = mysqli_real_escape_string($connection_server, trim(strip_tags($public_key[$index])));
                $each_secret_key = mysqli_real_escape_string($connection_server, trim(strip_tags($secret_key[$index])));
                $each_encrypt_key = mysqli_real_escape_string($connection_server, trim(strip_tags($encrypt_key[$index])));
                $each_gateway_status = isset($_POST["withdrawal-status-".$each_gateway_name]) ? "1" : "2";

                // Safety: Only update if secret key is provided, or if just changing status
                if($each_gateway_name == 'klasha' && function_exists('bc_fintech_api_access') && !bc_fintech_api_access((int)$get_logged_admin_details["id"], 'klasha')){
                    $withdrawal_gateway_warnings[] = "KLASHA credentials were NOT saved: Klasha API access has not been purchased. Buy it in the Fintech API Access section above.";
                    continue;
                }
                if(in_array($each_gateway_name, $withdrawal_gateway_array)){
                    // Deliberately NOT "INSERT ... ON DUPLICATE KEY UPDATE". sas_bank_transfer_gateways
                    // has no PRIMARY KEY and no UNIQUE index on (vendor_id, gateway_name), so MySQL can
                    // never see a duplicate: every save silently INSERTed another row instead of
                    // updating. The form then read back the OLDEST row, so the PayHub credentials looked
                    // like they refused to save at all. An explicit SELECT-then-UPDATE/INSERT needs no
                    // index - which is exactly what the sas_payment_gateways block further down has
                    // always done, and why funding gateways saved while the payout ones did not.
                    $withdrawal_vendor_id = $get_logged_admin_details["id"];
                    // Prefer a row that actually holds a secret, then the newest: leftover duplicates
                    // from the old save must never become the values we fall back to.
                    $existing_wg_result = mysqli_query($connection_server, "SELECT * FROM sas_bank_transfer_gateways WHERE vendor_id='$withdrawal_vendor_id' && gateway_name='$each_gateway_name' ORDER BY (secret_key IS NULL OR secret_key = '') ASC, date DESC");
                    $existing_wg_row = (mysqli_num_rows($existing_wg_result) > 0) ? mysqli_fetch_assoc($existing_wg_result) : null;

                    // Never let a blank box erase a working key: a password manager clearing the masked
                    // SECRET KEY field must not wipe the payout credentials.
                    if ($each_public_key === '')  $each_public_key  = $existing_wg_row['public_key'] ?? '';
                    if ($each_secret_key === '')  $each_secret_key  = $existing_wg_row['secret_key'] ?? '';
                    if ($each_encrypt_key === '') $each_encrypt_key = $existing_wg_row['encrypt_key'] ?? '';

                    // A payout gateway with no secret cannot move a single naira, so never let a save
                    // switch it ON. Mirrors the rule the funding gateways below already enforce.
                    if ($each_gateway_status == "1" && $each_secret_key === '') {
                        $each_gateway_status = "2";
                        $withdrawal_gateway_warnings[] = strtoupper($each_gateway_name) . " was NOT enabled because it has no Secret Key - paste the payout Secret Key and save again.";
                    }

                    if ($existing_wg_row === null) {
                        mysqli_query($connection_server, "INSERT INTO sas_bank_transfer_gateways (vendor_id, gateway_name, public_key, secret_key, encrypt_key, transfer_fee, status)
                            VALUES ('$withdrawal_vendor_id', '$each_gateway_name', '$each_public_key', '$each_secret_key', '$each_encrypt_key', '0', '$each_gateway_status')");
                    } else {
                        // No LIMIT on purpose: duplicates left behind by the old buggy save are corrected
                        // too, so neither the form nor the payout API can pick up a stale row.
                        mysqli_query($connection_server, "UPDATE sas_bank_transfer_gateways SET public_key='$each_public_key', secret_key='$each_secret_key', encrypt_key='$each_encrypt_key', status='$each_gateway_status' WHERE vendor_id='$withdrawal_vendor_id' && gateway_name='$each_gateway_name'");
                    }
                }
            }
            $withdrawal_status_message = "Withdrawal Gateway Information Updated Successfully";
            if (!empty($withdrawal_gateway_warnings)) {
                $withdrawal_status_message .= " " . implode(" ", $withdrawal_gateway_warnings);
            }
            $_SESSION["product_purchase_response"] = $withdrawal_status_message;
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["sync-gateway-pricing"])){
        $sync = bc_pg_sync_live_gateway_pricing($connection_server, (int)$get_logged_admin_details["id"]);
        $sync_msg = "Default payment gateway pricing loaded.";
        if (!empty($sync['live_synced'])) {
            $sync_msg .= " Live pricing refreshed for: " . strtoupper(implode(', ', $sync['live_synced'])) . ".";
        }
        if (!empty($sync['default_markups_initialized'])) {
            $sync_msg .= " Initialized " . (int)$sync['default_markups_initialized'] . " gateway markup(s) to 0.5% default.";
        }
        $_SESSION["product_purchase_response"] = $sync_msg;
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["update-gateway-details"])){
        $gateway_name = $_POST["gateway-name"];
        $public_key = $_POST["public-key"];
        $secret_key = $_POST["secret-key"];
        $encrypt_key = $_POST["encrypt-key"];
        $webhook_secret = $_POST["webhook-secret"] ?? [];
        $payment_percent = $_POST["payment-percent"];
        $gateway_array_list = $payment_gateway_array;
        $gateway_key_warnings = array();

        // webhook_secret is read by this page and by the webhook handlers, but no migration ever
        // created the column and older installs do not have it. Listing it unconditionally made EVERY
        // gateway save fail with "Unknown column 'webhook_secret' in 'SET'/'INSERT INTO'" - which is
        // exactly what the admin saw for monnify, flutterwave, paystack, payvessel, payhub, plisio and
        // beewave. Probe once per request and only include the column when the table really has it, so
        // saving works on every install whether or not the ALTER in func/bc-tables.php has landed.
        // The webhook handlers already fall back to each gateway's secret_key when no separate webhook
        // secret is stored, so signature verification keeps working either way.
        $bc_has_webhook_secret = false;
        $bc_webhook_secret_skipped = false;
        $bc_ws_probe = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_payment_gateways LIKE 'webhook_secret'");
        if ($bc_ws_probe && mysqli_num_rows($bc_ws_probe) > 0) {
            $bc_has_webhook_secret = true;
        }

        if((count($gateway_name) > 0) && (count($public_key) > 0) && (count($secret_key) > 0) && (count($public_key) == count($secret_key))){
            foreach($gateway_name as $index => $name){
                $each_gateway_name = mysqli_real_escape_string($connection_server, trim(strip_tags($gateway_name[$index])));

                // STANDALONE: plisio_activated check removed — always allow update

                $each_public_key = mysqli_real_escape_string($connection_server, trim(strip_tags($public_key[$index])));
                $each_secret_key = mysqli_real_escape_string($connection_server, trim(strip_tags($secret_key[$index])));
                $each_encrypt_key = mysqli_real_escape_string($connection_server, trim(strip_tags($encrypt_key[$index])));
                // Security Fix: dedicated webhook signing secret (separate field from secret_key/encrypt_key,
                // which are already overloaded with other meanings per-gateway).
                $each_webhook_secret = mysqli_real_escape_string($connection_server, trim(strip_tags($webhook_secret[$index] ?? '')));
                $raw_markup = trim(strip_tags((string)($payment_percent[$index] ?? '')));
                $clamped_markup = bc_pg_clamp_markup($raw_markup, 0.5);
                if ($raw_markup !== '' && is_numeric($raw_markup) && ((float)$raw_markup < 0.0 || (float)$raw_markup > 1.0)) {
                    $gateway_key_warnings[] = strtoupper($each_gateway_name) . " vendor markup must be between 0% and 1% (saved as " . number_format($clamped_markup, 2, '.', '') . "%).";
                }
                $each_payment_percent = mysqli_real_escape_string($connection_server, number_format($clamped_markup, 2, '.', ''));

                //$each_gateway_status_unrefined = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9]+/","",trim(strip_tags( $_POST["gateway-status-".$each_gateway_name] ))));
                if(isset($_POST["gateway-status-".$each_gateway_name])){
                    $each_gateway_status = "1";
                }else{
                	$each_gateway_status = "2";
                }

                if(in_array($each_gateway_name, $gateway_array_list)){
                    $get_payment_gateway_details = mysqli_query($connection_server, "SELECT * FROM sas_payment_gateways WHERE vendor_id='".$get_logged_admin_details["id"]."' && gateway_name='$each_gateway_name'");
                    if(mysqli_num_rows($get_payment_gateway_details) == 1){
                        $existing_gateway_row = mysqli_fetch_assoc($get_payment_gateway_details);

                        // Never let a blank field erase a working key. The form re-renders the stored
                        // values, but a password manager clearing the masked SECRET KEY box (or any POST
                        // that simply omits it) used to overwrite it with ''. PayHub then answers
                        // 401 "Invalid Secret Key" on every funding attempt: the gateway looks broken and
                        // nothing says why. Blank now means "keep what is already stored".
                        if ($each_public_key === '')  $each_public_key  = $existing_gateway_row['public_key'] ?? '';
                        if ($each_secret_key === '')  $each_secret_key  = $existing_gateway_row['secret_key'] ?? '';
                        if ($each_encrypt_key === '') $each_encrypt_key = $existing_gateway_row['encrypt_key'] ?? '';
                        if ($each_webhook_secret === '') $each_webhook_secret = $existing_gateway_row['webhook_secret'] ?? '';

                        if ($each_gateway_name === 'flutterwave') {
                            $each_secret_key = mysqli_real_escape_string($connection_server, bc_pg_normalize_flutterwave_secret($each_secret_key));
                            if (stripos($each_secret_key, 'FLWPUBK') === 0) {
                                $gateway_key_warnings[] = "FLUTTERWAVE Secret Key starts with FLWPUBK (that is a Public Key) — paste your Flutterwave Secret Key (FLWSECK...) instead.";
                            }
                        }

                        // A gateway with no secret key cannot take a single payment, so never let a save
                        // switch it ON. Keep the previous status and tell the admin what is missing.
                        if ($each_gateway_status == "1" && $each_secret_key === '') {
                            $each_gateway_status = $existing_gateway_row['status'];
                            $gateway_key_warnings[] = strtoupper($each_gateway_name) . " was NOT enabled because it has no Secret Key - paste the gateway Secret Key and save again.";
                        }

                        // Checked on purpose. This statement used to report success unconditionally,
                        // so a schema mismatch was invisible: the page said "Updated Successfully"
                        // while nothing had been written.
                        $bc_gateway_set = "public_key='$each_public_key', secret_key='$each_secret_key', encrypt_key='$each_encrypt_key', percentage='$each_payment_percent', status='$each_gateway_status'";
                        if ($bc_has_webhook_secret) {
                            $bc_gateway_set = "public_key='$each_public_key', secret_key='$each_secret_key', encrypt_key='$each_encrypt_key', webhook_secret='$each_webhook_secret', percentage='$each_payment_percent', status='$each_gateway_status'";
                        } elseif ($each_webhook_secret !== '') {
                            $bc_webhook_secret_skipped = true;
                        }
                        $bc_gateway_written = mysqli_query($connection_server, "UPDATE sas_payment_gateways SET $bc_gateway_set WHERE vendor_id='".$get_logged_admin_details["id"]."' && gateway_name='$each_gateway_name'");
                        if (!$bc_gateway_written) {
                            $gateway_key_warnings[] = strtoupper($each_gateway_name) . " could NOT be saved: " . mysqli_error($connection_server);
                            $json_response_array = array("desc" => "Payment Gateway Information Could Not Be Updated");
                        } else {
                            //Payment Gateway Information Updated Successfully
                            $json_response_array = array("desc" => "Payment Gateway Information Updated Successfully");
                        }
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        if(mysqli_num_rows($get_payment_gateway_details) == 0){
                            if ($each_gateway_name === 'flutterwave') {
                                $each_secret_key = mysqli_real_escape_string($connection_server, bc_pg_normalize_flutterwave_secret($each_secret_key));
                                if (stripos($each_secret_key, 'FLWPUBK') === 0) {
                                    $gateway_key_warnings[] = "FLUTTERWAVE Secret Key starts with FLWPUBK (that is a Public Key) — paste your Flutterwave Secret Key (FLWSECK...) instead.";
                                }
                            }
                            // Same rule on create: a brand-new row must not be created enabled-but-keyless.
                            // That is exactly how a gateway ends up silently "on" while failing every payment.
                            if ($each_gateway_status == "1" && $each_secret_key === '') {
                                $each_gateway_status = "2";
                                $gateway_key_warnings[] = strtoupper($each_gateway_name) . " was created but left DISABLED: no Secret Key was provided.";
                            }
                            // Same check on create: a failed INSERT must not be reported as success.
                            // The column list is built to match what the table actually has - see the
                            // webhook_secret probe at the top of this handler.
                            $bc_insert_cols = "vendor_id, gateway_name, public_key, secret_key, encrypt_key, percentage, status";
                            $bc_insert_vals = "'".$get_logged_admin_details["id"]."', '$each_gateway_name', '$each_public_key', '$each_secret_key', '$each_encrypt_key', '$each_payment_percent', '$each_gateway_status'";
                            if ($bc_has_webhook_secret) {
                                $bc_insert_cols = "vendor_id, gateway_name, public_key, secret_key, encrypt_key, webhook_secret, percentage, status";
                                $bc_insert_vals = "'".$get_logged_admin_details["id"]."', '$each_gateway_name', '$each_public_key', '$each_secret_key', '$each_encrypt_key', '$each_webhook_secret', '$each_payment_percent', '$each_gateway_status'";
                            } elseif ($each_webhook_secret !== '') {
                                $bc_webhook_secret_skipped = true;
                            }
                            $bc_gateway_created = mysqli_query($connection_server, "INSERT INTO sas_payment_gateways ($bc_insert_cols) VALUES ($bc_insert_vals)");
                            if (!$bc_gateway_created) {
                                $gateway_key_warnings[] = strtoupper($each_gateway_name) . " could NOT be saved: " . mysqli_error($connection_server);
                                $json_response_array = array("desc" => "Payment Gateway Information Could Not Be Created");
                            } else {
                                //Payment Gateway Information Created Successfully
                                $json_response_array = array("desc" => "Payment Gateway Information Created Successfully");
                            }
                            $json_response_encode = json_encode($json_response_array,true);
                        }else{
                            if(mysqli_num_rows($get_payment_gateway_details) > 1){
                                //Duplicated Details, Contact Admin
                                $json_response_array = array("desc" => "Duplicated Details, Contact Admin");
                                $json_response_encode = json_encode($json_response_array,true);
                            }
                        }
                    }
                }else{
                    //cannot show the error once
                }
            }
        }else{
            if((count($gateway_name) < 1)){
                //Gateway Field Not Available
                $json_response_array = array("desc" => "Gateway Field Not Available");
                $json_response_encode = json_encode($json_response_array,true);
            }else{
                if((count($public_key) < 1)){
                    //Public Key Field Not Available
                    $json_response_array = array("desc" => "Public Key Field Not Available");
                    $json_response_encode = json_encode($json_response_array,true);
                }else{
                    if((count($secret_key) < 1)){
                        //Secret Key Field Not Available
                        $json_response_array = array("desc" => "Secret Key Field Not Available");
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                    	if((count($encrypt_key) < 1)){
                    		//Encrypt Key Field Not Available
                    		$json_response_array = array("desc" => "Encrypt Key Field Not Available");
                    		$json_response_encode = json_encode($json_response_array,true);
                    	}else{
                    		if((count($payment_percent) < 1)){
                    			//Payment Percentage Field Not Available
                    			$json_response_array = array("desc" => "Payment Percentage Field Not Available");
                	    		$json_response_encode = json_encode($json_response_array,true);
                    		}else{
                    			if((count($public_key) !== count($secret_key)) || (count($secret_key) !== count($encrypt_key)) || (count($encrypt_key) !== count($payment_percent))){
                        			//Incomplete Field
                            		$json_response_array = array("desc" => "Incomplete Field");
                           		 	$json_response_encode = json_encode($json_response_array,true);
                    			}
                    		}
                    	}
                    }
                }
            }
        }

        // Never drop input silently: if a webhook secret was typed but the column is missing, say so
        // rather than saving the rest and leaving the admin to wonder where it went.
        if ($bc_webhook_secret_skipped) {
            $gateway_key_warnings[] = "A per-gateway WEBHOOK SECRET was entered but could not be stored: sas_payment_gateways has no webhook_secret column yet. Webhook signatures are being verified with each gateway's Secret Key instead, so payments still work. Upload func/bc-tables.php (which adds the column) and save again to keep it separate.";
        }

        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        // Surface any key-safety warning from the loop above; otherwise the admin sees a plain
        // "Updated Successfully" and never learns that a gateway was left disabled for want of a key.
        if (!empty($gateway_key_warnings)) {
            $_SESSION["product_purchase_response"] = trim($json_response_decode["desc"] . " " . implode(" ", $gateway_key_warnings));
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }

?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Payment Gateway | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "PAYMENT GATEWAYS", "crumb" => "Home / Payment Gateways")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row g-4 justify-content-center">
        <div class="col-lg-10">

            <!-- Finance & Withdrawal Settings Card -->
            <div class="card shadow-sm border-0 rounded-4 mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-primary">Finance & Withdrawal Settings</h5>
                    <i class="bi bi-bank text-muted fs-4"></i>
                </div>
                <div class="card-body p-4">
                    <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('payout-gateway'); ?>
                    <?php // STANDALONE: Payout lock screen removed — always show withdrawal settings ?>
                        <form method="post">
                            <div class="row g-4 align-items-end">
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Payout API Provider</label>
                                    <select name="payout_provider" class="form-select form-control-lg bg-light border-0">
                                        <option value="" <?php echo empty($get_logged_admin_details['payout_provider']) ? 'selected' : ''; ?>>-- Select Provider --</option>
                                        <option value="payhub" <?php echo ($get_logged_admin_details['payout_provider'] == 'payhub') ? 'selected' : ''; ?>>PayHub (Automated)</option>
                                        <option value="paystack" <?php echo ($get_logged_admin_details['payout_provider'] == 'paystack') ? 'selected' : ''; ?>>Paystack (Automated)</option>
                                    </select>
                                    <small class="text-muted text-xs">Choose the provider for automated bank transfers.</small>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Withdrawal Fee (NGN)</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-0">₦</span>
                                        <input name="withdrawal_fee" type="number" step="any" value="<?php echo $get_logged_admin_details['withdrawal_fee']; ?>" class="form-control form-control-lg bg-light border-0" placeholder="0.00" />
                                    </div>
                                    <small class="text-muted text-xs">Charge applied to every bank withdrawal.</small>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Crypto Swap Fee (%)</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-0">%</span>
                                        <input name="crypto_swap_fee" type="number" step="any" value="<?php echo $get_logged_admin_details['crypto_swap_fee']; ?>" class="form-control form-control-lg bg-light border-0" placeholder="0.00" />
                                    </div>
                                    <small class="text-muted text-xs">Charge for swapping Crypto to NGN.</small>
                                </div>
                                <?php
                                    require_once __DIR__ . "/../func/bc-withdrawal-eligibility.php";
                                    $pg_elig_cfg = bc_withdrawal_get_eligibility_settings($connection_server, (int)$get_logged_admin_details['id']);
                                ?>
                                <div class="col-md-6">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Min Qualifying Volume (NGN)</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-0">₦</span>
                                        <input name="min_withdrawal_tx_amount" type="number" step="0.01" min="0" value="<?php echo htmlspecialchars((string)$pg_elig_cfg['min_tx_amount'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control form-control-lg bg-light border-0" placeholder="50000" required />
                                    </div>
                                    <small class="text-muted text-xs">Minimum cumulative completed transactions required to unlock withdrawals (default ₦50,000).</small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-bold text-muted text-uppercase">Min Completed Transactions</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light border-0">#</span>
                                        <input name="min_withdrawal_tx_count" type="number" step="1" min="0" value="<?php echo htmlspecialchars((string)$pg_elig_cfg['min_tx_count'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control form-control-lg bg-light border-0" placeholder="50" required />
                                    </div>
                                    <small class="text-muted text-xs">Minimum separate completed transactions required to unlock withdrawals (default 50).</small>
                                </div>
                                <div class="col-md-6">
                                    <div class="p-3 border rounded-4 bg-light d-flex align-items-center justify-content-between">
                                        <div>
                                            <h6 class="fw-bold mb-1">Manual Approval</h6>
                                            <p class="small text-muted mb-0">Review and approve all withdrawals manually.</p>
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input fs-3" type="checkbox" role="switch" name="approve_withdrawal" value="1" <?php echo ($get_logged_admin_details['approve_withdrawal'] == 1) ? 'checked' : ''; ?>>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <button name="update-withdrawal-settings" type="submit" class="btn btn-primary btn-lg w-100 rounded-pill fw-bold shadow-sm">
                                        <i class="bi bi-check-circle me-2"></i> Save Withdrawal Settings
                                    </button>
                                </div>
                            </div>
                        </form>

                        <hr class="my-5 opacity-25">

                        <h6 class="fw-bold text-dark mb-4"><i class="bi bi-key me-2 text-primary"></i>Withdrawal Gateway API Credentials</h6>
                        <p class="small text-muted mb-4">Set independent credentials for your withdrawal provider. This isolates your payout API from your user funding gateways to prevent "Invalid Key" errors.</p>

                        <form method="post">
                            <div class="row g-4">
                                <?php
                                // Klasha has an independent security-gated API card below.
                                $withdrawal_gateways = ["payhub", "paystack"];
                                foreach($withdrawal_gateways as $wg_name):
                                    // Same ordering as getWithdrawalGatewayDetails(), so the credentials shown
                                    // here are the ones the payout API will actually use.
                                    $q_wg = mysqli_query($connection_server, "SELECT * FROM sas_bank_transfer_gateways WHERE vendor_id='".$get_logged_admin_details["id"]."' && gateway_name='$wg_name' ORDER BY (secret_key IS NULL OR secret_key = '') ASC, date DESC");
                                    $wg_data = mysqli_fetch_assoc($q_wg);
                                    $wg_active = ($wg_data && $wg_data['status'] == 1);
                                ?>
                                <div class="col-md-6">
                                    <div class="p-4 border rounded-4 bg-light shadow-none">
                                        <div class="d-flex justify-content-between align-items-center mb-4">
                                            <h6 class="fw-bold mb-0 text-uppercase"><?php echo $wg_name; ?> PAYOUT API</h6>
                                            <div class="form-check form-switch">
                                                <input class="form-check-input fs-5" type="checkbox" role="switch" name="withdrawal-status-<?php echo $wg_name; ?>" value="1" <?php echo $wg_active ? 'checked' : ''; ?>>
                                                <input name="gateway-name[]" value="<?php echo $wg_name; ?>" hidden />
                                            </div>
                                        </div>
                                        <?php if($wg_name == 'klasha' && function_exists('bc_fintech_api_access') && !bc_fintech_api_access((int)$get_logged_admin_details["id"], 'klasha')): ?>
                                        <div class="alert alert-warning small rounded-3">Klasha API access has not been purchased — these credentials will not save yet. <a href="#fintech-api-access" class="fw-bold">Buy API access</a></div>
                                        <?php endif; ?>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">PUBLIC KEY</label>
                                            <input name="public-key[]" type="text" value="<?php echo $wg_data['public_key'] ?? ''; ?>" class="form-control rounded-3" placeholder="Enter Public Key" />
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">SECRET KEY</label>
                                            <input name="secret-key[]" type="password" value="<?php echo $wg_data['secret_key'] ?? ''; ?>" class="form-control rounded-3" placeholder="Enter Secret Key" />
                                        </div>
                                        <div class="mb-0">
                                            <label class="form-label small fw-bold text-muted"><?php echo ($wg_name == 'paystack') ? 'NOT REQUIRED' : (($wg_name == 'klasha') ? 'ENCRYPTION KEY' : 'ENCRYPT KEY / APP ID'); ?></label>
                                            <input name="encrypt-key[]" type="text" value="<?php echo $wg_data['encrypt_key'] ?? ''; ?>" class="form-control rounded-3" placeholder="Optional" />
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="mt-4">
                                <button name="update-withdrawal-gateway-details" type="submit" class="btn btn-dark rounded-pill px-5 fw-bold shadow-sm">
                                    Update Withdrawal Keys
                                </button>
                            </div>
                        </form>
                </div>
            </div>


            <!-- Vendor KYC Card -->
            <div class="card shadow-sm border-0 rounded-4 mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-primary">Vendor KYC Enforcement</h5>
                    <i class="bi bi-shield-check text-muted fs-4"></i>
                </div>
                <div class="card-body p-4">
                    <form method="post">
                        <div class="row g-4 mb-4">
                            <div class="col-md-12">
                                <div class="p-3 border border-primary rounded-4 bg-primary bg-opacity-10 d-flex align-items-center justify-content-between">
                                    <div>
                                        <h6 class="fw-bold mb-1 text-dark-primary">Global KYC Enforcement</h6>
                                        <p class="small text-dark-primary mb-0" style="opacity: 0.8;">Force users to verify identity before accessing key services.</p>
                                    </div>
                                    <div class="form-check form-switch">
                                        <input class="form-check-input fs-3" type="checkbox" role="switch" name="force_kyc" value="1" <?php echo (($get_logged_admin_details['force_kyc'] ?? 0) == 1) ? 'checked' : ''; ?>>
                                    </div>
                                </div>
                            </div>

                            <?php
                            // One read for the whole list instead of one query per switch. Read through the
                            // shared helper so a duplicated settings row can never mark a check active twice.
                            if (!isset($pg_kyc_statuses)) $pg_kyc_statuses = bc_kyc_effective_statuses($connection_server, $get_logged_admin_details["id"]);
                            foreach($kyc_verification_array as $verification_name):
                                $is_active = (isset($pg_kyc_statuses[$verification_name]) && (int)$pg_kyc_statuses[$verification_name] === 1);

                                $kyc_names_map = [
                                    'govt_id' => 'Government ID Card',
                                    'bvn' => 'BVN Number',
                                    'nin' => 'NIN Number',
                                    'proof_of_address' => 'Proof of Address Document'
                                ];
                                $friendly_name = isset($kyc_names_map[$verification_name]) ? $kyc_names_map[$verification_name] : ucwords(str_replace("_", " ", $verification_name));
                            ?>
                            <div class="col-md-6">
                                <div class="p-3 border rounded-4 bg-light d-flex align-items-center justify-content-between">
                                    <div>
                                        <h6 class="fw-bold mb-1"><?php echo $friendly_name; ?></h6>
                                        <p class="small text-muted mb-0"><?php echo $is_active ? 'Forced validation required' : 'Validation currently optional'; ?></p>
                                    </div>
                                    <div class="form-check form-switch">
                                        <input class="form-check-input fs-4" type="checkbox" role="switch" name="verification-status-<?php echo $verification_name; ?>" value="1" <?php echo $is_active ? 'checked' : ''; ?>>
                                        <input name="verification-name[]" value="<?php echo $verification_name; ?>" hidden />
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <button name="update-kyc-details" type="submit" class="btn btn-primary px-5 rounded-pill fw-bold">Update KYC Rules</button>
                    </form>
                </div>
            </div>


                        <!-- §28 Fintech API Access (commercialised APIs) -->
            <div class="card shadow-sm border-0 rounded-4 mb-4" id="fintech-api-access">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-primary">Fintech API Access</h5>
                    <div class="badge bg-primary bg-opacity-10 text-dark-primary rounded-pill px-3"><?php echo bc_is_saas_edition() ? 'Paid Add-ons' : 'Included'; ?></div>
                </div>
                <div class="card-body p-4">
                    <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('fintech-api'); ?>
                    <p class="small text-muted mb-4">These APIs power the new fintech services (global payments, China payouts, tuition &amp; eSIM). <?php echo bc_is_saas_edition() ? 'Buy access once per API; you can then save its keys below and switch it on in Service Control.' : 'These APIs are included with your script by default — just save your keys below.'; ?></p>
                    <div class="row g-4">
                        <?php foreach (bc_fintech_api_providers() as $api_slug => $api_meta):
                            $api_has_access = bc_fintech_api_access((int)$get_logged_admin_details['id'], $api_slug);
                            $api_price = bc_fintech_api_price($api_slug);
                        ?>
                        <div class="col-md-4">
                            <div class="p-4 border rounded-4 h-100 d-flex flex-column" style="background:#f8fafc;">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <h6 class="fw-bold mb-0"><?php echo htmlspecialchars($api_meta['label']); ?> API</h6>
                                    <?php if ($api_has_access): ?>
                                        <span class="badge bg-success rounded-pill">Access Active</span>
                                    <?php elseif (!bc_is_saas_edition()): ?>
                                        <span class="badge bg-success rounded-pill">Included</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary rounded-pill">Locked</span>
                                    <?php endif; ?>
                                </div>
                                <p class="small text-muted flex-grow-1"><?php echo htmlspecialchars($api_meta['powers']); ?></p>
                                <?php if (bc_is_saas_edition() && !$api_has_access): ?>
                                    <div class="h5 fw-bold text-primary mb-3">₦<?php echo number_format($api_price, 2); ?> <span class="small text-muted fw-normal">one-time</span></div>
                                    <form method="post" data-paid-save>
                                        <input type="hidden" name="paid_quote" value="<?php echo htmlspecialchars(number_format($api_price,2,'.',''),ENT_QUOTES,'UTF-8'); ?>">
                                        <?php bc_paid_fields($get_logged_admin_details,'paid_module_'.$api_slug); ?>
                                        <button type="submit" name="buy-fintech-api" value="<?php echo $api_slug; ?>" class="btn btn-primary rounded-pill w-100 fw-bold" onclick="return confirm('Charge ₦<?php echo number_format($api_price, 2); ?> from your vendor wallet for the <?php echo htmlspecialchars($api_meta['label']); ?> API?')">
                                            <i class="bi bi-unlock me-1"></i> Buy API Access
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <?php if ($api_slug === 'blockpayne'): ?>
                                        <div class="small text-success fw-bold mb-2"><i class="bi bi-check2-circle me-1"></i><?php echo bc_is_saas_edition() ? 'Purchased — configure in CryptoHub Settings.' : 'Included by default — configure in CryptoHub Settings.'; ?></div>
                                        <?php if (function_exists('isServiceEnabled') && !isServiceEnabled('blockpayne', (int)$get_logged_admin_details['id'])): ?>
                                            <div class="small text-warning fw-semibold mb-2"><i class="bi bi-exclamation-triangle me-1"></i>Disabled in <a href="ServiceControl.php" class="fw-bold">Service Control Center</a>.</div>
                                        <?php endif; ?>
                                        <a href="CryptoHub.php?tab=rates#blockpayneSettings" class="btn btn-outline-primary btn-sm rounded-pill fw-bold w-100">Configure BlockPayne</a>
                                    <?php else: ?>
                                        <div class="small text-success fw-bold"><i class="bi bi-check2-circle me-1"></i><?php echo bc_is_saas_edition() ? 'Purchased — save your keys below.' : 'Included by default — save your keys below.'; ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <?php bc_gateway_api_cards($connection_server,$get_logged_admin_details); ?>
            <?php if ((!bc_is_saas_edition() || bc_fintech_api_access((int)$get_logged_admin_details['id'], 'klasha')) && function_exists('bc_klasha_read_debug_log')):
                $kl_log_lines = bc_klasha_read_debug_log((int)$get_logged_admin_details['id'], 30);
            ?>
            <div class="card shadow-sm border-0 rounded-4 mb-4" id="klashaDiagnosticLog">
                <div class="card-header bg-white py-3 border-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-primary"><i class="bi bi-terminal me-2"></i>Klasha Diagnostic Log</h6>
                        <div class="small text-muted">Sanitized request/response traces saved to <code>logs/klasha_debug.log</code> (secrets are masked).</div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <form method="post" class="m-0">
                            <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                            <button type="submit" name="test-klasha-auth" value="1" class="btn btn-primary btn-sm rounded-pill px-3 fw-bold">
                                <i class="bi bi-lightning-charge me-1"></i>Test Klasha Connection
                            </button>
                        </form>
                        <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" onclick="var el=document.getElementById('klashaLogPre');if(el){navigator.clipboard.writeText(el.textContent).then(()=>{this.textContent='Copied';}).catch(()=>{});}">
                            <i class="bi bi-clipboard me-1"></i>Copy Log
                        </button>
                        <form method="post" class="m-0">
                            <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                            <button type="submit" name="clear-klasha-log" value="1" class="btn btn-outline-danger btn-sm rounded-pill px-3">
                                <i class="bi bi-trash me-1"></i>Clear
                            </button>
                        </form>
                    </div>
                </div>
                <div class="card-body pt-0 px-4 pb-4">
                    <?php if (empty($kl_log_lines)): ?>
                        <div class="alert alert-light border rounded-3 small text-muted mb-0">No Klasha log entries recorded for your account yet. Click <strong>Test Klasha Connection</strong> or trigger a FinPay action, then refresh this page.</div>
                    <?php else: ?>
                        <pre id="klashaLogPre" class="bg-dark text-light rounded-3 p-3 small mb-0" style="max-height:320px;overflow:auto;white-space:pre-wrap;word-break:break-word;"><?php echo htmlspecialchars(implode("\n", $kl_log_lines), ENT_QUOTES, 'UTF-8'); ?></pre>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            <!-- Payment Gateways Grid -->
            <?php $pg_default_pricing = bc_pg_default_gateway_pricing($connection_server); ?>
            <div class="card shadow-sm border-0 rounded-4">
                <div class="card-header bg-white py-3 border-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h5 class="fw-bold mb-0 text-primary">Integrated Payment Gateways</h5>
                        <div class="small text-muted">Gateway processing fees are auto-loaded per provider. Configure your vendor markup (0%–1%, default 0.5%).</div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <form method="post" class="m-0">
                            <button name="sync-gateway-pricing" type="submit" class="btn btn-outline-primary btn-sm rounded-pill px-3 fw-bold">
                                <i class="bi bi-arrow-repeat me-1"></i>Sync Default Gateway Fees
                            </button>
                        </form>
                        <div class="badge bg-primary bg-opacity-10 text-dark-primary rounded-pill px-3">Auto-Funding</div>
                    </div>
                </div>
                <div class="card-body p-4">
                    <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('payment-gateways'); ?>
                    <form method="post">
                        <div class="row g-4">
                            <?php foreach($payment_gateway_array as $gateway_name):
                                $get_gateway_details = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_payment_gateways WHERE vendor_id='".$get_logged_admin_details["id"]."' && gateway_name='$gateway_name'"));
                                $is_enabled = ($get_gateway_details && $get_gateway_details["status"] == 1);
                                $is_api_locked = in_array($gateway_name, array('flutterwave', 'platnova'), true)
                                    && function_exists('bc_fintech_api_access')
                                    && !bc_fintech_api_access((int)$get_logged_admin_details["id"], $gateway_name);
                                $raw_db_pct = trim((string)($get_gateway_details["percentage"] ?? ''));
                                $display_markup = ($raw_db_pct === '' || !is_numeric($raw_db_pct) || (float)$raw_db_pct > 1.0 || (float)$raw_db_pct < 0.0)
                                    ? '0.50'
                                    : number_format((float)$raw_db_pct, 2, '.', '');
                                $gw_pricing_label = $pg_default_pricing[$gateway_name]['label'] ?? 'Standard provider schedule (auto)';
                                $svc_blocked = function_exists('isServiceEnabled') && !isServiceEnabled($gateway_name, (int)$get_logged_admin_details["id"]);
                            ?>
                            <div class="col-md-6">
                                <div class="card border rounded-4 h-100 mb-0 shadow-none">
                                    <div class="card-body p-4">
                                        <div class="d-flex justify-content-between align-items-center mb-4">
                                            <div class="d-flex align-items-center">
                                                <div class="bg-primary bg-opacity-10 rounded-3 p-2 me-3 shadow-sm">
                                                    <i class="bi bi-wallet2 text-primary fs-5"></i>
                                                </div>
                                                <h6 class="fw-bold mb-0"><?php echo strtoupper($gateway_name); ?></h6>
                                            </div>
                                            <div class="form-check form-switch">
                                                <input class="form-check-input fs-5" type="checkbox" role="switch" name="gateway-status-<?php echo $gateway_name; ?>" value="1" <?php echo $is_enabled ? 'checked' : ''; ?>>
                                                <input name="gateway-name[]" value="<?php echo $gateway_name; ?>" hidden />
                                            </div>
                                        </div>
                                        <?php if($svc_blocked): ?>
                                            <div class="alert alert-warning border rounded-3 py-2 px-3 mb-3 small">
                                                <i class="bi bi-exclamation-triangle me-1"></i><strong>Blocked in Service Control:</strong> <?php echo strtoupper($gateway_name); ?> is turned OFF in <a href="ServiceControl.php" class="fw-bold">Service Control Center</a> and will not appear on Fund Wallet or the mobile app until enabled there.
                                            </div>
                                        <?php endif; ?>

                                        <?php if($is_api_locked): ?>
                                            <div class="text-center py-4 bg-light rounded-4 border mb-3">
                                                <i class="bi bi-lock-fill text-warning display-6 mb-2"></i>
                                                <h6 class="fw-bold mb-1">API Access Required</h6>
                                                <p class="small text-muted mb-3">Buy the <?php echo strtoupper($gateway_name); ?> API in the Fintech API Access section above to save keys here.</p>
                                                <a href="#fintech-api-access" class="btn btn-primary rounded-pill btn-sm fw-bold px-4">View API Access</a>
                                            </div>
                                            <input name="public-key[]" value="" hidden />
                                            <input name="secret-key[]" value="" hidden />
                                            <input name="encrypt-key[]" value="" hidden />
                                            <input name="payment-percent[]" value="0.50" hidden />
                                            <input name="webhook-secret[]" value="" hidden />
                                        <?php else: ?>
                                            <div class="alert alert-light border rounded-3 py-2 px-3 mb-3 small">
                                                <span class="fw-bold text-dark"><i class="bi bi-tag me-1 text-primary"></i>Gateway Fee (Auto):</span>
                                                <span class="text-muted"><?php echo htmlspecialchars($gw_pricing_label, ENT_QUOTES, 'UTF-8'); ?></span>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label small fw-bold text-muted">PUBLIC KEY</label>
                                                <input name="public-key[]" type="text" value="<?php echo $get_gateway_details["public_key"] ?? ''; ?>" class="form-control rounded-3" placeholder="Enter Public Key" />
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label small fw-bold text-muted">SECRET KEY</label>
                                                <input name="secret-key[]" type="password" value="<?php echo $get_gateway_details["secret_key"] ?? ''; ?>" class="form-control rounded-3" placeholder="Enter Secret Key" />
                                            </div>
                                            <div class="row g-3 mb-3">
                                                <div class="col-6">
                                                    <label class="form-label small fw-bold text-muted"><?php echo ($gateway_name === 'monnify') ? 'CONTRACT CODE' : 'ENCRYPT KEY'; ?></label>
                                                    <input name="encrypt-key[]" type="text" value="<?php echo $get_gateway_details["encrypt_key"] ?? ''; ?>" class="form-control rounded-3" placeholder="<?php echo ($gateway_name === 'monnify') ? 'Enter Contract Code' : 'Optional'; ?>" />
                                                </div>
                                                <div class="col-6">
                                                    <label class="form-label small fw-bold text-muted">MARKUP FEE (0%–1%)</label>
                                                    <input name="payment-percent[]" type="number" min="0" max="1" step="0.01" value="<?php echo htmlspecialchars($display_markup, ENT_QUOTES, 'UTF-8'); ?>" class="form-control rounded-3" placeholder="0.50" />
                                                    <div class="form-text small" style="font-size:0.72rem;">Your deposit profit (default 0.5%).</div>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">WEBHOOK SECRET</label>
                                            <input name="webhook-secret[]" type="password" value="<?php echo htmlspecialchars($get_gateway_details["webhook_secret"] ?? '', ENT_QUOTES); ?>" class="form-control rounded-3" placeholder="Paste the signing secret from your <?php echo strtoupper($gateway_name); ?> dashboard" />
                                            <div class="form-text small">Used to verify that webhook callbacks genuinely came from <?php echo strtoupper($gateway_name); ?>, not a forged request. Required for this gateway's webhook to accept payments.</div>
                                        </div>
                                        <?php
                                            // Beewave has no documented HMAC-header signing scheme, so its webhook
                                            // is verified via a shared secret appended to the URL itself (the only
                                            // scheme guaranteed to work regardless of what headers Beewave sends).
                                            $webhook_url_display = $payment_gateway_webhook_array[$gateway_name] ?? 'Not required — status is confirmed inside the app';
                                            if ($gateway_name === 'beewave' && !empty($get_gateway_details["webhook_secret"])) {
                                                $webhook_url_display .= '?secret=' . urlencode($get_gateway_details["webhook_secret"]);
                                            }
                                        ?>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold text-muted">WEBHOOK URL</label>
                                            <div class="input-group input-group-sm">
                                                <input type="text" value="<?php echo htmlspecialchars($webhook_url_display, ENT_QUOTES); ?>" class="form-control bg-light border-0" readonly />
                                                <button class="btn btn-outline-secondary border-0" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value).then(() => { this.title = 'Copied'; }).catch(() => { this.title = 'Select and copy the URL manually'; })" aria-label="Copy webhook URL"><i class="bi bi-clipboard"></i></button>
                                            </div>
                                            <?php if ($gateway_name === 'beewave' && empty($get_gateway_details["webhook_secret"])): ?>
                                                <div class="form-text small text-danger">Set a Webhook Secret above first, then copy this URL (it will include the secret) into Beewave's dashboard.</div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="mt-5 text-center">
                            <button name="update-gateway-details" type="submit" class="btn btn-primary btn-lg px-5 rounded-pill fw-bold shadow-sm">
                                <i class="bi bi-save2 me-2"></i>Save All Gateway Configurations
                            </button>
                        </div>
                    </form>
                </div>
            </div>

        </div>
      </div>
    </section>
        
    
    <script>
    // STANDALONE: initiatePayoutActivation and initiatePlisioActivation removed
    </script>



<?php bc_paid_otp_script(); bc_adm_foot(array("area" => "admin")); ?>
