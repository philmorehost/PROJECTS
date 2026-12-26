<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/config/bootstrap.php';

require_once dirname(__DIR__, 3) . '/src/Install/Installer.php';

flowfi_require_installed(true);
require_once dirname(__DIR__, 3) . '/src/Payments/PayhubClient.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
$rawBody = file_get_contents('php://input');
$secret = flowfi_config('PAYHUB_NGN_SECRET_KEY', '');
$signature = (string)($_SERVER['HTTP_X_PAYHUB_SIGNATURE'] ?? '');
if (!is_string($rawBody) || $secret === '' || $signature === '') {
    http_response_code(401);
    exit;
}
if (!flowfi_verify_hmac_signature($rawBody, $secret, $signature)) {
    try {
        flowfi_record_payment_event(flowfi_db(), 'payhub_ngn', 'payhub:invalid_signature:' . substr(hash('sha256', $rawBody), 0, 24), 'invalid_signature', null, substr($rawBody, 0, 60000), false);
    } catch (Throwable) {
        // ignore audit failure on unauthenticated input
    }
    http_response_code(401);
    exit;
}
try {
    $event = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($event)) {
        http_response_code(400);
        exit;
    }
    $db = flowfi_db();
    $eventName = (string)($event['event'] ?? '');
    $data = is_array($event['data'] ?? null) ? $event['data'] : [];
    $reference = (string)($data['reference'] ?? '');
    $eventKey = 'payhub:' . $eventName . ':' . $reference . ':' . (string)($data['paid_at'] ?? ($data['id'] ?? ''));
    flowfi_record_payment_event($db, 'payhub_ngn', $eventKey, $eventName, $reference !== '' ? $reference : null, $rawBody, true);

    $order = null;
    if ($reference !== '') {
        // The inline flow uses the FlowFi reference; the hosted flow uses PayHub's own reference.
        $statement = $db->prepare(
            "SELECT * FROM payment_orders
             WHERE (reference = ? OR gateway_reference = ?) AND gateway = 'payhub_ngn'
             ORDER BY id DESC LIMIT 1"
        );
        $statement->execute([$reference, $reference]);
        $order = $statement->fetch() ?: null;
    }
    if ($order && $eventName === 'charge.success') {
        // Never credit from the webhook body alone: reconcile re-reads the Verify API.
        flowfi_reconcile_order($db, $order, true);
    }
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"received":true}';
} catch (Throwable $exception) {
    error_log('FlowFi Payhub webhook processing failed: ' . $exception->getMessage());
    http_response_code(500);
}
