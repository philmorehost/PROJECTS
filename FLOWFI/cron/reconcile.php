<?php
declare(strict_types=1);

/**
 * Payment reconciliation job — run every 5 minutes:
 *   *\/5 * * * * php /path/to/flowfi/cron/reconcile.php
 *
 * Re-verifies open orders with the configured gateway (covers missed or
 * best-effort webhooks) and expires orders whose local expiry has passed.
 */
require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Payments/PayhubClient.php';

try {
    $db = flowfi_db();

    $expired = flowfi_expire_stale_orders($db);
    if ($expired > 0) {
        echo "Expired {$expired} stale order(s).\n";
    }

    $orders = $db->query(
        "SELECT * FROM payment_orders
         WHERE status IN ('pending', 'verification_required')
           AND created_at < (UTC_TIMESTAMP() - INTERVAL 2 MINUTE)
           AND created_at > (UTC_TIMESTAMP() - INTERVAL 3 DAY)
         ORDER BY created_at ASC
         LIMIT 200"
    )->fetchAll();

    $paid = 0;
    $errors = 0;
    foreach ($orders as $order) {
        try {
            $result = flowfi_reconcile_order($db, $order, true);
            if ($result === 'paid') {
                $paid++;
                echo 'Paid: ' . $order['reference'] . "\n";
            }
        } catch (Throwable $exception) {
            $errors++;
            error_log('FlowFi reconcile failed for ' . $order['reference'] . ': ' . $exception->getMessage());
        }
    }

    // Opportunistic mail flush so receipts leave quickly after a payment is reconciled.
    try {
        flowfi_mail_flush($db, 25);
    } catch (Throwable $exception) {
        error_log('FlowFi mail flush failed: ' . $exception->getMessage());
    }

    echo 'Checked ' . count($orders) . " open order(s); {$paid} paid, {$errors} error(s).\n";
    exit($errors > 0 ? 1 : 0);
} catch (Throwable $exception) {
    error_log('FlowFi reconcile job failed: ' . $exception->getMessage());
    fwrite(STDERR, 'Reconcile job failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
