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
flowfi_admin_guard($admin, 'manage_structure');
$businessId = (int)$admin['business_id'];
$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();
$errors = [];
$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

function flowfi_structure_unique_branch_slug(PDO $db, int $businessId, string $base): string
{
    $base = substr(flowfi_slugify($base, 'branch'), 0, 56);
    $candidate = $base;
    $suffix = 2;
    $check = $db->prepare('SELECT COUNT(*) FROM branches WHERE business_id = ? AND slug = ?');
    while (true) {
        $check->execute([$businessId, $candidate]);
        if ((int)$check->fetchColumn() === 0) {
            return $candidate;
        }
        $candidate = substr($base, 0, 48) . '-' . $suffix;
        $suffix++;
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add_branch') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '' || flowfi_strlen($name) > 100) {
            $errors[] = 'Enter a branch name between 1 and 100 characters.';
        } else {
            $slug = flowfi_structure_unique_branch_slug($db, $businessId, $name);
            $db->prepare('INSERT INTO branches (business_id, name, slug) VALUES (?, ?, ?)')
               ->execute([$businessId, $name, $slug]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'branch_create', $name);
            $_SESSION['flowfi_admin_flash'] = 'Branch "' . $name . '" added.';
            header('Location: /admin/structure.php');
            exit;
        }
    } elseif ($action === 'delete_branch') {
        $branchId = (int)($_POST['branch_id'] ?? 0);
        $owner = $db->prepare('SELECT id FROM branches WHERE id = ? AND business_id = ? LIMIT 1');
        $owner->execute([$branchId, $businessId]);
        if ($owner->fetchColumn() === false) {
            $_SESSION['flowfi_admin_flash'] = 'That branch was not found.';
        } else {
            $locations = $db->prepare('SELECT COUNT(*) FROM locations WHERE branch_id = ? AND business_id = ?');
            $locations->execute([$branchId, $businessId]);
            $gateways = $db->prepare('SELECT COUNT(*) FROM gateways WHERE branch_id = ? AND business_id = ?');
            $gateways->execute([$branchId, $businessId]);
            if ((int)$locations->fetchColumn() > 0 || (int)$gateways->fetchColumn() > 0) {
                $_SESSION['flowfi_admin_flash'] = 'Remove the branch’s locations and gateways before deleting it.';
            } else {
                $db->prepare('DELETE FROM branches WHERE id = ? AND business_id = ?')->execute([$branchId, $businessId]);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'branch_delete', 'Branch #' . $branchId);
                $_SESSION['flowfi_admin_flash'] = 'Branch removed.';
            }
        }
        header('Location: /admin/structure.php');
        exit;
    } elseif ($action === 'add_location') {
        $branchId = (int)($_POST['branch_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $address = trim((string)($_POST['address'] ?? ''));
        $branch = $db->prepare('SELECT id FROM branches WHERE id = ? AND business_id = ? LIMIT 1');
        $branch->execute([$branchId, $businessId]);
        if ($branch->fetchColumn() === false) {
            $errors[] = 'Choose one of this business’s branches.';
        } elseif ($name === '' || flowfi_strlen($name) > 100) {
            $errors[] = 'Enter a location name between 1 and 100 characters.';
        } elseif (flowfi_strlen($address) > 255) {
            $errors[] = 'Keep the address under 256 characters.';
        } else {
            $db->prepare('INSERT INTO locations (business_id, branch_id, name, address) VALUES (?, ?, ?, ?)')
               ->execute([$businessId, $branchId, $name, $address]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'location_create', $name);
            $_SESSION['flowfi_admin_flash'] = 'Location "' . $name . '" added.';
            header('Location: /admin/structure.php');
            exit;
        }
    } elseif ($action === 'delete_location') {
        $locationId = (int)($_POST['location_id'] ?? 0);
        $owner = $db->prepare('SELECT id FROM locations WHERE id = ? AND business_id = ? LIMIT 1');
        $owner->execute([$locationId, $businessId]);
        if ($owner->fetchColumn() === false) {
            $_SESSION['flowfi_admin_flash'] = 'That location was not found.';
        } else {
            $gateways = $db->prepare('SELECT COUNT(*) FROM gateways WHERE location_id = ? AND business_id = ?');
            $gateways->execute([$locationId, $businessId]);
            if ((int)$gateways->fetchColumn() > 0) {
                $_SESSION['flowfi_admin_flash'] = 'Move or remove the location’s gateways before deleting it.';
            } else {
                $db->prepare('DELETE FROM locations WHERE id = ? AND business_id = ?')->execute([$locationId, $businessId]);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'location_delete', 'Location #' . $locationId);
                $_SESSION['flowfi_admin_flash'] = 'Location removed.';
            }
        }
        header('Location: /admin/structure.php');
        exit;
    } elseif ($action === 'add_gateway') {
        $name = trim((string)($_POST['name'] ?? ''));
        $routerId = trim((string)($_POST['router_id'] ?? ''));
        $vendor = trim((string)($_POST['vendor'] ?? ''));
        $branchId = (int)($_POST['branch_id'] ?? 0);
        $locationId = (int)($_POST['location_id'] ?? 0);
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        if ($name === '' || flowfi_strlen($name) > 100) {
            $errors[] = 'Enter a gateway name between 1 and 100 characters.';
        }
        if (flowfi_strlen($vendor) > 40) {
            $errors[] = 'Keep the vendor under 41 characters.';
        }
        if ($routerId !== '' && !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $routerId)) {
            $errors[] = 'Router IDs may use letters, numbers, dots, underscores and hyphens (up to 64 characters).';
        }
        $resolvedBranch = null;
        if ($branchId > 0) {
            $branch = $db->prepare('SELECT id FROM branches WHERE id = ? AND business_id = ? LIMIT 1');
            $branch->execute([$branchId, $businessId]);
            $resolvedBranch = (int)($branch->fetchColumn() ?: 0) ?: null;
            if ($resolvedBranch === null) {
                $errors[] = 'Choose one of this business’s branches, or leave it blank.';
            }
        }
        $resolvedLocation = null;
        if ($locationId > 0) {
            $location = $db->prepare('SELECT id, branch_id FROM locations WHERE id = ? AND business_id = ? LIMIT 1');
            $location->execute([$locationId, $businessId]);
            $locationRow = $location->fetch() ?: null;
            if ($locationRow === null) {
                $errors[] = 'Choose one of this business’s locations, or leave it blank.';
            } else {
                $resolvedLocation = (int)$locationRow['id'];
                if ($resolvedBranch === null) {
                    $resolvedBranch = (int)$locationRow['branch_id'];
                } elseif ($resolvedBranch !== (int)$locationRow['branch_id']) {
                    $errors[] = 'The location does not belong to the selected branch.';
                }
            }
        }
        if ($routerId !== '') {
            $taken = $db->prepare('SELECT id FROM gateways WHERE router_id = ? LIMIT 1');
            $taken->execute([$routerId]);
            if ($taken->fetchColumn() !== false) {
                $errors[] = 'That router ID is already assigned to another gateway.';
            }
        }
        if (!$errors) {
            $db->prepare(
                'INSERT INTO gateways (business_id, branch_id, location_id, name, router_id, vendor, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $businessId,
                $resolvedBranch,
                $resolvedLocation,
                $name,
                $routerId === '' ? null : $routerId,
                $vendor,
                $isActive,
            ]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'gateway_create', $name . ($routerId !== '' ? ' (' . $routerId . ')' : ''));
            $_SESSION['flowfi_admin_flash'] = 'Gateway "' . $name . '" added.';
            header('Location: /admin/structure.php');
            exit;
        }
    } elseif ($action === 'toggle_gateway') {
        $gatewayId = (int)($_POST['gateway_id'] ?? 0);
        $db->prepare('UPDATE gateways SET is_active = 1 - is_active WHERE id = ? AND business_id = ?')
           ->execute([$gatewayId, $businessId]);
        flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'gateway_toggle', 'Gateway #' . $gatewayId);
        $_SESSION['flowfi_admin_flash'] = 'Gateway status updated.';
        header('Location: /admin/structure.php');
        exit;
    } elseif ($action === 'delete_gateway') {
        $gatewayId = (int)($_POST['gateway_id'] ?? 0);
        $owner = $db->prepare('SELECT id FROM gateways WHERE id = ? AND business_id = ? LIMIT 1');
        $owner->execute([$gatewayId, $businessId]);
        if ($owner->fetchColumn() === false) {
            $_SESSION['flowfi_admin_flash'] = 'That gateway was not found.';
        } else {
            $inUse = false;
            foreach (['devices', 'payment_orders', 'subscriptions', 'voucher_batches', 'vouchers', 'router_events', 'router_actions'] as $table) {
                $check = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE gateway_id = ?");
                $check->execute([$gatewayId]);
                if ((int)$check->fetchColumn() > 0) {
                    $inUse = true;
                    break;
                }
            }
            if ($inUse) {
                $_SESSION['flowfi_admin_flash'] = 'This gateway has recorded activity. Deactivate it instead of deleting.';
            } else {
                $db->prepare('DELETE FROM gateways WHERE id = ? AND business_id = ?')->execute([$gatewayId, $businessId]);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'gateway_delete', 'Gateway #' . $gatewayId);
                $_SESSION['flowfi_admin_flash'] = 'Gateway removed.';
            }
        }
        header('Location: /admin/structure.php');
        exit;
    }
}

