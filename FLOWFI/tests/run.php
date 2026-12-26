<?php
declare(strict_types=1);

/**
 * Dependency-free smoke tests for money-critical helpers.
 * Run: php tests/run.php   (exit code 0 = all passed)
 */
require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Payments/PayhubClient.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$name}\n");
    }
}

// ---- amount parsing -------------------------------------------------------
check('amount_to_kobo 49.99', flowfi_amount_to_kobo('49.99') === 4999);
check('amount_to_kobo 5000', flowfi_amount_to_kobo('5000') === 500000);
check('amount_to_kobo 1.5', flowfi_amount_to_kobo('1.5') === 150);
check('amount_to_kobo 0', flowfi_amount_to_kobo('0') === 0);
check('amount_to_kobo rejects 3 decimals', flowfi_amount_to_kobo('1.234') === null);
check('amount_to_kobo rejects negative', flowfi_amount_to_kobo('-1') === null);
check('amount_to_kobo rejects text', flowfi_amount_to_kobo('abc') === null);
check('amount_to_kobo accepts int', flowfi_amount_to_kobo(800) === 80000);

check('parse_naira 1,250.50', flowfi_parse_naira_to_kobo('1,250.50') === 125050);
check('parse_naira 800', flowfi_parse_naira_to_kobo('800') === 80000);
check('parse_naira rejects empty', flowfi_parse_naira_to_kobo('') === null);
check('parse_naira rejects text', flowfi_parse_naira_to_kobo('abc') === null);

check('format_kobo 35000', flowfi_format_kobo(35000) === '₦350');
check('format_kobo 101', flowfi_format_kobo(101) === '₦1.01');
check('format_kobo 1000000', flowfi_format_kobo(1000000) === '₦10,000');

// ---- durations ------------------------------------------------------------
check('duration 60', flowfi_duration_label(60) === '1 hour');
check('duration 90', flowfi_duration_label(90) === '90 minutes');
check('duration 1440', flowfi_duration_label(1440) === '1 day');
check('duration 43200', flowfi_duration_label(43200) === '30 days');

// ---- integers ------------------------------------------------------------
check('nonneg int', flowfi_nonnegative_integer('42') === 42);
check('nonneg int rejects -1', flowfi_nonnegative_integer('-1') === null);
check('nonneg int rejects float text', flowfi_nonnegative_integer('4.2') === null);
check('speed label full speed', flowfi_speed_limit_label(null) === 'full speed');
check('speed label sub-megabit', flowfi_speed_limit_label(512) === '512 kbps');
check('speed label megabit', flowfi_speed_limit_label(2048) === '2.0 Mbps');

$previousBaseUrl = getenv('APP_BASE_URL');
$previousHost = $_SERVER['HTTP_HOST'] ?? null;
$previousHttps = $_SERVER['HTTPS'] ?? null;
putenv('APP_BASE_URL=');
$_SERVER['HTTP_HOST'] = 'flowfi.example.test';
$_SERVER['HTTPS'] = 'on';
check('public base URL derives from HTTPS request', flowfi_public_base_url() === 'https://flowfi.example.test');
if ($previousBaseUrl === false) {
    putenv('APP_BASE_URL');
} else {
    putenv('APP_BASE_URL=' . $previousBaseUrl);
}
if ($previousHost === null) {
    unset($_SERVER['HTTP_HOST']);
} else {
    $_SERVER['HTTP_HOST'] = $previousHost;
}
if ($previousHttps === null) {
    unset($_SERVER['HTTPS']);
} else {
    $_SERVER['HTTPS'] = $previousHttps;
}

// ---- domain normalisation --------------------------------------------------
check('domain lowercase', flowfi_normalize_license_domain('Example.COM') === 'example.com');
check('domain rejects path', flowfi_normalize_license_domain('example.com/x') === null);

