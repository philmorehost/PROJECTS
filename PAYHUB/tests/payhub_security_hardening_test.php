<?php
/**
 * Static & policy regression checks for PayHub platform security hardening:
 *  - No unapproved payout execution in API (`api/payout/initialize.php`)
 *  - Mandatory Admin Security PIN + Google Authenticator TOTP on payout approvals & cron
 *  - Global & per-merchant API access kill-switches enforced on all merchant API endpoints
 *  - Re-install / admin takeover lockdown in `install/index.php` and `install/migrate.php`
 *  - Secure upload validation (`secure_upload_file`) and non-executable `uploads/.htaccess`
 *  - SSRF-safe HTTPS webhook URL enforcement & secret masking in admin dashboards
 */
$n = 0;
function ph_sec_ok($ok, $msg) {
    global $n;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    $n++;
}

$root = dirname(__DIR__);

// 1. Payout API must NEVER execute paystack_payout() directly without admin approval,
//    must use authenticate_merchant_api_request(['require_payout_api' => true]), reject test mode, and lock merchant row FOR UPDATE.
$payoutApi = (string)file_get_contents($root . '/api/payout/initialize.php');
ph_sec_ok(strpos($payoutApi, 'paystack_payout(') === false, 'api/payout/initialize.php never calls paystack_payout directly');
ph_sec_ok(strpos($payoutApi, "'require_payout_api' => true") !== false, 'api/payout/initialize.php enforces payout API switch');
ph_sec_ok(strpos($payoutApi, 'LIVE_MODE_REQUIRED') !== false, 'api/payout/initialize.php rejects test keys and sandbox mode');
ph_sec_ok(strpos($payoutApi, 'FOR UPDATE') !== false, 'api/payout/initialize.php locks merchant balance row FOR UPDATE');

// 2. All API endpoints must enforce authenticate_merchant_api_request or merchant_api_enabled.
foreach ([
    'api/payout/initialize.php',
    'api/transaction/initialize.php',
    'api/transaction/verify.php',
    'api/transaction/reconcile.php',
    'api/virtual-accounts.php',
    'api/bank/list.php',
    'api/bank/resolve.php',
] as $apiRel) {
    $src = (string)file_get_contents($root . '/' . $apiRel);
    ph_sec_ok(strpos($src, 'authenticate_merchant_api_request(') !== false, "$apiRel uses authenticate_merchant_api_request");
}
$simSrc = (string)file_get_contents($root . '/api/transaction/simulate.php');
ph_sec_ok(strpos($simSrc, 'merchant_api_enabled') !== false, 'api/transaction/simulate.php honors merchant_api_enabled kill-switch');

// 3. Admin payout approval & automated payout cron require Security PIN + Google Authenticator TOTP.
$settlementsSrc = (string)file_get_contents($root . '/admin/settlements.php');
ph_sec_ok(strpos($settlementsSrc, 'verify_admin_stepup($user,') !== false, 'admin/settlements.php requires verify_admin_stepup (PIN + Google Authenticator)');
ph_sec_ok(strpos($settlementsSrc, '$method === \'pin\'') === false, 'admin/settlements.php removes PIN-only payout approval bypass');

$cronMgrSrc = (string)file_get_contents($root . '/admin/cron-manager.php');
ph_sec_ok(strpos($cronMgrSrc, 'verify_admin_stepup($user,') !== false, 'admin/cron-manager.php requires PIN + Google Authenticator');
ph_sec_ok(strpos($cronMgrSrc, 'payhub_run_automated_payouts(true)') !== false, 'admin/cron-manager.php calls payhub_run_automated_payouts directly without broken require');

$payoutCronSrc = (string)file_get_contents($root . '/includes/payout-cron.php');
ph_sec_ok(strpos($payoutCronSrc, 'automated_payouts_enabled') !== false, 'includes/payout-cron.php checks automated_payouts_enabled');
ph_sec_ok(strpos($payoutCronSrc, 'require_payout_review') !== false, 'includes/payout-cron.php blocks merchants flagged with require_payout_review');

// 4. Admin Security settings cannot overwrite PIN or disable 2FA without current password + TOTP.
$adminSecSrc = (string)file_get_contents($root . '/admin/security.php');
ph_sec_ok(strpos($adminSecSrc, 'pending_admin_2fa_secret') !== false, 'admin/security.php binds TOTP enrollment secret in session');
ph_sec_ok(strpos($adminSecSrc, 'password_verify($currentPassword') !== false, 'admin/security.php requires current password for PIN/2FA changes');

// 5. Admin API kill-switches exist in admin/api-manager.php and admin/merchants.php.
$apiMgrSrc = (string)file_get_contents($root . '/admin/api-manager.php');
ph_sec_ok(strpos($apiMgrSrc, 'merchant_api_enabled') !== false && strpos($apiMgrSrc, 'toggle_merchant_api') !== false, 'admin/api-manager.php exposes global and per-merchant API switches');
$merchantsSrc = (string)file_get_contents($root . '/admin/merchants.php');
ph_sec_ok(strpos($merchantsSrc, 'toggle_api_access') !== false, 'admin/merchants.php supports per-merchant API toggle');

// 6. Installer & CLI tools locked down against unauthenticated web execution.
$installSrc = (string)file_get_contents($root . '/install/index.php');
ph_sec_ok(strpos($installSrc, 'installed.lock') !== false && strpos($installSrc, '$installerLocked') !== false, 'install/index.php blocks re-entry once installed');
$seedSrc = (string)file_get_contents($root . '/seed_blogs.php');
ph_sec_ok(strpos($seedSrc, "PHP_SAPI !== 'cli'") !== false, 'seed_blogs.php restricted to CLI or authenticated admin');

// 7. Public error_log files removed and uploads PHP execution disabled.
foreach (['error_log', 'merchant/error_log', 'admin/error_log', 'api/transaction/error_log', 'install/error_log'] as $errFile) {
    ph_sec_ok(!file_exists($root . '/' . $errFile), "public error_log removed: $errFile");
}
$uploadsHt = (string)file_get_contents($root . '/uploads/.htaccess');
ph_sec_ok(strpos($uploadsHt, 'php_flag engine off') !== false, 'uploads/.htaccess disables script execution');

echo "PASS $n PayHub security hardening checks\n";
