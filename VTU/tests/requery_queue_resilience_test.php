<?php
/**
 * Pure unit tests for requery queue fairness, backoff, vendor rotation,
 * and missing dd-data requery adapters (VTpass / Grecians).
 * Run: php -n VTU/tests/requery_queue_resilience_test.php
 */
if (extension_loaded('curl')) {
    throw new RuntimeException('Run php -n.');
}

foreach (array('CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_SSL_VERIFYHOST','CURLOPT_SSL_VERIFYPEER','CURLOPT_FOLLOWLOCATION','CURLOPT_POST','CURLOPT_RETURNTRANSFER','CURLOPT_HTTPHEADER','CURLOPT_POSTFIELDS','CURLOPT_HTTPGET','CURLOPT_USERAGENT') as $i => $c) {
    if (!defined($c)) define($c, 100 + $i);
}
if (!defined('CURLINFO_HTTP_CODE')) define('CURLINFO_HTTP_CODE', 901);

function curl_init($url) { $GLOBALS['last_url'] = $url; return (object)array(); }
function curl_setopt($h, $k, $v) { return true; }
function curl_exec($h) { return $GLOBALS['mock_body']; }
function curl_errno($h) { return $GLOBALS['mock_errno']; }
function curl_error($h) { return $GLOBALS['mock_error']; }
function curl_getinfo($h, $k = null) { return $k === CURLINFO_HTTP_CODE ? $GLOBALS['mock_http'] : 0.01; }
function getTransaction($ref, $field) {
    if ($field === 'api_reference') return 'REQ12345';
    if ($field === 'product_unique_id') return '08012345678';
    return 'Transaction Pending | MTN DD Data';
}

$n = 0;
function rq_assert($ok, $label) {
    global $n;
    $n++;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "ok $label\n";
}

$root = dirname(__DIR__);
$worker_src = file_get_contents($root . '/DGV7.0-SAAS/cron/process_requery_queue.php');

// Extract the pure state/rotation/selection functions from process_requery_queue.php
$start_pos = strpos($worker_src, 'function bc_requery_load_state(');
$end_pos = strpos($worker_src, 'function bc_requery_process_tx(');
if ($start_pos === false || $end_pos === false || $end_pos <= $start_pos) {
    throw new RuntimeException('Could not locate fairness helper functions in process_requery_queue.php');
}
eval(substr($worker_src, $start_pos, $end_pos - $start_pos));

// 1. Vendor rotation prevents lower-id slow vendors from starving higher-id vendors.
rq_assert(bc_requery_rotate_vendors(array(1, 2, 3, 4), 0) === array(1, 2, 3, 4), 'zero cursor keeps natural order');
rq_assert(bc_requery_rotate_vendors(array(1, 2, 3, 4), 2) === array(3, 4, 1, 2), 'cursor at vendor 2 rotates 3,4 before 1,2');
rq_assert(bc_requery_rotate_vendors(array(1, 2, 3, 4), 4) === array(1, 2, 3, 4), 'cursor at last vendor wraps cleanly');

// 2. Backoff schedule keeps first 3 attempts every minute (45s avoids 1-min cron jitter skips), then backs off.
rq_assert(bc_requery_backoff_seconds(1) === 45, 'attempt 1 -> 45s');
rq_assert(bc_requery_backoff_seconds(3) === 45, 'attempt 3 -> 45s');
rq_assert(bc_requery_backoff_seconds(4) === 180, 'attempt 4 -> 180s');
rq_assert(bc_requery_backoff_seconds(7) === 600, 'attempt 7 -> 600s');
rq_assert(bc_requery_backoff_seconds(15) === 1800, 'attempt 15 -> 1800s');