// ---- HMAC ------------------------------------------------------------------
$secret = 'test-secret';
$body = '{"event":"charge.success"}';
$sig = hash_hmac('sha256', $body, $secret);
check('hmac valid', flowfi_verify_hmac_signature($body, $secret, $sig));
check('hmac uppercase header ok', flowfi_verify_hmac_signature($body, $secret, strtoupper($sig)));
check('hmac wrong secret', !flowfi_verify_hmac_signature($body, 'other', $sig));
check('hmac empty signature', !flowfi_verify_hmac_signature($body, $secret, ''));
check('hmac tampered body', !flowfi_verify_hmac_signature($body . ' ', $secret, $sig));

// ---- Payhub verify semantics ------------------------------------------------
check('ngn paid true', flowfi_ngn_is_paid(['paid' => true, 'data' => ['status' => 'success']]));
check('ngn status-only is not paid', !flowfi_ngn_is_paid(['status' => true, 'data' => ['status' => 'pending']]));
check('ngn pending is not paid', !flowfi_ngn_is_paid(['paid' => false, 'data' => ['status' => 'pending']]));
check('ngn failed', flowfi_ngn_status(['paid' => false, 'data' => ['status' => 'failed']]) === 'failed');
check('ngn pending', flowfi_ngn_status(['paid' => false, 'data' => ['status' => 'pending']]) === 'pending');

$order = ['reference' => 'FF-ABC', 'amount_kobo' => 80000];
$good = ['paid' => true, 'data' => ['reference' => 'FF-ABC', 'currency' => 'NGN', 'amount' => 80000, 'status' => 'success']];
check('ngn match', flowfi_ngn_order_matches($order, $good));
$wrongAmount = $good;
$wrongAmount['data']['amount'] = 79999;
check('ngn amount mismatch', !flowfi_ngn_order_matches($order, $wrongAmount));
$wrongCurrency = $good;
$wrongCurrency['data']['currency'] = 'USD';
check('ngn currency mismatch', !flowfi_ngn_order_matches($order, $wrongCurrency));
$wrongRef = $good;
$wrongRef['data']['reference'] = 'FF-OTHER';
check('ngn reference mismatch', !flowfi_ngn_order_matches($order, $wrongRef));
check('ngn hosted ref match', flowfi_ngn_order_matches($order, $wrongRef, 'FF-OTHER'));

// ---- BlockPayne invoice semantics ---------------------------------------------
$cryptoOrder = ['reference' => 'FF-XYZ', 'amount_kobo' => 35000, 'gateway_invoice_id' => 'INV-1'];
$invoice = ['status' => 'confirmed', 'invoice_id' => 'INV-1', 'order_id' => 'FF-XYZ', 'fiat_currency' => 'NGN', 'fiat_amount' => '350.00'];
check('crypto match', flowfi_crypto_order_matches($cryptoOrder, $invoice));
$detected = $invoice;
$detected['status'] = 'detected';
check('crypto detected is not confirmed', !flowfi_crypto_order_matches($cryptoOrder, $detected));
$badAmount = $invoice;
$badAmount['fiat_amount'] = '349.99';
check('crypto amount mismatch', !flowfi_crypto_order_matches($cryptoOrder, $badAmount));
$badOrder = $invoice;
$badOrder['order_id'] = 'FF-OTHER';
check('crypto order mismatch', !flowfi_crypto_order_matches($cryptoOrder, $badOrder));

// ---- SQL splitter ------------------------------------------------------------
$sql = "INSERT INTO t (a) VALUES ('one;two'); INSERT INTO t (a) VALUES ('three');";
$parts = flowfi_installer_split_sql($sql);
check('sql splitter keeps quoted semicolons', count($parts) === 2 && str_contains($parts[0], "'one;two'"));

// ---- vouchers ----------------------------------------------------------------
check('voucher normalize', flowfi_voucher_normalize(' abcd-efgh ijkl ') === 'ABCDEFGHIJKL');
check('voucher format', flowfi_voucher_format('ABCDEFGHIJKL') === 'ABCD-EFGH-IJKL');
for ($i = 0; $i < 50; $i++) {
    $code = flowfi_voucher_generate_code();
    if (strlen($code) !== FLOWFI_VOUCHER_LENGTH || preg_match('/[^A-Z2-9]/', $code) || preg_match('/[01OI]/', $code)) {
        check('voucher code charset', false);
        break;
    }
}
check('voucher codes generated cleanly', true);

