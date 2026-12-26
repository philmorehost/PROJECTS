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
flowfi_admin_guard($admin, 'view_orders');
$businessId = (int)$admin['business_id'];
$canManageOrders = flowfi_admin_can($admin, 'manage_orders');
$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    if (!$canManageOrders) {
        flowfi_admin_forbid();
    }
    $action = (string)($_POST['action'] ?? '');
    $orderId = (int)($_POST['order_id'] ?? 0);

    if ($action === 'verify' && $orderId > 0) {
        $statement = $db->prepare('SELECT * FROM payment_orders WHERE id = ? AND business_id = ? LIMIT 1');
        $statement->execute([$orderId, $businessId]);
        $order = $statement->fetch();
        if ($order) {
            try {
                $result = flowfi_reconcile_order($db, $order, true);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'order_verify', $order['reference'] . ' → ' . $result);
                $_SESSION['flowfi_admin_flash'] = 'Verification for ' . $order['reference'] . ': ' . $result;
            } catch (Throwable $exception) {
                error_log('FlowFi admin verify failed: ' . $exception->getMessage());
                $_SESSION['flowfi_admin_flash'] = 'Verification failed for ' . $order['reference'] . '. Check the error log.';
            }
        }
    } elseif ($action === 'refund' && $orderId > 0) {
        $reason = trim((string)($_POST['reason'] ?? ''));
        if ($reason === '') {
            $reason = 'Refunded by admin';
        }
        try {
            $statement = $db->prepare('SELECT reference FROM payment_orders WHERE id = ? AND business_id = ? LIMIT 1');
            $statement->execute([$orderId, $businessId]);
            $reference = (string)($statement->fetchColumn() ?: '');
            if ($reference !== '' && flowfi_refund_order($db, $orderId, $reason, (int)$admin['id'])) {
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'order_refund', $reference . ' — ' . $reason);
                $_SESSION['flowfi_admin_flash'] = 'Order ' . $reference . ' marked refunded and its subscription cancelled.';
            } elseif ($reference !== '') {
                $_SESSION['flowfi_admin_flash'] = 'Only paid orders can be marked refunded.';
            }
        } catch (Throwable $exception) {
            error_log('FlowFi admin refund failed: ' . $exception->getMessage());
            $_SESSION['flowfi_admin_flash'] = 'Refund could not be recorded. Check the error log.';
        }
    }
    $query = (string)($_POST['return_query'] ?? '');
    header('Location: /admin/orders.php' . ($query !== '' ? '?' . $query : ''));
    exit;
}

$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

$statusFilter = (string)($_GET['status'] ?? '');
$gatewayFilter = (string)($_GET['gateway'] ?? '');
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 30;

