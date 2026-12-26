<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';

$admin = flowfi_admin_require();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$hotspotName = flowfi_hotspot_name();
flowfi_admin_guard($admin, 'view_audit');
$businessId = (int)$admin['business_id'];
$db = flowfi_db();
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$countStatement = $db->prepare('SELECT COUNT(*) FROM admin_audit WHERE business_id = ?');
$countStatement->execute([$businessId]);
$total = (int)$countStatement->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;
$rowsStatement = $db->prepare(
    "SELECT admin_email, action, details, ip_address, created_at FROM admin_audit
     WHERE business_id = ? ORDER BY id DESC LIMIT $perPage OFFSET $offset"
);
$rowsStatement->execute([$businessId]);
$rows = $rowsStatement->fetchAll();

$eventsStatement = $db->prepare(
    "SELECT e.gateway, e.event_type, e.reference, e.signature_valid, e.created_at
     FROM payment_events e
     WHERE EXISTS (SELECT 1 FROM payment_orders o WHERE o.reference = e.reference AND o.business_id = ?)
     ORDER BY e.id DESC LIMIT 40"
);
$eventsStatement->execute([$businessId]);
$webhookEvents = $eventsStatement->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Audit log — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">ACTIVITY</span>
            <h1>Audit log</h1>
            <p class="admin-sub"><?= $total ?> admin action<?= $total === 1 ? '' : 's' ?> recorded. Times are UTC.</p>
        </div>
    </section>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Admin actions</h2></div>
        <?php if (!$rows): ?>
            <p class="admin-empty">No admin actions recorded yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Time (UTC)</th><th>Admin</th><th>Action</th><th>Details</th><th>IP</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><?= flowfi_h((string)$row['created_at']) ?></td>
                            <td><?= flowfi_h((string)$row['admin_email']) ?></td>
                            <td><code><?= flowfi_h((string)$row['action']) ?></code></td>
                            <td><?= flowfi_h((string)$row['details']) ?></td>
                            <td class="mono"><?= flowfi_h((string)($row['ip_address'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1): ?>
                <nav class="pager" aria-label="Pagination">
                    <?php for ($i = 1; $i <= $pages; $i++): ?>
                        <a href="/admin/audit.php?page=<?= $i ?>"<?= $i === $page ? ' class="is-current" aria-current="page"' : '' ?>><?= $i ?></a>
                    <?php endfor; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Recent payment webhook events</h2></div>
        <?php if (!$webhookEvents): ?>
            <p class="admin-empty">No webhook events recorded yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Time (UTC)</th><th>Gateway</th><th>Event</th><th>Reference</th><th>Signature</th></tr></thead>
                    <tbody>
                    <?php foreach ($webhookEvents as $event): ?>
                        <tr>
                            <td><?= flowfi_h((string)$event['created_at']) ?></td>
                            <td><?= flowfi_h(flowfi_gateway_label((string)$event['gateway'])) ?></td>
                            <td><code><?= flowfi_h((string)$event['event_type']) ?></code></td>
                            <td class="mono"><?= flowfi_h((string)($event['reference'] ?? '—')) ?></td>
                            <td><span class="badge <?= (int)$event['signature_valid'] === 1 ? 'badge-success' : 'badge-danger' ?>"><?= (int)$event['signature_valid'] === 1 ? 'valid' : 'invalid' ?></span></td>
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
