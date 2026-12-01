<?php
declare(strict_types=1);

// PHP-WASM has no cURL. Mock only the node service's HTTPS responses so this
// fixture verifies the real callback/reconciliation path without live networks.
foreach (['CURLOPT_RETURNTRANSFER', 'CURLOPT_FOLLOWLOCATION', 'CURLOPT_TIMEOUT',
    'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_USERAGENT',
    'CURLINFO_HTTP_CODE'] as $i => $name) {
    if (!defined($name)) { define($name, $i + 1); }
}
$GLOBALS['CHAIN_BTC_TXS'] = [];
$GLOBALS['CHAIN_TRON_TXS'] = [];
function curl_init(string $url): object { return (object) ['url' => $url]; }
function curl_setopt_array(object $handle, array $options): bool { return true; }
function curl_exec(object $handle): string
{
    $url = $handle->url;
    if (str_contains($url, '/btc/address/') && str_ends_with($url, '/txs')) {
        return json_encode($GLOBALS['CHAIN_BTC_TXS']);
    }
    if (str_ends_with($url, '/btc/blocks/tip/height')) { return '120'; }
    if (str_contains($url, '/tron/v1/accounts/') && str_contains($url, 'only_confirmed=true')) {
        return json_encode(['success' => true, 'data' => $GLOBALS['CHAIN_TRON_TXS']]);
    }
    return '{}';
}
function curl_getinfo(object $handle, int $option): int { return 200; }
function curl_close(object $handle): void {}

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\GatewayController;
use App\Support\Database;
use App\Support\Env;
use App\Support\Settings;

$passed = 0;
$failed = 0;
function chain_assert(string $name, bool $condition): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . " [chain] {$name}\n";
    $condition ? $passed++ : $failed++;
}

