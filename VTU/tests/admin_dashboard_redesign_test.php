<?php
/**
 * Admin Dashboard (bc-admin) & Plate Admin Shell Redesign Regression Test.
 * Verifies edition parity, PHP parse validity, back-office/vitals contracts,
 * and full sandboxed HTML rendering for both SAAS and NON-SAAS modes.
 */

$root = dirname(__DIR__);
$saas = $root . '/DGV7.0-SAAS';
$nons = $root . '/DGV7.0-NON-SAAS';

$checks = 0;
function adr_chk($cond, $label) {
    global $checks;
    $checks++;
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}

// 1. Edition parity on bc-admin/Dashboard.php and func/admin-short-trans.php
foreach (array('bc-admin/Dashboard.php', 'func/admin-short-trans.php') as $rel) {
    $a = file_get_contents($saas . '/' . $rel);
    $b = file_get_contents($nons . '/' . $rel);
    adr_chk(is_string($a) && is_string($b) && $a === $b, "edition byte-parity: $rel");
}

// 2. Syntax parse check across all modified files in both editions
foreach (array($saas, $nons) as $edBase) {
    foreach (array('bc-admin/Dashboard.php', 'func/admin-short-trans.php', 'func/bc-plate-admin.php') as $rel) {
        $src = file_get_contents($edBase . '/' . $rel);
        adr_chk(is_string($src) && $src !== '', basename($edBase) . " $rel readable");
        token_get_all($src, TOKEN_PARSE);
        $checks++;
    }
}

