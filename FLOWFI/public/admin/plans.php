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
flowfi_admin_guard($admin, 'manage_plans');
$businessId = (int)$admin['business_id'];
$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();
$formErrors = [];
$editing = null;
$form = [
    'id' => 0,
    'name' => '',
    'description' => '',
    'price_naira' => '',
    'duration_minutes' => '60',
    'data_limit_mb' => '',
    'speed_down_kbps' => '',
    'speed_up_kbps' => '',
    'sort_order' => '0',
    'is_active' => '1',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'toggle') {
        $planId = (int)($_POST['plan_id'] ?? 0);
        $db->prepare('UPDATE packages SET is_active = 1 - is_active WHERE id = ? AND business_id = ?')->execute([$planId, $businessId]);
        flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'plan_toggle', 'Plan #' . $planId);
        $_SESSION['flowfi_admin_flash'] = 'Plan availability updated.';
        header('Location: /admin/plans.php');
        exit;
    }

    if ($action === 'save') {
        $form['id'] = (int)($_POST['plan_id'] ?? 0);
        $form['name'] = trim((string)($_POST['name'] ?? ''));
        $form['description'] = trim((string)($_POST['description'] ?? ''));
        $form['price_naira'] = trim((string)($_POST['price_naira'] ?? ''));
        $form['duration_minutes'] = trim((string)($_POST['duration_minutes'] ?? ''));
        $form['data_limit_mb'] = trim((string)($_POST['data_limit_mb'] ?? ''));
        $form['speed_down_kbps'] = trim((string)($_POST['speed_down_kbps'] ?? ''));
        $form['speed_up_kbps'] = trim((string)($_POST['speed_up_kbps'] ?? ''));
        $form['sort_order'] = trim((string)($_POST['sort_order'] ?? '0'));
        $form['is_active'] = isset($_POST['is_active']) ? '1' : '0';

        $priceKobo = flowfi_parse_naira_to_kobo($form['price_naira']);
        $duration = flowfi_nonnegative_integer($form['duration_minutes']);
        $dataLimit = $form['data_limit_mb'] === '' ? null : flowfi_nonnegative_integer($form['data_limit_mb']);
        $speedDown = $form['speed_down_kbps'] === '' ? null : flowfi_nonnegative_integer($form['speed_down_kbps']);
        $speedUp = $form['speed_up_kbps'] === '' ? null : flowfi_nonnegative_integer($form['speed_up_kbps']);
        $sortOrder = (int)$form['sort_order'];

        if ($form['speed_down_kbps'] !== '' && ($speedDown === null || $speedDown < 1 || $speedDown > 1000000)) {
            $formErrors[] = 'Download speed must be between 1 and 1,000,000 kbps, or leave it blank for no cap.';
        }
        if ($form['speed_up_kbps'] !== '' && ($speedUp === null || $speedUp < 1 || $speedUp > 1000000)) {
            $formErrors[] = 'Upload speed must be between 1 and 1,000,000 kbps, or leave it blank for no cap.';
        }

        if ($form['name'] === '' || flowfi_strlen($form['name']) > 100) {
            $formErrors[] = 'Enter a plan name (up to 100 characters).';
        }
        if (flowfi_strlen($form['description']) > 255) {
            $formErrors[] = 'Keep the description under 256 characters.';
        }
        if ($priceKobo === null || $priceKobo < 100) {
            $formErrors[] = 'Enter a price in Naira, for example 500 or 250.00 (minimum ₦1).';
        }
        if ($duration === null || $duration < 1 || $duration > 525600) {
            $formErrors[] = 'Duration must be between 1 minute and 1 year (525600 minutes).';
        }
        if ($form['data_limit_mb'] !== '' && ($dataLimit === null || $dataLimit < 1)) {
            $formErrors[] = 'Data limit must be a positive number of MB, or leave it blank for unlimited.';
        }
        if (!$formErrors) {
            if ($form['id'] > 0) {
                $exists = $db->prepare('SELECT id FROM packages WHERE id = ? AND business_id = ? LIMIT 1');
                $exists->execute([$form['id'], $businessId]);
                if ($exists->fetchColumn() === false) {
                    $_SESSION['flowfi_admin_flash'] = 'Plan #' . $form['id'] . ' was not found.';
                    header('Location: /admin/plans.php');
                    exit;
                }
                $db->prepare(
                    'UPDATE packages SET name = ?, description = ?, price_kobo = ?, duration_minutes = ?, data_limit_mb = ?, speed_down_kbps = ?, speed_up_kbps = ?, sort_order = ?, is_active = ? WHERE id = ? AND business_id = ?'
                )->execute([
                    $form['name'], $form['description'], $priceKobo, $duration, $dataLimit, $speedDown, $speedUp, $sortOrder, (int)$form['is_active'], $form['id'], $businessId,
                ]);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'plan_update', 'Plan #' . $form['id'] . ' ' . $form['name']);
                $_SESSION['flowfi_admin_flash'] = 'Plan "' . $form['name'] . '" updated.';
            } else {
                $db->prepare(
                    'INSERT INTO packages (business_id, name, description, price_kobo, duration_minutes, data_limit_mb, speed_down_kbps, speed_up_kbps, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $businessId, $form['name'], $form['description'], $priceKobo, $duration, $dataLimit, $speedDown, $speedUp, $sortOrder, (int)$form['is_active'],
                ]);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'plan_create', $form['name']);
                $_SESSION['flowfi_admin_flash'] = 'Plan "' . $form['name'] . '" created.';
            }
            header('Location: /admin/plans.php');
            exit;
        }
    }
}

