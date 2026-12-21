<?php
// Diagnostics are CLI-only and intentionally run before loading application config.
if (PHP_SAPI === 'cli') {
    $runtime_ok = PHP_VERSION_ID >= 80200 && extension_loaded('mysqli') && extension_loaded('curl');
    if (in_array('--check', $argv ?? array(), true)) {
        $dir = __DIR__ . '/../logs';
        $directory_ok = is_dir($dir) || @mkdir($dir, 0750, true);
        $probe = $directory_ok && is_writable($dir) ? @tempnam($dir, '.requery-check-') : false;
        $log_ok = $probe !== false;
        if ($probe !== false) @unlink($probe);
        echo json_encode(array('sapi' => PHP_SAPI, 'php_version' => PHP_VERSION,
            'mysqli' => extension_loaded('mysqli'), 'curl' => extension_loaded('curl'),
            'logs_writable' => $log_ok, 'database_checked' => false,
            'provider_requests' => 0, 'ready' => $runtime_ok && $log_ok), JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit($runtime_ok && $log_ok ? 0 : 2);
    }
    if (!$runtime_ok) {
        fwrite(STDERR, "Requery needs PHP CLI 8.2+ with mysqli and curl. Use /bin/sh cron/run_requery_queue.sh --check. No work performed.\n");
        exit(2);
    }
}

// §35: cron endpoints must never be web-invokable — CLI, or the cron secret
// (same bc_get_or_create_cron_secret() pattern as process_mail_queue.php).
// Without this, anyone could trigger provider deactivation, AI mailings and
// report generation — and their cost — with one anonymous GET.
if (!defined('BC_CRON_WORKER')) {
    define('BC_CRON_WORKER', true);
}
$_SESSION = array(); // Clear any session before bc-connect guards run.

if (PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/../func/bc-connect.php';
    $bc_cron_given = (string)($_GET['key'] ?? '');
    if (!function_exists('bc_get_or_create_cron_secret') || $bc_cron_given === '' || !hash_equals(bc_get_or_create_cron_secret($connection_server), $bc_cron_given)) {
        error_log('[REQUERY_CRON] Blocked non-CLI request without valid cron key (SAPI=' . PHP_SAPI . ')');
        http_response_code(403);
        exit('Forbidden');
    }
    unset($bc_cron_given);
    $_SESSION = array();
}

/**
 * Cron: Background Requery Processor (multi-tenant)
 *
 * Re-queries every vendor's pending (status=2) transactions so "stuck" purchases
 * (e.g. a network timeout mid top-up) get resolved to success/failed and users are
 * charged or refunded automatically. Runs server-side ONCE for ALL vendors — unlike
 * the legacy HTTP `automated-cron-requery.php`, which only processed whichever vendor
 * the request host resolved to (so it had to be configured per-vendor).
 *
 * Schedule: every 1 minute. Overlap-protected via flock; bounded runtime so a stuck
 * run can't block the next invocation forever.
 */

define('WEB_ROOT', realpath(__DIR__ . "/../web"));
$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . "/..");
$_SESSION = array(); // No HTTP session in CLI; reused includes touch $_SESSION defensively.

// Ensure the log/lock directory exists when the cron is run before the web app
// has created it.  Previously fopen() failed and the worker exited quietly.
$log_dir = __DIR__ . "/../logs";
if (!is_dir($log_dir)) {
    @mkdir($log_dir, 0750, true);
}
$report_file = $log_dir . "/requery_queue_report.log";
$run_id = date('YmdHis') . '-' . bin2hex(random_bytes(4));

function bc_requery_report_safe_text($value, $secrets = array())
{
    $text = trim((string)$value);
    foreach ($secrets as $secret) {
        if ((string)$secret !== '') $text = str_replace((string)$secret, '[REDACTED]', $text);
    }
    $text = preg_replace('/((?:api[_-]?key|access[_-]?token|token|secret|password|authorization|account[_-]?number|msisdn|phone|email)["\']?\s*[:=]\s*["\']?)[^,}\s"&\']+/i', '$1[REDACTED]', $text);
    $text = preg_replace('/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i', '[EMAIL]', $text);
    $text = preg_replace('/(?<!\d)\d{7,}(?!\d)/', '[NUMBER]', $text);
    $text = preg_replace('/[\r\n\t]+/', ' ', $text);
    return substr($text, 0, 500);
}

function bc_requery_report_sanitize_value($value)
{
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = bc_requery_report_sanitize_value($item);
        }
        return $value;
    }
    return is_string($value) ? bc_requery_report_safe_text($value) : $value;
}

