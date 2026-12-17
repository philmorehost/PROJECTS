<?php
/**
 * Regression test:
 * - bc-spadmin uses Security PIN + Email OTP ONLY when Google Auth is not activated.
 * - When Google Auth IS activated, bc-spadmin requires Google Auth (no Email OTP bypass).
 * - /bc-spadmin/VendorRegistrationSettings.php maps to sas_super_admin and renders
 *   Security PIN, Email OTP / Google Auth controls.
 */
chdir(dirname(__DIR__));
$fail = 0;
function sp_otp_chk($cond, $label) {
    global $fail;
    echo ($cond ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$cond) $fail++;
}

// 1. Edition parity for shared security files
foreach ([
    'func/bc-paid-security.php',
    'func/bc-gateway-api-settings.php',
    'func/bc-stepup.php',
    'func/bc-admin-inline-otp.php',
    'func/bc-admin-wallet-adjustment.php',
] as $rel) {
    $a = file_get_contents('DGV7.0-SAAS/' . $rel);
    $b = file_get_contents('DGV7.0-NON-SAAS/' . $rel);
    sp_otp_chk($a !== false && $a === $b, "Edition parity: $rel");
}

// 2. VendorRegistrationSettings.php static checks
$vrs = file_get_contents('DGV7.0-SAAS/bc-spadmin/VendorRegistrationSettings.php');
sp_otp_chk(strpos($vrs, "bc_paid_otp_dispatch(\$get_logged_spadmin_details,'spadmin',['vendor_registration_settings'])") !== false, 'VendorRegistrationSettings dispatches paid OTP');
sp_otp_chk(strpos($vrs, "bc_paid_fields(\$get_logged_spadmin_details,'vendor_registration_settings')") !== false, 'VendorRegistrationSettings renders bc_paid_fields');
sp_otp_chk(strpos($vrs, 'Security PIN') !== false && strpos($vrs, 'Email OTP / Google Auth') !== false, 'VendorRegistrationSettings displays Security PIN + Email OTP / Google Auth wording');

// 3. Test doubles and live behavioral verification
$_SESSION = ['_csrf_token' => 'tok'];
$GLOBALS['sp_stepup_calls'] = [];
$GLOBALS['sp_otp_sent'] = 0;
function bc_csrf_field() { return '<input type="hidden" name="_csrf_token" value="tok">'; }
function bc_validate_csrf() {
    if (($_POST['_csrf_token'] ?? '') !== 'tok') throw new RuntimeException('csrf');
}
function bc_action_channels($table, $actor) {
    $GLOBALS['sp_last_channel_table'] = $table;
    return ['google' => true, 'email' => true];
}
function bc_gauth_enrolled($row) {
    return is_array($row) && (string)($row['two_factor_type'] ?? 'none') === 'totp' && !empty($row['totp_secret']);
}
function bc_stepup_spadmin_verify($actor, $data, $context) {
    $GLOBALS['sp_stepup_calls'][] = [$actor['id'], $data, $context];
    if (($data['pin'] ?? '') !== '1234') return 'Invalid Security PIN';
    if (($data['factor_method'] ?? '') === 'email' && ($data['otp_code'] ?? '') === '654321') return '';
    if (($data['factor_method'] ?? '') === 'google' && ($data['totp_code'] ?? '') === '112233') return '';
    return 'Invalid code for method ' . ($data['factor_method'] ?? '');
}
function bc_stepup_send_email_otp($vid, $id, $email, $ctx, $label) {
    $GLOBALS['sp_otp_sent']++;
    return '';
}

require_once 'DGV7.0-SAAS/func/bc-paid-security.php';

sp_otp_chk(bc_paid_actor_table('vendor_registration_settings') === 'sas_super_admin', 'vendor_registration_settings resolves to sas_super_admin');
sp_otp_chk(bc_paid_actor_table('paid_gateway_prices') === 'sas_super_admin', 'paid_gateway_prices resolves to sas_super_admin');
sp_otp_chk(bc_paid_actor_table('paid_level_self') === 'sas_users', 'paid_level_self resolves to sas_users');
sp_otp_chk(bc_paid_actor_table('paid_module_klasha') === 'sas_vendors', 'vendor context resolves to sas_vendors');

$sp_no_gauth = [
    'id' => 1, 'email' => 'owner@example.test', 'status' => 1,
    'is_blocked' => 0, 'force_password_change' => 0,
    'security_pin' => 'hashed', 'two_factor_type' => 'none', 'totp_secret' => '',
];
$sp_with_gauth = [
    'id' => 1, 'email' => 'owner@example.test', 'status' => 1,
    'is_blocked' => 0, 'force_password_change' => 0,
    'security_pin' => 'hashed', 'two_factor_type' => 'totp', 'totp_secret' => 'gcm:sealed',
];

