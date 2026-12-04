<?php
/** Offline tests for the Dedicated Database Table Cleaner (role separation, core table protection, FK blocks, stale plan rejection, and UI placement). */
error_reporting(E_ALL);
$root = dirname(__DIR__);
require $root . '/DGV7.0-SAAS/func/bc-db-table-cleaner.php';

$n = 0;
function check_cleaner($ok, $label) {
    global $n;
    $n++;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS $label\n";
}

class CleanerRows {
    public $rows;
    function __construct($r) { $this->rows = $r; }
}

if (!function_exists('mysqli_fetch_assoc')) {
    function mysqli_fetch_assoc($result) {
        return array_shift($result->rows);
    }
}

if (!function_exists('mysqli_query')) {
    function mysqli_query($db, $sql) {
        $db->queries[] = $sql;
        if (strpos($sql, 'information_schema.TABLES') !== false) {
            $r = array();
            foreach ($db->tables as $t => $meta) {
                $r[] = array(
                    'TABLE_NAME' => $t,
                    'ENGINE' => $meta['ENGINE'] ?? 'InnoDB',
                    'TABLE_ROWS' => $meta['TABLE_ROWS'] ?? 0,
                    'SIZE_BYTES' => $meta['SIZE_BYTES'] ?? 16384,
                    'CREATE_TIME' => $meta['CREATE_TIME'] ?? '2026-01-01 00:00:00',
                );
            }
            return new CleanerRows($r);
        }
        if (strpos($sql, 'information_schema.KEY_COLUMN_USAGE') !== false) {
            return new CleanerRows($db->fks);
        }
        if (preg_match('/^RENAME TABLE `([^`]+)` TO `([^`]+)`$/', $sql, $m)) {
            if (!isset($db->tables[$m[1]])) {
                return false;
            }
            $db->tables[$m[2]] = $db->tables[$m[1]];
            unset($db->tables[$m[1]]);
            return true;
        }
        if (preg_match('/^DROP TABLE IF EXISTS `([^`]+)`$/', $sql, $m)) {
            unset($db->tables[$m[1]]);
            return true;
        }
        throw new RuntimeException('Unexpected fixture SQL: ' . $sql);
    }
}

function cleaner_fixture() {
    return (object)array(
        'tables' => array(
            'sas_users' => array('TABLE_ROWS' => 1200, 'SIZE_BYTES' => 65536),
            'sas_transactions' => array('TABLE_ROWS' => 8400, 'SIZE_BYTES' => 262144),
            'sas_sme_data_status' => array('TABLE_ROWS' => 4, 'SIZE_BYTES' => 16384),
            'sas_smart_parameter_values' => array('TABLE_ROWS' => 50, 'SIZE_BYTES' => 16384),
            'sas_virtualcard_holders' => array('TABLE_ROWS' => 0, 'SIZE_BYTES' => 16384),
            'legacy_unused_promo_table' => array('TABLE_ROWS' => 12, 'SIZE_BYTES' => 32768),
            'fk_blocked_legacy_table' => array('TABLE_ROWS' => 3, 'SIZE_BYTES' => 16384),
            '_deprecated_20261101_old_temp' => array('TABLE_ROWS' => 0, 'SIZE_BYTES' => 16384),
        ),
        'fks' => array(
            array(
                'REFERENCED_TABLE_NAME' => 'fk_blocked_legacy_table',
                'TABLE_NAME' => 'sas_transactions',
                'CONSTRAINT_NAME' => 'fk_active_ref',
            ),
        ),
        'queries' => array(),
    );
}

$saasRoot = $root . '/DGV7.0-SAAS';

// 1. Scan classification & protection checks
$db = cleaner_fixture();
$plan = bc_db_cleaner_plan($db, $saasRoot);
check_cleaner(!isset($plan['candidates']['sas_users']), 'Core table sas_users excluded from candidates');
check_cleaner(!isset($plan['candidates']['sas_transactions']), 'Core table sas_transactions excluded from candidates');
check_cleaner(!isset($plan['candidates']['sas_sme_data_status']), 'Dynamic service status table excluded from candidates');
check_cleaner(!isset($plan['candidates']['sas_smart_parameter_values']), 'Dynamic parameter table excluded from candidates');
check_cleaner(isset($plan['candidates']['sas_virtualcard_holders']) && $plan['candidates']['sas_virtualcard_holders']['category'] === 'archaic', 'Known archaic table classified as archaic');
check_cleaner(isset($plan['candidates']['legacy_unused_promo_table']) && $plan['candidates']['legacy_unused_promo_table']['category'] === 'orphan', 'Orphan table with 0 refs classified as orphan');
check_cleaner(isset($plan['candidates']['_deprecated_20261101_old_temp']) && $plan['candidates']['_deprecated_20261101_old_temp']['category'] === 'archived', 'Previously archived table classified as archived');
check_cleaner(!empty($plan['candidates']['fk_blocked_legacy_table']['blocked_by_fk']), 'Table with active incoming FK is blocked');

// 2. Protected & invalid identifiers refused on execution
foreach (array('sas_users', 'sas_transactions', 'sas_sme_data_status', 'fk_blocked_legacy_table', 'bad;drop table', '') as $bad) {
    $threw = false;
    try {
        bc_db_cleaner_execute($db, $saasRoot, array($bad), 'drop', $plan['hash']);
    } catch (Throwable $e) {
        $threw = true;
    }
    check_cleaner($threw, 'Refused protected/blocked/invalid table: ' . ($bad === '' ? '(empty)' : $bad));
}

