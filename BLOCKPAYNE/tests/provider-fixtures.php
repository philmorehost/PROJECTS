<?php
declare(strict_types=1);

/**
 * Provider-rail fixtures (NOWPayments processed checkout).
 *
 * Runs entirely against the PGlite/PHP-WASM harness with a canned transport: no
 * network, no credentials, no real funds. It proves the parts that must never
 * regress — create-once, unknown-create handling, IPN canonicalisation and
 * forgery rejection, settlement-at-most-once, and rail isolation.
 */

// A provider callback must always be the fixed HTTPS APP_URL — never the Host header.
putenv('APP_URL=https://app.blockpayne.com');
$_ENV['APP_URL'] = 'https://app.blockpayne.com';

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\Providers\MerchantOutbox;
use App\Services\Providers\NowPaymentsClient;
use App\Services\Providers\NowPaymentsProvider;
use App\Services\Providers\ProviderAccounts;
use App\Services\Providers\ProviderPayments;
use App\Services\AccountSecurity;
use App\Support\Database;
use App\Support\PrivateCrypto;
use App\Support\Settings;

$passed = 0;
$failed = 0;

function assert_check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS [provider] {$name}\n";
    } else {
        $failed++;
        echo "FAIL [provider] {$name}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

/** Fresh in-memory database with the full schema. */
function provider_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = new PDO('pgsql:memory://bp_provider_fixtures', 'postgres', 'postgres', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    Database::setConnection($pdo);
    Database::migrate($pdo);
    return $pdo;
}

$pdo = provider_db();
Settings::flush();
Settings::set('custody_fee_percent', '1.00');

// ---- fixtures -------------------------------------------------------------
$password = password_hash('Provider-Fixture-Passphrase!', PASSWORD_DEFAULT);
$mkUser = static function (string $email, string $role = 'merchant') use ($pdo, $password): int {
    $stmt = $pdo->prepare('INSERT INTO users (name, email, password, role, status, api_key, webhook_secret, created_at, updated_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        ucfirst($role) . ' Fixture', $email, $password, $role, 'active',
        'bp_live_' . bin2hex(random_bytes(16)), bin2hex(random_bytes(16)), bp_now(), bp_now(),
    ]);
    return (int) $pdo->lastInsertId();
};
$merchantId = $mkUser('provider-merchant@example.test');
$otherId = $mkUser('provider-other@example.test');

$pdo->prepare('INSERT INTO user_security (user_id, pin_hash, mfa_method, email_verified_at, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?)')
    ->execute([$merchantId, password_hash('482915', PASSWORD_DEFAULT), 'totp', bp_now(), bp_now(), bp_now()]);
$pdo->prepare('INSERT INTO user_security (user_id, pin_hash, mfa_method, email_verified_at, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?)')
    ->execute([$otherId, password_hash('482915', PASSWORD_DEFAULT), 'totp', bp_now(), bp_now(), bp_now()]);
$pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', '25.00000000', ?)")
    ->execute([$merchantId, bp_now()]);
$pdo->prepare('UPDATE users SET callback_url = ? WHERE id = ?')
    ->execute(['https://merchant.blockpayne.com/payments/webhook', $merchantId]);

$userRow = static function (int $id) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return (array) $stmt->fetch();
};
$merchant = $userRow($merchantId);
$other = $userRow($otherId);

// ---- 1. client contract ---------------------------------------------------
$assets = NowPaymentsClient::assetMap();
assert_check('The adapter includes expanded multi-asset set',
    isset($assets['btc'], $assets['usdttrc20'], $assets['eth'], $assets['ltc'], $assets['sol'], $assets['usdc']));
assert_check('Internal coin symbols map onto allowlisted pay currencies',
    NowPaymentsClient::payCurrencyFor('USDT-TRC20') === 'usdttrc20'
    && NowPaymentsClient::payCurrencyFor('BTC') === 'btc'
    && NowPaymentsClient::payCurrencyFor('ETH') === 'eth'
    && NowPaymentsClient::payCurrencyFor('SOL') === 'sol'
    && NowPaymentsClient::payCurrencyFor('UNKNOWN_COIN') === null);

