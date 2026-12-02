<?php
declare(strict_types=1);

/**
 * Provider schema upgrade on an existing installation.
 *
 * Simulates a pre-rail database, runs the normal upgrade path, and proves that
 * existing direct invoices (address, amount, status) are untouched while the
 * provider tables and rail columns appear.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Support\Database;

$pdo = new PDO('pgsql:memory://provider_upgrade', 'postgres', 'postgres', [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Database::setConnection($pdo);
Database::migrate($pdo);

// Simulate a pre-rail installation on security schema version 4.
foreach ([
    'DROP TABLE IF EXISTS merchant_outbox',
    'DROP TABLE IF EXISTS provider_payment_events',
    'DROP TABLE IF EXISTS provider_payment_attempts',
    'DROP TABLE IF EXISTS provider_accounts',
    'ALTER TABLE invoices DROP COLUMN IF EXISTS rail',
    'ALTER TABLE invoices DROP COLUMN IF EXISTS provider',
    'ALTER TABLE invoices DROP COLUMN IF EXISTS provider_account_id',
    'ALTER TABLE invoices DROP COLUMN IF EXISTS idempotency_key',
] as $sql) {
    $pdo->exec($sql);
}
$pdo->prepare("UPDATE settings SET key_value = '4' WHERE key_name = 'security_schema_version'")->execute();

$pdo->prepare('INSERT INTO users (name,email,password,role,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute(['Legacy Merchant', 'legacy@blockpayne.com', 'x', 'merchant', 'active', bp_now(), bp_now()]);
$uid = (int) $pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO invoices (user_id, invoice_id, title, crypto_amount, received_amount, fiat_amount, fiat_currency, currency, deposit_address, status, manual_review, created_at)
     VALUES (?, 'INV-LEGACY0001', 'Legacy invoice', '0.00100000', '0.00100000', '25.00', 'USD', 'BTC', 'bc1qlegacyaddress', 'confirmed', '0', ?)"
)->execute([$uid, bp_now()]);
$before = (int) $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn();

// The normal production upgrade path (ensureSecuritySchema runs on incoming requests), twice, to prove it is idempotent.
Database::ensureSecuritySchema($pdo);
Database::setConnection($pdo);
Database::ensureSecuritySchema($pdo);

$checks = [];
$checks['security schema version upgraded to 5'] = (string) $pdo->query("SELECT key_value FROM settings WHERE key_name = 'security_schema_version'")->fetchColumn() === '5';
$checks['existing invoice rows are preserved'] = (int) $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn() === $before;
$row = $pdo->query("SELECT rail, provider, deposit_address, status, fiat_amount FROM invoices WHERE invoice_id='INV-LEGACY0001'")->fetch();
$checks['a legacy invoice backfills as direct with no provider'] = $row['rail'] === 'direct' && $row['provider'] === null;
$checks['legacy address, amount and status are untouched'] =
    $row['deposit_address'] === 'bc1qlegacyaddress' && (string) $row['status'] === 'confirmed' && $row['fiat_amount'] === '25.00';
foreach (['provider_accounts', 'provider_payment_attempts', 'provider_payment_events', 'merchant_outbox'] as $table) {
    $checks["table {$table} exists after upgrade"] = (bool) $pdo->query("SELECT to_regclass('{$table}')")->fetchColumn();
}
$checks['rail columns are queryable after upgrade'] = $pdo->query('SELECT rail FROM invoices LIMIT 1')->fetch() !== false;
$checks['ProviderAccounts::forMerchant returns null without throwing'] = \App\Services\Providers\ProviderAccounts::forMerchant($uid) === null;
$checks['MerchantOutbox::health returns valid structure'] = \App\Services\Providers\MerchantOutbox::health() === ['queued' => 0, 'failed' => 0, 'delivered' => 0];

$failed = 0;
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . " [provider-upgrade] {$name}\n";
    if (!$ok) {
        $failed++;
    }
}
echo sprintf("\nProvider Upgrade Summary: %d passed, %d failed\n", count($checks) - $failed, $failed);
if ($failed > 0) {
    exit(1);
}
