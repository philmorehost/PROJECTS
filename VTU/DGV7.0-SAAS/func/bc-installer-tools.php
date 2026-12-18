<?php

if (!function_exists('bc_installer_db_config_source')) {
    function bc_installer_db_config_source(array $db_config): string
    {
        return "<?php\n\$db_json_decode = " . var_export($db_config, true) . ";\n";
    }
}

if (!function_exists('bc_installer_schema_ready')) {
    function bc_installer_schema_ready($connection, $expected_version = null, &$reason = null): bool
    {
        if (!($connection instanceof mysqli)) {
            $reason = 'The database connection is unavailable.';
            return false;
        }

        foreach (array('sas_super_admin', 'sas_super_admin_options', 'sas_vendors', 'sas_site_details', 'sas_users') as $table) {
            $result = @mysqli_query($connection, "SHOW TABLES LIKE '" . $table . "'");
            if (!$result || mysqli_num_rows($result) < 1) {
                $reason = 'Required database table is missing: ' . $table;
                return false;
            }
        }

        $result = @mysqli_query(
            $connection,
            "SELECT option_value FROM sas_super_admin_options WHERE option_name='bc_schema_version' LIMIT 1"
        );
        $row = $result ? mysqli_fetch_assoc($result) : null;
        $version = is_array($row) ? (string)($row['option_value'] ?? '') : '';
        if ($version === '') {
            $reason = 'The schema migration did not record its completion marker.';
            return false;
        }
        if ($expected_version !== null && $version !== (string)$expected_version) {
            $reason = 'The database schema version does not match this installer.';
            return false;
        }

        $reason = null;
        return true;
    }
}