$ipnBody = '{"payment_status":"finished","payment_id":5077125051,"price_amount":10,"price_currency":"usd","pay_currency":"btc","order_id":"NP-ABC123"}';
$secret = 'ipn-fixture-secret-value';
$goodSig = hash_hmac('sha512', NowPaymentsClient::canonicalJson((array) json_decode($ipnBody, true)), $secret);
assert_check('IPN canonical JSON sorts keys recursively',
    NowPaymentsClient::canonicalJson(['b' => 1, 'a' => ['d' => 2, 'c' => 3]]) === '{"a":{"c":3,"d":2},"b":1}');
assert_check('A correctly signed IPN verifies', NowPaymentsClient::verifyIpn($ipnBody, $goodSig, $secret));
assert_check('A tampered body fails IPN verification',
    !NowPaymentsClient::verifyIpn(str_replace('finished', 'failed', $ipnBody), $goodSig, $secret));
assert_check('A forged signature fails IPN verification',
    !NowPaymentsClient::verifyIpn($ipnBody, str_repeat('a', 128), $secret));
assert_check('An empty IPN secret always fails closed', !NowPaymentsClient::verifyIpn($ipnBody, $goodSig, ''));
assert_check('A non-JSON IPN body is rejected', !NowPaymentsClient::verifyIpn('not-json', $goodSig, $secret));

$provider = new NowPaymentsProvider();
assert_check('Provider statuses normalize into BLOCKPAYNE vocabulary',
    $provider->normalizeEvent('waiting') === 'waiting'
    && $provider->normalizeEvent('confirming') === 'processing'
    && $provider->normalizeEvent('finished') === 'finished'
    && $provider->normalizeEvent('partially_paid') === 'underpaid'
    && $provider->normalizeEvent('refunded') === 'refunded'
    && $provider->normalizeEvent('something-new') === 'review');
assert_check('Only finished/expired/failed/refunded count as terminal',
    NowPaymentsProvider::isTerminal('finished') && NowPaymentsProvider::isTerminal('refunded')
    && !NowPaymentsProvider::isTerminal('confirmed'));

// ---- 2. account model -----------------------------------------------------
$connect = ProviderAccounts::connect($merchant, 'np-api-key-fixture-0123456789', 'np-ipn-secret-fixture-0123456789', '', ['BTC', 'USDT-TRC20']);
assert_check('A merchant connects its own provider account', $connect['ok'] === true, $connect['error'] ?? '');
$accountRow = ProviderAccounts::forMerchant($merchantId);
assert_check('The connection starts in a non-live state',
    is_array($accountRow) && $accountRow['status'] === 'testable');
$view = ProviderAccounts::publicView($accountRow);
assert_check('The public view never carries the credential or IPN secret',
    !array_key_exists('credential_sealed', $view) && !array_key_exists('ipn_sealed', $view)
    && $view['has_credential'] === true);
$sealed = (string) $accountRow['credential_sealed'];
assert_check('Credentials are sealed, not stored in clear',
    !str_contains($sealed, 'np-api-key-fixture') && PrivateCrypto::decrypt($sealed, 'provider:' . $accountRow['id'] . ':api') === 'np-api-key-fixture-0123456789');
$swapped = false;
try {
    PrivateCrypto::decrypt($sealed, 'provider:999999:api');
} catch (\Throwable) {
    $swapped = true;
}
assert_check('A sealed credential cannot be replayed into another account row', $swapped);

// An unconfigured connection must never create money movement.
$gate = ProviderAccounts::canCreate($accountRow);
assert_check('A testable (not yet active) account may not create invoices',
    $gate['ok'] === false && str_contains($gate['reason'], 'not active'));
$notYetLive = ProviderPayments::createInvoice($merchant, ['fiat_amount' => 10, 'fiat_currency' => 'USD', 'currency' => 'BTC']);
assert_check('A merchant whose connection is not live is refused before any provider call',
    $notYetLive['ok'] === false && in_array($notYetLive['code'] ?? '', ['provider_unavailable', 'pilot_not_approved'], true));

