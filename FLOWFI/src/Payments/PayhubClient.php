<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/Networking/DevicePolicy.php';

function flowfi_payhub_request(string $method, string $url, string $secret, ?array $payload = null, bool $formEncoded = false): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for Payhub payments.');
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the payment request.');
    }
    $headers = ['Authorization: Bearer ' . $secret, 'Accept: application/json'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($payload !== null) {
        if ($formEncoded) {
            $options[CURLOPT_POSTFIELDS] = http_build_query($payload, '', '&', PHP_QUERY_RFC1738);
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
        } else {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
    }
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);

    if (!is_string($body)) {
        throw new RuntimeException('The payment provider could not be reached: ' . $error);
    }
    try {
        $response = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('The payment provider returned an invalid response.', 0, $exception);
    }
    if (!is_array($response) || $status < 200 || $status >= 300) {
        $message = is_array($response) ? ($response['error'] ?? $response['message'] ?? 'Request failed.') : 'Request failed.';
        throw new RuntimeException('Payment provider error (' . $status . '): ' . (string)$message);
    }
    return $response;
}

function flowfi_create_crypto_invoice(array $order): array
{
    $key = flowfi_config('BLOCKPAYNE_API_KEY', '');
    if ($key === '') {
        throw new RuntimeException('Crypto checkout is not configured. Add the BlockPayne API key on the server.');
    }
    $baseUrl = 'https://blockpayne.payhub.com.ng/api/v1/invoices';
    $base = rtrim(flowfi_public_base_url(), '/');
    if ($base === '' || !str_starts_with($base, 'https://')) {
        throw new RuntimeException('Set APP_BASE_URL to the public HTTPS FlowFi address before enabling crypto checkout.');
    }

    return flowfi_payhub_request('POST', $baseUrl, $key, [
        'amount' => intdiv((int)$order['amount_kobo'], 100) . '.'
            . str_pad((string)((int)$order['amount_kobo'] % 100), 2, '0', STR_PAD_LEFT),
        'fiat_currency' => 'NGN',
        'currency' => 'AUTO',
        'order_id' => $order['reference'],
        'title' => flowfi_hotspot_name() . ' ' . $order['package_name'],
        'buyer_email' => $order['buyer_email'],
        'callback_url' => $base . '/api/webhooks/blockpayne.php',
        'redirect_url' => $base . '/payment.php?ref=' . rawurlencode((string)$order['reference']),
    ]);
}

function flowfi_verify_crypto_invoice(string $invoiceId): array
{
    $key = flowfi_config('BLOCKPAYNE_API_KEY', '');
    if ($key === '') {
        throw new RuntimeException('Crypto checkout is not configured on the server.');
    }
    return flowfi_payhub_request(
        'GET',
        'https://blockpayne.payhub.com.ng/api/v1/invoices/' . rawurlencode($invoiceId),
        $key
    );
}

function flowfi_amount_to_kobo(mixed $amount): ?int
{
    if (!is_string($amount) && !is_int($amount) && !is_float($amount)) {
        return null;
    }
    $value = (string)$amount;
    if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/', $value, $matches)) {
        return null;
    }

    if (strlen($matches[1]) > 17) {
        return null;
    }
    $naira = (int)$matches[1];
    $kobo = isset($matches[2]) ? (int)str_pad($matches[2], 2, '0') : 0;
    if ($naira > intdiv(PHP_INT_MAX - 99, 100)) {
        return null;
    }
    return ($naira * 100) + $kobo;
}

function flowfi_verify_ngn_transaction(string $reference): array
{
    $secret = flowfi_config('PAYHUB_NGN_SECRET_KEY', '');
    if ($secret === '') {
        throw new RuntimeException('NGN checkout is not configured on the server.');
    }
    return flowfi_payhub_request(
        'GET',
        'https://merchant.payhub.com.ng/api/transaction/verify/' . rawurlencode($reference),
        $secret
    );
}

/**
 * Strict interpretation of the Payhub Verify Transaction response.
 * Top-level status:true only means the lookup worked; the paid boolean and
 * data.status decide whether money moved.
 */
function flowfi_ngn_is_paid(array $result): bool
{
    $transaction = is_array($result['data'] ?? null) ? $result['data'] : [];
    $paidFlag = ($result['paid'] ?? false) === true || ($transaction['paid'] ?? false) === true;
    $status = strtolower((string)($transaction['status'] ?? ''));
    return $paidFlag && ($status === '' || in_array($status, ['success', 'successful'], true));
}

