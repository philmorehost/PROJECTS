<?php
/**
 * BlockPayne <-> VTU CryptoHub Integration Contract & Logic Test
 * Tests config helpers, direct/nowpayments rail invoice formatting,
 * rate overlay, HMAC-SHA256 webhook verification, and CI parity invariants.
 */

$root = dirname(__DIR__);
$n = 0;
function bp_chk($ok, $msg) {
    global $n;
    $n++;
    if (!$ok) {
        throw new RuntimeException("blockpayne_integration_test failed [$n]: $msg");
    }
    echo "ok $msg\n";
}

// 1. Edition parity & security invariants
$sharedFiles = [
    'func/bc-blockpayne.php',
    'func/bc-fintech-api-access.php',
    'func/bc-crypto-a2p.php',
    'users-blockpayne.php',
    'bc-admin/CryptoHub.php',
    'bc-admin/CryptoInvoices.php',
    'bc-admin/ServiceControl.php',
    'web/CryptoHub.php',
    'web/CryptoInvoices.php',
    'web/ViewCryptoInvoice.php',
    'web/api/crypto.php',
];
foreach ($sharedFiles as $rel) {
    $a = file_get_contents($root . '/DGV7.0-SAAS/' . $rel);
    $b = file_get_contents($root . '/DGV7.0-NON-SAAS/' . $rel);
    bp_chk($a !== false && $a === $b, "edition parity for $rel");
    bp_chk(stripos($a, 'bybit') === false, "no Bybit dependency in $rel");
    bp_chk(!preg_match('/\b(CREATE|ALTER|DROP|TRUNCATE)\s+TABLE\b/i', $a), "no runtime DDL in $rel");
}

// 2. Webhook & UI contract checks
$hookSrc = file_get_contents($root . '/DGV7.0-SAAS/users-blockpayne.php');
bp_chk(strpos($hookSrc, 'X-BlockPayne-Signature') !== false && strpos($hookSrc, 'bc_bp_handle_webhook') !== false, 'users-blockpayne.php verifies X-BlockPayne-Signature via bc_bp_handle_webhook');

$webSrc = file_get_contents($root . '/DGV7.0-SAAS/web/CryptoHub.php');
bp_chk(strpos($webSrc, 'bc_bp_start_sell_checkout') !== false && strpos($webSrc, 'bc_bp_start_deposit_checkout') !== false, 'web/CryptoHub.php wires BlockPayne sell & deposit checkout');
bp_chk(strpos($webSrc, 'launchBlockPayneInline') !== false && strpos($webSrc, 'bpVerifyInvoice') !== false, 'web/CryptoHub.php wires BlockPayne Inline SDK and server verification');
bp_chk(strpos($webSrc, 'getPlisio') === false && strpos($webSrc, 'createPlisioInvoice') === false && strpos($webSrc, 'plisioCashOut') === false, 'web/CryptoHub.php keeps Plisio removed');

$admSrc = file_get_contents($root . '/DGV7.0-SAAS/bc-admin/CryptoHub.php');
bp_chk(strpos($admSrc, 'save_blockpayne_config') !== false && strpos($admSrc, 'activate_blockpayne_provider') !== false, 'bc-admin/CryptoHub.php exposes BlockPayne config & provider activation');
bp_chk(strpos($admSrc, 'bc_bp_report_payout') !== false && strpos($admSrc, 'sync_bp_order') !== false, 'bc-admin/CryptoHub.php supports payout reporting and P2A sync');

$spPgSrc = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/PaymentGateway.php');
bp_chk(strpos($spPgSrc, 'save-sp-blockpayne') === false && strpos($spPgSrc, 'bc-blockpayne.php') === false, 'bc-spadmin/PaymentGateway.php keeps BlockPayne credentials vendor-only');
bp_chk(strpos($spPgSrc, 'bc_fintech_api_providers() as $fintech_slug') !== false && strpos($spPgSrc, 'fintech_api_price_') !== false, 'bc-spadmin/PaymentGateway.php allows Super Admin to set BlockPayne SAAS API price');

$spScSrc = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/ServiceControl.php');
$adScSrc = file_get_contents($root . '/DGV7.0-SAAS/bc-admin/ServiceControl.php');
bp_chk(strpos($spScSrc, "'blockpayne' => 'BlockPayne (Crypto)'") !== false, 'bc-spadmin/ServiceControl.php lists BlockPayne in Global Payment Gateways');
bp_chk(strpos($adScSrc, "'blockpayne' => 'BlockPayne (Crypto)'") !== false, 'bc-admin/ServiceControl.php lists BlockPayne in Payment Gateways');

