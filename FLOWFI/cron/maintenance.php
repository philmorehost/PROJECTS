<?php
declare(strict_types=1);

/**
 * Housekeeping — run daily (e.g. 03:10 UTC):
 *   10 3 * * * php /path/to/flowfi/cron/maintenance.php
 */
require_once dirname(__DIR__) . '/config/bootstrap.php';

try {
    $db = flowfi_db();
    $removed = [];

    // device_usage only needs the current rolling hour; keep 30 days for reporting.
    $removed['device_usage'] = $db->exec("DELETE FROM device_usage WHERE observed_at < (UTC_TIMESTAMP() - INTERVAL 30 DAY)");
    // Payment webhook payloads may contain buyer email: keep 180 days.
    $removed['payment_events'] = $db->exec("DELETE FROM payment_events WHERE created_at < (UTC_TIMESTAMP() - INTERVAL 180 DAY)");
    $removed['rate_limits'] = $db->exec("DELETE FROM rate_limits WHERE window_started_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)");
    $removed['login_attempts'] = $db->exec("DELETE FROM login_attempts WHERE attempted_at < (UTC_TIMESTAMP() - INTERVAL 30 DAY)");
    $removed['email_queue'] = $db->exec("DELETE FROM email_queue WHERE status = 'sent' AND sent_at < (UTC_TIMESTAMP() - INTERVAL 90 DAY)");
    $removed['admin_audit'] = $db->exec("DELETE FROM admin_audit WHERE created_at < (UTC_TIMESTAMP() - INTERVAL 365 DAY)");

    foreach ($removed as $table => $count) {
        echo $table . ': ' . (int)$count . " removed\n";
    }
    exit(0);
} catch (Throwable $exception) {
    error_log('FlowFi maintenance job failed: ' . $exception->getMessage());
    fwrite(STDERR, 'Maintenance job failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
