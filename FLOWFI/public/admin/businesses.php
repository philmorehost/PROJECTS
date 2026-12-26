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

if (!flowfi_admin_is_super($admin)) {
    flowfi_admin_forbid('Only platform super-admins can manage businesses.');
}

$hotspotName = flowfi_hotspot_name();
$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();
$errors = [];
$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $businessId = (int)($_POST['business_id'] ?? 0);

    if ($action === 'create_business') {
        $name = trim((string)($_POST['name'] ?? ''));
        $slugInput = strtolower(trim((string)($_POST['slug'] ?? '')));
        if ($name === '' || flowfi_strlen($name) > 100) {
            $errors[] = 'Enter a business name between 1 and 100 characters.';
        } elseif ($slugInput !== '' && !preg_match('/^[a-z0-9-]{1,64}$/', $slugInput)) {
            $errors[] = 'The portal slug may only contain lowercase letters, numbers and hyphens (up to 64 characters).';
        } else {
            try {
                $newBusinessId = flowfi_create_business($db, $name, $slugInput === '' ? null : $slugInput, true);
                $slugLookup = $db->prepare('SELECT slug FROM businesses WHERE id = ?');
                $slugLookup->execute([$newBusinessId]);
                $newSlug = (string)$slugLookup->fetchColumn();
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'business_create', $name . ' (' . $newSlug . ')');
                $_SESSION['flowfi_admin_flash'] = 'Business "' . $name . '" created with a starter branch, location and gateway.';
                header('Location: /admin/businesses.php');
                exit;
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('FlowFi business create failed: ' . $exception->getMessage());
                $errors[] = 'The business could not be created. Try again.';
            }
        }
    } elseif ($action === 'toggle_status') {
        $lookup = $db->prepare('SELECT id, name, slug, status FROM businesses WHERE id = ? LIMIT 1');
        $lookup->execute([$businessId]);
        $business = $lookup->fetch() ?: null;
        if ($business === null) {
            $_SESSION['flowfi_admin_flash'] = 'That business was not found.';
        } else {
            $nextStatus = (string)$business['status'] === 'active' ? 'suspended' : 'active';
            if ($nextStatus === 'suspended') {
                $active = $db->prepare("SELECT COUNT(*) FROM businesses WHERE status = 'active' AND id <> ?");
                $active->execute([$businessId]);
                if ((int)$active->fetchColumn() === 0) {
                    $_SESSION['flowfi_admin_flash'] = 'At least one business must stay active.';
                    header('Location: /admin/businesses.php');
                    exit;
                }
            }
            $db->prepare('UPDATE businesses SET status = ? WHERE id = ?')->execute([$nextStatus, $businessId]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'business_status', (string)$business['slug'] . ' → ' . $nextStatus, $businessId);
            $_SESSION['flowfi_admin_flash'] = '"' . (string)$business['name'] . '" is now ' . $nextStatus . '.';
            if ($nextStatus === 'suspended' && (int)($_SESSION['flowfi_business_id'] ?? 0) === $businessId) {
                unset($_SESSION['flowfi_business_id']);
            }
        }
        header('Location: /admin/businesses.php');
        exit;
    }
}

$businesses = $db->query(
    'SELECT b.*,
            (SELECT COUNT(*) FROM branches br WHERE br.business_id = b.id) AS branch_count,
            (SELECT COUNT(*) FROM gateways g WHERE g.business_id = b.id) AS gateway_count,
            (SELECT COUNT(*) FROM packages p WHERE p.business_id = b.id) AS package_count,
            (SELECT COUNT(*) FROM devices d WHERE d.business_id = b.id) AS device_count,
            (SELECT COUNT(*) FROM payment_orders o WHERE o.business_id = b.id) AS order_count
     FROM businesses b ORDER BY b.id'
)->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Businesses — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">PLATFORM</span>
            <h1>Businesses</h1>
            <p class="admin-sub">Every business is a separate hotspot operator with its own branches, plans, orders, vouchers, devices and staff. Guests reach a business portal through <code>/?b=slug</code> (the default business stays at <code>/</code>).</p>
        </div>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="admin-flash admin-flash-error" role="alert"><?= flowfi_h(implode(' ', $errors)) ?></div><?php endif; ?>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>All businesses</h2><span class="admin-panel-link"><?= count($businesses) ?> total</span></div>
        <?php if (!$businesses): ?>
            <p class="admin-empty">No businesses have been created yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Business</th><th>Portal</th><th>Branches</th><th>Gateways</th><th>Plans</th><th>Devices</th><th>Orders</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($businesses as $business): ?>
                        <?php
                        $slug = (string)$business['slug'];
                        $portalHref = $slug === 'default' ? '/' : '/?b=' . rawurlencode($slug);
                        $isActive = (string)$business['status'] === 'active';
                        $isCurrent = (int)$business['id'] === (int)$admin['business_id'];
                        ?>
                        <tr>
                            <td>
                                <strong><?= flowfi_h((string)$business['name']) ?></strong>
                                <?php if ($isCurrent): ?><span class="badge badge-muted">Current</span><?php endif; ?>
                                <span class="cell-sub">Created <?= flowfi_h((string)$business['created_at']) ?></span>
                            </td>
                            <td><a class="link-button" href="<?= flowfi_h($portalHref) ?>" target="_blank" rel="noopener"><?= flowfi_h('/?b=' . $slug) ?></a></td>
                            <td><?= (int)$business['branch_count'] ?></td>
                            <td><?= (int)$business['gateway_count'] ?></td>
                            <td><?= (int)$business['package_count'] ?></td>
                            <td><?= (int)$business['device_count'] ?></td>
                            <td><?= (int)$business['order_count'] ?></td>
                            <td><span class="badge <?= $isActive ? 'badge-success' : 'badge-danger' ?>"><?= $isActive ? 'Active' : 'Suspended' ?></span></td>
                            <td class="actions-cell">
                                <form method="post" action="/admin/switch-business.php">
                                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                    <input type="hidden" name="business_id" value="<?= (int)$business['id'] ?>">
                                    <button class="link-button" type="submit">Open admin</button>
                                </form>
                                <form method="post" action="/admin/businesses.php"<?= $isActive ? ' onsubmit="return confirm(\'Suspend this business? Its portal and staff sign-in for this business will stop working.\');"' : '' ?>>
                                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_status">
                                    <input type="hidden" name="business_id" value="<?= (int)$business['id'] ?>">
                                    <button class="link-button <?= $isActive ? 'link-danger' : '' ?>" type="submit"><?= $isActive ? 'Suspend' : 'Reactivate' ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Add business</h2></div>
        <form method="post" action="/admin/businesses.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
            <input type="hidden" name="action" value="create_business">
            <div class="admin-form-row">
                <div>
                    <label for="biz-name">Business name</label>
                    <input id="biz-name" name="name" type="text" maxlength="100" required placeholder="Acme Hotspots">
                </div>
                <div>
                    <label for="biz-slug">Portal slug (optional)</label>
                    <input id="biz-slug" name="slug" type="text" maxlength="64" pattern="[a-z0-9-]{1,64}" placeholder="acme-hotspots">
                </div>
            </div>
            <p class="admin-hint">The slug appears in guest links as <code>/?b=slug</code>. Leave it blank to derive one from the name. Each new business starts with a Main branch, Main location and an unassigned Main gateway. Assign staff and per-business brand under the business’s own Staff and Settings pages.</p>
            <button class="button button-dark" type="submit">Create business</button>
        </form>
    </div>
</main>
</body>
</html>
