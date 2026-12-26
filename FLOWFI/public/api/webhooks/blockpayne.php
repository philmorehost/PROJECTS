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
$secret = flowfi_config('BLOCKPAYNE_WEBHOOK_SECRET', '');
$signature = (string)($_SERVER['HTTP_X_BLOCKPAYNE_SIGNATURE'] ?? '');
$eventHeader = (string)($_SERVER['HTTP_X_BLOCKPAYNE_EVENT'] ?? '');
if (!is_string($rawBody) || $secret === '' || $signature === '') {
    http_response_code(401);
    exit;
}
if (!flowfi_verify_hmac_signature($rawBody, $secret, $signature)) {
    try {
        flowfi_record_payment_event(flowfi_db(), 'blockpayne_crypto', 'blockpayne:invalid_signature:' . substr(hash('sha256', $rawBody), 0, 24), 'invalid_signature', null, substr($rawBody, 0, 60000), false);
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
    $eventName = (string)($event['event'] ?? $eventHeader);
    $status = (string)($event['status'] ?? '');
    $invoiceId = (string)($event['invoice_id'] ?? ($event['invoice']['invoice_id'] ?? ''));
    $reference = (string)($event['order_id'] ?? ($event['metadata']['payment_ref'] ?? ''));

    flowfi_record_payment_event(
        $db,
        'blockpayne_crypto',
        'blockpayne:' . $eventName . ':' . ($invoiceId !== '' ? $invoiceId : $reference) . ':' . $status,
        $eventName,
        $reference !== '' ? $reference : null,
        $rawBody,
        true
    );

    // detected is informational only; never fulfil from it.
    if ($eventName === 'invoice.detected') {
        http_response_code(200);
        echo '{"received":true}';
        exit;
    }
    if ($eventName !== 'invoice.confirmed' || $status !== 'confirmed') {
        http_response_code(200);
        echo '{"received":true}';
        exit;
    }

    // Resolve the FlowFi order: by gateway invoice id when present, otherwise by our
    // reference (order_id / metadata.payment_ref). The live webhook shape may omit
    // invoice_id, so a signed event without it must still reconcile.
    $order = null;
    if ($invoiceId !== '') {
        $statement = $db->prepare(
            "SELECT * FROM payment_orders WHERE gateway_invoice_id = ? AND gateway = 'blockpayne_crypto' LIMIT 1"
        );
        $statement->execute([$invoiceId]);
        $order = $statement->fetch() ?: null;
    }
    if (!$order && $reference !== '') {
        $statement = $db->prepare(
            "SELECT * FROM payment_orders WHERE reference = ? AND gateway = 'blockpayne_crypto' LIMIT 1"
        );
        $statement->execute([$reference]);
        $order = $statement->fetch() ?: null;
    }
    if ($order) {
        if ($invoiceId !== '' && (string)$order['gateway_invoice_id'] !== '' && !hash_equals((string)$order['gateway_invoice_id'], $invoiceId)) {
            error_log('FlowFi BlockPayne webhook invoice mismatch for ' . $order['reference']);
        } else {
            // Re-read the invoice from BlockPayne before changing state.
            flowfi_reconcile_order($db, $order, true);
        }
    }
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"received":true}';
} catch (Throwable $exception) {
    error_log('FlowFi BlockPayne webhook processing failed: ' . $exception->getMessage());
    http_response_code(500);
}
