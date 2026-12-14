<?php
/**
 * Regression checks for:
 *  1. Two-tier Personal / Business account consolidation (Agent retired, handle_upgrade.php & upgrade price settings removed).
 *  2. Strict logged-in Business + developer_api gate on web/APIDocs.php, full web/api/*.php documentation coverage, and no public/non-Business APIDocs links.
 *  3. Categorized, searchable Service Control Center expansion & web/*.php isServiceEnabled() enforcement across SAAS & NON-SAAS.
 */

$checks = 0;
$failures = 0;
function csc_chk($ok, $label) {
    global $checks, $failures;
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $label\n";
    }
}

$root = dirname(__DIR__);
$editions = array('DGV7.0-SAAS', 'DGV7.0-NON-SAAS');

$shared = array(
    'web/APIDocs.php',
    'web/BusinessUpgrade.php',
    'web/SiteMap.php',
    'Downloads/index.php',
    'func/bc-plate-app.php',
    'func/bc-paid-entitlements.php',
    'bc-admin/ServiceControl.php',
    'bc-admin/UserUpgrade.php',
    'bc-admin/AIMarketing.php',
    'bc-admin/SendMail.php',
    'bc-admin/APIRequests.php',
    'bc-admin/ajax-save-plans.php',
    'jsfile/bc-custom-vendor.js',
);

foreach ($shared as $rel) {
    csc_chk(
        file_get_contents($root . '/DGV7.0-SAAS/' . $rel) === file_get_contents($root . '/DGV7.0-NON-SAAS/' . $rel),
        "SAAS/NON-SAAS parity: $rel"
    );
}

$expected_new_service_keys = array(
    'bulk_airtime', 'bulk_data', 'finpay', 'receive_payment', 'live_rates',
    'crypto_invoices', 'batch_transactions', 'transaction_calculator',
    'number_checker', 'number_filter', 'ai_budgeting', 'developer_api',
    'kyc_verification', 'business_upgrade', 'support_chat', 'biometric_auth',
    'website_order_request', 'wallet_funding_card',
);

$product_pages_3col = array('Airtime.php', 'Betting.php', 'BulkSMS.php', 'Electric.php', 'Exam.php', 'Rechargecard.php');
$product_pages_4col = array('Cable.php', 'CorporateData.php', 'Datacard.php', 'DirectData.php', 'SharedData.php', 'SmeData.php');

$web_service_gates = array(
    'BulkAirtime.php' => 'bulk_airtime',
    'BulkData.php' => 'bulk_data',
    'FinPay.php' => 'finpay',
    'Receive.php' => 'receive_payment',
    'LiveRates.php' => 'live_rates',
    'CryptoInvoices.php' => 'crypto_invoices',
    'ViewCryptoInvoice.php' => 'crypto_invoices',
    'BatchTransactions.php' => 'batch_transactions',
    'BatchDetails.php' => 'batch_transactions',
    'TransactionCalculator.php' => 'transaction_calculator',
    'NumberChecker.php' => 'number_checker',
    'NumberFilter.php' => 'number_filter',
    'ai-budgeting.php' => 'ai_budgeting',
    'AISuite.php' => 'ai_suite',
    'KYCVerification.php' => 'kyc_verification',
    'BusinessUpgrade.php' => 'business_upgrade',
    'biometric-ajax.php' => 'biometric_auth',
    'ajax-support-chat.php' => 'support_chat',
    'Fund.php' => 'wallet_funding_card',
    'Airtime.php' => 'airtime',
    'Cable.php' => 'cable',
    'Electric.php' => 'electric',
    'Betting.php' => 'betting',
    'Exam.php' => 'exam',
    'BulkSMS.php' => 'bulk_sms',
    'SubmitSenderID.php' => 'bulk_sms',
);