// ---- speed payload -----------------------------------------------------------
check('speed payload null without caps', flowfi_speed_action_payload(['speed_down_kbps' => null, 'speed_up_kbps' => null]) === null);
check('speed payload down only', flowfi_speed_action_payload(['speed_down_kbps' => 2048, 'speed_up_kbps' => null]) === ['down_kbps' => 2048, 'up_kbps' => null]);
check('speed payload both', flowfi_speed_action_payload(['speed_down_kbps' => 2048, 'speed_up_kbps' => 512]) === ['down_kbps' => 2048, 'up_kbps' => 512]);

// ---- gateway labels ------------------------------------------------------------
check('label naira', flowfi_gateway_label('payhub_ngn') === 'Naira');
check('label crypto', flowfi_gateway_label('blockpayne_crypto') === 'Crypto');
check('label voucher', flowfi_gateway_label('voucher') === 'Voucher');
check('label long', flowfi_gateway_label('voucher', 'yes') === 'Voucher');

// ---- tenancy helpers -----------------------------------------------------------
check('slugify cleans punctuation', flowfi_slugify('  My Cafe & Lounge!  ') === 'my-cafe-lounge');
check('slugify fallback on empty', flowfi_slugify('', 'venue') === 'venue');
check('slugify trims hyphens', flowfi_slugify('---hello---') === 'hello');

check('role_can owner has structure', flowfi_role_can('owner', 'manage_structure'));
check('role_can manager lacks structure', !flowfi_role_can('manager', 'manage_structure'));
check('role_can manager has plans', flowfi_role_can('manager', 'manage_plans'));
check('role_can support lacks plans', !flowfi_role_can('support', 'manage_plans'));
check('role_can support has orders', flowfi_role_can('support', 'view_orders'));
check('role_can unknown role rejected', !flowfi_role_can('unknown', 'dashboard'));

check('admin_is_super truthy', flowfi_admin_is_super(['is_super' => 1]));
check('admin_is_super zero false', !flowfi_admin_is_super(['is_super' => 0]));
check('admin_is_super missing false', !flowfi_admin_is_super([]));

check('admin_can super bypasses role', flowfi_admin_can(['is_super' => 1, 'business_role' => 'support'], 'manage_structure'));
check('admin_can non-super respects role', !flowfi_admin_can(['is_super' => 0, 'business_role' => 'support'], 'manage_structure'));
check('admin_can owner role granted', flowfi_admin_can(['is_super' => 0, 'business_role' => 'owner'], 'manage_structure'));

check('portal_path root default omits b', flowfi_portal_path('/', [], 'default') === '/');
check('portal_path root null omits b', flowfi_portal_path('/', [], null) === '/');
check('portal_path root slug appends b', flowfi_portal_path('/', [], 'cafe') === '/?b=cafe');
check(
    'portal_path with query appends b',
    flowfi_portal_path('/redeem.php', ['mac' => 'aa:bb:cc:dd:ee:ff'], 'cafe') === '/redeem.php?mac=aa%3Abb%3Acc%3Add%3Aee%3Aff&b=cafe'
);

$portalUrlDefault = flowfi_portal_url('AA:BB:CC:DD:EE:FF', 'default');
check('portal_url default omits b', !str_contains($portalUrlDefault, 'b=default') && str_contains($portalUrlDefault, 'mac=AA%3ABB%3ACC%3ADD%3AEE%3AFF'));
$portalUrlCafe = flowfi_portal_url('AA:BB:CC:DD:EE:FF', 'cafe');
check('portal_url tenant keeps b', str_contains($portalUrlCafe, 'b=cafe') && str_contains($portalUrlCafe, 'mac=AA%3ABB%3ACC%3ADD%3AEE%3AFF'));

flowfi_set_runtime_business_id(42);
check('runtime business id set', flowfi_runtime_business_id() === 42);
flowfi_set_runtime_business_id(null);
check('runtime business id cleared', flowfi_runtime_business_id() === null);

echo "Passed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
