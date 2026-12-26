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

if (!flowfi_rate_limit('checkout:' . flowfi_client_ip(), 10, 60)) {
    flowfi_json(['error' => 'Too many checkout attempts. Please wait a minute and try again.'], 429);
}

$packageId = filter_var($data['package_id'] ?? null, FILTER_VALIDATE_INT);
$email = filter_var(strtolower(trim((string)($data['email'] ?? ''))), FILTER_VALIDATE_EMAIL);
$gateway = (string)($data['gateway'] ?? '');
$mode = (string)($data['mode'] ?? 'inline');
$idempotencyKey = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($data['idempotency_key'] ?? '')) ?? '';
$idempotencyKey = substr($idempotencyKey, 0, 64);

// Optional device hint from the captive portal (?mac=… in the portal URL the router returned).
$deviceMac = strtoupper(str_replace('-', ':', trim((string)($data['device_mac'] ?? ''))));
if ($deviceMac !== '' && !preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $deviceMac)) {
    $deviceMac = '';
}

if (!$packageId || !$email || !in_array($gateway, ['payhub_ngn', 'blockpayne_crypto'], true) || !in_array($mode, ['inline', 'hosted'], true)) {
    flowfi_json(['error' => 'Choose a valid plan, enter a valid email address, and select a payment method.'], 422);
}

