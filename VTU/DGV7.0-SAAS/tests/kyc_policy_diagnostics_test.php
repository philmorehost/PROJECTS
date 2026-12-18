<?php

require_once __DIR__ . '/../func/bc-kyc-enforcement.php';

$failures = 0;
$checks = 0;
function assert_diagnostic($label, $actual, $expected) {
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL  $label\n";
    } else {
        echo "ok    $label\n";
    }
}

$log_file = tempnam(sys_get_temp_dir(), 'dgv-kyc-test-');
if ($log_file === false) {
    fwrite(STDERR, "Unable to create temporary diagnostic log.\n");
    exit(1);
}
ini_set('error_log', $log_file);
$connection_server = null;
try {
    bc_kyc_enforcement_current(17);
    assert_diagnostic('missing database connection throws', false, true);
} catch (RuntimeException $e) {
    assert_diagnostic('database failure keeps generic public exception', $e->getMessage(), 'KYC policy is unavailable.');
}
$logged = file_get_contents($log_file);
assert_diagnostic('database failure logs diagnostic category', strpos($logged, 'reason=database_connection_unavailable') !== false, true);
assert_diagnostic('database failure logs vendor id', strpos($logged, 'vendor_id=17') !== false, true);
assert_diagnostic('database failure does not expose a SQL query', strpos($logged, 'SELECT ') === false, true);
unlink($log_file);

echo "\n$checks checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
