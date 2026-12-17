<?php
/**
 * Regression test for mobile app purchases & verifications when Personal users
 * have developer API disabled (api_status != 1) and authenticate via rotating app_token.
 *
 * Root cause prevented:
 *   web/func/{data,airtime,betting,cable,card,electric,exam,sms,bank-transfer,requery-transaction}.php
 *   uppercase $purchase_method ("app" -> "APP"). Previously, web/api/*.php checked
 *   `$purchase_method != "app"` AFTER the include in a separate if/elseif block, so every
 *   personal user with api_status=2 had their transaction overwritten with
 *   "API approval needed, Contact Admin".
 */

$root = dirname(__DIR__);
$editions = ['DGV7.0-SAAS', 'DGV7.0-NON-SAAS'];
$passed = 0;

function mapi_check(bool $cond, string $label): void {
    global $passed;
    if (!$cond) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $passed++;
}

$endpoints = [
    'data.php',
    'airtime.php',
    'betting.php',
    'cable.php',
    'card.php',
    'electric.php',
    'exam.php',
    'requery.php',
    'sms.php',
    'withdrawal.php',
    'verify-bank.php',
    'verify-betting.php',
    'verify-cable.php',
    'verify-electric.php',
];

// 1. Static parity, PHP syntax parse check & structural invariants across SAAS & NON-SAAS
foreach ($editions as $ed) {
    foreach (array_merge($endpoints, ['betting-plans.php', 'register.php']) as $ep) {
        $srcParse = file_get_contents("$root/$ed/web/api/$ep");
        $parsedOk = true;
        try {
            token_get_all($srcParse, TOKEN_PARSE);
        } catch (ParseError $e) {
            $parsedOk = false;
        }
        mapi_check($parsedOk, "$ed/web/api/$ep passes PHP syntax parse check");
    }
    $compatSrc = file_get_contents("$root/$ed/func/bc-app-request-compat.php");
    $compatOk = true;
    try {
        token_get_all($compatSrc, TOKEN_PARSE);
    } catch (ParseError $e) {
        $compatOk = false;
    }
    mapi_check($compatOk, "$ed/func/bc-app-request-compat.php passes PHP syntax parse check");

    foreach ($endpoints as $ep) {
        $path = "$root/$ed/web/api/$ep";
        $src = file_get_contents($path);
        mapi_check($src !== false, "$ed/web/api/$ep readable");
        mapi_check(strpos($src, '$is_app_session = bc_api_is_app_session(') !== false,
            "$ed/web/api/$ep stores immutable \$is_app_session");
        mapi_check(strpos($src, '$purchase_method != "app"') === false,
            "$ed/web/api/$ep does not compare mutable \$purchase_method != \"app\"");
        mapi_check(strpos($src, '$purchase_method == "app"') === false,
            "$ed/web/api/$ep does not rely on mutable \$purchase_method == \"app\" for gating");
        mapi_check(strpos($src, '} elseif (!$is_app_session && (int)$get_logged_user_details["api_status"] !== 1)') !== false,
            "$ed/web/api/$ep uses mutually-exclusive elseif with !\$is_app_session for developer API approval gate");
    }

    // betting-plans.php must not overwrite $purchase_method = "api"
    $bp = file_get_contents("$root/$ed/web/api/betting-plans.php");
    mapi_check($bp !== false && !preg_match('/^\s*\$purchase_method\s*=\s*"api"\s*;/m', $bp),
        "$ed/web/api/betting-plans.php preserves bc_api_is_app_session() result");

    // register.php creates personal accounts with api_status='2' (developer API disabled)
    $reg = file_get_contents("$root/$ed/web/api/register.php");
    mapi_check($reg !== false && preg_match("/'1',\s*'\\\$api_key_sql'.*'2',\s*'1'/s", $reg) === 1,
        "$ed/web/api/register.php initializes new personal accounts with api_status='2'");
}

