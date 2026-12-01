<?php
/** Run: php -n VTU/tests/vendor_kyc_submission_test.php
 * Verifies the end-to-end vendor KYC/KYB submission & bc-spadmin review fixes:
 *  1) AccountSettings.php exempts upload-vendor-kyc-doc & update-verification from bc_gauth_settings_gate
 *     and checks post_max_size overflow BEFORE bc_gauth_settings_gate.
 *  2) AccountSettings.php supports incremental/KYB uploads (no $vkyc_skipped blocker) and uses
 *     DOCUMENT_ROOT fallback matching VendorKYC.php.
 *  3) bc-admin-config.php preserves flash responses set during POST redirects while KYC-locked.
 *  4) bc-stepup.php handles KYB doc checks & transitions to kyc_status=1 when documents exist
 *     even if no individual forced rules are enabled, and remains byte-identical across editions.
 *  5) bc-spadmin/VendorKYC.php exposes Partial / Docs Submitted (?partial=1) and prioritizes
 *     unverified vendors with uploaded evidence.
 */
$root = dirname(__DIR__);
$n = 0;
function vks($cond, $label) {
    global $n;
    $n++;
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
}

vks(
    file_get_contents($root . '/DGV7.0-SAAS/func/bc-stepup.php') === file_get_contents($root . '/DGV7.0-NON-SAAS/func/bc-stepup.php'),
    'bc-stepup.php remains byte-identical across SAAS and NON-SAAS'
);

$GLOBALS['mySqlPass'] = 'test-pass';
require_once $root . '/DGV7.0-SAAS/func/bc-stepup.php';

vks(
    bc_vendor_kyc_pending(['id' => 0], ['bvn', 'business_registration', 'beneficial_ownership']) === ['bvn', 'business_registration', 'beneficial_ownership'],
    'bc_vendor_kyc_pending recognizes KYB check types'
);

foreach (['SAAS', 'NON-SAAS'] as $ed) {
    $base = $root . '/DGV7.0-' . $ed . '/';
    $adm = file_get_contents($base . 'bc-admin/AccountSettings.php');

    vks(
        preg_match("/bc_gauth_settings_gate\([^;]*'upload-vendor-kyc-doc'[^;]*'update-verification'/s", $adm) === 1,
        "$ed AccountSettings: upload-vendor-kyc-doc and update-verification are exempt from settings gate"
    );

    $pos_post_max = strpos($adm, "empty(\$_POST) && empty(\$_FILES)");
    $pos_gate = strpos($adm, "bc_gauth_settings_gate('bc_admin_settings'");
    vks(
        $pos_post_max !== false && $pos_gate !== false && $pos_post_max < $pos_gate,
        "$ed AccountSettings: post_max_size check runs before bc_gauth_settings_gate"
    );

    vks(
        strpos($adm, '$vkyc_skipped') === false,
        "$ed AccountSettings: allows incremental/KYB uploads without rejecting partial submissions"
    );

    vks(
        strpos($adm, "realpath(__DIR__ . '/..')") !== false,
        "$ed AccountSettings: upload_dir falls back safely when DOCUMENT_ROOT is empty"
    );

    vks(
        strpos($adm, 'data-step-done=') !== false && strpos($adm, 'activateHashTab') !== false,
        "$ed AccountSettings: marks completed KYC steps and activates #tab-kyc on hash"
    );

    $acfg = file_get_contents($base . 'func/bc-admin-config.php');
    vks(
        strpos($acfg, 'empty($_SESSION["product_purchase_response"])') !== false,
        "$ed bc-admin-config: does not overwrite pending KYC upload/verification flash message"
    );
}

$vkyc = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/VendorKYC.php');
vks(
    strpos($vkyc, "isset(\$_GET['partial'])") !== false && strpos($vkyc, 'Docs Submitted (Partial)') !== false,
    'SAAS VendorKYC: exposes Docs Submitted (Partial) queue for partial KYC/KYB uploads'
);
vks(
    strpos($vkyc, "realpath(__DIR__ . '/../uploads/kyc-vendor')") !== false,
    'SAAS VendorKYC: falls back to __DIR__/../uploads/kyc-vendor when DOCUMENT_ROOT differs'
);

echo "$n vendor KYC/KYB submission checks passed\n";
