<?php
/**
 * Regression guards for site-wide non-blocking scripts, non-blocking external CSS,
 * user-console 0ms SPA SWR cache & session lock release, and AJAX session_write_close().
 * Runs offline under `php -n`.
 */
chdir(dirname(__DIR__));
$fail = 0;
function swp_chk($cond, $label) {
    global $fail;
    echo ($cond ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$cond) $fail++;
}

$saas = 'DGV7.0-SAAS';
$nons = 'DGV7.0-NON-SAAS';

// 1. Edition parity for synced files
foreach ([
    'func/bc-plate-app.php',
    'func/bc-action-settings-unlock.php',
    'func/bc-installer-shell.php',
    'bc-admin/SendMail.php',
    'bc-admin/TransactionLimits.php',
    'bc-admin/EmailTemplates.php',
    'bc-admin/AISettings.php',
    'bc-admin/ShareFund.php',
    'bc-admin/ajax-support-chat.php',
    'bc-admin/ajax-virtual-banks.php',
    'web/ajax-support-chat.php',
    'web/p2p-chat-ajax.php',
    'web/payhub-success.php',
    'Downloads/index.php',
    'blog.php',
    'single-post.php',
    'fund-wallet.php',
    'offline.html',
] as $rel) {
    $a = @file_get_contents($saas . '/' . $rel);
    $b = @file_get_contents($nons . '/' . $rel);
    swp_chk(is_string($a) && is_string($b) && $a === $b, "edition parity: $rel");
}

// 2. User-console bootstrap & SPA shell speed optimizations (both editions)
foreach (['SAAS' => $saas, 'NON-SAAS' => $nons] as $name => $root) {
    $cfg = file_get_contents($root . '/func/bc-config.php');
    swp_chk(strpos($cfg, '$bc_is_prefetch') !== false && strpos($cfg, '@session_write_close()') !== false,
        "$name bc-config detects SPA prefetch and releases session lock early");
    swp_chk(strpos($cfg, 'bc_min_funding_cache') !== false && strpos($cfg, 'kyc_data_cache') !== false,
        "$name bc-config session-caches min-funding and KYC queries");

    $app = file_get_contents($root . '/func/bc-plate-app.php');
    swp_chk(strpos($app, 'session_write_close') !== false,
        "$name bc-plate-app releases session lock early on GET/prefetch in bc_app_head()");
    swp_chk(strpos($app, 'FRESH_TTL_MS') !== false && strpos($app, 'activeNavigations') !== false && strpos($app, 'pumpPrefetch') !== false,
        "$name bc-plate-app implements SWR TTLs & click-priority prefetch queue");
    swp_chk(strpos($app, 'requestIdleCallback') !== false,
        "$name bc-plate-app defers dashboard warmup until load + idle");

    // Local assets & deferred scripts
    $sm = file_get_contents($root . '/bc-admin/SendMail.php');
    swp_chk(strpos($sm, 'cdn.quilljs.com') === false && strpos($sm, 'assets-2/vendor/quill/quill.js') !== false && strpos($sm, 'defer') !== false,
        "$name bc-admin/SendMail uses deferred local Quill");

    $bpe = file_get_contents($root . '/bc-admin/BlogPostEdit.php');
    swp_chk(strpos($bpe, 'ckeditor.js" defer') !== false, "$name bc-admin/BlogPostEdit defers CKEditor");

    $et = file_get_contents($root . '/bc-admin/EmailTemplates.php');
    swp_chk(strpos($et, 'unpkg.com/grapesjs" defer') !== false && strpos($et, 'cdn.quilljs.com') === false,
        "$name bc-admin/EmailTemplates defers GrapesJS and drops unused Quill");

    $ai = file_get_contents($root . '/bc-admin/AISettings.php');
    swp_chk(strpos($ai, 'bootstrap.bundle.min.js" defer') !== false, "$name bc-admin/AISettings defers bootstrap.bundle");

    $phs = file_get_contents($root . '/bc-admin/payhub-success.php');
    swp_chk(strpos($phs, 'cdn.jsdelivr.net/npm/sweetalert2') === false && strpos($phs, 'sweetalert2.all.min.js?v=11.0.16" defer') !== false,
        "$name bc-admin/payhub-success uses deferred local SweetAlert2");

    $wphs = file_get_contents($root . '/web/payhub-success.php');
    swp_chk(strpos($wphs, 'sweetalert2.all.min.js?v=11.0.16" defer') !== false,
        "$name web/payhub-success defers local SweetAlert2");

    $off = file_get_contents($root . '/offline.html');
    swp_chk(strpos($off, 'cdn.jsdelivr.net') === false && strpos($off, 'assets-2/vendor/bootstrap/css/bootstrap.min.css') !== false,
        "$name offline.html uses local Bootstrap assets");

    foreach (['bc-admin/ajax-fetch-plans.php', 'bc-admin/ajax-support-chat.php', 'bc-admin/ajax-virtual-banks.php', 'web/ajax-support-chat.php', 'web/p2p-chat-ajax.php'] as $ep) {
        $src = file_get_contents($root . '/' . $ep);
        swp_chk(strpos($src, 'session_write_close()') !== false, "$name $ep releases PHP session lock early");
    }
}

// 3. SAAS spadmin deferred scripts & AJAX session_write_close()
foreach ([
    'bc-spadmin/SendMail.php' => 'assets-2/vendor/quill/quill.js',
    'bc-spadmin/EmailTemplates.php' => 'unpkg.com/grapesjs" defer',
    'bc-spadmin/DomainSettings.php' => 'bootstrap.bundle.min.js" defer',
    'bc-spadmin/VendorReg.php' => 'bootstrap.bundle.min.js" defer',
    'bc-spadmin/UpdateSystem.php' => 'confetti.browser.min.js" defer',
    'bc-spadmin/Users.php' => 'DOMContentLoaded',
    'bc-spadmin/Vendors.php' => 'bc-admin-wallet.js" defer',
    'VendorOrderPortal.php' => 'bootstrap.bundle.min.js" defer',
] as $rel => $needle) {
    $src = file_get_contents($saas . '/' . $rel);
    swp_chk(strpos($src, $needle) !== false, "SAAS $rel: contains '$needle'");
}

foreach (['bc-spadmin/ajax_download_update.php', 'bc-spadmin/ajax-users.php', 'bc-spadmin/ajax-vendor-banks.php', 'bc-spadmin/ajax-whmp-status.php', 'bc-spadmin/ajax-domain-check.php'] as $ep) {
    $src = file_get_contents($saas . '/' . $ep);
    swp_chk(strpos($src, 'session_write_close()') !== false, "SAAS $ep releases PHP session lock early");
}

echo PHP_EOL . ($fail === 0 ? 'sitewide_perf: all checks passed' : "sitewide_perf: $fail FAILURES") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
