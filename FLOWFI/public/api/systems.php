<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';

flowfi_require_installed(true);
require_once dirname(__DIR__, 2) . '/src/Networking/DevicePolicy.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    flowfi_json(['error' => 'Method not allowed.'], 405);
}
flowfi_require_bearer('FLOWFI_SYSTEMS_API_KEY');

$afterId = filter_var($_GET['after_id'] ?? 0, FILTER_VALIDATE_INT);
$limit = filter_var($_GET['limit'] ?? 200, FILTER_VALIDATE_INT);
$connection = (string)($_GET['connection'] ?? '');
$subscriptionFilter = (string)($_GET['subscription'] ?? '');
if (
    $afterId === false || $afterId < 0 ||
    $limit === false || $limit < 1 || $limit > 500 ||
    !in_array($connection, ['', 'connected', 'disconnected'], true) ||
    !in_array($subscriptionFilter, ['', 'active', 'none'], true)
) {
    flowfi_json(['error' => 'Invalid inventory filter or pagination value.'], 422);
}

try {
    $db = flowfi_db();
    $where = ['d.id > ?'];
    $parameters = [$afterId];
    if ($connection !== '') {
        $where[] = 'd.connection_status = ?';
        $parameters[] = $connection;
    }
    if ($subscriptionFilter === 'active') {
        $where[] = "EXISTS (
            SELECT 1 FROM subscriptions sx
            WHERE sx.customer_email = d.subscriber_email AND sx.business_id = d.business_id AND sx.status = 'active'
              AND sx.starts_at <= UTC_TIMESTAMP() AND sx.ends_at > UTC_TIMESTAMP()
        )";
    } elseif ($subscriptionFilter === 'none') {
        $where[] = "NOT EXISTS (
            SELECT 1 FROM subscriptions sx
            WHERE sx.customer_email = d.subscriber_email AND sx.business_id = d.business_id AND sx.status = 'active'
              AND sx.starts_at <= UTC_TIMESTAMP() AND sx.ends_at > UTC_TIMESTAMP()
        )";
    }

    $sql = "
        SELECT d.id, d.router_id, d.business_id, d.mac_address, d.subscriber_email, d.current_ip,
               d.connection_status, d.access_state, d.block_reason, d.total_bytes,
               d.last_seen_at,
               s.id AS subscription_id, p.name AS plan_name,
               s.ends_at AS subscription_ends_at, s.data_limit_bytes, s.data_used_bytes,
               COALESCE(u.bytes_last_hour, 0) AS bytes_last_hour
        FROM devices d
        LEFT JOIN subscriptions s ON s.id = (
            SELECT sx.id FROM subscriptions sx
            WHERE sx.customer_email = d.subscriber_email AND sx.business_id = d.business_id AND sx.status = 'active'
              AND sx.starts_at <= UTC_TIMESTAMP() AND sx.ends_at > UTC_TIMESTAMP()
            ORDER BY sx.ends_at DESC LIMIT 1
        )
        LEFT JOIN packages p ON p.id = s.package_id
        LEFT JOIN (
            SELECT device_id, SUM(bytes_used) AS bytes_last_hour
            FROM device_usage
            WHERE observed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
            GROUP BY device_id
        ) u ON u.device_id = d.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY d.id ASC
        LIMIT " . ($limit + 1);
    $statement = $db->prepare($sql);
    $statement->execute($parameters);
    $systems = $statement->fetchAll();
    $hasMore = count($systems) > $limit;
    if ($hasMore) {
        array_pop($systems);
    }

    $summary = $db->query(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(connection_status = 'connected'), 0) AS connected,
                COALESCE(SUM(access_state IN ('blocked', 'block_pending')), 0) AS blocked,
                COALESCE(SUM(
                    NOT EXISTS (
                        SELECT 1 FROM subscriptions sx
                        WHERE sx.customer_email = d.subscriber_email AND sx.business_id = d.business_id AND sx.status = 'active'
                          AND sx.starts_at <= UTC_TIMESTAMP() AND sx.ends_at > UTC_TIMESTAMP()
                    )
                ), 0) AS without_subscription
         FROM devices d"
    )->fetch();

    flowfi_json([
        'systems' => $systems,
        'summary' => [
            'total' => (int)$summary['total'],
            'connected' => (int)$summary['connected'],
            'blocked' => (int)$summary['blocked'],
            'without_subscription' => (int)$summary['without_subscription'],
        ],
        'next_after_id' => $hasMore && $systems ? (int)$systems[count($systems) - 1]['id'] : null,
    ]);
} catch (Throwable $exception) {
    error_log('FlowFi systems inventory failed: ' . $exception->getMessage());
    flowfi_json(['error' => 'The systems inventory is temporarily unavailable.'], 503);
}
