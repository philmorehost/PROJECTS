<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';

flowfi_require_installed(true);
require_once dirname(__DIR__, 2) . '/src/Networking/DevicePolicy.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$rawBody = file_get_contents('php://input');
$secret = flowfi_env('FLOWFI_ROUTER_WEBHOOK_SECRET', '');
$signature = strtolower(trim((string)($_SERVER['HTTP_X_FLOWFI_SIGNATURE'] ?? '')));
if (!is_string($rawBody) || strlen($rawBody) > 16384) {
    flowfi_json(['error' => 'The event body is too large.'], 413);
}
if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature)) {
    flowfi_json(['error' => 'Invalid router signature.'], 401);
}

try {
    $event = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    flowfi_json(['error' => 'Send a valid JSON event.'], 400);
}
if (!is_array($event)) {
    flowfi_json(['error' => 'Send a JSON object.'], 400);
}

$routerId = trim((string)($event['router_id'] ?? ''));
$eventId = trim((string)($event['event_id'] ?? ''));
$sessionKey = trim((string)($event['session_id'] ?? ''));
$eventType = (string)($event['event'] ?? '');
$mac = strtoupper(str_replace('-', ':', trim((string)($event['mac_address'] ?? ''))));
$sequence = flowfi_nonnegative_integer($event['sequence_no'] ?? null);
$inputBytes = flowfi_nonnegative_integer($event['input_bytes'] ?? null);
$outputBytes = flowfi_nonnegative_integer($event['output_bytes'] ?? null);
$ipAddress = trim((string)($event['ip_address'] ?? ''));
$email = strtolower(trim((string)($event['subscriber_email'] ?? '')));

if (
    !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $routerId) ||
    !preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $eventId) ||
    !preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $sessionKey) ||
    !in_array($eventType, ['start', 'interim', 'stop'], true) ||
    !preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac) ||
    $sequence === null || $sequence < 1 ||
    $inputBytes === null || $outputBytes === null ||
    $inputBytes > PHP_INT_MAX - $outputBytes ||
    ($ipAddress !== '' && filter_var($ipAddress, FILTER_VALIDATE_IP) === false) ||
    ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false)
) {
    flowfi_json(['error' => 'The router event has invalid identity, address, sequence, or counters.'], 422);
}