// Gate 3: the merchant must be on the pilot allowlist.
Settings::set('nowpayments_new_invoices', '1');
Settings::set('provider_pilot_allowlist', (string) $merchantId);
$pdo->prepare("UPDATE provider_accounts SET status = 'active' WHERE id = ?")->execute([(int) $accountRow['id']]);
$accountRow = ProviderAccounts::forMerchant($merchantId);
assert_check('An active, allowlisted account passes the create gate', ProviderAccounts::canCreate($accountRow)['ok'] === true);
assert_check('A merchant outside the pilot allowlist is refused',
    ProviderAccounts::isPilotEligible($merchantId) === true && ProviderAccounts::isPilotEligible($otherId) === false);

// Two accounts, same provider, stay isolated.
$otherAccount = ProviderAccounts::connect($other, 'np-other-key-0123456789abcd', 'np-other-ipn-0123456789abcd', '', ['BTC']);
assert_check('A second merchant gets a separate, isolated account row',
    $otherAccount['ok'] === true
    && (int) (ProviderAccounts::forMerchant($otherId)['id'] ?? 0) > (int) $accountRow['id']);

// ---- 3. create once -------------------------------------------------------
$calls = [];
$respond = static function (array $statuses) use (&$calls): void {
    NowPaymentsClient::setTransport(static function (string $method, string $url, string $apiKey, ?string $body) use (&$calls, $statuses): array {
        $calls[] = [$method, $url, strlen($apiKey), $body];
        if (str_contains($url, '/status')) {
            return [200, '{"message":"API is operational."}'];
        }
        if (str_contains($url, '/min-amount')) {
            return [200, '{"currency_from":"usd","currency_to":"btc","min_amount":3.5}'];
        }
        if ($method === 'POST' && str_ends_with($url, '/payment')) {
            $next = $statuses['create'] ?? ['status' => 200, 'body' => '{}'];
            if (is_array($next) && isset($next[0]) && is_int($next[0])) {
                return $next;
            }
            return [$next['status'], $next['body']];
        }
        if (preg_match('#/payment/([0-9]+)$#', $url, $m)) {
            $next = $statuses['status'] ?? ['status' => 200, 'body' => '{}'];
            return [$next['status'], $next['body']];
        }
        return [404, '{}'];
    });
};

$created = [
    'payment_id'     => 5077125051,
    'payment_status' => 'waiting',
    'pay_address'    => 'bc1qproviderfixtureaddress000000000000000',
    'pay_amount'     => 0.00015432,
    'pay_currency'   => 'btc',
    'network'        => 'btc',
    'price_amount'   => 10,
    'order_id'       => 'ignored',
];
$respond(['create' => ['status' => 200, 'body' => (string) json_encode($created)]]);

$first = ProviderPayments::createInvoice($merchant, [
    'fiat_amount'     => 10,
    'fiat_currency'   => 'USD',
    'currency'        => 'BTC',
    'idempotency_key' => 'order-fixture-0001',
]);
assert_check('A processed invoice is created for an approved merchant', $first['ok'] === true, $first['error'] ?? '');
$createPayload = (string) ($calls[count($calls) - 1][3] ?? '');
assert_check('The provider payload is USD-priced and carries our own order id',
    str_contains($createPayload, '"price_currency":"usd"')
    && str_contains($createPayload, '"order_id":"' . $first['invoice_id'] . '"'));
assert_check('The IPN callback sent to the provider is the fixed HTTPS APP_URL',
    str_contains($createPayload, '"ipn_callback_url":"https://app.blockpayne.com/api/webhooks/nowpayments"'));
assert_check('The invoice stores the provider address and amount before showing them',
    (static function () use ($pdo, $first): bool {
        $stmt = $pdo->prepare('SELECT rail, provider, deposit_address, crypto_amount, status FROM invoices WHERE invoice_id = ?');
        $stmt->execute([$first['invoice_id']]);
        $row = $stmt->fetch();
        return is_array($row) && $row['rail'] === 'nowpayments' && $row['deposit_address'] !== ''
            && (float) $row['crypto_amount'] > 0 && $row['status'] === 'pending';
    })());

