<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';

$admin = flowfi_admin_require();
flowfi_admin_guard($admin, 'manage_settings');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$db = flowfi_db();
$businessId = (int)$admin['business_id'];
$businessSlug = (string)($admin['business']['slug'] ?? '');
$businessName = flowfi_business_name($db, $businessId);
$csrf = flowfi_admin_csrf_token();
$errors = [];
$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
unset($_SESSION['flowfi_admin_flash']);

$siteTitle = flowfi_business_setting($db, $businessId, 'site_title');
if ($siteTitle === null || trim($siteTitle) === '') {
    $siteTitle = $businessName !== '' ? $businessName : flowfi_hotspot_name();
}
$whatsappPhone = (string)flowfi_business_setting($db, $businessId, 'whatsapp_phone');
$integrationSecrets = [
    'PAYHUB_NGN_PUBLIC_KEY' => 'Payhub merchant public key',
    'PAYHUB_NGN_SECRET_KEY' => 'Payhub merchant secret key',
    'BLOCKPAYNE_API_KEY' => 'BlockPayne API key',
    'BLOCKPAYNE_WEBHOOK_SECRET' => 'BlockPayne webhook signing secret',
    'SMTP_PASSWORD' => 'SMTP password',
];
$integrationForm = [
    'SMTP_HOST' => (string)flowfi_config('SMTP_HOST', ''),
    'SMTP_PORT' => (string)flowfi_config('SMTP_PORT', '587'),
    'SMTP_ENCRYPTION' => (string)flowfi_config('SMTP_ENCRYPTION', 'tls'),
    'SMTP_USERNAME' => (string)flowfi_config('SMTP_USERNAME', ''),
    'MAIL_FROM_ADDRESS' => (string)flowfi_config('MAIL_FROM_ADDRESS', ''),
    'MAIL_FROM_NAME' => (string)flowfi_config('MAIL_FROM_NAME', ''),
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_integrations') {
        $postedConfig = is_array($_POST['config'] ?? null) ? $_POST['config'] : [];
        $clearSecrets = is_array($_POST['clear'] ?? null) ? $_POST['clear'] : [];
        foreach (array_keys($integrationForm) as $key) {
            $integrationForm[$key] = is_string($postedConfig[$key] ?? null)
                ? trim((string)$postedConfig[$key])
                : '';
        }

        if (
            $integrationForm['SMTP_HOST'] !== '' &&
            (
                strlen($integrationForm['SMTP_HOST']) > 255 ||
                !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $integrationForm['SMTP_HOST'])
            )
        ) {
            $errors[] = 'Enter a valid SMTP hostname, or leave it blank to use PHP mail().';
        }
        $smtpPort = filter_var($integrationForm['SMTP_PORT'], FILTER_VALIDATE_INT);
        if ($smtpPort === false || $smtpPort < 1 || $smtpPort > 65535) {
            $errors[] = 'SMTP port must be between 1 and 65535.';
        }
        if (!in_array($integrationForm['SMTP_ENCRYPTION'], ['tls', 'ssl', 'none'], true)) {
            $errors[] = 'Choose TLS, SSL, or no SMTP encryption.';
        }
        foreach (['SMTP_USERNAME' => 254, 'MAIL_FROM_NAME' => 100] as $key => $limit) {
            if (
                strlen($integrationForm[$key]) > $limit ||
                preg_match('/[\x00-\x1F\x7F]/', $integrationForm[$key])
            ) {
                $errors[] = 'Check the SMTP username and sender name fields.';
                break;
            }
        }
        $fromAddress = $integrationForm['MAIL_FROM_ADDRESS'];
        if (
            $fromAddress !== '' &&
            (strlen($fromAddress) > 254 || filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false)
        ) {
            $errors[] = 'Enter a valid sender email address, or leave it blank for the default.';
        }

        $settingsToSave = [
            'config_SMTP_HOST' => $integrationForm['SMTP_HOST'],
            'config_SMTP_PORT' => (string)$smtpPort,
            'config_SMTP_ENCRYPTION' => $integrationForm['SMTP_ENCRYPTION'],
            'config_SMTP_USERNAME' => $integrationForm['SMTP_USERNAME'],
            'config_MAIL_FROM_ADDRESS' => $fromAddress,
            'config_MAIL_FROM_NAME' => $integrationForm['MAIL_FROM_NAME'],
        ];
        foreach ($integrationSecrets as $key => $label) {
            $secretInput = $postedConfig[$key] ?? null;
            $submittedSecret = is_string($secretInput)
                ? ($key === 'SMTP_PASSWORD' ? $secretInput : trim($secretInput))
                : '';
            $clearSecret = isset($clearSecrets[$key]) && $clearSecrets[$key] === '1';
            if ($submittedSecret !== '' && (strlen($submittedSecret) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $submittedSecret))) {
                $errors[] = 'Check the ' . $label . ' value.';
            } elseif ($submittedSecret !== '') {
                $settingsToSave['config_' . $key] = $submittedSecret;
            } elseif ($clearSecret) {
                $settingsToSave['config_' . $key] = '';
            }
        }

        if (!$errors) {
            try {
                $db->beginTransaction();
                flowfi_save_settings($db, $settingsToSave);
                $db->commit();
                flowfi_admin_audit(
                    $db,
                    (int)$admin['id'],
                    (string)$admin['email'],
                    'settings_integrations',
                    'Updated SMTP and payment gateway configuration'
                );
                $_SESSION['flowfi_admin_flash'] = 'Server integrations saved. Secret values are not displayed.';
                header('Location: /admin/settings.php');
                exit;
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log('FlowFi integration settings save failed: ' . $exception->getMessage());
                $errors[] = 'The server integration settings could not be saved. Please try again.';
            }
        }
    } elseif ($action === 'save_brand') {
        $title = trim((string)($_POST['site_title'] ?? ''));
        $whatsapp = trim((string)($_POST['whatsapp_phone'] ?? ''));
        if ($title === '' || flowfi_strlen($title) > 60) {
            $errors[] = 'Enter a venue name between 1 and 60 characters.';
        } elseif ($whatsapp !== '' && !preg_match('/^\+?[0-9\s-]{7,20}$/', $whatsapp)) {
            $errors[] = 'Enter a valid phone number for WhatsApp.';
        } else {
            flowfi_business_save_settings($db, $businessId, ['site_title' => $title, 'whatsapp_phone' => $whatsapp]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'settings_brand', 'Site title: ' . $title . ', WhatsApp: ' . $whatsapp, $businessId);
            $_SESSION['flowfi_admin_flash'] = 'Venue branding saved.';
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
    'PAYHUB_NGN_PUBLIC_KEY' => flowfi_config('PAYHUB_NGN_PUBLIC_KEY', '') !== '',
    'PAYHUB_NGN_SECRET_KEY' => flowfi_config('PAYHUB_NGN_SECRET_KEY', '') !== '',
    'BLOCKPAYNE_API_KEY' => flowfi_config('BLOCKPAYNE_API_KEY', '') !== '',
    'BLOCKPAYNE_WEBHOOK_SECRET' => flowfi_config('BLOCKPAYNE_WEBHOOK_SECRET', '') !== '',
    'SMTP_USERNAME' => flowfi_config('SMTP_USERNAME', '') !== '',
    'SMTP_PASSWORD' => flowfi_config('SMTP_PASSWORD', '') !== '',
    'FLOWFI_ROUTER_WEBHOOK_SECRET' => flowfi_env('FLOWFI_ROUTER_WEBHOOK_SECRET', '') !== '',
    'FLOWFI_ROUTER_API_KEY' => flowfi_env('FLOWFI_ROUTER_API_KEY', '') !== '',
    'FLOWFI_SYSTEMS_API_KEY' => flowfi_env('FLOWFI_SYSTEMS_API_KEY', '') !== '',
    'SMTP_HOST (or PHP mail())' => flowfi_config('SMTP_HOST', '') !== '',
];
$webhookBase = rtrim(flowfi_public_base_url(), '/');
$payhubWebhookUrl = $webhookBase !== '' ? $webhookBase . '/api/webhooks/payhub-ngn.php' : '';
$blockpayneWebhookUrl = $webhookBase !== '' ? $webhookBase . '/api/webhooks/blockpayne.php' : '';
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
            <p class="admin-sub">Integration credentials are stored server-side and never shown again after saving. Existing private <code>.env</code> credentials are also supported.</p>
        </div>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="admin-flash admin-flash-error" role="alert"><?= flowfi_h(implode(' ', $errors)) ?></div><?php endif; ?>

    <div class="admin-grid-2">
        <div class="admin-panel">
            <div class="admin-panel-head"><h2>Venue branding</h2></div>
            <form method="post" action="/admin/settings.php" class="admin-form">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                <input type="hidden" name="action" value="save_brand">
                <label for="s-title">Name shown to guests</label>
                <input id="s-title" name="site_title" type="text" maxlength="60" required value="<?= flowfi_h($siteTitle) ?>">
                <label for="s-whatsapp">WhatsApp number</label>
                <input id="s-whatsapp" name="whatsapp_phone" type="text" maxlength="20" value="<?= flowfi_h($whatsappPhone) ?>" placeholder="+1234567890">
                <p class="admin-hint">Venue name shown to guests of <strong><?= flowfi_h($businessName) ?></strong><?= $businessSlug !== '' && $businessSlug !== 'default' ? ' (portal <code>/?b=' . flowfi_h($businessSlug) . '</code>)' : '' ?>. The WhatsApp number appears on the Contact page.</p>
                <button class="button button-dark" type="submit">Save branding</button>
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
        <div class="admin-panel-head"><h2>Server configuration</h2><span class="admin-panel-link">SMTP &amp; payment gateways</span></div>
        <p class="admin-hint">These credentials are shared by every business on this installation. Secrets are stored server-side and never shown again. Leave a secret blank to keep its current value. Check “Remove saved value” to clear it. Existing private <code>.env</code> values remain as fallbacks until you save or clear a value here.</p>
        <form method="post" action="/admin/settings.php" class="admin-form integration-form">
            <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
            <input type="hidden" name="action" value="save_integrations">
            <div class="integration-section">
                <h3>SMTP email</h3>
                <div class="admin-form-row">
                    <div><label for="smtp-host">SMTP host</label><input id="smtp-host" name="config[SMTP_HOST]" type="text" maxlength="255" value="<?= flowfi_h($integrationForm['SMTP_HOST']) ?>" placeholder="smtp.example.com"></div>
                    <div><label for="smtp-port">SMTP port</label><input id="smtp-port" name="config[SMTP_PORT]" type="number" min="1" max="65535" required value="<?= flowfi_h($integrationForm['SMTP_PORT']) ?>"></div>
                </div>
                <div class="admin-form-row">
                    <div><label for="smtp-encryption">Encryption</label><select id="smtp-encryption" name="config[SMTP_ENCRYPTION]">
                        <option value="tls"<?= $integrationForm['SMTP_ENCRYPTION'] === 'tls' ? ' selected' : '' ?>>STARTTLS (recommended)</option>
                        <option value="ssl"<?= $integrationForm['SMTP_ENCRYPTION'] === 'ssl' ? ' selected' : '' ?>>SSL/TLS</option>
                        <option value="none"<?= $integrationForm['SMTP_ENCRYPTION'] === 'none' ? ' selected' : '' ?>>None</option>
                    </select></div>
                    <div><label for="smtp-username">SMTP username</label><input id="smtp-username" name="config[SMTP_USERNAME]" type="text" maxlength="254" value="<?= flowfi_h($integrationForm['SMTP_USERNAME']) ?>" autocomplete="username"></div>
                </div>
                <label for="smtp-password">SMTP password</label>
                <input id="smtp-password" name="config[SMTP_PASSWORD]" type="password" maxlength="2048" autocomplete="new-password" placeholder="Leave blank to keep current password">
                <label class="admin-check"><input type="checkbox" name="clear[SMTP_PASSWORD]" value="1"> Remove saved SMTP password</label>
                <div class="admin-form-row">
                    <div><label for="mail-from-address">Sender email</label><input id="mail-from-address" name="config[MAIL_FROM_ADDRESS]" type="email" maxlength="254" value="<?= flowfi_h($integrationForm['MAIL_FROM_ADDRESS']) ?>" placeholder="no-reply@example.com"></div>
                    <div><label for="mail-from-name">Sender name</label><input id="mail-from-name" name="config[MAIL_FROM_NAME]" type="text" maxlength="100" value="<?= flowfi_h($integrationForm['MAIL_FROM_NAME']) ?>" placeholder="<?= flowfi_h($siteTitle) ?>"></div>
                </div>
                <p class="admin-hint">Leave SMTP host blank to use the server’s PHP mail transport.</p>
            </div>
            <div class="integration-section">
                <h3>Payhub NGN merchant</h3>
                <p class="admin-hint">Credentials for <code>merchant.payhub.com.ng</code>.</p>
                <?php foreach (['PAYHUB_NGN_PUBLIC_KEY' => 'Public key', 'PAYHUB_NGN_SECRET_KEY' => 'Secret key'] as $key => $label): ?>
                    <label for="integration-<?= flowfi_h($key) ?>"><?= flowfi_h($label) ?></label>
                    <input id="integration-<?= flowfi_h($key) ?>" name="config[<?= flowfi_h($key) ?>]" type="password" maxlength="2048" autocomplete="new-password" placeholder="<?= flowfi_config($key, '') !== '' ? 'Saved — enter a new value to replace it' : 'Enter ' . strtolower($label) ?>">
                    <label class="admin-check"><input type="checkbox" name="clear[<?= flowfi_h($key) ?>]" value="1"> Remove saved <?= flowfi_h(strtolower($label)) ?></label>
                <?php endforeach; ?>
            </div>
            <div class="integration-section">
                <h3>Payhub cryptocurrency</h3>
                <p class="admin-hint">Credentials for <code>blockpayne.payhub.com.ng</code>.</p>
                <?php foreach (['BLOCKPAYNE_API_KEY' => 'API key', 'BLOCKPAYNE_WEBHOOK_SECRET' => 'Webhook signing secret'] as $key => $label): ?>
                    <label for="integration-<?= flowfi_h($key) ?>"><?= flowfi_h($label) ?></label>
                    <input id="integration-<?= flowfi_h($key) ?>" name="config[<?= flowfi_h($key) ?>]" type="password" maxlength="2048" autocomplete="new-password" placeholder="<?= flowfi_config($key, '') !== '' ? 'Saved — enter a new value to replace it' : 'Enter ' . strtolower($label) ?>">
                    <label class="admin-check"><input type="checkbox" name="clear[<?= flowfi_h($key) ?>]" value="1"> Remove saved <?= flowfi_h(strtolower($label)) ?></label>
                <?php endforeach; ?>
            </div>
            <button class="button button-dark" type="submit">Save server configuration</button>
        </form>
    </div>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Webhook URLs</h2><span class="admin-panel-link">Copy into Payhub</span></div>
        <p class="admin-hint">These URLs use the current site address automatically; no Base URL entry is needed.</p>
        <?php if ($webhookBase === ''): ?>
            <p class="admin-flash admin-flash-error" role="alert">Could not determine this site’s public address. Open settings using the public site hostname and HTTPS, then refresh.</p>
        <?php else: ?>
            <div class="webhook-url-row">
                <div><strong>NGN merchant</strong><input id="payhub-webhook-url" type="text" readonly value="<?= flowfi_h($payhubWebhookUrl) ?>"></div>
                <button class="button button-light webhook-copy" type="button" data-copy-target="payhub-webhook-url">Copy URL</button>
            </div>
            <div class="webhook-url-row">
                <div><strong>Cryptocurrency</strong><input id="blockpayne-webhook-url" type="text" readonly value="<?= flowfi_h($blockpayneWebhookUrl) ?>"></div>
                <button class="button button-light webhook-copy" type="button" data-copy-target="blockpayne-webhook-url">Copy URL</button>
            </div>
            <p class="copy-status admin-hint" aria-live="polite"></p>
        <?php endif; ?>
    </div>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Configuration status</h2><span class="admin-panel-link">Server-side</span></div>
        <ul class="check-list">
            <?php foreach ($envChecks as $name => $present): ?>
                <li><span class="badge <?= $present ? 'badge-success' : 'badge-warning' ?>"><?= $present ? 'Set' : 'Missing' ?></span> <code><?= flowfi_h($name) ?></code></li>
            <?php endforeach; ?>
        </ul>
        <p class="admin-hint">Schema version: <?= flowfi_h((string)(flowfi_setting($db, 'schema_version') ?? '1')) ?>.</p>
    </div>
</main>
<script src="/assets/js/admin-settings.js" defer></script>
</body>
</html>