try {
    $db = flowfi_db();
    $businessSlug = isset($data['business']) && is_string($data['business']) ? strtolower(trim($data['business'])) : '';
    if ($businessSlug !== '') {
        $business = flowfi_find_business_by_slug($db, $businessSlug);
        if ($business === null) {
            flowfi_json(['error' => 'That venue is no longer available. Scan the venue QR code again.'], 404);
        }
    } else {
        $business = flowfi_portal_business($db, '');
    }
    $businessId = (int)$business['id'];
    flowfi_set_runtime_business_id($businessId);

    $statement = $db->prepare(
        'SELECT id, business_id, name, price_kobo, duration_minutes FROM packages
         WHERE id = ? AND is_active = 1 AND business_id = ? LIMIT 1'
    );
    $statement->execute([$packageId, $businessId]);
    $package = $statement->fetch();
    if (!$package) {
        flowfi_json(['error' => 'That plan is no longer available. Refresh and choose another plan.'], 404);
    }

    $gatewayId = null;
    if ($deviceMac !== '') {
        $deviceLookup = $db->prepare('SELECT gateway_id FROM devices WHERE mac_address = ? AND business_id = ? LIMIT 1');
        $deviceLookup->execute([$deviceMac, $businessId]);
        $deviceGateway = $deviceLookup->fetchColumn();
        $gatewayId = $deviceGateway === false || $deviceGateway === null ? null : (int)$deviceGateway;
    }

    if ($gateway === 'payhub_ngn' && (
        flowfi_config('PAYHUB_NGN_PUBLIC_KEY', '') === '' ||
        flowfi_config('PAYHUB_NGN_SECRET_KEY', '') === ''
    )) {
        flowfi_json(['error' => 'NGN checkout is not configured yet. Please contact the venue.'], 503);
    }
    if ($gateway === 'blockpayne_crypto' && (
        flowfi_config('BLOCKPAYNE_API_KEY', '') === '' ||
        flowfi_config('BLOCKPAYNE_WEBHOOK_SECRET', '') === ''
    )) {
        flowfi_json(['error' => 'Crypto checkout is not configured yet. Please contact the venue.'], 503);
    }
    if (
        $gateway === 'blockpayne_crypto' &&
        !str_starts_with(rtrim(flowfi_public_base_url(), '/'), 'https://')
    ) {
        flowfi_json(['error' => 'Crypto checkout requires the public HTTPS FlowFi URL to be configured.'], 503);
    }

    // Idempotency: a retried request (same key, or a double-click within 30 seconds)
    // must reuse the open order instead of creating a second invoice.
    $existing = null;
    if ($idempotencyKey !== '') {
        $lookup = $db->prepare(
            "SELECT * FROM payment_orders
             WHERE idempotency_key = ? AND package_id = ? AND buyer_email = ? AND gateway = ? AND business_id = ?
               AND status NOT IN ('failed', 'expired', 'refunded')
               AND created_at > (UTC_TIMESTAMP() - INTERVAL 15 MINUTE)
             ORDER BY id DESC LIMIT 1"
        );
        $lookup->execute([$idempotencyKey, $packageId, $email, $gateway, $businessId]);
        $existing = $lookup->fetch() ?: null;
    }
    if (!$existing) {
        $recent = $db->prepare(
            "SELECT * FROM payment_orders
             WHERE package_id = ? AND buyer_email = ? AND gateway = ? AND business_id = ? AND status = 'pending'
               AND created_at > (UTC_TIMESTAMP() - INTERVAL 30 SECOND)
             ORDER BY id DESC LIMIT 1"
        );
        $recent->execute([$packageId, $email, $gateway, $businessId]);
        $existing = $recent->fetch() ?: null;
    }

    if ($existing && $existing['status'] === 'paid') {
        flowfi_json([
            'error' => 'This payment is already confirmed. Your plan is active.',
            'reference' => (string)$existing['reference'],
            'status' => 'paid',
        ], 409);
    }
    if ($existing && $existing['status'] === 'pending' && $existing['gateway'] === 'blockpayne_crypto' && empty($existing['gateway_invoice_id'])) {
        // The previous attempt failed before an invoice existed: fall through and create a fresh one.
        $existing = null;
    }

    if ($existing) {
        $existing['_reused'] = true;
        $order = $existing;
        $orderId = (int)$existing['id'];
        $reference = (string)$existing['reference'];
    } else {
        $amountKobo = (int)$package['price_kobo'];
        if ($amountKobo < 1) {
            throw new RuntimeException('The selected plan has an invalid price.');
        }
        $reference = 'FF-' . strtoupper(bin2hex(random_bytes(12)));
        $ttlMinutes = $gateway === 'payhub_ngn' ? 45 : 35;
        $insert = $db->prepare(
            'INSERT INTO payment_orders (business_id, gateway_id, reference, package_id, buyer_email, amount_kobo, gateway, idempotency_key, device_mac, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE))'
        );
        $insert->execute([
            $businessId,
            $gatewayId,
            $reference,
            $packageId,
            $email,
            $amountKobo,
            $gateway,
            $idempotencyKey !== '' ? $idempotencyKey : null,
            $deviceMac !== '' ? $deviceMac : null,
            $ttlMinutes,
        ]);
        $orderId = (int)$db->lastInsertId();
        $order = null;
    }

    $amountKobo = (int)($order['amount_kobo'] ?? (int)$package['price_kobo']);

    if ($gateway === 'payhub_ngn') {
        if ($mode === 'hosted') {
            // Captive-portal webview fallback: hosted PayHub checkout page (top-level navigation).
            $authUrl = '';
            if ($order && !empty($order['gateway_reference'])) {
                // Reused order: rebuild PayHub's hosted URL from the documented checkout pattern.
                $authUrl = 'https://merchant.payhub.com.ng/checkout.php?' . http_build_query([
                    'ref' => (string)$order['gateway_reference'],
                    'amount' => (string)intdiv($amountKobo, 100),
                    'email' => $email,
                ]);
            } else {
                $initialized = flowfi_initialize_ngn_checkout(
                    ['buyer_email' => $email, 'amount_kobo' => $amountKobo],
                    (string)($data['name'] ?? '')
                );
                $authUrl = (string)($initialized['data']['authorization_url'] ?? '');
                $payhubReference = (string)($initialized['data']['reference'] ?? '');
                if (($initialized['status'] ?? false) !== true || $authUrl === '' || $payhubReference === '') {
                    $db->prepare("UPDATE payment_orders SET status = 'failed' WHERE id = ? AND status = 'pending'")->execute([$orderId]);
                    flowfi_json(['error' => 'NGN checkout could not be started. Please try again.'], 502);
                }
                $db->prepare(
                    'UPDATE payment_orders SET gateway_reference = ?, gateway_invoice_id = ? WHERE id = ?'
                )->execute([$payhubReference, (string)($initialized['data']['access_code'] ?? ''), $orderId]);
            }
            $_SESSION['flowfi_orders'][$reference] = true;
            flowfi_json([
                'gateway' => $gateway,
                'mode' => 'hosted',
                'reference' => $reference,
                'authorization_url' => $authUrl,
                'reused' => !empty($order['_reused']),
            ], 201);
        }
        $_SESSION['flowfi_orders'][$reference] = true;
        flowfi_json([
            'gateway' => $gateway,
            'reference' => $reference,
            'amount_kobo' => $amountKobo,
            'email' => $email,
            'public_key' => flowfi_config('PAYHUB_NGN_PUBLIC_KEY'),
            'reused' => !empty($order['_reused']),
        ], 201);
    }

    // BlockPayne crypto
    $invoiceId = (string)($order['gateway_invoice_id'] ?? '');
    $manualReview = false;
    if ($invoiceId === '') {
        $invoice = flowfi_create_crypto_invoice([
            'reference' => $reference,
            'package_name' => $package['name'],
            'buyer_email' => $email,
            'amount_kobo' => $amountKobo,
        ]);
        $invoiceId = (string)($invoice['invoice_id'] ?? '');
        if (empty($invoice['ok']) || $invoiceId === '') {
            throw new RuntimeException((string)($invoice['error'] ?? 'Crypto invoice creation was not confirmed.'));
        }
        $manualReview = (bool)($invoice['manual_review'] ?? false);
        $update = $db->prepare(
            "UPDATE payment_orders SET gateway_invoice_id = ?, status = CASE WHEN status = 'verification_required' THEN 'pending' ELSE status END
             WHERE id = ? AND status IN ('pending', 'verification_required')"
        );
        $update->execute([$invoiceId, $orderId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('The crypto invoice could not be linked to its FlowFi order.');
        }
    }
    $_SESSION['flowfi_orders'][$reference] = true;
    flowfi_json([
        'gateway' => $gateway,
        'mode' => $mode,
        'reference' => $reference,
        'invoice_id' => $invoiceId,
        'checkout_url' => 'https://blockpayne.payhub.com.ng/pay/' . rawurlencode($invoiceId),
        'manual_review' => $manualReview,
        'reused' => !empty($order['_reused']),
    ], 201);
} catch (Throwable $exception) {
    error_log('FlowFi checkout initialization failed: ' . $exception->getMessage());
    if (isset($orderId) && $gateway === 'blockpayne_crypto' && empty($invoiceId)) {
        $update = $db->prepare(
            "UPDATE payment_orders SET status = 'verification_required' WHERE id = ? AND status = 'pending'"
        );
        $update->execute([$orderId]);
        flowfi_json([
            'error' => 'The crypto invoice result is uncertain. Do not retry this checkout; contact the venue with reference ' . $reference . '.',
            'reference' => $reference,
        ], 502);
    }
    flowfi_json(['error' => 'Checkout could not be started. Please try again or contact the venue.'], 503);
}