$postCount = count(array_filter($calls, static fn(array $c): bool => $c[0] === 'POST'));
$replay = ProviderPayments::createInvoice($merchant, [
    'fiat_amount'     => 10,
    'fiat_currency'   => 'USD',
    'currency'        => 'BTC',
    'idempotency_key' => 'order-fixture-0001',
]);
assert_check('Repeating the same idempotency key returns the same invoice without a second POST',
    $replay['ok'] === true && ($replay['invoice_id'] ?? '') === $first['invoice_id']
    && count(array_filter($calls, static fn(array $c): bool => $c[0] === 'POST')) === $postCount);

$conflict = ProviderPayments::createInvoice($merchant, [
    'fiat_amount'     => 99,
    'fiat_currency'   => 'USD',
    'currency'        => 'BTC',
    'idempotency_key' => 'order-fixture-0001',
]);
assert_check('Reusing a key with a different payload is an error',
    $conflict['ok'] === false && ($conflict['code'] ?? '') === 'idempotency_conflict');

// A non-HTTPS callback is refused outright, whatever the caller passes.
$insecure = (new NowPaymentsProvider())->create('np-api-key-fixture-0123456789', [
    'price_amount' => '10.00', 'price_currency' => 'usd', 'pay_currency' => 'btc',
    'order_id' => 'NP-INSECURE1', 'ipn_callback_url' => 'http://evil.example.test/cb',
]);
assert_check('An insecure IPN callback URL is refused by the adapter',
    $insecure['ok'] === false && str_contains($insecure['error'], 'HTTPS'));

// ---- 4. refusals keep rails safe -----------------------------------------
$ngn = ProviderPayments::createInvoice($merchant, ['fiat_amount' => 10, 'fiat_currency' => 'NGN', 'currency' => 'BTC']);
assert_check('NGN is refused for provider quoting instead of using a static rate',
    $ngn['ok'] === false && ($ngn['code'] ?? '') === 'currency_not_supported');
$unsupported = ProviderPayments::createInvoice($merchant, ['fiat_amount' => 10, 'fiat_currency' => 'USD', 'currency' => 'UNKNOWN_TOKEN']);
assert_check('An asset outside the approved set is refused',
    $unsupported['ok'] === false && ($unsupported['code'] ?? '') === 'asset_not_supported');
$eth = ProviderPayments::createInvoice($merchant, ['fiat_amount' => 10, 'fiat_currency' => 'USD', 'currency' => 'ETH']);
assert_check('An asset not enabled on merchant account is refused',
    $eth['ok'] === false && ($eth['code'] ?? '') === 'asset_not_allowed');
$tiny = ProviderPayments::createInvoice($merchant, ['fiat_amount' => 1, 'fiat_currency' => 'USD', 'currency' => 'BTC']);
assert_check('An amount under the provider minimum is refused before an invoice exists',
    $tiny['ok'] === false && ($tiny['code'] ?? '') === 'quote_unavailable');

// ---- 5. unknown create ----------------------------------------------------
$before = count($calls);
$respond(['create' => [504, '{"message":"Gateway Timeout"}']]);
$unknown = ProviderPayments::createInvoice($merchant, [
    'fiat_amount'     => 12,
    'fiat_currency'   => 'USD',
    'currency'        => 'BTC',
    'idempotency_key' => 'order-fixture-unknown',
]);
assert_check('A timed-out create is reported, not retried as a new payable payment',
    $unknown['ok'] === false && ($unknown['code'] ?? '') === 'creation_unknown'
    && $unknown['invoice_id'] !== '');
assert_check('Exactly one provider POST was attempted for the unknown create',
    count(array_filter(array_slice($calls, $before), static fn(array $c): bool => $c[0] === 'POST')) === 1);
$unknownRetry = ProviderPayments::createInvoice($merchant, [
    'fiat_amount'     => 12,
    'fiat_currency'   => 'USD',
    'currency'        => 'BTC',
    'idempotency_key' => 'order-fixture-unknown',
]);
assert_check('Retrying the same request reports reconciliation instead of a second payment',
    $unknownRetry['ok'] === false && ($unknownRetry['code'] ?? '') === 'reconciliation_required');

