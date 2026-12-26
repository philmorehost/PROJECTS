<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';
require_once dirname(__DIR__, 2) . '/src/Payments/PayhubClient.php';

$admin = flowfi_admin_require();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$hotspotName = flowfi_hotspot_name();
flowfi_admin_guard($admin, 'dashboard');
$businessId = (int)$admin['business_id'];
$db = flowfi_db();

$kpiStatement = $db->prepare(
    "SELECT
        COALESCE(SUM(paid_at >= UTC_DATE()), 0) AS paid_today,
        COALESCE(SUM(paid_at >= (UTC_TIMESTAMP() - INTERVAL 30 DAY)), 0) AS paid_30d,
        COALESCE(SUM(CASE WHEN paid_at >= (UTC_TIMESTAMP() - INTERVAL 30 DAY) THEN amount_kobo ELSE 0 END), 0) AS revenue_30d_kobo,
        COALESCE(SUM(status = 'pending'), 0) AS pending,
        COALESCE(SUM(status = 'verification_required'), 0) AS verification_required,
        COALESCE(SUM(status = 'failed'), 0) AS failed
     FROM payment_orders
     WHERE business_id = ?"
);
$kpiStatement->execute([$businessId]);
$kpi = $kpiStatement->fetch();

$gatewayStatement = $db->prepare(
    "SELECT gateway, COUNT(*) AS orders, COALESCE(SUM(amount_kobo), 0) AS gross_kobo
     FROM payment_orders
     WHERE business_id = ? AND status = 'paid' AND paid_at >= (UTC_TIMESTAMP() - INTERVAL 30 DAY)
     GROUP BY gateway"
);
$gatewayStatement->execute([$businessId]);
$byGateway = $gatewayStatement->fetchAll();
$gatewayTotals = ['payhub_ngn' => ['orders' => 0, 'gross_kobo' => 0], 'blockpayne_crypto' => ['orders' => 0, 'gross_kobo' => 0]];
foreach ($byGateway as $row) {
    $gatewayTotals[(string)$row['gateway']] = ['orders' => (int)$row['orders'], 'gross_kobo' => (int)$row['gross_kobo']];
}

$deviceStatement = $db->prepare(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(connection_status = 'connected'), 0) AS connected,
            COALESCE(SUM(access_state IN ('blocked', 'block_pending')), 0) AS blocked
     FROM devices
     WHERE business_id = ?"
);
$deviceStatement->execute([$businessId]);
$devices = $deviceStatement->fetch();

$activeSubsStatement = $db->prepare(
    "SELECT COUNT(*) FROM subscriptions
     WHERE business_id = ? AND status = 'active' AND starts_at <= UTC_TIMESTAMP() AND ends_at > UTC_TIMESTAMP()"
);
$activeSubsStatement->execute([$businessId]);
$activeSubs = (int)$activeSubsStatement->fetchColumn();

$recentOrdersStatement = $db->prepare(
    "SELECT o.reference, o.buyer_email, o.amount_kobo, o.gateway, o.status, o.created_at, p.name AS package_name
     FROM payment_orders o
     JOIN packages p ON p.id = o.package_id
     WHERE o.business_id = ?
     ORDER BY o.id DESC LIMIT 8"
);
$recentOrdersStatement->execute([$businessId]);
$recentOrders = $recentOrdersStatement->fetchAll();

$recentAuditStatement = $db->prepare(
    "SELECT admin_email, action, details, created_at FROM admin_audit
     WHERE business_id = ?
     ORDER BY id DESC LIMIT 6"
);
$recentAuditStatement->execute([$businessId]);
$recentAudit = $recentAuditStatement->fetchAll();

