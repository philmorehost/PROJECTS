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

$vid = (int)$get_logged_admin_details['id'];
$action = trim((string)($_REQUEST['action'] ?? ''));
$provider = trim((string)($_REQUEST['provider'] ?? ''));
if ($provider === '') {
    $provider = bc_intl_airtime_active_provider($connection_server, $vid);
}

if ($action === 'countries') {
    if (!empty($_REQUEST['refresh'])) {
        bc_intl_airtime_clear_cache();
    }
    echo json_encode(bc_intl_airtime_fetch_countries($connection_server, $vid, $provider));
    exit();
}

if ($action === 'operators') {
    $country = strtoupper(trim((string)($_REQUEST['country'] ?? '')));
    echo json_encode(bc_intl_airtime_fetch_operators($connection_server, $vid, $country, $provider));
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