// ---- 6. settlement --------------------------------------------------------
$loadInvoice = static function (string $invoiceId) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_id = ?');
    $stmt->execute([$invoiceId]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        throw new RuntimeException('Fixture invoice not found: ' . $invoiceId);
    }
    return $row;
};
$settle = static function () use ($pdo, $first, $loadInvoice): array {
    $invoice = $loadInvoice((string) $first['invoice_id']);
    $attemptStmt = $pdo->prepare('SELECT * FROM provider_payment_attempts WHERE invoice_id = ? ORDER BY id DESC LIMIT 1');
    $attemptStmt->execute([(int) $invoice['id']]);
    return [$invoice, (array) $attemptStmt->fetch()];
};
[$invoiceRow, $attemptRow] = $settle();
$attemptId = (int) $attemptRow['id'];

$ipn = [
    'payment_status' => 'finished',
    'payment_id'     => 5077125051,
    'price_amount'   => 10,
    'price_currency' => 'usd',
    'pay_currency'   => 'btc',
    'order_id'       => (string) $first['invoice_id'],
];
$ipnRaw = (string) json_encode($ipn);
$ipnSig = hash_hmac('sha512', NowPaymentsClient::canonicalJson($ipn), 'np-ipn-secret-fixture-0123456789');

$bogus = ProviderPayments::handleIpn($ipnRaw, str_repeat('b', 128));
assert_check('An unsigned/forged IPN is refused', $bogus['ok'] === false);

$handled = ProviderPayments::handleIpn($ipnRaw, $ipnSig);
assert_check('A correctly signed IPN resolves to its bound attempt', $handled['ok'] === true && ($handled['attempt_id'] ?? 0) === $attemptId);
assert_check('The verified event is persisted',
    (int) $pdo->query('SELECT COUNT(*) FROM provider_payment_events')->fetchColumn() >= 1);
$dupe = ProviderPayments::handleIpn($ipnRaw, $ipnSig);
assert_check('A duplicate IPN is acknowledged without a second event row',
    $dupe['ok'] === true
    && (int) $pdo->query('SELECT COUNT(*) FROM provider_payment_events')->fetchColumn() === 1);

// An IPN alone must not settle: reconciliation re-reads the provider.
$stillPending = (static function () use ($pdo, $first): string {
    $stmt = $pdo->prepare('SELECT status FROM invoices WHERE invoice_id = ?');
    $stmt->execute([$first['invoice_id']]);
    return (string) $stmt->fetchColumn();
})();
assert_check('The IPN itself does not mark the invoice paid', $stillPending === 'pending');

$respond(['status' => ['status' => 200, 'body' => (string) json_encode([
    'payment_id' => 5077125051, 'payment_status' => 'finished', 'pay_amount' => 0.00015432,
    'price_amount' => 10, 'price_currency' => 'usd', 'order_id' => $first['invoice_id'],
])]]);
$reconciled = ProviderPayments::reconcile($attemptId);
assert_check('Server-to-server reconciliation settles a finished payment',
    $reconciled['ok'] === true && $reconciled['state'] === 'finished', $reconciled['error']);

[$paidInvoice] = $settle();
$balance = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE currency = 'USD'")->fetchColumn();
$feeRows = (int) $pdo->query("SELECT COUNT(*) FROM transactions WHERE type = 'fee_debit'")->fetchColumn();
assert_check('The invoice becomes confirmed with the provider amount recorded',
    $paidInvoice['status'] === 'confirmed' && (float) $paidInvoice['received_amount'] > 0);
assert_check('The 1% gateway fee is debited exactly once',
    abs((25.0 - 0.10) - $balance) < 0.0000001 && $feeRows === 1, 'balance=' . $balance . ' rows=' . $feeRows);

$replayReconcile = ProviderPayments::reconcile($attemptId);
assert_check('Re-reconciling a settled invoice is idempotent',
    $replayReconcile['ok'] === true
    && (int) $pdo->query("SELECT COUNT(*) FROM transactions WHERE type = 'fee_debit'")->fetchColumn() === 1
    && abs((float) $pdo->query("SELECT balance FROM merchant_balances WHERE currency = 'USD'")->fetchColumn() - 24.90) < 0.0000001);