// 3. Stale hash refused
$db2 = cleaner_fixture();
$plan2 = bc_db_cleaner_plan($db2, $saasRoot);
$db2->tables['another_orphan_table'] = array('TABLE_ROWS' => 0, 'SIZE_BYTES' => 16384);
$staleThrew = false;
try {
    bc_db_cleaner_execute($db2, $saasRoot, array('legacy_unused_promo_table'), 'archive', $plan2['hash']);
} catch (Throwable $e) {
    $staleThrew = true;
}
check_cleaner($staleThrew, 'Stale preview hash refused when live table list changes');

// 4. Archive renames safely, Drop deletes only selected redundant tables
$resArchive = bc_db_cleaner_execute($db, $saasRoot, array('legacy_unused_promo_table'), 'archive', $plan['hash']);
check_cleaner(!isset($db->tables['legacy_unused_promo_table']), 'Archived original table renamed out');
$archivedName = $resArchive['completed'][0]['target'] ?? '';
check_cleaner($archivedName !== '' && strpos($archivedName, '_deprecated_') === 0 && isset($db->tables[$archivedName]), 'Archived table exists under _deprecated_ prefix');
check_cleaner(isset($db->tables['sas_users']) && isset($db->tables['sas_transactions']), 'Core tables untouched after archive');

// Cannot double-archive already archived table
$planAfterArchive = bc_db_cleaner_plan($db, $saasRoot);
$doubleArchiveThrew = false;
try {
    bc_db_cleaner_execute($db, $saasRoot, array($archivedName), 'archive', $planAfterArchive['hash']);
} catch (Throwable $e) {
    $doubleArchiveThrew = true;
}
check_cleaner($doubleArchiveThrew, 'Refuses to double-archive a _deprecated_ table');

// Permanent drop removes selected archived/archaic table only
$resDrop = bc_db_cleaner_execute($db, $saasRoot, array('sas_virtualcard_holders', $archivedName), 'drop', $planAfterArchive['hash']);
check_cleaner(!isset($db->tables['sas_virtualcard_holders']) && !isset($db->tables[$archivedName]), 'Selected redundant tables dropped');
check_cleaner(isset($db->tables['sas_users']) && isset($db->tables['sas_transactions']), 'Core tables untouched after drop');

// 5. Edition role isolation, parity, CSRF & step-up gates, and AccountSettings Developer Tab wiring
check_cleaner(is_file($root . '/DGV7.0-SAAS/bc-spadmin/DatabaseTableCleaner.php'), 'SAAS bc-spadmin/DatabaseTableCleaner.php exists');
check_cleaner(!file_exists($root . '/DGV7.0-SAAS/bc-admin/DatabaseTableCleaner.php'), 'SAAS bc-admin must NOT expose DatabaseTableCleaner.php');
check_cleaner(is_file($root . '/DGV7.0-NON-SAAS/bc-admin/DatabaseTableCleaner.php'), 'NON-SAAS bc-admin/DatabaseTableCleaner.php exists');

check_cleaner(
    file_get_contents($root . '/DGV7.0-SAAS/func/bc-db-table-cleaner.php') ===
    file_get_contents($root . '/DGV7.0-NON-SAAS/func/bc-db-table-cleaner.php'),
    'bc-db-table-cleaner.php parity across SAAS and NON-SAAS'
);
check_cleaner(
    file_get_contents($root . '/DGV7.0-SAAS/func/bc-db-table-cleaner-view.php') ===
    file_get_contents($root . '/DGV7.0-NON-SAAS/func/bc-db-table-cleaner-view.php'),
    'bc-db-table-cleaner-view.php parity across SAAS and NON-SAAS'
);

$viewSrc = file_get_contents($root . '/DGV7.0-SAAS/func/bc-db-table-cleaner-view.php');
check_cleaner(strpos($viewSrc, 'bc_validate_csrf();') !== false, 'Cleaner view enforces CSRF');
check_cleaner(strpos($viewSrc, 'bc_stepup_spadmin_verify') !== false && strpos($viewSrc, 'bc_stepup_admin_verify') !== false, 'Cleaner view enforces step-up PIN + 2FA');
check_cleaner(strpos($viewSrc, 'bc_sec_audit(') !== false, 'Cleaner view records security audit logs');

$spAs = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/AccountSettings.php');
$nsAs = file_get_contents($root . '/DGV7.0-NON-SAAS/bc-admin/AccountSettings.php');
check_cleaner(strpos($spAs, 'data-bs-target="#tab-developer"') !== false && strpos($spAs, 'id="tab-developer"') !== false && strpos($spAs, 'DatabaseTableCleaner.php') !== false, 'SAAS bc-spadmin AccountSettings exposes DatabaseTableCleaner button in Developer Tab');
check_cleaner(strpos($nsAs, 'id="tab-developer"') !== false && strpos($nsAs, 'DatabaseTableCleaner.php') !== false, 'NON-SAAS bc-admin AccountSettings exposes DatabaseTableCleaner button in Developer Tab');

echo "$n checks passed.\n";