foreach ($editions as $ed) {
    $b = $root . '/' . $ed;

    // 1. Account level consolidation
    csc_chk(!file_exists($b . '/web/handle_upgrade.php'), "$ed web/handle_upgrade.php deleted");

    $bcfunc = file_get_contents($b . '/func/bc-func.php');
    csc_chk(strpos($bcfunc, '1 => "Personal", 2 => "Personal", 3 => "Business"') !== false, "$ed accountLevel() maps 1 & 2 to Personal and 3 to Business");

    $mq = file_get_contents($b . '/func/bc-mail-queue.php');
    csc_chk(strpos($mq, "account_level IN ('1','2')") !== false, "$ed mail queue treats level 1 and 2 as Personal");

    $accSet = file_get_contents($b . '/bc-admin/AccountSettings.php');
    csc_chk(strpos($accSet, 'update-upgrade-details') === false && strpos($accSet, 'User Account Upgrade Prices') === false, "$ed AccountSettings removes upgrade price editor");

    $uupg = file_get_contents($b . '/bc-admin/UserUpgrade.php');
    csc_chk(strpos($uupg, 'Smart Earner') === false && strpos($uupg, 'Agent Vendor') === false && strpos($uupg, 'API Vendor') === false, "$ed bc-admin/UserUpgrade uses Personal/Business only");

    $pricing = file_get_contents($b . '/web/Pricing.php');
    csc_chk(strpos($pricing, 'Personal (T2)') === false && strpos($pricing, 'sas_agent_parameter_values') === false, "$ed web/Pricing.php uses 2-tier Personal/Business pricing");

    $csvjs = file_get_contents($b . '/jsfile/bc-custom-vendor.js');
    csc_chk(strpos($csvjs, 'personal_level') !== false && strpos($csvjs, 'business_level') !== false, "$ed bc-custom-vendor.js supports personal_level/business_level CSV headers");

    $idApi = file_get_contents($b . '/bc-admin/IdentityAPI.php');
    csc_chk(strpos($idApi, 'nin_card_fee_agent') !== false && strpos($idApi, 'Fee — Personal Account') !== false && strpos($idApi, 'Agent (Level 2)') === false, "$ed IdentityAPI 2-tier UI mirrors agent fee");

    $dbc = file_get_contents($b . '/bc-admin/DataBundleCard.php');
    csc_chk(strpos($dbc, 'Personal (N)') !== false && strpos($dbc, 'Business (N)') !== false && strpos($dbc, 'Agent (N)') === false, "$ed DataBundleCard uses 2-tier UI");

    foreach ($product_pages_3col as $fn) {
        $src = file_get_contents($b . '/bc-admin/' . $fn);
        csc_chk(strpos($src, 'product_name,personal_level,business_level') !== false && strpos($src, 'id="agent-disc"') === false && strpos($src, "getCSVDetails('3')") !== false, "$ed bc-admin/$fn consolidated to 2-tier + 3-col CSV");
    }
    foreach ($product_pages_4col as $fn) {
        $src = file_get_contents($b . '/bc-admin/' . $fn);
        csc_chk(strpos($src, 'product_name,personal_level,business_level,days') !== false && strpos($src, 'id="agent-disc"') === false && strpos($src, "getCSVDetails('4')") !== false, "$ed bc-admin/$fn consolidated to 2-tier + 4-col CSV");
    }

    // 2. APIDocs gate & complete web/api coverage
    $cfg = file_get_contents($b . '/func/bc-config.php');
    csc_chk(strpos($cfg, '/web/APIDocs.php') === false, "$ed bc-config removes APIDocs.php from public whitelist");

    $docs = file_get_contents($b . '/web/APIDocs.php');
    csc_chk(strpos($docs, "isServiceEnabled('developer_api'") !== false, "$ed APIDocs enforces developer_api switch");
    csc_chk(strpos($docs, 'account_level') !== false && strpos($docs, "bc_fintech_account_type") !== false, "$ed APIDocs enforces logged-in Business gate");
    csc_chk(strpos($docs, 'request-api') === false, "$ed APIDocs drops legacy request-api self-service form");

    $missing_endpoints = array();
    foreach (glob($b . '/web/api/*.php') as $api_file) {
        $base = basename($api_file);
        if (strpos($docs, '/web/api/' . $base) === false && strpos($docs, $base) === false) {
            $missing_endpoints[] = $base;
        }
    }
    csc_chk(empty($missing_endpoints), "$ed APIDocs documents all web/api/*.php files (missing: " . implode(',', $missing_endpoints) . ")");

    $dl = file_get_contents($b . '/Downloads/index.php');
    csc_chk(strpos($dl, 'APIDocs.php') === false, "$ed Downloads/index.php has no public APIDocs link");

    // 3. ServiceControl expansion & web enforcement
    $sc = file_get_contents($b . '/bc-admin/ServiceControl.php');
    csc_chk(strpos($sc, 'sc-search-input') !== false && strpos($sc, 'sc-cat-pills') !== false, "$ed bc-admin/ServiceControl has categorized searchable UI");
    foreach ($expected_new_service_keys as $sk) {
        csc_chk(strpos($sc, "'" . $sk . "'") !== false, "$ed bc-admin/ServiceControl lists $sk");
    }

    foreach ($web_service_gates as $wfile => $skey) {
        $wsrc = file_get_contents($b . '/web/' . $wfile);
        csc_chk(strpos($wsrc, "isServiceEnabled('$skey'") !== false || strpos($wsrc, "isServiceEnabled(\"$skey\"") !== false, "$ed web/$wfile enforces isServiceEnabled('$skey')");
    }
}

// Super Admin ServiceControl & UserUpgrade
$sp_sc = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/ServiceControl.php');
csc_chk(strpos($sp_sc, 'sc-search-input') !== false && strpos($sp_sc, 'sc-cat-pills') !== false, 'SAAS bc-spadmin/ServiceControl has categorized searchable UI');
foreach ($expected_new_service_keys as $sk) {
    csc_chk(strpos($sp_sc, "'" . $sk . "'") !== false, "SAAS bc-spadmin/ServiceControl lists $sk");
}
$sp_up = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/UserUpgrade.php');
csc_chk(strpos($sp_up, 'Smart Earner') === false && strpos($sp_up, 'Agent Vendor') === false && strpos($sp_up, 'API Vendor') === false, 'SAAS bc-spadmin/UserUpgrade uses Personal/Business only');

// NON-SAAS public SEO / template APIDocs gating
$seo = file_get_contents($root . '/DGV7.0-NON-SAAS/func/seo-generator.php');
csc_chk(strpos($seo, 'APIDocs.php') === false, 'NON-SAAS seo-generator removes public APIDocs link');
foreach (array(4, 5) as $tpl_no) {
    $tpl = file_get_contents($root . '/DGV7.0-NON-SAAS/index-bc-style-template-' . $tpl_no . '.php');
    csc_chk(strpos($tpl, 'APIDocs.php') === false || strpos($tpl, 'account_level') !== false, "NON-SAAS template $tpl_no gates APIDocs link to Business users");
}

echo "$checks consolidation & service control checks run, $failures failed\n";
if ($failures > 0) exit(1);