function flowfi_ngn_status(array $result): string
{
    $transaction = is_array($result['data'] ?? null) ? $result['data'] : [];
    $status = strtolower((string)($transaction['status'] ?? ''));
    if (flowfi_ngn_is_paid($result)) {
        return 'success';
    }
    return in_array($status, ['failed', 'failure'], true) ? 'failed' : 'pending';
}

function flowfi_ngn_verified_amount_kobo(array $result): ?int
{
    $transaction = is_array($result['data'] ?? null) ? $result['data'] : [];
    $amount = $transaction['requested_amount'] ?? $transaction['amount'] ?? null;
    return flowfi_nonnegative_integer($amount);
}

function flowfi_ngn_order_matches(array $order, array $result, ?string $expectedReference = null): bool
{
    $transaction = is_array($result['data'] ?? null) ? $result['data'] : [];
    $expected = $expectedReference ?? (string)$order['reference'];
    return (string)($transaction['reference'] ?? '') === $expected
        && strtoupper((string)($transaction['currency'] ?? '')) === 'NGN'
        && flowfi_ngn_verified_amount_kobo($result) === (int)$order['amount_kobo'];
}

/**
 * Hosted PayHub checkout initialisation (fallback for captive-portal webviews
 * that block third-party iframes). Returns authorization_url + reference.
 */
function flowfi_initialize_ngn_checkout(array $order, string $customerName = ''): array
{
    $secret = flowfi_config('PAYHUB_NGN_SECRET_KEY', '');
    if ($secret === '') {
        throw new RuntimeException('NGN checkout is not configured on the server.');
    }
    $fields = [
        'email' => (string)$order['buyer_email'],
        'amount' => (int)$order['amount_kobo'],
        'amount_unit' => 'kobo',
    ];
    if ($customerName !== '') {
        $fields['name'] = $customerName;
    }
    return flowfi_payhub_request(
        'POST',
        'https://merchant.payhub.com.ng/api/transaction/initialize',
        $secret,
        $fields,
        true
    );
}

function flowfi_crypto_order_matches(array $order, array $invoice): bool
{
    return (string)($invoice['status'] ?? '') === 'confirmed'
        && (!isset($invoice['invoice_id']) || (string)$invoice['invoice_id'] === (string)$order['gateway_invoice_id'])
        && (!isset($invoice['order_id']) || (string)$invoice['order_id'] === (string)$order['reference'])
        && strtoupper((string)($invoice['fiat_currency'] ?? '')) === 'NGN'
        && flowfi_amount_to_kobo($invoice['fiat_amount'] ?? null) === (int)$order['amount_kobo'];
}

