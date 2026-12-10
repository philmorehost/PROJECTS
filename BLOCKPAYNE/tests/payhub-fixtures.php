<?php
declare(strict_types=1);

// The stripped PHP-WASM runtime has no cURL. Exercise the actual Payhub client
// and prefund ledger against deterministic HTTPS responses, never a live API.
foreach (['CURLOPT_RETURNTRANSFER', 'CURLOPT_POST', 'CURLOPT_POSTFIELDS',
    'CURLOPT_HTTPHEADER', 'CURLOPT_TIMEOUT', 'CURLOPT_CONNECTTIMEOUT',
    'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_SSL_VERIFYHOST', 'CURLINFO_HTTP_CODE'] as $i => $name) {
    if (!defined($name)) { define($name, $i + 1); }
}
$GLOBALS['PAYHUB_CHECKOUT_URL'] = 'https://checkout.payhub.example/pay/fixture';
$GLOBALS['PAYHUB_RESPONSE'] = [];
$GLOBALS['PAYHUB_REQUEST'] = [];
function curl_init(string $url): object { return (object) ['url' => $url, 'options' => []]; }
function curl_setopt_array(object $handle, array $options): bool { $handle->options = $options; return true; }
function curl_exec(object $handle): string
{
    $GLOBALS['PAYHUB_REQUEST'] = ['url' => $handle->url, 'options' => $handle->options];
    if (str_ends_with($handle->url, '/api/transaction/initialize')) {
        parse_str((string) ($handle->options[CURLOPT_POSTFIELDS] ?? ''), $form);
        $retRef = isset($GLOBALS['PAYHUB_INIT_REF']) ? (string) $GLOBALS['PAYHUB_INIT_REF'] : ($form['reference'] ?? '');
        return (string) json_encode(['status' => true, 'message' => 'Transaction initialized', 'data' => [
            'authorization_url' => $GLOBALS['PAYHUB_CHECKOUT_URL'],
            'reference' => $retRef,
            'access_code' => $retRef,
        ]]);
    }
    return (string) json_encode($GLOBALS['PAYHUB_RESPONSE']);
}
function curl_getinfo(object $handle, int $option): int { return 200; }
function curl_close(object $handle): void {}

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\PrefundController;
use App\Services\PayhubService;
use App\Support\Database;
use App\Support\Env;
use App\Support\Settings;

$passed = 0;
$failed = 0;
function payhub_assert(string $name, bool $condition): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . " [payhub] {$name}\n";
    $condition ? $passed++ : $failed++;
}

