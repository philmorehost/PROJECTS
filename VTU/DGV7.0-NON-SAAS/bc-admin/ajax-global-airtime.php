<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once(__DIR__ . "/../func/bc-intl-airtime.php");

header('Content-Type: application/json; charset=utf-8');

if (!isset($get_logged_admin_details) || empty($get_logged_admin_details['id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Admin session expired.']);
    exit();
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
    echo json_encode(bc_intl_airtime_fetch_countries($connection_server, $vid, $provider, true));
    exit();
}

if ($action === 'operators') {
    $country = strtoupper(trim((string)($_REQUEST['country'] ?? '')));
    $res = bc_intl_airtime_fetch_operators($connection_server, $vid, $country, $provider, true);
    if (!empty($res['operators']) && is_array($res['operators'])) {
        $res['operators'] = $strip_raw_ops($res['operators']);
    }
    echo json_encode($res);
    exit();
}

if ($action === 'bulk_operators') {
    $countries_raw = $json_body['countries'] ?? ($_REQUEST['countries'] ?? []);
    if (is_string($countries_raw)) {
        $countries_raw = array_filter(array_map('trim', explode(',', $countries_raw)));
    }
    if (!is_array($countries_raw) || empty($countries_raw)) {
        echo json_encode(['ok' => false, 'results' => [], 'error' => 'Select at least one country.']);
        exit();
    }
    $results = [];
    $slice = array_slice($countries_raw, 0, 20);
    foreach ($slice as $cc) {
        $cc_u = strtoupper(trim((string)$cc));
        if (preg_match('/^[A-Z]{2}$/', $cc_u) !== 1) continue;
        $res = bc_intl_airtime_fetch_operators($connection_server, $vid, $cc_u, $provider, true);
        $ops = !empty($res['operators']) && is_array($res['operators']) ? $strip_raw_ops($res['operators']) : [];
        $results[$cc_u] = [
            'ok' => !empty($res['ok']),
            'operators' => $ops,
            'error' => (string)($res['error'] ?? ''),
        ];
    }
    echo json_encode(['ok' => true, 'provider' => $provider, 'results' => $results]);
    exit();
}

if ($action === 'installed_summary') {
    $inst = bc_intl_airtime_get_installed_catalog($connection_server, $vid, $provider);
    echo json_encode([
        'ok' => true,
        'provider' => $provider,
        'installed' => $inst['installed'],
        'installed_at' => $inst['installed_at'],
        'country_count' => $inst['country_count'],
        'operator_count' => $inst['operator_count'],
        'countries' => array_keys($inst['countries']),
        'operators' => $inst['operators'],
    ]);
    exit();
}

if ($action === 'install_catalog') {
    $countries_in = is_array($json_body['countries'] ?? null) ? $json_body['countries'] : [];
    $operators_in = is_array($json_body['operators'] ?? null) ? $json_body['operators'] : [];
    $res = bc_intl_airtime_save_installed_catalog($connection_server, $vid, $provider, $countries_in, $operators_in);
    echo json_encode($res);
    exit();
}

if ($action === 'uninstall_catalog') {
    $ok = bc_intl_airtime_clear_installed_catalog($connection_server, $vid, $provider);
    echo json_encode(['ok' => $ok, 'provider' => $provider]);
    exit();
}

if ($action === 'products') {
    $country = strtoupper(trim((string)($_REQUEST['country'] ?? '')));
    $operator_key = trim((string)($_REQUEST['operator'] ?? ''));
    echo json_encode(bc_intl_airtime_fetch_products($connection_server, $vid, $country, $operator_key, 1, $provider));
    exit();
}

if ($action === 'live_fx') {
    $refresh = !empty($_REQUEST['refresh']);
    $fx = bc_intl_airtime_get_fx_details($connection_server, $vid, $refresh);
    echo json_encode([
        'ok' => !empty($fx['live_ok']),
        'live_rate' => $fx['live_rate'],
        'manual_rate' => $fx['manual_rate'],
        'effective_rate' => $fx['effective_rate'],
        'use_live_fx' => $fx['use_live_fx'],
        'source' => $fx['source'],
        'as_of' => $fx['as_of'],
        'error' => $fx['error'],
    ]);
    exit();
}

echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
