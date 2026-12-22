<?php
/**
 * Regression tests for Business Upgrade enhancements:
 *   1. Admin-configurable Minimum Wallet Funding gate (Stage 1 -> Fund.php -> BusinessUpgrade.php)
 *   2. Sole Proprietor / No-CAC business upgrade track (keeping Personal KYC + business details compulsory)
 *   3. SAAS / NON-SAAS parity and source-level security invariants.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
$checks = 0;

function bu_check($ok, $label) {
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException("FAILED: $label");
    }
    echo "ok $label\n";
}

function bu_eq($actual, $expected, $label) {
    global $checks;
    $checks++;
    if ($actual !== $expected) {
        throw new RuntimeException("FAILED $label: expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
    echo "ok $label\n";
}

// ── Minimal fake mysqli layer for exercising real bc-fintech-accounts.php ────
if (!class_exists('mysqli')) {
    class mysqli {}
}
class BuFakeDb extends mysqli {}
class BuFakeResult {
    public $rows;
    public $idx = 0;
    public function __construct(array $rows) { $this->rows = array_values($rows); }
}
class BuFakeStmt {
    public $sql;
    public $params = [];
    public $result;
    public function __construct($sql) { $this->sql = $sql; }
}

$GLOBALS['bu_db'] = [
    'settings'     => [], // "vendor:name" => value
    'users'        => [], // uid => row
    'checkouts'    => [], // rows of ['vendor_id'=>, 'username'=>, 'status'=>]
    'transactions' => [], // rows of ['vendor_id'=>, 'username'=>, 'type_alternative'=>, 'status'=>, 'discounted_amount'=>]
    'affected'     => 0,
];

$connection_server = new BuFakeDb();
$GLOBALS['connection_server'] = $connection_server;

if (!function_exists('mysqli_real_escape_string')) {
    function mysqli_real_escape_string($conn, $str) {
        return addslashes((string)$str);
    }
}
if (!function_exists('mysqli_affected_rows')) {
    function mysqli_affected_rows($conn) {
        return (int)($GLOBALS['bu_db']['affected'] ?? 0);
    }
}
if (!function_exists('mysqli_fetch_assoc')) {
    function mysqli_fetch_assoc($res) {
        if (!($res instanceof BuFakeResult)) return null;
        if ($res->idx >= count($res->rows)) return null;
        return $res->rows[$res->idx++];
    }
}
if (!function_exists('mysqli_num_rows')) {
    function mysqli_num_rows($res) {
        return ($res instanceof BuFakeResult) ? count($res->rows) : 0;
    }
}
if (!function_exists('mysqli_prepare')) {
    function mysqli_prepare($conn, $sql) {
        return new BuFakeStmt($sql);
    }
}
if (!function_exists('mysqli_stmt_bind_param')) {
    function mysqli_stmt_bind_param($stmt, $types, &...$vars) {
        $stmt->params = $vars;
        return true;
    }
}
if (!function_exists('mysqli_stmt_execute')) {
    function mysqli_stmt_execute($stmt) {
        if (stripos($stmt->sql, 'SUM(discounted_amount)') !== false && stripos($stmt->sql, 'sas_transactions') !== false) {
            $vid = (int)($stmt->params[0] ?? 0);
            $uname = (string)($stmt->params[1] ?? '');
            $sum = 0.0;
            foreach ($GLOBALS['bu_db']['transactions'] as $tx) {
                if ((int)$tx['vendor_id'] !== $vid || $tx['username'] !== $uname) continue;
                if ((int)$tx['status'] !== 1) continue;
                $ta = strtolower((string)$tx['type_alternative']);
                if (strpos($ta, 'credit') !== false || strpos($ta, 'received') !== false || strpos($ta, 'commission') !== false || strpos($ta, 'funding') !== false || strpos($ta, 'deposit') !== false) {
                    $sum += (float)$tx['discounted_amount'];
                }
            }
            $stmt->result = new BuFakeResult([['total' => $sum]]);
            return true;
        }
        $stmt->result = new BuFakeResult([]);
        return true;
    }
}
if (!function_exists('mysqli_stmt_get_result')) {
    function mysqli_stmt_get_result($stmt) {
        return $stmt->result ?? new BuFakeResult([]);
    }
}
if (!function_exists('mysqli_stmt_close')) {
    function mysqli_stmt_close($stmt) {
        return true;
    }
}
if (!function_exists('mysqli_query')) {
    function mysqli_query($conn, $sql) {
        $GLOBALS['bu_db']['affected'] = 0;
        $s = trim((string)$sql);

        // CREATE TABLE IF NOT EXISTS sas_settings
        if (stripos($s, 'CREATE TABLE IF NOT EXISTS sas_settings') === 0) {
            return true;
        }

        // SELECT id FROM sas_settings WHERE vendor_id='X' AND setting_name='Y'
        if (preg_match("/SELECT\s+id\s+FROM\s+sas_settings\s+WHERE\s+vendor_id\s*=\s*'(\d+)'\s+AND\s+setting_name\s*=\s*'([^']+)'/i", $s, $m)) {
            $k = $m[1] . ':' . stripslashes($m[2]);
            if (array_key_exists($k, $GLOBALS['bu_db']['settings'])) {
                return new BuFakeResult([['id' => 1]]);
            }
            return new BuFakeResult([]);
        }

        // UPDATE sas_settings SET setting_value='Z' WHERE vendor_id='X' AND setting_name='Y'
        if (preg_match("/UPDATE\s+sas_settings\s+SET\s+setting_value\s*=\s*'([^']*)'\s+WHERE\s+vendor_id\s*=\s*'(\d+)'\s+AND\s+setting_name\s*=\s*'([^']+)'/i", $s, $m)) {
            $k = $m[2] . ':' . stripslashes($m[3]);
            $GLOBALS['bu_db']['settings'][$k] = stripslashes($m[1]);
            $GLOBALS['bu_db']['affected'] = 1;
            return true;
        }

        // SELECT setting_value FROM sas_settings WHERE vendor_id='X' AND setting_name='Y'
        if (preg_match("/SELECT\s+setting_value\s+FROM\s+sas_settings\s+WHERE\s+vendor_id\s*=\s*'(\d+)'\s+AND\s+setting_name\s*=\s*'([^']+)'/i", $s, $m)) {
            $k = $m[1] . ':' . stripslashes($m[2]);
            if (array_key_exists($k, $GLOBALS['bu_db']['settings'])) {
                return new BuFakeResult([['setting_value' => $GLOBALS['bu_db']['settings'][$k]]]);
            }
            return new BuFakeResult([]);
        }

        // SELECT setting_name, setting_value FROM sas_settings WHERE vendor_id='X' AND setting_name IN (...)
        if (preg_match("/SELECT\s+setting_name,\s*setting_value\s+FROM\s+sas_settings\s+WHERE\s+vendor_id\s*=\s*'(\d+)'\s+AND\s+setting_name\s+IN\s*\(([^)]+)\)/i", $s, $m)) {
            $vid = $m[1];
            preg_match_all("/'([^']+)'/", $m[2], $nm);
            $rows = [];
            foreach ($nm[1] as $rawName) {
                $name = stripslashes($rawName);
                $k = $vid . ':' . $name;
                if (array_key_exists($k, $GLOBALS['bu_db']['settings'])) {
                    $rows[] = ['setting_name' => $name, 'setting_value' => $GLOBALS['bu_db']['settings'][$k]];
                }
            }
            return new BuFakeResult($rows);
        }

        // INSERT INTO sas_settings ... ON DUPLICATE KEY UPDATE
        if (preg_match("/INSERT\s+INTO\s+sas_settings\s*\([^)]+\)\s*VALUES\s*\(\s*'(\d+)',\s*'([^']+)',\s*'([^']*)'\s*\)/i", $s, $m)) {
            $k = $m[1] . ':' . stripslashes($m[2]);
            $GLOBALS['bu_db']['settings'][$k] = stripslashes($m[3]);
            $GLOBALS['bu_db']['affected'] = 1;
            return true;
        }

        // SUM(discounted_amount) total funding query on sas_transactions
        if (preg_match("/SELECT\s+COALESCE\(SUM\(discounted_amount\),\s*0\)\s+AS\s+total_funded\s+FROM\s+sas_transactions\s+WHERE\s+vendor_id\s*=\s*'(\d+)'\s+AND\s+username\s*=\s*'([^']+)'/i", $s, $m)) {
            $vid = (int)$m[1];
            $uname = stripslashes($m[2]);
            $sum = 0.0;
            foreach ($GLOBALS['bu_db']['transactions'] as $tx) {
                if ((int)$tx['vendor_id'] !== $vid || $tx['username'] !== $uname) continue;
                if ((int)$tx['status'] !== 1) continue;
                $ta = strtolower((string)$tx['type_alternative']);
                if (strpos($ta, 'wallet funding') !== false || strpos($ta, 'wallet credit') !== false || strpos($ta, 'bank transfer') !== false || strpos($ta, 'wallet topup') !== false) {
                    $sum += (float)$tx['discounted_amount'];
                }
            }
            return new BuFakeResult([['total_funded' => $sum]]);
        }

        // SELECT balance FROM sas_users WHERE id='X' AND vendor_id='Y'
        if (preg_match("/SELECT\s+balance\s+FROM\s+sas_users\s+WHERE\s+id\s*=\s*'(\d+)'\s+AND\s+vendor_id\s*=\s*'(\d+)'/i", $s, $m)) {
            $uid = (int)$m[1];
            $vid = (int)$m[2];
            $row = $GLOBALS['bu_db']['users'][$uid] ?? null;
            if ($row && (int)$row['vendor_id'] === $vid) {
                return new BuFakeResult([['balance' => $row['balance']]]);
            }
            return new BuFakeResult([]);
        }

        // SELECT kyb_status FROM sas_users WHERE id='X' AND vendor_id='Y'
        if (preg_match("/SELECT\s+kyb_status\s+FROM\s+sas_users\s+WHERE\s+id\s*=\s*'(\d+)'\s+AND\s+vendor_id\s*=\s*'(\d+)'/i", $s, $m)) {
            $uid = (int)$m[1];
            $vid = (int)$m[2];
            $row = $GLOBALS['bu_db']['users'][$uid] ?? null;
            if ($row && (int)$row['vendor_id'] === $vid) {
                return new BuFakeResult([$row]);
            }
            return new BuFakeResult([]);
        }

        // UPDATE sas_users SET kyb_status=1 ...
        if (preg_match("/UPDATE\s+sas_users\s+SET\s+kyb_status\s*=\s*1,\s*kyb_business_name\s*=\s*'([^']*)',\s*kyb_registration_no\s*=\s*'([^']*)',\s*kyb_category\s*=\s*'([^']*)',\s*kyb_document\s*=\s*'([^']*)',\s*kyb_reference\s*=\s*'([^']*)'/i", $s, $m)
            && preg_match("/WHERE\s+id\s*=\s*'(\d+)'\s+AND\s+vendor_id\s*=\s*'(\d+)'/i", $s, $w)) {
            $uid = (int)$w[1];
            $vid = (int)$w[2];
            $row = $GLOBALS['bu_db']['users'][$uid] ?? null;
            if ($row && (int)$row['vendor_id'] === $vid && in_array((int)$row['kyb_status'], [0, 3], true)) {
                $row['kyb_status'] = 1;
                $row['kyb_business_name'] = stripslashes($m[1]);
                $row['kyb_registration_no'] = stripslashes($m[2]);
                $row['kyb_category'] = stripslashes($m[3]);
                $row['kyb_document'] = stripslashes($m[4]);
                $row['kyb_reference'] = stripslashes($m[5]);
                $row['kyb_note'] = null;
                $GLOBALS['bu_db']['users'][$uid] = $row;
                $GLOBALS['bu_db']['affected'] = 1;
                return true;
            }
            return true;
        }

        return new BuFakeResult([]);
    }
}

// Minimal stubs expected by bc-fintech-accounts.php
if (!function_exists('bc_fintech_schema_ready')) {
    function bc_fintech_schema_ready() { return true; }
}
if (!function_exists('bc_fintech_account_type')) {
    function bc_fintech_account_type($user) {
        return !empty($user['account_type']) ? (string)$user['account_type'] : 'personal';
    }
}

require_once $root . '/DGV7.0-SAAS/func/bc-fintech-accounts.php';

// ── 1. Edition parity checks ───────────────────────────────────────────────
$parityFiles = [
    'func/bc-fintech-accounts.php',
    'web/BusinessUpgrade.php',
    'bc-admin/BusinessKYB.php',
    'web/Fund.php',
    'func/bc-wallet-funding-page.php',
];
foreach ($parityFiles as $rel) {
    $a = file_get_contents($root . '/DGV7.0-SAAS/' . $rel);
    $b = file_get_contents($root . '/DGV7.0-NON-SAAS/' . $rel);
    bu_check($a !== false && $b !== false && $a === $b, "edition parity: $rel");
}
if (is_file($root . '/DGV7.0-SAAS/asset/bc-kyc-wizard.js')) {
    $a = file_get_contents($root . '/DGV7.0-SAAS/asset/bc-kyc-wizard.js');
    $b = file_get_contents($root . '/DGV7.0-NON-SAAS/asset/bc-kyc-wizard.js');
    bu_check($a !== false && $b !== false && $a === $b, "edition parity: asset/bc-kyc-wizard.js");
}

// ── 2. Policy settings & funding calculation tests ─────────────────────────
$vid = 5;
$defaults = bc_fintech_kyb_settings($vid);
bu_eq($defaults['min_funding'], 0.0, 'default min_funding is 0');
bu_eq($defaults['funding_mode'], 'total_funding', 'default funding_mode is total_funding');
bu_eq($defaults['allow_no_cac'], true, 'default allow_no_cac is true');

bu_check(bc_fintech_kyb_save_settings($vid, 5000, 'total_funding', true), 'save policy settings (5000 total_funding, no-cac ON)');
$loaded = bc_fintech_kyb_settings($vid);
bu_eq($loaded['min_funding'], 5000.0, 'persisted min_funding is 5000');
bu_eq($loaded['funding_mode'], 'total_funding', 'persisted funding_mode is total_funding');
bu_eq($loaded['allow_no_cac'], true, 'persisted allow_no_cac is true');

$GLOBALS['bu_db']['users'][10] = [
    'id'            => 10,
    'vendor_id'     => $vid,
    'username'      => 'adebayo',
    'account_level' => 1,
    'account_type'  => 'personal',
    'kyb_status'    => 0,
    'balance'       => 1200.0,
];
$GLOBALS['bu_db']['transactions'] = [
    ['vendor_id' => $vid, 'username' => 'adebayo', 'type_alternative' => 'Wallet Funding via Paystack', 'status' => 1, 'discounted_amount' => 2000.0],
    ['vendor_id' => $vid, 'username' => 'adebayo', 'type_alternative' => 'MTN Data Purchase', 'status' => 1, 'discounted_amount' => 9999.0],
    ['vendor_id' => $vid, 'username' => 'adebayo', 'type_alternative' => 'Wallet Funding via Monnify', 'status' => 2, 'discounted_amount' => 10000.0],
];

$st1 = bc_fintech_kyb_funding_status($GLOBALS['bu_db']['users'][10], $vid);
bu_eq($st1['required'], 5000.0, 'total_funding required 5000');
bu_eq($st1['current'], 2000.0, 'total_funding ignores non-funding tx and failed funding');
bu_eq($st1['shortfall'], 3000.0, 'total_funding shortfall 3000');
bu_eq($st1['met'], false, 'total_funding not met yet');

// Fail-closed KYB submit when funding is unmet
$resBlocked = bc_fintech_kyb_submit($GLOBALS['bu_db']['users'][10], $vid, [
    'registration_type' => 'registered',
    'business_name'     => 'Adebayo Telecoms',
    'registration_no'   => 'RC123456',
    'category'          => 'sole_trader',
    'document'          => 'kyb_10_abc.pdf',
]);
bu_check(is_string($resBlocked) && stripos($resBlocked, 'minimum wallet funding') !== false, 'bc_fintech_kyb_submit blocks submission when total_funding unmet');
bu_eq($GLOBALS['bu_db']['users'][10]['kyb_status'], 0, 'kyb_status remains 0 after blocked submit');

// Add confirmed funding meeting threshold
$GLOBALS['bu_db']['transactions'][] = ['vendor_id' => $vid, 'username' => 'adebayo', 'type_alternative' => 'Wallet Credit (Bank Transfer)', 'status' => 1, 'discounted_amount' => 3500.0];
$st2 = bc_fintech_kyb_funding_status($GLOBALS['bu_db']['users'][10], $vid);
bu_eq($st2['current'], 5500.0, 'total_funding sums confirmed credits (5500)');
bu_eq($st2['shortfall'], 0.0, 'total_funding shortfall is 0');
bu_eq($st2['met'], true, 'total_funding satisfied');

// Switch to current_balance mode and verify balance 1200 < 5000 blocks submission
bc_fintech_kyb_save_settings($vid, 5000, 'current_balance', true);
$stBal = bc_fintech_kyb_funding_status($GLOBALS['bu_db']['users'][10], $vid);
bu_eq($stBal['current'], 1200.0, 'current_balance checks user balance (1200)');
bu_eq($stBal['met'], false, 'current_balance unmet when balance < 5000');
$resBalBlocked = bc_fintech_kyb_submit($GLOBALS['bu_db']['users'][10], $vid, [
    'registration_type'    => 'unregistered',
    'business_name'        => 'Adebayo Telecoms',
    'category'             => 'sole_trader',
    'business_address'     => '14 Broad Street, Lagos Island',
    'business_description' => 'POS agency banking and airtime retail',
]);
bu_check(is_string($resBalBlocked) && stripos($resBalBlocked, 'minimum wallet funding') !== false, 'bc_fintech_kyb_submit blocks submission when current_balance unmet');

// ── 3. Sole Proprietor / No-CAC rules ──────────────────────────────────────
bc_fintech_kyb_save_settings($vid, 5000, 'total_funding', false);
$resNoCacDisabled = bc_fintech_kyb_submit($GLOBALS['bu_db']['users'][10], $vid, [
    'registration_type'    => 'unregistered',
    'business_name'        => 'Adebayo Telecoms',
    'category'             => 'sole_trader',
    'business_address'     => '14 Broad Street, Lagos Island',
    'business_description' => 'POS agency banking and airtime retail',
]);
bu_check(is_string($resNoCacDisabled) && stripos($resNoCacDisabled, 'CAC registration') !== false, 'No-CAC rejected when allow_no_cac is disabled');

bc_fintech_kyb_save_settings($vid, 5000, 'total_funding', true);
$resNoCacMissingAddr = bc_fintech_kyb_submit($GLOBALS['bu_db']['users'][10], $vid, [
    'registration_type'    => 'unregistered',
    'business_name'        => 'Adebayo Telecoms',
    'category'             => 'sole_trader',
    'business_address'     => '',
    'business_description' => 'POS agency banking and airtime retail',
]);
bu_check(is_string($resNoCacMissingAddr) && stripos($resNoCacMissingAddr, 'operating address') !== false, 'No-CAC requires business_address');

$resNoCacOk = bc_fintech_kyb_submit($GLOBALS['bu_db']['users'][10], $vid, [
    'registration_type'    => 'unregistered',
    'business_name'        => 'Adebayo Telecoms',
    'category'             => 'sole_trader',
    'business_address'     => '14 Broad Street, Lagos Island',
    'business_description' => 'POS agency banking and airtime retail',
    'alt_doc_type'         => 'Utility Bill',
]);
bu_eq($resNoCacOk, true, 'No-CAC submission succeeds when funding met and allow_no_cac enabled');
bu_eq($GLOBALS['bu_db']['users'][10]['kyb_status'], 1, 'No-CAC sets kyb_status=1');
bu_eq($GLOBALS['bu_db']['users'][10]['kyb_registration_no'], 'NO-CAC', 'No-CAC sets sentinel registration_no NO-CAC');
bu_eq($GLOBALS['bu_db']['users'][10]['kyb_document'], 'NO-CAC-DECLARATION', 'No-CAC without optional file sets NO-CAC-DECLARATION');

// Sole proprietor profile persisted automatically by submit
$prof = bc_fintech_kyb_get_sole_prop_profile($vid, 10);
bu_check(is_array($prof) && $prof['business_address'] === '14 Broad Street, Lagos Island' && $prof['alt_doc_type'] === 'Utility Bill', 'load sole proprietor profile');

// Registered track with CAC still requires registration_no and document
$GLOBALS['bu_db']['users'][11] = [
    'id' => 11, 'vendor_id' => $vid, 'username' => 'corpuser',
    'account_level' => 1, 'account_type' => 'personal', 'kyb_status' => 0, 'balance' => 10000.0,
];
$GLOBALS['bu_db']['transactions'][] = ['vendor_id' => $vid, 'username' => 'corpuser', 'type_alternative' => 'Wallet Funding', 'status' => 1, 'discounted_amount' => 10000.0];
$resMissingReg = bc_fintech_kyb_submit($GLOBALS['bu_db']['users'][11], $vid, [
    'registration_type' => 'registered',
    'business_name'     => 'Corp Ltd',
    'registration_no'   => '',
    'category'          => 'fintech',
    'document'          => 'kyb_11.pdf',
]);
bu_check(is_string($resMissingReg) && stripos($resMissingReg, 'registration number') !== false, 'Registered track still requires registration_no');

$resMissingDoc = bc_fintech_kyb_submit($GLOBALS['bu_db']['users'][11], $vid, [
    'registration_type' => 'registered',
    'business_name'     => 'Corp Ltd',
    'registration_no'   => 'RC987654',
    'category'          => 'fintech',
    'document'          => '',
]);
bu_check(is_string($resMissingDoc) && stripos($resMissingDoc, 'registration document') !== false, 'Registered track still requires document');

// ── 4. Source-level invariants across web/Fund, BusinessUpgrade, BusinessKYB ──
$fundPhp = file_get_contents($root . '/DGV7.0-SAAS/web/Fund.php');
bu_check(strpos($fundPhp, "if ((\$_GET['next'] ?? '') === 'BusinessUpgrade.php')") !== false, 'Fund.php uses strict next whitelist');
bu_check(strpos($fundPhp, "\$_SESSION['bc_fund_next'] = 'BusinessUpgrade.php'") !== false, 'Fund.php persists next target in session');
bu_check(strpos($fundPhp, "header('Location: /web/BusinessUpgrade.php')") !== false, 'Fund.php auto-redirects to BusinessUpgrade.php after verified payment');
bu_check(strpos($fundPhp, "unset(\$_SESSION['total_funding_cache'])") !== false, 'Fund.php invalidates total_funding_cache after verification');

$fundPage = file_get_contents($root . '/DGV7.0-SAAS/func/bc-wallet-funding-page.php');
bu_check(strpos($fundPage, "Business Upgrade") !== false && strpos($fundPage, "Step 1") !== false, 'Fund page displays Business Upgrade Step 1 banner');

$upPhp = file_get_contents($root . '/DGV7.0-SAAS/web/BusinessUpgrade.php');
bu_check(strpos($upPhp, 'if (!$bc_funding_met)') !== false, 'BusinessUpgrade.php enforces funding gate server-side on POST');
bu_check(strpos($upPhp, 'Fund.php?amount=') !== false && strpos($upPhp, '&next=BusinessUpgrade.php') !== false, 'BusinessUpgrade.php links shortfall directly to Fund.php with next=BusinessUpgrade.php');
bu_check(strpos($upPhp, 'name="registration_type"') !== false && strpos($upPhp, 'business_address') !== false && strpos($upPhp, 'business_description') !== false, 'BusinessUpgrade.php provides Sole Proprietor No-CAC fields');
bu_check(stripos($upPhp, 'UPDATE sas_users') === false, 'BusinessUpgrade.php never updates sas_users directly');

$kybPhp = file_get_contents($root . '/DGV7.0-SAAS/bc-admin/BusinessKYB.php');
bu_check(strpos($kybPhp, "isset(\$_POST['save_kyb_policy'])") !== false && strpos($kybPhp, 'bc_validate_csrf()') !== false, 'BusinessKYB.php handles CSRF-protected save_kyb_policy');
bu_check(strpos($kybPhp, "=== 'NO-CAC-DECLARATION'") !== false, 'BusinessKYB.php guards doc streaming and AI scan against NO-CAC-DECLARATION');
bu_check(substr_count($kybPhp, 'name="review_ticket"') === 2, 'BusinessKYB.php preserves exact review_ticket count (2)');

echo "$checks Business Upgrade funding & No-CAC checks passed\n";