// 3. Static contracts on bc-admin/Dashboard.php, func/admin-short-trans.php, func/bc-plate-admin.php
foreach (array('DGV7.0-SAAS' => $saas, 'DGV7.0-NON-SAAS' => $nons) as $ed => $edBase) {
    $dash = file_get_contents($edBase . '/bc-admin/Dashboard.php');
    $plate = file_get_contents($edBase . '/func/bc-plate-admin.php');
    $trans = file_get_contents($edBase . '/func/admin-short-trans.php');

    adr_chk(strpos($dash, 'fintech redesign v4') !== false, "$ed Dashboard keeps v4 marker");
    adr_chk(strpos($dash, 'bc_sql_successful_deposit()') !== false, "$ed Dashboard uses deposit predicate");
    adr_chk(strpos($dash, 'bc_sql_successful_sale()') !== false, "$ed Dashboard uses sale predicate");
    adr_chk(strpos($dash, 'bc_is_saas_edition') !== false, "$ed Dashboard loads edition marker");
    adr_chk(substr_count($dash, '>Add Funds</a>') === 1, "$ed Dashboard has single Add Funds CTA");
    $fund_pos = strpos($dash, 'href="Fund.php"');
    $gate_pos = strrpos(substr($dash, 0, $fund_pos), 'if ($bc_is_saas_ed)');
    adr_chk($fund_pos !== false && $gate_pos !== false && ($fund_pos - $gate_pos) < 400, "$ed Add Funds is SAAS-gated");
    adr_chk(strpos($dash, 'href="VendorPortal.php"') !== false, "$ed Dashboard keeps hero Portal pill");
    $vp_pos = strpos($dash, 'href="VendorPortal.php"');
    $vp_gate = strrpos(substr($dash, 0, $vp_pos), 'if ($bc_is_saas_ed)');
    adr_chk($vp_pos !== false && $vp_gate !== false && ($vp_pos - $vp_gate) < 300, "$ed hero Portal pill is SAAS-gated");
    adr_chk(substr_count($dash, 'RenewSubscription.php') === 1, "$ed RenewSubscription is SAAS-gated");
    $sub_pos = strpos($dash, 'Subscription Plan (SAAS only)');
    $sub_gate = strpos($dash, 'if ($bc_is_saas_ed)', $sub_pos);
    adr_chk($sub_pos !== false && $sub_gate !== false && ($sub_gate - $sub_pos) < 120, "$ed Subscription Plan card is SAAS-gated");
    $af_pos = strpos($dash, 'AUTO-FUNDING SECTION CARD (SAAS only)');
    $af_gate = strpos($dash, 'if ($bc_is_saas_ed)', $af_pos);
    adr_chk($af_pos !== false && $af_gate !== false && ($af_gate - $af_pos) < 120, "$ed Auto-Funding card is SAAS-gated");
    $addon_pos = strpos($dash, 'Mobile App Addons');
    $addon_gate = strrpos(substr($dash, 0, $addon_pos), 'if ($bc_is_saas_ed)');
    adr_chk($addon_pos !== false && $addon_gate !== false && ($addon_pos - $addon_gate) < 400, "$ed Mobile App Addons is SAAS-gated");
    adr_chk(substr_count($dash, 'ad2-metric__ic') >= 4, "$ed Dashboard has >= 4 KPI icon chips");
    adr_chk(strpos($dash, 'class="ad2-bank-frame"') !== false && strpos($dash, 'class="ad2-bank-track"') !== false, "$ed Auto-Funding uses bounded frame & track");
    adr_chk(strpos($dash, 'overflow-x: auto; overflow-y: hidden;') !== false && strpos($dash, 'flex: 0 0 min(290px, 84%)') !== false, "$ed Auto-Funding track scrolls horizontally");

    adr_chk(strpos($dash, 'toggleAdminBalancePrivacy') !== false && strpos($dash, 'id="hero-api-balance"') !== false, "$ed Dashboard supports hero balance privacy toggle");
    adr_chk(strpos($dash, 'id="kpi-deposits"') !== false && strpos($dash, 'id="kpi-sales"') !== false, "$ed Dashboard masks deposit and sales KPIs");
    adr_chk(strpos($dash, 'ad2-payout-bar') !== false, "$ed Dashboard renders 24h payout progress bar");
    adr_chk(strpos($dash, 'repeat(auto-fit, minmax(290px, 1fr))') !== false, "$ed Dashboard uses responsive auto-fit bento grid");
    adr_chk(strpos($dash, 'ad2-bento') !== false && strpos($dash, 'ad2-ql-grid') !== false, "$ed Dashboard renders responsive bento grid & 2x4 quick links");
    adr_chk(strpos($dash, 'ad2-switch') !== false && strpos($dash, 'Premium Features') !== false, "$ed Dashboard renders Mobile App Addons toggles");
    adr_chk(strpos($trans, 'id="tx-lookup"') !== false && strpos($trans, 'Transaction Lookup') !== false, "$ed admin-short-trans renders Transaction Lookup card");
    adr_chk(strpos($trans, 'name="searchq"') !== false && strpos($trans, 'action="Transactions.php"') !== false, "$ed admin-short-trans keeps search form contract");

    adr_chk(strpos($plate, 'id="pkAdmThemeBtn"') !== false && strpos($plate, 'bc_adm_theme') !== false, "$ed bc-plate-admin includes light/dark theme toggle");
    adr_chk(strpos($plate, 'class="pk-app__action"') !== false && strpos($plate, '.pk-app__action {') !== false, "$ed bc-plate-admin keeps Portal button class & styling");
    adr_chk(strpos($plate, 'border-radius: 999px') !== false && strpos($plate, 'text-decoration: none !important') !== false && strpos($plate, 'background: var(--brand)') !== false, "$ed bc-plate-admin keeps .pk-app__action contract");
    adr_chk(strpos($plate, '.pk-adm__memeta, .pk-adm__me .pk-app__chev { display: none; }') !== false, "$ed bc-plate-admin collapses profile metadata on mobile");
}