function bc_requery_queue_log($event, $details = array())
{
    global $report_file, $run_id;
    $details = bc_requery_report_sanitize_value($details);
    $record = array_merge(array(
        'time' => date('c'),
        'run_id' => $run_id,
        'event' => $event
    ), $details);
    $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $report_lock = @fopen($report_file . '.lock', 'c');
    if ($line === false || !$report_lock || !flock($report_lock, LOCK_EX)) {
        fwrite(STDERR, "Unable to write requery report at $report_file\n");
        if ($report_lock) fclose($report_lock);
        return;
    }

    $max_report_bytes = 5 * 1024 * 1024;
    $backup_file = $report_file . '.1';
    clearstatcache(true, $report_file);
    if (is_file($report_file) && @filesize($report_file) >= $max_report_bytes) {
        if (file_exists($backup_file) && !@unlink($backup_file)) {
            fwrite(STDERR, "Unable to rotate requery report backup at $backup_file\n");
        } elseif (!@rename($report_file, $backup_file)) {
            fwrite(STDERR, "Unable to rotate requery report at $report_file\n");
        }
    }

    if (@file_put_contents($report_file, $line . PHP_EOL, FILE_APPEND) === false) {
        fwrite(STDERR, "Unable to write requery report at $report_file\n");
    } else {
        @chmod($report_file, 0640);
    }
    flock($report_lock, LOCK_UN);
    fclose($report_lock);
}

if (is_dir($log_dir) && !file_exists($log_dir . "/.htaccess")) {
    @file_put_contents($log_dir . "/.htaccess", "Order deny,allow\nDeny from all\n");
}

bc_requery_queue_log('run_started', array(
    'php_version' => PHP_VERSION,
    'script' => basename(__FILE__),
    'time_budget_seconds' => 50,
    'per_vendor_limit' => 50
));

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
        bc_requery_queue_log('fatal_error', array(
            'message' => bc_requery_report_safe_text($error['message']),
            'file' => basename($error['file']),
            'line' => (int)$error['line']
        ));
    }
});

include_once(__DIR__ . "/../func/bc-connect.php");

if (!$connection_server) {
    bc_requery_queue_log('database_connection_failed', array(
        'database_error' => bc_requery_report_safe_text(function_exists('mysqli_connect_error') ? mysqli_connect_error() : '')
    ));
    fwrite(STDERR, "DB connection failed.\n");
    exit(1);
}

// ─── Overlap protection ──────────────────────────────────────────────────────
$lock_file = __DIR__ . "/../logs/requery_queue.lock";
$lock_handle = @fopen($lock_file, 'c');
if (!$lock_handle) {
    bc_requery_queue_log('lock_file_open_failed', array('path' => basename($lock_file), 'reason' => 'Lock file is not writable.'));
    fwrite(STDERR, "Could not open requery lock file: $lock_file\n");
    exit(1);
}
if (!flock($lock_handle, LOCK_EX | LOCK_NB)) {
    bc_requery_queue_log('lock_unavailable', array('reason' => 'Another requery run is already in progress.'));
    fclose($lock_handle);
    echo "Another requery run is already in progress. Exiting.\n";
    exit(0);
}

function bc_requery_load_state($state_file)
{
    $default = array(
        'last_vendor_id' => 0,
        'tx_backoff' => array(),
        'recheck_next' => array(),
        'hdk_sync_next' => array(),
        'hdk_acct_backoff' => array(),
    );
    $raw = @file_get_contents($state_file);
    if (!is_string($raw) || $raw === '') return $default;
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) return $default;
    return array(
        'last_vendor_id' => (int)($decoded['last_vendor_id'] ?? 0),
        'tx_backoff' => is_array($decoded['tx_backoff'] ?? null) ? $decoded['tx_backoff'] : array(),
        'recheck_next' => is_array($decoded['recheck_next'] ?? null) ? $decoded['recheck_next'] : array(),
        'hdk_sync_next' => is_array($decoded['hdk_sync_next'] ?? null) ? $decoded['hdk_sync_next'] : array(),
        'hdk_acct_backoff' => is_array($decoded['hdk_acct_backoff'] ?? null) ? $decoded['hdk_acct_backoff'] : array(),
    );
}

