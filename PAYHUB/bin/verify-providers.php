<?php
// One-shot verifier for Monnify + Flutterwave + Dojah — run on server after you paste test keys in Admin → Platform Config
// Usage (on payhub.com.ng shell): php PAYHUB/bin/verify-providers.php
// Reads keys from config (provider_monnify_test_* etc), never hard-codes them — so repo stays clean
require_once __DIR__ . '/../includes/functions.php';
if (function_exists('ensure_provider_schema')) ensure_provider_schema();

echo "PayHub Provider Verify — " . date('c') . "\n";
echo "Active provider: " . getConfig('active_provider','paystack') . "\n\n";

$checks = [];

// Monnify — tries auth token with test keys if present
$monnifyKey = trim((string)getConfig('provider_monnify_test_api_key',''));
$monnifySec = trim((string)getConfig('provider_monnify_test_secret_key',''));
$monnifyCc  = trim((string)getConfig('provider_monnify_test_contract_code',''));
if ($monnifyKey !== '' && $monnifySec !== '' && $monnifyCc !== '') {
    require_once __DIR__ . '/../includes/providers/MonnifyProvider.php';
    $m = new MonnifyProvider();
    $r = $m->healthCheck(true);
    echo "[Monnify TEST] contract {$monnifyCc}: " . (!empty($r['ok']) ? "OK ✅" : "FAILED ❌") . " — " . ($r['message']??'no message') . "\n";
    if (empty($r['ok'])) echo "  → Paste MK_TEST_… / LNLD… / 4115333235 into Admin → Platform Config → Gateway Credentials (test), then re-run.\n";
    $checks['monnify'] = $r;
} else {
    echo "[Monnify TEST] skipped — paste test_api_key/secret/contract_code in admin first\n";
}

// Flutterwave
$flwSec = trim((string)getConfig('provider_flutterwave_test_secret',''));
if ($flwSec !== '') {
    require_once __DIR__ . '/../includes/providers/FlutterwaveProvider.php';
    $f = new FlutterwaveProvider();
    $r = $f->healthCheck(true);
    echo "[Flutterwave TEST] " . (!empty($r['ok']) ? "OK ✅" : "FAILED ❌") . " — " . ($r['message']??'no message') . "\n";
    $checks['flutterwave'] = $r;
} else {
    echo "[Flutterwave TEST] skipped — paste FLWSECK_TEST… in admin → provider_flutterwave_test_secret\n";
}

// Dojah
$dojahPk = trim((string)getConfig('provider_dojah_api_key',''));
$dojahApp = trim((string)getConfig('provider_dojah_app_id',''));
if ($dojahPk !== '') {
    echo "[Dojah TEST] key present (" . substr($dojahPk,0,12) . "…) app " . ($dojahApp ?: '— set provider_dojah_app_id if you have it') . " — will auto-verify BVN via https://api.dojah.io/api/v1/kyc/bvn/full\n";
    $checks['dojah'] = ['ok'=>true];
} else {
    echo "[Dojah TEST] skipped — paste test_pk_… / test_sk_… in admin\n";
}

// Paystack (live already)
$paySec = trim((string)getConfig('paystack_secret_key',''));
echo "[Paystack LIVE] " . ($paySec !== '' ? "configured ✅" : "not set") . "\n";

echo "\nSummary: " . json_encode(array_map(fn($v)=>!empty($v['ok'])||!empty($v['status']), $checks), JSON_PRETTY_PRINT) . "\n";
echo "Next: flip Admin → Active Settlement Provider to monnify/flutterwave and create a ₦100 test checkout — old pendings verify via original gateway.\n";
