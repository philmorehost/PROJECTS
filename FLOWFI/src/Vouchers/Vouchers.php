<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/Networking/DevicePolicy.php';

const FLOWFI_VOUCHER_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O/1/I
const FLOWFI_VOUCHER_LENGTH = 12;

/**
 * Normalises a voucher code: uppercase, letters/digits only. Codes are stored
 * unformatted (XXXXXXXXXXXX); display adds dashes every 4 characters.
 */
function flowfi_voucher_normalize(string $code): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
}

function flowfi_voucher_format(string $normalized): string
{
    return implode('-', str_split($normalized, 4));
}

function flowfi_voucher_generate_code(): string
{
    $alphabet = FLOWFI_VOUCHER_ALPHABET;
    $max = strlen($alphabet) - 1;
    $code = '';
    for ($i = 0; $i < FLOWFI_VOUCHER_LENGTH; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return $code;
}

/**
 * Creates a batch of unused vouchers for a package.
 * $expiresAt is a UTC 'Y-m-d H:i:s' string or null for no expiry.
 */
function flowfi_voucher_create_batch(
    PDO $db,
    int $packageId,
    int $quantity,
    ?string $expiresAt,
    string $name,
    string $note,
    int $adminId,
    string $adminEmail,
    int $businessId = 0
): array {
    if ($quantity < 1 || $quantity > 1000) {
        throw new InvalidArgumentException('Quantity must be between 1 and 1000.');
    }
    if ($businessId > 0) {
        $package = $db->prepare('SELECT id, name, business_id FROM packages WHERE id = ? AND business_id = ? LIMIT 1');
        $package->execute([$packageId, $businessId]);
    } else {
        $package = $db->prepare('SELECT id, name, business_id FROM packages WHERE id = ? LIMIT 1');
        $package->execute([$packageId]);
    }
    $packageRow = $package->fetch();
    if (!$packageRow) {
        throw new InvalidArgumentException('Choose an existing plan for the voucher batch.');
    }
    $businessId = $businessId > 0 ? $businessId : (int)($packageRow['business_id'] ?? 0);
    if ($expiresAt !== null) {
        $timestamp = strtotime($expiresAt . ' UTC');
        if ($timestamp === false || $timestamp < time()) {
            throw new InvalidArgumentException('Expiry must be a future date (UTC).');
        }
        $expiresAt = gmdate('Y-m-d H:i:s', $timestamp);
    }

    $db->beginTransaction();
    try {
        $insertBatch = $db->prepare(
            'INSERT INTO voucher_batches (business_id, package_id, name, quantity, note, expires_at, created_by, created_by_email)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insertBatch->execute([
            $businessId > 0 ? $businessId : null,
            $packageId,
            substr(trim($name) !== '' ? trim($name) : 'Voucher batch', 0, 100),
            $quantity,
            substr(trim($note), 0, 255),
            $expiresAt,
            $adminId > 0 ? $adminId : null,
            substr($adminEmail, 0, 254),
        ]);
        $batchId = (int)$db->lastInsertId();

        $insert = $db->prepare(
            'INSERT INTO vouchers (business_id, batch_id, package_id, code, expires_at) VALUES (?, ?, ?, ?, ?)'
        );
        $created = 0;
        $attempts = 0;
        $maxAttempts = $quantity * 5;
        while ($created < $quantity && $attempts < $maxAttempts) {
            $attempts++;
            $code = flowfi_voucher_generate_code();
            try {
                $insert->execute([$businessId > 0 ? $businessId : null, $batchId, $packageId, $code, $expiresAt]);
                $created++;
            } catch (PDOException $exception) {
                // unique collision on code: retry; anything else is a real error
                if ((int)($exception->errorInfo[1] ?? 0) !== 1062) {
                    throw $exception;
                }
            }
        }
        if ($created !== $quantity) {
            throw new RuntimeException('Could not generate a unique set of voucher codes; try again.');
        }
        $db->commit();
        return ['batch_id' => $batchId, 'created' => $created, 'package_name' => (string)$packageRow['name']];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function flowfi_voucher_revoke(PDO $db, int $voucherId, ?int $businessId = null): bool
{
    $sql = "UPDATE vouchers SET status = 'revoked' WHERE id = ? AND status = 'unused'";
    $params = [$voucherId];
    if ($businessId !== null) {
        $sql .= ' AND business_id = ?';
        $params[] = $businessId;
    }
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->rowCount() === 1;
}

function flowfi_voucher_revoke_batch(PDO $db, int $batchId, ?int $businessId = null): int
{
    $sql = "UPDATE vouchers SET status = 'revoked' WHERE batch_id = ? AND status = 'unused'";
    $params = [$batchId];
    if ($businessId !== null) {
        $sql .= ' AND business_id = ?';
        $params[] = $businessId;
    }
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->rowCount();
}

/**
 * Redeems a voucher code for an email address (and optional captive-portal MAC).
 * Creates a paid order (gateway = voucher, amount 0), a subscription and, when the
 * device MAC is known, binds and unblocks that device.
 *
 * Returns ['ok' => bool, 'error' => string, ...details].
 */
function flowfi_voucher_redeem(PDO $db, string $code, string $email, string $deviceMac = '', string $ip = '', int $scopeBusinessId = 0): array
{
    $normalized = flowfi_voucher_normalize($code);
    $email = strtolower(trim($email));
    if (strlen($normalized) < 8 || !preg_match('/^[A-Z0-9]+$/', $normalized)) {
        return ['ok' => false, 'error' => 'Enter a valid voucher code.'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Enter a valid email address for your receipt.'];
    }
    $deviceMac = strtoupper(str_replace('-', ':', trim($deviceMac)));
    if ($deviceMac !== '' && !preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $deviceMac)) {
        $deviceMac = '';
    }

    $db->beginTransaction();
    try {
        $statement = $db->prepare(
            'SELECT v.*, p.name AS package_name, p.duration_minutes, p.data_limit_mb, p.speed_down_kbps, p.speed_up_kbps,
                    COALESCE(v.business_id, p.business_id) AS effective_business_id
             FROM vouchers v JOIN packages p ON p.id = v.package_id
             WHERE v.code = ? FOR UPDATE'
        );
        $statement->execute([$normalized]);
        $voucher = $statement->fetch();
        if (!$voucher) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'That voucher code was not found. Check the code and try again.'];
        }
        $businessId = (int)($voucher['effective_business_id'] ?? 0);
        if ($scopeBusinessId > 0 && $businessId > 0 && $businessId !== $scopeBusinessId) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'That voucher code is not valid for this venue. Check the code and try again.'];
        }
        if ($voucher['status'] === 'redeemed') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'That voucher code has already been used.'];
        }
        if ($voucher['status'] === 'revoked') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'That voucher code is no longer valid.'];
        }
        if ($voucher['status'] === 'expired'
            || ($voucher['expires_at'] !== null && strtotime((string)$voucher['expires_at'] . ' UTC') !== false
                && strtotime((string)$voucher['expires_at'] . ' UTC') < time())
        ) {
            $db->prepare("UPDATE vouchers SET status = 'expired' WHERE id = ? AND status = 'unused'")->execute([(int)$voucher['id']]);
            $db->commit();
            return ['ok' => false, 'error' => 'That voucher code has expired.'];
        }

        $reference = 'FF-' . strtoupper(bin2hex(random_bytes(12)));
        $insertOrder = $db->prepare(
            "INSERT INTO payment_orders
               (business_id, reference, package_id, buyer_email, amount_kobo, gateway, gateway_reference, device_mac, status, fulfillment_status, paid_at)
             VALUES (?, ?, ?, ?, 0, 'voucher', ?, ?, 'paid', 'pending', UTC_TIMESTAMP())"
        );
        $insertOrder->execute([
            $businessId > 0 ? $businessId : null,
            $reference,
            (int)$voucher['package_id'],
            $email,
            'VOUCHER-' . (int)$voucher['id'],
            $deviceMac !== '' ? $deviceMac : null,
        ]);
        $orderId = (int)$db->lastInsertId();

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
            throw new RuntimeException('The voucher could not be turned into a subscription.');
        }

        $claimed = $db->prepare(
            "UPDATE vouchers SET status = 'redeemed', redeemed_at = UTC_TIMESTAMP(), redeemed_email = ?,
                                 redeemed_order_id = ?, redeemed_ip = ?
             WHERE id = ? AND status = 'unused'"
        );
        $claimed->execute([$email, $orderId, $ip !== '' ? substr($ip, 0, 45) : null, (int)$voucher['id']]);
        if ($claimed->rowCount() !== 1) {
            throw new RuntimeException('The voucher was redeemed by another request.');
        }

        $db->prepare("UPDATE payment_orders SET fulfillment_status = 'active' WHERE id = ?")->execute([$orderId]);

        $speedPayload = flowfi_speed_action_payload($voucher);
        $queueUnblock = static function (int $deviceId, string $routerId) use ($db, $speedPayload): void {
            flowfi_queue_router_action($db, $routerId, $deviceId, 'unblock');
            if ($speedPayload !== null) {
                flowfi_queue_router_action($db, $routerId, $deviceId, 'throttle', $speedPayload);
            }
        };

        if ($deviceMac !== '') {
            $claim = $db->prepare(
                'SELECT id, router_id FROM devices
                 WHERE mac_address = ? AND business_id = ? AND (subscriber_email IS NULL OR subscriber_email = ?)
                 FOR UPDATE'
            );
            $claim->execute([$deviceMac, $businessId, $email]);
            foreach ($claim->fetchAll() as $device) {
                $db->prepare(
                    "UPDATE devices SET subscriber_email = ?, access_state = 'unblock_pending', block_reason = NULL WHERE id = ?"
                )->execute([$email, (int)$device['id']]);
                $queueUnblock((int)$device['id'], (string)$device['router_id']);
            }
        }

        $devices = $db->prepare(
            "SELECT id, router_id FROM devices
             WHERE subscriber_email = ? AND business_id = ? AND access_state IN ('blocked', 'block_pending')
             FOR UPDATE"
        );
        $devices->execute([$email, $businessId]);
        foreach ($devices->fetchAll() as $device) {
            $db->prepare("UPDATE devices SET access_state = 'unblock_pending' WHERE id = ?")->execute([(int)$device['id']]);
            $queueUnblock((int)$device['id'], (string)$device['router_id']);
        }

        $db->commit();
        flowfi_set_runtime_business_id($businessId > 0 ? $businessId : null);

        $endsStmt = $db->prepare('SELECT ends_at FROM subscriptions WHERE payment_order_id = ? LIMIT 1');
        $endsStmt->execute([$orderId]);
        $endsAt = (string)($endsStmt->fetchColumn() ?: '');

        try {
            $orderForMail = [
                'reference' => $reference,
                'amount_kobo' => 0,
                'gateway' => 'voucher',
                'paid_at' => gmdate('Y-m-d H:i:s'),
            ];
            $packageForMail = ['name' => (string)$voucher['package_name'], 'duration_minutes' => (int)$voucher['duration_minutes']];
            $body = flowfi_mail_shell(
                'Voucher redeemed — ' . (string)$voucher['package_name'],
                'Your WiFi voucher was redeemed. Here are the details of your plan.',
                flowfi_mail_receipt_html($orderForMail, $packageForMail)
            );
            flowfi_mail_queue($db, 'receipt', $email, 'Your ' . flowfi_hotspot_name() . ' voucher receipt — ' . $reference, $body);
        } catch (Throwable $exception) {
            error_log('FlowFi voucher receipt queue failed: ' . $exception->getMessage());
        }

        return [
            'ok' => true,
            'reference' => $reference,
            'order_id' => $orderId,
            'package_name' => (string)$voucher['package_name'],
            'duration_minutes' => (int)$voucher['duration_minutes'],
            'subscription_ends_at' => $endsAt,
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}
