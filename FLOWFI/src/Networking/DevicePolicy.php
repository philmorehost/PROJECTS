<?php
declare(strict_types=1);

const FLOWFI_FREE_WINDOW_BYTES = 1073741824;

/**
 * The subscription currently in force for a subscriber email, with its
 * package's speed profile. Includes quota counters for data-limited plans.
 */
function flowfi_active_subscription(PDO $db, ?string $email, ?int $businessId = null): ?array
{
    if ($email === null || $email === '') {
        return null;
    }

    $sql = "SELECT s.id, s.business_id, s.package_id, s.starts_at, s.ends_at, s.data_limit_bytes, s.data_used_bytes,
                   p.name AS package_name, p.speed_down_kbps, p.speed_up_kbps
            FROM subscriptions s
            JOIN packages p ON p.id = s.package_id
            WHERE s.customer_email = ? AND s.status = 'active'
              AND s.starts_at <= UTC_TIMESTAMP() AND s.ends_at > UTC_TIMESTAMP()";
    $params = [$email];
    if ($businessId !== null) {
        $sql .= ' AND s.business_id = ?';
        $params[] = $businessId;
    }
    $sql .= ' ORDER BY s.ends_at DESC LIMIT 1';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $subscription = $statement->fetch();
    return $subscription ?: null;
}

/**
 * Payload for a throttle router action. Null when the plan has no speed cap
 * (which the adapter reads as "remove any limit" when sent explicitly).
 */
function flowfi_speed_action_payload(?array $subscription): ?array
{
    if (!$subscription) {
        return null;
    }
    $down = $subscription['speed_down_kbps'] ?? null;
    $up = $subscription['speed_up_kbps'] ?? null;
    if ($down === null && $up === null) {
        return null;
    }
    return [
        'down_kbps' => $down === null ? null : (int)$down,
        'up_kbps' => $up === null ? null : (int)$up,
    ];
}

/**
 * Queues a router action. A pending action of the same type (and, for throttle,
 * the same payload) for the same device is not queued twice.
 */
function flowfi_queue_router_action(PDO $db, string $routerId, int $deviceId, string $action, ?array $payload = null): void
{
    if (!in_array($action, ['block', 'unblock', 'throttle'], true)) {
        throw new InvalidArgumentException('Unsupported router action.');
    }

    $payloadJson = null;
    if ($action === 'throttle' && $payload !== null) {
        $payloadJson = json_encode([
            'down_kbps' => isset($payload['down_kbps']) ? (int)$payload['down_kbps'] : null,
            'up_kbps' => isset($payload['up_kbps']) ? (int)$payload['up_kbps'] : null,
        ], JSON_UNESCAPED_SLASHES);
    }

    $existing = $db->prepare(
        "SELECT payload FROM router_actions
         WHERE device_id = ? AND action = ? AND status = 'pending' LIMIT 1"
    );
    $existing->execute([$deviceId, $action]);
    $pending = $existing->fetch();
    if ($pending !== false && ($payloadJson === null || $pending['payload'] === $payloadJson)) {
        return; // equivalent action already waiting for the adapter
    }

    $businessId = null;
    $gatewayId = null;
    try {
        $gateway = flowfi_resolve_gateway($db, $routerId);
        if ($gateway) {
            $businessId = (int)$gateway['business_id'];
            $gatewayId = (int)$gateway['id'];
        }
    } catch (Throwable) {
    }

    $statement = $db->prepare(
        'INSERT INTO router_actions (business_id, gateway_id, router_id, device_id, action, payload, status)
         VALUES (?, ?, ?, ?, ?, ?, \'pending\')'
    );
    $statement->execute([$businessId, $gatewayId, $routerId, $deviceId, $action, $payloadJson]);
}

/**
 * The policy snapshot returned with every router event and used by the adapter
 * as the continuous, authoritative state for the device.
 */
function flowfi_device_policy_snapshot(PDO $db, array $device): array
{
    $businessId = isset($device['business_id']) && $device['business_id'] !== null ? (int)$device['business_id'] : null;
    $subscription = flowfi_active_subscription($db, $device['subscriber_email'] ?? null, $businessId);
    $usageStatement = $db->prepare(
        'SELECT COALESCE(SUM(bytes_used), 0) AS bytes_used,
                COALESCE(SUM(bytes_used), 0) >= ? AS limit_reached
         FROM device_usage
         WHERE device_id = ? AND observed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)'
    );
    $usageStatement->execute([FLOWFI_FREE_WINDOW_BYTES, (int)$device['id']]);
    $usage = $usageStatement->fetch();

    $accessState = (string)$device['access_state'];
    $action = match ($accessState) {
        'blocked', 'block_pending' => 'block',
        'unblock_pending' => 'unblock',
        default => 'allow',
    };

    $dataLimit = $subscription !== null && $subscription['data_limit_bytes'] !== null
        ? (int)$subscription['data_limit_bytes']
        : null;
    $dataUsed = $subscription !== null ? (int)$subscription['data_used_bytes'] : 0;
    $dataRemaining = $dataLimit === null ? null : max(0, $dataLimit - $dataUsed);
    $speeds = flowfi_speed_action_payload($subscription);

    return [
        'subscription_status' => $subscription ? 'active' : 'none',
        'subscription_ends_at' => $subscription['ends_at'] ?? null,
        'subscription_plan' => $subscription['package_name'] ?? null,
        'data_used_bytes' => (string)$dataUsed,
        'data_limit_bytes' => $dataLimit === null ? null : (string)$dataLimit,
        'data_remaining_bytes' => $dataRemaining === null ? null : (string)$dataRemaining,
        'quota_exhausted' => (($device['block_reason'] ?? '') === 'data_quota_exhausted'),
        'speed_down_kbps' => $speeds['down_kbps'] ?? null,
        'speed_up_kbps' => $speeds['up_kbps'] ?? null,
        'usage_bytes_last_hour' => (string)($usage['bytes_used'] ?? '0'),
        'usage_limit_reached' => (bool)($usage['limit_reached'] ?? false),
        'usage_bytes_total' => (string)$device['total_bytes'],
        'access_state' => $accessState,
        'action' => $action,
        'block_reason' => $device['block_reason'] ?? null,
    ];
}
