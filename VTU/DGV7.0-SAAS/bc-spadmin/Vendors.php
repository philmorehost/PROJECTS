<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-spadmin-config.php");
    
    // §33/§9+§10: vendor account actions (activate / suspend / delete) and
    // vendor impersonation ("login as vendor") are POST + CSRF + step-up
    // only. Approvals and deletes need Security PIN + authenticator/email
    // code; suspending needs the PIN. A bare GET link can no longer do any
    // of this.
    $sec33_gate_ok = false;
    if (isset($_POST['sec33_send_code'])) {
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        try{$channels=bc_action_channels('sas_super_admin',$get_logged_spadmin_details);}catch(Throwable $e){$channels=['email'=>false];}
        $sec33_send_err = !empty($channels['email']) && function_exists('bc_stepup_send_email_otp')
            ? bc_stepup_send_email_otp(0, (string)$get_logged_spadmin_details['email'], (string)$get_logged_spadmin_details['email'], 'vendor_account_action', 'Vendor Account Action')
            : 'Verification is unavailable.';
        if(strtolower($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='xmlhttprequest'){
            header('Content-Type: application/json; charset=UTF-8');echo json_encode(['status'=>$sec33_send_err===''?'success':'error','message'=>$sec33_send_err===''?'SENT':$sec33_send_err]);exit;
        }
        $_SESSION["product_purchase_response"] = $sec33_send_err === '' ? "Verification code sent to your email." : "Error: $sec33_send_err";
        header("Location: /bc-spadmin/Vendors.php");
        exit();
    }
    if (isset($_POST['sec33_vendor_action'])) {
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $sec33_mode = (string)$_POST['sec33_vendor_action'];
        if (!in_array($sec33_mode, ['status', 'log', 'permanent'], true)) {
            http_response_code(400); exit('Invalid vendor action.');
        }
        $sec33_factor = (string)($_POST['sec_factor'] ?? '');
        $sec33_status = (string)($_POST['account-status'] ?? '');
        if ($sec33_mode === 'status' && $sec33_status === '2') {
            $sec33_input = ['pin' => (string)($_POST['sec_pin'] ?? ''), 'otp_code' => (string)($_POST['sec_factor'] ?? ''), 'totp_code' => (string)($_POST['sec_factor'] ?? '')];
        } else {
            $sec33_input = ['pin' => (string)($_POST['sec_pin'] ?? ''), 'otp_code' => $sec33_factor, 'totp_code' => $sec33_factor, 'factor_method'=>(string)($_POST['factor_method']??'auto')];
        }
        $sec33_err = function_exists('bc_stepup_spadmin_verify')
            ? bc_stepup_spadmin_verify($get_logged_spadmin_details, $sec33_input, 'vendor_account_action')
            : 'Verification is unavailable.';
        if ($sec33_err !== '') {
            $_SESSION["product_purchase_response"] = "Error: " . $sec33_err;
            header("Location: /bc-spadmin/Vendors.php");
            exit();
        }
        unset($_GET['account-status'], $_GET['account-log'], $_POST['permanent-delete-vendor']);
        $sec33_gate_ok = true;
        $GLOBALS['sec33_vendor_verified'] = true;
        if (function_exists('bc_sec_audit')) bc_sec_audit(0, 'spadmin', (string)$get_logged_spadmin_details['email'], 'vendor_' . $sec33_mode . '_action', 'vendor#' . (int)($_POST['account-id'] ?? $_POST['account-log'] ?? 0), $sec33_mode === 'status' ? ('status ' . $sec33_status) : ($sec33_mode === 'permanent' ? 'permanent delete' : 'impersonation login'));
        if ($sec33_mode === 'status') {
            $_GET['account-status'] = $_POST['account-status'] ?? '';
            $_GET['account-id'] = $_POST['account-id'] ?? '';
            $_GET['account-username'] = $_POST['account-username'] ?? '';
        } elseif ($sec33_mode === 'permanent') {
            $_POST['permanent-delete-vendor'] = '1';
        } else {
            $_GET['account-log'] = $_POST['account-log'] ?? '';
            $_GET['type'] = $_POST['type'] ?? '';
        }
    }
    if (!$sec33_gate_ok && (isset($_GET["account-status"]) || isset($_GET["account-log"]))) {
        $_SESSION["product_purchase_response"] = "Error: that action now needs the secure confirmation form (PIN + authenticator code).";
        header("Location: /bc-spadmin/Vendors.php");
        exit();
    }

    if(isset($_POST["permanent-delete-vendor"])){
        if (empty($GLOBALS['sec33_vendor_verified'])) {
            $_SESSION["product_purchase_response"] = "Error: permanent deletion needs the secure confirmation form (PIN + authenticator code).";
            header("Location: /bc-spadmin/Vendors.php");
            exit();
        }
        $account_id = (int)($_POST["account-id"] ?? 0);
        $v_q = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$account_id' LIMIT 1");
        $v_row = ($v_q && mysqli_num_rows($v_q) === 1) ? mysqli_fetch_assoc($v_q) : null;
        if (!$v_row) {
            $_SESSION["product_purchase_response"] = "Error: Vendor not found.";
            header("Location: /bc-spadmin/Vendors.php");
            exit();
        }
        $modNotes = array();
        $modWarnings = array();
        if (function_exists('bc_mod_apply_account_blocks')
            && (!empty($_POST['mod_block_domain']) || !empty($_POST['mod_block_ip_pool'])
                || trim((string)($_POST['mod_extra_domains'] ?? '')) !== ''
                || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '')) {
            $modRes = bc_mod_apply_account_blocks(
                $connection_server,
                0,
                'vendor',
                $v_row,
                array(
                    'block_domain' => !empty($_POST['mod_block_domain']) || trim((string)($_POST['mod_extra_domains'] ?? '')) !== '',
                    'allow_public_domain' => !empty($_POST['mod_allow_public_domain']),
                    'extra_domains' => (string)($_POST['mod_extra_domains'] ?? ''),
                    'block_ip_pool' => !empty($_POST['mod_block_ip_pool']) || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '',
                    'extra_cidrs' => (string)($_POST['mod_extra_cidrs'] ?? ''),
                    'reason' => (string)($_POST['mod_reason'] ?? ''),
                ),
                (string)($get_logged_spadmin_details['email'] ?? ''),
                (string)($_SERVER['REMOTE_ADDR'] ?? '')
            );
            $modNotes = $modRes['notes'] ?? array();
            $modWarnings = $modRes['warnings'] ?? array();
        }
        $delRes = function_exists('bc_mod_permanently_delete_vendor')
            ? bc_mod_permanently_delete_vendor($connection_server, $account_id, false)
            : array('ok' => (mysqli_query($connection_server, "DELETE FROM sas_vendors WHERE id='$account_id' LIMIT 1") && mysqli_affected_rows($connection_server) > 0));
        if (!empty($delRes['ok'])) {
            $msg = "Vendor " . ($v_row['email'] ?? ('#' . $account_id)) . " and all associated vendor/user data permanently deleted";
            if (!empty($modNotes)) $msg .= '. ' . implode('; ', $modNotes);
            if (!empty($modWarnings)) $msg .= ' (' . implode('; ', $modWarnings) . ')';
            $_SESSION["product_purchase_response"] = $msg;
        } else {
            $_SESSION["product_purchase_response"] = "Error: " . ($delRes['message'] ?? "Could not permanently delete vendor.");
        }
        header("Location: /bc-spadmin/Vendors.php");
        exit();
    }

    if(isset($_POST["mod-vendor-block"])){
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $account_id = (int)($_POST["account-id"] ?? 0);
        $v_q = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$account_id' LIMIT 1");
        $v_row = ($v_q && mysqli_num_rows($v_q) === 1) ? mysqli_fetch_assoc($v_q) : null;
        if (!$v_row) {
            $_SESSION["product_purchase_response"] = "Error: Vendor not found.";
        } elseif (function_exists('bc_mod_apply_account_blocks')) {
            $modRes = bc_mod_apply_account_blocks(
                $connection_server,
                0,
                'vendor',
                $v_row,
                array(
                    'block_domain' => !empty($_POST['mod_block_domain']) || trim((string)($_POST['mod_extra_domains'] ?? '')) !== '',
                    'allow_public_domain' => !empty($_POST['mod_allow_public_domain']),
                    'extra_domains' => (string)($_POST['mod_extra_domains'] ?? ''),
                    'block_ip_pool' => !empty($_POST['mod_block_ip_pool']) || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '',
                    'extra_cidrs' => (string)($_POST['mod_extra_cidrs'] ?? ''),
                    'reason' => (string)($_POST['mod_reason'] ?? ''),
                ),
                (string)($get_logged_spadmin_details['email'] ?? ''),
                (string)($_SERVER['REMOTE_ADDR'] ?? '')
            );
            $parts = array_merge($modRes['notes'] ?? array(), $modRes['warnings'] ?? array());
            $_SESSION["product_purchase_response"] = !empty($parts) ? implode('. ', $parts) : "No domain or IP pool selected.";
            if (function_exists('bc_sec_audit') && !empty($modRes['notes'])) {
                bc_sec_audit(0, 'spadmin', (string)$get_logged_spadmin_details['email'], 'vendor_moderation_block', 'vendor#' . $account_id, implode('; ', $modRes['notes']));
            }
        }
        header("Location: /bc-spadmin/Vendors.php");
        exit();
    }

    if(isset($_GET["account-status"])){
        $status = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-status"])));
        $account_user = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-username"])));
        $account_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-id"])));
        $statusArray = array(1, 2, 3);
        if(is_numeric($status)){
            if(in_array($status, $statusArray)){
            	$send_mail_to_admin = false;
            	$get_admin_details = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$account_id' LIMIT 1"));
            	
                if($status == 1){
                    $alter_user_account_details = alterVendor($account_id, "status", $status);
                    if($alter_user_account_details == "success"){
                    	$send_mail_to_admin = true;
                        $json_response_array = array("desc" => ucwords($account_user." account activated successfully"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        $json_response_array = array("desc" => ucwords($account_user." account cannot be activated"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }
                
                if($status == 2){
                    $alter_user_account_details = alterVendor($account_id, "status", $status);
                    if($alter_user_account_details == "success"){
                    	$send_mail_to_admin = true;
                        $json_response_array = array("desc" => ucwords($account_user." account deactivated successfully"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        $json_response_array = array("desc" => ucwords($account_user." account cannot be deactivated"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }

                if($status == 3){
                    if (function_exists('bc_mod_soft_delete_vendor')) {
                        $softVRes = bc_mod_soft_delete_vendor($connection_server, (int)$account_id);
                        $alter_user_account_details = !empty($softVRes['ok']) ? "success" : "failed";
                    } else {
                        $alter_user_account_details = alterVendor($account_id, "status", $status);
                    }
                    if($alter_user_account_details == "success"){
                    	$send_mail_to_admin = true;
                        $json_response_array = array("desc" => ucwords($account_user." account deleted successfully"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        $json_response_array = array("desc" => ucwords($account_user." account cannot be deleted"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }

                if ($send_mail_to_admin && $get_admin_details && in_array((int)$status, array(2, 3), true) && function_exists('bc_mod_apply_account_blocks')
                    && (!empty($_POST['mod_block_domain']) || !empty($_POST['mod_block_ip_pool'])
                        || trim((string)($_POST['mod_extra_domains'] ?? '')) !== ''
                        || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '')) {
                    $modRes = bc_mod_apply_account_blocks(
                        $connection_server,
                        0,
                        'vendor',
                        $get_admin_details,
                        array(
                            'block_domain' => !empty($_POST['mod_block_domain']) || trim((string)($_POST['mod_extra_domains'] ?? '')) !== '',
                            'allow_public_domain' => !empty($_POST['mod_allow_public_domain']),
                            'extra_domains' => (string)($_POST['mod_extra_domains'] ?? ''),
                            'block_ip_pool' => !empty($_POST['mod_block_ip_pool']) || trim((string)($_POST['mod_extra_cidrs'] ?? '')) !== '',
                            'extra_cidrs' => (string)($_POST['mod_extra_cidrs'] ?? ''),
                            'reason' => (string)($_POST['mod_reason'] ?? ''),
                        ),
                        (string)($get_logged_spadmin_details['email'] ?? ''),
                        (string)($_SERVER['REMOTE_ADDR'] ?? '')
                    );
                    $curDesc = (string)(json_decode($json_response_encode, true)['desc'] ?? '');
                    if (!empty($modRes['notes'])) $curDesc .= '. ' . implode('; ', $modRes['notes']);
                    if (!empty($modRes['warnings'])) $curDesc .= ' (' . implode('; ', $modRes['warnings']) . ')';
                    $json_response_encode = json_encode(array("desc" => $curDesc), true);
                }
                
                if($send_mail_to_admin == true){
                	// Email Beginning
                	$log_template_encoded_text_array = array("{firstname}" => $get_admin_details["firstname"], "{lastname}" => $get_admin_details["lastname"], "{account_status}" => accountStatus($status));
                	$raw_log_template_subject = getSuperAdminEmailTemplate('vendor-account-status','subject');
                	$raw_log_template_body = getSuperAdminEmailTemplate('vendor-account-status','body');
                	foreach($log_template_encoded_text_array as $array_key => $array_val){
                		$raw_log_template_subject = str_replace($array_key, $array_val, $raw_log_template_subject);
                		$raw_log_template_body = str_replace($array_key, $array_val, $raw_log_template_body);
                	}
                	sendSuperAdminEmail($get_admin_details["email"], $raw_log_template_subject, $raw_log_template_body);
                	// Email End
                }
            }else{
                //Invalid Status Code
                $json_response_array = array("desc" => "Invalid Status Code");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            //Non-numeric string
            $json_response_array = array("desc" => "Non-numeric string");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: /bc-spadmin/Vendors.php");
    }

    
    if(isset($_GET["account-log"])){
        $account_log = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-log"])));
        $type = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["type"] ?? '')));
        $json_response_encode = json_encode(['desc' => 'Processing...']);
        if(is_numeric($account_log)){
            if($account_log >= 1){
			    $get_logged_user_query = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='".$account_log."'");
                if(mysqli_num_rows($get_logged_user_query) == 1){
                    $get_user_info = mysqli_fetch_array($get_logged_user_query);
                    $_SESSION["vendor_email"] = $get_user_info["email"];
                    $_SESSION["admin_to_vendor_redirect_hostname"] = $get_user_info["website_url"];
                }else{
                    if(mysqli_num_rows($get_logged_user_query) < 1){
                        $json_response_array = array("desc" => "Error: Vendor not Exists");
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        if(mysqli_num_rows($get_logged_user_query) > 1){
                            $json_response_array = array("desc" => "Error: Duplicate Vendor Accounts");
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
        if(isset($_SESSION["admin_to_vendor_redirect_hostname"]) && ($_SESSION["admin_to_vendor_redirect_hostname"] == true)){
            $vendors_auth_email = $_SESSION["vendor_email"];
            $vendors_url = $_SESSION["admin_to_vendor_redirect_hostname"];
            // One-time, random, 2-minute token instead of base64(email:base64(password)): the old
            // value was the vendor's real password sitting in a URL (browser history, access logs,
            // proxies). Only a SHA-256 of this token is stored, and it is burned on first use.
            $vendor_row_q = mysqli_query($connection_server, "SELECT id FROM sas_vendors WHERE email='" . mysqli_real_escape_string($connection_server, $vendors_auth_email) . "' LIMIT 1");
            $vendor_row = ($vendor_row_q && mysqli_num_rows($vendor_row_q) === 1) ? mysqli_fetch_assoc($vendor_row_q) : null;
            $vendors_auth_text = '';
            if ($vendor_row) {
                $vendors_auth_text = bc_create_vendor_login_token((int)$vendor_row['id'], (string)($get_logged_spadmin_details['email'] ?? 'superadmin'));
            }
            //Unset Vendor Session
            unset($_SESSION["vendor_email"]);
            unset($_SESSION["vendor_pass"]);
            unset($_SESSION["admin_to_vendor_redirect_hostname"]);
            $type_manage_api = "";
            if($type == "manageapi"){
                $type_manage_api = "&&redirect=MarketPlace.php";
            }
            if ($vendors_auth_text === '') {
                $_SESSION["product_purchase_response"] = "Could not create a secure vendor login link. Please try again.";
                header("Location: /bc-spadmin/Vendors.php");
                exit();
            }
            header("Location: /bc-spadmin/Vendors.php?vendorUrl=".$vendors_url."&&vendorLogToken=".$vendors_auth_text.$type_manage_api);
        }else{
            header("Location: /bc-spadmin/Vendors.php");
        }
    }
    
    /*if(isset($_GET["api-status"])){
        $status = mysqli_real_escape_string($connection_server, trim($_GET["api-status"]));
        $api_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["api-id"])));
        $account_user = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-username"])));
        $account_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["account-id"])));
        $api_detail = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["api-detail"])));

        $statusArray = array(0, 1);
        if(is_numeric($status)){
            if(in_array($status, $statusArray)){
                if($status == 1){
                    $alter_user_account_details = alterAPI($account_id, $api_id, "status", $status);
                    if($alter_user_account_details == "success"){
                        $json_response_array = array("desc" => ucwords($account_user." ".$api_detail." api activated successfully"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        $json_response_array = array("desc" => ucwords($account_user." ".$api_detail." cannot be activated"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }
                
                if($status == 0){
                    $alter_user_account_details = alterAPI($account_id, $api_id, "status", $status);
                    if($alter_user_account_details == "success"){
                        $json_response_array = array("desc" => ucwords($account_user." ".$api_detail." deactivated successfully"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        $json_response_array = array("desc" => ucwords($account_user." ".$api_detail." cannot be deactivated"));
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }
            }else{
                //Invalid Status Code
                $json_response_array = array("desc" => "Invalid Status Code");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            //Non-numeric string
            $json_response_array = array("desc" => "Non-numeric string");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: /bc-spadmin/Vendors.php");
    }*/

    
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head('', array("area" => "spadmin"));
?>
<?php
    	//Redirect To Vendor Page
        $getVendorUrl = isset($_GET["vendorUrl"]) ? mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["vendorUrl"]))) : "";
    	$getVendorLogToken = isset($_GET["vendorLogToken"]) ? (string)$_GET["vendorLogToken"] : "";
        $getRedirectUrl = isset($_GET["redirect"]) ? mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["redirect"]))) : "";
    	
    	if(isset($_GET["vendorUrl"]) && !empty($getVendorUrl) && !empty($getVendorLogToken)){
            // Always open the vendor's admin over HTTPS.
            //  * This used to be a hard-coded "http://", so impersonating a vendor from the super admin
            //    dropped the whole vendor session onto plain http - mixed content on a site served over
            //    https, and the one-time logVendorAdmin token sent in the clear.
            //  * $getVendorUrl arrives in the query string, so only a bare host is accepted here: a scheme,
            //    a path or "user@host" left in it would let the link pick the destination of an
            //    authenticated window (open redirect).
            $vendor_host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', (string)$getVendorUrl);
            $vendor_host = trim((string)preg_replace('#[^A-Za-z0-9.\-:].*$#', '', $vendor_host), '.');
            $vendor_admin_url = '';
            // Nothing usable left (empty or garbage host): open nothing rather than "https:///bc-admin/...",
            // which the browser would resolve against the current host.
            if ($vendor_host !== '') {
                $vendor_admin_url = 'https://' . $vendor_host . '/bc-admin/Dashboard.php?logVendorToken=' . rawurlencode($getVendorLogToken);
                if(isset($_GET["redirect"]) && !empty($getRedirectUrl)){
                    $vendor_admin_url .= '&redirectAdminTo=' . rawurlencode($getRedirectUrl);
                }
            }
            if ($vendor_admin_url !== '') {
                // json_encode() keeps the URL safe inside the JS string literal (a raw quote in it previously
                // broke out of the string).
                echo '<script>	window.onload = function(){	window.open(' . json_encode($vendor_admin_url) . ',"_blank"); window.open("/bc-spadmin/Vendors.php","_self");	}	</script>';
            }
    	}
    ?>
<link href="../assets-2/vendor/quill/quill.snow.css" rel="stylesheet">
<link href="../assets-2/vendor/quill/quill.bubble.css" rel="stylesheet">
<?php bc_adm_sidebar(array("area" => "spadmin")); ?>
<?php bc_adm_topbar(array("area" => "spadmin", "title" => "VIEW  VENDORS", "crumb" => "Home / Vendors")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row">
        <div class="col-12">
            <?php
                $searchq = isset($_GET["searchq"]) ? trim(strip_tags($_GET["searchq"])) : "";
                $page_num = (isset($_GET["page"]) && is_numeric($_GET["page"]) && $_GET["page"] >= 1) ? (int)$_GET["page"] : 1;
                $limit = 20;
                $offset = ($page_num - 1) * $limit;

                $search_statement = "";
                $search_parameter = "";
                if(!empty($searchq)){
                    $search_esc = mysqli_real_escape_string($connection_server, $searchq);
                    $search_statement = " AND (email LIKE '%$search_esc%' OR phone_number LIKE '%$search_esc%' OR firstname LIKE '%$search_esc%' OR lastname LIKE '%$search_esc%' OR website_url LIKE '%$search_esc%')";
                    $search_parameter = "searchq=".urlencode($searchq)."&";
                }

                $get_active_user_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE status='1' $search_statement ORDER BY reg_date DESC LIMIT $limit OFFSET $offset");
                $get_inactive_user_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE (status='2' OR status='0') $search_statement ORDER BY reg_date DESC LIMIT $limit OFFSET $offset");
                $get_deleted_user_details = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE status='3' $search_statement ORDER BY reg_date DESC LIMIT $limit OFFSET $offset");
            ?>

            <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                <div class="card-header bg-white py-4 border-0">
                    <div class="row align-items-center g-3">
                        <div class="col-md-6">
                            <h5 class="fw-bold mb-0 text-primary">Vendor Directory</h5>
                            <p class="text-muted small mb-0">Manage all sub-vendors and their site configurations</p>
                        </div>
                        <div class="col-md-6">
                            <form method="get" action="Vendors.php" class="d-flex gap-2 justify-content-md-end">
                                <input name="searchq" type="text" value="<?php echo $searchq; ?>" placeholder="Email, Name, URL..." class="form-control" style="max-width: 250px;" />
                                <button type="submit" class="btn btn-primary px-4 fw-bold">Filter</button>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="card-body p-4">
                    <!-- Active Vendors -->
                    <div class="mb-5">
                        <h6 class="fw-bold mb-3 text-success d-flex align-items-center"><i class="bi bi-check-circle-fill me-2"></i>Active Vendors</h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle border rounded-3 overflow-hidden">
                                <thead class="bg-light">
                                    <tr class="small text-uppercase text-muted">
                                        <th class="ps-3">Vendor</th><th>URL</th><th>Financials</th><th>Security</th><th>Joined</th><th class="text-end pe-3">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php while($user = mysqli_fetch_assoc($get_active_user_details)): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="d-flex align-items-center">
                                                <div class="bg-primary bg-opacity-10 text-dark-primary rounded-circle p-2 me-3 fw-bold small"><?php echo htmlspecialchars((string)strtoupper(substr((string)$user['firstname'],0,1).substr((string)$user['lastname'],0,1)), ENT_QUOTES, 'UTF-8'); ?></div>
                                                <div>
                                                    <div class="fw-bold text-dark mb-0"><?php echo htmlspecialchars((string)($user['firstname'].' '.$user['lastname']), ENT_QUOTES, 'UTF-8'); ?></div>
                                                    <div class="small text-muted"><?php echo htmlspecialchars((string)$user['email'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-column">
                                                <a href="//<?php echo htmlspecialchars((string)(function_exists('bc_clean_vendor_domain') ? bc_clean_vendor_domain((string)$user['website_url']) : $user['website_url']), ENT_QUOTES, 'UTF-8'); ?>" target="_blank" class="small text-decoration-none"><i class="bi bi-link-45deg me-1"></i>Site: <?php echo htmlspecialchars((string)$user['website_url'], ENT_QUOTES, 'UTF-8'); ?></a>
                                                <?php if(!empty($user['access_hash'])): ?>
                                                    <?php $vendor_portal_url = bc_temporary_vendor_portal_url($user['access_hash']); ?>
                                                    <?php if($vendor_portal_url !== ''): ?>
                                                        <a href="<?php echo htmlspecialchars($vendor_portal_url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" class="extra-small text-primary mt-1 fw-bold"><i class="bi bi-shield-lock me-1"></i>Secure Portal</a>
                                                    <?php else: ?><span class="extra-small text-muted mt-1">Configure a temporary vendor domain to enable portal access.</span><?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-bold">₦<?php echo number_format($user['balance'],2); ?></div>
                                            <div class="small text-muted"><?php echo htmlspecialchars((string)$user['phone_number'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td>
                                            <?php if(!empty($user['bvn'])): ?>
                                                <span class="badge bg-success bg-opacity-10 text-success border me-1" title="Submitted"><i class="bi bi-check-circle-fill me-1"></i>BVN</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger bg-opacity-10 text-danger border me-1" title="Not Submitted"><i class="bi bi-x-circle-fill me-1"></i>BVN</span>
                                            <?php endif; ?>

                                            <?php if(!empty($user['nin'])): ?>
                                                <span class="badge bg-success bg-opacity-10 text-success border" title="Submitted"><i class="bi bi-check-circle-fill me-1"></i>NIN</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger bg-opacity-10 text-danger border" title="Not Submitted"><i class="bi bi-x-circle-fill me-1"></i>NIN</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small">
                                            <div class="text-muted"><?php echo date('M d, Y', strtotime($user['reg_date'])); ?></div>
                                            <?php
                                            $expired = ($user['expiry_date'] && strtotime($user['expiry_date']) < time());
                                            if($expired): ?>
                                                <span class="badge bg-danger rounded-pill mt-1" style="font-size: 10px;">EXPIRED</span>
                                            <?php else: ?>
                                                <span class="badge bg-light text-dark border rounded-pill mt-1" style="font-size: 10px;">Expires: <?php echo htmlspecialchars((string)($user['expiry_date'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end pe-3">
                                            <div class="btn-group btn-group-sm">
                                                <a href="VendorEdit.php?vendorID=<?php echo (int)$user['id']; ?>" class="btn btn-outline-primary" title="Edit"><i class="bi bi-pencil"></i></a>
                                                <button onclick="loginVendorAccount('<?php echo (int)$user['id']; ?>', '<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-warning" title="Login"><i class="bi bi-box-arrow-in-right"></i></button>
                                                <a href="ManageVendorSubscription.php?id=<?php echo (int)$user['id']; ?>" class="btn btn-outline-info" title="Billing"><i class="bi bi-credit-card"></i></a>
                                                <button onclick="updateVendorAccountStatus('2','<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-danger" title="Suspend"><i class="bi bi-slash-circle"></i></button>
                                                <button onclick="updateVendorAccountStatus('3','<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-secondary" title="Delete (Archive)"><i class="bi bi-trash"></i></button>
                                                <button onclick="permanentlyDeleteVendor('<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-dark" title="Permanently Delete"><i class="bi bi-x-octagon-fill"></i></button>
                                                <button onclick="openVendorModerationModal('<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>','<?php echo htmlspecialchars(addslashes((string)$user['website_url']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-danger" title="Block Domain / IP Pool"><i class="bi bi-shield-slash"></i></button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Suspended Vendors -->
                    <div class="mb-5">
                        <h6 class="fw-bold mb-3 text-warning d-flex align-items-center"><i class="bi bi-slash-circle-fill me-2"></i>Suspended / Inactive Vendors</h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle border rounded-3 overflow-hidden">
                                <thead class="bg-light">
                                    <tr class="small text-uppercase text-muted">
                                        <th class="ps-3">Vendor</th><th>URL</th><th>Status</th><th>Expiry</th><th class="text-end pe-3">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php while($user = mysqli_fetch_assoc($get_inactive_user_details)): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-bold text-dark mb-0"><?php echo htmlspecialchars((string)($user['firstname'].' '.$user['lastname']), ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="small text-muted"><?php echo htmlspecialchars((string)$user['email'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-column">
                                                <div class="small fw-bold"><?php echo htmlspecialchars((string)$user['website_url'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php if(!empty($user['access_hash'])): ?>
                                                    <?php $vendor_portal_url = bc_temporary_vendor_portal_url($user['access_hash']); ?>
                                                    <?php if($vendor_portal_url !== ''): ?>
                                                        <a href="<?php echo htmlspecialchars($vendor_portal_url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" class="extra-small text-primary mt-1 fw-bold"><i class="bi bi-shield-lock me-1"></i>Secure Portal</a>
                                                    <?php else: ?><span class="extra-small text-muted mt-1">Configure a temporary vendor domain to enable portal access.</span><?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if($user['status'] == 0): ?>
                                                <span class="badge bg-danger bg-opacity-10 text-danger border">Expired/Locked</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning bg-opacity-10 text-warning border">Suspended</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small"><?php echo htmlspecialchars((string)($user['expiry_date'] ?? 'N/A'), ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="text-end pe-3">
                                            <div class="btn-group btn-group-sm">
                                                <a href="VendorEdit.php?vendorID=<?php echo (int)$user['id']; ?>" class="btn btn-outline-primary" title="Edit/Renew"><i class="bi bi-pencil"></i></a>
                                                <button onclick="updateVendorAccountStatus('1','<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-success" title="Activate"><i class="bi bi-check-circle"></i></button>
                                                <button onclick="updateVendorAccountStatus('3','<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-secondary" title="Delete (Archive)"><i class="bi bi-trash"></i></button>
                                                <button onclick="permanentlyDeleteVendor('<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-dark" title="Permanently Delete"><i class="bi bi-x-octagon-fill"></i></button>
                                                <button onclick="openVendorModerationModal('<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>','<?php echo htmlspecialchars(addslashes((string)$user['website_url']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-danger" title="Block Domain / IP Pool"><i class="bi bi-shield-slash"></i></button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                    <?php if(mysqli_num_rows($get_inactive_user_details) == 0): ?>
                                        <tr><td colspan="5" class="text-center py-4 text-muted small">No suspended vendors found</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Deleted Vendors -->
                    <div>
                        <h6 class="fw-bold mb-3 text-danger d-flex align-items-center"><i class="bi bi-trash-fill me-2"></i>Deleted Vendors</h6>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle border rounded-3 overflow-hidden">
                                <thead class="bg-light">
                                    <tr class="small text-uppercase text-muted">
                                        <th class="ps-3">Vendor</th><th>URL</th><th>Deleted On</th><th class="text-end pe-3">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php while($user = mysqli_fetch_assoc($get_deleted_user_details)): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-bold text-dark mb-0"><?php echo htmlspecialchars((string)($user['firstname'].' '.$user['lastname']), ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="small text-muted"><?php echo htmlspecialchars((string)$user['email'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-column">
                                                <div class="small fw-bold"><?php echo htmlspecialchars((string)$user['website_url'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php if(!empty($user['access_hash'])): ?>
                                                    <?php $vendor_portal_url = bc_temporary_vendor_portal_url($user['access_hash']); ?>
                                                    <?php if($vendor_portal_url !== ''): ?>
                                                        <a href="<?php echo htmlspecialchars($vendor_portal_url, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" class="extra-small text-primary mt-1 fw-bold"><i class="bi bi-shield-lock me-1"></i>Secure Portal</a>
                                                    <?php else: ?><span class="extra-small text-muted mt-1">Configure a temporary vendor domain to enable portal access.</span><?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="small text-muted"><?php echo htmlspecialchars((string)$user['reg_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="text-end pe-3">
                                            <div class="btn-group btn-group-sm">
                                                <button onclick="updateVendorAccountStatus('1','<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-success" title="Restore"><i class="bi bi-arrow-counterclockwise me-1"></i>Restore</button>
                                                <button onclick="permanentlyDeleteVendor('<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-danger" title="Permanently Delete"><i class="bi bi-x-octagon-fill me-1"></i>Delete Forever</button>
                                                <button onclick="openVendorModerationModal('<?php echo (int)$user['id']; ?>','<?php echo htmlspecialchars(addslashes((string)$user['email']), ENT_QUOTES, 'UTF-8'); ?>','<?php echo htmlspecialchars(addslashes((string)$user['website_url']), ENT_QUOTES, 'UTF-8'); ?>')" class="btn btn-outline-dark" title="Block Domain / IP Pool"><i class="bi bi-shield-slash"></i></button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endwhile; ?>
                                    <?php if(mysqli_num_rows($get_deleted_user_details) == 0): ?>
                                        <tr><td colspan="4" class="text-center py-4 text-muted small">No deleted vendors found</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="card-footer bg-white py-4 border-0 text-center">
                    <div class="d-flex justify-content-center gap-2">
                        <?php if($page_num > 1): ?>
                        <a href="Vendors.php?<?php echo $search_parameter; ?>page=<?php echo ($page_num - 1); ?>" class="btn btn-outline-primary btn-sm px-4 rounded-pill">Previous Page</a>
                        <?php endif; ?>
                        <a href="Vendors.php?<?php echo $search_parameter; ?>page=<?php echo ($page_num + 1); ?>" class="btn btn-primary btn-sm px-4 rounded-pill shadow-sm">Next Page</a>
                    </div>
                </div>
            </div>
        </div>
      </div>
    </section>

    
    

    <!-- §33: step-up confirmation for vendor account actions -->
    <div class="modal fade" id="sec33VendorModal" tabindex="-1" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content rounded-4 border-0">
          <div class="modal-header border-0"><h5 class="modal-title fw-bold" id="sec33VendorModalTitle">Confirm action</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
          <div class="modal-body">
            <?php echo function_exists('bc_csrf_field') ? bc_csrf_field() : ''; ?>
            <input type="hidden" name="sec33_vendor_action" id="sec33Mode" value="status">
            <input type="hidden" name="account-status" id="sec33Status" value="">
            <input type="hidden" name="account-id" id="sec33Id" value="">
            <input type="hidden" name="account-username" id="sec33User" value="">
            <input type="hidden" name="account-log" id="sec33Log" value="">
            <input type="hidden" name="type" id="sec33Type" value="">
            <p class="text-muted small" id="sec33VendorModalText"></p>
            <div class="mb-3"><label class="form-label small fw-bold text-muted">SECURITY PIN</label><input type="password" name="sec_pin" class="form-control rounded-3" required autocomplete="off"></div>
            <div class="mb-1"><label class="form-label small fw-bold text-muted">AUTHENTICATOR / EMAIL CODE <span class="fw-normal">(not needed to suspend)</span></label><input name="sec_factor" class="form-control rounded-3" placeholder="6-digit code"></div>
            <select name="factor_method" class="form-select"><option value="auto">Policy default</option><option value="email">Email OTP</option><option value="google">Google Authenticator</option></select><button type="button" data-security-send="sec33_send_code" class="btn btn-link btn-sm p-0">Send code</button><p data-wallet-status role="status" aria-live="polite"></p>
            <div id="sec33VendorModWrap" class="border rounded-3 p-3 bg-light mt-3 d-none">
              <div class="small fw-bold text-dark mb-2">Optional Platform-Wide Abuse Moderation</div>
              <div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="mod_block_domain" value="1" id="vModBlkDom"><label class="form-check-label small fw-semibold" for="vModBlkDom">Block vendor email &amp; website domain(s)</label></div>
              <div class="form-check mb-2 ms-3"><input class="form-check-input" type="checkbox" name="mod_allow_public_domain" value="1" id="vModAllowPub"><label class="form-check-label small" for="vModAllowPub">Allow blocking even if email uses a public provider</label></div>
              <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="mod_block_ip_pool" value="1" id="vModBlkPool"><label class="form-check-label small fw-semibold" for="vModBlkPool">Block detected vendor IP pool (/24 IPv4 / /64 IPv6 CIDR)</label></div>
              <input type="text" name="mod_extra_domains" class="form-control form-control-sm mb-2" placeholder="Extra domain(s), comma-separated (optional)">
              <input type="text" name="mod_extra_cidrs" class="form-control form-control-sm mb-2" placeholder="Extra IP / CIDR pool (optional, e.g. 198.51.100.0/24)">
              <input type="text" name="mod_reason" class="form-control form-control-sm" placeholder="Reason (optional)">
            </div>
          </div>
          <div class="modal-footer border-0"><button type="button" class="btn btn-outline-secondary rounded-pill" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger rounded-pill px-4 fw-bold" id="sec33VendorModalBtn">Confirm</button></div>
        </form>
      </div>
    </div>
    <script>
    function sec33OpenVendorModal(mode, status, id, email, title, text, btn, type) {
        document.getElementById('sec33Mode').value = mode;
        document.getElementById('sec33Status').value = status || '';
        document.getElementById('sec33Id').value = id || '';
        document.getElementById('sec33User').value = email || '';
        document.getElementById('sec33Log').value = mode === 'log' ? (id || '') : '';
        document.getElementById('sec33Type').value = type || '';
        document.getElementById('sec33VendorModalTitle').textContent = title;
        document.getElementById('sec33VendorModalText').textContent = text;
        document.getElementById('sec33VendorModalBtn').textContent = btn;
        const modWrap = document.getElementById('sec33VendorModWrap');
        if (modWrap) {
            const showMod = (mode === 'permanent' || (mode === 'status' && (String(status) === '2' || String(status) === '3')));
            modWrap.classList.toggle('d-none', !showMod);
            ['vModBlkDom', 'vModAllowPub', 'vModBlkPool'].forEach(function (cid) {
                const el = document.getElementById(cid);
                if (el) el.checked = false;
            });
        }
        new bootstrap.Modal(document.getElementById('sec33VendorModal')).show();
    }
    </script>

    <script>
    const BC_VENDOR_CSRF = '<?php echo function_exists("bc_generate_csrf_token") ? htmlspecialchars(bc_generate_csrf_token(), ENT_QUOTES, "UTF-8") : ""; ?>';
    function permanentlyDeleteVendor(id, email) {
        Swal.fire({
            title: 'PERMANENTLY Delete Vendor?',
            text: `This will permanently delete ${email}, all its users, transactions, and vendor data! This cannot be undone.`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, delete forever',
            confirmButtonColor: '#dc3545',
            cancelButtonColor: '#6c757d'
        }).then((result) => {
            if (result.isConfirmed) {
                sec33OpenVendorModal('permanent', '', id, email, 'Permanently delete vendor?', `This will erase ${email} and all of its storefront/user records forever. Enter Security PIN + verification code.`, 'Delete Forever');
            }
        });
    }

    function openVendorModerationModal(id, email, websiteUrl) {
        const emailDom = (email && email.indexOf('@') !== -1) ? email.split('@').pop().toLowerCase() : '';
        const siteDom = (websiteUrl || '').replace(/^[a-z]+:\/\//i, '').split('/')[0].split(':')[0].replace(/^www\./i, '');
        Swal.fire({
            title: 'Platform Block for Vendor ' + email,
            html: `<div class="text-start small">
                <p class="text-muted mb-2">Platform-wide blocks restrict access for both the vendor panel and storefront users.</p>
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="spv-blk-dom" checked><label class="form-check-label fw-bold" for="spv-blk-dom">Block vendor email &amp; site domains (${[emailDom, siteDom].filter(Boolean).join(', ') || 'none'})</label></div>
                <div class="form-check mb-2 ms-3"><input class="form-check-input" type="checkbox" id="spv-allow-pub"><label class="form-check-label" for="spv-allow-pub">Allow blocking even if email uses a public provider</label></div>
                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="spv-blk-pool" checked><label class="form-check-label fw-bold" for="spv-blk-pool">Block detected IP pool (/24 IPv4 / /64 IPv6 CIDR)</label></div>
                <label class="form-label fw-bold mt-2">Extra Domain(s) (optional)</label>
                <input id="spv-extra-dom" class="form-control form-control-sm mb-2" placeholder="e.g. badvendor.com">
                <label class="form-label fw-bold">Extra IP / CIDR Pool (optional)</label>
                <input id="spv-extra-cidr" class="form-control form-control-sm mb-2" placeholder="e.g. 198.51.100.0/24">
                <label class="form-label fw-bold">Reason (optional)</label>
                <input id="spv-mod-reason" class="form-control form-control-sm" placeholder="Platform abuse / fraud">
            </div>`,
            showCancelButton: true,
            confirmButtonText: 'Apply Platform Block',
            confirmButtonColor: '#dc3545',
            preConfirm: () => ({
                blockDomain: document.getElementById('spv-blk-dom').checked ? '1' : '',
                allowPublic: document.getElementById('spv-allow-pub').checked ? '1' : '',
                blockPool: document.getElementById('spv-blk-pool').checked ? '1' : '',
                extraDomains: document.getElementById('spv-extra-dom').value.trim(),
                extraCidrs: document.getElementById('spv-extra-cidr').value.trim(),
                reason: document.getElementById('spv-mod-reason').value.trim()
            })
        }).then((result) => {
            if (!result.isConfirmed) return;
            const d = result.value;
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'Vendors.php';
            const fields = {
                '_csrf_token': BC_VENDOR_CSRF,
                'mod-vendor-block': '1',
                'account-id': id,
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
    function loginVendorAccount(id, email) {
        Swal.fire({
            title: 'Login as Vendor?',
            text: `You will be logged into ${email}'s dashboard in a new tab.`,
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Login',
            confirmButtonColor: '#ffc107',
            cancelButtonColor: '#6c757d'
        }).then((result) => {
            if (result.isConfirmed) {
                sec33OpenVendorModal('log', '', id, email, 'Login as vendor?', `You will be logged into ${email}'s dashboard. This needs your PIN + authenticator code and is audited.`, 'Login as vendor');
            }
        });
    }

    function updateVendorAccountStatus(status, id, email) {
        const actions = {
            '1': { title: 'Activate Vendor?', text: `Restore ${email}'s access?`, color: '#198754', btn: 'Activate' },
            '2': { title: 'Suspend Vendor?', text: `Lock ${email}'s access temporarily?`, color: '#dc3545', btn: 'Suspend' },
            '3': { title: 'Delete Vendor?', text: `Are you sure? This is irreversible!`, color: '#000', btn: 'Delete' }
        };
        const config = actions[status];

        Swal.fire({
            title: config.title,
            text: config.text,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: config.btn,
            confirmButtonColor: config.color,
            cancelButtonColor: '#6c757d'
        }).then((result) => {
            if (result.isConfirmed) {
                sec33OpenVendorModal('status', status, id, email, config.title, config.text + ' This needs your Security PIN (plus an authenticator code to activate or delete) and is audited.', config.btn);
            }
        });
    }
    </script>


<script src="../asset/bc-admin-wallet.js" defer></script>
<?php bc_adm_foot(array("area" => "spadmin")); ?>