function bc_requery_save_state($state_file, $state, $now = null)
{
    $now = $now ?? time();
    $backoff = is_array($state['tx_backoff'] ?? null) ? $state['tx_backoff'] : array();
    $cutoff = $now - (7 * 86400);
    foreach ($backoff as $k => $entry) {
        if (!is_array($entry) || (int)($entry['last_at'] ?? 0) < $cutoff) {
            unset($backoff[$k]);
        }
    }
    if (count($backoff) > 5000) {
        uasort($backoff, function ($a, $b) {
            return (int)($b['last_at'] ?? 0) <=> (int)($a['last_at'] ?? 0);
        });
        $backoff = array_slice($backoff, 0, 5000, true);
    }
    $state['tx_backoff'] = $backoff;

    $prune_cutoff = $now - 86400;
    foreach (array('recheck_next', 'hdk_sync_next') as $ts_map_key) {
        $map = is_array($state[$ts_map_key] ?? null) ? $state[$ts_map_key] : array();
        foreach ($map as $k => $ts) {
            if ((int)$ts < $prune_cutoff) {
                unset($map[$k]);
            }
        }
        if (count($map) > 5000) {
            arsort($map, SORT_NUMERIC);
            $map = array_slice($map, 0, 5000, true);
        }
        $state[$ts_map_key] = $map;
    }

    $acct_backoff = is_array($state['hdk_acct_backoff'] ?? null) ? $state['hdk_acct_backoff'] : array();
    foreach ($acct_backoff as $k => $entry) {
        if (!is_array($entry) || (int)($entry['last_at'] ?? 0) < $cutoff) {
            unset($acct_backoff[$k]);
        }
    }
    $state['hdk_acct_backoff'] = $acct_backoff;

    @file_put_contents($state_file, json_encode($state), LOCK_EX);
}

function bc_hdk_feed_backoff_seconds($attempts, $http_code)
{
    $attempts = (int)$attempts;
    $http_code = (int)$http_code;
    if (in_array($http_code, array(401, 403), true)) {
        if ($attempts <= 1) return 900;
        if ($attempts === 2) return 3600;
        return 21600;
    }
    if ($attempts <= 1) return 180;
    if ($attempts === 2) return 300;
    return 900;
}

function bc_requery_backoff_seconds($attempts)
{
    $attempts = (int)$attempts;
    if ($attempts <= 3) return 45;
    if ($attempts <= 6) return 180;
    if ($attempts <= 12) return 600;
    return 1800;
}

function bc_requery_rotate_vendors($vendor_ids, $last_vendor_id)
{
    $last_vendor_id = (int)$last_vendor_id;
    if ($last_vendor_id <= 0 || count($vendor_ids) <= 1) return $vendor_ids;
    $after = array();
    $before = array();
    foreach ($vendor_ids as $vid) {
        if ((int)$vid > $last_vendor_id) {
            $after[] = (int)$vid;
        } else {
            $before[] = (int)$vid;
        }
    }
    return array_merge($after, $before);
}

function bc_requery_select_due_pending($rows, $state, $now, $limit)
{
    $tx_backoff = $state['tx_backoff'] ?? array();
    $due = array();
    foreach ($rows as $row) {
        $id_key = (string)(int)($row['id'] ?? 0);
        $entry = $tx_backoff[$id_key] ?? null;
        $attempts = is_array($entry) ? (int)($entry['attempts'] ?? 0) : 0;
        $last_at = is_array($entry) ? (int)($entry['last_at'] ?? 0) : 0;
        $next_at = is_array($entry) ? (int)($entry['next_at'] ?? 0) : 0;
        if ($next_at <= $now) {
            $due[] = array(
                'row' => $row,
                'attempts' => $attempts,
                'last_at' => $last_at,
                'id' => (int)($row['id'] ?? 0),
            );
        }
    }
    usort($due, function ($a, $b) {
        // Fresh, unattempted pending rows always run before previously retried stuck rows.
        $a_fresh = ($a['attempts'] === 0) ? 0 : 1;
        $b_fresh = ($b['attempts'] === 0) ? 0 : 1;
        if ($a_fresh !== $b_fresh) return $a_fresh <=> $b_fresh;
        if ($a['last_at'] !== $b['last_at']) return $a['last_at'] <=> $b['last_at'];
        return $b['id'] <=> $a['id'];
    });
    $selected = array();
    foreach (array_slice($due, 0, $limit) as $item) {
        $selected[] = $item['row'];
    }
    return $selected;
}