// 4. Full sandboxed end-to-end HTML render of bc-admin/Dashboard.php in SAAS and NON-SAAS modes
$_SERVER['HTTP_HOST'] = 'demo.datagifting.test';
$_SERVER['PHP_SELF'] = '/bc-admin/Dashboard.php';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_URI'] = '/bc-admin/Dashboard.php';
$_SESSION['admin_session'] = 'admin@pmhserver.name.ng';
$GLOBALS['get_all_super_admin_site_details'] = array('site_title' => 'DataGifting DGV7.0 Demo', 'site_desc' => 'Demo');
$GLOBALS['get_all_site_details'] = array('site_title' => 'DataGifting DGV7.0 Demo', 'site_desc' => 'Demo');
$GLOBALS['get_logged_admin_details'] = array(
    'id' => 1, 'username' => 'admin@pmhserver.name.ng', 'firstname' => 'Admin',
    'email' => 'admin@pmhserver.name.ng', 'balance' => 125450.00, 'daily_payout_limit' => 10,
    'expiry_date' => '2054-05-04', 'apk_ordered' => 0, 'ios_ordered' => 1, 'playstore_ordered' => 0, 'sms_bridge_ordered' => 0,
);
$GLOBALS['web_http_host'] = 'https://demo.datagifting.test';
$GLOBALS['vendor_primary_color'] = '#2563eb';
$GLOBALS['__adr_saas_flag'] = true;

if (!class_exists('mysqli', false)) { class mysqli {} }
class AdrMockResult {
    public $rows;
    public $idx = 0;
    public function __construct($r) { $this->rows = $r; }
}
$GLOBALS['connection_server'] = new mysqli();
if (!function_exists('mysqli_query')) {
    function mysqli_query($c, $q) {
        if (stripos($q, 'sas_super_admin_status_messages') !== false) return new AdrMockResult(array());
        if (stripos($q, 'sas_unblock_requests') !== false) return new AdrMockResult(array(array('count' => 1)));
        if (stripos($q, 'FROM sas_users') !== false) return new AdrMockResult(array(array('total_users' => 142, 'blocked_count' => 0, 'kyc_count' => 2)));
        if (stripos($q, 'sas_dashboard_cache') !== false) return new AdrMockResult(array(array('cache_value' => json_encode(array('deposit' => 2850000, 'spent' => 1945000)))));
        if (stripos($q, 'sas_bank_transfer_history') !== false) return new AdrMockResult(array(array('total' => 2)));
        if (stripos($q, 'sas_vendor_subscriptions') !== false) return new AdrMockResult(array(array('name' => 'demo', 'purchase_date' => '2024-05-04 00:00:00')));
        if (stripos($q, 'sas_submitted_payments') !== false) return new AdrMockResult(array(array('c' => 3)));
        if (stripos($q, 'sas_transactions') !== false) return new AdrMockResult(array());
        return new AdrMockResult(array());
    }
    function mysqli_num_rows($r) { return $r ? count($r->rows) : 0; }
    function mysqli_fetch_array($r) { return ($r && isset($r->rows[$r->idx])) ? $r->rows[$r->idx++] : null; }
    function mysqli_fetch_assoc($r) { return ($r && isset($r->rows[$r->idx])) ? $r->rows[$r->idx++] : null; }
    function mysqli_real_escape_string($c, $s) { return addslashes((string)$s); }
    function mysqli_prepare($c, $q) { return false; }
}
if (!function_exists('bc_is_saas_edition')) { function bc_is_saas_edition() { return !empty($GLOBALS['__adr_saas_flag']); } }
if (!function_exists('isServiceEnabled')) { function isServiceEnabled($name) { return true; } }
if (!function_exists('getVendorVirtualBank')) { function getVendorVirtualBank() { return array(); } }
if (!function_exists('getSuperAdminOption')) { function getSuperAdminOption($k, $d = '') { return '0'; } }
if (!function_exists('bc_sql_successful_deposit')) { function bc_sql_successful_deposit() { return '1=1'; } }
if (!function_exists('bc_sql_successful_sale')) { function bc_sql_successful_sale() { return '1=1'; } }
if (!function_exists('bc_generate_csrf_token')) { function bc_generate_csrf_token() { return 'csrf-test'; } }
if (!function_exists('tranStatus')) { function tranStatus($s) { return 'Successful'; } }

require_once $saas . '/func/bc-plate-admin.php';