Env::setRuntime('DB_CONNECTION', 'pglite');
$pdo = new PDO('pgsql:memory://', 'postgres', 'postgres', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Database::setConnection($pdo);
Database::migrate($pdo);
Settings::setMany([
    'payhub_enabled' => '1',
    'payhub_base_url' => 'https://gateway.payhub.example',
    'payhub_secret_key' => 'sk_fixture_only',
    'usd_ngn_rate' => '1600',
    'payhub_fee_bearer' => 'platform',
]);
$pdo->exec("INSERT INTO users (name, email, password, role, status)
    VALUES ('Payhub Fixture', 'payhub@example.test', 'hash', 'merchant', 'active')");
$userId = (int) $pdo->lastInsertId();
$merchant = ['id' => $userId, 'name' => 'Payhub Fixture', 'email' => 'payhub@example.test'];
$prefund = new PrefundController();

$init = $prefund->initializePayhub($merchant, ['usd_amount' => 10]);
$reference = (string) ($init['reference'] ?? '');
$quote = $pdo->query("SELECT gateway_amount_minor, gateway_currency, status FROM transactions WHERE gateway = 'payhub' ORDER BY id LIMIT 1")->fetch();
payhub_assert('Initialization stores exact NGN minor-unit quote before redirect',
    ($init['ok'] ?? false) && $quote['status'] === 'pending' && (int) $quote['gateway_amount_minor'] === 1600000
    && $quote['gateway_currency'] === 'NGN' && $init['authorization_url'] === $GLOBALS['PAYHUB_CHECKOUT_URL']
    && $GLOBALS['PAYHUB_REQUEST']['url'] === 'https://gateway.payhub.example/api/transaction/initialize');

$GLOBALS['PAYHUB_CHECKOUT_URL'] = 'javascript:alert(1)';
$badCheckout = $prefund->initializePayhub($merchant, ['usd_amount' => 5]);
payhub_assert('A non-HTTPS checkout URL never reaches the merchant',
    !$badCheckout['ok'] && !isset($badCheckout['authorization_url']));
$GLOBALS['PAYHUB_CHECKOUT_URL'] = 'https://checkout.payhub.example/pay/fixture';

$paid = ['status' => true, 'data' => [
    'reference' => $reference, 'status' => 'success', 'amount' => 1600000, 'currency' => 'NGN',
]];
$GLOBALS['PAYHUB_RESPONSE'] = $paid;
$GLOBALS['PAYHUB_RESPONSE']['data']['amount'] = '1600000invalid';
$malformed = (new PayhubService())->verifyTransaction($reference);
$rejectedMalformed = $prefund->confirmPayhubReference($reference, $userId);
payhub_assert('Live verification rejects integer-prefix junk rather than truncating to the quote',
    !$malformed['ok'] && !$rejectedMalformed['ok']);

$GLOBALS['PAYHUB_RESPONSE']['data']['amount'] = '1600000.5';
$rejectedFraction = $prefund->confirmPayhubReference($reference, $userId);
payhub_assert('Live verification rejects fractional kobo rather than truncating to the quote', !$rejectedFraction['ok']);

$GLOBALS['PAYHUB_RESPONSE'] = $paid;
$GLOBALS['PAYHUB_RESPONSE']['data']['reference'] = 'DIFFERENT-REFERENCE';
$rejectedReference = $prefund->confirmPayhubReference($reference, $userId);
payhub_assert('A live verification result must echo the requested transaction reference', !$rejectedReference['ok']);

$GLOBALS['PAYHUB_RESPONSE'] = $paid;
$GLOBALS['PAYHUB_RESPONSE']['data']['amount'] = 1599999;
$underpaid = $prefund->confirmPayhubReference($reference, $userId);
$GLOBALS['PAYHUB_RESPONSE'] = $paid;
$GLOBALS['PAYHUB_RESPONSE']['data']['currency'] = 'USD';
$wrongCurrency = $prefund->confirmPayhubReference($reference, $userId);
payhub_assert('Verified underpayment and wrong currency cannot credit the original USD top-up',
    !$underpaid['ok'] && !$wrongCurrency['ok']);

$GLOBALS['PAYHUB_RESPONSE'] = $paid;
$wrongMerchant = $prefund->confirmPayhubReference($reference, $userId + 1);
payhub_assert('Interactive verification is bound to the signed-in merchant', !$wrongMerchant['ok']);

$firstCredit = $prefund->confirmPayhubReference($reference, $userId);
$secondCredit = $prefund->confirmPayhubReference($reference, $userId);
$balance = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$userId} AND currency = 'USD'")->fetchColumn();
$txStatus = (string) $pdo->query("SELECT status FROM transactions WHERE tx_hash = '{$reference}' AND gateway = 'payhub'")->fetchColumn();
payhub_assert('A valid server-to-server verification credits $10 once and remains idempotent',
    $firstCredit['ok'] && $secondCredit['ok'] && !empty($secondCredit['already_confirmed'])
    && abs($balance - 10.00) < 0.0001 && $txStatus === 'confirmed');

// --- Test Admin Min / Max Prefund Deposit Limits ---
Settings::set('min_prefund_deposit_usd', '5.00');
Settings::set('max_prefund_deposit_usd', '500.00');

$belowMin = $prefund->initializePayhub($merchant, ['usd_amount' => 4.99]);
payhub_assert('Top-up below admin min_prefund_deposit is rejected',
    !$belowMin['ok'] && str_contains($belowMin['error'] ?? '', 'between $5.00 and $500.00 USD'));

$aboveMax = $prefund->initializePayhub($merchant, ['usd_amount' => 501.00]);
payhub_assert('Top-up above admin max_prefund_deposit is rejected',
    !$aboveMax['ok'] && str_contains($aboveMax['error'] ?? '', 'between $5.00 and $500.00 USD'));

// Flexible decimal amounts (e.g. $10.80 and $10.00) are accepted
$validDec = $prefund->initializePayhub($merchant, ['usd_amount' => 10.80]);
payhub_assert('Top-up with decimal amount $10.80 is accepted within deposit limits',
    $validDec['ok'] && !empty($validDec['reference']) && abs($validDec['usd_amount'] - 10.80) < 0.001);

$validTen = $prefund->initializePayhub($merchant, ['usd_amount' => 10.00]);
payhub_assert('Top-up with decimal amount $10.00 is accepted within deposit limits',
    $validTen['ok'] && !empty($validTen['reference']) && abs($validTen['usd_amount'] - 10.00) < 0.001);

// Auto-healing of legacy step artifact values (10.10 -> 10.00, 100001.00 -> 100000.00)
$pdo = Database::connection();
$pdo->exec("UPDATE settings SET key_value = '10.10' WHERE key_name = 'min_prefund_deposit_usd'");
$pdo->exec("UPDATE settings SET key_value = '100001.00' WHERE key_name = 'max_prefund_deposit_usd'");
Settings::flush();
payhub_assert('Legacy step artifact 10.10 automatically normalizes to 10.00 in Settings',
    Settings::get('min_prefund_deposit_usd') === '10.00');
payhub_assert('Legacy step artifact 100001.00 automatically normalizes to 100000.00 in Settings',
    Settings::get('max_prefund_deposit_usd') === '100000.00');

// Reset limits
Settings::set('min_prefund_deposit_usd', '1.00');
Settings::set('max_prefund_deposit_usd', '10000.00');

// --- Test PayHub Fee Quote and Merchant Surcharge ---
Settings::set('payhub_fee_bearer', 'merchant');
$feeQuote = (new PayhubService())->fetchFeeQuote(16000.00);
// 1.5% of 16,000 = 240 + 100 = 340 NGN
payhub_assert('PayHub fee calculation accurately applies 1.5% + 100 flat fee',
    abs($feeQuote['fee'] - 340.00) < 0.01 && $feeQuote['fee_kobo'] === 34000);

$feeInit = $prefund->initializePayhub($merchant, ['usd_amount' => 10]);
payhub_assert('Merchant top-up includes PayHub fee and inline checkout script metadata',
    $feeInit['ok'] && (int)$feeInit['amount_kobo'] === 1634000
    && $feeInit['fee_ngn'] === '340.00' && $feeInit['amount_ngn'] === '16340.00'
    && str_contains($feeInit['inline_script'] ?? '', '/inline.js'));

parse_str((string) ($GLOBALS['PAYHUB_REQUEST']['options'][CURLOPT_POSTFIELDS] ?? ''), $initPayload);
payhub_assert('PayHub initialize receives explicit Naira amount and amount_unit to prevent 100x overbilling',
    isset($initPayload['amount_unit']) && $initPayload['amount_unit'] === 'naira'
    && (float)$initPayload['amount'] === 16340.00);

// Confirm payment for the fee-inclusive top-up
$feeRef = (string) $feeInit['reference'];
$GLOBALS['PAYHUB_RESPONSE'] = [
    'status' => true,
    'data'   => ['reference' => $feeRef, 'status' => 'success', 'amount' => 1634000, 'currency' => 'NGN'],
];
$feeCredit = $prefund->confirmPayhubReference($feeRef, $userId);
$balAfterFee = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$userId} AND currency = 'USD'")->fetchColumn();
payhub_assert('Fee-inclusive PayHub deposit confirms and credits full $10.00 USD to merchant prefund wallet',
    $feeCredit['ok'] && abs($balAfterFee - 20.00) < 0.0001);