// 3a. UI fields when Google Auth is NOT activated -> Security PIN + Email OTP
ob_start();
bc_paid_fields($sp_no_gauth, 'vendor_registration_settings');
$html_no_gauth = ob_get_clean();
sp_otp_chk(($GLOBALS['sp_last_channel_table'] ?? '') === 'sas_super_admin', 'bc_paid_fields queries sas_super_admin for vendor_registration_settings');
sp_otp_chk(strpos($html_no_gauth, 'Security PIN') !== false && strpos($html_no_gauth, 'Email OTP') !== false, 'Unenrolled spadmin sees Security PIN and Email OTP');
sp_otp_chk(strpos($html_no_gauth, 'data-paid-otp="vendor_registration_settings"') !== false, 'Unenrolled spadmin sees Send email OTP button');
sp_otp_chk(strpos($html_no_gauth, 'name="factor_method" value="email"') !== false, 'Unenrolled spadmin defaults factor_method to email');

// 3b. UI fields when Google Auth IS activated -> Security PIN + Google Auth (no Email OTP button)
ob_start();
bc_paid_fields($sp_with_gauth, 'vendor_registration_settings');
$html_with_gauth = ob_get_clean();
sp_otp_chk(strpos($html_with_gauth, 'Security PIN') !== false && strpos($html_with_gauth, 'Google Auth code') !== false, 'Enrolled spadmin sees Security PIN and Google Auth code');
sp_otp_chk(strpos($html_with_gauth, 'data-paid-otp=') === false, 'Enrolled spadmin does NOT get Send email OTP button');
sp_otp_chk(strpos($html_with_gauth, 'name="factor_method" value="google"') !== false, 'Enrolled spadmin forces factor_method=google');

// 3c. Verification behavior
$err1 = bc_paid_verify($sp_no_gauth, 'spadmin', 'vendor_registration_settings', ['pin' => '1234', 'paid_factor' => '654321', 'factor_method' => 'auto']);
sp_otp_chk($err1 === '', 'Unenrolled spadmin succeeds with Security PIN + Email OTP');

// Attempted Email OTP bypass when Google Auth IS activated must force google and fail email OTP
$err2 = bc_paid_verify($sp_with_gauth, 'spadmin', 'vendor_registration_settings', ['pin' => '1234', 'paid_factor' => '654321', 'factor_method' => 'email']);
sp_otp_chk($err2 !== '' && end($GLOBALS['sp_stepup_calls'])[1]['factor_method'] === 'google', 'Enrolled spadmin cannot downgrade to Email OTP');

$err3 = bc_paid_verify($sp_with_gauth, 'spadmin', 'vendor_registration_settings', ['pin' => '1234', 'paid_factor' => '112233', 'factor_method' => 'google']);
sp_otp_chk($err3 === '', 'Enrolled spadmin succeeds with Security PIN + Google Auth');

// 3d. Verify bc_admin_inline_otp_dispatch, bc_admin_wallet_adjustment, and bc_stepup_spadmin_verify contracts
$inlineSrc = file_get_contents('DGV7.0-SAAS/func/bc-admin-inline-otp.php');
sp_otp_chk(strpos($inlineSrc, '$super && function_exists(\'bc_gauth_enrolled\') && bc_gauth_enrolled($actor)') !== false, 'Inline OTP dispatch refuses spadmin email OTP when Google Auth is activated');
$walletAdjSrc = file_get_contents('DGV7.0-SAAS/func/bc-admin-wallet-adjustment.php');
sp_otp_chk(strpos($walletAdjSrc, "\$role==='spadmin' && function_exists('bc_gauth_enrolled') && bc_gauth_enrolled(\$actor)") !== false, 'Wallet step-up OTP refuses spadmin email OTP when Google Auth is activated');
$stepupSrc = file_get_contents('DGV7.0-SAAS/func/bc-stepup.php');
sp_otp_chk(strpos($stepupSrc, "bc_gauth_enrolled(\$spadmin_row)") !== false && strpos($stepupSrc, "\$input['factor_method'] = 'google';") !== false, 'bc_stepup_spadmin_verify forces Google Auth on operational contexts when Google Auth is activated');
$pgSrc = file_get_contents('DGV7.0-SAAS/bc-spadmin/PaymentGateway.php');
sp_otp_chk(strpos($pgSrc, 'Email OTP if Google Authenticator is not activated') !== false, 'spadmin PaymentGateway documents PIN + Email OTP fallback when Google Auth is not activated');
$gwSaveSrc = file_get_contents('DGV7.0-SAAS/func/bc-gateway-api-settings.php');
sp_otp_chk(strpos($gwSaveSrc, "if(empty(\$GLOBALS['bc_paid_action_verified']))return false;") !== false, 'bc_gateway_prices_save relies on bc_paid_verify policy instead of blocking unenrolled spadmin');

echo PHP_EOL . ($fail === 0 ? 'PASS: spadmin_pin_email_otp_test' : "FAIL: $fail failures") . PHP_EOL;
exit($fail === 0 ? 0 : 1);