function bc_requery_process_tx($connection_server, $vendor_id, $tx, &$skipped_inactive_users, &$no_response_count, &$total_processed)
{
    // Reconstruct the exact context web/func/requery-transaction.php expects.
    $_SESSION["user_session"] = $tx["username"];
    $user_query = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vendor_id' AND username='" . mysqli_real_escape_string($connection_server, $tx['username']) . "' LIMIT 1");
    if (!$user_query) {
        bc_requery_queue_log('user_lookup_failed', array(
            'vendor_id' => $vendor_id,
            'transaction_id' => (int)$tx['id'],
            'reference' => (string)$tx['reference'],
            'database_error' => bc_requery_report_safe_text(mysqli_error($connection_server))
        ));
        return null;
    }
    $get_logged_user_details = mysqli_fetch_assoc($user_query);
    $GLOBALS['get_logged_user_details'] = $get_logged_user_details;

    if (!$get_logged_user_details || $get_logged_user_details["status"] != "1") {
        $skipped_inactive_users++;
        bc_requery_queue_log('transaction_skipped_user_missing_or_inactive', array(
            'vendor_id' => $vendor_id,
            'transaction_id' => (int)$tx['id'],
            'reference' => (string)$tx['reference'],
            'user_found' => (bool)$get_logged_user_details,
            'user_status' => $get_logged_user_details['status'] ?? null
        ));
        return null;
    }

    $purchase_method = "cron_job";
    $action_function = 2;
    $cron_job_requery_reference = $tx["reference"];
    $json_response_encode = null;

    // Count the bounded late-reversal recheck of an already-successful purchase so each
    // transaction is only re-verified a few times instead of on every run.
    if ((string)$tx["status"] === "1") {
        mysqli_query($connection_server, "UPDATE sas_transactions SET requery_count = requery_count + 1 WHERE id='" . (int)$tx["id"] . "'");
    }

    set_error_handler(function ($severity, $message, $file, $line) use ($vendor_id, $tx) {
        if (!(error_reporting() & $severity)) return false;
        bc_requery_queue_log('php_warning_during_requery', array(
            'vendor_id' => $vendor_id,
            'transaction_id' => (int)$tx['id'],
            'reference' => (string)$tx['reference'],
            'severity' => $severity,
            'message' => bc_requery_report_safe_text($message),
            'file' => basename($file),
            'line' => (int)$line
        ));
        return false;
    });
    try {
        include(WEB_ROOT . "/func/requery-transaction.php");
    } catch (Throwable $error) {
        bc_requery_queue_log('requery_exception', array(
            'vendor_id' => $vendor_id,
            'transaction_id' => (int)$tx['id'],
            'reference' => (string)$tx['reference'],
            'error_class' => get_class($error),
            'message' => bc_requery_report_safe_text($error->getMessage()),
            'file' => basename($error->getFile()),
            'line' => (int)$error->getLine()
        ));
    } finally {
        restore_error_handler();
    }

    $response = json_decode((string)$json_response_encode, true);
    if (empty($json_response_encode)) {
        $no_response_count++;
        bc_requery_queue_log('requery_produced_no_response', array(
            'vendor_id' => $vendor_id,
            'transaction_id' => (int)$tx['id'],
            'reference' => (string)$tx['reference'],
            'original_status' => (string)$tx['status'],
            'api_id' => (int)$tx['api_id'],
            'response_state' => $api_response ?? null
        ));
        fwrite(STDERR, "Requery produced no response for reference " . $tx["reference"] . " (provider/API configuration or worker error).\n");
    }
    $current_status_query = mysqli_query($connection_server, "SELECT status, description FROM sas_transactions WHERE id='" . (int)$tx['id'] . "' LIMIT 1");
    $current_transaction = $current_status_query ? mysqli_fetch_assoc($current_status_query) : null;
    $status_after = $current_transaction['status'] ?? null;
    bc_requery_queue_log('transaction_processed', array(
        'vendor_id' => $vendor_id,
        'transaction_id' => (int)$tx['id'],
        'reference' => (string)$tx['reference'],
        'api_id' => (int)$tx['api_id'],
        'original_status' => (string)$tx['status'],
        'requery_outcome' => $response['status'] ?? ($api_response ?? 'no-response'),
        'response_description' => bc_requery_report_safe_text($response['response_desc'] ?? $response['desc'] ?? $api_response_description ?? ''),
        'database_status_after' => $status_after,
        'database_description_after' => bc_requery_report_safe_text($current_transaction['description'] ?? '')
    ));
    $total_processed++;
    return $status_after;
}

$start_time = microtime(true);
$time_budget_seconds = 50;
$per_vendor_limit = 50;
$total_processed = 0;
$total_candidates = 0;
$skipped_inactive_users = 0;
$no_response_count = 0;
$vendor_count = 0;

