<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");
include_once(__DIR__ . "/../func/bc-intl-airtime.php");

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_session']) || !isset($get_logged_user_details)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Session expired. Please sign in again.']);
    exit();
}

if (function_exists('isServiceEnabled') && !isServiceEnabled('intl_airtime')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Global Airtime is currently disabled.']);
    exit();
}

$vid = (int)$get_logged_user_details['vendor_id'];
$account_level = (int)($get_logged_user_details['account_level'] ?? 1);
$action = trim((string)($_REQUEST['action'] ?? ''));

if ($action === 'countries') {
    $res = bc_intl_airtime_fetch_countries($connection_server, $vid);
    echo json_encode($res);
    exit();
}

if ($action === 'operators') {
    $country = strtoupper(trim((string)($_REQUEST['country'] ?? '')));
    if ($country === '') {
        echo json_encode(['ok' => false, 'operators' => [], 'error' => 'Select a country first.']);
        exit();
    }
    $res = bc_intl_airtime_fetch_operators($connection_server, $vid, $country);
    echo json_encode($res);
    exit();
}

if ($action === 'products') {
    $country = strtoupper(trim((string)($_REQUEST['country'] ?? '')));
    $operator_key = trim((string)($_REQUEST['operator'] ?? ''));
    if ($country === '' || $operator_key === '') {
        echo json_encode(['ok' => false, 'packages' => [], 'error' => 'Select a country and network operator.']);
        exit();
    }
    $res = bc_intl_airtime_fetch_products($connection_server, $vid, $country, $operator_key, $account_level);
    echo json_encode($res);
    exit();
}

if ($action === 'quote') {
    $face_ngn = (float)($_REQUEST['face_ngn'] ?? 0);
    $live_comm = isset($_REQUEST['live_commission']) && $_REQUEST['live_commission'] !== '' ? (float)$_REQUEST['live_commission'] : null;
    $active = bc_intl_airtime_active_provider($connection_server, $vid);
    $cfg = bc_intl_airtime_get_provider_config($connection_server, $vid, $active);
    $quote = bc_intl_airtime_calculate_quote($cfg, $face_ngn, $live_comm, $account_level);
    echo json_encode(['ok' => true, 'quote' => $quote]);
    exit();
}

echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