$adPgSrc = file_get_contents($root . '/DGV7.0-SAAS/bc-admin/PaymentGateway.php');
bp_chk(strpos($adPgSrc, 'buy-fintech-api') !== false && strpos($adPgSrc, "api_slug === 'blockpayne'") !== false, 'bc-admin/PaymentGateway.php monetizes BlockPayne API access for SAAS vendors');

$bpFuncSrc = file_get_contents($root . '/DGV7.0-SAAS/func/bc-blockpayne.php');
bp_chk(strpos($bpFuncSrc, 'sas_super_admin_payment_gateways') === false && strpos($bpFuncSrc, 'bc_bp_get_super_admin_config') === false, 'func/bc-blockpayne.php uses vendor-only configuration without super-admin fallback');
bp_chk(strpos($bpFuncSrc, "isServiceEnabled('blockpayne'") !== false && strpos($bpFuncSrc, "bc_fintech_api_access(\$vid, 'blockpayne')") !== false, 'func/bc-blockpayne.php enforces both Service Control and SAAS monetization access');

// 3. Functional unit checks with mocked vendor options & BlockPayne HTTP transport
$GLOBALS['__bp_mock_opts'] = [];
function getVendorOption($vid, $name, $default = '') {
    return $GLOBALS['__bp_mock_opts'][$vid . ':' . $name] ?? $default;
}
function setVendorOption($vid, $name, $value) {
    $len = strlen((string)$value);
    if ($len > 225) {
        throw new RuntimeException("sas_settings VARCHAR(225) exceeded for $name ($len bytes)");
    }
    $GLOBALS['__bp_mock_opts'][$vid . ':' . $name] = (string)$value;
}

require_once $root . '/DGV7.0-SAAS/func/bc-crypto-a2p.php';
require_once $root . '/DGV7.0-SAAS/func/bc-blockpayne.php';

// Test SAAS monetization defaults & Service Control gate
$providers = bc_fintech_api_providers();
bp_chk(isset($providers['blockpayne']) && (int)$providers['blockpayne']['default_price'] === 100000, 'bc_fintech_api_providers includes blockpayne with N100,000 default price');
bp_chk(bc_fintech_api_price('blockpayne') === 100000.0, 'bc_fintech_api_price(blockpayne) defaults to 100000.0');
bp_chk(!bc_fintech_api_access(9, 'blockpayne'), 'unpurchased SAAS vendor does not have BlockPayne API access');
$lockedCfg = bc_bp_get_config(9);
bp_chk($lockedCfg['api_access'] === false && $lockedCfg['enabled'] === false && $lockedCfg['api_price'] === 100000.0, 'bc_bp_get_config disables BlockPayne when SAAS API license is unpurchased');
$GLOBALS['__bp_mock_opts']['9:fintech_api_access_blockpayne'] = date('c') . '|ENT_TEST_1';
bp_chk(bc_fintech_api_access(9, 'blockpayne'), 'purchased SAAS vendor has BlockPayne API access');
$unlockedCfg = bc_bp_get_config(9);
bp_chk($unlockedCfg['api_access'] === true && $unlockedCfg['service_enabled'] === true, 'bc_bp_get_config marks BlockPayne licensed after SAAS purchase');

// Test rail asset restrictions & coin mapping
bp_chk(bc_bp_rail_assets('nowpayments') === ['BTC', 'USDT_TRC20'], 'nowpayments rail restricts supported assets to BTC & USDT_TRC20');
bp_chk(in_array('ETH', bc_bp_rail_assets('direct'), true) && in_array('USDT_ERC20', bc_bp_rail_assets('direct'), true), 'direct rail includes ETH and USDT_ERC20');
bp_chk(bc_bp_to_coin('USDT_TRC20') === 'USDT-TRC20' && bc_bp_to_coin('BTC') === 'BTC' && bc_bp_to_coin('TRX') === '', 'asset mapping converts VTU codes to BlockPayne coins');

