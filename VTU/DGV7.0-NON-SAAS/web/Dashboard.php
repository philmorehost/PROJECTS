<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");

if(empty($get_logged_user_details["transaction_pin"])){
    header("Location: SecurityPIN.php");
    exit();
}

$select_user_vendor_status_message = mysqli_query($connection_server, "SELECT * FROM sas_vendor_status_messages WHERE vendor_id='" . $get_logged_user_details["vendor_id"] . "'");
if ($select_user_vendor_status_message && mysqli_num_rows($select_user_vendor_status_message) == 1) {
	$get_user_vendor_status_message = mysqli_fetch_array($select_user_vendor_status_message);
	if (($_SERVER['HTTP_X_PK_PREFETCH'] ?? '') !== '1' && !isset($_SESSION["product_purchase_response"]) && isset($_SESSION["user_session"])) {
		$user_vendor_status_message_template_encoded_text_array = array("{username}" => $get_logged_user_details["username"]);
		foreach ($user_vendor_status_message_template_encoded_text_array as $array_key => $array_val) {
			$user_vendor_status_message_template_text = str_replace($array_key, $array_val, $get_user_vendor_status_message["message"]);
		}
		$_SESSION["product_purchase_response"] = str_replace("\n", "<br/>", $user_vendor_status_message_template_text);
	}
}

// Master KYC Compliance Check
$is_kyc_compliant = ($get_logged_user_details['kyc_status'] == 2);
?>
<?php
// Plate app shell: one shared chrome for the signed-in console. The page keeps its own
// logic; only the <head>, the navigation and the footer come from the shell.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Dashboard | " . $get_all_site_details["site_title"]);
bc_app_sidebar();
bc_app_topbar(array("title" => "Dashboard", "crumb" => "Home / Dashboard"));

$dash_account_type = function_exists('bc_fintech_account_type')
    ? ucfirst(bc_fintech_account_type($get_logged_user_details) ?: 'personal')
    : accountLevel($get_logged_user_details["account_level"]);

$dash_crypto_on = isServiceEnabled('crypto_hub');
$dash_vcard_on  = isServiceEnabled('virtual_card');
$dash_gcard_on  = isServiceEnabled('gift_card');
$dash_money_count = ($dash_crypto_on ? 1 : 0) + ($dash_vcard_on ? 1 : 0) + ($dash_gcard_on ? 1 : 0);

$dash_vb_on          = isServiceEnabled('virtual_bank_display');
$dash_intl_on        = isServiceEnabled('intl_transfer');
$dash_finpay_on      = isServiceEnabled('finpay') && ($dash_intl_on || $dash_vb_on);
$dash_tuition_on     = isServiceEnabled('tuition');
$dash_intl_air_on    = isServiceEnabled('intl_airtime');
$dash_esim_on        = isServiceEnabled('esim');
$dash_receive_on     = isServiceEnabled('receive_payment');
$dash_pos_on         = isServiceEnabled('pos_request');
$dash_has_fintech    = $dash_vb_on || $dash_finpay_on || $dash_intl_on || $dash_tuition_on || $dash_intl_air_on || $dash_esim_on || $dash_receive_on || $dash_pos_on;
$dash_fintech_count  = ($dash_vb_on ? 1 : 0) + ($dash_finpay_on ? 1 : 0) + ($dash_intl_on ? 1 : 0) + ($dash_tuition_on ? 1 : 0) + ($dash_intl_air_on ? 1 : 0) + ($dash_esim_on ? 1 : 0) + ($dash_receive_on ? 1 : 0) + ($dash_pos_on ? 1 : 0);

$dash_ga_brand = array('title' => 'Global Airtime', 'has_giftcards' => false);
if ($dash_intl_air_on) {
    if (!function_exists('bc_intl_airtime_service_branding') && is_file(__DIR__ . '/../func/bc-intl-airtime.php')) {
        include_once __DIR__ . '/../func/bc-intl-airtime.php';
    }
    if (function_exists('bc_intl_airtime_service_branding')) {
        $dash_ga_brand = bc_intl_airtime_service_branding($connection_server, (int)($get_logged_user_details['vendor_id'] ?? 0));
    }
}

// Optimization DG6.7: 10-minute persistent cache using sas_dashboard_cache
$vid_stats = (int)$get_logged_user_details["vendor_id"];
$uname_stats = (string)$get_logged_user_details["username"];
$uname_stats_esc = mysqli_real_escape_string($connection_server, $uname_stats);