$state_file = $log_dir . "/requery_queue_state.json";
$queue_state = bc_requery_load_state($state_file);

// All active vendors — each tenant's own pending transactions are processed in turn.
$vendors = mysqli_query($connection_server, "SELECT id FROM sas_vendors WHERE status=1 ORDER BY id");
if (!$vendors) {
    bc_requery_queue_log('vendor_list_query_failed', array('database_error' => bc_requery_report_safe_text(mysqli_error($connection_server))));
    fwrite(STDERR, "Failed to read vendor list: " . mysqli_error($connection_server) . "\n");
    flock($lock_handle, LOCK_UN);
    fclose($lock_handle);
    exit(1);
}

$vendor_ids = array();
while ($vendor = mysqli_fetch_assoc($vendors)) {
    $vid = (int)$vendor['id'];
    if ($vid > 0) $vendor_ids[] = $vid;
}
$ordered_vendors = bc_requery_rotate_vendors($vendor_ids, $queue_state['last_vendor_id']);
$vendor_count = count($ordered_vendors);

// Check requery_count column once per run.
$requery_count_column = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_transactions LIKE 'requery_count'");
$has_requery_count = ($requery_count_column && mysqli_num_rows($requery_count_column) > 0);
if (!$requery_count_column) {
    bc_requery_queue_log('requery_count_check_failed', array(
        'database_error' => bc_requery_report_safe_text(mysqli_error($connection_server)),
        'note' => 'Pending status=2 transactions will still be selected; recent-success rechecks are disabled for this run.'
    ));
} elseif (!$has_requery_count) {
    bc_requery_queue_log('requery_count_column_missing', array(
        'note' => 'Pending status=2 transactions will still be selected; recent-success rechecks are disabled.'
    ));
}

// Pass 1 (Priority): process pending status='2' transactions across ALL active vendors
// before any status='1' late-reversal rechecks so one tenant's completed traffic can never
// burn the time budget and starve another tenant's pending orders.
$budget_exhausted_in_pass1 = false;
$multi_vendor = ($vendor_count > 1);
$pass1_per_vendor_limit = $multi_vendor ? min($per_vendor_limit, 25) : $per_vendor_limit;
$pass1_vendor_slice = $multi_vendor ? 20 : $time_budget_seconds;

foreach ($ordered_vendors as $vendor_id) {
    if ((microtime(true) - $start_time) >= $time_budget_seconds) {
        $budget_exhausted_in_pass1 = true;
        break;
    }

    // Pin the vendor context so resolveVendorID()/chargeOtherUser() inside the included
    // requery logic hit THIS vendor — same mechanism process_bulk_queue.php uses.
    $GLOBALS['vendor_id'] = $vendor_id;
    resolveVendorID(true);

    // Wallet-funding rows have api_id=0 and are settled by payment callbacks,
    // not by a VTU provider requery.
    $pending_q = mysqli_query($connection_server, "SELECT * FROM sas_transactions WHERE vendor_id='$vendor_id' AND status='2' AND api_id > 0 ORDER BY (status='2') DESC, id DESC LIMIT 250");
    if (!$pending_q) {
        $database_error = bc_requery_report_safe_text(mysqli_error($connection_server));
        bc_requery_queue_log('transaction_queue_query_failed', array('vendor_id' => $vendor_id, 'pass' => 'pending_status_2', 'database_error' => $database_error));
        fwrite(STDERR, "Failed to select requery queue for vendor $vendor_id: " . mysqli_error($connection_server) . "\n");
        continue;
    }

    $candidate_rows = array();
    while ($row = mysqli_fetch_assoc($pending_q)) {
        $candidate_rows[] = $row;
    }
    $due_rows = bc_requery_select_due_pending($candidate_rows, $queue_state, time(), $pass1_per_vendor_limit);
    $vendor_candidates = count($due_rows);
    if ($vendor_candidates === 0) continue;

    $total_candidates += $vendor_candidates;
    bc_requery_queue_log('vendor_queue_loaded', array('vendor_id' => $vendor_id, 'pass' => 'pending_status_2', 'transactions' => $vendor_candidates, 'total_pending_scanned' => count($candidate_rows)));

    $vendor_start = microtime(true);
    foreach ($due_rows as $tx) {
        if ((microtime(true) - $start_time) >= $time_budget_seconds) {
            $queue_state['last_vendor_id'] = $vendor_id;
            $budget_exhausted_in_pass1 = true;
            break 2;
        }
        if ($multi_vendor && (microtime(true) - $vendor_start) >= $pass1_vendor_slice) {
            $queue_state['last_vendor_id'] = $vendor_id;
            bc_requery_queue_log('vendor_slice_yielded', array('vendor_id' => $vendor_id, 'slice_seconds' => $pass1_vendor_slice));
            break;
        }

        $status_after = bc_requery_process_tx($connection_server, $vendor_id, $tx, $skipped_inactive_users, $no_response_count, $total_processed);
        $tx_id_key = (string)(int)$tx['id'];
        $now_ts = time();
        if ($status_after === null || (string)$status_after === '2') {
            $prev_attempts = (int)($queue_state['tx_backoff'][$tx_id_key]['attempts'] ?? 0);
            $attempts = $prev_attempts + 1;
            $queue_state['tx_backoff'][$tx_id_key] = array(
                'attempts' => $attempts,
                'last_at' => $now_ts,
                'next_at' => $now_ts + bc_requery_backoff_seconds($attempts),
            );
        } else {
            unset($queue_state['tx_backoff'][$tx_id_key]);
        }
    }
    $queue_state['last_vendor_id'] = $vendor_id;
}

