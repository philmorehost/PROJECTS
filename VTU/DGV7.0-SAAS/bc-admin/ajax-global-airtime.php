<?php
ob_start();
@ini_set('display_errors', '0');
@set_time_limit(120);

$__ga_json_sent = false;
register_shutdown_function(function () use (&$__ga_json_sent) {
    if ($__ga_json_sent) {
        return;
    }
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'error' => 'Server error during catalog sync: ' . (string)($err['message'] ?? 'Fatal error'),
        ]);
    }
});

$__ga_emit = function (array $payload, int $status = 200) use (&$__ga_json_sent): void {
    $__ga_json_sent = true;
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($payload);
    exit();
};

require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();

if (empty($_SESSION['admin_session'])) {
    $__ga_emit(['ok' => false, 'auth_expired' => true, 'error' => 'Admin session expired. Please refresh and sign in again.'], 401);
}

include("../func/bc-admin-config.php");

if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}

include_once(__DIR__ . "/../func/bc-intl-airtime.php");
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

if (!isset($get_logged_admin_details) || empty($get_logged_admin_details['id'])) {
    $__ga_emit(['ok' => false, 'auth_expired' => true, 'error' => 'Admin session expired.'], 401);
}

$raw_body = @file_get_contents('php://input');
$json_body = (is_string($raw_body) && $raw_body !== '') ? json_decode($raw_body, true) : null;
if (!is_array($json_body)) {
    $json_body = [];
}

$vid = (int)$get_logged_admin_details['id'];
$action = trim((string)($_REQUEST['action'] ?? ($json_body['action'] ?? '')));
$provider = strtolower(trim((string)($_REQUEST['provider'] ?? ($json_body['provider'] ?? ''))));
if ($provider === '') {
    $provider = bc_intl_airtime_active_provider($connection_server, $vid);
}

$strip_raw_ops = function (array $ops): array {
    $out = [];
    foreach ($ops as $op) {
        if (!is_array($op)) continue;
        unset($op['raw_operator']);
        $out[] = $op;
    }
    return $out;
};

if ($action === 'countries') {
    if (!empty($_REQUEST['refresh'])) {
        bc_intl_airtime_clear_cache();
    }
    $__ga_emit(bc_intl_airtime_fetch_countries($connection_server, $vid, $provider, true));
}

if ($action === 'operators') {
    $country = strtoupper(trim((string)($_REQUEST['country'] ?? '')));
    $res = bc_intl_airtime_fetch_operators($connection_server, $vid, $country, $provider, true);
    if (!empty($res['operators']) && is_array($res['operators'])) {
        $res['operators'] = $strip_raw_ops($res['operators']);
    }
    $__ga_emit($res);
}

if ($action === 'bulk_operators') {
    $countries_raw = $json_body['countries'] ?? ($_REQUEST['countries'] ?? []);
    if (is_string($countries_raw)) {
        $countries_raw = array_filter(array_map('trim', explode(',', $countries_raw)));
    }
    if (!is_array($countries_raw) || empty($countries_raw)) {
        $__ga_emit(['ok' => false, 'results' => [], 'error' => 'Select at least one country.']);
    }
    $slice = array_slice($countries_raw, 0, 15);
    $results = bc_intl_airtime_fetch_operators_bulk($connection_server, $vid, $slice, $provider);
    $__ga_emit(['ok' => true, 'provider' => $provider, 'results' => $results]);
}

if ($action === 'installed_summary') {
    $inst = bc_intl_airtime_get_installed_catalog($connection_server, $vid, $provider);
    $job = bc_intl_airtime_job_get($connection_server, $vid, $provider);
    $__ga_emit([
        'ok' => true,
        'provider' => $provider,
        'installed' => $inst['installed'],
        'installed_at' => $inst['installed_at'],
        'country_count' => $inst['country_count'],
        'operator_count' => $inst['operator_count'],
        'countries' => array_keys($inst['countries']),
        'operators' => $inst['operators'],
        'job' => bc_intl_airtime_job_public_view($job),
    ]);
}

if ($action === 'install_catalog') {
    $countries_in = is_array($json_body['countries'] ?? null) ? $json_body['countries'] : [];
    $operators_in = is_array($json_body['operators'] ?? null) ? $json_body['operators'] : [];
    $res = bc_intl_airtime_save_installed_catalog($connection_server, $vid, $provider, $countries_in, $operators_in);
    $__ga_emit($res);
}

if ($action === 'start_install_job') {
    $countries_in = is_array($json_body['countries'] ?? null) ? $json_body['countries'] : [];
    $preloaded_ops = is_array($json_body['operators'] ?? null) ? $json_body['operators'] : [];
    $res = bc_intl_airtime_job_start($connection_server, $vid, $provider, $countries_in, $preloaded_ops);
    $__ga_emit($res);
}

if ($action === 'job_step') {
    $batch_size = max(1, min(15, (int)($_REQUEST['batch_size'] ?? ($json_body['batch_size'] ?? 8))));
    $res = bc_intl_airtime_job_step($connection_server, $vid, $provider, $batch_size);
    $__ga_emit($res);
}

if ($action === 'job_status') {
    $job = bc_intl_airtime_job_get($connection_server, $vid, $provider);
    $__ga_emit(bc_intl_airtime_job_public_view($job));
}

if ($action === 'cancel_install_job') {
    $res = bc_intl_airtime_job_cancel($connection_server, $vid, $provider);
    $__ga_emit($res);
}

if ($action === 'uninstall_catalog') {
    $ok = bc_intl_airtime_clear_installed_catalog($connection_server, $vid, $provider);
    if ($ok) {
        bc_pricing_notify_status($connection_server, (int)$vid, 'intl_airtime', 'Global Airtime (' . strtoupper($provider) . ' Catalog)', false);
    }
    $__ga_emit(['ok' => $ok, 'provider' => $provider]);
}

if ($action === 'products') {
    $country = strtoupper(trim((string)($_REQUEST['country'] ?? '')));
    $operator_key = trim((string)($_REQUEST['operator'] ?? ''));
    $__ga_emit(bc_intl_airtime_fetch_products($connection_server, $vid, $country, $operator_key, 1, $provider));
}

if ($action === 'live_fx') {
    $refresh = !empty($_REQUEST['refresh']);
    $fx = bc_intl_airtime_get_fx_details($connection_server, $vid, $refresh);
    $__ga_emit([
        'ok' => !empty($fx['live_ok']),
        'live_rate' => $fx['live_rate'],
        'manual_rate' => $fx['manual_rate'],
        'effective_rate' => $fx['effective_rate'],
        'use_live_fx' => $fx['use_live_fx'],
        'source' => $fx['source'],
        'as_of' => $fx['as_of'],
        'error' => $fx['error'],
    ]);
}

$__ga_emit(['ok' => false, 'error' => 'Unknown action.'], 400);