mapi_check(
    md5_file("$root/DGV7.0-SAAS/func/bc-app-request-compat.php") === md5_file("$root/DGV7.0-NON-SAAS/func/bc-app-request-compat.php"),
    'bc-app-request-compat.php is byte-identical across editions'
);

// 2. Runtime behavior of bc_app_normalized_token_from_legacy_body with empty CGI env var
require_once "$root/DGV7.0-SAAS/func/bc-app-token.php";
require_once "$root/DGV7.0-SAAS/func/bc-app-request-compat.php";

$fakeV2 = 'v2_' . str_repeat('A', 43) . '_' . str_repeat('b', 64);
$_SERVER['HTTP_AUTHORIZATION'] = '';
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = '';
$_SERVER['HTTP_X_APP_TOKEN'] = '';
$_POST = ['api_key' => $fakeV2];
mapi_check(
    bc_app_normalized_token_from_legacy_body($_POST, $fakeV2) === $fakeV2,
    'empty HTTP_AUTHORIZATION CGI env var does not suppress v2_ app token fallback'
);

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid-explicit-token';
mapi_check(
    bc_app_normalized_token_from_legacy_body($_POST, $fakeV2) === '',
    'non-empty HTTP_AUTHORIZATION header is never overridden by legacy body fallback'
);
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_APP_TOKEN']);
$_POST = [];

// 3. Simulate exact endpoint flow after ../func/*.php mutates $purchase_method = strtoupper($purchase_method)
$evalDecision = static function (array $user, bool $is_app_session): string {
    $purchase_method = $is_app_session ? 'app' : 'api';
    $api_json_response_encode = '';
    if (($user['api_status'] == 1 || $is_app_session) && (int)$user['status'] === 1 && empty($user['is_blocked'])) {
        // Simulate ../func/data.php uppercasing $purchase_method
        $purchase_method = strtoupper($purchase_method);
        $api_json_response_encode = json_encode(['status' => 'success', 'desc' => 'Transaction Successful', 'mode' => $purchase_method]);
    } elseif ((int)$user['status'] !== 1 || !empty($user['is_blocked'])) {
        $api_json_response_encode = json_encode(['status' => 'failed', 'desc' => 'Your account is currently suspended or blocked.']);
    } elseif (!$is_app_session && (int)$user['api_status'] !== 1) {
        $api_json_response_encode = json_encode(['status' => 'failed', 'desc' => 'API approval needed, Contact Admin']);
    }
    return $api_json_response_encode;
};

$personalDisabledApi = ['api_status' => 2, 'status' => 1, 'is_blocked' => 0];
$resApp = json_decode($evalDecision($personalDisabledApi, true), true);
mapi_check($resApp['status'] === 'success' && $resApp['mode'] === 'APP',
    'personal app session with api_status=2 succeeds even when func/*.php uppercases $purchase_method to APP');

$resExternalUnapproved = json_decode($evalDecision($personalDisabledApi, false), true);
mapi_check($resExternalUnapproved['status'] === 'failed' && $resExternalUnapproved['desc'] === 'API approval needed, Contact Admin',
    'external API call with api_status=2 still denied with API approval needed');

$resExternalZero = json_decode($evalDecision(['api_status' => 0, 'status' => 1, 'is_blocked' => 0], false), true);
mapi_check($resExternalZero['status'] === 'failed' && $resExternalZero['desc'] === 'API approval needed, Contact Admin',
    'external API call with api_status=0 also denied with API approval needed');

$resBusinessApproved = json_decode($evalDecision(['api_status' => 1, 'status' => 1, 'is_blocked' => 0], false), true);
mapi_check($resBusinessApproved['status'] === 'success' && $resBusinessApproved['mode'] === 'API',
    'approved developer API call (api_status=1) succeeds');

$resBlockedApp = json_decode($evalDecision(['api_status' => 2, 'status' => 1, 'is_blocked' => 1], true), true);
mapi_check($resBlockedApp['status'] === 'failed' && strpos($resBlockedApp['desc'], 'suspended or blocked') !== false,
    'blocked app user receives suspended/blocked message');

echo "PASS $passed mobile app api_status isolation checks\n";