// 3. New pending transaction is NEVER starved by 50+ old stuck pending rows.
$now = 1700000000;
$rows = array();
$state = array('last_vendor_id' => 0, 'tx_backoff' => array());
for ($id = 1; $id <= 60; $id++) {
    $rows[] = array('id' => $id);
    $state['tx_backoff'][(string)$id] = array(
        'attempts' => 5,
        'last_at' => $now - 60,
        'next_at' => ($id <= 55) ? ($now + 120) : ($now - 5), // 55 in backoff, 5 due
    );
}
// Brand new pending transaction at id=61 (unattempted)
$rows[] = array('id' => 61);
$selected = bc_requery_select_due_pending(array_reverse($rows), $state, $now, 50);
$selected_ids = array_map(function ($r) { return (int)$r['id']; }, $selected);
rq_assert($selected_ids[0] === 61, 'fresh unattempted pending transaction (id=61) is prioritized first');
rq_assert(count($selected_ids) === 6, '55 rows in backoff are skipped; fresh + 5 due rows run');

// Even if ALL 60 old rows are due at the same time, the fresh row still runs first within limit=10.
foreach ($state['tx_backoff'] as $k => &$entry) {
    $entry['next_at'] = $now - 10;
}
unset($entry);
$selected_cap = bc_requery_select_due_pending(array_reverse($rows), $state, $now, 10);
rq_assert((int)$selected_cap[0]['id'] === 61, 'fresh pending row beats 60 due old rows under limit=10');

// 4. Verify BC_CRON_WORKER precedes bc-connect.php include in HTTP path.
foreach (array('DGV7.0-SAAS', 'DGV7.0-NON-SAAS') as $ed) {
    $src = file_get_contents($root . '/' . $ed . '/cron/process_requery_queue.php');
    $def_pos = strpos($src, "define('BC_CRON_WORKER', true)");
    $conn_pos = strpos($src, "require_once __DIR__ . '/../func/bc-connect.php'");
    rq_assert($def_pos !== false && $conn_pos !== false && $def_pos < $conn_pos, "$ed defines BC_CRON_WORKER before bc-connect.php");
}

// 5. Verify dd-data-vtpass-com.php and dd-data-grecians-ng.php requery adapters handle verdicts safely.
foreach (array('SAAS', 'NON-SAAS') as $ed) {
    $api_detail = array('api_key' => 'pub:sec', 'api_base_url' => 'grecians.ng');
    $requery_reference = 'REF999';
    $get_api_reference_id = 'REQ12345';

    // VTpass delivered
    $GLOBALS['mock_errno'] = 0; $GLOBALS['mock_error'] = ''; $GLOBALS['mock_http'] = 200;
    $GLOBALS['mock_body'] = json_encode(array('code' => '000', 'requestId' => 'REQ12345', 'response_description' => 'TRANSACTION SUCCESSFUL'));
    include $root . '/DGV7.0-' . $ed . '/func/api-gateway/requery/dd-data-vtpass-com.php';
    rq_assert($api_response === 'successful' && $api_response_status === 1, "$ed dd-data-vtpass-com delivered");

    // VTpass timeout stays pending (never false refund)
    $GLOBALS['mock_errno'] = 28; $GLOBALS['mock_error'] = 'Operation timed out'; $GLOBALS['mock_body'] = '';
    include $root . '/DGV7.0-' . $ed . '/func/api-gateway/requery/dd-data-vtpass-com.php';
    rq_assert($api_response === 'pending' && $api_response_status === 2, "$ed dd-data-vtpass-com timeout stays pending");

    // Grecians success
    $GLOBALS['mock_errno'] = 0; $GLOBALS['mock_error'] = '';
    $GLOBALS['mock_body'] = json_encode(array('error_code' => 1986, 'data' => array('recharge_id' => 'GR1', 'text_status' => 'COMPLETED')));
    include $root . '/DGV7.0-' . $ed . '/func/api-gateway/requery/dd-data-grecians-ng.php';
    rq_assert($api_response === 'successful' && $api_response_status === 1, "$ed dd-data-grecians-ng success");
}

echo "$n requery resilience checks passed.\n";
