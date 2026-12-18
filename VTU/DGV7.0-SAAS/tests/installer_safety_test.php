<?php

$installer_schema_stubs_loaded = false;
if (!class_exists('mysqli', false)) {
    $installer_schema_stubs_loaded = true;
    class mysqli
    {
    }

    $GLOBALS['installer_schema_tables'] = array('sas_super_admin', 'sas_super_admin_options', 'sas_vendors', 'sas_site_details', 'sas_users');
    $GLOBALS['installer_schema_version'] = 'test-schema';

    function mysqli_query($connection, $sql)
    {
        if (strpos($sql, 'SHOW TABLES LIKE ') === 0) {
            preg_match("/LIKE '([^']+)'/", $sql, $match);
            return in_array($match[1] ?? '', $GLOBALS['installer_schema_tables'], true) ? array('table') : array();
        }
        if (strpos($sql, 'SELECT option_value FROM sas_super_admin_options') === 0) {
            return array(array('option_value' => $GLOBALS['installer_schema_version']));
        }
        return false;
    }

    function mysqli_num_rows($result)
    {
        return count($result);
    }

    function mysqli_fetch_assoc(&$result)
    {
        return array_shift($result);
    }
}

require_once __DIR__ . '/../func/bc-installer-tools.php';

$checks = 0;
$failures = 0;

function installer_assert($label, $actual, $expected)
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

$credentials = array(
    'server' => 'localhost',
    'user' => "db'user\\name",
    'pass' => "p'ass\\word\"with\nnewline",
    'dbname' => 'demo-データ',
);
$generated = bc_installer_db_config_source($credentials);
$load_generated_config = function ($source) {
    eval(substr($source, 5));
    return $db_json_decode;
};

installer_assert('generated database config is valid PHP', strpos($generated, '<?php') === 0, true);
installer_assert('database credentials round-trip without escaping changes', $load_generated_config($generated), $credentials);

$schema_helper = file_get_contents(__DIR__ . '/../func/bc-installer-tools.php');
if ($installer_schema_stubs_loaded) {
    $schema_reason = null;
    installer_assert('installer accepts only a complete schema at the expected version', bc_installer_schema_ready(new mysqli(), 'test-schema', $schema_reason), true);
    $GLOBALS['installer_schema_tables'] = array_diff($GLOBALS['installer_schema_tables'], array('sas_users'));
    installer_assert('installer rejects a partial schema', bc_installer_schema_ready(new mysqli(), 'test-schema', $schema_reason), false);
    $GLOBALS['installer_schema_tables'][] = 'sas_users';
    $GLOBALS['installer_schema_version'] = 'old-schema';
    installer_assert('installer rejects an outdated schema marker', bc_installer_schema_ready(new mysqli(), 'test-schema', $schema_reason), false);
} else {
    installer_assert('installer includes required-table and schema-version validation', strpos($schema_helper, 'foreach (array(') !== false && strpos($schema_helper, "option_name='bc_schema_version'") !== false, true);
}

$installer = file_get_contents(__DIR__ . '/../install/index.php');
installer_assert('installer uses the safe database-config serializer', strpos($installer, 'bc_installer_db_config_source($db_config)') !== false, true);
installer_assert('installer forces schema setup and checks its completion marker', strpos($installer, "\$GLOBALS['bc_tables_force_run'] = true;") !== false && strpos($installer, 'bc_installer_schema_ready($conn, BC_TABLES_VERSION') !== false, true);
installer_assert('installer refuses to continue when schema initialization fails', strpos($installer, 'if ($schema_error !== null)') !== false, true);
installer_assert('installer uses paths anchored to its own directory', strpos($installer, "__DIR__ . '/../func/db-json.php'") !== false && strpos($installer, "__DIR__ . '/../func/bc-tables.php'") !== false, true);
$rewrite = file_get_contents(__DIR__ . '/../web/.htaccess');
installer_assert('lowercase login.php is rewritten to the canonical Linux filename', strpos($rewrite, 'RewriteRule ^login\\.php$ Login.php [NC,L]') !== false, true);

echo "\n$checks checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