$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

if (isset($_GET['edit']) && !$formErrors) {
    $statement = $db->prepare('SELECT * FROM packages WHERE id = ? AND business_id = ? LIMIT 1');
    $statement->execute([(int)$_GET['edit'], $businessId]);
    $row = $statement->fetch();
    if ($row) {
        $editing = $row;
        $form = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'description' => (string)$row['description'],
            'price_naira' => number_format(((int)$row['price_kobo']) / 100, 2, '.', ''),
            'duration_minutes' => (string)$row['duration_minutes'],
            'data_limit_mb' => $row['data_limit_mb'] === null ? '' : (string)$row['data_limit_mb'],
            'speed_down_kbps' => ($row['speed_down_kbps'] ?? null) === null ? '' : (string)$row['speed_down_kbps'],
            'speed_up_kbps' => ($row['speed_up_kbps'] ?? null) === null ? '' : (string)$row['speed_up_kbps'],
            'sort_order' => (string)$row['sort_order'],
            'is_active' => (string)$row['is_active'],
        ];
    }
}

$packagesStatement = $db->prepare(
    "SELECT p.*,
            (SELECT COUNT(*) FROM payment_orders o WHERE o.package_id = p.id AND o.business_id = p.business_id AND o.status = 'paid') AS paid_orders,
            (SELECT COUNT(*) FROM subscriptions s WHERE s.package_id = p.id AND s.business_id = p.business_id) AS subscriptions
     FROM packages p WHERE p.business_id = ? ORDER BY p.sort_order, p.id"
);
$packagesStatement->execute([$businessId]);
$packages = $packagesStatement->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Plans — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">CATALOGUE</span>
            <h1>WiFi plans</h1>
            <p class="admin-sub">Prices are stored in kobo and shown to guests in Naira. Changes appear on the portal immediately.</p>
        </div>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>
    <?php if ($formErrors): ?>
        <div class="admin-flash admin-flash-error" role="alert"><?= flowfi_h(implode(' ', $formErrors)) ?></div>
    <?php endif; ?>

    <div class="admin-grid-2">
        <div class="admin-panel">
            <div class="admin-panel-head"><h2>Current plans</h2><span class="admin-panel-link"><?= count($packages) ?> plan<?= count($packages) === 1 ? '' : 's' ?></span></div>
            <?php if (!$packages): ?>
                <p class="admin-empty">No plans yet. Create the first plan on the right.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="admin-table">
                        <thead><tr><th>Plan</th><th>Price</th><th>Duration</th><th>Data</th><th>Orders</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($packages as $plan): ?>
                            <tr>
                                <td><strong><?= flowfi_h((string)$plan['name']) ?></strong><small class="cell-sub"><?= flowfi_h((string)$plan['description']) ?></small></td>
                                <td><?= flowfi_h(flowfi_format_kobo((int)$plan['price_kobo'])) ?></td>
                                <td><?= flowfi_h(flowfi_duration_label((int)$plan['duration_minutes'])) ?></td>
                                <td><?= $plan['data_limit_mb'] === null ? 'Unlimited' : flowfi_h(number_format(((int)$plan['data_limit_mb']) / 1024, 1) . ' GB') ?><?php if (!empty($plan['speed_down_kbps']) || !empty($plan['speed_up_kbps'])): ?><small class="cell-sub"><?= !empty($plan['speed_down_kbps']) ? flowfi_h(number_format((int)$plan['speed_down_kbps'] / 1000, 1) . ' Mbps ↓') : '' ?><?= !empty($plan['speed_up_kbps']) ? ' ' . flowfi_h(number_format((int)$plan['speed_up_kbps'] / 1000, 1) . ' Mbps ↑') : '' ?></small><?php endif; ?></td>
                                <td><?= (int)$plan['paid_orders'] ?></td>
                                <td><span class="badge <?= (int)$plan['is_active'] === 1 ? 'badge-success' : 'badge-muted' ?>"><?= (int)$plan['is_active'] === 1 ? 'Active' : 'Hidden' ?></span></td>
                                <td class="actions-cell">
                                    <a class="link-button" href="/admin/plans.php?edit=<?= (int)$plan['id'] ?>">Edit</a>
                                    <form method="post" action="/admin/plans.php">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="plan_id" value="<?= (int)$plan['id'] ?>">
                                        <button class="link-button" type="submit"><?= (int)$plan['is_active'] === 1 ? 'Hide' : 'Show' ?></button>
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
            <div class="admin-panel-head">
                <h2><?= $form['id'] > 0 ? 'Edit plan' : 'New plan' ?></h2>
                <?php if ($form['id'] > 0): ?><a class="admin-panel-link" href="/admin/plans.php">New plan instead</a><?php endif; ?>
            </div>
            <form method="post" action="/admin/plans.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="plan_id" value="<?= (int)$form['id'] ?>">
                <label for="p-name">Name</label>
                <input id="p-name" name="name" type="text" maxlength="100" required value="<?= flowfi_h($form['name']) ?>" placeholder="Day Pass">
                <label for="p-desc">Description</label>
                <input id="p-desc" name="description" type="text" maxlength="255" value="<?= flowfi_h($form['description']) ?>" placeholder="Reliable WiFi from morning through evening.">
                <div class="admin-form-row">
                    <div>
                        <label for="p-price">Price (₦)</label>
                        <input id="p-price" name="price_naira" type="text" inputmode="decimal" required value="<?= flowfi_h($form['price_naira']) ?>" placeholder="800">
                    </div>
                    <div>
                        <label for="p-duration">Duration (minutes)</label>
                        <input id="p-duration" name="duration_minutes" type="number" min="1" max="525600" required value="<?= flowfi_h($form['duration_minutes']) ?>">
                    </div>
                </div>
                <div class="admin-form-row">
                    <div>
                        <label for="p-data">Data limit (MB, blank = unlimited)</label>
                        <input id="p-data" name="data_limit_mb" type="number" min="1" value="<?= flowfi_h($form['data_limit_mb']) ?>" placeholder="5120">
                    </div>
                    <div>
                        <label for="p-sort">Sort order</label>
                        <input id="p-sort" name="sort_order" type="number" value="<?= flowfi_h($form['sort_order']) ?>">
                    </div>
                </div>
                <div class="admin-form-row">
                    <div>
                        <label for="p-speed-down">Download limit (kbps, blank = full speed)</label>
                        <input id="p-speed-down" name="speed_down_kbps" type="number" min="1" max="1000000" value="<?= flowfi_h($form['speed_down_kbps']) ?>" placeholder="2048">
                    </div>
                    <div>
                        <label for="p-speed-up">Upload limit (kbps, blank = full speed)</label>
                        <input id="p-speed-up" name="speed_up_kbps" type="number" min="1" max="1000000" value="<?= flowfi_h($form['speed_up_kbps']) ?>" placeholder="512">
                    </div>
                </div>
                <label class="admin-check"><input type="checkbox" name="is_active" value="1"<?= $form['is_active'] === '1' ? ' checked' : '' ?>> Show this plan on the guest portal</label>
                <button class="button button-dark" type="submit"><?= $form['id'] > 0 ? 'Save changes' : 'Create plan' ?> <span aria-hidden="true">→</span></button>
            </form>
        </div>
    </div>
</main>
</body>
</html>