$validStatuses = ['pending', 'paid', 'failed', 'verification_required', 'expired', 'refunded'];
$where = ['o.business_id = ?'];
$params = [$businessId];
if (in_array($statusFilter, $validStatuses, true)) {
    $where[] = 'o.status = ?';
    $params[] = $statusFilter;
}
if (in_array($gatewayFilter, ['payhub_ngn', 'blockpayne_crypto', 'voucher'], true)) {
    $where[] = 'o.gateway = ?';
    $params[] = $gatewayFilter;
}
if ($search !== '') {
    $where[] = '(o.reference LIKE ? OR o.buyer_email LIKE ? OR o.gateway_reference LIKE ? OR o.gateway_invoice_id LIKE ?)';
    $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
    array_push($params, $like, $like, $like, $like);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$count = $db->prepare("SELECT COUNT(*) FROM payment_orders o $whereSql");
$count->execute($params);
$total = (int)$count->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;
$returnQuery = http_build_query(array_filter([
    'status' => $statusFilter,
    'gateway' => $gatewayFilter,
    'q' => $search,
    'page' => $page > 1 ? $page : null,
], static fn($v) => $v !== null && $v !== ''));

$list = $db->prepare(
    "SELECT o.*, p.name AS package_name
     FROM payment_orders o
     JOIN packages p ON p.id = o.package_id
     $whereSql
     ORDER BY o.id DESC
     LIMIT $perPage OFFSET $offset"
);
$list->execute($params);
$orders = $list->fetchAll();

function flowfi_admin_order_badge(string $status): string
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
    <title>Orders — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">PAYMENTS</span>
            <h1>Orders</h1>
            <p class="admin-sub"><?= $total ?> order<?= $total === 1 ? '' : 's' ?> found. Amounts are in Naira; timestamps are UTC.</p>
        </div>
        <a class="button button-light" href="/admin/orders.php">Reset filters</a>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>

    <form class="admin-filters" method="get" action="/admin/orders.php">
        <label class="sr-only" for="f-q">Search orders</label>
        <input id="f-q" name="q" type="search" placeholder="Reference, email, gateway id" value="<?= flowfi_h($search) ?>">
        <label class="sr-only" for="f-status">Status</label>
        <select id="f-status" name="status">
            <option value="">All statuses</option>
            <?php foreach ($validStatuses as $option): ?>
                <option value="<?= flowfi_h($option) ?>"<?= $statusFilter === $option ? ' selected' : '' ?>><?= flowfi_h($option) ?></option>
            <?php endforeach; ?>
        </select>
        <label class="sr-only" for="f-gateway">Gateway</label>
        <select id="f-gateway" name="gateway">
            <option value="">All gateways</option>
            <option value="payhub_ngn"<?= $gatewayFilter === 'payhub_ngn' ? ' selected' : '' ?>>Payhub Naira</option>
            <option value="blockpayne_crypto"<?= $gatewayFilter === 'blockpayne_crypto' ? ' selected' : '' ?>>BlockPayne Crypto</option>
            <option value="voucher"<?= $gatewayFilter === 'voucher' ? ' selected' : '' ?>>Voucher</option>
        </select>
        <button class="button button-dark" type="submit">Filter</button>
    </form>

    <div class="admin-panel">
        <?php if (!$orders): ?>
            <p class="admin-empty">No orders match these filters.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead>
                    <tr>
                        <th>Reference</th><th>Buyer</th><th>Plan</th><th>Amount</th><th>Gateway</th><th>Status</th><th>Created (UTC)</th><th>Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($orders as $order): ?>
                        <?php
                        $status = (string)$order['status'];
                        $gatewayRef = (string)($order['gateway_reference'] ?? '');
                        $invoiceId = (string)($order['gateway_invoice_id'] ?? '');
                        ?>
                        <tr>
                            <td class="mono">
                                <?= flowfi_h((string)$order['reference']) ?>
                                <?php if ($gatewayRef !== ''): ?><small class="cell-sub">gw: <?= flowfi_h($gatewayRef) ?></small><?php endif; ?>
                                <?php if ($invoiceId !== ''): ?><small class="cell-sub">inv: <?= flowfi_h($invoiceId) ?></small><?php endif; ?>
                            </td>
                            <td><?= flowfi_h((string)$order['buyer_email']) ?></td>
                            <td><?= flowfi_h((string)$order['package_name']) ?></td>
                            <td><?= flowfi_h(flowfi_format_kobo((int)$order['amount_kobo'])) ?></td>
                            <td><?= flowfi_h(flowfi_gateway_label((string)$order['gateway'])) ?></td>
                            <td>
                                <span class="badge <?= flowfi_admin_order_badge($status) ?>"><?= flowfi_h($status) ?></span>
                                <?php if (!empty($order['paid_at'])): ?><small class="cell-sub">paid <?= flowfi_h((string)$order['paid_at']) ?></small><?php endif; ?>
                            </td>
                            <td><?= flowfi_h((string)$order['created_at']) ?></td>
                            <td class="actions-cell">
                                <?php if ($canManageOrders && in_array($status, ['pending', 'verification_required'], true)): ?>
                                    <form method="post" action="/admin/orders.php">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="verify">
                                        <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                        <input type="hidden" name="return_query" value="<?= flowfi_h($returnQuery) ?>">
                                        <button class="link-button" type="submit">Verify now</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($canManageOrders && $status === 'paid'): ?>
                                    <form method="post" action="/admin/orders.php" class="refund-form">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="refund">
                                        <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
                                        <input type="hidden" name="return_query" value="<?= flowfi_h($returnQuery) ?>">
                                        <input type="text" name="reason" placeholder="Refund reason" maxlength="255" required>
                                        <button class="link-button link-danger" type="submit">Mark refunded</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1): ?>
                <nav class="pager" aria-label="Pagination">
                    <?php for ($i = 1; $i <= $pages; $i++): ?>
                        <?php $qs = http_build_query(array_filter(['status' => $statusFilter, 'gateway' => $gatewayFilter, 'q' => $search, 'page' => $i])); ?>
                        <a href="/admin/orders.php?<?= flowfi_h($qs) ?>"<?= $i === $page ? ' class="is-current" aria-current="page"' : '' ?>><?= $i ?></a>
                    <?php endfor; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
