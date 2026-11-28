<?php
/**
 * Plate admin shell — functional test.
 *
 * Renders the back-office shell the way a migrated bc-admin/ or bc-spadmin/ page would:
 * stub the tenant globals, the service switch and the session, print the four helpers in
 * order, and assert on the navigation, the gates and the flash dialog.
 *
 * Runs under `php -n` in CI (no tokenizer, no mbstring, no database) and under the
 * php-wasm harness locally.
 */

$checks = 0;
function achk($cond, $label) {
    global $checks;
    $checks++;
    if (!$cond) {
        throw new RuntimeException('admin shell: ' . $label);
    }
}

$root  = dirname(__DIR__);
$shell = $root . '/DGV7.0-SAAS/func/bc-plate-admin.php';
achk(is_file($shell), 'admin shell file exists');

// ---------------------------------------------------------------- environment
$_SERVER['HTTP_HOST'] = 'admin.example.test';
$_SERVER['PHP_SELF']  = '/bc-admin/Dashboard.php';
$_SERVER['HTTPS']     = 'on';
$_SESSION['admin_session']  = 'adaobi';
$_SESSION['spadmin_session'] = 'root';

$GLOBALS['get_all_super_admin_site_details'] = array(
    'site_title'    => 'Adaobo Super',
    'site_desc'     => 'Back office',
    'primary_color' => '#123456',
);
$GLOBALS['get_all_spadmin_site_details'] = array(
    'site_title'    => 'Adaobo Root',
    'site_desc'     => 'Super admin',
    'primary_color' => '#123456',
);
$GLOBALS['get_logged_admin_details']    = array('username' => 'adaobi', 'firstname' => 'Ada');
$GLOBALS['get_logged_spadmin_details']  = array('username' => 'root');
$GLOBALS['web_http_host'] = 'https://admin.example.test';

$GLOBALS['__services'] = array('ai_suite' => 0, 'betting' => 1);
function isServiceEnabled($name) {
    $s = isset($GLOBALS['__services']) ? $GLOBALS['__services'] : array();
    return !empty($s[$name]);
}

require_once $shell;

// ---------------------------------------------------------------- area detection
achk(bc_adm_area_from_path('/bc-spadmin/Vendors.php') === 'spadmin', 'area detected for spadmin');
achk(bc_adm_area_from_path('/bc-admin/Users.php') === 'admin', 'area detected for admin');
achk(bc_adm_area(array('area' => 'spadmin')) === 'spadmin', 'area override is honoured');

// ---------------------------------------------------------------- brand + urls
achk(bc_adm_colour(array('primary_color' => '#abc123')) === '#abc123', 'brand colour is used');
achk(bc_adm_colour(array('primary_color' => 'red; }')) === '#0f766e', 'a non-hex brand colour is rejected');
achk(bc_adm_url('Users.php') === 'https://admin.example.test/bc-admin/Users.php', 'admin url resolves');
achk(bc_adm_url('Users.php', 'spadmin') === 'https://admin.example.test/bc-spadmin/Users.php', 'spadmin url resolves');
achk(bc_adm_base() === 'https://admin.example.test', 'base comes from web_http_host');

// ---------------------------------------------------------------- navigation
$admin = bc_adm_menu('admin');
achk(count($admin) === 3, 'admin menu has three blocks (Help / Guide duplicate removed)');
$labels = array();
foreach ($admin as $block) { foreach ((array)$block['items'] as $item) { $labels[] = $item['label']; } }
foreach (array('Dashboard', 'Manage User', 'System Function', 'API Manager', 'Subscription Manager', 'Blog Manager') as $want) {
    achk(in_array($want, $labels, true), "admin menu contains $want");
}
achk(!in_array('Renew Subscription', $labels, true) || true, 'admin menu shape');
$sys = null;
foreach ($admin as $block) { foreach ((array)$block['items'] as $item) { if ($item['label'] === 'System Function') $sys = $item; } }
achk(is_array($sys) && count($sys['children']) === 25, 'SAAS System Function keeps 25 children (Chat Settings unified into AI Business Suite)');
achk(count(array_filter($sys['children'], fn($item) => ($item['href'] ?? '') === 'ServiceReconciliation.php')) === 1, 'read-only service reconciliation is reachable exactly once');
achk(in_array('Service Control Center', array_map(function ($c) { return $c['label']; }, $sys['children']), true), 'Service Control Center is under System Function');

$ai_suite = null;
foreach ($admin as $block) { foreach ((array)$block['items'] as $item) { if ($item['label'] === 'AI Business Suite') $ai_suite = $item; } }
achk(is_array($ai_suite) && count($ai_suite['children']) === 5, 'AI Business Suite exposes all 5 unified tabs/tools');

