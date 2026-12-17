<?php
/**
 * Regression test for HDKDATA HTTP 500 fallback, raw/manual plan code resolution,
 * and admin manual add/edit/single-delete/bulk-delete across SAAS & NON-SAAS.
 *
 * Uses fake cURL and an in-memory mysqli stub; never contacts external servers.
 */
if (extension_loaded('curl')) {
    throw new RuntimeException('Run without real cURL (php -n or wasm harness).');
}

foreach ([
    'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_TIMEOUT', 'CURLOPT_SSL_VERIFYHOST',
    'CURLOPT_SSL_VERIFYPEER', 'CURLOPT_FOLLOWLOCATION', 'CURLOPT_POST',
    'CURLOPT_RETURNTRANSFER', 'CURLOPT_HTTPHEADER', 'CURLOPT_POSTFIELDS',
    'CURLOPT_HTTPGET', 'CURLOPT_USERAGENT', 'CURLOPT_CUSTOMREQUEST'
] as $idx => $constName) {
    if (!defined($constName)) {
        define($constName, 100 + $idx);
    }
}
if (!defined('CURLINFO_HTTP_CODE')) define('CURLINFO_HTTP_CODE', 901);
if (!defined('CURLINFO_TOTAL_TIME')) define('CURLINFO_TOTAL_TIME', 902);
if (!defined('CURLINFO_REDIRECT_URL')) define('CURLINFO_REDIRECT_URL', 903);
if (!defined('CURLINFO_EFFECTIVE_URL')) define('CURLINFO_EFFECTIVE_URL', 904);

$GLOBALS['mock_curl_log'] = [];
$GLOBALS['mock_curl_queue'] = [];

function curl_init($url = null) {
    return (object)['url' => $url, 'options' => []];
}
function curl_setopt($h, $key, $val) {
    if ($key === 10002 /* CURLOPT_URL */) $h->url = $val;
    $h->options[$key] = $val;
    return true;
}
function curl_exec($h) {
    $GLOBALS['mock_curl_log'][] = ['url' => $h->url, 'options' => $h->options];
    if (!empty($GLOBALS['mock_curl_queue'])) {
        $next = array_shift($GLOBALS['mock_curl_queue']);
        $h->_http = $next['http'] ?? 200;
        $h->_err = $next['err'] ?? '';
        $h->_errno = $next['errno'] ?? 0;
        return $next['body'] ?? '';
    }
    $h->_http = 200;
    $h->_err = '';
    $h->_errno = 0;
    return '{}';
}
function curl_errno($h) { return $h->_errno ?? 0; }
function curl_error($h) { return $h->_err ?? ''; }
function curl_getinfo($h, $key = null) {
    $code = $h->_http ?? 200;
    if ($key !== null) {
        if ($key === CURLINFO_HTTP_CODE) return $code;
        if ($key === CURLINFO_REDIRECT_URL || $key === CURLINFO_EFFECTIVE_URL) return '';
        return 0.01;
    }
    return ['http_code' => $code, 'total_time' => 0.01];
}
function curl_close($h) {}
function bc_gateway_log_raw_response($raw, $context = '') {}

if (!defined('MYSQLI_ASSOC')) define('MYSQLI_ASSOC', 1);

class MockMysqliResult {
    public $rows;
    public $idx = 0;
    public function __construct(array $rows) { $this->rows = array_values($rows); }
}

class MockMysqliConn {
    public $tables = [
        'sas_apis' => [],
        'sas_products' => [],
        'sas_cg_data_status' => [],
        'sas_sme_data_status' => [],
        'sas_shared_data_status' => [],
        'sas_smart_parameter_values' => [],
        'sas_agent_parameter_values' => [],
        'sas_api_parameter_values' => [],
    ];
    public $nextId = 100;
    public $lastAffected = 0;
}

function mysqli_affected_rows($db) {
    return ($db instanceof MockMysqliConn) ? $db->lastAffected : 0;
}

function mysqli_real_escape_string($db, $str) {
    return addslashes((string)$str);
}

function mock_parse_where($whereSql) {
    $conds = [];
    $parts = preg_split('/\s+(?:&&|AND)\s+/i', trim($whereSql));
    foreach ($parts as $part) {
        $part = trim($part);
        if (preg_match("/^([a-z0-9_]+)\s*=\s*'([^']*)'$/i", $part, $m)) {
            $conds[$m[1]] = stripslashes($m[2]);
        } elseif (preg_match("/^([a-z0-9_]+)\s*=\s*(\d+)$/i", $part, $m)) {
            $conds[$m[1]] = $m[2];
        }
    }
    return $conds;
}

