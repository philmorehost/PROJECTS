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

$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();
$errors = [];
$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

$siteTitle = flowfi_setting_or_default($db, 'site_title', flowfi_hotspot_name());

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_brand') {
        $title = trim((string)($_POST['site_title'] ?? ''));
        if ($title === '' || flowfi_strlen($title) > 60) {
            $errors[] = 'Enter a venue name between 1 and 60 characters.';
        } else {
            flowfi_save_settings($db, ['site_title' => $title]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'settings_brand', 'Site title: ' . $title);
            $_SESSION['flowfi_admin_flash'] = 'Venue name saved.';
            header('Location: /admin/settings.php');
            exit;
        }
    } elseif ($action === 'change_password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $statement = $db->prepare('SELECT password_hash FROM admins WHERE id = ? LIMIT 1');
        $statement->execute([(int)$admin['id']]);
        $hash = (string)($statement->fetchColumn() ?: '');
        if (!password_verify($current, $hash)) {
            $errors[] = 'Your current password is not correct.';
        } elseif (strlen($new) < 12 || strlen($new) > 1024 || str_contains($new, "\0")) {
            $errors[] = 'Choose a new password with at least 12 characters.';
        } elseif (!hash_equals($new, $confirm)) {
            $errors[] = 'The new password confirmation does not match.';
        } else {
            $db->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')
               ->execute([password_hash($new, PASSWORD_DEFAULT), (int)$admin['id']]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'admin_password_change', 'Password changed');
            session_regenerate_id(true);
            $_SESSION['flowfi_admin_flash'] = 'Password changed.';
            header('Location: /admin/settings.php');
            exit;
        }
    }
}
$hotspotName = $siteTitle;

$envChecks = [
    'APP_BASE_URL' => flowfi_env('APP_BASE_URL', '') !== '',
    'PAYHUB_NGN_PUBLIC_KEY' => flowfi_env('PAYHUB_NGN_PUBLIC_KEY', '') !== '',
    'PAYHUB_NGN_SECRET_KEY' => flowfi_env('PAYHUB_NGN_SECRET_KEY', '') !== '',
    'BLOCKPAYNE_API_KEY' => flowfi_env('BLOCKPAYNE_API_KEY', '') !== '',
    'BLOCKPAYNE_WEBHOOK_SECRET' => flowfi_env('BLOCKPAYNE_WEBHOOK_SECRET', '') !== '',
    'FLOWFI_ROUTER_WEBHOOK_SECRET' => flowfi_env('FLOWFI_ROUTER_WEBHOOK_SECRET', '') !== '',
    'FLOWFI_ROUTER_API_KEY' => flowfi_env('FLOWFI_ROUTER_API_KEY', '') !== '',
    'FLOWFI_SYSTEMS_API_KEY' => flowfi_env('FLOWFI_SYSTEMS_API_KEY', '') !== '',
    'SMTP_HOST (or PHP mail())' => flowfi_env('SMTP_HOST', '') !== '',
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Settings — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">CONFIGURATION</span>
            <h1>Settings</h1>
            <p class="admin-sub">Secrets live in the private <code>.env</code> file on the server and are never shown in the browser.</p>
        </div>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="admin-flash admin-flash-error" role="alert"><?= flowfi_h(implode(' ', $errors)) ?></div><?php endif; ?>

    <div class="admin-grid-2">
        <div class="admin-panel">
            <div class="admin-panel-head"><h2>Venue name</h2></div>
            <form method="post" action="/admin/settings.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                <input type="hidden" name="action" value="save_brand">
                <label for="s-title">Name shown to guests</label>
                <input id="s-title" name="site_title" type="text" maxlength="60" required value="<?= flowfi_h($siteTitle) ?>">
                <p class="admin-hint">Overrides the <code>FLOWFI_HOTSPOT_NAME</code> environment value and is used in emails.</p>
                <button class="button button-dark" type="submit">Save name</button>
            </form>
        </div>

        <div class="admin-panel">
            <div class="admin-panel-head"><h2>Change password</h2></div>
            <form method="post" action="/admin/settings.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                <input type="hidden" name="action" value="change_password">
                <label for="s-current">Current password</label>
                <input id="s-current" name="current_password" type="password" required autocomplete="current-password" maxlength="1024">
                <label for="s-new">New password (12+ characters)</label>
                <input id="s-new" name="new_password" type="password" required minlength="12" autocomplete="new-password" maxlength="1024">
                <label for="s-confirm">Confirm new password</label>
                <input id="s-confirm" name="confirm_password" type="password" required minlength="12" autocomplete="new-password" maxlength="1024">
                <button class="button button-dark" type="submit">Change password</button>
            </form>
        </div>
    </div>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Server configuration</h2><span class="admin-panel-link">.env status</span></div>
        <ul class="check-list">
            <?php foreach ($envChecks as $name => $present): ?>
                <li><span class="badge <?= $present ? 'badge-success' : 'badge-warning' ?>"><?= $present ? 'Set' : 'Missing' ?></span> <code><?= flowfi_h($name) ?></code></li>
            <?php endforeach; ?>
        </ul>
        <p class="admin-hint">Webhook URLs for the provider dashboards: <code><?= flowfi_h(rtrim((string)flowfi_env('APP_BASE_URL', ''), '/')) ?>/api/webhooks/payhub-ngn.php</code> and <code><?= flowfi_h(rtrim((string)flowfi_env('APP_BASE_URL', ''), '/')) ?>/api/webhooks/blockpayne.php</code>. Schema version: <?= flowfi_h((string)(flowfi_setting($db, 'schema_version') ?? '1')) ?>.</p>
    </div>
</main>
</body>
</html>