// --- Test PayHub Gateway-Generated Reference Alignment ---
$gatewayRef = 'PH_c6b41e557eb2c6fd';
$GLOBALS['PAYHUB_INIT_REF'] = $gatewayRef;
$gatewayInit = $prefund->initializePayhub($merchant, ['usd_amount' => 15]);
$pendingRow = $pdo->query("SELECT tx_hash, status, amount, gateway_amount_minor FROM transactions WHERE tx_hash = '{$gatewayRef}' AND gateway = 'payhub'")->fetch();

payhub_assert('Initialization adopts gateway-assigned reference and preserves pending status without failing',
    $gatewayInit['ok'] === true && $gatewayInit['reference'] === $gatewayRef
    && !empty($pendingRow) && $pendingRow['status'] === 'pending'
    && (float) $pendingRow['amount'] === 15.00);

$GLOBALS['PAYHUB_RESPONSE'] = [
    'status' => true,
    'data'   => ['reference' => $gatewayRef, 'status' => 'success', 'amount' => (int) $pendingRow['gateway_amount_minor'], 'currency' => 'NGN'],
];
$gatewayCredit = $prefund->confirmPayhubReference($gatewayRef, $userId);
$balAfterGateway = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$userId} AND currency = 'USD'")->fetchColumn();
payhub_assert('Gateway-assigned reference confirms and credits merchant wallet successfully',
    $gatewayCredit['ok'] && abs($balAfterGateway - 35.00) < 0.0001);
unset($GLOBALS['PAYHUB_INIT_REF']);

// --- Test PayHub Webhook With Gateway Fee Surcharge (requested_amount vs amount) ---
$surchargeRef = 'PH_d498cca4bf154a59';
$pdo->prepare(
    'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, gateway_amount_minor, gateway_currency, description, status, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([$userId, 'prefund_deposit', '1.00000000', 'USD', $surchargeRef, 'payhub', 152471, 'NGN', 'Payhub Top-Up ($1.00)', 'pending', bp_now()]);

$feeWebhookPayload = json_encode([
    'event' => 'charge.success',
    'data'  => [
        'reference'        => $surchargeRef,
        'requested_amount' => 152471,
        'amount'           => 154793,
        'gateway_amount'   => 154793,
        'fee_amount'       => 2322,
        'status'           => 'success',
        'currency'         => 'NGN',
    ],
]);
$hookSig = hash_hmac('sha256', (string) $feeWebhookPayload, 'sk_fixture_only');
$whRes1 = $prefund->handlePayhubWebhook((string) $feeWebhookPayload, $hookSig);
$whRes2 = $prefund->handlePayhubWebhook((string) $feeWebhookPayload, $hookSig);
$balAfterSurcharge = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$userId} AND currency = 'USD'")->fetchColumn();

payhub_assert('PayHub webhook with gateway fee surcharge (154793 vs 152471) returns HTTP 200 and credits wallet idempotently',
    $whRes1['ok'] === true && $whRes1['status_code'] === 200
    && $whRes2['ok'] === true && $whRes2['status_code'] === 200
    && abs($balAfterSurcharge - 36.00) < 0.0001);

// Tests use a mocked HTTPS client plus PGlite; they do not validate Payhub's
// real responses, a live MySQL connection, or cPanel TLS configuration.
echo sprintf("\nPayhub Fixture Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed) { exit(1); }