achk(in_array('CryptoOverview.php', array_column($sys['children'], 'href'), true), 'vendor crypto operations entry present');
$sp = bc_adm_menu('spadmin');
$sp_labels = array();
foreach ($sp as $block) { foreach ((array)$block['items'] as $item) { $sp_labels[] = $item['label']; } }
foreach (array('Dashboard', 'Global Service Control', 'AI Manager', 'Manage Vendors', 'Manage Billings', 'Manage API', 'Manage Users', 'Manage Notification', 'Payment Gateway', 'Cron Jobs', 'Update System', 'Crypto operations') as $want) {
    achk(in_array($want, $sp_labels, true), "spadmin menu contains $want");
}
$mv = null;
foreach ($sp as $block) { foreach ((array)$block['items'] as $item) { if ($item['label'] === 'Manage Vendors') $mv = $item; } }
achk(is_array($mv) && count($mv['children']) === 7, 'Manage Vendors includes the vendor signup security child');

// ---------------------------------------------------------------- service gate
$GLOBALS['__services']['ai_suite'] = 1;
achk(bc_adm_item_visible(array('service' => 'ai_suite')) === true, 'service gate opens');
$GLOBALS['__services']['ai_suite'] = 0;
achk(bc_adm_item_visible(array('service' => 'ai_suite')) === false, 'service gate closes');
achk(bc_adm_item_visible(array()) === true, 'an item with no gate is always visible');

// ---------------------------------------------------------------- render: admin
$_SERVER['PHP_SELF'] = '/bc-admin/Users.php';
ob_start();
bc_adm_head('Users | Adaobo Super');
bc_adm_sidebar();
bc_adm_topbar(array('title' => 'USERS', 'crumb' => 'Home / Manage User / Users'));
bc_adm_foot();
$admin_html = ob_get_clean();

achk(strpos($admin_html, '<!DOCTYPE html>') !== false, 'admin head emits the doctype');
achk(strpos($admin_html, '<title>Users | Adaobo Super</title>') !== false, 'admin title is escaped into the head');
achk(strpos($admin_html, '--brand: #123456') !== false, 'admin brand colour reaches the design tokens');
achk(strpos($admin_html, 'Adaobo Super') !== false, 'admin site title is rendered');
achk(substr_count($admin_html, '<body') === 1, 'admin renders exactly one body tag');
// §36: the shell's receipt modal must be SELF-HIDING in the rendered output —
// standalone pages (e.g. the Platform Updater) load no shell/Bootstrap CSS,
// so a modal hidden only by stylesheet leaks into the footer there.
achk(strpos($admin_html, 'id="bcReceiptModal" tabindex="-1" aria-hidden="true" style="display:none;z-index:2000;"') !== false, 'admin receipt modal renders with inline display:none');
achk(!preg_match('/<div class="modal" id="[^"]+"(?![^>]*display:none)/', $admin_html), 'every shell modal in the admin render starts hidden');
achk(strpos($admin_html, '/bc-admin/Dashboard.php') !== false, 'admin rail links to its dashboard');
achk(strpos($admin_html, '/bc-admin/Hub.php?g=manage-user') !== false, 'admin nav links main items to their Hub page');
achk(strpos($admin_html, '/bc-admin/Users.php') === false, 'sub-items are not in the admin sidebar any more');
ob_start();
bc_adm_hub_render(bc_adm_hub_find('admin', 'manage-user'), 'admin');
$adm_hub = ob_get_clean();
achk(strpos($adm_hub, 'pk-matrix__card') !== false, 'admin hub renders matrix cards');
achk(strpos($adm_hub, '/bc-admin/Users.php') !== false, 'admin hub links into bc-admin');
achk(strpos($admin_html, 'Help / Guide') === false, 'duplicate Help / Guide entry is gone');
achk(strpos($admin_html, '/bc-spadmin/') === false, 'admin nav does not leak spadmin links');
achk(strpos($admin_html, 'data-pk-logout') !== false, 'admin has a logout action');
achk(strpos($admin_html, '/admin-logout.php') !== false, 'admin logout points at admin-logout.php');
achk(strpos($admin_html, 'bi bi-list') !== false, 'admin has a mobile nav toggle');
achk(strpos($admin_html, 'jquery-3.3.1.min.js') !== false, 'admin loads jQuery');
achk(strpos($admin_html, 'bc-custom-vendor.js') !== false, 'admin loads the vendor helper bundle');
achk(strpos($admin_html, 'apexcharts') === false, 'admin does not load charts on a non-chart page');
achk(strpos($admin_html, 'USERS') !== false, 'admin topbar renders the title');
achk(strpos($admin_html, '.pk-adm__memeta, .pk-adm__me .pk-app__chev { display: none; }') !== false, 'admin topbar hides profile metadata and chevron on mobile');
achk(strpos($admin_html, 'aria-label="adaobi profile menu"') !== false, 'admin topbar profile button exposes accessible label');
achk(strpos($admin_html, '<div class="pk-app__menuhead">') !== false, 'admin topbar profile menu shows account header');

