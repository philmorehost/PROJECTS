<?php

require_once __DIR__ . '/../func/bc-error-alert.php';

$checks = 0;
$failures = 0;

function alert_assert($label, $actual, $expected)
{
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL  $label\n";
    } else {
        echo "ok    $label\n";
    }
}

$old_email = getenv('DGV_ERROR_ALERT_EMAIL');
putenv('DGV_ERROR_ALERT_EMAIL=admin@example.test');
$old_server = $_SERVER;
$_SERVER['HTTP_HOST'] = 'demo.example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/web/Data.php?token=private-value';

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dgv_error_alert_test_' . bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root . DIRECTORY_SEPARATOR . 'logs', 0700);
$deliveries = array();
$transport = function ($to, $subject, $body, $role) use (&$deliveries) {
    $deliveries[] = array($to, $subject, $body, $role);
    return true;
};

$first_sent = bc_error_alert_send(
    'exception',
    'Database password=private-value token="another-private-value"',
    $root . '/web/Data.php',
    42,
    $root,
    'super_admin',
    $transport
);
alert_assert('alert is delivered to the configured super-admin address', $first_sent, true);
alert_assert('alert identifies the SaaS super-admin channel', $deliveries[0][3], 'super_admin');
alert_assert('alert includes the failing page but omits its query string', strpos($deliveries[0][2], 'GET /web/Data.php') !== false && strpos($deliveries[0][2], 'private-value') === false, true);
alert_assert('alert redacts credential-like values', strpos($deliveries[0][2], '[redacted]') !== false, true);

$duplicate_sent = bc_error_alert_send(
    'exception',
    'Database password=private-value token="another-private-value"',
    $root . '/web/Data.php',
    42,
    $root,
    'super_admin',
    $transport
);
alert_assert('repeated incidents are suppressed during the cooldown', $duplicate_sent, false);
alert_assert('duplicate incidents do not send a second email', count($deliveries), 1);

$allowed_unique_alerts = 0;
for ($i = 1; $i <= 5; $i++) {
    if (bc_error_alert_send('fatal', 'Distinct failure ' . $i, $root . '/web/page.php', 100 + $i, $root, 'super_admin', $transport)) {
        $allowed_unique_alerts++;
    }
}
alert_assert('a site sends no more than five error alerts per hour', $allowed_unique_alerts, 4);
alert_assert('the SaaS email throttle includes the first alert in its hourly cap', count($deliveries), 5);

$second_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dgv_error_alert_role_test_' . bin2hex(random_bytes(6));
mkdir($second_root, 0700);
mkdir($second_root . DIRECTORY_SEPARATOR . 'logs', 0700);
$standalone_sent = bc_error_alert_send('fatal', 'Standalone error', $second_root . '/web/Login.php', 12, $second_root, 'vendor_admin', $transport);
alert_assert('standalone errors use the vendor-admin channel', $standalone_sent, true);
alert_assert('standalone alert role is passed to the mail transport', $deliveries[count($deliveries) - 1][3], 'vendor_admin');

$saas_compat = file_get_contents(__DIR__ . '/../func/bc-php-compat.php');
$standalone_compat = file_get_contents(__DIR__ . '/../../DGV7.0-NON-SAAS/func/bc-php-compat.php');
alert_assert('SaaS exceptions alert the super-admin', strpos($saas_compat, "'super_admin'") !== false, true);
alert_assert('standalone exceptions alert its site admin', strpos($standalone_compat, "'vendor_admin'") !== false, true);
alert_assert('the generic error page only claims notification after successful delivery', strpos($saas_compat, "(\$alert_sent ? 'Our team has been notified.'") !== false, true);

putenv('DGV_ERROR_ALERT_EMAIL');
$no_recipient_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dgv_error_alert_no_recipient_' . bin2hex(random_bytes(6));
mkdir($no_recipient_root, 0700);
mkdir($no_recipient_root . DIRECTORY_SEPARATOR . 'logs', 0700);
$no_recipient_sent = bc_error_alert_send('exception', 'No recipient', $no_recipient_root . '/page.php', 1, $no_recipient_root, 'super_admin', $transport);
alert_assert('alerts are not sent without a valid admin address', $no_recipient_sent, false);

$_SERVER = $old_server;
if ($old_email === false) {
    putenv('DGV_ERROR_ALERT_EMAIL');
} else {
    putenv('DGV_ERROR_ALERT_EMAIL=' . $old_email);
}
foreach (array($root, $second_root, $no_recipient_root) as $test_root) {
    $throttle = $test_root . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . '.error-alert-throttle';
    if (is_file($throttle)) unlink($throttle);
    rmdir($test_root . DIRECTORY_SEPARATOR . 'logs');
    rmdir($test_root);
}

echo "\n$checks checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
