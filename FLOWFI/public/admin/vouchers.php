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
flowfi_admin_guard($admin, 'manage_vouchers');
$businessId = (int)$admin['business_id'];
$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();
$errors = [];
$form = ['package_id' => 0, 'quantity' => '10', 'name' => '', 'note' => '', 'expires_at' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $form['package_id'] = (int)($_POST['package_id'] ?? 0);
        $form['quantity'] = trim((string)($_POST['quantity'] ?? '10'));
        $form['name'] = trim((string)($_POST['name'] ?? ''));
        $form['note'] = trim((string)($_POST['note'] ?? ''));
        $form['expires_at'] = trim((string)($_POST['expires_at'] ?? ''));

        $quantity = flowfi_nonnegative_integer($form['quantity']);
        $expiresAt = null;
        if ($form['expires_at'] !== '') {
            $timestamp = strtotime($form['expires_at'] . ' 23:59:59 UTC');
            $expiresAt = $timestamp !== false ? gmdate('Y-m-d H:i:s', $timestamp) : null;
        }
        if ($quantity === null || $quantity < 1 || $quantity > 1000) {
            $errors[] = 'Quantity must be between 1 and 1000.';
        }
        if ($form['expires_at'] !== '' && $expiresAt === null) {
            $errors[] = 'Enter the expiry date as YYYY-MM-DD.';
        }
        if (!$errors) {
            try {
                $result = flowfi_voucher_create_batch(
                    $db,
                    $form['package_id'],
                    $quantity,
                    $expiresAt,
                    $form['name'],
                    $form['note'],
                    (int)$admin['id'],
                    (string)$admin['email'],
                    $businessId
                );
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'voucher_batch_create',
                    'Batch #' . $result['batch_id'] . ' — ' . $result['created'] . ' × ' . $result['package_name']);
                $_SESSION['flowfi_admin_flash'] = $result['created'] . ' voucher(s) created for "' . $result['package_name'] . '".';
                header('Location: /admin/vouchers.php?batch=' . (int)$result['batch_id']);
                exit;
            } catch (Throwable $exception) {
                $errors[] = $exception instanceof InvalidArgumentException
                    ? $exception->getMessage()
                    : 'The voucher batch could not be created. Check the error log.';
                if (!$exception instanceof InvalidArgumentException) {
                    error_log('FlowFi voucher batch create failed: ' . $exception->getMessage());
                }
            }
        }
    } elseif ($action === 'revoke') {
        $voucherId = (int)($_POST['voucher_id'] ?? 0);
        if (flowfi_voucher_revoke($db, $voucherId, $businessId)) {
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'voucher_revoke', 'Voucher #' . $voucherId);
            $_SESSION['flowfi_admin_flash'] = 'Voucher revoked.';
        }
        $batch = (int)($_POST['batch_id'] ?? 0);
        header('Location: /admin/vouchers.php' . ($batch > 0 ? '?batch=' . $batch : ''));
        exit;
    } elseif ($action === 'revoke_batch') {
        $batchId = (int)($_POST['batch_id'] ?? 0);
        $batchOwner = $db->prepare('SELECT id FROM voucher_batches WHERE id = ? AND business_id = ? LIMIT 1');
        $batchOwner->execute([$batchId, $businessId]);
        $count = $batchOwner->fetchColumn() !== false ? flowfi_voucher_revoke_batch($db, $batchId, $businessId) : 0;
        flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'voucher_batch_revoke', 'Batch #' . $batchId . ' — ' . $count . ' revoked');
        $_SESSION['flowfi_admin_flash'] = $count . ' unused voucher(s) revoked.';
        header('Location: /admin/vouchers.php?batch=' . $batchId);
        exit;
    }

    if ($errors) {
        $form = ['package_id' => $form['package_id'], 'quantity' => $form['quantity'], 'name' => $form['name'], 'note' => $form['note'], 'expires_at' => $form['expires_at']];
    }
}