if (!$budget_exhausted_in_pass1) {
    $queue_state['last_vendor_id'] = 0;
}

require_once __DIR__ . '/../func/bc-hdkdata-helper.php';

function bc_hdk_sync_vendor_transactions($connection_server, $vendor_id, &$queue_state, $start_time, $time_budget_seconds, &$skipped_inactive_users, &$no_response_count, &$total_processed)
{
    $vendor_id = (int)$vendor_id;
    $api_q = mysqli_query($connection_server, "SELECT id, api_type, api_base_url, api_key FROM sas_apis WHERE vendor_id='$vendor_id' AND status=1 AND api_type IN ('sme-data','cg-data','shared-data','dd-data') AND (LOWER(api_base_url) LIKE '%hdkdata%' OR LOWER(api_base_url) LIKE '%rpidatang%') AND TRIM(COALESCE(api_key, '')) <> ''");
    if (!$api_q || mysqli_num_rows($api_q) === 0) {
        return;
    }

    $accounts = array();
    while ($row = mysqli_fetch_assoc($api_q)) {
        if (!bc_hdk_is_provider_url($row['api_base_url'] ?? '')) {
            continue;
        }
        $tok = bc_hdk_normalize_token($row['api_key'] ?? '');
        if ($tok === '') {
            continue;
        }
        $aid = (int)$row['id'];
        $parts = function_exists('bc_vtu_base_parts') ? bc_vtu_base_parts($row['api_base_url']) : null;
        $host = $parts ? $parts['host'] : rtrim(preg_replace('#^https?://#i', '', strtolower(trim((string)$row['api_base_url']))), '/');
        $host = preg_replace('/^www\./i', '', $host);
        $acct_key = $vendor_id . '|' . $host . '|' . sha1($tok);
        if (!isset($accounts[$acct_key])) {
            $accounts[$acct_key] = array('base_url' => $row['api_base_url'], 'host' => $host, 'api_key' => $tok, 'api_ids' => array());
        }
        $accounts[$acct_key]['api_ids'][] = $aid;
    }
    if (empty($accounts)) {
        return;
    }

    $now_ts = time();
    $vendor_resolved = false;

    foreach ($accounts as $acct_key => $acct) {
        if ((microtime(true) - $start_time) >= ($time_budget_seconds - 2)) {
            break;
        }

        $next_backoff = (int)($queue_state['hdk_acct_backoff'][$acct_key]['next_at'] ?? 0);
        if ($now_ts < $next_backoff) {
            continue;
        }

        $acct_api_sql = implode(',', array_map('intval', $acct['api_ids']));
        $recent_q = mysqli_query($connection_server, "SELECT MAX(CASE WHEN status='2' THEN 1 ELSE 0 END) AS has_pending, COUNT(*) AS total_recent FROM sas_transactions WHERE vendor_id='$vendor_id' AND api_id IN ($acct_api_sql) AND ((status='2' AND date >= DATE_SUB(NOW(), INTERVAL 48 HOUR)) OR (status='1' AND date >= DATE_SUB(NOW(), INTERVAL 24 HOUR)))");
        $recent_row = $recent_q ? mysqli_fetch_assoc($recent_q) : null;
        $total_recent = (int)($recent_row['total_recent'] ?? 0);
        if ($total_recent === 0) {
            continue;
        }

        $has_pending = ((int)($recent_row['has_pending'] ?? 0) === 1);
        $min_interval = $has_pending ? 60 : 900;
        $next_sync = (int)($queue_state['hdk_sync_next'][$acct_key] ?? 0);
        if ($now_ts < $next_sync) {
            continue;
        }
        $queue_state['hdk_sync_next'][$acct_key] = $now_ts + $min_interval;

        if (!$vendor_resolved) {
            $GLOBALS['vendor_id'] = $vendor_id;
            resolveVendorID(true);
            $vendor_resolved = true;
        }

        $feed = bc_hdk_list_transactions($acct['base_url'], $acct['api_key'], 45);
        if (empty($feed['success'])) {
            $http_code = (int)($feed['http_code'] ?? 0);
            $errno = (int)($feed['errno'] ?? 0);
            $prev_attempts = (int)($queue_state['hdk_acct_backoff'][$acct_key]['attempts'] ?? 0);
            $attempts = $prev_attempts + 1;
            $delay = bc_hdk_feed_backoff_seconds($attempts, $http_code);
            $queue_state['hdk_acct_backoff'][$acct_key] = array(
                'attempts' => $attempts,
                'last_at' => $now_ts,
                'next_at' => $now_ts + $delay,
                'http_code' => $http_code,
                'errno' => $errno,
            );
            $event_name = in_array($http_code, array(401, 403), true) ? 'hdk_feed_auth_failed' : 'hdk_feed_fetch_failed';
            bc_requery_queue_log($event_name, array(
                'vendor_id' => $vendor_id,
                'host' => $acct['host'],
                'http_code' => $http_code,
                'errno' => $errno,
                'attempts' => $attempts,
                'next_retry_seconds' => $delay,
                'error' => (string)($feed['error'] ?? ''),
            ));
            continue;
        }
        unset($queue_state['hdk_acct_backoff'][$acct_key]);

        if (empty($feed['items'])) {
            continue;
        }

        $by_id = array();
        $by_ident = array();
        foreach ($feed['items'] as $item) {
            if (!is_array($item)) continue;
            $iid = trim((string)($item['id'] ?? ''));
            $iident = trim((string)($item['ident'] ?? ''));
            if ($iid !== '') $by_id[$iid] = $item;
            if ($iident !== '') $by_ident[$iident] = $item;
        }

        $tx_q = mysqli_query($connection_server, "SELECT * FROM sas_transactions WHERE vendor_id='$vendor_id' AND api_id IN ($acct_api_sql) AND status IN ('1','2') AND date >= DATE_SUB(NOW(), INTERVAL 48 HOUR) ORDER BY id DESC LIMIT 100");
        if (!$tx_q) continue;

        while ($tx = mysqli_fetch_assoc($tx_q)) {
            if ((microtime(true) - $start_time) >= ($time_budget_seconds - 1)) {
                break 2;
            }
            $local_status = (string)$tx['status'];
            $api_ref = trim((string)($tx['api_reference'] ?? ''));
            $matched = null;
            if ($api_ref !== '') {
                $matched = $by_id[$api_ref] ?? ($by_ident[$api_ref] ?? null);
            } elseif ($local_status === '2') {
                $target_phone = bc_hdk_normalize_phone11($tx['product_unique_id'] ?? '');
                $target_ts = strtotime((string)($tx['date'] ?? ''));
                $phone_matches = array();
                if ($target_phone !== '' && $target_ts !== false) {
                    foreach ($feed['items'] as $item) {
                        if (!is_array($item)) continue;
                        if (bc_hdk_normalize_phone11($item['mobile_number'] ?? '') !== $target_phone) continue;
                        $its = strtotime((string)($item['create_date'] ?? $item['date'] ?? ''));
                        if ($its !== false && abs($its - $target_ts) <= 600) {
                            $phone_matches[] = $item;
                        }
                    }
                }
                if (count($phone_matches) === 1) {
                    $matched = $phone_matches[0];
                    $discovered_id = trim((string)($matched['id'] ?? ''));
                    if ($discovered_id !== '') {
                        $disc_esc = mysqli_real_escape_string($connection_server, $discovered_id);
                        mysqli_query($connection_server, "UPDATE sas_transactions SET api_reference='$disc_esc' WHERE id='".(int)$tx['id']."' AND (api_reference='' OR api_reference IS NULL)");
                        $tx['api_reference'] = $discovered_id;
                    }
                }
            }

            if (!is_array($matched)) continue;
            $verdict = bc_hdk_provider_verdict($matched);
            if ($verdict === null) continue;

            $needs_sync = ($local_status === '2' && in_array($verdict, array('successful', 'failed'), true))
                       || ($local_status === '1' && $verdict === 'failed');
            if ($needs_sync) {
                bc_requery_queue_log('hdk_feed_mismatch_detected', array(
                    'vendor_id' => $vendor_id,
                    'reference' => (string)$tx['reference'],
                    'local_status' => $local_status,
                    'provider_verdict' => $verdict,
                    'api_reference' => (string)($tx['api_reference'] ?? ''),
                ));
                bc_requery_process_tx($connection_server, $vendor_id, $tx, $skipped_inactive_users, $no_response_count, $total_processed);
            }
        }
    }
}