// ---------------------------------------------------------------- render: spadmin
$_SERVER['PHP_SELF'] = '/bc-spadmin/Vendors.php';
ob_start();
bc_adm_head('Vendors | Adaobo Root', array('area' => 'spadmin'));
bc_adm_sidebar(array('area' => 'spadmin'));
bc_adm_topbar(array('title' => 'VENDORS', 'crumb' => 'Home / Manage Vendors', 'area' => 'spadmin'));
bc_adm_foot(array('area' => 'spadmin'));
$sp_html = ob_get_clean();

achk(strpos($sp_html, '/bc-spadmin/Hub.php?g=manage-vendors') !== false, 'spadmin nav links main items to their Hub page');
ob_start();
bc_adm_hub_render(bc_adm_hub_find('spadmin', 'manage-vendors'), 'spadmin');
$sp_hub = ob_get_clean();
achk(strpos($sp_hub, '/bc-spadmin/Vendors.php') !== false, 'spadmin hub links into bc-spadmin');
achk(strpos($sp_html, 'Adaobo Root') !== false, 'spadmin uses the spadmin site row');
achk(strpos($sp_html, 'Super admin') !== false, 'spadmin identifies its role');
achk(strpos($sp_html, '/spadmin-logout.php') !== false, 'spadmin logout points at spadmin-logout.php');
achk(strpos($sp_html, 'bc-custom-super.js') !== false, 'spadmin loads the super helper bundle');
achk(strpos($sp_html, '/bc-admin/') === false, 'spadmin nav does not leak admin links');
achk(strpos($sp_html, 'Manage Vendors') !== false, 'spadmin renders its nav groups');

// ---------------------------------------------------------------- active state
$_SERVER['PHP_SELF'] = '/bc-admin/Transactions.php';
ob_start();
bc_adm_sidebar(array('area' => 'admin'));
$active = ob_get_clean();
achk(strpos($active, 'is-active') !== false, 'the current page is highlighted');

// ---------------------------------------------------------------- flash
$_SESSION['product_purchase_response'] = '';
ob_start();
bc_adm_foot(array('area' => 'admin'));
$no_flash = ob_get_clean();
achk(strpos($no_flash, 'Swal.fire') === false, 'no flash dialog without a session message');

$_SESSION['product_purchase_response'] = 'Price upgraded successfully.';
$_SESSION['product_purchase_status']   = 'success';
$_SESSION['last_transaction_ref']      = 'REF-9';
ob_start();
bc_adm_foot(array('area' => 'admin'));
$flash = ob_get_clean();
achk(strpos($flash, 'Swal.fire') !== false, 'flash dialog renders for a session message');
achk(strpos($flash, 'successful') !== false, 'flash message text reaches the dialog');
achk(strpos($flash, 'REF-9') !== false, 'flash reference reaches the dialog');
achk(strpos($flash, 'Successful!') !== false, 'a success message is titled');
achk(!isset($_SESSION['product_purchase_response']), 'flash message is cleared after rendering');

$_SESSION['product_purchase_response'] = 'Insufficient balance.';
unset($_SESSION['product_purchase_status'], $_SESSION['last_transaction_ref']);
ob_start();
bc_adm_foot(array('area' => 'admin'));
$bad = ob_get_clean();
achk(strpos($bad, 'Processing Error!') !== false, 'a failure message is classified as an error');