$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

$packagesStatement = $db->prepare('SELECT id, name, price_kobo, duration_minutes, data_limit_mb FROM packages WHERE business_id = ? ORDER BY sort_order, id');
$packagesStatement->execute([$businessId]);
$packages = $packagesStatement->fetchAll();

$batchId = (int)($_GET['batch'] ?? 0);
$batch = null;
$vouchers = [];
if ($batchId > 0) {
    $statement = $db->prepare(
        'SELECT b.*, p.name AS package_name, p.duration_minutes
         FROM voucher_batches b JOIN packages p ON p.id = b.package_id
         WHERE b.id = ? AND b.business_id = ? LIMIT 1'
    );
    $statement->execute([$batchId, $businessId]);
    $batch = $statement->fetch() ?: null;
    if ($batch) {
        $list = $db->prepare('SELECT * FROM vouchers WHERE batch_id = ? AND business_id = ? ORDER BY id ASC');
        $list->execute([$batchId, $businessId]);
        $vouchers = $list->fetchAll();
    }
}

$batchesStatement = $db->prepare(
    "SELECT b.*, p.name AS package_name,
            SUM(v.status = 'unused') AS unused_count,
            SUM(v.status = 'redeemed') AS redeemed_count,
            SUM(v.status IN ('revoked','expired')) AS void_count
     FROM voucher_batches b
     JOIN packages p ON p.id = b.package_id
     LEFT JOIN vouchers v ON v.batch_id = b.id
     WHERE b.business_id = ?
     GROUP BY b.id
     ORDER BY b.id DESC LIMIT 100"
);
$batchesStatement->execute([$businessId]);
$batches = $batchesStatement->fetchAll();