// Pass 2 (Best-effort with remaining budget): recheck recent successful purchases through an
// upstream API, bounded by requery_count < 3, so late reversals reach this install.
if ($has_requery_count && (microtime(true) - $start_time) < ($time_budget_seconds - 5)) {
    $recheck_intervals = array(0 => 300, 1 => 1800, 2 => 7200);
    foreach ($ordered_vendors as $vendor_id) {
        if ((microtime(true) - $start_time) >= $time_budget_seconds) break;

        $GLOBALS['vendor_id'] = $vendor_id;
        resolveVendorID(true);

        $recheck_q = mysqli_query($connection_server, "SELECT * FROM sas_transactions WHERE vendor_id='$vendor_id' AND ( status='1' AND api_id > 0 AND api_reference <> '' AND requery_count < 3 AND date >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ) ORDER BY (status='2') DESC, id ASC LIMIT $per_vendor_limit");
        if (!$recheck_q) {
            $database_error = bc_requery_report_safe_text(mysqli_error($connection_server));
            bc_requery_queue_log('transaction_queue_query_failed', array('vendor_id' => $vendor_id, 'pass' => 'late_reversal_status_1', 'database_error' => $database_error));
            continue;
        }
        $recheck_candidates = mysqli_num_rows($recheck_q);
        if ($recheck_candidates === 0) continue;
        $total_candidates += $recheck_candidates;
        bc_requery_queue_log('vendor_queue_loaded', array('vendor_id' => $vendor_id, 'pass' => 'late_reversal_status_1', 'transactions' => $recheck_candidates));

        $now_ts = time();
        while ($tx = mysqli_fetch_assoc($recheck_q)) {
            if ((microtime(true) - $start_time) >= $time_budget_seconds) break 2;
            $tx_id_key = (string)(int)$tx['id'];
            $next_recheck = (int)($queue_state['recheck_next'][$tx_id_key] ?? 0);
            if ($next_recheck > $now_ts) {
                continue;
            }
            $rc = (int)($tx['requery_count'] ?? 0);
            $created_ts = strtotime((string)($tx['date'] ?? ''));
            if ($rc === 0 && $created_ts !== false && ($now_ts - $created_ts) < 120) {
                continue;
            }
            bc_requery_process_tx($connection_server, $vendor_id, $tx, $skipped_inactive_users, $no_response_count, $total_processed);
            $delay = $recheck_intervals[$rc] ?? 7200;
            $queue_state['recheck_next'][$tx_id_key] = $now_ts + $delay;
        }
    }
}

