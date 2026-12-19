<?php

if (!extension_loaded('mysqli')) {
class mysqli
{
    public $errno = 0;
    public $error = '';
}

class mysqli_stmt
{
    public $error = '';
    public $errno = 0;
    public $tenant = '0';
    public $platform = '0';
    public $tenant_result;
    public $platform_result;
}

class mysqli_result
{
    public $rows;
    public function __construct($rows) { $this->rows = $rows; }
}

$GLOBALS['kyc_schema_state'] = array(
    'column_exists' => false,
    'deny_alter' => false,
    'alter_count' => 0,
    'prepare_count' => 0,
);

function mysqli_query($db, $sql)
{
    if (strpos($sql, "SHOW COLUMNS FROM sas_vendors LIKE 'force_kyc'") === 0) {
        return new mysqli_result($GLOBALS['kyc_schema_state']['column_exists'] ? array(array('Field' => 'force_kyc')) : array());
    }
    if (strpos($sql, 'ALTER TABLE sas_vendors ADD COLUMN force_kyc') === 0) {
        $GLOBALS['kyc_schema_state']['alter_count']++;
        if ($GLOBALS['kyc_schema_state']['deny_alter']) {
            $db->errno = 1142;
            $db->error = 'ALTER command denied to user';
            return false;
        }
        $GLOBALS['kyc_schema_state']['column_exists'] = true;
        $db->errno = 0;
        $db->error = '';
        return true;
    }
    return false;
}

function mysqli_num_rows($result) { return count($result->rows); }
function mysqli_errno($db) { return $db->errno; }
function mysqli_error($db) { return $db->error; }

function mysqli_prepare($db, $sql)
{
    $GLOBALS['kyc_schema_state']['prepare_count']++;
    if (!$GLOBALS['kyc_schema_state']['column_exists']) {
        $db->errno = 1054;
        $db->error = "Unknown column 'v.force_kyc' in 'field list'";
        return false;
    }
    $db->errno = 0;
    $db->error = '';
    return new mysqli_stmt();
}

function mysqli_stmt_bind_param($stmt, $types, $vendor_id) { return true; }
function mysqli_stmt_execute($stmt) { return true; }
function mysqli_stmt_bind_result($stmt, &$tenant, &$platform)
{
    $stmt->tenant_result = &$tenant;
    $stmt->platform_result = &$platform;
    return true;
}
function mysqli_stmt_fetch($stmt)
{
    $stmt->tenant_result = $stmt->tenant;
    $stmt->platform_result = $stmt->platform;
    return true;
}
function mysqli_stmt_error($stmt) { return $stmt->error; }
function mysqli_stmt_errno($stmt) { return $stmt->errno; }
function mysqli_stmt_close($stmt) { return true; }
}

if (extension_loaded('mysqli')) {
    fwrite(STDOUT, "SKIP  run this mocked DB test with PHP's MySQLi extension disabled (-n)\n");
    exit(0);
}

require_once __DIR__ . '/../func/bc-kyc-enforcement.php';

$failures = 0;
$checks = 0;
function kyc_autoheal_assert($label, $actual, $expected)
{
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL  $label (expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . ")\n";
    } else {
        echo "ok    $label\n";
    }
}

$log_file = tempnam(sys_get_temp_dir(), 'dgv-kyc-autoheal-');
if ($log_file === false) {
    fwrite(STDERR, "Unable to create temporary diagnostic log.\n");
    exit(1);
}
ini_set('error_log', $log_file);
$connection_server = new mysqli();

kyc_autoheal_assert('missing force_kyc column heals and preserves disabled default', bc_kyc_enforcement_current(7), false);
kyc_autoheal_assert('missing column was added once', $GLOBALS['kyc_schema_state']['alter_count'], 1);
kyc_autoheal_assert('policy query retried after schema repair', $GLOBALS['kyc_schema_state']['prepare_count'], 2);
kyc_autoheal_assert('healing diagnostic is logged', strpos(file_get_contents($log_file), 'schema autoheal added sas_vendors.force_kyc') !== false, true);

$GLOBALS['kyc_schema_state']['column_exists'] = false;
$GLOBALS['kyc_schema_state']['deny_alter'] = true;
try {
    bc_kyc_enforcement_current(8);
    kyc_autoheal_assert('failed schema repair remains fail-closed', false, true);
} catch (RuntimeException $e) {
    kyc_autoheal_assert('failed schema repair retains generic public error', $e->getMessage(), 'KYC policy is unavailable.');
}
kyc_autoheal_assert('failed autoheal reason is recorded', strpos(file_get_contents($log_file), 'reason=column_add_failed') !== false, true);
unlink($log_file);

$tables = file_get_contents(__DIR__ . '/../func/bc-tables.php');
kyc_autoheal_assert('canonical vendor table includes KYC policy with disabled default', strpos($tables, 'force_kyc TINYINT(1) NOT NULL DEFAULT 0') !== false, true);
preg_match("/define\('BC_TABLES_VERSION',\s*'([^']+)'\)/", $tables, $ver_m);
kyc_autoheal_assert('schema version is advanced for installer migration', !empty($ver_m[1]) && version_compare($ver_m[1], '2026.12.18-kyc-policy-1', '>='), true);
$standalone_tables = file_get_contents(__DIR__ . '/../../DGV7.0-NON-SAAS/func/bc-tables.php');
kyc_autoheal_assert('standalone vendor schema includes the same KYC policy default', strpos($standalone_tables, 'force_kyc TINYINT(1) NOT NULL DEFAULT 0') !== false, true);
$standalone_kyc = file_get_contents(__DIR__ . '/../../DGV7.0-NON-SAAS/func/bc-kyc-enforcement.php');
kyc_autoheal_assert('standalone edition uses the same missing-column autoheal', strpos($standalone_kyc, 'bc_kyc_ensure_vendor_policy_column') !== false, true);

echo "\n$checks checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