$stats_cache_key = 'user_stats_v2';
$stats_cache = null;
$q_cache = mysqli_query($connection_server, "SELECT cache_value FROM sas_dashboard_cache WHERE vendor_id='$vid_stats' AND username='$uname_stats_esc' AND cache_key='$stats_cache_key' AND expiry > NOW() ORDER BY expiry DESC LIMIT 1");
if ($q_cache && mysqli_num_rows($q_cache) > 0) {
    $decoded_cache = json_decode((string)(mysqli_fetch_assoc($q_cache)['cache_value'] ?? ''), true);
    if (is_array($decoded_cache) && isset($decoded_cache['deposit'], $decoded_cache['spent'])) {
        $stats_cache = $decoded_cache;
    }
}
if ($stats_cache === null) {
    $total_dep = 0.0;
    $stmt_dep = mysqli_prepare($connection_server, "SELECT COALESCE(SUM(discounted_amount), 0) as total FROM sas_transactions WHERE vendor_id=? AND LOWER(username)=LOWER(?) AND " . bc_sql_successful_deposit());
    if ($stmt_dep) {
        mysqli_stmt_bind_param($stmt_dep, "is", $vid_stats, $uname_stats);
        mysqli_stmt_execute($stmt_dep);
        $res_dep = mysqli_stmt_get_result($stmt_dep);
        $total_dep = (float)(($res_dep ? mysqli_fetch_assoc($res_dep)['total'] : 0) ?? 0);
        mysqli_stmt_close($stmt_dep);
    }
    $total_spent = 0.0;
    $stmt_spent = mysqli_prepare($connection_server, "SELECT COALESCE(SUM(discounted_amount), 0) as total FROM sas_transactions WHERE vendor_id=? AND LOWER(username)=LOWER(?) AND " . bc_sql_successful_sale());
    if ($stmt_spent) {
        mysqli_stmt_bind_param($stmt_spent, "is", $vid_stats, $uname_stats);
        mysqli_stmt_execute($stmt_spent);
        $res_spent = mysqli_stmt_get_result($stmt_spent);
        $total_spent = (float)(($res_spent ? mysqli_fetch_assoc($res_spent)['total'] : 0) ?? 0);
        mysqli_stmt_close($stmt_spent);
    }
    $stats_cache = ['deposit' => $total_dep, 'spent' => $total_spent];
    $cache_val = mysqli_real_escape_string($connection_server, json_encode($stats_cache));
    mysqli_query($connection_server, "DELETE FROM sas_dashboard_cache WHERE vendor_id='$vid_stats' AND username='$uname_stats_esc' AND cache_key IN ('$stats_cache_key','user_stats')");
    mysqli_query($connection_server, "INSERT INTO sas_dashboard_cache (vendor_id, username, cache_key, cache_value, expiry) VALUES ('$vid_stats', '$uname_stats_esc', '$stats_cache_key', '$cache_val', DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
}
$dash_deposit = '₦' . number_format((float)($stats_cache['deposit'] ?? 0), 2);
$dash_spent = '₦' . number_format((float)($stats_cache['spent'] ?? 0), 2);
$dash_balance = '₦' . toDecimal($get_logged_user_details["balance"], "2");

$hero_coins_on = isServiceEnabled('vtu_coins');
$hero_withdraw_on = isServiceEnabled('withdraw');
$vtu_details = ['total_points' => 0, 'streak_day' => 0, 'is_eligible' => false];
if ($hero_coins_on && function_exists('get_user_vtu_details')) {
    $vtu_details = get_user_vtu_details($get_logged_user_details["username"]);
}
$dash_ms = array();
if ($hero_coins_on) {
    if (!function_exists('bc_loyalty_get_user_spend_progress') && is_file(__DIR__ . '/../func/bc-spend-milestone.php')) {
        include_once __DIR__ . '/../func/bc-spend-milestone.php';
    }
    if (function_exists('bc_loyalty_get_user_spend_progress')) {
        $dash_ms = bc_loyalty_get_user_spend_progress($connection_server, (int)$get_logged_user_details["vendor_id"], (string)$get_logged_user_details["username"]);
    }
}
$v_id_dash = $get_logged_user_details["vendor_id"];
$nin_dash_enabled = isServiceEnabled('nin_card', $v_id_dash);
$bvn_dash_enabled = isServiceEnabled('bvn_verify', $v_id_dash);
?>
<style>
#pkAppWrap { max-width: 1440px; }
.dgd { color:#0f172a; }
.dgd * { box-sizing:border-box; }
.dgd-card { background:#fff; border:1px solid #e2e8f0; border-radius:18px; box-shadow:0 8px 26px rgba(15,23,42,.045); padding:24px; margin-bottom:24px; }
.dgd-alert { display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap; padding:18px 20px; border-radius:16px; margin-bottom:20px; border:1px solid #fde68a; background:#fffbeb; color:#78350f; }
.dgd-alert--primary { border-color:#bfdbfe; background:#eff6ff; color:#1e3a8a; }
.dgd-alert-main { display:flex; align-items:center; gap:12px; min-width:220px; flex:1; }
.dgd-alert-ico { width:42px; height:42px; border-radius:12px; background:rgba(245,158,11,.16); color:#d97706; display:grid; place-items:center; font-size:1.15rem; flex:none; }
.dgd-alert--primary .dgd-alert-ico { background:rgba(37,99,235,.12); color:#2563eb; }
.dgd-alert h4 { margin:0 0 3px; font-size:.95rem; font-weight:800; color:#0f172a; }
.dgd-alert p { margin:0; font-size:.8rem; color:#64748b; line-height:1.45; }
.dgd-alert-btn { display:inline-flex; align-items:center; justify-content:center; padding:9px 16px; border-radius:999px; background:#d97706; color:#fff !important; font-size:.78rem; font-weight:800; text-decoration:none; white-space:nowrap; }
.dgd-alert--primary .dgd-alert-btn { background:#2563eb; }
.dgd-bento { display:grid; grid-template-columns:minmax(0,7fr) minmax(0,5fr); gap:20px; margin-bottom:24px; }
.dgd-hero { position:relative; overflow:hidden; min-height:260px; padding:28px; border-radius:20px; color:#fff; background:linear-gradient(135deg,#1d4ed8 0%,#2563eb 42%,#312e81 100%); box-shadow:0 18px 38px rgba(30,64,175,.22); display:flex; flex-direction:column; justify-content:space-between; }
.dgd-hero::before, .dgd-hero::after { content:""; position:absolute; border-radius:50%; pointer-events:none; }
.dgd-hero::before { width:280px; height:280px; top:-120px; right:-100px; background:rgba(255,255,255,.11); filter:blur(8px); }
.dgd-hero::after { width:240px; height:240px; bottom:-130px; left:-50px; background:rgba(129,140,248,.22); filter:blur(10px); }
.dgd-hero-top { position:relative; z-index:1; display:flex; align-items:flex-start; justify-content:space-between; gap:18px; flex-wrap:wrap; }
.dgd-eyebrow { display:flex; align-items:center; gap:6px; color:rgba(219,234,254,.9); font-size:.68rem; font-weight:700; letter-spacing:.14em; text-transform:uppercase; margin-bottom:5px; }
.dgd-eye { border:0; background:transparent; color:#dbeafe; cursor:pointer; padding:2px; line-height:1; }
.dgd-eye:hover { color:#fff; }
.dgd-balance-row { display:flex; align-items:baseline; gap:10px; flex-wrap:wrap; }
.dgd-balance { margin:0; font-size:2.35rem; line-height:1.08; letter-spacing:-1.2px; font-weight:800; color:#fff; font-variant-numeric:tabular-nums; }
.dgd-ngn { font-size:.68rem; font-weight:800; letter-spacing:.04em; color:#a7f3d0; background:rgba(16,185,129,.22); border:1px solid rgba(110,231,183,.36); border-radius:999px; padding:2px 8px; }
.dgd-pills { display:flex; flex-wrap:wrap; gap:8px; margin-top:12px; }
.dgd-pill { display:inline-flex; align-items:center; gap:6px; padding:5px 10px; border-radius:9px; background:rgba(255,255,255,.14); border:1px solid rgba(255,255,255,.22); color:#fff !important; font-size:.69rem; font-weight:700; text-decoration:none; backdrop-filter:blur(8px); }
.dgd-pill:hover { background:rgba(255,255,255,.24); }
.dgd-pill i { color:#fde68a; font-size:.78rem; }
.dgd-account-pill { min-width:188px; padding:11px 13px; border-radius:12px; background:rgba(255,255,255,.11); border:1px solid rgba(255,255,255,.18); backdrop-filter:blur(8px); display:flex; flex-direction:column; gap:7px; }
.dgd-account-row { display:flex; align-items:center; justify-content:space-between; gap:16px; font-size:.71rem; }
.dgd-account-row span { color:rgba(219,234,254,.82); }
.dgd-account-row strong { color:#fff; font-weight:800; }
.dgd-account-div { height:1px; background:rgba(255,255,255,.16); }
.dgd-hero-actions { position:relative; z-index:1; display:grid; grid-template-columns:repeat(auto-fit,minmax(104px,1fr)); gap:10px; margin-top:22px; }
.dgd-action { display:flex; align-items:center; justify-content:center; gap:7px; min-height:44px; padding:9px 10px; border-radius:12px; background:rgba(255,255,255,.14); border:1px solid rgba(255,255,255,.24); color:#fff !important; font-size:.73rem; font-weight:700; line-height:1.2; text-decoration:none; text-align:center; transition:transform .15s ease,background .15s ease; }
.dgd-action:hover { background:rgba(255,255,255,.25); transform:translateY(-1px); }
.dgd-action--primary { background:#fff; border-color:#fff; color:#1d4ed8 !important; box-shadow:0 4px 12px rgba(15,23,42,.12); }
.dgd-action--primary:hover { background:#eff6ff; }
.dgd-action i { font-size:1rem; }
.dgd-action-tail { margin-left:-4px; }
.dgd-vb-wrap { position:relative; z-index:1; margin-top:12px; }
.dgd-vb-link { display:flex; align-items:center; justify-content:center; gap:8px; width:100%; padding:11px 14px; border-radius:999px; background:rgba(255,255,255,.13); border:1px solid rgba(255,255,255,.24); color:#fff !important; text-decoration:none; font-size:.8rem; font-weight:700; }
.dgd-vb-link:hover { background:rgba(255,255,255,.23); }
.dgd-side { display:flex; flex-direction:column; gap:16px; min-width:0; }
.dgd-stats { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; }
.dgd-stat { min-height:128px; padding:20px; border-radius:18px; color:#fff; box-shadow:0 8px 24px rgba(15,23,42,.09); }
.dgd-stat--in { background:linear-gradient(135deg,#059669,#0f766e); }
.dgd-stat--out { background:linear-gradient(135deg,#1e293b,#0f172a); border:1px solid rgba(71,85,105,.5); }
.dgd-stat-top { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:12px; }
.dgd-stat-top span:first-child { font-size:.73rem; font-weight:700; color:rgba(236,253,245,.9); }
.dgd-stat--out .dgd-stat-top span:first-child { color:#cbd5e1; }
.dgd-stat-ic { width:28px; height:28px; border-radius:50%; display:grid; place-items:center; background:rgba(255,255,255,.14); color:#a7f3d0; font-size:.82rem; }
.dgd-stat--out .dgd-stat-ic { color:#fda4af; }
.dgd-stat-val { font-size:1.5rem; font-weight:800; letter-spacing:-.5px; line-height:1.15; font-variant-numeric:tabular-nums; }
.dgd-stat-sub { margin-top:4px; font-size:.69rem; color:rgba(236,253,245,.82); }
.dgd-stat--out .dgd-stat-sub { color:#94a3b8; }
.dgd-coins { display:flex; flex-direction:column; justify-content:space-between; flex:1; min-height:150px; padding:20px; border-radius:18px; background:#fffbeb; border:1px solid #fde68a; color:#0f172a !important; text-decoration:none; box-shadow:0 8px 24px rgba(15,23,42,.04); }
.dgd-coins:hover { border-color:#fbbf24; }
.dgd-coins-top { display:flex; justify-content:space-between; gap:14px; align-items:flex-start; }
.dgd-coins-kicker { display:flex; align-items:center; gap:8px; flex-wrap:wrap; color:#92400e; font-size:.69rem; font-weight:800; text-transform:uppercase; letter-spacing:.08em; }
.dgd-coins-status { padding:2px 8px; border-radius:999px; background:#fef3c7; color:#92400e; font-size:.61rem; letter-spacing:0; text-transform:none; }
.dgd-coins-count { margin-top:4px; font-size:1.45rem; font-weight:800; line-height:1.15; color:#0f172a; }
.dgd-coins-count small { font-size:.8rem; color:#64748b; font-weight:600; }
.dgd-coins-btn { padding:8px 12px; border-radius:11px; background:#f59e0b; color:#fff; font-size:.7rem; font-weight:800; white-space:nowrap; }
.dgd-coins-progress { margin-top:14px; }
.dgd-coins-progress-label { display:flex; justify-content:space-between; gap:10px; margin-bottom:6px; font-size:.66rem; font-weight:700; color:#92400e; }
.dgd-bar { height:8px; border-radius:999px; background:#fde68a; overflow:hidden; }
.dgd-bar > span { display:block; height:100%; border-radius:999px; background:linear-gradient(90deg,#f59e0b,#fbbf24,#f59e0b); }
.dgd-coins-foot { display:flex; justify-content:space-between; gap:10px; margin-top:6px; font-size:.63rem; color:#64748b; }
.dgd-quick-grid { display:grid; gap:16px; margin-bottom:24px; }
.dgd-quick-card { display:flex; align-items:center; justify-content:space-between; gap:14px; padding:18px; border-radius:18px; background:#fff; border:1px solid #e2e8f0; box-shadow:0 8px 24px rgba(15,23,42,.045); text-decoration:none; color:#0f172a !important; transition:transform .18s ease,box-shadow .18s ease,border-color .18s ease; }
.dgd-quick-card:hover { transform:translateY(-2px); box-shadow:0 12px 26px rgba(15,23,42,.08); }
.dgd-quick-main { display:flex; align-items:center; gap:14px; min-width:0; }
.dgd-quick-ico { width:46px; height:46px; border-radius:13px; display:grid; place-items:center; font-size:1.12rem; flex:none; }
.dgd-quick-ico--amber { background:#fff7ed; color:#d97706; border:1px solid #ffedd5; }
.dgd-quick-ico--indigo { background:#eef2ff; color:#4f46e5; border:1px solid #e0e7ff; }
.dgd-quick-ico--pink { background:#fdf2f8; color:#db2777; border:1px solid #fce7f3; }
.dgd-quick-card h3 { margin:0 0 3px; font-size:.9rem; font-weight:800; color:#0f172a; }
.dgd-quick-card p { margin:0; font-size:.76rem; color:#64748b; }
.dgd-quick-card > i { color:#cbd5e1; font-size:1rem; flex:none; }
.dgd-section-head { display:flex; align-items:flex-start; justify-content:space-between; gap:16px; flex-wrap:wrap; margin-bottom:18px; }
.dgd-section-head h2, .dgd-card > h2.dgd-card-title { margin:0 0 3px; font-size:1rem; font-weight:800; color:#0f172a; }
.dgd-section-head p, .dgd-card-sub { margin:0; font-size:.76rem; color:#64748b; }
.dgd-live-badge { display:inline-flex; align-items:center; gap:6px; padding:5px 10px; border-radius:999px; background:#ecfdf5; border:1px solid #a7f3d0; color:#047857; font-size:.68rem; font-weight:700; white-space:nowrap; }
.dgd-live-badge span { width:6px; height:6px; border-radius:50%; background:#10b981; }
.dgd-fintech-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:16px; }
.dgd-fc-card { display:flex; flex-direction:column; justify-content:space-between; gap:14px; padding:16px; border-radius:14px; background:#f8fafc; border:1px solid #e2e8f0; color:#0f172a !important; text-decoration:none; transition:transform .18s ease,border-color .18s ease,box-shadow .18s ease; }
.dgd-fc-card:hover { transform:translateY(-2px); background:#fff; border-color:#cbd5e1; box-shadow:0 10px 24px rgba(15,23,42,.07); }
.dgd-fc-top { display:flex; align-items:flex-start; justify-content:space-between; gap:8px; margin-bottom:10px; }
.dgd-fc-ico { width:40px; height:40px; border-radius:12px; display:grid; place-items:center; font-size:1rem; flex:none; }
.dgd-fc-badge { padding:2px 7px; border-radius:6px; font-size:.6rem; font-weight:800; text-transform:uppercase; letter-spacing:.04em; white-space:nowrap; }
.dgd-fc-card h3 { margin:0 0 4px; font-size:.86rem; font-weight:800; line-height:1.35; color:#0f172a; }
.dgd-fc-card p { margin:0; font-size:.71rem; line-height:1.45; color:#64748b; }
.dgd-fc-foot { font-size:.64rem; font-weight:700; color:#94a3b8; }
.dgd-cta { background:linear-gradient(135deg,#eff6ff,#eef2ff); border:1px dashed #93c5fd; }
.dgd-cta .dgd-fc-ico { background:#2563eb; color:#fff; }
.dgd-cta h3 { color:#1d4ed8; }
.dgd-cta .dgd-fc-foot { color:#2563eb; font-size:.68rem; }
.dgd-tone-green { background:#d1fae5; color:#047857; }
.dgd-tone-blue { background:#dbeafe; color:#1d4ed8; }
.dgd-tone-sky { background:#e0f2fe; color:#0369a1; }
.dgd-tone-cyan { background:#cffafe; color:#0e7490; }
.dgd-tone-purple { background:#ede9fe; color:#6d28d9; }
.dgd-tone-amber { background:#fef3c7; color:#b45309; }
.dgd-tone-indigo { background:#e0e7ff; color:#4338ca; }
.dgd-tone-slate { background:#e2e8f0; color:#334155; }
.dgd-tone-pink { background:#fce7f3; color:#be185d; }
.dgd-tone-teal { background:#ccfbf1; color:#0f766e; }
.dgd-two-col { display:grid; grid-template-columns:minmax(0,8fr) minmax(0,4fr); gap:20px; margin-bottom:24px; }
.dgd-two-col .dgd-card { margin-bottom:0; }
.dgd .svc-tile { display:flex; flex-direction:column; align-items:center; text-align:center; height:100%; min-height:128px; padding:16px 10px 14px; border-radius:14px; background:#f8fafc; border:1px solid #e2e8f0; color:#0f172a; text-decoration:none; transition:transform .18s ease,border-color .18s ease,box-shadow .18s ease,background .18s ease; }
.dgd .svc-tile:hover { transform:translateY(-2px); background:#fff; border-color:#bfdbfe; box-shadow:0 10px 24px rgba(15,23,42,.07); }
.dgd .svc-ic { width:42px; height:42px; border-radius:12px; display:grid; place-items:center; font-size:1.1rem; margin-bottom:8px; flex:none; }
.dgd .svc-name { display:block; font-size:.8rem; font-weight:800; color:#0f172a; line-height:1.25; }
.dgd .svc-sub { display:block; margin-top:3px; font-size:.65rem; line-height:1.35; color:#64748b; }
.dgd .ic-amber { background:#fef3c7; color:#d97706; } .dgd .ic-blue { background:#dbeafe; color:#2563eb; }
.dgd .ic-purple { background:#ede9fe; color:#7c3aed; } .dgd .ic-teal { background:#ccfbf1; color:#0d9488; }
.dgd .ic-indigo { background:#e0e7ff; color:#4f46e5; } .dgd .ic-cyan { background:#cffafe; color:#0891b2; }
.dgd .ic-slate { background:#e2e8f0; color:#475569; } .dgd .ic-violet { background:#ede9fe; color:#7c3aed; }
.dgd-id-list { display:flex; flex-direction:column; gap:12px; }
.dgd-id-card { display:flex; align-items:center; justify-content:space-between; gap:14px; padding:15px; border-radius:14px; background:#f5f3ff; border:1px solid #ddd6fe; color:#0f172a !important; text-decoration:none; transition:transform .18s ease,border-color .18s ease; }
.dgd-id-card--sky { background:#f0f9ff; border-color:#bae6fd; }
.dgd-id-card:hover { transform:translateY(-2px); }
.dgd-id-main { display:flex; align-items:center; gap:13px; min-width:0; }
.dgd-id-ico { width:44px; height:44px; border-radius:13px; display:grid; place-items:center; font-size:1.05rem; flex:none; }
.dgd-id-card h3 { margin:0 0 2px; font-size:.86rem; font-weight:800; color:#0f172a; }
.dgd-id-card p { margin:0; font-size:.72rem; color:#64748b; }
.dgd-id-card > i { color:#a78bfa; flex:none; }
.dgd-id-card--sky > i { color:#38bdf8; }
.dgd-tx-head { display:flex; align-items:center; justify-content:space-between; gap:18px; flex-wrap:wrap; padding-bottom:18px; border-bottom:1px solid #f1f5f9; margin-bottom:4px; }
.dgd-tx-title { display:flex; align-items:center; gap:11px; }
.dgd-tx-title .dgd-tx-ico { width:34px; height:34px; border-radius:10px; background:#eff6ff; color:#2563eb; display:grid; place-items:center; font-size:.92rem; }
.dgd-tx-title h2 { margin:0 0 2px; font-size:.95rem; font-weight:800; }
.dgd-tx-title p { margin:0; font-size:.68rem; color:#64748b; }
.dgd-tx-tools { display:flex; align-items:center; gap:12px; flex-wrap:wrap; }
.dgd-search-box { position:relative; display:flex; align-items:center; }
.dgd-search-box i { position:absolute; left:12px; color:#94a3b8; font-size:.8rem; pointer-events:none; }
.dgd-search-box input { width:210px; max-width:100%; padding:8px 12px 8px 32px; border-radius:10px; border:1px solid #e2e8f0; background:#f8fafc; color:#334155; font-size:.72rem; outline:none; }
.dgd-search-box input:focus { border-color:#60a5fa; background:#fff; box-shadow:0 0 0 3px rgba(59,130,246,.1); }
.dgd-view-all { color:#2563eb !important; font-size:.73rem; font-weight:800; text-decoration:none; white-space:nowrap; }
.dgd-view-all:hover { text-decoration:underline; }
.dgd-tx-host .card { border:0 !important; box-shadow:none !important; border-radius:0 !important; margin-top:0 !important; background:transparent !important; }
.dgd-tx-host > .card > .card-header, .dgd-tx-host > .card > .px-4.pt-3 { display:none !important; }
.dgd-tx-host .table-responsive { border-radius:12px; }
.dgd-tx-host table { width:100%; border-collapse:collapse; }
.dgd-tx-host thead { background:#f8fafc; }
.dgd-tx-host th { color:#64748b !important; font-size:.66rem !important; font-weight:800 !important; letter-spacing:.05em; text-transform:uppercase; border-bottom:1px solid #e2e8f0 !important; }
.dgd-tx-host td { font-size:.75rem; border-color:#f1f5f9 !important; }
.dgd-tx-host tr:hover td { background:#f8fafc; }
.dgd-accounts .da-dashboard-accounts { margin-bottom:24px; }
@media (max-width: 1180px) { .dgd-bento { grid-template-columns:1fr; } .dgd-two-col { grid-template-columns:1fr; } .dgd-fintech-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media (max-width: 767px) { .dgd-card { padding:18px; } .dgd-hero { padding:22px; } .dgd-balance { font-size:1.85rem; } .dgd-quick-grid { grid-template-columns:1fr !important; } .dgd-hero-actions { grid-template-columns:repeat(2,minmax(0,1fr)); } .dgd-fintech-grid { grid-template-columns:1fr; } .dgd-tx-tools { width:100%; } .dgd-search-box, .dgd-search-box input { width:100%; } .dgd-stats { gap:12px; } .dgd-stat { padding:16px; } .dgd-stat-val { font-size:1.14rem; } .dgd-alert { padding:16px; } }
@media (max-width: 480px) { .dgd-stats { grid-template-columns:1fr; } .dgd-account-pill { width:100%; } }
</style>

<section class="section dashboard dgd">
    <?php if(!$is_kyc_compliant && $get_logged_user_details["kyc_status"] != 1 && isKYCEnforced()): ?>
    <div class="dgd-alert">
        <div class="dgd-alert-main">
            <div class="dgd-alert-ico"><i class="bi bi-exclamation-triangle-fill"></i></div>
            <div>
                <h4>Identity Verification Required</h4>
                <p>To comply with regulations and unlock full bank transfer features, please complete your KYC.</p>
            </div>
        </div>
        <a href="KYCVerification.php" class="dgd-alert-btn">Start KYC Now</a>
    </div>
    <?php elseif(isset($needs_media_kyc) && $needs_media_kyc && isKYCEnforced()): ?>
    <div class="dgd-alert dgd-alert--primary">
        <div class="dgd-alert-main">
            <div class="dgd-alert-ico"><i class="bi bi-shield-lock-fill"></i></div>
            <div>
                <h4>Identity Verification Required</h4>
                <p>Complete your KYC verification to unlock full transaction access.</p>
            </div>
        </div>
        <a href="KYCVerification.php" class="dgd-alert-btn">Verify Now</a>
    </div>
    <?php endif; ?>

    <?php if($get_logged_user_details["kyc_status"] == 1): ?>
    <div class="dgd-alert">
        <div class="dgd-alert-main">
            <div class="dgd-alert-ico"><i class="bi bi-clock-history"></i></div>
            <div>
                <h4>Verification in Progress</h4>
                <p>Your identity documents are currently being reviewed. We will notify you once approved.</p>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- 1. ELEVATED BENTO-GRID HERO SECTION -->
    <section class="dgd-bento">
        <div class="dgd-hero">
            <div class="dgd-hero-top">
                <div>
                    <div class="dgd-eyebrow">Available Balance
                        <button type="button" class="dgd-eye" id="dgdEyeBtn" onclick="dgdToggleBalance()" title="Show/Hide Balance" aria-label="Show or hide balance">
                            <i class="bi bi-eye" id="dgdEyeOpen"></i><i class="bi bi-eye-slash" id="dgdEyeClosed" style="display:none;"></i>
                        </button>
                    </div>
                    <div class="dgd-balance-row">
                        <h2 class="dgd-balance" id="dgdMainBalance" data-real="<?php echo htmlspecialchars($dash_balance, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($dash_balance, ENT_QUOTES, 'UTF-8'); ?></h2>
                        <span class="dgd-ngn">NGN</span>
                    </div>
                    <div class="dgd-pills">
                        <?php if ($hero_coins_on): ?>
                        <a href="CoinConversion.php" class="dgd-pill"><i class="bi bi-gift-fill"></i> Bonus</a>
                        <?php endif; ?>
                        <?php if ($hero_withdraw_on): ?>
                        <a href="SendFund.php" class="dgd-pill"><i class="bi bi-wallet2"></i> W2B</a>
                        <?php endif; ?>
                        <span class="dgd-pill"><i class="bi bi-globe2"></i> Web Active</span>
                    </div>
                </div>
                <div class="dgd-account-pill">
                    <div class="dgd-account-row"><span>Account Type</span><strong><?php echo htmlspecialchars($dash_account_type, ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    <div class="dgd-account-div"></div>
                    <div class="dgd-account-row"><span>Username</span><strong>@<?php echo htmlspecialchars($get_logged_user_details["username"], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                </div>
            </div>

            <div class="dgd-hero-actions">
                <?php if (isServiceEnabled('wallet_funding_card')): ?>
                <a href="Fund.php" class="dgd-action dgd-action--primary"><i class="bi bi-plus-lg"></i><span>Fund</span><span class="dgd-action-tail"> Wallet</span></a>
                <?php endif; ?>
                <?php if (isServiceEnabled('manual_funding')): ?>
                <a href="SubmitPayment.php" class="dgd-action"><i class="bi bi-arrow-left-right"></i><span>Transfer</span></a>
                <?php endif; ?>
                <?php if (isServiceEnabled('share_fund')): ?>
                <a href="ShareFund.php" class="dgd-action"><i class="bi bi-share"></i><span>Share Link</span></a>
                <?php endif; ?>
                <?php if (isServiceEnabled('manual_funding')): ?>
                <a href="SubmitPayment.php" class="dgd-action"><i class="bi bi-cash-stack"></i><span>Submit Payment</span></a>
                <?php endif; ?>
                <?php if (isServiceEnabled('crypto_hub')): ?>
                <a href="CryptoHub.php" class="dgd-action"><i class="bi bi-currency-bitcoin"></i><span>Crypto</span></a>
                <?php endif; ?>
            </div>

            <?php if (isServiceEnabled('virtual_bank_display')): ?>
            <div class="dgd-vb-wrap">
                <a href="VirtualBanks.php" class="dgd-vb-link"><i class="bi bi-bank2"></i> Fund via Virtual Bank</a>
            </div>
            <?php endif; ?>
        </div>

        <div class="dgd-side">
            <div class="dgd-stats">
                <div class="dgd-stat dgd-stat--in">
                    <div class="dgd-stat-top"><span>Total Deposit</span><span class="dgd-stat-ic"><i class="bi bi-arrow-down"></i></span></div>
                    <div class="dgd-stat-val" id="dgdDeposit" data-real="<?php echo htmlspecialchars($dash_deposit, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($dash_deposit, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="dgd-stat-sub">All money in</div>
                </div>
                <div class="dgd-stat dgd-stat--out">
                    <div class="dgd-stat-top"><span>Total Spent</span><span class="dgd-stat-ic"><i class="bi bi-arrow-up"></i></span></div>
                    <div class="dgd-stat-val" id="dgdSpent" data-real="<?php echo htmlspecialchars($dash_spent, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($dash_spent, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="dgd-stat-sub">All money out</div>
                </div>
            </div>

            <?php if ($hero_coins_on): ?>
            <a href="PointsHistory.php" class="dgd-coins">
                <div>
                    <div class="dgd-coins-top">
                        <div>
                            <div class="dgd-coins-kicker">VTU Coins
                                <span class="dgd-coins-status"><?php echo ((int)($vtu_details['streak_day'] ?? 0) > 0) ? htmlspecialchars($vtu_details['streak_day'] . ' day streak', ENT_QUOTES, 'UTF-8') : 'No active streak'; ?></span>
                            </div>
                            <div class="dgd-coins-count"><?php echo number_format((int)($vtu_details['total_points'] ?? 0)); ?> <small>Coins</small></div>
                        </div>
                        <span class="dgd-coins-btn"><?php echo !empty($vtu_details['is_eligible']) ? "Earn today's bonus!" : 'Bonus Claimed'; ?></span>
                    </div>
                </div>
                <?php if (!empty($dash_ms['enabled']) && (int)($dash_ms['reward_coins'] ?? 0) > 0): ?>
                <div class="dgd-coins-progress">
                    <div class="dgd-coins-progress-label">
                        <span>Spend ₦<?php echo number_format((float)$dash_ms['target_amount']); ?> &rarr; <?php echo number_format((int)$dash_ms['reward_coins']); ?> Coins</span>
                        <span><?php echo (int)$dash_ms['percent']; ?>%</span>
                    </div>
                    <div class="dgd-bar"><span style="width:<?php echo max(0, min(100, (int)$dash_ms['percent'])); ?>%;"></span></div>
                    <div class="dgd-coins-foot">
                        <span>₦<?php echo number_format((float)$dash_ms['current_cycle_spend'], 0); ?> spent</span>
                        <span>₦<?php echo number_format((float)$dash_ms['remaining_amount'], 0); ?> left</span>
                    </div>
                </div>
                <?php endif; ?>
            </a>
            <?php endif; ?>
        </div>
    </section>

    <!-- DGV7 Phase 2: wallets, tier badge, live rates, upgrade trigger -->
    <div class="dgd-accounts">
        <?php include(__DIR__ . "/../func/bc-dashboard-accounts.php"); ?>
    </div>

    <!-- 2. QUICK ACCESS HIGHLIGHT STRIP -->
    <?php if ($dash_money_count > 0): ?>
    <section class="dgd-quick-grid" style="grid-template-columns:repeat(<?php echo (int)$dash_money_count; ?>,minmax(0,1fr));">
        <?php if ($dash_crypto_on): ?>
        <a href="CryptoHub.php" class="dgd-quick-card">
            <div class="dgd-quick-main">
                <div class="dgd-quick-ico dgd-quick-ico--amber"><i class="bi bi-currency-bitcoin"></i></div>
                <div><h3>Crypto Hub</h3><p>Buy, sell &amp; swap crypto</p></div>
            </div>
            <i class="bi bi-chevron-right"></i>
        </a>
        <?php endif; ?>
        <?php if ($dash_vcard_on): ?>
        <a href="VirtualCard.php" class="dgd-quick-card">
            <div class="dgd-quick-main">
                <div class="dgd-quick-ico dgd-quick-ico--indigo"><i class="bi bi-credit-card-2-front"></i></div>
                <div><h3>Virtual Dollar Card</h3><p>Global payments, simplified</p></div>
            </div>
            <i class="bi bi-chevron-right"></i>
        </a>
        <?php endif; ?>
        <?php if ($dash_gcard_on): ?>
        <a href="GiftCard.php" class="dgd-quick-card">
            <div class="dgd-quick-main">
                <div class="dgd-quick-ico dgd-quick-ico--pink"><i class="bi bi-gift"></i></div>
                <div><h3>Gift Cards</h3><p>Buy &amp; trade gift cards</p></div>
            </div>
            <i class="bi bi-chevron-right"></i>
        </a>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- 3. GLOBAL & FINTECH SERVICES -->
    <?php if ($dash_has_fintech): ?>
    <section id="global-services" class="dgd-card">
        <div class="dgd-section-head">
            <div>
                <h2>Global &amp; Fintech Services</h2>
                <p>Multi-currency wallets, cross-border payouts, tuition, Travel eSIM &amp; merchant tools.</p>
            </div>
            <span class="dgd-live-badge"><span></span><?php echo (int)$dash_fintech_count; ?> Live Services</span>
        </div>
        <div class="dgd-fintech-grid">
            <?php if ($dash_vb_on): ?>
            <a href="VirtualBanks.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-blue"><i class="bi bi-bank2"></i></span><span class="dgd-fc-badge dgd-tone-green">NGN Banks</span></div>
                    <h3>Virtual Accounts</h3>
                    <p>Copyable bank details &amp; live inflow table.</p>
                </div>
                <span class="dgd-fc-foot">Dedicated NGN accounts</span>
            </a>
            <?php endif; ?>
            <?php if ($dash_finpay_on): ?>
            <a href="FinPay.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-green"><i class="bi bi-currency-exchange"></i></span><span class="dgd-fc-badge dgd-tone-green">NEW</span></div>
                    <h3>FinPay Multi-Currency</h3>
                    <p>GHS &amp; USD virtual accounts, Wire &amp; Pay to China.</p>
                </div>
                <span class="dgd-fc-foot">GHS • USD • China</span>
            </a>
            <?php endif; ?>
            <?php if ($dash_intl_on): ?>
            <a href="IntlTransfer.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-blue"><i class="bi bi-globe"></i></span><span class="dgd-fc-badge dgd-tone-blue">NEW</span></div>
                    <h3>Send Money Abroad</h3>
                    <p>Global transfers, stablecoins, invoices &amp; virtual accounts.</p>
                </div>
                <span class="dgd-fc-foot">Global • USDC/WUSD</span>
            </a>
            <?php endif; ?>
            <?php if ($dash_tuition_on): ?>
            <a href="Tuition.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-sky"><i class="bi bi-mortarboard"></i></span><span class="dgd-fc-badge dgd-tone-sky">NEW</span></div>
                    <h3>Pay Tuition Worldwide</h3>
                    <p>Global university fees with ID pre-validation.</p>
                </div>
                <span class="dgd-fc-foot">160+ Universities</span>
            </a>
            <?php endif; ?>
            <?php if ($dash_intl_air_on): ?>
            <a href="GlobalAirtime.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-cyan"><i class="bi bi-globe2"></i></span><span class="dgd-fc-badge dgd-tone-cyan">NEW</span></div>
                    <h3><?php echo htmlspecialchars($dash_ga_brand['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
                    <p><?php echo !empty($dash_ga_brand['has_giftcards']) ? 'Cross-border airtime &amp; digital gift cards in NGN.' : 'Instant cross-border mobile top-ups in NGN.'; ?></p>
                </div>
                <span class="dgd-fc-foot">170+ Countries</span>
            </a>
            <?php endif; ?>
            <?php if ($dash_esim_on): ?>
            <a href="ESIM.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-purple"><i class="bi bi-sim"></i></span><span class="dgd-fc-badge dgd-tone-purple">NEW</span></div>
                    <h3>Travel eSIM</h3>
                    <p>Instant global data plans &amp; QR code activation.</p>
                </div>
                <span class="dgd-fc-foot">190+ Countries</span>
            </a>
            <?php endif; ?>
            <?php if ($dash_receive_on): ?>
            <a href="Receive.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-amber"><i class="bi bi-link-45deg"></i></span><span class="dgd-fc-badge dgd-tone-amber">Instant</span></div>
                    <h3>Payment Links</h3>
                    <p>Create shareable checkout &amp; invoice links.</p>
                </div>
                <span class="dgd-fc-foot">Zero Setup</span>
            </a>
            <?php endif; ?>
            <?php if ($dash_pos_on): ?>
            <a href="POSRequest.php" class="dgd-fc-card">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico dgd-tone-indigo"><i class="bi bi-credit-card"></i></span><span class="dgd-fc-badge dgd-tone-indigo">Merchant</span></div>
                    <h3>POS Terminals</h3>
                    <p>Request a business point-of-sale terminal.</p>
                </div>
                <span class="dgd-fc-foot">Fast Settlement</span>
            </a>
            <?php endif; ?>
            <a href="KYCVerification.php" class="dgd-fc-card dgd-cta">
                <div>
                    <div class="dgd-fc-top"><span class="dgd-fc-ico"><i class="bi bi-shield-check"></i></span></div>
                    <h3>Identity &amp; KYC Hub</h3>
                    <p>Complete identity verification and unlock full transaction access.</p>
                </div>
                <span class="dgd-fc-foot">Verify now &rarr;</span>
            </a>
        </div>
    </section>
    <?php endif; ?>

    <!-- 4. ALL SERVICES & IDENTITY SERVICES -->
    <section class="dgd-two-col">
        <div id="all-services" class="dgd-card">
            <h2 class="dgd-card-title">All Services</h2>
            <p class="dgd-card-sub" style="margin-bottom:18px;">Everything you can buy, pay and print — in one place.</p>
            <div class="row row-cols-2 row-cols-sm-3 row-cols-lg-4 g-3">
                <?php if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('pay-bills')): ?>
                <div class="col">
                    <a href="Hub.php?g=pay-bills" class="svc-tile">
                        <span class="svc-ic ic-amber"><i class="bi bi-lightning-charge"></i></span>
                        <span class="svc-name">Pay Bills</span>
                        <span class="svc-sub">Data, airtime, cable, power &amp; more</span>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('wallet-transfers')): ?>
                <div class="col">
                    <a href="Hub.php?g=wallet-transfers" class="svc-tile">
                        <span class="svc-ic ic-blue"><i class="bi bi-wallet2"></i></span>
                        <span class="svc-name">Wallet &amp; Transfers</span>
                        <span class="svc-sub"><?php echo htmlspecialchars(implode(', ', array_filter(array('Fund & send', ($dash_vcard_on || $dash_gcard_on) ? 'cards' : '', $dash_crypto_on ? 'crypto' : ''))), ENT_QUOTES, 'UTF-8'); ?></span>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('verify-print')): ?>
                <div class="col">
                    <a href="Hub.php?g=verify-print" class="svc-tile">
                        <span class="svc-ic ic-purple"><i class="bi bi-briefcase"></i></span>
                        <span class="svc-name">Verify &amp; Print</span>
                        <span class="svc-sub">NIN slips &amp; BVN checks</span>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (isServiceEnabled('data_card')): ?>
                <div class="col">
                    <a href="PrintHub.php" class="svc-tile">
                        <span class="svc-ic ic-teal"><i class="bi bi-printer"></i></span>
                        <span class="svc-name">PrintHub</span>
                        <span class="svc-sub">Data cards &amp; printing</span>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('tools-api')): ?>
                <div class="col">
                    <a href="Hub.php?g=tools-api" class="svc-tile">
                        <span class="svc-ic ic-indigo"><i class="bi bi-building"></i></span>
                        <span class="svc-name">Tools &amp; API</span>
                        <span class="svc-sub">Account tools &amp; pricing</span>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('history-tools')): ?>
                <div class="col">
                    <a href="Hub.php?g=history-tools" class="svc-tile">
                        <span class="svc-ic ic-cyan"><i class="bi bi-clock-history"></i></span>
                        <span class="svc-name">History &amp; Tools</span>
                        <span class="svc-sub">Transactions, orders &amp; tools</span>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (!function_exists('bc_app_group_has_visible') || bc_app_group_has_visible('settings-help')): ?>
                <div class="col">
                    <a href="Hub.php?g=settings-help" class="svc-tile">
                        <span class="svc-ic ic-slate"><i class="bi bi-gear"></i></span>
                        <span class="svc-name">Settings &amp; Help</span>
                        <span class="svc-sub">Account, guide &amp; support</span>
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div id="identity-services" class="dgd-card">
            <h2 class="dgd-card-title">Identity Services</h2>
            <p class="dgd-card-sub" style="margin-bottom:18px;">Verify and print official identity documents.</p>
            <div class="dgd-id-list">
                <?php if ($nin_dash_enabled): ?>
                <a href="NINCard.php" class="dgd-id-card">
                    <div class="dgd-id-main">
                        <span class="dgd-id-ico dgd-tone-purple"><i class="bi bi-person-vcard"></i></span>
                        <div><h3>NIN Slip</h3><p>Generate &amp; print NIN card</p></div>
                    </div>
                    <i class="bi bi-chevron-right"></i>
                </a>
                <?php endif; ?>
                <?php if ($bvn_dash_enabled): ?>
                <a href="BVNVerification.php" class="dgd-id-card dgd-id-card--sky">
                    <div class="dgd-id-main">
                        <span class="dgd-id-ico dgd-tone-sky"><i class="bi bi-shield-check"></i></span>
                        <div><h3>BVN Verification</h3><p>Secure identity check</p></div>
                    </div>
                    <i class="bi bi-chevron-right"></i>
                </a>
                <?php endif; ?>
                <?php if (!$nin_dash_enabled && !$bvn_dash_enabled): ?>
                <p class="dgd-card-sub" style="margin:0;">Identity services are not enabled for your account yet.</p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- 5. RECENT TRANSACTIONS -->
    <section id="transactions" class="dgd-card dgd-tx">
        <div class="dgd-tx-head">
            <div class="dgd-tx-title">
                <span class="dgd-tx-ico"><i class="bi bi-clock-history"></i></span>
                <div>
                    <h2>Recent Transactions</h2>
                    <p>Track your latest deposits, bill payments &amp; transfers</p>
                </div>
            </div>
            <div class="dgd-tx-tools">
                <form method="get" action="Transactions.php" class="dgd-search-box">
                    <i class="bi bi-search"></i>
                    <input name="searchq" type="text" placeholder="Search reference..." required>
                </form>
                <a href="Transactions.php" class="dgd-view-all">View All</a>
            </div>
        </div>
        <div class="dgd-tx-host">
            <?php $short_trans_embed = true; include("../func/short-trans.php"); unset($short_trans_embed); ?>
        </div>
    </section>
</section>

<script>
function copyAccount(accountNumber) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(accountNumber).then(function () {
            if (window.Swal) Swal.fire({ icon: 'success', title: 'Copied!', text: 'Account number copied: ' + accountNumber, timer: 2000, showConfirmButton: false });
        }).catch(function (err) { console.error('Failed to copy: ', err); });
    }
}
(function () {
    var hidden = false;
    try { hidden = localStorage.getItem('dgd_hide_balance') === '1'; } catch (e) {}
    function apply() {
        ['dgdMainBalance', 'dgdDeposit', 'dgdSpent'].forEach(function (id) {
            var el = document.getElementById(id);
            if (!el) return;
            if (el.getAttribute('data-real') === null) el.setAttribute('data-real', el.textContent);
            el.textContent = hidden ? '₦••••••' : el.getAttribute('data-real');
        });
        var open = document.getElementById('dgdEyeOpen');
        var closed = document.getElementById('dgdEyeClosed');
        if (open && closed) {
            open.style.display = hidden ? 'none' : '';
            closed.style.display = hidden ? '' : 'none';
        }
    }
    window.dgdToggleBalance = function () {
        hidden = !hidden;
        try { localStorage.setItem('dgd_hide_balance', hidden ? '1' : '0'); } catch (e) {}
        apply();
        if (typeof window.daToggleBalances === 'function') {
            try {
                var daHidden = localStorage.getItem('bc_da_hide_balances') === '1';
                if (daHidden !== hidden) window.daToggleBalances();
            } catch (e) {}
        }
    };
    apply();
})();
</script>
<script src="/asset/biometric-handler.js" defer></script>
<script>
    // Async Virtual Account Sync with throttling (Added in Branch DG6.7)
    fetch('ajax-sync-accounts.php?source=dashboard')
        .then(response => response.json())
        .then(data => {
            console.log('Sync result:', data);
            const hasNew = ['payhub', 'paystack', 'monnify', 'payvessel'].some(gw => data[gw] && data[gw].status === 'success');
            if (hasNew) {
                setTimeout(() => { window.location.reload(); }, 2000);
            }
        })
        .catch(error => console.error('Sync error:', error));

    document.addEventListener('DOMContentLoaded', () => {
        if (!window.PublicKeyCredential || !window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable) return;
        const params = new URLSearchParams(window.location.search);
        const isOnboarding = params.get('onboarding') === '1';
        if (!isOnboarding && localStorage.getItem('biometric_prompt_dismissed')) return;

        window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()
            .then(available => {
                if (!available) return null;
                return fetch('biometric-ajax.php?action=status', { credentials: 'same-origin' }).then(r => r.json());
            })
            .then(statusData => {
                if (!statusData || statusData.status !== 'success') return;
                if (statusData.registered) {
                    try { localStorage.setItem('biometric_registered', '1'); } catch (e) {}
                    return;
                }
                setTimeout(() => {
                    Swal.fire({
                        title: 'Enable Biometric Login?',
                        text: 'Sign in faster and securely next time using your fingerprint or face recognition.',
                        icon: 'info',
                        showCancelButton: true,
                        confirmButtonText: 'Enable Now',
                        cancelButtonText: 'Maybe Later',
                        confirmButtonColor: '#0d6efd'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            registerBiometric();
                        } else {
                            try { localStorage.setItem('biometric_prompt_dismissed', '1'); } catch (e) {}
                        }
                    });
                }, isOnboarding ? 600 : 1500);
            })
            .catch(() => {});
    });
</script>
<?php
if (!function_exists('bc_promo_resolve_active_ad') && is_file(__DIR__ . '/../func/bc-promo-ads.php')) {
    include_once __DIR__ . '/../func/bc-promo-ads.php';
}
if (function_exists('bc_promo_resolve_active_ad')) {
    $__dash_promo_ad = bc_promo_resolve_active_ad($connection_server, (int)$get_logged_user_details['vendor_id']);
    if ($__dash_promo_ad) {
        $__promo_login_seq = !empty($_SESSION['promo_ad_login_seq'])
            ? (string)$_SESSION['promo_ad_login_seq']
            : substr(hash('sha256', (string)session_id() . ':' . (string)$get_logged_user_details['username']), 0, 12);
        echo bc_promo_ad_render_web_modal($__dash_promo_ad, $__promo_login_seq);
    }
}
?>
<?php bc_app_foot(); ?>
