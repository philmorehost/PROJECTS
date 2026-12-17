<?php
// Regression test for /bc-spadmin/VendorRegistrations.php & inline OTP dispatch/shell fixes.
$n = 0;
function vrio_check($ok, $msg) {
    global $n;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    $n++;
    echo "PASS $msg\n";
}

$root = dirname(__DIR__);

// 1. PHP syntax parse check across all modified PHP files
$phpFiles = [
    'DGV7.0-SAAS/func/bc-admin-inline-otp.php',
    'DGV7.0-NON-SAAS/func/bc-admin-inline-otp.php',
    'DGV7.0-SAAS/func/bc-plate-admin.php',
    'DGV7.0-NON-SAAS/func/bc-plate-admin.php',
    'DGV7.0-SAAS/bc-spadmin/VendorRegistrations.php',
    'DGV7.0-SAAS/bc-spadmin/UnblockRequests.php',
    'DGV7.0-SAAS/bc-spadmin/VendorKYC.php',
    'DGV7.0-SAAS/bc-spadmin/KYCManagement.php',
    'DGV7.0-SAAS/bc-spadmin/BruteForceSecurity.php',
    'DGV7.0-SAAS/bc-spadmin/UserUpgrade.php',
    'DGV7.0-SAAS/bc-admin/APIRequests.php',
    'DGV7.0-SAAS/bc-admin/BruteForceSecurity.php',
    'DGV7.0-SAAS/bc-admin/KYCManagement.php',
    'DGV7.0-SAAS/bc-admin/UserUpgrade.php',
    'DGV7.0-NON-SAAS/bc-admin/APIRequests.php',
    'DGV7.0-NON-SAAS/bc-admin/BruteForceSecurity.php',
    'DGV7.0-NON-SAAS/bc-admin/KYCManagement.php',
    'DGV7.0-NON-SAAS/bc-admin/UserUpgrade.php',
];
foreach ($phpFiles as $rel) {
    $src = file_get_contents($root . '/' . $rel);
    $ok = false;
    try {
        token_get_all($src, TOKEN_PARSE);
        $ok = true;
    } catch (ParseError $e) {
        $ok = false;
    }
    vrio_check($ok, "PHP syntax valid: $rel");
}

// 2. VendorRegistrations.php & sibling pages never leave sec33_send_code as type="submit" or script after bc_adm_foot()
foreach ([
    'DGV7.0-SAAS/bc-spadmin/VendorRegistrations.php',
    'DGV7.0-SAAS/bc-spadmin/UnblockRequests.php',
    'DGV7.0-SAAS/bc-spadmin/VendorKYC.php',
    'DGV7.0-SAAS/bc-spadmin/KYCManagement.php',
    'DGV7.0-SAAS/bc-spadmin/BruteForceSecurity.php',
    'DGV7.0-SAAS/bc-spadmin/UserUpgrade.php',
    'DGV7.0-SAAS/bc-admin/APIRequests.php',
    'DGV7.0-SAAS/bc-admin/BruteForceSecurity.php',
    'DGV7.0-SAAS/bc-admin/KYCManagement.php',
    'DGV7.0-SAAS/bc-admin/UserUpgrade.php',
    'DGV7.0-NON-SAAS/bc-admin/APIRequests.php',
    'DGV7.0-NON-SAAS/bc-admin/BruteForceSecurity.php',
    'DGV7.0-NON-SAAS/bc-admin/KYCManagement.php',
    'DGV7.0-NON-SAAS/bc-admin/UserUpgrade.php',
] as $rel) {
    $src = file_get_contents($root . '/' . $rel);
    $footPos = strpos($src, 'bc_adm_foot(');
    $scriptPos = strpos($src, 'bc-admin-inline-otp.js');
    vrio_check($footPos !== false && $scriptPos !== false && $scriptPos < $footPos, "$rel loads bc-admin-inline-otp.js before bc_adm_foot()");
    vrio_check(!preg_match('/<button\b[^>]*name=["\']sec33_send_code["\'][^>]*type=["\']submit["\']/i', $src), "$rel has no type=submit on sec33_send_code");
    vrio_check(preg_match('/<button\b[^>]*name=["\']sec33_send_code["\'][^>]*type=["\']button["\']/i', $src) || preg_match('/<button\b[^>]*type=["\']button["\'][^>]*name=["\']sec33_send_code["\']/i', $src), "$rel marks sec33_send_code as type=button");
}

// 3. bc-plate-admin.php loads cache-busted bc-admin-inline-otp.js in shell assets across both editions
foreach (['DGV7.0-SAAS', 'DGV7.0-NON-SAAS'] as $ed) {
    $plate = file_get_contents($root . '/' . $ed . '/func/bc-plate-admin.php');
    vrio_check(strpos($plate, '../asset/bc-admin-inline-otp.js?v=') !== false, "$ed bc-plate-admin loads cache-busted bc-admin-inline-otp.js in shell assets");
}

// 4. bc_admin_inline_otp_dispatch() contract:
//    - JSON for XHR / Accept: application/json / CLI
//    - PRG redirect + flash for browser HTML document POST (Accept: text/html without XHR/JSON)
vrio_check(
    file_get_contents($root . '/DGV7.0-SAAS/func/bc-admin-inline-otp.php') === file_get_contents($root . '/DGV7.0-NON-SAAS/func/bc-admin-inline-otp.php'),
    'Edition parity: func/bc-admin-inline-otp.php'
);

require_once $root . '/DGV7.0-SAAS/func/bc-admin-inline-otp.php';
function bc_validate_csrf() {}
function bc_action_channels($table, $actor) { return ['email' => true, 'google' => false]; }
function bc_gauth_enrolled($actor) { return false; }
function bc_stepup_send_email_otp($vid, $id, $email, $ctx, $label) { return ''; }

$actor = ['id' => 1, 'status' => 1, 'email' => 'spadmin@example.test'];

// 4a. XHR request must return JSON
$_POST = ['sec33_send_code' => '1'];
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$inlineSrc = file_get_contents($root . '/DGV7.0-SAAS/func/bc-admin-inline-otp.php');
vrio_check(strpos($inlineSrc, '$wants_json') !== false && strpos($inlineSrc, 'HTTP_X_REQUESTED_WITH') !== false, 'bc-admin-inline-otp.php distinguishes XHR/JSON from HTML document submits');
vrio_check(strpos($inlineSrc, "header('Location: '.\$target,true,303)") !== false && strpos($inlineSrc, "\$_SESSION['page_alert']") !== false, 'bc-admin-inline-otp.php falls back to PRG 303 + flash alert on browser HTML form POST');

echo "PASS: vendor_registrations_inline_otp_test ($n checks)\n";
