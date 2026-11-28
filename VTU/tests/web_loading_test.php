<?php
$root = dirname(__DIR__);
$count = 0;
function loading_check($ok, $label) {
    global $count;
    if (!$ok) throw new RuntimeException($label);
    $count++;
}
foreach (['func/bc-plate-app.php', 'func/bc-plate-admin.php', 'func/bc-landing-pages.php', 'web/Register.php', 'web/PasswordRecovery.php', 'web/DeleteAccount.php', 'web/ai-budgeting.php', 'web/KYCVerification.php', 'asset/bc-kyc-wizard.js', 'asset/bc-live-capture.js'] as $file) {
    loading_check(file_get_contents($root.'/DGV7.0-SAAS/'.$file) === file_get_contents($root.'/DGV7.0-NON-SAAS/'.$file), 'edition parity: '.$file);
}
foreach (['DGV7.0-SAAS','DGV7.0-NON-SAAS'] as $edition) {
    $src = file_get_contents($root.'/'.$edition.'/func/bc-plate-app.php');
    loading_check(strpos($src, 'cdnjs.cloudflare.com/ajax/libs/bootstrap-icons') === false, 'icons do not depend on remote CSS');
    loading_check(strpos($src, 'cdn.jsdelivr.net/npm/sweetalert2') === false, 'alerts do not depend on remote JS');
    loading_check(strpos($src, '/jsfile/bc-custom-all.js" defer') !== false, 'helper does not block parser');
    loading_check(strpos($src, 'media="print" onload="this.media=\'all\'"') !== false, 'optional font is not render blocking');
    loading_check(strpos($src, "document.addEventListener('DOMContentLoaded', presentFlash") !== false, 'feedback waits for deferred library');
    loading_check(strpos($src, "close.textContent = 'Dismiss'") !== false, 'nonblocking fallback is dismissible');
    loading_check(strpos($src, "receipt.textContent = 'View Receipt'") !== false, 'fallback retains receipt access');

    foreach (['web/Register.php', 'web/PasswordRecovery.php', 'web/DeleteAccount.php'] as $auth_page) {
        $auth_src = file_get_contents($root.'/'.$edition.'/'.$auth_page);
        loading_check(strpos($auth_src, 'code.jquery.com') === false, "$edition $auth_page drops unused blocking jQuery CDN");
        loading_check(strpos($auth_src, 'cdn.jsdelivr.net/npm/sweetalert2') === false, "$edition $auth_page uses local SweetAlert2");
    }
    $budget_src = file_get_contents($root.'/'.$edition.'/web/ai-budgeting.php');
    loading_check(strpos($budget_src, 'cdn.jsdelivr.net/npm/chart.js') === false && strpos($budget_src, 'chart.umd.js" defer') !== false, "$edition ai-budgeting uses deferred local Chart.js");
    loading_check(strpos(file_get_contents($root.'/'.$edition.'/web/Dashboard.php'), 'biometric-handler.js" defer') !== false, "$edition Dashboard defers biometric-handler.js");
    loading_check(strpos(file_get_contents($root.'/'.$edition.'/web/AccountSettings.php'), 'biometric-handler.js" defer') !== false, "$edition AccountSettings defers biometric-handler.js");
    loading_check(strpos(file_get_contents($root.'/'.$edition.'/web/GiftCard.php'), 'bc-feature-action.js" defer') !== false, "$edition GiftCard defers bc-feature-action.js");
    loading_check(strpos(file_get_contents($root.'/'.$edition.'/web/SendFund.php'), 'bc-feature-action.js" defer') !== false, "$edition SendFund defers bc-feature-action.js");
    loading_check(!file_exists($root.'/'.$edition.'/jsfile/bc-guide.js'), "$edition unused bc-guide.js removed");
}
require $root.'/DGV7.0-SAAS/func/bc-plate-app.php';
$_SERVER['HTTP_HOST'] = 'console.example.test'; $_SERVER['HTTPS'] = 'on';
loading_check(bc_app_base() === 'https://console.example.test', 'fallback base uses the host, not a variable-variable');
echo "$count web-loading checks passed\n";