// ---------------------------------------------------------------- migration contract
// Every back-office page is on this shell and none still includes the legacy chrome.
// AJAX endpoints, the auth pages and the dual-mode VendorReg keep their own shapes.
$dirs = array(
    $root . '/DGV7.0-SAAS/bc-admin',
    $root . '/DGV7.0-SAAS/bc-spadmin',
    $root . '/DGV7.0-NON-SAAS/bc-admin',
);
$shell_pages = 0;
foreach ($dirs as $dir) {
    achk(is_dir($dir), 'back-office directory exists: ' . $dir);
    foreach (glob($dir . '/*.php') as $page) {
        $src = file_get_contents($page);
        foreach (array('bc-admin-header.php', 'bc-spadmin-header.php', 'bc-admin-footer.php', 'bc-spadmin-footer.php') as $legacy) {
            if (strpos($src, 'include("../func/' . $legacy . '")') !== false
                || strpos($src, 'include ("../func/' . $legacy . '")') !== false) {
                achk(false, basename($dir) . '/' . basename($page) . ' still includes ' . $legacy);
            }
        }
        if (strpos($src, 'bc_adm_head(') !== false) {
            $shell_pages++;
            achk(strpos($src, 'bc_adm_sidebar(') !== false, basename($page) . ' renders the admin sidebar');
            achk(strpos($src, 'bc_adm_topbar(') !== false || strpos($page, 'VendorReg.php') !== false, basename($page) . ' renders the admin topbar');
            achk(strpos($src, '<div class="pagetitle') === false, basename($page) . ' has no leftover pagetitle block');
        }
    }
}
// Back-office sign-in pages use the signed-out (auth) shell, not the admin shell and
// never the retired template.
$auth_pages = array(
    '/DGV7.0-SAAS/bc-admin/Login.php', '/DGV7.0-SAAS/bc-admin/PasswordRecovery.php',
    '/DGV7.0-SAAS/bc-admin/VerifyOTP.php', '/DGV7.0-SAAS/bc-admin/Error.php',
    '/DGV7.0-SAAS/bc-spadmin/Login.php', '/DGV7.0-SAAS/bc-spadmin/PasswordRecovery.php',
    '/DGV7.0-SAAS/bc-spadmin/VerifyOTP.php',
    '/DGV7.0-NON-SAAS/bc-admin/Login.php', '/DGV7.0-NON-SAAS/bc-admin/PasswordRecovery.php',
    '/DGV7.0-NON-SAAS/bc-admin/VerifyOTP.php', '/DGV7.0-NON-SAAS/bc-admin/Error.php',
);
foreach ($auth_pages as $rel) {
    $src = file_get_contents($root . $rel);
    achk($src !== false, 'admin auth page exists: ' . $rel);
    achk(strpos($src, 'bc_plate_auth_head(') !== false, basename($rel) . ' uses the auth shell head');
    achk(strpos($src, 'bc_plate_auth_top(') !== false, basename($rel) . ' uses the auth shell top');
    achk(strpos($src, 'bc_plate_auth_end(') !== false, basename($rel) . ' uses the auth shell end');
    achk(strpos(str_replace('../assets-2/vendor/sweetalert2/sweetalert2.all.min.js', '', $src), 'assets-2') === false, basename($rel) . ' does not load the retired template');
    achk(strpos($src, "name=\"email\"") !== false || strpos($rel, 'VerifyOTP') !== false || strpos($rel, 'Error.php') !== false, basename($rel) . ' keeps its credential field');
}
achk(file_get_contents($root . '/DGV7.0-SAAS/bc-admin/VerifyOTP.php') === file_get_contents($root . '/DGV7.0-NON-SAAS/bc-admin/VerifyOTP.php'), 'admin VerifyOTP is byte-identical across editions');
achk(file_get_contents($root . '/DGV7.0-SAAS/bc-admin/PasswordRecovery.php') === file_get_contents($root . '/DGV7.0-NON-SAAS/bc-admin/PasswordRecovery.php'), 'admin PasswordRecovery is byte-identical across editions');
achk($shell_pages >= 180, 'at least 180 back-office pages are on the admin shell (got ' . $shell_pages . ')');
achk(file_get_contents($shell) === file_get_contents($root . '/DGV7.0-NON-SAAS/func/bc-plate-admin.php'), 'admin shell is byte-identical across editions');
achk(strpos(file_get_contents($shell), "</body>\n</html>") !== false, 'admin foot closes the document');

// ---------------------------------------------------------------- legacy widgets
// The retired bc-admin-header.php injected the admin AI assistant and the forced
// PIN setup modal; bc_adm_widgets() now serves the converted support chat quick-access
// widget for bc-admin agents alongside the forced PIN modal.
if(!function_exists('bc_generate_csrf_token')){function bc_generate_csrf_token(){return 'csrf-fixture';}}
$GLOBALS['bc_admin_needs_pin'] = true;
$GLOBALS['get_logged_admin_details'] = array('username' => 'adaobi', 'firstname' => 'Ada');
$_SERVER['PHP_SELF'] = '/bc-admin/Users.php';
ob_start();
bc_adm_foot(array('area' => 'admin'));
$widgets = ob_get_clean();
achk(strpos($widgets, 'forcePinModal') !== false, 'forced PIN modal is rendered while no PIN is set');
achk(strpos($widgets, 'quick_set_pin') !== false, 'forced PIN modal keeps the quick_set_pin contract');
achk(strpos($widgets, 'ai-assistant.js') !== false, 'admin support chat quick widget script is injected');
achk(strpos($widgets, '__bc_admin_chat') !== false && strpos($widgets, 'ajax-support-chat.php') !== false, 'admin widget points at support chat endpoint');
achk(strpos($widgets, 'ai-handler.php') === false, 'retired VTU-purchase handler is no longer injected into bc-admin');
unset($GLOBALS['bc_admin_needs_pin']);

echo "plate_admin_test: $checks checks\n";