// Pass 3: Live HDKDATA / rPiDATANG GET /api/data/ feed reconciliation (catches late failures & missing api_reference)
if ((microtime(true) - $start_time) < ($time_budget_seconds - 5)) {
    foreach ($ordered_vendors as $vendor_id) {
        if ((microtime(true) - $start_time) >= ($time_budget_seconds - 2)) break;
        bc_hdk_sync_vendor_transactions($connection_server, $vendor_id, $queue_state, $start_time, $time_budget_seconds, $skipped_inactive_users, $no_response_count, $total_processed);
    }
}

bc_requery_save_state($state_file, $queue_state);

if ((microtime(true) - $start_time) >= $time_budget_seconds) {
    bc_requery_queue_log('time_budget_reached', array('seconds' => $time_budget_seconds));
}
$elapsed = round(microtime(true) - $start_time, 2);
bc_requery_queue_log('run_completed', array(
    'active_vendors_scanned' => $vendor_count,
    'transactions_selected' => $total_candidates,
    'transactions_processed' => $total_processed,
    'transactions_skipped_inactive_user' => $skipped_inactive_users,
    'transactions_without_response' => $no_response_count,
    'elapsed_seconds' => $elapsed
));
echo "Processed $total_processed transaction(s) of $total_candidates selected in {$elapsed}s. Report: $report_file\n";

flock($lock_handle, LOCK_UN);
fclose($lock_handle);
