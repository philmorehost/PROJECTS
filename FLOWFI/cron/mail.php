<?php
declare(strict_types=1);

/**
 * Mail queue worker — run every minute (or every 5 minutes):
 *   * * * * * php /path/to/flowfi/cron/mail.php
 */
require_once dirname(__DIR__) . '/config/bootstrap.php';

try {
    $db = flowfi_db();
    [$sent, $failed] = flowfi_mail_flush($db, 50);
    echo "Mail flush: {$sent} sent, {$failed} failed.\n";
    exit($failed > 0 ? 1 : 0);
} catch (Throwable $exception) {
    error_log('FlowFi mail worker failed: ' . $exception->getMessage());
    fwrite(STDERR, 'Mail worker failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
