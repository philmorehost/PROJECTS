<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';
require_once dirname(__DIR__, 2) . '/src/Networking/DevicePolicy.php';

$admin = flowfi_admin_require();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$hotspotName = flowfi_hotspot_name();
flowfi_admin_guard($admin, 'manage_devices');
$businessId = (int)$admin['business_id'];
$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $deviceId = (int)($_POST['device_id'] ?? 0);
    $deviceStmt = $db->prepare('SELECT * FROM devices WHERE id = ? AND business_id = ? LIMIT 1');
    $deviceStmt->execute([$deviceId, $businessId]);
    $device = $deviceStmt->fetch();
    if ($device && in_array($action, ['block', 'unblock'], true)) {
        $pendingState = $action === 'block' ? 'block_pending' : 'unblock_pending';
        $db->prepare('UPDATE devices SET access_state = ?, block_reason = ? WHERE id = ? AND business_id = ?')
           ->execute([$pendingState, $action === 'block' ? 'admin_block' : null, $deviceId, $businessId]);
        flowfi_queue_router_action($db, (string)$device['router_id'], $deviceId, $action);
        flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'device_' . $action, (string)$device['mac_address'] . ' @ ' . (string)$device['router_id']);
        $_SESSION['flowfi_admin_flash'] = ucfirst($action) . ' queued for ' . $device['mac_address'] . '. The router adapter will apply it on its next poll.';
    }
    header('Location: /admin/devices.php');
    exit;
}

$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

$devicesStatement = $db->prepare(
    "SELECT d.*,
            (SELECT COUNT(*) FROM router_actions ra WHERE ra.device_id = d.id AND ra.status = 'pending') AS pending_actions,
            (SELECT COALESCE(SUM(du.bytes_used), 0) FROM device_usage du
              WHERE du.device_id = d.id AND du.observed_at >= (UTC_TIMESTAMP() - INTERVAL 1 HOUR)) AS bytes_last_hour,
            (SELECT s.ends_at FROM subscriptions s
              WHERE s.customer_email = d.subscriber_email AND s.business_id = d.business_id AND s.status = 'active'
                AND s.starts_at <= UTC_TIMESTAMP() AND s.ends_at > UTC_TIMESTAMP()
              ORDER BY s.ends_at DESC LIMIT 1) AS subscription_ends_at
     FROM devices d
     WHERE d.business_id = ?
     ORDER BY d.last_seen_at DESC, d.id DESC
     LIMIT 300"
);
$devicesStatement->execute([$businessId]);
$devices = $devicesStatement->fetchAll();

function flowfi_admin_bytes(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Devices — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">NETWORK</span>
            <h1>Connected devices</h1>
            <p class="admin-sub">A device row is created by signed router accounting events from one of your venue adapters. Devices without a subscription are limited to 1 GB per rolling hour.</p>
        </div>
        <a class="button button-light" href="/admin/network-guides.php">Router setup guides</a>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>

    <div class="admin-panel">
        <?php if (!$devices): ?>
            <p class="admin-empty">No devices have reported yet. Once a router/RADIUS adapter posts to <code>/api/router-events.php</code>, devices appear here with their usage and subscription state.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead>
                    <tr><th>Device</th><th>Router</th><th>IP</th><th>State</th><th>Subscriber</th><th>Plan ends (UTC)</th><th>Last hour</th><th>Total</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($devices as $device): ?>
                        <?php
                        $access = (string)$device['access_state'];
                        $badge = match ($access) {
                            'allowed' => 'badge-success',
                            'blocked', 'block_pending' => 'badge-danger',
                            'unblock_pending' => 'badge-warning',
                            default => 'badge-muted',
                        };
                        ?>
                        <tr>
                            <td class="mono"><?= flowfi_h((string)$device['mac_address']) ?></td>
                            <td><?= flowfi_h((string)$device['router_id']) ?></td>
                            <td><?= flowfi_h((string)($device['current_ip'] ?? '—')) ?></td>
                            <td>
                                <span class="badge <?= $badge ?>"><?= flowfi_h(str_replace('_', ' ', $access)) ?></span>
                                <small class="cell-sub"><?= flowfi_h((string)$device['connection_status']) ?><?= $device['block_reason'] ? ' · ' . flowfi_h((string)$device['block_reason']) : '' ?></small>
                            </td>
                            <td><?= $device['subscriber_email'] ? flowfi_h((string)$device['subscriber_email']) : '<span class="muted">—</span>' ?></td>
                            <td><?= $device['subscription_ends_at'] ? flowfi_h((string)$device['subscription_ends_at']) : '<span class="muted">—</span>' ?></td>
                            <td><?= flowfi_h(flowfi_admin_bytes((int)$device['bytes_last_hour'])) ?></td>
                            <td><?= flowfi_h(flowfi_admin_bytes((int)$device['total_bytes'])) ?></td>
                            <td class="actions-cell">
                                <?php if ((int)$device['pending_actions'] > 0): ?><small class="cell-sub"><?= (int)$device['pending_actions'] ?> action pending</small><?php endif; ?>
                                <?php if (in_array($access, ['allowed', 'unblock_pending'], true)): ?>
                                    <form method="post" action="/admin/devices.php">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="block">
                                        <input type="hidden" name="device_id" value="<?= (int)$device['id'] ?>">
                                        <button class="link-button link-danger" type="submit">Block</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="/admin/devices.php">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="unblock">
                                        <input type="hidden" name="device_id" value="<?= (int)$device['id'] ?>">
                                        <button class="link-button" type="submit">Unblock</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
