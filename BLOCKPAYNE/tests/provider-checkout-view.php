<?php
declare(strict_types=1);

/**
 * Provider-rail buyer checkout view.
 *
 * Renders the real `resources/views/checkout.php` against a fabricated provider
 * invoice (no provider call, no funds) to prove the buyer never sees a
 * direct-wallet address, a chain button or a non-custodial claim on this rail.
 */

require dirname(__DIR__) . '/app/bootstrap.php';
use App\Support\Database;
use App\Support\Settings;
use App\Services\Providers\ProviderPayments;

$pdo = new PDO('pgsql:memory://view_probe', 'postgres', 'postgres', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
Database::setConnection($pdo);
Database::migrate($pdo);
Settings::flush();

$uid = 1;
$pdo->prepare('INSERT INTO users (name,email,password,role,status,api_key,webhook_secret,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute(['View Merchant','view@blockpayne.com','x','merchant','active','bp_live_view','whsec_view',bp_now(),bp_now()]);
$ref = 'NP-VIEWPROBE01';
$pdo->prepare("INSERT INTO invoices (user_id, invoice_id, title, crypto_amount, fiat_amount, fiat_currency, currency, deposit_address, status, rail, provider, manual_review, created_at)
               VALUES (?, ?, 'Provider fixture invoice', '0.00015432', '10.00', 'USD', 'BTC', 'bc1qproviderfixture', 'pending', 'nowpayments', 'nowpayments', '0', ?)")
    ->execute([$uid, $ref, bp_now()]);
$iid = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO provider_accounts (user_id, provider, ownership, status, allowed_assets, health, created_at, updated_at)
               VALUES (?, 'nowpayments', 'merchant_owned', 'active', 'BTC', 'healthy', ?, ?)")
    ->execute([$uid, bp_now(), bp_now()]);
$aid = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO provider_payment_attempts (invoice_id, account_id, provider, state, provider_payment_id, pay_address, payin_extra_id, pay_amount, pay_currency, network, price_amount, price_currency, provider_status, created_at, updated_at)
               VALUES (?, $aid, 'nowpayments', 'created', '5099999999', 'bc1qproviderfixture', 'MEMO-7788', '0.00015432', 'btc', 'Bitcoin', '10.00', 'USD', 'waiting', ?, ?)")
    ->execute([$iid, bp_now(), bp_now()]);

$invoice = ProviderPayments::formatForView($ref);
ob_start();
require dirname(__DIR__) . '/resources/views/checkout.php';
$html = (string) ob_get_clean();
$failures = 0;
$checks = [
  'processed badge'      => str_contains($html, 'Processed by NOWPayments'),
  'no direct label'      => !str_contains($html, 'Direct Wallet Pay'),
  'third-party notice'   => str_contains($html, 'processed by NOWPayments'),
  'memo rendered'        => str_contains($html, 'MEMO-7788'),
  'no chain button'      => !str_contains($html, 'Check Blockchain Now'),
  'refresh offered'      => str_contains($html, 'Refresh payment status'),
  'address shown'        => str_contains($html, 'bc1qproviderfixture'),
  'no php error'         => !preg_match('/Fatal error|Warning:|Notice:|Undefined/', $html),
];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . " [view] {$name}\n";
    if (!$ok) { $failures++; }
}
echo sprintf("\nCheckout View Summary: %d passed, %d failed\n", count($checks) - $failures, $failures);
if ($failures > 0) { exit(1); }
