<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';

flowfi_require_installed(true);
require_once dirname(__DIR__, 2) . '/src/Payments/PayhubClient.php';
flowfi_start_session();

flowfi_require_post();
$data = flowfi_request_data();
flowfi_require_csrf($data);
$reference = trim((string)($data['reference'] ?? ''));
if (!preg_match('/^FF-[A-F0-9]{24}$/', $reference)) {
    flowfi_json(['error' => 'Invalid payment reference.'], 422);
}
if (!flowfi_rate_limit('payment-status:' . flowfi_client_ip(), 30, 60)) {
    flowfi_json(['error' => 'Too many status checks. Please wait a moment and try again.'], 429);
}

try {
    $db = flowfi_db();
    $statement = $db->prepare('SELECT * FROM payment_orders WHERE reference = ? LIMIT 1');
    $statement->execute([$reference]);
    $order = $statement->fetch();
    if (!$order) {
        flowfi_json(['error' => 'Payment order was not found.'], 404);
    }
    if ((int)($order['business_id'] ?? 0) > 0) {
        flowfi_set_runtime_business_id((int)$order['business_id']);
    }

    $status = (string)$order['status'];
    if (in_array($status, ['pending', 'verification_required'], true)) {
        $status = flowfi_reconcile_order($db, $order);
    }

    if (in_array($status, ['pending', 'detected', 'processing'], true)
        && !empty($order['expires_at'])
        && strtotime((string)$order['expires_at'] . ' UTC') !== false
        && strtotime((string)$order['expires_at'] . ' UTC') < time()
    ) {
        // One last authoritative look already happened above; expire the local row.
        $db->prepare("UPDATE payment_orders SET status = 'expired' WHERE id = ? AND status IN ('pending','verification_required')")
           ->execute([(int)$order['id']]);
        $status = 'expired';
    }

    if (in_array($status, ['failed', 'expired', 'refunded'], true)) {
        flowfi_json(['status' => $status, 'reference' => $reference]);
    }
    if (in_array($status, ['pending', 'detected', 'processing', 'partially_paid'], true)) {
        flowfi_json(['status' => $status, 'reference' => $reference]);
    }
    flowfi_json(['status' => $status, 'reference' => $reference], $status === 'verification_required' ? 409 : 200);
} catch (Throwable $exception) {
    error_log('FlowFi payment verification failed: ' . $exception->getMessage());
    flowfi_json(['error' => 'Payment verification is temporarily unavailable. Your order has not been activated. Try checking again shortly.'], 503);
}