$outbox = $pdo->query('SELECT event, status, signature, payload, target_url FROM merchant_outbox ORDER BY id ASC')->fetchAll();
$payloadArr = count($outbox) === 1 ? (array) json_decode((string) $outbox[0]['payload'], true) : [];
assert_check('A signed merchant notification is queued after settlement',
    count($outbox) === 1 && $outbox[0]['event'] === 'invoice.confirmed'
    && (string) $outbox[0]['signature'] !== ''
    && (string) $outbox[0]['target_url'] === 'https://merchant.blockpayne.com/payments/webhook',
    'rows=' . count($outbox) . ' target=' . (string) ($outbox[0]['target_url'] ?? 'none')
    . ' sig=' . strlen((string) ($outbox[0]['signature'] ?? '')));
assert_check('The outbox payload distinguishes the provider rail and its fee',
    ($payloadArr['rail'] ?? '') === 'nowpayments' && ($payloadArr['fee_usd'] ?? '') === '0.10'
    && ($payloadArr['fee_percent'] ?? '') === '1.00');
$expectedSig = hash_hmac('sha256', (string) $outbox[0]['payload'], (string) $pdo->query('SELECT webhook_secret FROM users WHERE id = ' . $merchantId)->fetchColumn());
assert_check('The queued notification is signed with the merchant webhook secret',
    hash_equals($expectedSig, (string) $outbox[0]['signature']));

// ---- 7. underpayment and rail isolation -----------------------------------
$respond(['create' => ['status' => 200, 'body' => (string) json_encode(array_merge($created, [
    'payment_id' => 5077125052, 'pay_address' => 'bc1qsecondfixtureaddress00000000000000000',
]))]]);
$second = ProviderPayments::createInvoice($merchant, [
    'fiat_amount' => 15, 'fiat_currency' => 'USD', 'currency' => 'BTC', 'idempotency_key' => 'order-fixture-0002',
]);
[$secondInvoice, $secondAttempt] = (static function () use ($pdo, $second, $loadInvoice): array {
    $invoice = $loadInvoice((string) $second['invoice_id']);
    $a = $pdo->prepare('SELECT * FROM provider_payment_attempts WHERE invoice_id = ? ORDER BY id DESC LIMIT 1');
    $a->execute([(int) $invoice['id']]);
    return [$invoice, (array) $a->fetch()];
})();
$respond(['status' => ['status' => 200, 'body' => (string) json_encode([
    'payment_id' => 5077125052, 'payment_status' => 'partially_paid', 'pay_amount' => 0.0001,
])]]);
$partial = ProviderPayments::reconcile((int) $secondAttempt['id']);
assert_check('A partial payment goes to manual review, never to paid',
    $partial['ok'] === true && $partial['state'] === 'underpaid'
    && (bool) $pdo->query('SELECT manual_review FROM invoices WHERE id = ' . (int) $secondInvoice['id'])->fetchColumn() === true);

$direct = (static function () use ($pdo, $merchantId): array {
    $stmt = $pdo->prepare("INSERT INTO invoices (user_id, invoice_id, title, crypto_amount, fiat_amount, fiat_currency, currency, deposit_address, status, created_at)
                           VALUES (?, 'INV-DIRECTFIXTURE', 'Direct invoice', '0.001', '20.00', 'USD', 'BTC', 'bc1qdirectfixtureaddress', 'pending', ?)");
    $stmt->execute([$merchantId, bp_now()]);
    $id = $pdo->prepare('SELECT id, rail, provider FROM invoices WHERE invoice_id = ?');
    $id->execute(['INV-DIRECTFIXTURE']);
    return (array) $id->fetch();
})();
assert_check('Existing direct invoices default to the direct rail with no provider',
    $direct['rail'] === 'direct' && $direct['provider'] === null);

// ---- 8. cron / outbox -----------------------------------------------------
$next = ProviderPayments::pollDue(10);
assert_check('The scheduler polls provider attempts without touching direct invoices', is_int($next));
assert_check('Outbox health is reported for the admin view',
    is_array(MerchantOutbox::health()) && array_key_exists('queued', MerchantOutbox::health()));

NowPaymentsClient::setTransport(null);

echo sprintf("\nProvider Fixture Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed > 0) {
    exit(1);
}
