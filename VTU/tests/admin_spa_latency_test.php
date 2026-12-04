<?php
/**
 * Regression guards for admin/spadmin 0ms SPA latency & session-lock optimizations.
 * Runs offline under `php -n`.
 */
chdir(dirname(__DIR__));
$fail = 0;
function asl_chk($cond, $label) {
    global $fail;
    echo ($cond ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$cond) $fail++;
}

$saas = 'DGV7.0-SAAS';
$nons = 'DGV7.0-NON-SAAS';

// 1. Byte-identical parity files remain identical
foreach ([
    'func/bc-plate-admin.php',
    'func/bc-plate-app.php',
    'func/bc-antimalware.php',
    'func/bc-compliance-notifications.php',
    'func/bc-stepup.php',
    'bc-admin/Dashboard.php',
    'bc-admin/PaymentOrders.php',
    'assets-2/vendor/jquery/jquery-3.3.1.min.js',
] as $rel) {
    $a = @file_get_contents($saas . '/' . $rel);
    $b = @file_get_contents($nons . '/' . $rel);
    asl_chk(is_string($a) && is_string($b) && $a === $b, "edition parity: $rel");
}

// 2. Session-lock release & per-request DDL elimination
foreach (['SAAS' => $saas, 'NON-SAAS' => $nons] as $name => $root) {
    $acfg = file_get_contents($root . '/func/bc-admin-config.php');
    asl_chk(strpos($acfg, 'HTTP_X_PK_PREFETCH') !== false && strpos($acfg, '@session_write_close()') !== false,
        "$name bc-admin-config releases session lock early on SPA prefetch");
    asl_chk(strpos($acfg, 'bc_blog_seeded_') !== false && strpos($acfg, 'bc_admin_last_login_ts') !== false,
        "$name bc-admin-config throttles blog seeding & last_login writes");
    asl_chk(strpos($acfg, 'bc_kyc_policy_cache') !== false && strpos($acfg, 'bc_vendor_style_cache') !== false,
        "$name bc-admin-config session-caches KYC policy & vendor style template");
    $migPos = strpos($acfg, 'if (!bc_migrations_current())');
    $tblPos = strpos($acfg, 'include_once(__DIR__ . "/bc-tables.php")');
    asl_chk($migPos !== false && $tblPos !== false && $tblPos > $migPos,
        "$name bc-admin-config gates bc-tables.php behind bc_migrations_current()");

    $am = file_get_contents($root . '/func/bc-antimalware.php');
    asl_chk(strpos($am, 'bc_am_schema_ready') !== false, "$name bc-antimalware caches schema DDL readiness in session");

    $cn = file_get_contents($root . '/func/bc-compliance-notifications.php');
    asl_chk(strpos($cn, 'bc_compliance_tables_ready') !== false, "$name bc-compliance-notifications caches table DDL readiness in session");

    $su = file_get_contents($root . '/func/bc-stepup.php');
    asl_chk(strpos($su, 'bc_web_sessions_schema_ready') !== false, "$name bc-stepup caches sas_web_sessions DDL readiness in session");

    $dash = file_get_contents($root . '/bc-admin/Dashboard.php');
    asl_chk(strpos($dash, 'makeMonnifyRequest') === false && strpos($dash, 'makePayvesselRequest') === false,
        "$name bc-admin/Dashboard avoids blocking synchronous gateway HTTP calls on render");
    asl_chk(strpos($dash, '$dash_virtual_banks_cache') !== false,
        "$name bc-admin/Dashboard reuses cached getVendorVirtualBank() result");

    $sync = file_get_contents($root . '/bc-admin/ajax-sync-vendor-accounts.php');
    asl_chk(strpos($sync, 'session_write_close()') !== false, "$name ajax-sync-vendor-accounts releases session lock before gateway APIs");

    $users = file_get_contents($root . '/bc-admin/ajax-users.php');
    asl_chk(strpos($users, 'session_write_close()') !== false, "$name ajax-users releases session lock before querying");
    asl_chk(strpos($users, 'JSON_INVALID_UTF8_SUBSTITUTE') !== false, "$name ajax-users handles invalid UTF-8 safely");

    $usersPage = file_get_contents($root . '/bc-admin/Users.php');
    asl_chk(strpos($usersPage, 'window.fetchUsers = fetchUsers;') !== false
        && strpos($usersPage, '__pkAdmSpaMounting') !== false
        && strpos($usersPage, 'AbortController') !== false,
        "$name bc-admin/Users.php uses IIFE scope, SPA mount sync, and fetch timeout/abort");

    $po = file_get_contents($root . '/bc-admin/PaymentOrders.php');
    asl_chk(strpos($po, "SUM(status='2')") !== false, "$name PaymentOrders aggregates tab badge counts in single-pass queries");

    $plate = file_get_contents($root . '/func/bc-plate-admin.php');
    $assetsFn = substr($plate, (int)strpos($plate, 'function bc_adm_assets'));
    asl_chk(strpos($assetsFn, 'jquery/jquery-3.3.1.min.js') !== false && strpos($assetsFn, '../assets-2/vendor/') !== false && strpos($plate, 'code.jquery.com') === false,
        "$name bc-plate-admin loads local jQuery instead of external CDN");
    asl_chk(strpos($assetsFn, 'chart.umd.js') === false && strpos($assetsFn, 'echarts.min.js') === false && strpos($assetsFn, 'tinymce.min.js') === false && strpos($assetsFn, 'quill/quill.js') === false,
        "$name bc_adm_assets omits unused chart.js/echarts/editor bundles");
    asl_chk(strpos($plate, 'FRESH_TTL_MS') !== false && strpos($plate, 'activeNavigations') !== false && strpos($plate, 'pumpPrefetch') !== false,
        "$name bc-plate-admin implements stale-while-revalidate & click-priority prefetch queue");
    asl_chk(strpos($plate, "'show.bs.modal'") !== false && strpos($plate, "'hidden.bs.modal'") !== false && strpos($plate, 'relatedTarget') !== false,
        "$name bc-plate-admin dispatches Bootstrap modal lifecycle events with relatedTarget");
    asl_chk(strpos($plate, '<link href="https://fonts.googleapis.com') === false && strpos($plate, 'loadOptionalFont') !== false,
        "$name bc-plate-admin defers Google Fonts until after window load");
    asl_chk(strpos($plate, 'MAX_PREFETCH_BATCH = 4') !== false && strpos($plate, 'MAX_PREFETCH_CONCURRENCY = 1') !== false && strpos($plate, 'abortAllPrefetches') !== false,
        "$name bc-plate-admin caps background prefetching and aborts on navigation");
    asl_chk(strpos($plate, 'hasBsCollapse') !== false && strpos($plate, 'PkModal.__pkShim = true') !== false && strpos($plate, 'isBlockedCurrent') !== false,
        "$name bc-plate-admin prevents Bootstrap double-toggle and keeps sidebar drawers active on blocked pages");

    $appPlate = file_get_contents($root . '/func/bc-plate-app.php');
    asl_chk(strpos($appPlate, "'show.bs.modal'") !== false && strpos($appPlate, "'hidden.bs.modal'") !== false && strpos($appPlate, 'relatedTarget') !== false,
        "$name bc-plate-app dispatches Bootstrap modal lifecycle events with relatedTarget");
    asl_chk(strpos($appPlate, '<link href="https://fonts.googleapis.com') === false && strpos($appPlate, 'loadOptionalFont') !== false,
        "$name bc-plate-app defers Google Fonts until after window load");
    asl_chk(strpos($appPlate, '.pk-app__wrap .collapse:not(.show)') !== false && strpos($appPlate, '.pk-app__wrap .form-switch .form-check-input') !== false,
        "$name bc-plate-app styles .collapse visibility and .form-switch toggles");
    asl_chk(strpos($appPlate, 'hasBsCollapse') !== false && strpos($appPlate, 'hasBsDrop') !== false && strpos($appPlate, 'abortAllPrefetches') !== false,
        "$name bc-plate-app wires dropdown/collapse compat guards and bounded prefetching");
}

$spPo = file_get_contents($saas . '/bc-spadmin/PaymentOrders.php');
asl_chk(strpos($spPo, 'prepareApproveModal') !== false && strpos($spPo, 'prepareSpBulkDeleteModal') !== false && strpos($spPo, 'action="PaymentOrders.php"') !== false,
    'SAAS bc-spadmin/PaymentOrders.php populates approve/reject/bulk-delete modals reliably');

$spcfg = file_get_contents($saas . '/func/bc-spadmin-config.php');
asl_chk(strpos($spcfg, 'HTTP_X_PK_PREFETCH') !== false && strpos($spcfg, '@session_write_close()') !== false,
    'SAAS bc-spadmin-config releases session lock early on SPA prefetch');
asl_chk(strpos($spcfg, 'bc_sp_style_col_ok') !== false && strpos($spcfg, 'bc_spadmin_last_login_ts') !== false,
    'SAAS bc-spadmin-config gates column check & throttles last_login write');

echo PHP_EOL . ($fail === 0 ? 'admin_spa_latency: all checks passed' : "admin_spa_latency: $fail FAILURES") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
