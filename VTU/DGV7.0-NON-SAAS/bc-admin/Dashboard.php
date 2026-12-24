<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-admin-config.php");

    // Edition marker (this file is shared byte-for-byte between the trees):
    // a standalone install has no platform wallet to fund, so its hero drops
    // the Add Funds CTA and the SAAS add-on store.
    if (!function_exists("bc_is_saas_edition") && is_file(__DIR__ . "/../func/bc-edition.php")) include_once(__DIR__ . "/../func/bc-edition.php");
    $bc_is_saas_ed = function_exists("bc_is_saas_edition") ? bc_is_saas_edition() : true;
    
    $select_vendor_super_admin_status_message = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_status_messages");
    if(mysqli_num_rows($select_vendor_super_admin_status_message) == 1){
    	$get_vendor_super_admin_status_message = mysqli_fetch_array($select_vendor_super_admin_status_message);
    	if(!isset($_SESSION["product_purchase_response"]) && isset($_SESSION["admin_session"])){
    		$vendor_super_admin_status_message_template_encoded_text_array = array("{firstname}" => $get_logged_admin_details["firstname"]);
    		foreach($vendor_super_admin_status_message_template_encoded_text_array as $array_key => $array_val){
    			$vendor_super_admin_status_message_template_text = str_replace($array_key, $array_val, $get_vendor_super_admin_status_message["message"]);
    		}
    		$_SESSION["product_purchase_response"] = str_replace("\n","<br/>",$vendor_super_admin_status_message_template_text);
    	}
    }
    
    if(isset($_POST["buy-addon"])){
        $addon_key = mysqli_real_escape_string($connection_server, trim($_POST["addon-key"]));
        $addon_config = [
            'apk' => ['price_opt' => 'apk_development_price', 'col' => 'apk_ordered', 'label' => 'Android APK'],
            'ios' => ['price_opt' => 'ios_development_price', 'col' => 'ios_ordered', 'label' => 'iOS App'],
            'playstore' => ['price_opt' => 'playstore_listing_price', 'col' => 'playstore_ordered', 'label' => 'Play Store Listing'],
            'sms_bridge' => ['price_opt' => 'sms_bridge_price', 'col' => 'sms_bridge_ordered', 'label' => 'PrintHub APP APK']
        ];

        if(isset($addon_config[$addon_key])){
            $conf = $addon_config[$addon_key];
            if($get_logged_admin_details[$conf['col']] == 0){
                $price = (float)getSuperAdminOption($conf['price_opt'], '0');
                if($get_logged_admin_details['balance'] >= $price){
                    $ref = "ADDON_".time().rand(10,99);
                    $desc = "Order for " . $conf['label'] . " (One-Off)";
                    $charge = chargeVendor("debit", $addon_key."_order", $conf['label'], $ref, $price, $price, $desc, $_SERVER["HTTP_HOST"], 1);
                    if($charge === "success"){
                        mysqli_query($connection_server, "UPDATE sas_vendors SET ".$conf['col']." = 1 WHERE id='".$get_logged_admin_details['id']."'");

                        // Optimization: Clear Super Admin dashboard cache so they see the new revenue
                        mysqli_query($connection_server, "DELETE FROM sas_dashboard_cache WHERE vendor_id=0 AND cache_key='platform_stats'");

                        // Notify Super Admin
                        $get_spadmin = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT email FROM sas_super_admin LIMIT 1"));
                        $sa_email = $get_spadmin['email'] ?? 'admin@philmorecodes.com';
                        sendVendorEmail($sa_email, "URGENT: New Addon Order - ".$conf['label'], "Dear Super Admin,<br><br>Vendor <b>".$get_logged_admin_details['email']."</b> has ordered the <b>".$conf['label']."</b> add-on.<br><br>Please check the Vendor Edit page to process this order.");

                        $_SESSION["product_purchase_response"] = $conf['label']." ordered successfully!";
                    } else {
                        $_SESSION["product_purchase_response"] = "Failed to process payment. Please try again.";
                    }
                } else {
                    $_SESSION["product_purchase_response"] = "Insufficient balance to order this addon.";
                }
            } else {
                $_SESSION["product_purchase_response"] = "You have already ordered this addon.";
            }
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }

    if(isset($_POST["pay-bill"])){
        $purchase_method = "web";
        $purchase_method = strtoupper($purchase_method);
        $purchase_method_array = array("WEB");
        
        if(in_array($purchase_method, $purchase_method_array)){
            if($purchase_method === "WEB"){
                $bill_id = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["bill-id"]))));
            }
            
            if(!empty($bill_id)){
                if(is_numeric($bill_id)){
                    $get_bill_details = mysqli_query($connection_server, "SELECT * FROM sas_vendor_billings WHERE id='".$bill_id."'");
                    if(mysqli_num_rows($get_bill_details) == 1){
                    	$check_if_bill_is_paid = mysqli_query($connection_server, "SELECT * FROM sas_vendor_paid_bills WHERE vendor_id='".$get_logged_admin_details["id"]."' && bill_id='".$bill_id."'");
                    	if(mysqli_num_rows($check_if_bill_is_paid) == 0){
                        	$bill_amount = mysqli_fetch_array($get_bill_details);
                        	if(!empty($bill_amount["amount"]) && is_numeric($bill_amount["amount"]) && ($bill_amount["amount"] > 0)){
                            	if(!empty(vendorBalance(1)) && is_numeric(vendorBalance(1)) && (vendorBalance(1) > 0)){
                                	$amount = $bill_amount["amount"];
                                	$discounted_amount = $amount;
                                	$type_alternative = ucwords($bill_amount["bill_type"]);
                                	$reference = substr(str_shuffle("12345678901234567890"), 0, 15);
                                	$description = ucwords(checkTextEmpty($bill_amount["description"])." - Bill charges");
                                	$status = 1;
                                
                                	$debit_vendor = chargeVendor("debit", $bill_amount["bill_type"], $type_alternative, $reference, $amount, $discounted_amount, $description, $_SERVER["HTTP_HOST"], $status);
                                	if($debit_vendor === "success"){
                                    	$add_vendor_paid_bill_details = mysqli_query($connection_server, "INSERT INTO sas_vendor_paid_bills (vendor_id, bill_id, bill_type, description, amount, starting_date, ending_date) VALUES ('".$get_logged_admin_details["id"]."', '".$bill_amount["id"]."', '".$bill_amount["bill_type"]."', '".$bill_amount["description"]."', '$amount', '".$bill_amount["starting_date"]."','".$bill_amount["ending_date"]."')");
                                    	if($add_vendor_paid_bill_details == true){
                                        	//Account ... Bill Successfully
                                        	$json_response_array = array("desc" => "Account ".ucwords($bill_amount["bill_type"])." Bill Successfully");
                                        	$json_response_encode = json_encode($json_response_array,true);
                                    	}else{
                                        	$reference_2 = substr(str_shuffle("12345678901234567890"), 0, 15);
                                        	chargeVendor("credit", $bill_amount["bill_type"], "Refund", $reference_2, $amount, $discounted_amount, "Refund for Ref:<i>'$reference'</i>", $_SERVER["HTTP_HOST"], "1");
                                        	//Bill Failed, Contact Admin
                                        	$json_response_array = array("desc" => "Bill Failed, Contact Admin");
                                        	$json_response_encode = json_encode($json_response_array,true);
                                    	}
                                	}else{
                                    	//Insufficient Fund
                                    	$json_response_array = array("desc" => "Insufficient Fund");
                                    	$json_response_encode = json_encode($json_response_array,true);
                                	}
                            	}else{
                                	//Balance is LOW
                                	$json_response_array = array("desc" => "Balance is LOW");
                                	$json_response_encode = json_encode($json_response_array,true);
                            	}
                        	}else{
                            	//Pricing Error, Contact Admin
                            	$json_response_array = array("desc" => "Pricing Error, Contact Admin");
                            	$json_response_encode = json_encode($json_response_array,true);
                        	}
                        }else{
                        	//Bill Has Already Been Paid
                        	$json_response_array = array("desc" => "Bill Has Already Been Paid");
                        	$json_response_encode = json_encode($json_response_array,true);
                        }
                    }else{
                        //Error: Billing Details Not Exists, Contact Admin
                        $json_response_array = array("desc" => "Error: Billing Details Not Exists, Contact Admin");
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }else{
                    //Non-numeric Bill ID
                    $json_response_array = array("desc" => "Non-numeric Bill ID");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                //Bill Field Empty
                $json_response_array = array("desc" => "Bill Field Empty");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }

	// Virtual bank account creation/sync is handled asynchronously via ajax-sync-vendor-accounts.php
	// so Dashboard.php never blocks on external Monnify/Payvessel/PayHub HTTP calls during page render.
	$dash_virtual_banks_cache = $bc_is_saas_ed ? getVendorVirtualBank() : array();
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php"); bc_adm_head("Dashboard | " . $get_all_super_admin_site_details["site_title"]); ?>
<style>
    /* Dashboard — fintech redesign v4 (2026-11): DataGifting DGV7.0 command center +
       bento cards + glass KPIs on admin shell tokens. Queries, handlers & JS contracts unchanged. */
    .ad2-stack { display: flex; flex-direction: column; gap: 22px; }
    .ad2-alerts { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 14px; }
    .ad2-alert {
        display: flex; align-items: center; justify-content: space-between; gap: 14px;
        border-radius: 18px; padding: 14px 18px; border: 1px solid var(--line);
        background: var(--surface); box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 8px 20px -10px rgba(15,23,42,.08);
    }
    .ad2-alert--warn { border-left: 4px solid var(--warn); }
    .ad2-alert--info { border-left: 4px solid #2563eb; }
    .ad2-alert__title { margin: 0; font-size: .86rem; font-weight: 800; color: var(--ink); }
    .ad2-alert__sub { margin: 2px 0 0; font-size: .75rem; color: var(--muted); }
    .ad2-alert__cta {
        display: inline-flex; align-items: center; padding: 7px 14px; border-radius: 999px;
        font-size: .74rem; font-weight: 700; text-decoration: none; white-space: nowrap;
        background: #2563eb; color: #fff !important;
    }
    .ad2-alert--warn .ad2-alert__cta { background: #d97706; }

    /* Hero Command Banner */
    .ad2-hero {
        position: relative; overflow: hidden; color: #fff; border-radius: 24px;
        padding: 28px 30px; isolation: isolate;
        background-color: #0b1630;
        background-image:
            radial-gradient(at 0% 0%, rgba(30, 58, 138, .74) 0px, transparent 52%),
            radial-gradient(at 88% 12%, rgba(37, 99, 235, .66) 0px, transparent 48%),
            radial-gradient(at 100% 100%, rgba(29, 78, 216, .56) 0px, transparent 55%),
            radial-gradient(at 20% 100%, rgba(15, 23, 42, .95) 0px, transparent 60%);
        border: 1px solid rgba(255,255,255,.10);
        box-shadow: 0 20px 45px -15px rgba(15, 23, 42, .45);
    }
    .ad2-hero::before {
        content: ""; position: absolute; inset: 0; z-index: -1; opacity: .45; pointer-events: none;
        background-image: radial-gradient(rgba(255, 255, 255, .13) 1px, transparent 1px);
        background-size: 20px 20px;
    }
    .ad2-hero::after {
        content: ""; position: absolute; z-index: -1; width: 290px; height: 290px; right: 18%; top: -110px;
        border-radius: 50%; filter: blur(48px); pointer-events: none;
        background: rgba(59, 130, 246, .26);
    }
    .ad2-hero__orb {
        position: absolute; z-index: -1; width: 280px; height: 280px; left: -50px; bottom: -110px;
        border-radius: 50%; filter: blur(48px); pointer-events: none;
        background: rgba(99, 102, 241, .24);
    }
    .ad2-hero__grid {
        position: relative; z-index: 2;
        display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 28px; align-items: center;
    }
    .ad2-hero__left { display: flex; flex-direction: column; gap: 18px; min-width: 0; }
    .ad2-eyebrow {
        display: inline-flex; align-items: center; gap: 8px;
        font-size: 11px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase;
        color: rgba(191, 219, 254, .92);
    }
    .ad2-live {
        width: 9px; height: 9px; border-radius: 50%; background: #34d399;
        box-shadow: 0 0 0 0 rgba(52,211,153,.6); animation: ad2-pulse 2.2s infinite; flex-shrink: 0;
    }
    @keyframes ad2-pulse { 0% { box-shadow: 0 0 0 0 rgba(52,211,153,.6); } 70% { box-shadow: 0 0 0 7px rgba(52,211,153,0); } 100% { box-shadow: 0 0 0 0 rgba(52,211,153,0); } }
    .ad2-eye-btn {
        display: inline-flex; align-items: center; justify-content: center;
        width: 26px; height: 26px; border-radius: 8px; border: 0;
        background: transparent; color: #bfdbfe; cursor: pointer; font-size: .92rem;
        transition: background .15s ease, color .15s ease;
    }
    .ad2-eye-btn:hover { background: rgba(255,255,255,.12); color: #fff; }
    .ad2-balance {
        margin-top: 6px; font-size: clamp(2rem, 3.6vw, 3rem); font-weight: 800;
        letter-spacing: -.03em; line-height: 1.04; font-variant-numeric: tabular-nums;
        color: #fff; word-break: break-word;
    }
    .ad2-hero__ctas { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    .ad2-hero-btn {
        display: inline-flex; align-items: center; gap: 7px; padding: 10px 20px; border-radius: 999px;
        font-size: .76rem; font-weight: 700; text-decoration: none !important; transition: transform .16s ease, background .16s ease;
    }
    .ad2-hero-btn:hover { transform: translateY(-1px); }
    .ad2-hero-btn--white { background: #fff; color: #0f172a !important; box-shadow: 0 10px 22px -10px rgba(2,6,23,.55); }
    .ad2-hero-btn--white:hover { background: #eff6ff; color: #0f172a !important; }
    .ad2-hero-btn--glass { background: rgba(255,255,255,.10); color: #fff !important; border: 1px solid rgba(255,255,255,.16); }
    .ad2-hero-btn--glass:hover { background: rgba(255,255,255,.20); color: #fff !important; }

    .ad2-hero__actions { display: flex; flex-wrap: wrap; gap: 8px; padding-top: 2px; }
    .ad2-action {
        display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px; border-radius: 999px;
        font-size: 11px; font-weight: 600; text-decoration: none !important; color: #dbeafe !important;
        background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.14);
        transition: background .18s ease, border-color .18s ease, transform .18s ease;
    }
    .ad2-action:hover { background: rgba(255,255,255,.16); border-color: rgba(255,255,255,.28); color: #fff !important; transform: translateY(-1px); }
    .ad2-action i { font-size: .84rem; }

    /* Hero Right KPI Grid */
    .ad2-kpi-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 13px; min-width: 0; }
    .ad2-metric {
        display: flex; align-items: center; gap: 13px; padding: 15px 16px; border-radius: 16px;
        background: rgba(255,255,255,.06); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
        border: 1px solid rgba(255,255,255,.12);
        transition: background .18s ease, border-color .18s ease, transform .18s ease; min-width: 0;
    }
    .ad2-metric:hover { background: rgba(255,255,255,.10); border-color: rgba(255,255,255,.22); transform: translateY(-1px); }
    .ad2-metric--span2 { grid-column: span 2; }
    .ad2-metric--payout { flex-direction: column; align-items: stretch; gap: 11px; }
    .ad2-metric__ic {
        width: 40px; height: 40px; flex: 0 0 auto; border-radius: 12px;
        display: grid; place-items: center; font-size: 1.05rem;
        background: rgba(255,255,255,.10); color: #bfdbfe;
    }
    .ad2-metric__ic--dep { background: rgba(16, 185, 129, .16); color: #6ee7b7; }
    .ad2-metric__ic--sale { background: rgba(99, 102, 241, .22); color: #c7d2fe; }
    .ad2-metric__ic--pay { width: 36px; height: 36px; background: rgba(245, 158, 11, .18); color: #fcd34d; }
    .ad2-metric .k { font-size: 10px; font-weight: 700; letter-spacing: .09em; text-transform: uppercase; color: rgba(191,219,254,.82); }
    .ad2-metric .v { font-size: 1.24rem; font-weight: 800; line-height: 1.2; color: #fff; font-variant-numeric: tabular-nums; margin-top: 2px; word-break: break-word; }
    .ad2-payout-top { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    .ad2-payout-left { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .ad2-payout-pct { font-size: 11px; font-weight: 700; color: rgba(191,219,254,.85); font-variant-numeric: tabular-nums; }
    .ad2-payout-bar { width: 100%; height: 6px; border-radius: 999px; background: rgba(255,255,255,.12); overflow: hidden; }
    .ad2-payout-bar__fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #fbbf24, #f59e0b); transition: width .3s ease; }

    /* Bento Responsive Row & Cards */
    .ad2-bento { display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 20px; }
    .ad2-card {
        background: var(--surface); border: 1px solid var(--line); border-radius: 18px;
        box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 4px 16px -4px rgba(15,23,42,.06);
        padding: 22px; min-width: 0; max-width: 100%; overflow: hidden;
        display: flex; flex-direction: column;
    }
    .ad2-card--growth {
        background: linear-gradient(135deg, var(--surface) 0%, var(--surface) 55%, rgba(239, 246, 255, .65) 100%);
    }
    html.dark .ad2-card--growth {
        background: linear-gradient(135deg, #0f172a 0%, #0f172a 60%, rgba(30, 27, 75, .35) 100%);
    }
    .ad2-card__head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; }
    .ad2-card__headL { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .ad2-card__title { font-size: .95rem; font-weight: 800; letter-spacing: -.015em; color: var(--ink); margin: 0; line-height: 1.25; }
    .ad2-card__sub { font-size: 11px; color: var(--muted); margin: 2px 0 0; }
    .ad2-ic {
        width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center;
        font-size: 1.08rem; flex: 0 0 auto; border: 1px solid transparent;
    }
    .ad2-ic--lg { width: 46px; height: 46px; border-radius: 14px; font-size: 1.22rem; }
    .ic-amber { background: #fffbeb; color: #f59e0b; border-color: rgba(253,230,138,.75); }
    .ic-red { background: #fff1f2; color: #f43f5e; border-color: rgba(254,205,211,.75); }
    .ic-blue { background: #eff6ff; color: #2563eb; border-color: rgba(191,219,254,.75); }
    .ic-indigo { background: #eef2ff; color: #4f46e5; border-color: rgba(199,210,254,.75); }
    .ic-green { background: #ecfdf5; color: #059669; border-color: rgba(167,243,208,.75); }
    .ic-slate { background: #f1f5f9; color: #1e293b; border-color: rgba(226,232,240,.9); }
    .ic-purple { background: #faf5ff; color: #9333ea; border-color: rgba(233,213,255,.75); }
    html.dark .ic-amber { background: rgba(120, 53, 15, .35); color: #fbbf24; border-color: rgba(217,119,6,.3); }
    html.dark .ic-red { background: rgba(136, 19, 55, .35); color: #fb7185; border-color: rgba(244,63,94,.3); }
    html.dark .ic-blue { background: rgba(30, 58, 138, .4); color: #60a5fa; border-color: rgba(59,130,246,.3); }
    html.dark .ic-indigo { background: rgba(49, 46, 129, .4); color: #818cf8; border-color: rgba(99,102,241,.3); }
    html.dark .ic-green { background: rgba(6, 78, 59, .4); color: #34d399; border-color: rgba(16,185,129,.3); }
    html.dark .ic-slate { background: #1e293b; color: #e2e8f0; border-color: #334155; }
    html.dark .ic-purple { background: rgba(88, 28, 135, .4); color: #c084fc; border-color: rgba(168,85,247,.3); }

    /* Subscription Card */
    .ad2-status-pill {
        display: inline-flex; align-items: center; gap: 6px; margin-top: 4px;
        padding: 2px 10px; border-radius: 999px; font-size: 11px; font-weight: 700;
        border: 1px solid transparent;
    }
    .ad2-status-pill--ok { background: #ecfdf5; color: #047857; border-color: rgba(167,243,208,.8); }
    .ad2-status-pill--bad { background: #fff1f2; color: #be123c; border-color: rgba(254,205,211,.8); }
    .ad2-status-pill--idle { background: var(--wash); color: var(--muted); border-color: var(--line); }
    html.dark .ad2-status-pill--ok { background: rgba(6,78,59,.45); color: #34d399; border-color: rgba(16,185,129,.3); }
    html.dark .ad2-status-pill--bad { background: rgba(136,19,55,.45); color: #fb7185; border-color: rgba(244,63,94,.3); }
    .ad2-status-dot { width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
    .ad2-sub-box {
        padding: 15px; border-radius: 14px; background: var(--wash); border: 1px solid var(--line);
        margin-bottom: 18px;
    }
    .ad2-sub-box__row { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 12px; margin-bottom: 10px; }
    .ad2-sub-bar { width: 100%; height: 8px; border-radius: 999px; background: rgba(148,163,184,.25); overflow: hidden; }
    .ad2-sub-bar__fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #2563eb, #10b981); }
    .ad2-sub-bar__fill--warn { background: linear-gradient(90deg, #f59e0b, #ef4444); }
    .ad2-primary-btn {
        margin-top: auto; width: 100%; display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 11px 16px; border-radius: 12px; font-size: 12px; font-weight: 700; text-decoration: none !important;
        background: #2563eb; color: #fff !important;
        box-shadow: 0 8px 20px -8px rgba(37, 99, 235, .55); transition: background .15s ease, transform .15s ease;
    }
    .ad2-primary-btn:hover { background: #1d4ed8; color: #fff !important; transform: translateY(-1px); }

    /* Business Growth Items */
    .ad2-growth-list { display: flex; flex-direction: column; gap: 11px; flex: 1; justify-content: center; }
    .growth-tile {
        display: flex; align-items: center; justify-content: space-between; gap: 12px;
        padding: 13px 14px; border-radius: 14px; text-decoration: none !important;
        background: var(--surface); border: 1px solid var(--line);
        transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
    }
    html.dark .growth-tile { background: rgba(30, 41, 59, .72); }
    .growth-tile:hover { transform: translateY(-2px); border-color: #93c5fd; box-shadow: 0 10px 24px -10px rgba(37,99,235,.18); }
    .growth-tile--rose:hover { border-color: #fda4af; }
    .growth-tile__left { display: flex; align-items: flex-start; gap: 11px; min-width: 0; }
    .growth-tile__ic { width: 36px; height: 36px; border-radius: 10px; display: grid; place-items: center; font-size: .98rem; flex-shrink: 0; }
    .growth-tile__title { font-size: 12px; font-weight: 700; color: var(--ink); display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .growth-tile__desc { font-size: 11px; color: var(--muted); margin-top: 2px; line-height: 1.35; }
    .growth-tile__new {
        padding: 1px 6px; border-radius: 999px; font-size: 9px; font-weight: 800;
        background: #f43f5e; color: #fff; text-transform: uppercase; animation: pulse-new 2s infinite;
    }
    @keyframes pulse-new { 0% { box-shadow: 0 0 0 0 rgba(244,63,94,.45); } 70% { box-shadow: 0 0 0 6px rgba(244,63,94,0); } 100% { box-shadow: 0 0 0 0 rgba(244,63,94,0); } }

    /* Quick Links 2x4 Grid */
    .ad2-ql-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; flex: 1; }
    .ad2-tile {
        position: relative; display: flex; align-items: center; gap: 10px;
        text-decoration: none !important; padding: 10px 11px; min-height: 52px;
        background: var(--wash); border: 1px solid var(--line); border-radius: 13px;
        transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease, background .18s ease;
    }
    .ad2-tile:hover { transform: translateY(-2px); background: var(--surface); border-color: #93c5fd; box-shadow: 0 10px 22px -12px rgba(37,99,235,.22); }
    .ad2-tile__ic {
        width: 32px; height: 32px; border-radius: 9px; display: grid; place-items: center;
        font-size: .9rem; flex-shrink: 0; background: color-mix(in srgb, currentColor 13%, transparent);
    }
    .ad2-tile span.ad2-tile__label { font-size: 12px; font-weight: 600; color: var(--ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ad2-tile__badge {
        position: absolute; top: 6px; right: 7px; background: var(--bad); color: #fff;
        font-size: 10px; font-weight: 800; border-radius: 999px; min-width: 18px; height: 18px;
        display: inline-flex; align-items: center; justify-content: center; padding: 0 5px;
    }
    .ql-primary .ad2-tile__ic { color: #2563eb; } .ql-success .ad2-tile__ic { color: #059669; }
    .ql-info .ad2-tile__ic { color: #0891b2; } .ql-purple .ad2-tile__ic { color: #7c3aed; }
    .ql-warning .ad2-tile__ic { color: #d97706; } .ql-danger .ad2-tile__ic { color: #e11d48; }
    .ql-teal .ad2-tile__ic { color: #0d9488; } .ql-orange .ad2-tile__ic { color: #ea580c; }

    /* Auto-Funding Card & Bounded Track */
    .ad2-resync-btn {
        display: inline-flex; align-items: center; gap: 7px; padding: 7px 15px; border-radius: 999px;
        font-size: 11px; font-weight: 700; cursor: pointer; background: transparent;
        color: #1d4ed8; border: 1px solid #bfdbfe; transition: background .15s ease;
    }
    .ad2-resync-btn:hover { background: #eff6ff; }
    html.dark .ad2-resync-btn { color: #93c5fd; border-color: #1e40af; }
    html.dark .ad2-resync-btn:hover { background: rgba(30, 58, 138, .35); }
    .ad2-info-callout {
        display: flex; align-items: center; gap: 11px; padding: 14px 16px; border-radius: 13px;
        background: rgba(239, 246, 255, .75); border-left: 4px solid #2563eb;
        font-size: 12px; color: var(--ink); width: 100%;
    }
    html.dark .ad2-info-callout { background: rgba(30, 58, 138, .25); }
    .ad2-bank-frame { position: relative; width: 100%; max-width: 100%; min-width: 0; overflow: hidden; }
    .ad2-bank-track {
        display: flex; flex-wrap: nowrap; gap: 14px; width: 100%; max-width: 100%; min-width: 0;
        overflow-x: auto; overflow-y: hidden; -webkit-overflow-scrolling: touch;
        scroll-snap-type: x proximity; overscroll-behavior-x: contain; touch-action: pan-x pan-y;
        padding: 2px 2px 8px; scrollbar-width: thin;
        scrollbar-color: color-mix(in srgb, var(--brand) 40%, #cbd5e1) transparent;
    }
    .ad2-bank-track::-webkit-scrollbar { height: 6px; }
    .ad2-bank-track::-webkit-scrollbar-track { background: var(--wash); border-radius: 999px; }
    .ad2-bank-track::-webkit-scrollbar-thumb { background: color-mix(in srgb, var(--brand) 42%, #cbd5e1); border-radius: 999px; }
    .ad2-bank {
        flex: 0 0 min(290px, 84%); min-width: 0; max-width: 100%; scroll-snap-align: start;
        border-radius: 16px; padding: 16px; color: var(--ink);
        background: var(--wash); border: 1px solid var(--line); border-left: 4px solid #2563eb;
    }
    .ad2-bank__acctrow { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; }
    .ad2-bank__num { font-size: clamp(1.02rem, 3.8vw, 1.2rem); font-weight: 800; color: var(--ink); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .ad2-bank-nav { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-top: 8px; padding-top: 4px; }
    .ad2-bank-nav[hidden] { display: none; }
    .ad2-bank-nav__hint { font-size: .74rem; color: var(--muted); font-weight: 600; }
    .ad2-bank-nav__btns { display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; }
    .ad2-bank-nav__btn {
        width: 32px; height: 32px; border-radius: 999px; border: 1px solid var(--line);
        background: var(--surface); color: var(--ink); display: inline-flex; align-items: center; justify-content: center;
        cursor: pointer; font-size: .85rem; transition: background .15s ease, border-color .15s ease;
    }
    .ad2-bank-nav__btn:hover { background: var(--wash); border-color: var(--brand); color: var(--brand-ink); }

    /* Addon Store */
    .ad2-addons-card { padding: 0; }
    .ad2-addons-card__head {
        padding: 18px 22px; border-bottom: 1px solid var(--line);
        display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;
    }
    .ad2-premium-pill {
        padding: 4px 12px; border-radius: 999px; font-size: 11px; font-weight: 700;
        background: #eef2ff; color: #4338ca; border: 1px solid rgba(199,210,254,.8);
    }
    html.dark .ad2-premium-pill { background: rgba(49,46,129,.5); color: #a5b4fc; border-color: rgba(99,102,241,.35); }
    .ad2-addon {
        display: flex; align-items: center; justify-content: space-between; gap: 14px;
        padding: 15px 22px; border-bottom: 1px solid var(--line); transition: background .15s ease;
    }
    .ad2-addon:last-child { border-bottom: 0; }
    .ad2-addon:hover { background: color-mix(in srgb, var(--wash) 65%, transparent); }
    .ad2-addon__title { margin: 0; font-size: 13px; font-weight: 700; color: var(--ink); }
    .ad2-addon__price { font-size: 12px; font-weight: 500; color: var(--muted); font-variant-numeric: tabular-nums; }
    .ad2-switch { position: relative; display: inline-flex; align-items: center; cursor: pointer; margin: 0; }
    .ad2-switch input { position: absolute; opacity: 0; width: 0; height: 0; }
    .ad2-switch__track {
        width: 40px; height: 22px; border-radius: 999px; background: #cbd5e1; position: relative;
        transition: background .2s ease;
    }
    html.dark .ad2-switch__track { background: #334155; }
    .ad2-switch__track::after {
        content: ""; position: absolute; top: 2px; left: 2px; width: 18px; height: 18px;
        border-radius: 50%; background: #fff; transition: transform .2s ease;
        box-shadow: 0 1px 3px rgba(0,0,0,.22);
    }
    .ad2-switch input:checked + .ad2-switch__track { background: #2563eb; }
    .ad2-switch input:checked + .ad2-switch__track::after { transform: translateX(18px); }
    .ad2-addon__details {
        background: none; border: 0; padding: 0; font-size: 12px; font-weight: 700;
        color: #2563eb; cursor: pointer; text-decoration: none;
    }
    .ad2-addon__details:hover { text-decoration: underline; }
    html.dark .ad2-addon__details { color: #60a5fa; }

    /* Transaction Lookup Card */
    .ad2-tx-card {
        background: var(--surface); border: 1px solid var(--line); border-radius: 18px;
        box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 4px 16px -4px rgba(15,23,42,.06);
        overflow: hidden;
    }
    .ad2-tx-card__head { padding: 20px 22px; border-bottom: 1px solid var(--line); display: flex; flex-direction: column; gap: 14px; }
    .ad2-tx-card__top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
    .ad2-tx-card__title { margin: 0; font-size: .95rem; font-weight: 800; color: var(--ink); }
    .ad2-tx-card__viewall {
        display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 999px;
        font-size: 11px; font-weight: 700; text-decoration: none !important;
        background: #eff6ff; color: #1d4ed8 !important; border: 1px solid #bfdbfe;
    }
    html.dark .ad2-tx-card__viewall { background: rgba(30,58,138,.45); color: #93c5fd !important; border-color: #1e40af; }
    .ad2-tx-form { display: flex; gap: 10px; align-items: center; }
    .ad2-tx-input-wrap { position: relative; flex: 1; min-width: 0; }
    .ad2-tx-input-ic { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); color: var(--muted); font-size: .85rem; pointer-events: none; }
    .ad2-tx-input {
        width: 100%; padding: 10px 14px 10px 36px; border-radius: 12px; font-size: 12px; font-family: inherit;
        background: var(--wash); border: 1px solid var(--line); color: var(--ink); outline: none; transition: border-color .15s ease, background .15s ease;
    }
    .ad2-tx-input:focus { border-color: #3b82f6; background: var(--surface); }
    .ad2-tx-submit {
        display: inline-flex; align-items: center; justify-content: center; gap: 7px;
        padding: 10px 20px; border-radius: 12px; border: 0; font-size: 12px; font-weight: 700;
        background: #2563eb; color: #fff; cursor: pointer; flex-shrink: 0; transition: background .15s ease;
    }
    .ad2-tx-submit:hover { background: #1d4ed8; }
    .ad2-tx-body .card { margin-top: 0 !important; border-radius: 0 !important; box-shadow: none !important; border: 0 !important; }
    .ad2-tx-empty {
        padding: 42px 20px; text-align: center; display: flex; flex-direction: column; align-items: center; justify-content: center;
    }
    .ad2-tx-empty__ic {
        width: 44px; height: 44px; border-radius: 14px; background: var(--wash); color: var(--muted);
        display: grid; place-items: center; font-size: 1.15rem; margin-bottom: 10px;
    }
    .ad2-tx-empty__title { margin: 0; font-size: 13px; font-weight: 700; color: var(--ink); }
    .ad2-tx-empty__sub { margin: 4px 0 0; font-size: 12px; color: var(--muted); }

    @media (max-width: 1199px) {
        .ad2-hero__grid { grid-template-columns: 1fr; gap: 22px; }
    }
    @media (max-width: 991px) {
        .ad2-bento { grid-template-columns: 1fr; }
    }
    @media (max-width: 640px) {
        .ad2-hero { padding: 20px 18px; border-radius: 20px; }
        .ad2-kpi-grid { grid-template-columns: 1fr; }
        .ad2-metric--span2 { grid-column: auto; }
        .ad2-tx-form { flex-direction: column; align-items: stretch; }
        .ad2-addon { padding: 14px 16px; }
        .ad2-addons-card__head, .ad2-tx-card__head { padding: 16px; }
    }
    @media (prefers-reduced-motion: reduce) {
        .ad2-live, .growth-tile__new { animation: none; }
        .ad2-metric, .ad2-action, .ad2-tile, .growth-tile { transition: none; }
    }
</style>
    <?php bc_adm_sidebar(); ?>

  	<?php bc_adm_topbar(array("title" => "DASHBOARD", "crumb" => "Home / Dashboard")); ?>

    <section class="section dashboard ad2-stack">
    <?php
    // Quick Actions / Urgent Notifications
    $dash_vid = (int)$get_logged_admin_details["id"];
    $pending_unblocks = mysqli_query($connection_server, "SELECT COUNT(*) as count FROM sas_unblock_requests WHERE vendor_id='$dash_vid' AND status='pending'");
    $unblock_count = ($pending_unblocks ? (int)(mysqli_fetch_assoc($pending_unblocks)['count'] ?? 0) : 0);

    $dash_user_counts_q = mysqli_query($connection_server, "SELECT COUNT(*) AS total_users, SUM(is_blocked=1) AS blocked_count, SUM(kyc_status=1) AS kyc_count FROM sas_users WHERE vendor_id='$dash_vid'");
    $dash_user_counts = ($dash_user_counts_q ? mysqli_fetch_assoc($dash_user_counts_q) : null) ?: array();
    $total_users_count = (int)($dash_user_counts['total_users'] ?? 0);
    $blocked_count = (int)($dash_user_counts['blocked_count'] ?? 0);
    $kyc_count = (int)($dash_user_counts['kyc_count'] ?? 0);

    if ($unblock_count > 0 || $blocked_count > 0 || $kyc_count > 0):
    ?>
    <div class="ad2-alerts">
        <?php if ($unblock_count > 0 || $blocked_count > 0): ?>
        <div class="ad2-alert ad2-alert--warn">
            <div class="d-flex align-items-center gap-3">
                <div class="ad2-ic ic-amber"><i class="bi bi-shield-lock-fill" aria-hidden="true"></i></div>
                <div>
                    <h6 class="ad2-alert__title">Security Action Required</h6>
                    <p class="ad2-alert__sub">
                        <?php if($unblock_count > 0) echo "<b>$unblock_count</b> pending unblock. "; ?>
                        <?php if($blocked_count > 0) echo "<b>$blocked_count</b> locked accounts."; ?>
                    </p>
                </div>
            </div>
            <a href="BruteForceSecurity.php" class="ad2-alert__cta">Manage</a>
        </div>
        <?php endif; ?>

        <?php if ($kyc_count > 0): ?>
        <div class="ad2-alert ad2-alert--info">
            <div class="d-flex align-items-center gap-3">
                <div class="ad2-ic ic-blue"><i class="bi bi-person-badge-fill" aria-hidden="true"></i></div>
                <div>
                    <h6 class="ad2-alert__title">KYC Action Required</h6>
                    <p class="ad2-alert__sub"><b><?php echo $kyc_count; ?></b> pending identity verifications.</p>
                </div>
            </div>
            <a href="KYCManagement.php" class="ad2-alert__cta">Review</a>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- 3. ELEVATED HERO COMMAND BANNER -->
    <div class="ad2-hero">
        <div class="ad2-hero__orb" aria-hidden="true"></div>
        <div class="ad2-hero__grid">
            <div class="ad2-hero__left">
                <div>
                    <div class="ad2-eyebrow">
                        <span class="ad2-live" aria-hidden="true"></span>
                        <span>Total API Balance</span>
                        <button type="button" id="ad2BalToggle" class="ad2-eye-btn" onclick="toggleAdminBalancePrivacy()" title="Show/Hide Balances" aria-label="Toggle balance privacy">
                            <i class="bi bi-eye" id="ad2EyeOpen" aria-hidden="true"></i>
                            <i class="bi bi-eye-slash" id="ad2EyeClosed" style="display:none;" aria-hidden="true"></i>
                        </button>
                    </div>
                    <?php $hero_bal_fmt = '₦' . number_format($get_logged_admin_details["balance"], 2); ?>
                    <div id="hero-api-balance" class="ad2-balance" data-real-value="<?php echo htmlspecialchars($hero_bal_fmt, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $hero_bal_fmt; ?></div>
                </div>

                <div class="ad2-hero__ctas">
                    <?php if ($bc_is_saas_ed): ?>
                    <a href="Fund.php" class="ad2-hero-btn ad2-hero-btn--white"><i class="bi bi-plus-lg" aria-hidden="true"></i>Add Funds</a>
                    <a href="Transactions.php" class="ad2-hero-btn ad2-hero-btn--glass"><i class="bi bi-clock-history" aria-hidden="true"></i>History</a>
                    <?php else: ?>
                    <a href="Transactions.php" class="ad2-hero-btn ad2-hero-btn--white"><i class="bi bi-clock-history" aria-hidden="true"></i>History</a>
                    <?php endif; ?>
                </div>

                <div class="ad2-hero__actions">
                    <?php if ($bc_is_saas_ed): ?>
                    <a class="ad2-action" href="VendorPortal.php"><i class="bi bi-globe" aria-hidden="true"></i>Portal</a>
                    <?php endif; ?>
                    <a class="ad2-action" href="ServiceControl.php"><i class="bi bi-sliders" aria-hidden="true"></i>Service Control</a>
                    <a class="ad2-action" href="PaymentGateway.php"><i class="bi bi-credit-card-2-front" aria-hidden="true"></i>Payment Gateway</a>
                    <a class="ad2-action" href="Users.php"><i class="bi bi-people" aria-hidden="true"></i>Manage Users</a>
                </div>
            </div>

            <?php
                // Optimization DG6.7: 10-minute persistent cache using sas_dashboard_cache
                $vid_stats = $get_logged_admin_details["id"];

                // v2: the previous predicate counted every wallet funding as a sale and
                // every "credit" word as a deposit. Cache under a new key so installs that
                // still hold the old, wrong JSON stop serving it.
                $stats_cache_key = 'admin_stats_v2';
                $stats_cache = null;
                $q_cache = mysqli_query($connection_server, "SELECT cache_value FROM sas_dashboard_cache WHERE vendor_id='$vid_stats' AND username='ADMIN' AND cache_key='$stats_cache_key' AND expiry > NOW() ORDER BY expiry DESC LIMIT 1");

                if ($q_cache && mysqli_num_rows($q_cache) > 0) {
                    $decoded_cache = json_decode((string)(mysqli_fetch_assoc($q_cache)['cache_value'] ?? ''), true);
                    if (is_array($decoded_cache) && isset($decoded_cache['deposit'], $decoded_cache['spent'])) {
                        $stats_cache = $decoded_cache;
                    }
                }
                if ($stats_cache === null) {
                    $total_dep = 0;
                    $total_spent = 0;

                    $stmt_dep = mysqli_prepare($connection_server, "SELECT COALESCE(SUM(amount), 0) as total FROM sas_transactions WHERE vendor_id=? AND " . bc_sql_successful_deposit());
                    if ($stmt_dep) {
                        mysqli_stmt_bind_param($stmt_dep, "i", $vid_stats);
                        mysqli_stmt_execute($stmt_dep);
                        $res_dep = mysqli_stmt_get_result($stmt_dep);
                        $total_dep = ($res_dep && $r_dep = mysqli_fetch_assoc($res_dep)) ? (float)($r_dep['total'] ?? 0) : 0;
                        mysqli_stmt_close($stmt_dep);
                    }

                    $stmt_spent = mysqli_prepare($connection_server, "SELECT COALESCE(SUM(discounted_amount), 0) as total FROM sas_transactions WHERE vendor_id=? AND " . bc_sql_successful_sale());
                    if ($stmt_spent) {
                        mysqli_stmt_bind_param($stmt_spent, "i", $vid_stats);
                        mysqli_stmt_execute($stmt_spent);
                        $res_spent = mysqli_stmt_get_result($stmt_spent);
                        $total_spent = ($res_spent && $r_sp = mysqli_fetch_assoc($res_spent)) ? (float)($r_sp['total'] ?? 0) : 0;
                        mysqli_stmt_close($stmt_spent);
                    }

                    $stats_cache = ['deposit' => $total_dep, 'spent' => $total_spent];
                    $cache_val = mysqli_real_escape_string($connection_server, json_encode($stats_cache));
                    // sas_dashboard_cache has no unique key, so ON DUPLICATE KEY UPDATE never
                    // fires and rows pile up. Replace the rows for this key explicitly.
                    mysqli_query($connection_server, "DELETE FROM sas_dashboard_cache WHERE vendor_id='$vid_stats' AND username='ADMIN' AND cache_key IN ('$stats_cache_key','admin_stats')");
                    mysqli_query($connection_server, "INSERT INTO sas_dashboard_cache (vendor_id, username, cache_key, cache_value, expiry) VALUES ('$vid_stats', 'ADMIN', '$stats_cache_key', '$cache_val', DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
                }

                $kpi_dep_fmt = '₦' . number_format($stats_cache['deposit'], 2);
                $kpi_sales_fmt = '₦' . number_format($stats_cache['spent'], 2);
                $vid = $get_logged_admin_details["id"];
                $daily_limit = (int)($get_logged_admin_details['daily_payout_limit'] ?? 10);
                $check_daily = mysqli_query($connection_server, "SELECT COUNT(*) as total FROM sas_bank_transfer_history WHERE vendor_id='$vid' AND DATE(date) = CURDATE()");
                $rd = $check_daily ? mysqli_fetch_assoc($check_daily) : null;
                $current_payouts = (int)($rd['total'] ?? 0);
                $payout_pct = $daily_limit > 0 ? min(100, (int)round(($current_payouts / $daily_limit) * 100)) : 0;
            ?>
            <div class="ad2-kpi-grid">
                <div class="ad2-metric">
                    <div class="ad2-metric__ic"><i class="bi bi-people-fill" aria-hidden="true"></i></div>
                    <div>
                        <div class="k">Total Users</div>
                        <div class="v"><?php echo number_format($total_users_count); ?></div>
                    </div>
                </div>
                <div class="ad2-metric">
                    <div class="ad2-metric__ic ad2-metric__ic--dep"><i class="bi bi-arrow-down-circle-fill" aria-hidden="true"></i></div>
                    <div>
                        <div class="k">Total Deposits</div>
                        <div class="v" id="kpi-deposits" data-real-value="<?php echo htmlspecialchars($kpi_dep_fmt, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $kpi_dep_fmt; ?></div>
                    </div>
                </div>
                <div class="ad2-metric ad2-metric--span2">
                    <div class="ad2-metric__ic ad2-metric__ic--sale"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i></div>
                    <div>
                        <div class="k">Total Sales</div>
                        <div class="v" id="kpi-sales" data-real-value="<?php echo htmlspecialchars($kpi_sales_fmt, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $kpi_sales_fmt; ?></div>
                    </div>
                </div>
                <div class="ad2-metric ad2-metric--span2 ad2-metric--payout">
                    <div class="ad2-payout-top">
                        <div class="ad2-payout-left">
                            <div class="ad2-metric__ic ad2-metric__ic--pay"><i class="bi bi-shield-check" aria-hidden="true"></i></div>
                            <div>
                                <div class="k" style="color: #fcd34d;">24H Payout Limit</div>
                                <div class="v"><?php echo "$current_payouts / $daily_limit"; ?> <small style="font-size:12px;font-weight:500;opacity:.8;margin-left:3px;">Requests</small></div>
                            </div>
                        </div>
                        <span class="ad2-payout-pct"><?php echo $payout_pct; ?>%</span>
                    </div>
                    <div class="ad2-payout-bar">
                        <div class="ad2-payout-bar__fill" style="width: <?php echo $payout_pct; ?>%;"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 4. PRIMARY RESPONSIVE BENTO GRID -->
    <div class="ad2-bento">
        <!-- Card 1: Subscription Plan (SAAS only) -->
        <?php if ($bc_is_saas_ed): ?>
        <?php
            $expiry_date = $get_logged_admin_details['expiry_date'];
            $status_pill_cls = 'ad2-status-pill--idle';
            $status_text = 'No Subscription';
            $expiry_text = 'N/A';
            $days_remaining = null;
            $progress_pct = 0;
            $progress_warn = false;
            $plan_name = null;
            $purchase_date = null;

            $vid_sub = (int)$get_logged_admin_details['id'];
            $plan_q = mysqli_query($connection_server, "SELECT bp.name, vs.purchase_date FROM sas_vendor_subscriptions vs INNER JOIN sas_billing_packages bp ON bp.id = vs.package_id WHERE vs.vendor_id='$vid_sub' ORDER BY vs.purchase_date DESC LIMIT 1");
            $plan_row = $plan_q ? mysqli_fetch_assoc($plan_q) : null;
            if ($plan_row) {
                $plan_name = $plan_row['name'];
                $purchase_date = $plan_row['purchase_date'];
            }

            if ($expiry_date) {
                $today = new DateTime();
                $expiry = new DateTime($expiry_date);
                $days_remaining = (int)$today->diff($expiry)->format('%r%a');

                if ($expiry < $today) {
                    $status_pill_cls = 'ad2-status-pill--bad';
                    $status_text = 'Expired';
                    $progress_pct = 100;
                    $progress_warn = true;
                } else {
                    $status_pill_cls = 'ad2-status-pill--ok';
                    $status_text = 'Active';
                    if ($days_remaining <= 7) { $progress_warn = true; }
                    $progress_pct = 100;
                    if (!empty($purchase_date)) {
                        $total_days = max(1, (new DateTime($purchase_date))->diff($expiry)->days);
                        $elapsed_days = max(0, $total_days - $days_remaining);
                        $progress_pct = min(100, max(4, round(($elapsed_days / $total_days) * 100)));
                    }
                }
                $expiry_text = date('F j, Y', strtotime($expiry_date));
            }
        ?>
        <div class="ad2-card">
            <div class="ad2-card__head">
                <div class="ad2-card__headL">
                    <div class="ad2-ic ad2-ic--lg ic-amber"><i class="bi bi-gem" aria-hidden="true"></i></div>
                    <div>
                        <h2 class="ad2-card__title"><?php echo $plan_name ? htmlspecialchars($plan_name) . ' Plan' : 'Subscription'; ?></h2>
                        <span class="ad2-status-pill <?php echo $status_pill_cls; ?>">
                            <span class="ad2-status-dot" aria-hidden="true"></span>
                            <?php echo $status_text; ?>
                        </span>
                    </div>
                </div>
            </div>

            <?php if ($days_remaining !== null): ?>
            <div class="ad2-sub-box">
                <div class="ad2-sub-box__row">
                    <span style="color: var(--muted); font-weight: 500;">Expires <?php echo htmlspecialchars($expiry_text); ?></span>
                    <span style="font-weight: 800; color: <?php echo $days_remaining <= 7 ? 'var(--bad)' : 'var(--ink)'; ?>; font-variant-numeric: tabular-nums;">
                        <?php echo $days_remaining >= 0 ? $days_remaining . ' days left' : abs($days_remaining) . ' days overdue'; ?>
                    </span>
                </div>
                <div class="ad2-sub-bar">
                    <div class="ad2-sub-bar__fill<?php echo $progress_warn ? ' ad2-sub-bar__fill--warn' : ''; ?>" style="width: <?php echo $progress_pct; ?>%;"></div>
                </div>
            </div>
            <?php else: ?>
            <div class="ad2-sub-box">
                <p class="mb-0" style="font-size: 12px; color: var(--muted);">You don't have an active plan yet. Choose one to unlock full platform features.</p>
            </div>
            <?php endif; ?>

            <a href="RenewSubscription.php" class="ad2-primary-btn">
                <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                <span><?php echo ($status_text === 'Active' || $status_text === 'Expired') ? 'Renew / Upgrade Plan' : 'Choose a Plan'; ?></span>
            </a>
        </div>
        <?php endif; ?>

        <!-- Card 2: Business Growth -->
        <?php if(isServiceEnabled('ai_suite')): ?>
        <div class="ad2-card ad2-card--growth">
            <div class="ad2-card__head">
                <div class="ad2-card__headL">
                    <div class="ad2-ic ic-red"><i class="bi bi-rocket-takeoff-fill" aria-hidden="true"></i></div>
                    <div>
                        <h2 class="ad2-card__title">Business Growth</h2>
                        <p class="ad2-card__sub">AI tools to grow faster</p>
                    </div>
                </div>
            </div>

            <div class="ad2-growth-list">
                <a href="AISettings.php" class="growth-tile">
                    <div class="growth-tile__left">
                        <div class="growth-tile__ic ic-blue"><i class="bi bi-cpu-fill" aria-hidden="true"></i></div>
                        <div>
                            <div class="growth-tile__title">
                                <span>AI Business Suite</span>
                                <span class="growth-tile__new">NEW</span>
                            </div>
                            <p class="growth-tile__desc mb-0">Tokens/API, AI Support, Sentinel &amp; AI Reports</p>
                        </div>
                    </div>
                    <i class="bi bi-chevron-right" style="color: var(--muted); font-size: .85rem;" aria-hidden="true"></i>
                </a>

                <a href="AIMarketing.php" class="growth-tile growth-tile--rose">
                    <div class="growth-tile__left">
                        <div class="growth-tile__ic ic-red"><i class="bi bi-megaphone-fill" aria-hidden="true"></i></div>
                        <div>
                            <div class="growth-tile__title"><span>AI Marketing Studio</span></div>
                            <p class="growth-tile__desc mb-0">Generate promo content instantly</p>
                        </div>
                    </div>
                    <i class="bi bi-chevron-right" style="color: var(--muted); font-size: .85rem;" aria-hidden="true"></i>
                </a>
            </div>
        </div>
        <?php endif; ?>

        <!-- Card 3: Quick Links (Balanced 2x4 Grid) -->
        <?php
            $ql_vid = (int)$get_logged_admin_details["id"];
            $ql_pending_orders = 0;
            $ql_pending_q = mysqli_query($connection_server, "SELECT COUNT(*) as c FROM sas_submitted_payments WHERE vendor_id='$ql_vid' && status='2'");
            if ($ql_pending_q) $ql_pending_orders = (int)(mysqli_fetch_assoc($ql_pending_q)['c'] ?? 0);
        ?>
        <div class="ad2-card">
            <div class="ad2-card__head">
                <div class="ad2-card__headL">
                    <div class="ad2-ic ic-indigo"><i class="bi bi-grid-fill" aria-hidden="true"></i></div>
                    <h2 class="ad2-card__title">Quick Links</h2>
                </div>
            </div>
            <div class="ad2-ql-grid">
                <a href="PaymentOrders.php" class="ad2-tile ql-primary">
                    <?php if ($ql_pending_orders > 0): ?><span class="ad2-tile__badge"><?php echo $ql_pending_orders > 99 ? '99+' : $ql_pending_orders; ?></span><?php endif; ?>
                    <span class="ad2-tile__ic"><i class="bi bi-card-checklist" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Orders</span>
                </a>
                <a href="ShareFund.php" class="ad2-tile ql-success">
                    <span class="ad2-tile__ic"><i class="bi bi-send" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Transfer</span>
                </a>
                <a href="Transactions.php" class="ad2-tile ql-info">
                    <span class="ad2-tile__ic"><i class="bi bi-receipt" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Transactions</span>
                </a>
                <a href="Users.php" class="ad2-tile ql-purple">
                    <span class="ad2-tile__ic"><i class="bi bi-people" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Users</span>
                </a>
                <a href="CoinConversions.php" class="ad2-tile ql-warning">
                    <span class="ad2-tile__ic"><i class="bi bi-coin" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Coins</span>
                </a>
                <a href="BruteForceSecurity.php" class="ad2-tile ql-danger">
                    <span class="ad2-tile__ic"><i class="bi bi-shield-lock" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Security</span>
                </a>
                <a href="PaymentGateway.php" class="ad2-tile ql-teal">
                    <span class="ad2-tile__ic"><i class="bi bi-credit-card" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Gateways</span>
                </a>
                <a href="ServiceControl.php" class="ad2-tile ql-orange">
                    <span class="ad2-tile__ic"><i class="bi bi-toggles" aria-hidden="true"></i></span>
                    <span class="ad2-tile__label">Services</span>
                </a>
            </div>
        </div>
    </div>

    <!-- 5. AUTO-FUNDING SECTION CARD (SAAS only) -->
    <?php if ($bc_is_saas_ed): ?>
    <div class="ad2-card">
        <div class="ad2-card__head">
            <div class="ad2-card__headL">
                <div class="ad2-ic ic-blue"><i class="bi bi-bank" aria-hidden="true"></i></div>
                <h2 class="ad2-card__title">Auto-Funding</h2>
            </div>
            <button id="syncBtnAdmin" type="button" class="ad2-resync-btn" onclick="triggerAdminManualSync()">
                <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                <span>RE-SYNC</span>
            </button>
        </div>
        <?php $v_banks = $dash_virtual_banks_cache ?? getVendorVirtualBank(); ?>
        <div class="ad2-bank-frame">
            <div class="ad2-bank-track" id="adminBankTrack" role="region" aria-label="Auto-funding virtual bank accounts">
                <?php
                  if($v_banks){
                    foreach ($v_banks as $bank_accounts_json) {
                        $bank_accounts_json = json_decode($bank_accounts_json, true);
                        $b_name = htmlspecialchars((string)($bank_accounts_json["bank_name"] ?? ''), ENT_QUOTES, 'UTF-8');
                        $b_num = htmlspecialchars((string)($bank_accounts_json["account_number"] ?? ''), ENT_QUOTES, 'UTF-8');
                        $b_acct = htmlspecialchars(strtoupper((string)($bank_accounts_json["account_name"] ?? '')), ENT_QUOTES, 'UTF-8');
                        ?>
                        <div class="ad2-bank">
                            <div class="small text-muted fw-bold text-uppercase mb-2"><?php echo $b_name; ?></div>
                            <div class="ad2-bank__acctrow mb-2">
                                <span class="ad2-bank__num"><?php echo $b_num; ?></span>
                                <button type="button" class="btn btn-sm btn-primary py-1 px-2 rounded-3" onclick="copyText('Account number copied', '<?php echo $b_num; ?>')">
                                    <i class="bi bi-clipboard me-1" aria-hidden="true"></i>Copy
                                </button>
                            </div>
                            <div class="small fw-bold text-primary text-truncate mb-3" title="<?php echo $b_acct; ?>"><?php echo $b_acct; ?></div>
                            <div class="pt-2 border-top d-flex justify-content-between">
                                <span class="small text-muted">Service Fee</span>
                                <span class="small fw-bold text-danger">₦50.00</span>
                            </div>
                        </div>
                        <?php
                    }
                  } else {
                      echo '<div class="ad2-info-callout"><i class="bi bi-info-circle-fill" style="color:#2563eb;font-size:1rem;flex-shrink:0;" aria-hidden="true"></i><span>Ensure your <strong>API context</strong> is correctly set to generate auto-funding accounts.</span></div>';
                  }
                ?>
            </div>
            <?php if (is_array($v_banks) && count($v_banks) > 1): ?>
            <div class="ad2-bank-nav" id="adminBankNav">
                <span class="ad2-bank-nav__hint">Swipe or scroll to view all <?php echo count($v_banks); ?> accounts</span>
                <div class="ad2-bank-nav__btns">
                    <button type="button" class="ad2-bank-nav__btn" aria-label="Scroll accounts left" onclick="scrollAdminBankTrack(-1)"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>
                    <button type="button" class="ad2-bank-nav__btn" aria-label="Scroll accounts right" onclick="scrollAdminBankTrack(1)"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- 6. MOBILE APP ADDONS CARD -->
    <?php if ($bc_is_saas_ed): ?>
    <div class="ad2-card ad2-addons-card">
        <div class="ad2-addons-card__head">
            <div class="ad2-card__headL">
                <div class="ad2-ic ic-indigo"><i class="bi bi-box-seam" aria-hidden="true"></i></div>
                <h2 class="ad2-card__title">Mobile App Addons</h2>
            </div>
            <span class="ad2-premium-pill">Premium Features</span>
        </div>
        <div>
            <?php
                $addons = [
                    'apk' => ['label' => 'Android APK', 'price' => getSuperAdminOption('apk_development_price', '0'), 'ordered' => $get_logged_admin_details['apk_ordered'], 'icon' => 'bi-android2', 'chip' => 'ic-green'],
                    'ios' => ['label' => 'iOS App (Apple)', 'price' => getSuperAdminOption('ios_development_price', '0'), 'ordered' => $get_logged_admin_details['ios_ordered'], 'icon' => 'bi-apple', 'chip' => 'ic-slate'],
                    'playstore' => ['label' => 'Play Store Listing', 'price' => getSuperAdminOption('playstore_listing_price', '0'), 'ordered' => $get_logged_admin_details['playstore_ordered'], 'icon' => 'bi-google-play', 'chip' => 'ic-blue'],
                    'sms_bridge' => ['label' => 'PrintHub APP APK', 'price' => getSuperAdminOption('sms_bridge_price', '0'), 'ordered' => $get_logged_admin_details['sms_bridge_ordered'], 'icon' => 'bi-printer', 'chip' => 'ic-purple']
                ];

                foreach($addons as $key => $addon):
                    $is_ordered = ($addon['ordered'] == 1);
            ?>
                <div class="ad2-addon">
                    <div class="d-flex align-items-center gap-3">
                        <div class="ad2-ic <?php echo $addon['chip']; ?>"><i class="bi <?php echo $addon['icon']; ?>" aria-hidden="true"></i></div>
                        <div>
                            <p class="ad2-addon__title"><?php echo $addon['label']; ?></p>
                            <span class="ad2-addon__price">₦<?php echo number_format((float)$addon['price'], 2); ?></span>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <?php if($is_ordered): ?>
                            <label class="ad2-switch" title="Service Activated">
                                <input type="checkbox" checked disabled>
                                <span class="ad2-switch__track"></span>
                            </label>
                            <span class="ad2-status-pill ad2-status-pill--ok" style="margin-top:0;">Active</span>
                        <?php else: ?>
                            <label class="ad2-switch" title="Toggle to view details and order">
                                <input type="checkbox" onclick="bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-addon-<?php echo $key; ?>')).show(); this.checked = false;">
                                <span class="ad2-switch__track"></span>
                            </label>
                            <button type="button" class="ad2-addon__details" data-bs-toggle="modal" data-bs-target="#modal-addon-<?php echo $key; ?>">
                                Details
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- 7. TRANSACTION LOOKUP CARD -->
    <?php include("../func/admin-short-trans.php"); ?>
    </section>

    <script>
        function applyAdminBalancePrivacy(hidden) {
            var ids = ['hero-api-balance', 'kpi-deposits', 'kpi-sales'];
            ids.forEach(function (id) {
                var el = document.getElementById(id);
                if (!el) return;
                var realVal = el.getAttribute('data-real-value') || el.textContent;
                el.textContent = hidden ? '₦••••••' : realVal;
            });
            var eyeOpen = document.getElementById('ad2EyeOpen');
            var eyeClosed = document.getElementById('ad2EyeClosed');
            if (eyeOpen) eyeOpen.style.display = hidden ? 'none' : 'inline-block';
            if (eyeClosed) eyeClosed.style.display = hidden ? 'inline-block' : 'none';
        }

        function toggleAdminBalancePrivacy() {
            var hidden = false;
            try { hidden = localStorage.getItem('bc_adm_hide_bal') === '1'; } catch (e) {}
            hidden = !hidden;
            try { localStorage.setItem('bc_adm_hide_bal', hidden ? '1' : '0'); } catch (e) {}
            applyAdminBalancePrivacy(hidden);
        }

        document.addEventListener('DOMContentLoaded', function () {
            try {
                if (localStorage.getItem('bc_adm_hide_bal') === '1') {
                    applyAdminBalancePrivacy(true);
                }
            } catch (e) {}
        });

        function scrollAdminBankTrack(dir) {
            var track = document.getElementById('adminBankTrack');
            if (!track) return;
            var firstCard = track.querySelector('.ad2-bank');
            var step = firstCard ? (firstCard.getBoundingClientRect().width + 14) : 260;
            track.scrollBy({ left: dir * step, behavior: 'smooth' });
        }

        function updateAdminBankNav() {
            var track = document.getElementById('adminBankTrack');
            var nav = document.getElementById('adminBankNav');
            if (!track || !nav) return;
            nav.hidden = track.scrollWidth <= track.clientWidth + 2;
        }
        window.addEventListener('resize', updateAdminBankNav);
        document.addEventListener('DOMContentLoaded', updateAdminBankNav);

        function triggerAdminManualSync() {
            const btn = document.getElementById('syncBtnAdmin');
            const originalText = btn.innerHTML;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>SYNCING...';
            btn.disabled = true;

            fetch('ajax-sync-vendor-accounts.php?manual=1')
                .then(response => response.json())
                .then(data => {
                    console.log('Admin sync result:', data);
                    let messages = [];
                    if(data.payhub) messages.push("PayHub: " + data.payhub.message);
                    if(data.monnify) messages.push("Monnify: " + data.monnify.message);
                    if(data.payvessel) messages.push("Payvessel: " + data.payvessel.message);

                    Swal.fire({
                        title: 'Vendor Sync Result',
                        html: '<div class="text-start small">' + messages.join('<br>') + '</div>',
                        icon: 'info'
                    }).then(() => {
                        window.location.reload();
                    });
                })
                .catch(error => {
                    console.error('Sync error:', error);
                    Swal.fire('Error', 'Failed to communicate with sync server.', 'error');
                })
                .finally(() => {
                    btn.innerHTML = originalText;
                    btn.disabled = false;
                });
        }

        <?php if ($bc_is_saas_ed): ?>
        // Background sync for admin with source param
        fetch('ajax-sync-vendor-accounts.php?source=dashboard')
            .then(response => response.json())
            .then(data => {
                const hasNew = ['payhub', 'monnify', 'payvessel'].some(gw => data[gw] && data[gw].status === 'success');
                if (hasNew) {
                    setTimeout(() => { window.location.reload(); }, 2000);
                }
            });
        <?php endif; ?>
    </script>
    <?php if ($bc_is_saas_ed): ?>
    <!-- Addon Modals -->
    <?php
    $addon_details = [
        'apk' => [
            'title' => 'Android APK Development',
            'article' => 'The Android APK addon is a transformative tool for VTU vendors looking to dominate the mobile market. By providing a native application, you bypass the friction of mobile browsers, offering users a faster, more reliable way to access your services. This app is built on a high-performance framework ensuring zero lag even on entry-level devices.',
            'features' => [
                'One-Click Access: Users can open your store directly from their home screen.',
                'Push Notifications: Send instant alerts for successful wallet funding or promotional offers.',
                'Offline Viewing: Users can view their transaction history even with limited connectivity.',
                'Biometric Security: Secure transactions with Fingerprint and Face Unlock technology.',
                'Dynamic Branding: Automatic sync with your dashboard logo and color scheme.'
            ],
            'functions' => 'Functionally, the APK acts as a direct wrapper for your VTU services but enhanced with native capabilities. It manages secure session tokens, handles complex payment redirects internally, and provides high-fidelity receipt generation for sharing across social channels.'
        ],
        'ios' => [
            'title' => 'iOS App Development',
            'article' => 'Expanding into the iOS ecosystem is a mark of a premium VTU brand. Our iOS addon provides a native experience for iPhone and iPad users, leveraging Apple\'s fluid design system. This app ensures your business reaches a high-value demographic that prefers native security and performance.',
            'features' => [
                'Retina Optimized UI: Crystal clear icons and typography optimized for Apple displays.',
                'Keychain Integration: Securely store user credentials using iOS industry standards.',
                'Apple Ecosystem Trust: A native app significantly increases user trust and brand loyalty.',
                'Haptic Feedback: A premium feel for buttons and transaction confirmations.',
                'Universal Support: One app that works beautifully across all modern iPhone and iPad models.'
            ],
            'functions' => 'The iOS app functions as your platform\'s gateway on Apple hardware. It handles heavy encryption for API calls, supports native iOS gestures for navigation, and integrates with the system share sheet for rapid delivery of transaction details.'
        ],
        'playstore' => [
            'title' => 'Play Store Listing',
            'article' => 'Professionalism starts with availability. Listing your app on the Google Play Store removes the "Unknown Sources" security warning that often deters new users. Our team manages the entire submission process, ensuring your brand adheres to Google\'s stringent developer policies.',
            'features' => [
                'Verified Security: Your app is scanned by Play Protect, giving users peace of mind.',
                'ASO Optimization: We optimize your description and tags for better search ranking.',
                'Automatic Updates: When we release new features, your users get them automatically.',
                'User Analytics: Track installs, uninstalls, and active users via our developer console report.',
                'Global Availability: Reach potential users not just in Nigeria, but globally.'
            ],
            'functions' => 'This service functions as your technical liaison with Google. We handle content ratings, privacy policy requirements, and periodic updates needed to maintain compatibility with new Android versions, ensuring your app never goes obsolete.'
        ],
        'sms_bridge' => [
            'title' => 'PrintHub APP APK',
            'article' => 'The PrintHub APP APK is a powerful automation engine designed specifically for the **Print Hub Service**. It eliminates the need for manual transaction processing by acting as a real-time gateway between your incoming SMS notifications and the platform\'s vending engine, ensuring your printing business runs 24/7.',
            'features' => [
                'Full Automation: Automatically processes Print Hub transactions without any manual intervention.',
                'Multi-Service Support: Supports up to 6 major VTU services (Airtime, Data, Cable, etc.) depending on your active Print Hub configurations.',
                'SMS-Driven Logic: Instantly detects incoming SMS notifications on your designated phone number to trigger immediate fulfillment.',
                'High Reliability: Built to handle high volumes of transaction requests with minimal latency and high accuracy.',
                'Seamless Integration: Works directly with the phone number set in your Print Hub settings for effortless setup.'
            ],
            'functions' => 'When a customer request triggers an SMS to your designated Print Hub number, this APK captures the message and communicates directly with the platform to verify and fulfill the order. It supports 6 major services including Airtime and Data printing, ensuring your users receive their pins or top-ups instantly without requiring you to manually click "Process" for each transaction.'
        ]
    ];

    foreach($addon_details as $key => $detail):
        $price_key = ($key == 'playstore') ? 'playstore_listing_price' : (($key == 'sms_bridge') ? 'sms_bridge_price' : $key.'_development_price');
        $price = (float)getSuperAdminOption($price_key, '0');
    ?>
    <div class="modal fade" id="modal-addon-<?php echo $key; ?>" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold"><?php echo $detail['title']; ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4" style="max-height: 70vh; overflow-y: auto;">
                    <div class="mb-4">
                        <h6 class="fw-bold text-primary mb-2 border-bottom pb-1"><i class="bi bi-journal-text me-2"></i>About this Addon</h6>
                        <p class="text-muted small" style="line-height: 1.6; text-align: justify;"><?php echo $detail['article']; ?></p>
                    </div>

                    <div class="mb-4">
                        <h6 class="fw-bold text-primary mb-2 border-bottom pb-1"><i class="bi bi-stars me-2"></i>Key Features</h6>
                        <ul class="list-group list-group-flush">
                            <?php foreach($detail['features'] as $f): ?>
                            <li class="list-group-item px-0 py-2 border-0 d-flex align-items-start bg-transparent">
                                <i class="bi bi-check2-circle text-success me-2 mt-1"></i>
                                <span class="small text-muted"><?php echo $f; ?></span>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>

                    <div class="mb-4">
                        <h6 class="fw-bold text-primary mb-2 border-bottom pb-1"><i class="bi bi-gear-wide-connected me-2"></i>Functions & Mechanics</h6>
                        <p class="text-muted small" style="line-height: 1.6;"><?php echo $detail['functions']; ?></p>
                    </div>

                    <div class="bg-primary bg-opacity-10 p-3 rounded-4 border border-primary border-opacity-10 d-flex justify-content-between align-items-center mt-4">
                        <div>
                            <span class="d-block small text-primary text-uppercase fw-bold" style="letter-spacing: 0.5px;">One-Off Fee</span>
                            <h4 class="fw-bold mb-0 text-primary">₦<?php echo number_format($price, 2); ?></h4>
                        </div>
                        <form method="post">
                            <input type="hidden" name="addon-key" value="<?php echo $key; ?>">
                            <button type="button" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm" onclick="askPermissionSubBtn(this, 'Proceed to order <?php echo $detail['title']; ?> for ₦<?php echo number_format($price, 2); ?>? This will be debited from your wallet.');" name="buy-addon">Order Now</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
    <?php bc_adm_foot(); ?>
