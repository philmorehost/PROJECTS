<?php
/**
 * BlockPayne Payment Gateway Webhook Endpoint (SAAS & NON-SAAS).
 * Verifies X-BlockPayne-Signature (HMAC-SHA256) and reconciles server-to-server
 * via GET /api/v1/invoices/{invoice_id} before settling any CryptoHub order.
 */
header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'status' => 'error', 'message' => 'Method Not Allowed']);
    exit;
}

require_once __DIR__ . '/func/bc-connect.php';
require_once __DIR__ . '/func/bc-crypto-func.php';
require_once __DIR__ . '/func/bc-crypto-a2p.php';
require_once __DIR__ . '/func/bc-blockpayne.php';

$rawBody = @file_get_contents('php://input');
if (!is_string($rawBody)) {
    $rawBody = '';
}

$headers = [];
if (function_exists('getallheaders')) {
    $all = getallheaders();
    if (is_array($all)) {
        $headers = $all;
    }
}
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_X_BLOCKPAYNE_') === 0) {
        $name = str_replace('_', '-', strtolower(substr($k, 5)));
        $headers[$name] = (string)$v;
    }
}

$res = bc_bp_handle_webhook($connection_server, $rawBody, $headers);
http_response_code((int)($res['http_code'] ?? 200));
echo json_encode([
    'ok'      => !empty($res['ok']),
    'status'  => !empty($res['ok']) ? 'success' : 'ignored',
    'settled' => !empty($res['settled']),
    'reason'  => (string)($res['reason'] ?? ''),
    'message' => (string)($res['message'] ?? ''),
]);
