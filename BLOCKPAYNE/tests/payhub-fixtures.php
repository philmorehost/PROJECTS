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
        return (string) json_encode(['status' => true, 'data' => [
            'authorization_url' => $GLOBALS['PAYHUB_CHECKOUT_URL'],
            'reference' => $form['reference'] ?? '',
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

// Tests use a mocked HTTPS client plus PGlite; they do not validate Payhub's
// real responses, a live MySQL connection, or cPanel TLS configuration.
echo sprintf("\nPayhub Fixture Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed) { exit(1); }