$dashRaw = file_get_contents($saas . '/bc-admin/Dashboard.php');
$dashEval = preg_replace('/^<\?php[\s\S]*?include\("\.\.\/func\/bc-admin-config\.php"\);/', '', $dashRaw);
$dashEval = str_replace('__DIR__ . "/../func/bc-plate-admin.php"', var_export($saas . '/func/bc-plate-admin.php', true), $dashEval);
$dashEval = str_replace('__DIR__ . "/../func/bc-edition.php"', var_export($saas . '/func/bc-edition.php', true), $dashEval);

$oldCwd = getcwd();
chdir($saas . '/bc-admin');

// Render SAAS mode
$GLOBALS['__adr_saas_flag'] = true;
ob_start();
eval($dashEval);
$htmlSaas = ob_get_clean();

foreach (array(
    'id="pkAdmThemeBtn"', 'Portal</a>', 'id="pkAdmNotice"', 'id="pkAppProfile"',
    'Security Action Required', 'KYC Action Required',
    'id="ad2BalToggle"', 'id="hero-api-balance"', '₦125,450.00',
    'href="Fund.php"', '>Add Funds</a>', 'href="Transactions.php"', 'History</a>',
    'Service Control', 'Payment Gateway', 'Manage Users',
    'Total Users', '>142<', 'id="kpi-deposits"', '₦2,850,000.00', 'id="kpi-sales"', '₦1,945,000.00',
    '24H Payout Limit', '2 / 10', '20%',
    'demo Plan', 'Active', 'Renew / Upgrade Plan', 'href="RenewSubscription.php"',
    'Business Growth', 'AI Business Suite', 'NEW', 'AI Marketing Studio',
    'Quick Links', 'Orders', 'Transfer', 'Coins', 'Security', 'Gateways', 'Services',
    'Auto-Funding', 'id="syncBtnAdmin"', 'RE-SYNC',
    'Mobile App Addons', 'Android APK', 'iOS App (Apple)', 'Play Store Listing', 'PrintHub APP APK',
    'id="modal-addon-apk"', 'id="tx-lookup"', 'Transaction Lookup', 'No transactions found',
    'Platform Guide', "</body>\n</html>"
) as $needle) {
    adr_chk(strpos($htmlSaas, $needle) !== false, "SAAS full render includes $needle");
}

// Render NON-SAAS mode
$GLOBALS['__adr_saas_flag'] = false;
ob_start();
eval($dashEval);
$htmlNonSaas = ob_get_clean();
chdir($oldCwd);

foreach (array(
    '>Add Funds</a>',
    'Portal</a>',
    'class="ad2-action" href="VendorPortal.php"',
    'RenewSubscription.php',
    'Renew / Upgrade Plan',
    'Choose a Plan',
    '>Auto-Funding<',
    'id="adminBankTrack"',
    'id="syncBtnAdmin"',
    'ajax-sync-vendor-accounts.php?source=dashboard',
    'Mobile App Addons',
    'modal-addon-',
) as $excluded) {
    adr_chk(strpos($htmlNonSaas, $excluded) === false, "NON-SAAS full render omits $excluded");
}
adr_chk(strpos($htmlNonSaas, 'History</a>') !== false, 'NON-SAAS full render keeps History CTA');
adr_chk(strpos($htmlNonSaas, 'Service Control') !== false && strpos($htmlNonSaas, 'Manage Users') !== false, 'NON-SAAS full render keeps non-SAAS hero action pills');
adr_chk(strpos($htmlNonSaas, 'Business Growth') !== false && strpos($htmlNonSaas, 'Quick Links') !== false, 'NON-SAAS full render keeps responsive Business Growth & Quick Links bento cards');
adr_chk(strpos($htmlNonSaas, 'Transaction Lookup') !== false && strpos($htmlNonSaas, 'Platform Guide') !== false, 'NON-SAAS full render shows Transaction Lookup and Platform Guide');

echo "admin_dashboard_redesign_test: $checks checks passed\n";