$branches = $db->prepare(
    'SELECT b.*,
            (SELECT COUNT(*) FROM locations l WHERE l.branch_id = b.id AND l.business_id = b.business_id) AS location_count,
            (SELECT COUNT(*) FROM gateways g WHERE g.branch_id = b.id AND g.business_id = b.business_id) AS gateway_count
     FROM branches b WHERE b.business_id = ? ORDER BY b.id'
);
$branches->execute([$businessId]);
$branchRows = $branches->fetchAll();

$locations = $db->prepare(
    'SELECT l.*, b.name AS branch_name
     FROM locations l JOIN branches b ON b.id = l.branch_id
     WHERE l.business_id = ? ORDER BY b.id, l.id'
);
$locations->execute([$businessId]);
$locationRows = $locations->fetchAll();

$gateways = $db->prepare(
    'SELECT g.*, b.name AS branch_name, l.name AS location_name,
            (SELECT COUNT(*) FROM devices d WHERE d.gateway_id = g.id) AS device_count
     FROM gateways g
     LEFT JOIN branches b ON b.id = g.branch_id
     LEFT JOIN locations l ON l.id = g.location_id
     WHERE g.business_id = ? ORDER BY g.id'
);
$gateways->execute([$businessId]);
$gatewayRows = $gateways->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Structure — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">BUSINESS STRUCTURE</span>
            <h1>Structure</h1>
            <p class="admin-sub">Branches, locations and gateways for <strong><?= flowfi_h((string)($admin['business']['name'] ?? $hotspotName)) ?></strong>. Each gateway maps a router ID to this business so router events and orders stay isolated.</p>
        </div>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="admin-flash admin-flash-error" role="alert"><?= flowfi_h(implode(' ', $errors)) ?></div><?php endif; ?>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Gateways</h2><span class="admin-panel-link"><?= count($gatewayRows) ?> total</span></div>
        <?php if (!$gatewayRows): ?>
            <p class="admin-empty">No gateways yet. Add one below and enter the router ID your accounting adapter sends.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Gateway</th><th>Router ID</th><th>Branch / location</th><th>Devices</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($gatewayRows as $gateway): ?>
                        <tr>
                            <td><strong><?= flowfi_h((string)$gateway['name']) ?></strong><?php if ((string)$gateway['vendor'] !== ''): ?><span class="cell-sub"><?= flowfi_h((string)$gateway['vendor']) ?></span><?php endif; ?></td>
                            <td><?php if ($gateway['router_id'] !== null && (string)$gateway['router_id'] !== ''): ?><span class="mono"><?= flowfi_h((string)$gateway['router_id']) ?></span><?php else: ?><span class="muted">Not assigned</span><?php endif; ?></td>
                            <td><?= flowfi_h((string)($gateway['branch_name'] ?? '—')) ?><span class="cell-sub"><?= flowfi_h((string)($gateway['location_name'] ?? 'No location')) ?></span></td>
                            <td><?= (int)$gateway['device_count'] ?></td>
                            <td><span class="badge <?= (int)$gateway['is_active'] === 1 ? 'badge-success' : 'badge-muted' ?>"><?= (int)$gateway['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                            <td class="actions-cell">
                                <form method="post" action="/admin/structure.php">
                                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_gateway">
                                    <input type="hidden" name="gateway_id" value="<?= (int)$gateway['id'] ?>">
                                    <button class="link-button" type="submit"><?= (int)$gateway['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                                <form method="post" action="/admin/structure.php" onsubmit="return confirm('Delete this gateway?');">
                                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                    <input type="hidden" name="action" value="delete_gateway">
                                    <input type="hidden" name="gateway_id" value="<?= (int)$gateway['id'] ?>">
                                    <button class="link-button link-danger" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="admin-grid-2">
        <div class="admin-panel">
            <div class="admin-panel-head"><h2>Add gateway</h2></div>
            <form method="post" action="/admin/structure.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                <input type="hidden" name="action" value="add_gateway">
                <div class="admin-form-row">
                    <div>
                        <label for="gw-name">Gateway name</label>
                        <input id="gw-name" name="name" type="text" maxlength="100" required placeholder="Lobby router">
                    </div>
                    <div>
                        <label for="gw-router">Router ID (optional)</label>
                        <input id="gw-router" name="router_id" type="text" maxlength="64" placeholder="router-lobby-01">
                    </div>
                </div>
                <div class="admin-form-row">
                    <div>
                        <label for="gw-branch">Branch</label>
                        <select id="gw-branch" name="branch_id">
                            <option value="0">No branch</option>
                            <?php foreach ($branchRows as $branch): ?>
                                <option value="<?= (int)$branch['id'] ?>"><?= flowfi_h((string)$branch['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="gw-location">Location</label>
                        <select id="gw-location" name="location_id">
                            <option value="0">No location</option>
                            <?php foreach ($locationRows as $location): ?>
                                <option value="<?= (int)$location['id'] ?>"><?= flowfi_h((string)$location['branch_name'] . ' · ' . (string)$location['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <label for="gw-vendor">Vendor / adapter (optional)</label>
                <input id="gw-vendor" name="vendor" type="text" maxlength="40" placeholder="MikroTik">
                <label class="admin-check"><input type="checkbox" name="is_active" value="1" checked> Active</label>
                <p class="admin-hint">The router ID must match the <code>router_id</code> your router adapter sends in signed events. Leave it blank until the router is ready.</p>
                <button class="button button-dark" type="submit">Add gateway</button>
            </form>
        </div>

        <div class="admin-panel">
            <div class="admin-panel-head"><h2>Branches</h2><span class="admin-panel-link"><?= count($branchRows) ?> total</span></div>
            <?php if (!$branchRows): ?>
                <p class="admin-empty">No branches yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="admin-table">
                        <thead><tr><th>Branch</th><th>Locations</th><th>Gateways</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($branchRows as $branch): ?>
                            <tr>
                                <td><strong><?= flowfi_h((string)$branch['name']) ?></strong><span class="cell-sub mono"><?= flowfi_h((string)$branch['slug']) ?></span></td>
                                <td><?= (int)$branch['location_count'] ?></td>
                                <td><?= (int)$branch['gateway_count'] ?></td>
                                <td class="actions-cell">
                                    <form method="post" action="/admin/structure.php" onsubmit="return confirm('Delete this branch?');">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="delete_branch">
                                        <input type="hidden" name="branch_id" value="<?= (int)$branch['id'] ?>">
                                        <button class="link-button link-danger" type="submit">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <form method="post" action="/admin/structure.php" class="admin-form admin-form-inline">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                <input type="hidden" name="action" value="add_branch">
                <label for="branch-name">New branch</label>
                <input id="branch-name" name="name" type="text" maxlength="100" required placeholder="Ikeja branch">
                <button class="button button-dark" type="submit">Add branch</button>
            </form>
        </div>
    </div>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Locations</h2><span class="admin-panel-link"><?= count($locationRows) ?> total</span></div>
        <?php if (!$locationRows): ?>
            <p class="admin-empty">No locations yet. Locations belong to a branch and group physical venues.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Location</th><th>Branch</th><th>Address</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($locationRows as $location): ?>
                        <tr>
                            <td><strong><?= flowfi_h((string)$location['name']) ?></strong></td>
                            <td><?= flowfi_h((string)$location['branch_name']) ?></td>
                            <td><?= (string)$location['address'] !== '' ? flowfi_h((string)$location['address']) : '<span class="muted">—</span>' ?></td>
                            <td class="actions-cell">
                                <form method="post" action="/admin/structure.php" onsubmit="return confirm('Delete this location?');">
                                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                    <input type="hidden" name="action" value="delete_location">
                                    <input type="hidden" name="location_id" value="<?= (int)$location['id'] ?>">
                                    <button class="link-button link-danger" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <form method="post" action="/admin/structure.php" class="admin-form admin-form-inline">
            <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
            <input type="hidden" name="action" value="add_location">
            <label for="loc-branch">New location</label>
            <select id="loc-branch" name="branch_id" required>
                <?php foreach ($branchRows as $branch): ?>
                    <option value="<?= (int)$branch['id'] ?>"><?= flowfi_h((string)$branch['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input name="name" type="text" maxlength="100" required placeholder="Location name">
            <input name="address" type="text" maxlength="255" placeholder="Address (optional)">
            <button class="button button-dark" type="submit">Add location</button>
        </form>
    </div>
</main>
</body>
</html>
