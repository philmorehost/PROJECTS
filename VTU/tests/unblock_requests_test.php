<?php
/**
 * End-to-end regression test for bc-spadmin/UnblockRequests.php:
 *  - Verifies POST sec33_action=unblock-all with sec33_id=0 executes global unblock
 *    (previously intercepted by the single-request handler when sec33_id=0 was set).
 *  - Verifies POST sec33_action=approve and reject execute single-request handlers.
 *  - Verifies bare GET ?action=unblock-all or ?action=approve&id=1 are blocked.
 *  - Verifies HTML validity of the UNBLOCK ALL AT ONCE button (<button>...</button>).
 */

$root = dirname(__DIR__);
$file = $root . '/DGV7.0-SAAS/bc-spadmin/UnblockRequests.php';
$src = file_get_contents($file);

$checks = 0;
function ub_chk($cond, $label) {
    global $checks;
    $checks++;
    if (!$cond) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS $label\n";
}

// 1. PHP syntax & HTML button check
token_get_all($src, TOKEN_PARSE);
$checks++;
ub_chk(strpos($src, 'UNBLOCK ALL AT ONCE') !== false, 'UNBLOCK ALL AT ONCE button exists');
ub_chk(preg_match('/<button\b[^>]*onclick="sec33UbAction\(\'unblock-all\'[^>]*>.*?UNBLOCK ALL AT ONCE\s*<\/button>/s', $src) === 1,
    'UNBLOCK ALL AT ONCE uses matching <button>...</button> tags');
ub_chk(strpos($src, "in_array(\$_GET[\"action\"], array('approve', 'reject'), true)") !== false,
    'single-request handler only accepts approve/reject');

// 2. Extract pre-HTML request handler and execute all branches against a mock DB
$htmlStart = strpos($src, '<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");');
ub_chk($htmlStart !== false, 'located HTML boundary in UnblockRequests.php');

$handlerCode = substr($src, 0, $htmlStart);
$handlerCode = preg_replace('/^<\?php\s*/', '', $handlerCode);
$handlerCode = str_replace("require_once __DIR__ . '/../func/bc-secure-session.php';", '', $handlerCode);
$handlerCode = str_replace("bc_secure_session_start();", '', $handlerCode);
$handlerCode = str_replace('include("../func/bc-spadmin-config.php");', '', $handlerCode);
$handlerCode = str_replace("require_once __DIR__.'/../func/bc-admin-inline-otp.php';", '', $handlerCode);
$handlerCode = str_replace("bc_admin_inline_otp_dispatch(\$get_logged_spadmin_details,true,'unblock_decision');", '', $handlerCode);
// Replace header()+exit() with a return/marker so we can assert outcomes in-process
$handlerCode = preg_replace('/header\("Location: UnblockRequests\.php"\);\s*exit\(\);/', '$GLOBALS["__ub_redirected"] = true; return;', $handlerCode);

if (!class_exists('mysqli', false)) { class mysqli {} }
class UbMockResult {
    public $rows;
    public $idx = 0;
    public function __construct($r) { $this->rows = $r; }
}
$GLOBALS['connection_server'] = new mysqli();
$GLOBALS['__ub_queries'] = array();
$GLOBALS['__ub_req_row'] = array('id' => 7, 'ip_address' => '198.51.100.2', 'username' => 'jdoe', 'vendor_id' => 3);

if (!function_exists('mysqli_query')) {
    function mysqli_query($c, $q) {
        $GLOBALS['__ub_queries'][] = $q;
        if (stripos($q, 'FROM sas_unblock_requests WHERE id=') !== false) {
            return new UbMockResult($GLOBALS['__ub_req_row'] ? array($GLOBALS['__ub_req_row']) : array());
        }
        return new UbMockResult(array());
    }
    function mysqli_fetch_assoc($r) { return ($r && isset($r->rows[$r->idx])) ? $r->rows[$r->idx++] : null; }
}

function bc_validate_csrf() {}
function bc_stepup_spadmin_verify($actor, $input, $ctx) {
    $GLOBALS['__ub_verified_ctx'][] = $ctx;
    return $GLOBALS['__ub_verify_err'] ?? '';
}
function bc_sec_audit($vid, $role, $actor, $action, $target, $meta) {
    $GLOBALS['__ub_audits'][] = array($action, $target);
}