$businessId = 0;
try {
    $db = flowfi_db();
    $gateway = flowfi_resolve_gateway($db, $routerId);
    if ($gateway === null) {
        $gateway = flowfi_register_gateway_for_router($db, $routerId);
    }
    if ($gateway === null) {
        flowfi_json(['error' => 'Unknown router_id. Register this gateway in the admin area first.'], 403);
    }
    $businessId = (int)$gateway['business_id'];
    $gatewayId = (int)$gateway['id'];
    flowfi_set_runtime_business_id($businessId);
    $db->beginTransaction();

    $receipt = $db->prepare('INSERT IGNORE INTO router_events (business_id, gateway_id, router_id, event_id) VALUES (?, ?, ?, ?)');
    $receipt->execute([$businessId, $gatewayId, $routerId, $eventId]);
    $deviceKey = 'mac:' . $mac;

    if ($receipt->rowCount() === 0) {
        $existing = $db->prepare(
            'SELECT * FROM devices WHERE router_id = ? AND identity_key = ? AND business_id = ? LIMIT 1'
        );
        $existing->execute([$routerId, $deviceKey, $businessId]);
        $device = $existing->fetch();
        $db->commit();
        if (!$device) {
            flowfi_json(['received' => true, 'duplicate' => true, 'action' => 'none']);
        }
        flowfi_json([
            'received' => true,
            'duplicate' => true,
            'device_id' => (int)$device['id'],
            'router_id' => $routerId,
        ] + flowfi_device_policy_snapshot($db, $device));
    }

    $sessionQuery = $db->prepare(
        'SELECT * FROM device_sessions WHERE router_id = ? AND session_key = ? FOR UPDATE'
    );
    $sessionQuery->execute([$routerId, $sessionKey]);
    $session = $sessionQuery->fetch();
    $connectionStatus = $eventType === 'stop' ? 'disconnected' : 'connected';
    if ($session) {
        $deviceQuery = $db->prepare('SELECT * FROM devices WHERE id = ? FOR UPDATE');
        $deviceQuery->execute([(int)$session['device_id']]);
        $device = $deviceQuery->fetch();
        if (!$device || $device['identity_key'] !== $deviceKey) {
            throw new RuntimeException('The router session identity did not match its device.');
        }
        if ($session['status'] === 'disconnected' || $sequence <= (int)$session['sequence_no']) {
            $db->commit();
            flowfi_json([
                'received' => true,
                'stale' => true,
                'device_id' => (int)$device['id'],
                'router_id' => $routerId,
            ] + flowfi_device_policy_snapshot($db, $device));
        }

        $deviceUpdate = $db->prepare(
            'UPDATE devices
             SET subscriber_email = COALESCE(?, subscriber_email),
                 current_ip = COALESCE(?, current_ip),
                 connection_status = ?, last_seen_at = UTC_TIMESTAMP()
             WHERE id = ?'
        );
        $deviceUpdate->execute([
            $email === '' ? null : $email,
            $ipAddress === '' ? null : $ipAddress,
            $connectionStatus,
            (int)$device['id'],
        ]);
        if ($email !== '') {
            $device['subscriber_email'] = $email;
        }
        if ($ipAddress !== '') {
            $device['current_ip'] = $ipAddress;
        }
    } else {
        $upsert = $db->prepare(
            "INSERT INTO devices
               (business_id, gateway_id, router_id, identity_key, mac_address, subscriber_email, current_ip,
                connection_status, last_seen_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
               mac_address = VALUES(mac_address),
               subscriber_email = VALUES(subscriber_email),
               current_ip = COALESCE(VALUES(current_ip), current_ip),
               connection_status = VALUES(connection_status),
               last_seen_at = UTC_TIMESTAMP()"
        );
        $upsert->execute([
            $businessId,
            $gatewayId,
            $routerId,
            $deviceKey,
            $mac,
            $email === '' ? null : $email,
            $ipAddress === '' ? null : $ipAddress,
            $connectionStatus,
        ]);
        $deviceQuery = $db->prepare(
            'SELECT * FROM devices WHERE router_id = ? AND identity_key = ? AND business_id = ? FOR UPDATE'
        );
        $deviceQuery->execute([$routerId, $deviceKey, $businessId]);
        $device = $deviceQuery->fetch();
        if (!$device) {
            throw new RuntimeException('The device record could not be loaded.');
        }
    }

    $counterReset = false;
    $deltaInput = $inputBytes;
    $deltaOutput = $outputBytes;
    $sessionStatus = $connectionStatus;

    if (!$session) {
        $sessionInsert = $db->prepare(
            'INSERT INTO device_sessions
               (device_id, router_id, session_key, status, input_bytes, output_bytes,
                sequence_no, started_at, last_report_at, ended_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(),
                     IF(? = \'stop\', UTC_TIMESTAMP(), NULL))'
        );
        $sessionInsert->execute([
            (int)$device['id'],
            $routerId,
            $sessionKey,
            $sessionStatus,
            $inputBytes,
            $outputBytes,
            $sequence,
            $eventType,
        ]);
        $sessionId = (int)$db->lastInsertId();
    } else {
        $sessionId = (int)$session['id'];
        $previousInput = (int)$session['input_bytes'];
        $previousOutput = (int)$session['output_bytes'];
        $counterReset = $inputBytes < $previousInput || $outputBytes < $previousOutput;
        $deltaInput = $inputBytes >= $previousInput ? $inputBytes - $previousInput : $inputBytes;
        $deltaOutput = $outputBytes >= $previousOutput ? $outputBytes - $previousOutput : $outputBytes;
        $sessionUpdate = $db->prepare(
            "UPDATE device_sessions SET status = ?, input_bytes = ?, output_bytes = ?,
               sequence_no = ?, last_report_at = UTC_TIMESTAMP(),
               ended_at = IF(? = 'stop', UTC_TIMESTAMP(), NULL)
             WHERE id = ?"
        );
        $sessionUpdate->execute([
            $sessionStatus,
            $inputBytes,
            $outputBytes,
            $sequence,
            $eventType,
            $sessionId,
        ]);
    }

    if ($deltaInput > PHP_INT_MAX - $deltaOutput) {
        throw new RuntimeException('The reported usage delta exceeds the supported range.');
    }
    $deltaBytes = $deltaInput + $deltaOutput;
    if ($deltaBytes > 0) {
        $usageInsert = $db->prepare(
            'INSERT INTO device_usage (device_id, session_id, bytes_used, observed_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP())'
        );
        $usageInsert->execute([(int)$device['id'], $sessionId, $deltaBytes]);
        $totalUpdate = $db->prepare('UPDATE devices SET total_bytes = total_bytes + ? WHERE id = ?');
        $totalUpdate->execute([$deltaBytes, (int)$device['id']]);
    }

    $subscription = flowfi_active_subscription($db, $device['subscriber_email'] ?? null, $businessId);
    $accessState = (string)$device['access_state'];
    $blockReason = $device['block_reason'];

    // Count this event's usage against the active subscription's data quota.
    if ($subscription && $subscription['data_limit_bytes'] !== null && $deltaBytes > 0) {
        $db->prepare('UPDATE subscriptions SET data_used_bytes = data_used_bytes + ? WHERE id = ?')
           ->execute([$deltaBytes, (int)$subscription['id']]);
        $subscription['data_used_bytes'] = (int)$subscription['data_used_bytes'] + $deltaBytes;
    }

    // Quota reached: close the subscription and block the device until a new plan is bought.
    $quotaExhausted = false;
    if ($subscription && $subscription['data_limit_bytes'] !== null
        && (int)$subscription['data_used_bytes'] >= (int)$subscription['data_limit_bytes']) {
        $db->prepare(
            "UPDATE subscriptions SET status = 'expired', ended_reason = 'data_quota_exhausted'
             WHERE id = ? AND status = 'active'"
        )->execute([(int)$subscription['id']]);
        $quotaExhausted = true;
        $subscription = flowfi_active_subscription($db, $device['subscriber_email'] ?? null, $businessId);
    }

    $windowQuery = $db->prepare(
        'SELECT COALESCE(SUM(bytes_used), 0) AS bytes_used,
                COALESCE(SUM(bytes_used), 0) >= ? AS limit_reached
         FROM device_usage
         WHERE device_id = ? AND observed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)'
    );
    $windowQuery->execute([FLOWFI_FREE_WINDOW_BYTES, (int)$device['id']]);
    $windowUsage = $windowQuery->fetch();

    if ($subscription) {
        if (in_array($accessState, ['blocked', 'block_pending'], true)) {
            $db->prepare(
                "UPDATE devices SET access_state = 'unblock_pending', block_reason = NULL WHERE id = ?"
            )->execute([(int)$device['id']]);
            flowfi_queue_router_action($db, $routerId, (int)$device['id'], 'unblock');
            $speedPayload = flowfi_speed_action_payload($subscription);
            if ($speedPayload !== null) {
                flowfi_queue_router_action($db, $routerId, (int)$device['id'], 'throttle', $speedPayload);
            }
            $accessState = 'unblock_pending';
            $blockReason = null;
        }
    } elseif ($quotaExhausted && in_array($accessState, ['allowed', 'unblock_pending'], true)) {
        $blockReason = 'data_quota_exhausted';
        $db->prepare(
            "UPDATE devices SET access_state = 'block_pending', block_reason = ? WHERE id = ?"
        )->execute([$blockReason, (int)$device['id']]);
        flowfi_queue_router_action($db, $routerId, (int)$device['id'], 'block');
        $accessState = 'block_pending';
    } elseif (
        !$subscription &&
        ((bool)$windowUsage['limit_reached'] || $counterReset) &&
        in_array($accessState, ['allowed', 'unblock_pending'], true)
    ) {
        $blockReason = $counterReset ? 'accounting_counter_reset' : 'free_usage_limit';
        $db->prepare(
            "UPDATE devices SET access_state = 'block_pending', block_reason = ? WHERE id = ?"
        )->execute([$blockReason, (int)$device['id']]);
        flowfi_queue_router_action($db, $routerId, (int)$device['id'], 'block');
        $accessState = 'block_pending';
    }

    $device['access_state'] = $accessState;
    $device['block_reason'] = $blockReason;
    $device['total_bytes'] = (string)((int)$device['total_bytes'] + $deltaBytes);
    $db->commit();

    $snapshot = flowfi_device_policy_snapshot($db, $device);
    $portalUrl = flowfi_portal_url($mac, (string)($gateway['business_slug'] ?? '')) . '#plans';
    flowfi_json([
        'received' => true,
        'device_id' => (int)$device['id'],
        'router_id' => $routerId,
        'mac_address' => $mac,
        'current_ip' => $ipAddress === '' ? null : $ipAddress,
        'connection_status' => $connectionStatus,
        'subscription_required' => $snapshot['action'] === 'block',
        'portal_url' => $snapshot['action'] === 'block' ? $portalUrl : null,
    ] + $snapshot);
} catch (Throwable $exception) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('FlowFi router event processing failed: ' . $exception->getMessage());
    flowfi_json(['error' => 'The router event could not be processed. Retry with the same event ID.'], 500);
}