function flowfi_mark_order_paid(PDO $db, int $orderId, string $gatewayReference): void
{
    $db->beginTransaction();
    try {
        $orderStatement = $db->prepare(
            'SELECT o.status, o.business_id, o.buyer_email, o.amount_kobo, o.reference, o.gateway, o.paid_at, o.device_mac, p.duration_minutes, p.name AS package_name, p.speed_down_kbps, p.speed_up_kbps
             FROM payment_orders o
             JOIN packages p ON p.id = o.package_id
             WHERE o.id = ? FOR UPDATE'
        );
        $orderStatement->execute([$orderId]);
        $order = $orderStatement->fetch();
        if (!$order) {
            throw new RuntimeException('The payment order could not be found.');
        }
        if ($order['status'] !== 'pending') {
            $db->commit();
            return;
        }
        $orderBusinessId = (int)($order['business_id'] ?? 0);
        flowfi_set_runtime_business_id($orderBusinessId > 0 ? $orderBusinessId : null);

        $paid = $db->prepare(
            "UPDATE payment_orders
             SET status = 'paid', fulfillment_status = 'pending', gateway_reference = ?,
                 paid_at = COALESCE(paid_at, UTC_TIMESTAMP()), last_verified_at = UTC_TIMESTAMP()
             WHERE id = ? AND status = 'pending'"
        );
        $paid->execute([$gatewayReference, $orderId]);
        if ($paid->rowCount() !== 1) {
            $db->commit();
            return;
        }

        $subscription = $db->prepare(
            "INSERT INTO subscriptions
               (business_id, payment_order_id, package_id, customer_email, starts_at, ends_at, data_limit_bytes)
             SELECT o.business_id, o.id, o.package_id, o.buyer_email, UTC_TIMESTAMP(),
                    DATE_ADD(UTC_TIMESTAMP(), INTERVAL p.duration_minutes MINUTE),
                    CASE WHEN p.data_limit_mb IS NULL THEN NULL ELSE p.data_limit_mb * 1048576 END
             FROM payment_orders o
             JOIN packages p ON p.id = o.package_id
             WHERE o.id = ?"
        );
        $subscription->execute([$orderId]);
        if ($subscription->rowCount() !== 1) {
            throw new RuntimeException('The verified payment could not be turned into a subscription.');
        }

        // Speed profile for the plan: queued after every unblock so the adapter applies it immediately.
        $speedPayload = flowfi_speed_action_payload($order);
        $queueUnblock = static function (int $deviceId, string $routerId) use ($db, $speedPayload): void {
            flowfi_queue_router_action($db, $routerId, $deviceId, 'unblock');
            if ($speedPayload !== null) {
                flowfi_queue_router_action($db, $routerId, $deviceId, 'throttle', $speedPayload);
            }
        };

        // Device claim: the captive portal passed the router-reported MAC (?mac=…). Bind it to
        // the buyer's email so the plan applies to the device that was actually blocked.
        if (!empty($order['device_mac'])) {
            $claim = $db->prepare(
                'SELECT id, router_id FROM devices WHERE mac_address = ? AND business_id = ? AND (subscriber_email IS NULL OR subscriber_email = ?) FOR UPDATE'
            );
            $claim->execute([$order['device_mac'], $orderBusinessId, $order['buyer_email']]);
            foreach ($claim->fetchAll() as $claimed) {
                $db->prepare(
                    "UPDATE devices SET subscriber_email = ?, access_state = 'unblock_pending', block_reason = NULL WHERE id = ?"
                )->execute([$order['buyer_email'], (int)$claimed['id']]);
                $queueUnblock((int)$claimed['id'], (string)$claimed['router_id']);
            }
        }

        $devices = $db->prepare(
            "SELECT id, router_id FROM devices
             WHERE subscriber_email = ? AND business_id = ? AND access_state IN ('blocked', 'block_pending')
             FOR UPDATE"
        );
        $devices->execute([$order['buyer_email'], $orderBusinessId]);
        foreach ($devices->fetchAll() as $device) {
            $updateDevice = $db->prepare(
                "UPDATE devices SET access_state = 'unblock_pending' WHERE id = ?"
            );
            $updateDevice->execute([(int)$device['id']]);
            $queueUnblock((int)$device['id'], (string)$device['router_id']);
        }

        $fulfilled = $db->prepare(
            "UPDATE payment_orders SET fulfillment_status = 'active' WHERE id = ?"
        );
        $fulfilled->execute([$orderId]);
        $db->commit();

        // Receipt is queued after commit so a mail problem can never roll back a paid order.
        try {
            $order['paid_at'] = $order['paid_at'] ?? gmdate('Y-m-d H:i:s');
            flowfi_mail_receipt_queue($db, $order, ['name' => $order['package_name'], 'duration_minutes' => $order['duration_minutes']]);
        } catch (Throwable) {
            // already logged inside queue helper
        }
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

/**
 * Re-verifies one order with the gateway and applies the result.
 * Used by the cron job, the admin "verify now" action and payment-status.php.
 * Returns a status string: paid|pending|detected|failed|expired|verification_required|refunded|partially_paid.
 */
function flowfi_reconcile_order(PDO $db, array $order, bool $force = false): string
{
    $status = (string)$order['status'];
    if (in_array($status, ['paid', 'refunded'], true)) {
        return $status;
    }
    if ($status === 'verification_required') {
        // A crypto invoice result was uncertain at creation: re-check by invoice id when known.
        if (empty($order['gateway_invoice_id'])) {
            return 'verification_required';
        }
    }
    if (!$force && !empty($order['last_verified_at'])) {
        $last = strtotime((string)$order['last_verified_at'] . ' UTC');
        if ($last !== false && time() - $last < 10) {
            return $status === 'failed' ? 'failed' : ($status === 'expired' ? 'expired' : $status);
        }
    }

    $touch = static function (string $newStatus) use ($db, $order): void {
        $db->prepare('UPDATE payment_orders SET last_verified_at = UTC_TIMESTAMP() WHERE id = ?')
           ->execute([(int)$order['id']]);
        if (in_array($newStatus, ['failed', 'expired'], true)) {
            $db->prepare("UPDATE payment_orders SET status = ? WHERE id = ? AND status IN ('pending','verification_required')")
               ->execute([$newStatus, (int)$order['id']]);
        }
    };

    if ($order['gateway'] === 'payhub_ngn') {
        $gatewayRef = (string)($order['gateway_reference'] ?? '') !== '' ? (string)$order['gateway_reference'] : (string)$order['reference'];
        $result = flowfi_verify_ngn_transaction($gatewayRef);
        if (flowfi_ngn_status($result) === 'success') {
            if (!flowfi_ngn_order_matches($order, $result, $gatewayRef)) {
                error_log('FlowFi Payhub verification mismatch for ' . $order['reference']);
                $touch('pending');
                return 'verification_required';
            }
            flowfi_mark_order_paid($db, (int)$order['id'], (string)$order['reference']);
            return 'paid';
        }
        if (flowfi_ngn_status($result) === 'failed') {
            $touch('failed');
            return 'failed';
        }
        $touch('pending');
        return 'pending';
    }

    $invoiceId = (string)($order['gateway_invoice_id'] ?? '');
    if ($invoiceId === '') {
        return 'verification_required';
    }
    $result = flowfi_verify_crypto_invoice($invoiceId);
    $invoice = $result['invoice'] ?? [];
    $invoiceStatus = (string)($invoice['status'] ?? 'pending');
    if (in_array($invoiceStatus, ['expired', 'failed'], true)) {
        $touch($invoiceStatus === 'expired' ? 'expired' : 'failed');
        return $invoiceStatus;
    }
    if ($invoiceStatus === 'confirmed') {
        if (!flowfi_crypto_order_matches($order, $invoice)) {
            error_log('FlowFi BlockPayne verification mismatch for ' . $order['reference']);
            $touch('pending');
            return 'verification_required';
        }
        flowfi_mark_order_paid($db, (int)$order['id'], $invoiceId);
        return 'paid';
    }
    $touch('pending');
    return $invoiceStatus; // pending | detected | partially_paid | refunded | manual_review...
}

/**
 * Marks a paid order refunded (manual action after refunding at the gateway)
 * and revokes the subscription immediately.
 */
function flowfi_refund_order(PDO $db, int $orderId, string $reason, ?int $adminId): bool
{
    $db->beginTransaction();
    try {
        $statement = $db->prepare('SELECT * FROM payment_orders WHERE id = ? FOR UPDATE');
        $statement->execute([$orderId]);
        $order = $statement->fetch();
        if (!$order || $order['status'] !== 'paid') {
            $db->rollBack();
            return false;
        }
        $db->prepare(
            "UPDATE payment_orders SET status = 'refunded', refunded_at = UTC_TIMESTAMP(), refund_reason = ?, refunded_by = ?
             WHERE id = ? AND status = 'paid'"
        )->execute([substr(trim($reason), 0, 255), $adminId, $orderId]);
        $db->prepare(
            "UPDATE subscriptions SET status = 'cancelled', ends_at = LEAST(ends_at, UTC_TIMESTAMP())
             WHERE payment_order_id = ?"
        )->execute([$orderId]);
        $db->commit();
        return true;
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

/** Expires pending orders whose local expiry clock has passed. */
function flowfi_expire_stale_orders(PDO $db): int
{
    $statement = $db->prepare(
        "UPDATE payment_orders
         SET status = 'expired'
         WHERE status IN ('pending', 'verification_required')
           AND (expires_at IS NOT NULL AND expires_at < UTC_TIMESTAMP())
           AND (gateway_invoice_id IS NULL OR gateway != 'blockpayne_crypto')"
    );
    $statement->execute();
    $expired = $statement->rowCount();

    $crypto = $db->prepare(
        "UPDATE payment_orders
         SET status = 'expired'
         WHERE status = 'pending' AND gateway = 'blockpayne_crypto'
           AND expires_at IS NOT NULL AND expires_at < UTC_TIMESTAMP()
           AND gateway_invoice_id IS NOT NULL"
    );
    $crypto->execute();
    return $expired + $crypto->rowCount();
}

/** Records a webhook delivery for audit and deduplication. */
function flowfi_record_payment_event(PDO $db, string $gateway, string $eventKey, string $eventType, ?string $reference, string $payload, bool $signatureValid): bool
{
    try {
        $statement = $db->prepare(
            'INSERT IGNORE INTO payment_events (gateway, event_key, event_type, reference, signature_valid, payload)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([$gateway, substr($eventKey, 0, 190), substr($eventType, 0, 100), $reference ? substr($reference, 0, 64) : null, $signatureValid ? 1 : 0, $payload]);
        return $statement->rowCount() === 1;
    } catch (Throwable $exception) {
        error_log('FlowFi payment event log failed: ' . $exception->getMessage());
        return true;
    }
}