Env::setRuntime('DB_CONNECTION', 'pglite');
$pdo = new PDO('pgsql:memory://', 'postgres', 'postgres', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Database::setConnection($pdo);
Database::migrate($pdo);
Settings::set('btc_rpc_or_api_url', 'https://mock.invalid/btc');
Settings::set('tron_api_url', 'https://mock.invalid/tron');
$pdo->prepare("INSERT INTO users (name, email, password, role, status) VALUES ('Fixture Merchant', 'fixture@example.com', 'hash', 'merchant', 'active')")->execute();
$merchant = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance) VALUES (?, 'USD', '2.00')")->execute([$merchant]);
$addInvoice = $pdo->prepare('INSERT INTO invoices
    (user_id, invoice_id, crypto_amount, fiat_amount, fiat_currency, currency,
     deposit_address, is_prefund, status, callback_token_hash, manual_review, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$btcAddress = 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu';
$btcOther = 'bc1qnjg0jd8228aq7egyzacy8cys3knf9xvrerkf9g';
$btcTx = str_repeat('a', 64);
$token = str_repeat('f', 64);
$addInvoice->execute([$merchant, 'INV-FIXTURE-BTC', '0.10000000', '100.00', 'USD', 'BTC', $btcAddress,
    Database::boolVal(false, $pdo), 'pending', hash('sha256', $token), Database::boolVal(false, $pdo), bp_now()]);
$gw = new GatewayController();
$baseTx = ['txid' => $btcTx, 'vout' => [['scriptpubkey_address' => $btcAddress, 'value' => 9000000]],
    'status' => ['confirmed' => true, 'block_height' => 110, 'block_time' => time()]];
$GLOBALS['CHAIN_BTC_TXS'] = [$baseTx];
$callback = ['invoice_id' => 'INV-FIXTURE-BTC', 'callback_token' => $token,
    'txid_in' => $btcTx, 'value_coin' => '1000', 'confirmations' => 999, 'pending' => 0];
$noToken = $gw->handleBlockBeeCallback(array_diff_key($callback, ['callback_token' => true]));
$underpaid = $gw->handleBlockBeeCallback($callback);
chain_assert('Missing callback token and fake provider amounts cannot credit an underpaid BTC output',
    !$noToken['ok'] && !$underpaid['ok'] && $gw->getAndPollInvoice('INV-FIXTURE-BTC', false)['status'] === 'pending');
$GLOBALS['CHAIN_BTC_TXS'] = [array_replace_recursive($baseTx,
    ['vout' => [['scriptpubkey_address' => $btcAddress, 'value' => 10000000]],
     'status' => ['block_time' => time() - 7200]])];
$oldPayment = $gw->handleBlockBeeCallback($callback);
chain_assert('Old BTC output predating invoice creation is not a new payment', !$oldPayment['ok']);
$GLOBALS['CHAIN_BTC_TXS'] = [array_replace_recursive($baseTx,
    ['vout' => [['scriptpubkey_address' => $btcOther, 'value' => 10000000]]])];
$wrongRecipient = $gw->handleBlockBeeCallback($callback);
chain_assert('Correct BTC hash sent to the wrong deposit address does not pay this invoice', !$wrongRecipient['ok']);
$GLOBALS['CHAIN_BTC_TXS'] = [array_replace_recursive($baseTx,
    ['vout' => [['scriptpubkey_address' => $btcAddress, 'value' => 9990000]]])];
$nearBtc = $gw->handleBlockBeeCallback($callback);
chain_assert('A BTC transfer only 0.1% below the quote cannot confirm a full invoice',
    !$nearBtc['ok'] && $gw->getAndPollInvoice('INV-FIXTURE-BTC', false)['status'] === 'pending');
$GLOBALS['CHAIN_BTC_TXS'] = [array_replace_recursive($baseTx,
    ['vout' => [['scriptpubkey_address' => $btcAddress, 'value' => 10000000]]])];
$wrongTxid = $gw->handleBlockBeeCallback(array_merge($callback, ['txid_in' => str_repeat('b', 64)]));
$confirmedBtc = $gw->handleBlockBeeCallback($callback);
$replayedBtc = $gw->handleBlockBeeCallback($callback);
$balance = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$merchant}")->fetchColumn();
chain_assert('Authenticated BTC callback verifies the actual output/height and charges its fee exactly once',
    !$wrongTxid['ok'] && $confirmedBtc['ok'] && $replayedBtc['ok'] && abs($balance - 1.00) < 0.0001);

$tronAddress = 'TCMgrALZwWyW5FM3DkeqnxSoc2kDCSZiW3';
$tronTx = str_repeat('c', 64);
$tronToken = str_repeat('e', 64);
$addInvoice->execute([$merchant, 'TOPUP-FIXTURE-TRON', '10.00000000', '10.00', 'USD', 'USDT-TRC20', $tronAddress,
    Database::boolVal(true, $pdo), 'pending', hash('sha256', $tronToken), Database::boolVal(false, $pdo), bp_now()]);
$tronCallback = ['invoice_id' => 'TOPUP-FIXTURE-TRON', 'callback_token' => $tronToken, 'txid_in' => $tronTx];
$tronTransfer = ['transaction_id' => $tronTx, 'to' => $tronAddress, 'block_timestamp' => time() * 1000,
    'token_info' => ['address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'decimals' => 6],
    'value' => '10000000'];
$GLOBALS['CHAIN_TRON_TXS'] = [array_replace_recursive($tronTransfer,
    ['token_info' => ['address' => 'WRONG-CONTRACT']])];
$fakeUsdt = $gw->handleBlockBeeCallback($tronCallback);
$GLOBALS['CHAIN_TRON_TXS'] = [array_replace($tronTransfer, ['to' => 'TWRONGRECIPIENT'])];
$wrongTronRecipient = $gw->handleBlockBeeCallback($tronCallback);
$GLOBALS['CHAIN_TRON_TXS'] = [array_replace($tronTransfer, ['value' => '9990000'])];
$nearTron = $gw->handleBlockBeeCallback($tronCallback);
chain_assert('A TRC20 transfer only 0.1% below the quote cannot credit full USD prefund', !$nearTron['ok']);
$GLOBALS['CHAIN_TRON_TXS'] = [$tronTransfer];
$confirmedTron = $gw->handleBlockBeeCallback($tronCallback);
$balance = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$merchant}")->fetchColumn();
chain_assert('TRC20 requires verified USDT contract and recipient before crediting exactly $10',
    !$fakeUsdt['ok'] && !$wrongTronRecipient['ok'] && $confirmedTron['ok'] && abs($balance - 11.00) < 0.0001);
$claims = (int) $pdo->query('SELECT COUNT(*) FROM chain_tx_claims')->fetchColumn();
chain_assert('Each verified chain transaction is reserved as a unique ledger claim', $claims === 2);

echo sprintf("\nChain Fixture Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed) { exit(1); }