$redeemUrl = rtrim((string)flowfi_public_base_url(), '/') . '/redeem.php';
$businessSlug = (string)($admin['business']['slug'] ?? '');
if ($businessSlug !== '' && $businessSlug !== 'default') {
    $redeemUrl .= '?b=' . rawurlencode($businessSlug);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Vouchers — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">CASH &amp; RECEPTION</span>
            <h1>Vouchers</h1>
            <p class="admin-sub">Sell at reception, print and hand out. Guests redeem at <code>/redeem.php</code>. Vouchers work without a payment provider and without the guest using a card.</p>
        </div>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="admin-flash admin-flash-error" role="alert"><?= flowfi_h(implode(' ', $errors)) ?></div><?php endif; ?>

    <div class="admin-grid-2">
        <div class="admin-panel">
            <div class="admin-panel-head"><h2>Voucher batches</h2><span class="admin-panel-link"><?= count($batches) ?> batch<?= count($batches) === 1 ? '' : 'es' ?></span></div>
            <?php if (!$batches): ?>
                <p class="admin-empty">No voucher batches yet. Create one on the right — for example 50 "Day Pass" codes to sell at reception.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="admin-table">
                        <thead><tr><th>Batch</th><th>Plan</th><th>Unused</th><th>Redeemed</th><th>Void</th><th>Expires (UTC)</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($batches as $b): ?>
                            <tr>
                                <td><strong>#<?= (int)$b['id'] ?> <?= flowfi_h((string)$b['name']) ?></strong><small class="cell-sub"><?= flowfi_h((string)$b['created_at']) ?><?= $b['note'] !== '' ? ' · ' . flowfi_h((string)$b['note']) : '' ?></small></td>
                                <td><?= flowfi_h((string)$b['package_name']) ?></td>
                                <td><?= (int)$b['unused_count'] ?></td>
                                <td><?= (int)$b['redeemed_count'] ?></td>
                                <td><?= (int)$b['void_count'] ?></td>
                                <td><?= $b['expires_at'] ? flowfi_h((string)$b['expires_at']) : '—' ?></td>
                                <td class="actions-cell"><a class="link-button" href="/admin/vouchers.php?batch=<?= (int)$b['id'] ?>">Open</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="admin-panel">
            <div class="admin-panel-head"><h2>New batch</h2></div>
            <form method="post" action="/admin/vouchers.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                <input type="hidden" name="action" value="create">
                <label for="v-package">Plan</label>
                <select id="v-package" name="package_id" required>
                    <option value="">Choose a plan…</option>
                    <?php foreach ($packages as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"<?= (int)$form['package_id'] === (int)$p['id'] ? ' selected' : '' ?>><?= flowfi_h((string)$p['name']) ?> — <?= flowfi_h(flowfi_format_kobo((int)$p['price_kobo'])) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="admin-form-row">
                    <div>
                        <label for="v-quantity">Quantity (1–1000)</label>
                        <input id="v-quantity" name="quantity" type="number" min="1" max="1000" required value="<?= flowfi_h($form['quantity']) ?>">
                    </div>
                    <div>
                        <label for="v-expires">Expires (UTC, optional)</label>
                        <input id="v-expires" name="expires_at" type="date" value="<?= flowfi_h($form['expires_at']) ?>">
                    </div>
                </div>
                <label for="v-name">Batch name</label>
                <input id="v-name" name="name" type="text" maxlength="100" value="<?= flowfi_h($form['name']) ?>" placeholder="Reception — December">
                <label for="v-note">Note (internal)</label>
                <input id="v-note" name="note" type="text" maxlength="255" value="<?= flowfi_h($form['note']) ?>" placeholder="Handed to front desk">
                <button class="button button-dark" type="submit">Create vouchers <span aria-hidden="true">→</span></button>
            </form>
        </div>
    </div>

    <?php if ($batch): ?>
        <div class="admin-panel voucher-print-area">
            <div class="admin-panel-head">
                <h2>Batch #<?= (int)$batch['id'] ?> — <?= flowfi_h((string)$batch['package_name']) ?> <span class="muted">(<?= count($vouchers) ?> codes)</span></h2>
                <div class="admin-nav-actions">
                    <button class="button button-light" type="button" id="voucher-print">Print codes</button>
                    <form method="post" action="/admin/vouchers.php" data-confirm="Revoke all unused vouchers in this batch?">
                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                        <input type="hidden" name="action" value="revoke_batch">
                        <input type="hidden" name="batch_id" value="<?= (int)$batch['id'] ?>">
                        <button class="link-button link-danger" type="submit">Revoke unused</button>
                    </form>
                </div>
            </div>
            <p class="admin-hint">Plan: <?= flowfi_h((string)$batch['package_name']) ?> · <?= flowfi_h(flowfi_duration_label((int)$batch['duration_minutes'])) ?><?= $batch['expires_at'] ? ' · expires ' . flowfi_h((string)$batch['expires_at']) . ' UTC' : '' ?>. Give each guest one code and the address <strong><?= flowfi_h($redeemUrl) ?></strong>.</p>
            <div class="voucher-grid">
                <?php foreach ($vouchers as $v): ?>
                    <div class="voucher-card voucher-<?= flowfi_h((string)$v['status']) ?>">
                        <span class="voucher-plan"><?= flowfi_h((string)$batch['package_name']) ?></span>
                        <span class="voucher-code mono"><?= flowfi_h(flowfi_voucher_format((string)$v['code'])) ?></span>
                        <span class="voucher-status"><?= flowfi_h((string)$v['status']) ?><?= $v['redeemed_email'] ? ' · ' . flowfi_h((string)$v['redeemed_email']) : '' ?></span>
                        <?php if ($v['status'] === 'unused'): ?>
                            <form method="post" action="/admin/vouchers.php" class="voucher-revoke">
                                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                <input type="hidden" name="action" value="revoke">
                                <input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>">
                                <input type="hidden" name="batch_id" value="<?= (int)$batch['id'] ?>">
                                <button class="link-button link-danger" type="submit">Revoke</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</main>
<script src="/assets/js/admin-vouchers.js" defer></script>
</body>
</html>