function flowfi_admin_status_class(string $status): string
{
    return match ($status) {
        'paid' => 'badge-success',
        'pending', 'verification_required' => 'badge-warning',
        'failed', 'expired' => 'badge-muted',
        'refunded' => 'badge-danger',
        default => 'badge-muted',
    };
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Admin dashboard — <?= flowfi_h($hotspotName) ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">ADMIN DASHBOARD</span>
            <h1>Welcome back, <?= flowfi_h((string)$admin['email']) ?>.</h1>
            <p class="admin-sub"><?= flowfi_h((string)$admin['business']['name']) ?> · <?= flowfi_h(ucfirst((string)$admin['business_role'])) ?><?= (string)$admin['business']['slug'] !== 'default' ? ' · Guest portal: /?b=' . flowfi_h((string)$admin['business']['slug']) : '' ?></p>
        </div>
        <a class="button button-dark" href="/admin/orders.php">View orders <span aria-hidden="true">→</span></a>
    </section>

    <section class="kpi-grid" aria-label="Key figures">
        <article class="kpi-card">
            <span class="kpi-label">Revenue · 30 days</span>
            <strong class="kpi-value"><?= flowfi_h(flowfi_format_kobo((int)$kpi['revenue_30d_kobo'])) ?></strong>
            <span class="kpi-note"><?= (int)$kpi['paid_30d'] ?> paid order<?= (int)$kpi['paid_30d'] === 1 ? '' : 's' ?> · <?= (int)$kpi['paid_today'] ?> today</span>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Payhub Naira · 30 days</span>
            <strong class="kpi-value"><?= flowfi_h(flowfi_format_kobo($gatewayTotals['payhub_ngn']['gross_kobo'])) ?></strong>
            <span class="kpi-note"><?= $gatewayTotals['payhub_ngn']['orders'] ?> paid order<?= $gatewayTotals['payhub_ngn']['orders'] === 1 ? '' : 's' ?></span>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">BlockPayne Crypto · 30 days</span>
            <strong class="kpi-value"><?= flowfi_h(flowfi_format_kobo($gatewayTotals['blockpayne_crypto']['gross_kobo'])) ?></strong>
            <span class="kpi-note"><?= $gatewayTotals['blockpayne_crypto']['orders'] ?> paid order<?= $gatewayTotals['blockpayne_crypto']['orders'] === 1 ? '' : 's' ?></span>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Open orders</span>
            <strong class="kpi-value"><?= (int)$kpi['pending'] ?></strong>
            <span class="kpi-note"><?= (int)$kpi['verification_required'] ?> need verification · <?= (int)$kpi['failed'] ?> failed</span>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Devices</span>
            <strong class="kpi-value"><?= (int)$devices['connected'] ?> <small>connected</small></strong>
            <span class="kpi-note"><?= (int)$devices['total'] ?> known · <?= (int)$devices['blocked'] ?> blocked</span>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Active subscriptions</span>
            <strong class="kpi-value"><?= $activeSubs ?></strong>
            <span class="kpi-note">Subscriptions currently within their plan window</span>
        </article>
    </section>

    <section class="admin-panel">
        <div class="admin-panel-head">
            <h2>Recent orders</h2>
            <a class="admin-panel-link" href="/admin/orders.php">All orders <span aria-hidden="true">→</span></a>
        </div>
        <?php if (!$recentOrders): ?>
            <p class="admin-empty">No orders yet. Orders will appear here as soon as a guest starts a checkout.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Reference</th><th>Plan</th><th>Amount</th><th>Gateway</th><th>Status</th><th>Created (UTC)</th></tr></thead>
                    <tbody>
                    <?php foreach ($recentOrders as $order): ?>
                        <tr>
                            <td class="mono"><?= flowfi_h((string)$order['reference']) ?></td>
                            <td><?= flowfi_h((string)$order['package_name']) ?></td>
                            <td><?= flowfi_h(flowfi_format_kobo((int)$order['amount_kobo'])) ?></td>
                            <td><?= flowfi_h(flowfi_gateway_label((string)$order['gateway'])) ?></td>
                            <td><span class="badge <?= flowfi_admin_status_class((string)$order['status']) ?>"><?= flowfi_h((string)$order['status']) ?></span></td>
                            <td><?= flowfi_h((string)$order['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="admin-panel">
        <div class="admin-panel-head">
            <h2>Recent admin activity</h2>
            <?php if (flowfi_admin_can($admin, 'view_audit')): ?>
                <a class="admin-panel-link" href="/admin/audit.php">Audit log <span aria-hidden="true">→</span></a>
            <?php endif; ?>
        </div>
        <?php if (!$recentAudit): ?>
            <p class="admin-empty">No admin activity recorded yet.</p>
        <?php else: ?>
            <ul class="activity-list">
                <?php foreach ($recentAudit as $entry): ?>
                    <li><strong><?= flowfi_h((string)$entry['admin_email']) ?></strong> · <?= flowfi_h((string)$entry['action']) ?> <span class="muted"><?= flowfi_h((string)$entry['details']) ?></span> <time><?= flowfi_h((string)$entry['created_at']) ?></time></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