$npCfg = [
    'vendor_id' => 9,
    'enabled' => true,
    'api_key' => 'bp_live_test_secret_12345',
    'webhook_secret' => 'whsec_test_987654321',
    'base_url' => 'https://blockpayne.payhub.com.ng',
    'inline_script_url' => 'https://blockpayne.payhub.com.ng/inline.js',
    'rail' => 'nowpayments',
    'display_mode' => 'inline',
    'fiat_currency' => 'USD',
    'auto_credit_sell' => true,
    'supported_assets' => bc_bp_rail_assets('nowpayments'),
];
bp_chk(bc_bp_supports_asset($npCfg, 'USDT_TRC20') && !bc_bp_supports_asset($npCfg, 'ETH'), 'bc_bp_supports_asset enforces nowpayments rail asset constraints');

$directCfg = $npCfg;
$directCfg['rail'] = 'direct';
$directCfg['supported_assets'] = bc_bp_rail_assets('direct');
bp_chk(bc_bp_supports_asset($directCfg, 'ETH') && bc_bp_supports_asset($directCfg, 'USDT_ERC20') && !bc_bp_supports_asset($directCfg, 'TRX'), 'direct rail supports ETH/USDT_ERC20 and rejects TRX');

// Test HMAC-SHA256 verification
$sampleBody = '{"event":"invoice.confirmed","invoice":{"invoice_id":"bp_inv_1","status":"confirmed"}}';
$validSig = hash_hmac('sha256', $sampleBody, 'whsec_test_987654321');
bp_chk(bc_bp_verify_webhook_signature($sampleBody, $validSig, 'whsec_test_987654321'), 'HMAC-SHA256 signature verification accepts valid signature');
bp_chk(!bc_bp_verify_webhook_signature($sampleBody, 'deadbeef', 'whsec_test_987654321'), 'HMAC-SHA256 signature verification rejects invalid signature');

// Test mocked HTTP client for rates & invoice creation
$GLOBALS['__bc_bp_mock_http'] = function ($cfg, $method, $path, $payload, $extraHeaders) {
    if ($method === 'GET' && strpos($path, '/api/v1/rates') !== false) {
        return [
            'ok' => true,
            'http_code' => 200,
            'rates' => [
                'BTC' => 91500.0,
                'USDT-TRC20' => 1.0,
            ],
        ];
    }
    if ($method === 'POST' && strpos($path, '/api/v1/invoices') !== false) {
        if (($payload['checkout_mode'] ?? '') === 'nowpayments' && ($payload['fiat_currency'] ?? '') !== 'USD') {
            return ['ok' => false, 'http_code' => 400, 'error' => 'fiat_currency must be USD'];
        }
        return [
            'ok' => true,
            'http_code' => 201,
            'invoice_id' => 'bp_inv_mock_001',
            'rail' => $payload['checkout_mode'] ?? 'direct',
            'checkout_url' => 'https://blockpayne.payhub.com.ng/pay/bp_inv_mock_001',
            'inline_checkout_url' => 'https://blockpayne.payhub.com.ng/pay/bp_inv_mock_001?inline=1',
            'inline_script_url' => 'https://blockpayne.payhub.com.ng/inline.js',
            'deposit_address' => 'TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL',
            'crypto_amount' => '25.000000',
            'payment_uri' => 'tron:TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL?amount=25',
        ];
    }
    return ['ok' => false, 'http_code' => 404, 'error' => 'Not mocked'];
};

$bpRates = bc_bp_fetch_rates($npCfg);
bp_chk($bpRates['ok'] && abs($bpRates['rates']['BTC'] - 91500.0) < 0.01 && abs($bpRates['rates']['USDT_TRC20'] - 1.0) < 0.01, 'bc_bp_fetch_rates maps BlockPayne coin USD prices');

$inv = bc_bp_create_invoice($npCfg, [
    'fiat_amount' => 25.0,
    'fiat_currency' => 'NGN',
    'usd_amount' => 25.0,
    'asset' => 'USDT_TRC20',
    'order_id' => 'BP-SELL-TEST01',
    'buyer_email' => 'user@example.com',
    'callback_url' => 'https://merchant.example.com/users-blockpayne.php',
]);
bp_chk($inv['ok'] && $inv['invoice_id'] === 'bp_inv_mock_001' && $inv['rail'] === 'nowpayments' && $inv['fiat_currency'] === 'USD', 'bc_bp_create_invoice enforces USD fiat for nowpayments and returns inline metadata');

echo "PASS $n BlockPayne integration checks\n";