$runHandler = function (string $method, array $post, array $get) use ($handlerCode) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = $post;
    $_GET = $get;
    $_SESSION = array();
    $GLOBALS['__ub_queries'] = array();
    $GLOBALS['__ub_audits'] = array();
    $GLOBALS['__ub_redirected'] = false;
    $GLOBALS['__ub_verify_err'] = '';
    $get_logged_spadmin_details = array('id' => 1, 'email' => 'root@example.test');
    $connection_server = $GLOBALS['connection_server'];
    eval($handlerCode);
    return array(
        'flash' => $_SESSION['product_purchase_response'] ?? '',
        'queries' => $GLOBALS['__ub_queries'],
        'audits' => $GLOBALS['__ub_audits'],
        'redirected' => $GLOBALS['__ub_redirected'],
    );
};

// 2a. POST sec33_action=unblock-all with sec33_id=0 (exact modal form submission)
$resAll = $runHandler('POST', array('sec33_action' => 'unblock-all', 'sec33_id' => '0', 'sec_pin' => '1234', 'sec_factor' => '654321'), array());
ub_chk($resAll['redirected'] === true, 'unblock-all redirects after running');
ub_chk(strpos($resAll['flash'], 'GLOBAL UNBLOCK:') !== false, 'unblock-all sets GLOBAL UNBLOCK flash (was previously swallowed by sec33_id=0)');
ub_chk(in_array(array('unblock_all', 'platform'), $resAll['audits'], true), 'unblock-all records unblock_all audit');
$qJoined = implode("\n", $resAll['queries']);
ub_chk(strpos($qJoined, 'DELETE FROM sas_blocked_ips') !== false, 'unblock-all clears sas_blocked_ips');
ub_chk(strpos($qJoined, 'DELETE FROM sas_blocked_accounts') !== false, 'unblock-all clears sas_blocked_accounts');
ub_chk(strpos($qJoined, 'UPDATE sas_users SET status=1, is_blocked=0') !== false, 'unblock-all clears sas_users locks');
ub_chk(strpos($qJoined, 'UPDATE sas_vendors SET status=1, is_blocked=0') !== false, 'unblock-all clears sas_vendors locks');
ub_chk(strpos($qJoined, 'UPDATE sas_super_admin SET is_blocked=0') !== false, 'unblock-all clears sas_super_admin locks');
ub_chk(strpos($qJoined, "UPDATE sas_unblock_requests SET status='approved' WHERE status='pending'") !== false, 'unblock-all marks pending requests approved');

// 2b. POST sec33_action=approve with sec33_id=7 still approves individual request
$resApp = $runHandler('POST', array('sec33_action' => 'approve', 'sec33_id' => '7', 'sec_pin' => '1234', 'sec_factor' => '654321'), array());
ub_chk(strpos($resApp['flash'], 'Request Approved') !== false, 'individual approve still works');
ub_chk(in_array(array('unblock_approve', 'request#7'), $resApp['audits'], true), 'individual approve audits request#7');

// 2c. POST sec33_action=reject with sec33_id=7 still rejects individual request
$resRej = $runHandler('POST', array('sec33_action' => 'reject', 'sec33_id' => '7', 'sec_pin' => '1234'), array());
ub_chk(strpos($resRej['flash'], 'Request Rejected') !== false, 'individual reject still works');

// 2d. Bare GET requests are still blocked
$resGetAll = $runHandler('GET', array(), array('action' => 'unblock-all'));
ub_chk(stripos($resGetAll['flash'], 'Error:') !== false && empty($resGetAll['queries']), 'bare GET ?action=unblock-all is blocked with no SQL executed');

$resGetApp = $runHandler('GET', array(), array('action' => 'approve', 'id' => '7'));
ub_chk(stripos($resGetApp['flash'], 'Error:') !== false && empty($resGetApp['queries']), 'bare GET ?action=approve&id=7 is blocked with no SQL executed');

echo "unblock_requests_test: $checks checks passed\n";
