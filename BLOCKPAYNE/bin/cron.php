<?php
declare(strict_types=1);

/**
 * Scheduled Background Task Runner (`* * * * * php artisan schedule:run` or `php bin/cron.php`):
 * 1. Polls pending/detected blockchain invoices via BlockchainNodeService
 * 2. Marks expired invoices
 * 3. Clears expired cPHulk IP blocks
 * 4. Flushes queued email notifications
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\GatewayController;
use App\Services\NotificationService;
use App\Services\Providers\MerchantOutbox;
use App\Services\Providers\ProviderPayments;
use App\Support\Database;

if (!bp_installed()) {
    echo "[BlockPayne] Skipping cron: application not installed yet.\n";
    exit(0);
}

$pdo = Database::connection();
Database::ensureSecuritySchema($pdo); // apply safe ledger/security upgrade before polling
$gw = new GatewayController();

// 1. Poll active pending/detected *direct* invoices. Provider invoices are settled
// only by their own adapter (see step 1b) — never by the on-chain address poller.
$stmt = $pdo->query("SELECT invoice_id FROM invoices
                     WHERE status IN ('pending', 'detected') AND rail = 'direct'
                     ORDER BY id ASC LIMIT 50");
$polled = 0;
foreach ($stmt->fetchAll() as $row) {
    $gw->getAndPollInvoice((string) $row['invoice_id'], true);
    $polled++;
}

// 1a. Process incomplete transactions (10-min recurring alerts) and expire pending transactions past 30-min window
$sweepStats = GatewayController::processIncompleteAndExpiredInvoices($pdo);

// 1b. Reconcile bounded provider work, then flush the signed merchant outbox.
$providerPolled = ProviderPayments::pollDue(15);
$outbox = MerchantOutbox::flush(20);

// 2. Clear expired IP blocks
$clr = $pdo->prepare("UPDATE ip_firewall SET rule_type = 'tracker', expires_at = NULL, updated_at = ? WHERE rule_type = 'block' AND expires_at IS NOT NULL AND expires_at < ?");
$clr->execute([bp_now(), bp_now()]);

// 3. Process queued email notifications (including incomplete transaction reminders)
$mailed = NotificationService::processQueue(50);

// 4. Run automated antimalware background inspection if due based on admin frequency setting
$amScan = \App\Services\AntimalwareService::runScheduledScanDue();
$amInfo = $amScan !== null ? sprintf(', antimalware scan #%d ran (%d files inspected, %d quarantined)', $amScan['scan_id'], $amScan['files_scanned'], $amScan['quarantined_files']) : '';

echo sprintf(
    "[BlockPayne %s] Polled %d direct invoice(s), %d provider attempt(s), %d expired, %d reminded, delivered %d merchant notification(s) (%d pending retry), dispatched %d email(s)%s.\n",
    bp_now(),
    $polled,
    $providerPolled,
    $sweepStats['expired'],
    $sweepStats['reminded'],
    $outbox['delivered'],
    $outbox['failed'],
    $mailed,
    $amInfo
);