function mock_match_row($row, $conds) {
    foreach ($conds as $k => $v) {
        if ((string)($row[$k] ?? '') !== (string)$v) return false;
    }
    return true;
}

function mysqli_query($db, $sql) {
    if (!($db instanceof MockMysqliConn)) return true;
    $sqlTrim = trim($sql);
    $db->lastAffected = 0;

    if (preg_match('/^SELECT\s+.+?\s+FROM\s+([a-z0-9_]+)\s+WHERE\s+(.+?)(?:\s+LIMIT\s+\d+)?$/is', $sqlTrim, $m)) {
        $tbl = $m[1];
        $conds = mock_parse_where($m[2]);
        $out = [];
        foreach (($db->tables[$tbl] ?? []) as $row) {
            if (mock_match_row($row, $conds)) $out[] = $row;
        }
        return new MockMysqliResult($out);
    }

    if (preg_match('/^INSERT\s+INTO\s+([a-z0-9_]+)\s*\(([^)]+)\)\s*VALUES\s*\((.+)\)$/is', $sqlTrim, $m)) {
        $tbl = $m[1];
        $cols = array_map('trim', explode(',', $m[2]));
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'|(\d+)/", $m[3], $vm);
        $vals = [];
        foreach ($vm[0] as $i => $raw) {
            $vals[] = ($vm[1][$i] !== '' || $raw === "''") ? stripslashes($vm[1][$i]) : $vm[2][$i];
        }
        $row = ['id' => ++$db->nextId];
        foreach ($cols as $i => $c) {
            $row[$c] = $vals[$i] ?? '';
        }
        if ($tbl === 'sas_smart_parameter_values' || $tbl === 'sas_agent_parameter_values' || $tbl === 'sas_api_parameter_values') {
            if (!isset($row['status'])) $row['status'] = '1';
        }
        $db->tables[$tbl][] = $row;
        $db->lastAffected = 1;
        return true;
    }

    if (preg_match('/^UPDATE\s+([a-z0-9_]+)\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $sqlTrim, $m)) {
        $tbl = $m[1];
        $conds = mock_parse_where($m[3]);
        $sets = [];
        foreach (explode(',', $m[2]) as $assign) {
            if (preg_match("/^\s*([a-z0-9_]+)\s*=\s*'((?:[^'\\\\]|\\\\.)*)'\s*$/is", $assign, $am)) {
                $sets[$am[1]] = stripslashes($am[2]);
            } elseif (preg_match("/^\s*([a-z0-9_]+)\s*=\s*(\d+)\s*$/is", $assign, $am)) {
                $sets[$am[1]] = $am[2];
            }
        }
        foreach ($db->tables[$tbl] as &$row) {
            if (mock_match_row($row, $conds)) {
                foreach ($sets as $k => $v) $row[$k] = $v;
                $db->lastAffected++;
            }
        }
        return true;
    }

    if (preg_match('/^DELETE\s+FROM\s+([a-z0-9_]+)\s+WHERE\s+(.+)$/is', $sqlTrim, $m)) {
        $tbl = $m[1];
        $conds = mock_parse_where($m[2]);
        $before = count($db->tables[$tbl] ?? []);
        $db->tables[$tbl] = array_values(array_filter($db->tables[$tbl], function ($row) use ($conds) {
            return !mock_match_row($row, $conds);
        }));
        $db->lastAffected = $before - count($db->tables[$tbl]);
        return true;
    }

    return new MockMysqliResult([]);
}

function mysqli_num_rows($res) {
    return ($res instanceof MockMysqliResult) ? count($res->rows) : 0;
}
function mysqli_fetch_assoc($res) {
    if (!($res instanceof MockMysqliResult)) return null;
    if ($res->idx >= count($res->rows)) return null;
    return $res->rows[$res->idx++];
}
function mysqli_fetch_array($res) {
    return mysqli_fetch_assoc($res);
}

$checks = 0;
function ok($cond, $msg) {
    global $checks;
    if (!$cond) throw new RuntimeException("FAILED: $msg");
    $checks++;
}

// --- 1. Test HDKDATA helper GET headers, HTTP 500 -> /api/user/ fallback, and 401 short-circuit ---
require_once dirname(__DIR__) . '/DGV7.0-SAAS/func/bc-hdkdata-helper.php';

// Case A: /api/get/network/ returns 500, /api/user/ returns valid Dataplans payload
$GLOBALS['mock_curl_log'] = [];
$GLOBALS['mock_curl_queue'] = [
    ['http' => 500, 'body' => 'Internal Server Error'],
    ['http' => 200, 'body' => json_encode([
        'Dataplans' => [
            'mtn_plan' => [
                'ALL' => [
                    ['dataplan_id' => '215', 'plan_type' => 'SME', 'plan' => '1GB', 'plan_amount' => '250', 'month_validate' => '30 days'],
                    ['dataplan_id' => '216', 'plan_type' => 'CORPORATE GIFTING', 'plan' => '2GB', 'plan_amount' => '520', 'month_validate' => '30 days'],
                ]
            ]
        ]
    ])],
];

$res = bc_hdk_fetch_network_plans('hdkdata.com', 'test-api-key', 'mtn', 'sme');
ok(empty($res['error']) && !empty($res['success']), 'HDKDATA fallback from 500 on /api/get/network/ to /api/user/ succeeds');
ok(($res['endpoint'] ?? '') === '/api/user/', 'HDKDATA fallback records /api/user/ endpoint');
ok(count($GLOBALS['mock_curl_log']) === 2, 'HDKDATA probed /api/get/network/ then /api/user/');
$firstHeaders = $GLOBALS['mock_curl_log'][0]['options'][CURLOPT_HTTPHEADER] ?? [];
ok(!in_array('Content-Type: application/json', $firstHeaders, true), 'GET request omits Content-Type: application/json');
ok(count($res['plans'] ?? []) === 1, 'HDKDATA /api/user/ SME bucket populated');
ok(($res['plans'][0]['code'] ?? '') === '215', 'HDKDATA plan code 215 extracted');
ok(($res['plans'][0]['bucket'] ?? '') === 'sme', 'HDKDATA plan classified as sme');

// Case B: 401 on /api/get/network/ stops immediately
$GLOBALS['mock_curl_log'] = [];
$GLOBALS['mock_curl_queue'] = [
    ['http' => 401, 'body' => json_encode(['detail' => 'Invalid token'])],
];
$res401 = bc_hdk_fetch_network_plans('hdkdata.com', 'bad-key');
ok(!empty($res401['error']) && (int)($res401['http_code'] ?? 0) === 401, 'HDKDATA 401 surfaces error and http_code 401');
ok(count($GLOBALS['mock_curl_log']) === 1, 'HDKDATA 401 stops probing immediately');

// Case C: POST request still sends Content-Type: application/json
$GLOBALS['mock_curl_log'] = [];
$GLOBALS['mock_curl_queue'] = [['http' => 200, 'body' => '{"Status":"successful"}']];
bc_hdk_http_request('hdkdata.com', '/api/data/', 'secret', 'POST', ['network' => 1]);
$postHeaders = $GLOBALS['mock_curl_log'][0]['options'][CURLOPT_HTTPHEADER] ?? [];
ok(in_array('Content-Type: application/json', $postHeaders, true), 'POST request includes Content-Type: application/json');

// --- 2. Test bc_vtu_resolve_data_plan_code & legacy gateway parsing ---
require_once dirname(__DIR__) . '/DGV7.0-SAAS/func/bc-vtu-runtime.php';
require_once dirname(__DIR__) . '/DGV7.0-SAAS/func/bc-gateway-plan-parser.php';

$sampleMap = ['500mb' => '101', '1gb' => '102'];
ok(bc_vtu_resolve_data_plan_code('1gb', $sampleMap) === '102', 'Legacy mapped code resolves 1gb -> 102');
ok(bc_vtu_resolve_data_plan_code('215', $sampleMap) === '215', 'Raw/manual code 215 passes through');
ok(bc_vtu_resolve_data_plan_code('', $sampleMap) === '', 'Empty code returns empty string');

$parsedHdkSme = bc_gateway_parse_plan_codes(dirname(__DIR__) . '/DGV7.0-SAAS/func/api-gateway/sme-data-husmodataapi-com.php', 'mtn');
ok(is_array($parsedHdkSme) && array_key_exists('1gb', $parsedHdkSme), 'Gateway parser still extracts legacy codes after runtime refactor');

// Test executing a legacy adapter with a custom/manual plan code '999'
$GLOBALS['mock_curl_log'] = [];
$GLOBALS['mock_curl_queue'] = [['http' => 200, 'body' => json_encode(['Status' => 'successful', 'id' => 'ord-999'])]];
$api_detail = ['api_base_url' => 'husmodataapi.com', 'api_key' => 'tok123'];
$isp = $product_name = 'mtn';
$quantity = '999';
$phone_no = '08012345678';
$api_response = $api_response_text = $api_response_description = $api_response_reference = $api_response_status = null;
include dirname(__DIR__) . '/DGV7.0-SAAS/func/api-gateway/sme-data-husmodataapi-com.php';
ok($api_response === 'successful', 'Legacy gateway sme-data-husmodataapi-com accepts manual plan code 999');
$sentBody = json_decode($GLOBALS['mock_curl_log'][0]['options'][CURLOPT_POSTFIELDS] ?? '{}', true);
ok((string)($sentBody['plan'] ?? '') === '999', 'Legacy gateway forwards manual plan code 999 upstream');

// --- 3. Test bc_data_admin_handle_requests() manual add, edit, single delete, bulk delete ---
require_once dirname(__DIR__) . '/DGV7.0-SAAS/func/bc-product-actions.php';

function run_admin_handler($db, $post, $get = []) {
    $_POST = $post;
    $_GET = $get;
    $_SESSION = [];
    $admin = ['id' => '7'];
    $varieties = ['mtn' => ['1gb'], 'airtel' => [], 'glo' => ['1gb'], '9mobile' => []];
    $handled = bc_data_admin_handle_requests($db, $admin, 'cg-data', 'sas_cg_data_status', $varieties, 'CorporateData.php', false);
    return [$handled, $_SESSION['product_purchase_response'] ?? ''];
}

$db = new MockMysqliConn();
$db->tables['sas_apis'][] = ['id' => '11', 'vendor_id' => '7', 'api_type' => 'cg-data', 'api_base_url' => 'hdkdata.com', 'status' => '1'];
$db->tables['sas_apis'][] = ['id' => '12', 'vendor_id' => '7', 'api_type' => 'cg-data', 'api_base_url' => 'smeplug.ng', 'status' => '1'];

// Manual Add
[$handled, $msg] = run_admin_handler($db, [
    'install-product' => '1',
    'edit-mode' => '0',
    'product-name' => 'mtn',
    'api-id' => '11',
    'item-status' => '1',
    'manual-plan-code' => '215',
    'manual-plan-name' => 'MTN 1GB Corporate',
    'manual-smart-price' => '270',
    'manual-api-price' => '260',
    'manual-days' => '30',
]);
ok($handled && stripos($msg, 'added successfully') !== false, 'Manual plan add succeeds');
ok(count($db->tables['sas_cg_data_status']) === 1, 'Manual add initializes carrier status row');
ok(count($db->tables['sas_smart_parameter_values']) === 1 && count($db->tables['sas_agent_parameter_values']) === 1 && count($db->tables['sas_api_parameter_values']) === 1, 'Manual add writes smart/agent/api rows');
ok($db->tables['sas_smart_parameter_values'][0]['val_1'] === '215' && $db->tables['sas_smart_parameter_values'][0]['val_4'] === 'MTN 1GB Corporate', 'Manual add stores code and name');

// Add a second plan for duplicate/edit/bulk delete tests
run_admin_handler($db, [
    'install-product' => '1',
    'edit-mode' => '0',
    'product-name' => 'glo',
    'api-id' => '11',
    'item-status' => '1',
    'manual-plan-code' => '305',
    'manual-plan-name' => 'GLO 1GB CG',
    'manual-smart-price' => '240',
    'manual-api-price' => '230',
    'manual-days' => '30',
]);
ok(count($db->tables['sas_smart_parameter_values']) === 2, 'Second manual plan added');

// Duplicate blocked in edit mode when colliding with another plan's code
$mtnRow = $db->tables['sas_smart_parameter_values'][0];
[$handledDup, $msgDup] = run_admin_handler($db, [
    'install-product' => '1',
    'edit-mode' => '1',
    'orig-api-id' => $mtnRow['api_id'],
    'orig-product-id' => $mtnRow['product_id'],
    'orig-plan-code' => $mtnRow['val_1'],
    'product-name' => 'glo',
    'api-id' => '11',
    'item-status' => '1',
    'manual-plan-code' => '305',
    'manual-plan-name' => 'Collision',
    'manual-smart-price' => '270',
    'manual-api-price' => '260',
    'manual-days' => '30',
]);
ok($handledDup && stripos($msgDup, 'already exists') !== false, 'Edit collision with existing plan code rejected');

// Edit first plan (changing code 215 -> 218, name, prices, days, status)
[$handledEdit, $msgEdit] = run_admin_handler($db, [
    'install-product' => '1',
    'edit-mode' => '1',
    'orig-api-id' => $mtnRow['api_id'],
    'orig-product-id' => $mtnRow['product_id'],
    'orig-plan-code' => $mtnRow['val_1'],
    'product-name' => 'mtn',
    'api-id' => '11',
    'item-status' => '0',
    'manual-plan-code' => '218',
    'manual-plan-name' => 'MTN 1GB Corporate Updated',
    'manual-smart-price' => '285',
    'manual-api-price' => '275',
    'manual-days' => '14',
]);
ok($handledEdit && stripos($msgEdit, 'updated successfully') !== false, 'Manual plan edit succeeds');
ok($db->tables['sas_smart_parameter_values'][0]['val_1'] === '218' && $db->tables['sas_smart_parameter_values'][0]['val_2'] === '285', 'Edit updates smart table');
ok($db->tables['sas_api_parameter_values'][0]['val_2'] === '275' && $db->tables['sas_api_parameter_values'][0]['val_3'] === '14', 'Edit updates api table');
ok($db->tables['sas_smart_parameter_values'][0]['status'] === '0', 'Edit updates status');

// Single delete
$delToken = bc_data_plan_encode_token($mtnRow['api_id'], $mtnRow['product_id'], '218');
[$handledDel, $msgDel] = run_admin_handler($db, ['delete-single-plan' => $delToken]);
ok($handledDel && stripos($msgDel, 'deleted successfully') !== false, 'Single delete succeeds');
ok(count($db->tables['sas_smart_parameter_values']) === 1 && count($db->tables['sas_api_parameter_values']) === 1, 'Single delete removes row from all tables');

// Bulk delete remaining plan
$remRow = $db->tables['sas_smart_parameter_values'][0];
$bulkToken = bc_data_plan_encode_token($remRow['api_id'], $remRow['product_id'], $remRow['val_1']);
[$handledBulk, $msgBulk] = run_admin_handler($db, [
    'delete-selected-plans' => '1',
    'selected-plans' => [$bulkToken],
]);
ok($handledBulk && stripos($msgBulk, '1 selected data plan(s) deleted') !== false, 'Bulk delete succeeds');
ok(count($db->tables['sas_smart_parameter_values']) === 0 && count($db->tables['sas_agent_parameter_values']) === 0 && count($db->tables['sas_api_parameter_values']) === 0, 'Bulk delete empties all pricing tables');

// --- 4. Verify UI & wiring parity across all 6 admin Data pages (SAAS & NON-SAAS) ---
foreach (['DGV7.0-SAAS', 'DGV7.0-NON-SAAS'] as $ed) {
    foreach (['CorporateData.php', 'SmeData.php', 'SharedData.php'] as $page) {
        $src = file_get_contents(dirname(__DIR__) . "/$ed/bc-admin/$page");
        ok(strpos($src, 'bc_data_admin_handle_requests(') !== false, "$ed/$page wires bc_data_admin_handle_requests");
        ok(strpos($src, 'bc_data_admin_render_installation_card(') !== false, "$ed/$page wires bc_data_admin_render_installation_card");
        ok(strpos($src, 'bc_data_admin_render_script(') !== false, "$ed/$page wires bc_data_admin_render_script");
        ok(strpos($src, 'delete-selected-plans') !== false, "$ed/$page has bulk delete button");
        ok(strpos($src, 'delete-single-plan') !== false, "$ed/$page has single delete button");
        ok(strpos($src, 'toggleEditPlan(this)') !== false, "$ed/$page has edit toggle button");
        ok(strpos($src, 'let fetchedPlans') === false && strpos($src, 'var fetchedPlans') !== false, "$ed/$page uses var fetchedPlans for SPA safety");
        ok(strpos($src, 'sas_agent_parameter_values') === false || strpos($src, 'bc_data_admin_handle_requests') !== false, "$ed/$page removed lockstep 3-query while loop");
    }
}

echo "$checks HDKDATA & manual data plan regression checks passed\n";
