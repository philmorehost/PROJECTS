<?php
/**
 * admin/settings.php — everything the console reads from settings.json.
 *
 * The previous page wrote the file directly and only ever saved the handful of
 * keys it printed, so any other key (GitHub token, cron secret, reminder
 * windows, vendor contact) disappeared on save. This version writes through
 * lm_update_setting(), which locks, snapshots and merges — nothing is dropped.
 *
 * Sections: site, payments, licensing, SMTP, notifications, storage/cron.
 *
 * @package LicenseManager
 */

require_once __DIR__ . '/../includes/app_ui.php';
lm_session_start();
lm_security_headers();

$pdo = lm_app_boot();
require_once __DIR__ . '/../includes/github.php';

$settings = lm_settings();
$notice = '';
$problem = '';
$ghFlash = null;
if (isset($_SESSION['lm_github_oauth_flash']) && is_array($_SESSION['lm_github_oauth_flash'])) {
    $ghFlash = $_SESSION['lm_github_oauth_flash'];
    unset($_SESSION['lm_github_oauth_flash']);
}

/* ------------------------------------------------------------------ write */

if (lm_app_handle_post()) {
    $posted = array();

    $text = function ($key) use (&$posted) {
        $posted[$key] = trim((string) ($_POST[$key] ?? ''));
    };

    $text('site_name');
    $text('site_url');
    $text('admin_email');
    $text('vendor_whatsapp');
    $text('vendor_contact_message');
    $text('paystack_public_key');
    $text('paystack_secret_key');
    $text('api_secret_key');
    $text('smtp_host');
    $text('smtp_port');
    $text('smtp_user');
    $text('smtp_encryption');
    $text('smtp_from_email');
    $text('smtp_from_name');
    $text('trusted_proxies');
    $text('updates_storage_dir');
    $text('update_instructions_admin');
    $text('update_instructions_cron');
    $text('github_api_base');

    // A blank password field means "keep the stored one", never "erase it".
    if (trim((string) ($_POST['smtp_pass'] ?? '')) !== '') {
        $posted['smtp_pass'] = (string) $_POST['smtp_pass'];
    }

    $posted['license_price'] = (string) max(0, (float) ($_POST['license_price'] ?? 0));
    $posted['max_domain_changes'] = max(1, (int) ($_POST['max_domain_changes'] ?? 3));
    $posted['max_update_size_mb'] = max(1, (int) ($_POST['max_update_size_mb'] ?? 128));
    $posted['update_notify_delay_minutes'] = max(0, (int) ($_POST['update_notify_delay_minutes'] ?? 0));
    $posted['update_reminder_hours'] = max(1, (int) ($_POST['update_reminder_hours'] ?? 24));
    $posted['update_reminder_max'] = max(0, (int) ($_POST['update_reminder_max'] ?? 1));
    $posted['update_email_batch_size'] = max(1, (int) ($_POST['update_email_batch_size'] ?? 25));
    $posted['release_keep'] = max(1, min(50, (int) ($_POST['release_keep'] ?? 1)));
    $posted['release_keep_days'] = max(0, min(3650, (int) ($_POST['release_keep_days'] ?? 0)));
    $posted['smtp_timeout'] = max(5, (int) ($_POST['smtp_timeout'] ?? 20));

    $posted['payment_gateway_enabled'] = isset($_POST['payment_gateway_enabled']);
    $posted['update_notify_enabled'] = isset($_POST['update_notify_enabled']);
    $posted['smtp_verify_peer'] = isset($_POST['smtp_verify_peer']);
    $posted['update_skip_if_downloaded'] = isset($_POST['update_skip_if_downloaded']);
    $posted['release_auto_prune'] = isset($_POST['release_auto_prune']);

    $ips = (string) ($_POST['whitelisted_ips'] ?? '');
    $posted['whitelisted_ips'] = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $ips) ?: array())));

    if ($posted['site_url'] !== '' && !preg_match('#^https?://#i', $posted['site_url'])) {
        $posted['site_url'] = 'https://' . ltrim($posted['site_url'], '/');
    }

    if (!empty($_POST['site_logo_reset'])) {
        $posted['site_logo'] = '';
    }

    if (!empty($_FILES['site_logo']['name']) && (int) ($_FILES['site_logo']['error'] ?? 1) === 0) {
        $allowed = array('png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'svg' => 'image/svg+xml', 'webp' => 'image/webp', 'gif' => 'image/gif');
        $ext = strtolower(pathinfo((string) $_FILES['site_logo']['name'], PATHINFO_EXTENSION));
        $size = (int) ($_FILES['site_logo']['size'] ?? 0);

        if (!isset($allowed[$ext])) {
            $problem = 'The logo must be a PNG, JPG, SVG, WEBP or GIF file.';
        } elseif ($size > 2 * 1024 * 1024) {
            $problem = 'The logo must be smaller than 2 MB.';
        } else {
            $dir = lm_lm_dir() . DIRECTORY_SEPARATOR . 'uploads';
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $name = 'logo-' . date('Ymd-His') . '.' . $ext;
            if (@move_uploaded_file($_FILES['site_logo']['tmp_name'], $dir . DIRECTORY_SEPARATOR . $name)) {
                $posted['site_logo'] = 'uploads/' . $name;
            } else {
                $problem = 'The uploads/ folder is not writable, so the logo was not saved.';
            }
        }
    }

    if ($problem === '') {
        // Merge over the live file, so keys this form does not print (GitHub
        // token, cron secret, SMTP debug) survive the save untouched.
        if (lm_update_setting($posted)) {
            $settings = lm_settings(true);
            $notice = 'Settings saved. A snapshot of the previous file is in storage/backups.';
        } else {
            $problem = 'settings.json could not be written. Check that the LM folder is writable (0755 on folders, 0644 on files).';
        }
    }
}

$webhookUrl = function_exists('lm_site_url') ? lm_site_url('webhook.php') : '';
$cronUrl = function_exists('lm_site_url') ? lm_site_url('cron.php') : '';
$secret = function_exists('lm_get_cron_secret') ? lm_get_cron_secret() : (string) ($settings['cron_secret'] ?? '');
if ($secret !== '') {
    $cronUrl .= (strpos($cronUrl, '?') === false ? '?' : '&') . 'secret=' . rawurlencode($secret);
}

$ghTokenState = lm_github_default_token_state();
$ghOAuthCfg = lm_github_oauth_config();
$ghMethodLabels = array(
    'oauth'  => 'GitHub OAuth (One-Click)',
    'device' => 'GitHub OAuth (Device Flow)',
    'pat'    => 'Personal Access Token',
);
$ghMethodText = isset($ghMethodLabels[$ghOAuthCfg['auth_method']])
    ? $ghMethodLabels[$ghOAuthCfg['auth_method']]
    : 'Shared GitHub Token';

$actionsHtml = '<a class="lm-btn lm-btn--ghost" href="#github">' . lm_icon('github') . ' GitHub connection</a>'
    . '<a class="lm-btn lm-btn--ghost" href="system-check.php">' . lm_icon('shield') . ' System check</a>'
    . '<a class="lm-btn lm-btn--ghost" href="guide.php">' . lm_icon('book') . ' Admin guide</a>';

lm_app_start('Settings', array(
    'subtitle' => 'Site identity, GitHub connection, payments, SMTP and the update pipeline. Every value here is read live.',
    'active'   => 'settings',
    'actions'  => $actionsHtml,
));
?>

<?php if ($ghFlash !== null && !empty($ghFlash['message'])): ?>
    <?php if (($ghFlash['type'] ?? '') === 'ok'): ?>
        <?php lm_alert('ok', (string) $ghFlash['message']); ?>
    <?php elseif (($ghFlash['type'] ?? '') === 'warn'): ?>
        <div class="lm-note lm-note--warn" role="status">
            <?= lm_icon('alert') ?>
            <span><?= lm_e((string) $ghFlash['message']) ?></span>
        </div>
    <?php else: ?>
        <?php lm_alert('error', (string) $ghFlash['message']); ?>
    <?php endif; ?>
<?php endif; ?>

<?php if ($notice !== ''): ?>
    <?php lm_alert('ok', $notice); ?>
<?php endif; ?>
<?php if ($problem !== ''): ?>
    <?php lm_alert('error', $problem); ?>
<?php endif; ?>

<div class="lm-note">
    <?= lm_icon('shield') ?>
    <span><strong>This page holds secrets.</strong> Your GitHub connection, OAuth client secret, Paystack secret key,
        SMTP password and cron secret are stored in <code>settings.json</code> (with GitHub credentials encrypted via
        <code>storage/app_secret.key</code>). Keep those files out of git and out of any customer ZIP.</span>
</div>

<section class="lm-panel" id="github">
    <div class="lm-panel__head">
        <div>
            <h2><?= lm_icon('github') ?> GitHub connection</h2>
            <p>Connect once with GitHub so every project can pull from both <strong>private and public</strong>
                repositories and run unattended <code>cron.php</code> automated pulls.</p>
        </div>
        <?php if ($ghTokenState['state'] === 'ok'): ?>
            <span class="lm-badge lm-badge--ok" id="ghConnBadge">
                Connected<?= $ghOAuthCfg['connected_login'] !== '' ? ' · @' . lm_e($ghOAuthCfg['connected_login']) : '' ?>
            </span>
        <?php elseif ($ghTokenState['state'] === 'unreadable'): ?>
            <span class="lm-badge lm-badge--bad" id="ghConnBadge">Key mismatch — reconnect</span>
        <?php else: ?>
            <span class="lm-badge lm-badge--info" id="ghConnBadge">Not connected</span>
        <?php endif; ?>
    </div>
    <div class="lm-panel__body">
        <div id="ghFeedback" hidden style="margin-bottom:16px"></div>

        <?php if ($ghTokenState['state'] === 'unreadable'): ?>
            <div class="lm-note lm-note--bad" id="ghUnreadableBanner" style="margin-bottom:16px">
                <?= lm_icon('alert') ?>
                <span><strong>Stored GitHub credential cannot be decrypted.</strong>
                    <code>storage/app_secret.key</code> changed after it was saved. Click <strong>Connect with GitHub</strong>
                    below to issue a fresh encrypted connection.</span>
            </div>
        <?php endif; ?>

        <div id="ghConnectedCard" <?= $ghTokenState['state'] === 'ok' ? '' : 'hidden' ?>
             style="border:1px solid rgba(16,185,129,.28);background:rgba(16,185,129,.06);border-radius:14px;padding:16px 18px;margin-bottom:18px">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
                <div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <strong style="font-size:14.5px" id="ghConnectedWho">
                            <?= $ghOAuthCfg['connected_login'] !== '' ? 'Connected as @' . lm_e($ghOAuthCfg['connected_login']) : 'GitHub account connected' ?>
                        </strong>
                        <span class="lm-badge lm-badge--cyan" id="ghConnectedMethod"><?= lm_e($ghMethodText) ?></span>
                    </div>
                    <p class="lm-help" style="margin:6px 0 0" id="ghConnectedMeta">
                        Encrypted credential: <code id="ghConnectedMask"><?= lm_e($ghTokenState['masked']) ?></code>
                        <?php if ($ghOAuthCfg['connected_scopes'] !== ''): ?>
                            · Scopes: <code id="ghConnectedScopes"><?= lm_e($ghOAuthCfg['connected_scopes']) ?></code>
                        <?php else: ?>
                            <span id="ghConnectedScopesWrap" hidden>· Scopes: <code id="ghConnectedScopes"></code></span>
                        <?php endif; ?>
                        · Covers <strong>private + public</strong> repos &amp; <code>cron.php</code> auto-pulls.
                    </p>
                </div>
                <div class="lm-btnrow" style="margin:0">
                    <button type="button" class="lm-btn lm-btn--ghost lm-btn--sm" id="ghVerifyBtn">
                        <?= lm_icon('check') ?> Verify connection
                    </button>
                    <a class="lm-btn lm-btn--ghost lm-btn--sm" href="github-updates.php">
                        <?= lm_icon('github') ?> Open GitHub Pull
                    </a>
                    <button type="button" class="lm-btn lm-btn--danger lm-btn--sm" id="ghDisconnectBtn">
                        <?= lm_icon('trash') ?> Disconnect
                    </button>
                </div>
            </div>
        </div>

        <form method="POST" action="github-oauth.php" id="ghOAuthForm"
              data-has-secret="<?= $ghOAuthCfg['has_secret'] ? '1' : '0' ?>"
              style="border:1px solid var(--lm-line,rgba(148,163,184,.22));border-radius:14px;padding:18px;margin-bottom:14px">
            <?= lm_csrf_field() ?>
            <input type="hidden" name="return_to" value="settings.php#github">

            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px">
                <div>
                    <strong style="font-size:14px;display:block">One-Time GitHub OAuth App</strong>
                    <span class="lm-help">Create an OAuth App once on
                        <a href="https://github.com/settings/applications/new" target="_blank" rel="noopener" style="font-weight:600;text-decoration:underline">GitHub → Developer settings → OAuth Apps</a>,
                        then click <strong>Connect with GitHub</strong> to authorize <code>repo</code> access (private + public) with PKCE &amp; encrypted storage.</span>
                </div>
            </div>

            <div class="lm-field" style="margin-bottom:14px">
                <span class="lm-label">Authorization callback URL <small style="font-weight:400;opacity:.75">(paste into your GitHub OAuth App)</small></span>
                <div class="lm-keyrow">
                    <code class="lm-key" id="ghCallbackUrl"><?= lm_e($ghOAuthCfg['callback_url']) ?></code>
                    <?= lm_app_copy($ghOAuthCfg['callback_url'], 'Copy') ?>
                </div>
            </div>

            <div class="lm-formgrid" style="margin-bottom:14px">
                <div class="lm-field" style="margin-bottom:0">
                    <label for="ghClientId">OAuth Client ID</label>
                    <input class="lm-input lm-mono" type="text" id="ghClientId" name="client_id"
                           value="<?= lm_e($ghOAuthCfg['client_id']) ?>"
                           placeholder="Ov23li… or Iv1.…" autocomplete="off" spellcheck="false">
                    <p class="lm-help">Required once. Works with both Redirect OAuth and Device Flow.</p>
                </div>
                <div class="lm-field" style="margin-bottom:0">
                    <label for="ghClientSecret">OAuth Client Secret</label>
                    <input class="lm-input lm-mono" type="password" id="ghClientSecret" name="client_secret"
                           value=""
                           placeholder="<?= $ghOAuthCfg['has_secret'] ? 'Encrypted secret stored — leave blank to keep' : 'Paste for 1-click redirect (or leave blank for Device Flow)' ?>"
                           autocomplete="new-password">
                    <p class="lm-help" id="ghSecretHelp">
                        <?php if ($ghOAuthCfg['secret_state'] === 'ok'): ?>
                            Encrypted with <code>app_secret.key</code>. Leave blank to keep it.
                        <?php elseif ($ghOAuthCfg['secret_state'] === 'unreadable'): ?>
                            Stored secret could not be decrypted — paste it again or use Device Flow.
                        <?php else: ?>
                            Stored encrypted. Optional if <em>Enable Device Flow</em> is ticked on your GitHub OAuth App.
                        <?php endif; ?>
                    </p>
                </div>
            </div>

            <div class="lm-btnrow" style="margin:0">
                <button type="submit" class="lm-btn lm-btn--glow" id="ghConnectBtn">
                    <?= lm_icon('github') ?>
                    <span id="ghConnectBtnLabel"><?= $ghTokenState['state'] === 'ok' ? 'Reconnect with GitHub' : 'Connect with GitHub' ?></span>
                </button>
                <button type="button" class="lm-btn lm-btn--ghost" id="ghSaveOAuthBtn">
                    <?= lm_icon('check') ?> Save OAuth App
                </button>
            </div>
        </form>

        <div id="ghDeviceBox" hidden
             style="border:1px solid rgba(59,130,246,.35);background:rgba(59,130,246,.06);border-radius:14px;padding:18px;margin-bottom:14px">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
                <div>
                    <strong style="font-size:14px;display:block">Authorize on GitHub (Device Flow)</strong>
                    <span class="lm-help">Copy this one-time code, open GitHub, and approve access. This page connects automatically as soon as you approve.</span>
                </div>
                <span class="lm-badge lm-badge--info" id="ghDeviceStatusBadge">Waiting for approval…</span>
            </div>
            <div class="lm-keyrow" style="margin:12px 0">
                <code class="lm-key" id="ghDeviceUserCode" style="font-size:20px;font-weight:800;letter-spacing:2px">—</code>
                <button type="button" class="lm-btn lm-btn--ghost lm-btn--sm" id="ghCopyDeviceCodeBtn">Copy code</button>
                <a class="lm-btn lm-btn--glow lm-btn--sm" id="ghDeviceOpenLink" href="https://github.com/login/device" target="_blank" rel="noopener">
                    <?= lm_icon('external') ?> Open GitHub &amp; authorize
                </a>
                <button type="button" class="lm-btn lm-btn--ghost lm-btn--sm" id="ghDeviceCancelBtn">Cancel</button>
            </div>
        </div>

        <details id="ghPatDetails" style="margin-top:8px">
            <summary style="cursor:pointer;font-weight:600;font-size:13px;user-select:none">
                Use a Personal Access Token manually instead (fallback)
            </summary>
            <div style="padding-top:14px">
                <div class="lm-field" style="margin-bottom:10px">
                    <label for="ghManualToken">GitHub Personal Access Token</label>
                    <input class="lm-input lm-mono" type="password" id="ghManualToken"
                           placeholder="ghp_… (classic with repo scope) or github_pat_… (fine-grained Contents: Read)"
                           autocomplete="new-password" spellcheck="false">
                    <p class="lm-help">Encrypted at rest via <code>storage/app_secret.key</code> and shared by every project without a per-project token.</p>
                </div>
                <div class="lm-btnrow" style="margin:0">
                    <button type="button" class="lm-btn lm-btn--ghost lm-btn--sm" id="ghPatSaveBtn"><?= lm_icon('check') ?> Save token</button>
                    <button type="button" class="lm-btn lm-btn--ghost lm-btn--sm" id="ghPatTestBtn">Test token</button>
                    <button type="button" class="lm-btn lm-btn--ghost lm-btn--sm" id="ghPatRevealBtn"
                        <?= in_array($ghOAuthCfg['auth_method'], array('oauth', 'device'), true) ? 'hidden' : '' ?>>Reveal saved token</button>
                </div>
            </div>
        </details>
    </div>
</section>

<form method="POST" enctype="multipart/form-data" class="lm-form" style="display:block">
    <?= lm_csrf_field() ?>

    <section class="lm-panel">
        <div class="lm-panel__head">
            <div>
                <h2><?= lm_icon('globe') ?> Site</h2>
                <p>How the product names itself and where it links back to.</p>
            </div>
        </div>
        <div class="lm-panel__body">
            <div class="lm-formgrid">
                <div class="lm-field">
                    <label for="site_name">Site name</label>
                    <input class="lm-input" type="text" id="site_name" name="site_name"
                           value="<?= lm_e((string) ($settings['site_name'] ?? '')) ?>" placeholder="License Manager">
                </div>
                <div class="lm-field">
                    <label for="site_url">Site URL</label>
                    <input class="lm-input" type="url" id="site_url" name="site_url"
                           value="<?= lm_e((string) ($settings['site_url'] ?? '')) ?>" placeholder="https://example.com/lm">
                    <p class="lm-help">Used for links in emails and webhook URLs. Leave blank to detect automatically.</p>
                </div>
                <div class="lm-field">
                    <label for="admin_email">Admin email</label>
                    <input class="lm-input" type="email" id="admin_email" name="admin_email"
                           value="<?= lm_e((string) ($settings['admin_email'] ?? '')) ?>" placeholder="you@example.com">
                    <p class="lm-help">Every new request and approval notification is copied here.</p>
                </div>
                <div class="lm-field">
                    <label for="site_logo">Logo</label>
                    <input class="lm-input" type="file" id="site_logo" name="site_logo" accept="image/*">
                    <p class="lm-help">PNG, JPG, SVG or WEBP, up to 2 MB. Replaces the key glyph in the header.</p>
                </div>
            </div>

            <?php if (!empty($settings['site_logo'])): ?>
                <div class="lm-logo-preview">
                    <img src="<?= lm_e(lm_site_logo_url()) ?>" alt="Current logo">
                    <div>
                        <span class="lm-help">Current logo: <code><?= lm_e((string) $settings['site_logo']) ?></code></span>
                        <label class="lm-check" style="margin-top:8px">
                            <input type="checkbox" name="site_logo_reset" value="1">
                            <span class="txt">
                                <strong>Remove the logo</strong>
                                <small>Falls back to the built-in mark. The file stays in uploads/.</small>
                            </span>
                        </label>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="lm-panel">
        <div class="lm-panel__head">
            <div>
                <h2><?= lm_icon('wallet') ?> Payments</h2>
                <p>Paystack checkout. With the gateway off, customers submit a request you approve by hand.</p>
            </div>
            <label class="lm-check" style="margin:0">
                <input type="checkbox" name="payment_gateway_enabled" value="1"
                    <?= !empty($settings['payment_gateway_enabled']) ? 'checked' : '' ?>>
                <span class="txt"><strong>Gateway enabled</strong></span>
            </label>
        </div>
        <div class="lm-panel__body">
            <div class="lm-formgrid">
                <div class="lm-field">
                    <label for="paystack_public_key">Paystack public key</label>
                    <input class="lm-input lm-mono" type="text" id="paystack_public_key" name="paystack_public_key"
                           value="<?= lm_e((string) ($settings['paystack_public_key'] ?? '')) ?>" placeholder="pk_…">
                </div>
                <div class="lm-field">
                    <label for="paystack_secret_key">Paystack secret key</label>
                    <input class="lm-input lm-mono" type="password" id="paystack_secret_key" name="paystack_secret_key"
                           value="<?= lm_e((string) ($settings['paystack_secret_key'] ?? '')) ?>" placeholder="sk_…">
                    <p class="lm-help">Also verifies the webhook signature. Never share this key.</p>
                </div>
                <div class="lm-field">
                    <label for="license_price">Licence price</label>
                    <input class="lm-input" type="number" step="0.01" min="0" id="license_price" name="license_price"
                           value="<?= lm_e((string) ($settings['license_price'] ?? '0')) ?>">
                    <p class="lm-help">Charged per licence, in the currency your Paystack account uses.</p>
                </div>
            </div>

            <div class="lm-field" style="margin-bottom:0">
                <span class="lm-label">Webhook URL</span>
                <div class="lm-keyrow">
                    <code class="lm-key"><?= lm_e($webhookUrl) ?></code>
                    <?= lm_app_copy($webhookUrl, 'Copy') ?>
                </div>
                <p class="lm-help">Paste this into Paystack → Settings → API Keys &amp; Webhooks, and subscribe to
                    <code>charge.success</code>.</p>
            </div>
        </div>
    </section>

    <section class="lm-panel">
        <div class="lm-panel__head">
            <div>
                <h2><?= lm_icon('key') ?> Licensing</h2>
                <p>How much freedom a customer has with the key they bought.</p>
            </div>
        </div>
        <div class="lm-panel__body">
            <div class="lm-formgrid">
                <div class="lm-field">
                    <label for="max_domain_changes">Domain changes allowed</label>
                    <input class="lm-input" type="number" min="1" max="100" id="max_domain_changes" name="max_domain_changes"
                           value="<?= lm_e((string) ($settings['max_domain_changes'] ?? 3)) ?>">
                    <p class="lm-help">Per licence. The customer makes the change themselves from their dashboard.</p>
                </div>
                <div class="lm-field">
                    <label for="api_secret_key">API secret key</label>
                    <input class="lm-input lm-mono" type="text" id="api_secret_key" name="api_secret_key"
                           value="<?= lm_e((string) ($settings['api_secret_key'] ?? '')) ?>">
                    <p class="lm-help">Lets a trusted product create licences automatically.</p>
                </div>
                <div class="lm-field">
                    <label for="whitelisted_ips">Download whitelist</label>
                    <input class="lm-input lm-mono" type="text" id="whitelisted_ips" name="whitelisted_ips"
                           value="<?= lm_e(implode(', ', (array) ($settings['whitelisted_ips'] ?? array()))) ?>"
                           placeholder="127.0.0.1, ::1">
                    <p class="lm-help">Comma-separated. These addresses may download packages without a key.</p>
                </div>
                <div class="lm-field">
                    <label for="trusted_proxies">Trusted proxies</label>
                    <input class="lm-input lm-mono" type="text" id="trusted_proxies" name="trusted_proxies"
                           value="<?= lm_e((string) ($settings['trusted_proxies'] ?? '')) ?>" placeholder="10.0.0.0/8">
                    <p class="lm-help">Only these may set <code>X-Forwarded-For</code>. Empty means trust nobody —
                        the safe default unless the site is behind Cloudflare or a load balancer.</p>
                </div>
                <div class="lm-field">
                    <label for="vendor_whatsapp">Vendor WhatsApp</label>
                    <input class="lm-input" type="text" id="vendor_whatsapp" name="vendor_whatsapp"
                           value="<?= lm_e((string) ($settings['vendor_whatsapp'] ?? '')) ?>" placeholder="+234 800 000 0000">
                    <p class="lm-help">Shown as a contact button when a licence's update access is on hold.</p>
                </div>
                <div class="lm-field">
                    <label for="vendor_contact_message">Vendor contact note</label>
                    <input class="lm-input" type="text" id="vendor_contact_message" name="vendor_contact_message"
                           value="<?= lm_e((string) ($settings['vendor_contact_message'] ?? '')) ?>"
                           placeholder="Message shown next to the contact button">
                </div>
            </div>
        </div>
    </section>

    <section class="lm-panel">
        <div class="lm-panel__head">
            <div>
                <h2><?= lm_icon('mail') ?> Email (SMTP)</h2>
                <p>Licence delivery, approval notices and update reminders all leave through this account.</p>
            </div>
        </div>
        <div class="lm-panel__body">
            <div class="lm-formgrid">
                <div class="lm-field">
                    <label for="smtp_host">Host</label>
                    <input class="lm-input" type="text" id="smtp_host" name="smtp_host"
                           value="<?= lm_e((string) ($settings['smtp_host'] ?? '')) ?>" placeholder="smtp.example.com">
                </div>
                <div class="lm-field">
                    <label for="smtp_port">Port</label>
                    <input class="lm-input" type="text" id="smtp_port" name="smtp_port"
                           value="<?= lm_e((string) ($settings['smtp_port'] ?? '587')) ?>" placeholder="587">
                </div>
                <div class="lm-field">
                    <label for="smtp_encryption">Encryption</label>
                    <select class="lm-select" id="smtp_encryption" name="smtp_encryption">
                        <?php foreach (array('auto' => 'Auto', 'tls' => 'STARTTLS', 'ssl' => 'SSL / SMTPS', 'none' => 'None') as $value => $label): ?>
                            <option value="<?= $value ?>" <?= ($settings['smtp_encryption'] ?? 'auto') === $value ? 'selected' : '' ?>>
                                <?= lm_e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="lm-field">
                    <label for="smtp_timeout">Timeout (seconds)</label>
                    <input class="lm-input" type="number" min="5" max="120" id="smtp_timeout" name="smtp_timeout"
                           value="<?= lm_e((string) ($settings['smtp_timeout'] ?? 20)) ?>">
                </div>
                <div class="lm-field">
                    <label for="smtp_user">Username</label>
                    <input class="lm-input" type="text" id="smtp_user" name="smtp_user"
                           value="<?= lm_e((string) ($settings['smtp_user'] ?? '')) ?>" autocomplete="off">
                </div>
                <div class="lm-field">
                    <label for="smtp_pass">Password</label>
                    <input class="lm-input" type="password" id="smtp_pass" name="smtp_pass"
                           value="" placeholder="Leave blank to keep the stored password" autocomplete="new-password">
                    <p class="lm-help">
                        <?= !empty($settings['smtp_pass']) ? 'A password is stored.' : 'No password stored yet.' ?>
                    </p>
                </div>
                <div class="lm-field">
                    <label for="smtp_from_email">From address</label>
                    <input class="lm-input" type="email" id="smtp_from_email" name="smtp_from_email"
                           value="<?= lm_e((string) ($settings['smtp_from_email'] ?? '')) ?>" placeholder="licences@example.com">
                </div>
                <div class="lm-field">
                    <label for="smtp_from_name">From name</label>
                    <input class="lm-input" type="text" id="smtp_from_name" name="smtp_from_name"
                           value="<?= lm_e((string) ($settings['smtp_from_name'] ?? '')) ?>" placeholder="Licence Desk">
                </div>
            </div>

            <label class="lm-check">
                <input type="checkbox" name="smtp_verify_peer" value="1"
                    <?= !empty($settings['smtp_verify_peer']) ? 'checked' : '' ?>>
                <span class="txt">
                    <strong>Verify the server certificate</strong>
                    <small>Leave on. Turning it off lets a man-in-the-middle read the SMTP password.</small>
                </span>
            </label>
        </div>
    </section>

    <section class="lm-panel">
        <div class="lm-panel__head">
            <div>
                <h2><?= lm_icon('bell') ?> Notifications</h2>
                <p>What customers hear about a new release, and when.</p>
            </div>
            <label class="lm-check" style="margin:0">
                <input type="checkbox" name="update_notify_enabled" value="1"
                    <?= !empty($settings['update_notify_enabled']) ? 'checked' : '' ?>>
                <span class="txt"><strong>Send update emails</strong></span>
            </label>
        </div>
        <div class="lm-panel__body">
            <div class="lm-formgrid">
                <div class="lm-field">
                    <label for="update_notify_delay_minutes">Delay before sending (minutes)</label>
                    <input class="lm-input" type="number" min="0" id="update_notify_delay_minutes" name="update_notify_delay_minutes"
                           value="<?= lm_e((string) ($settings['update_notify_delay_minutes'] ?? 0)) ?>">
                    <p class="lm-help">A grace period to pull a bad release before anyone is told about it.</p>
                </div>
                <div class="lm-field">
                    <label for="update_reminder_hours">Reminder interval (hours)</label>
                    <input class="lm-input" type="number" min="1" id="update_reminder_hours" name="update_reminder_hours"
                           value="<?= lm_e((string) ($settings['update_reminder_hours'] ?? 24)) ?>">
                </div>
                <div class="lm-field">
                    <label for="update_reminder_max">Maximum reminders</label>
                    <input class="lm-input" type="number" min="0" id="update_reminder_max" name="update_reminder_max"
                           value="<?= lm_e((string) ($settings['update_reminder_max'] ?? 1)) ?>">
                    <p class="lm-help">0 disables reminders; the first notice is still sent.</p>
                </div>
                <div class="lm-field">
                    <label for="update_email_batch_size">Emails per batch</label>
                    <input class="lm-input" type="number" min="1" id="update_email_batch_size" name="update_email_batch_size"
                           value="<?= lm_e((string) ($settings['update_email_batch_size'] ?? 25)) ?>">
                    <p class="lm-help">Lower it if the host throttles outgoing mail.</p>
                </div>
            </div>

            <label class="lm-check" style="margin-bottom:16px">
                <input type="checkbox" name="update_skip_if_downloaded" value="1"
                    <?= !empty($settings['update_skip_if_downloaded']) ? 'checked' : '' ?>>
                <span class="txt">
                    <strong>Skip customers who already downloaded</strong>
                    <small>Anyone who fetched the package does not also get a reminder about it.</small>
                </span>
            </label>

            <div class="lm-field">
                <label for="update_instructions_admin">How-to text — admin triggered</label>
                <textarea class="lm-textarea" id="update_instructions_admin" name="update_instructions_admin"
                          placeholder="Leave blank for the built-in instructions."><?= lm_e((string) ($settings['update_instructions_admin'] ?? '')) ?></textarea>
            </div>
            <div class="lm-field" style="margin-bottom:0">
                <label for="update_instructions_cron">How-to text — cron triggered</label>
                <textarea class="lm-textarea" id="update_instructions_cron" name="update_instructions_cron"
                          placeholder="Leave blank for the built-in instructions."><?= lm_e((string) ($settings['update_instructions_cron'] ?? '')) ?></textarea>
            </div>
        </div>
    </section>

    <section class="lm-panel">
        <div class="lm-panel__head">
            <div>
                <h2><?= lm_icon('terminal') ?> Storage &amp; cron</h2>
                <p>Where packages live and what wakes the worker up.</p>
            </div>
        </div>
        <div class="lm-panel__body">
            <div class="lm-formgrid">
                <div class="lm-field">
                    <label for="updates_storage_dir">Updates folder</label>
                    <input class="lm-input lm-mono" type="text" id="updates_storage_dir" name="updates_storage_dir"
                           value="<?= lm_e((string) ($settings['updates_storage_dir'] ?? '')) ?>" placeholder="Leave blank for storage/updates">
                    <p class="lm-help">Absolute path, or blank to use the built-in folder.</p>
                </div>
                <div class="lm-field">
                    <label for="max_update_size_mb">Maximum package size (MB)</label>
                    <input class="lm-input" type="number" min="1" id="max_update_size_mb" name="max_update_size_mb"
                           value="<?= lm_e((string) ($settings['max_update_size_mb'] ?? 128)) ?>">
                    <p class="lm-help">Must not exceed PHP's <code>upload_max_filesize</code>
                        (<?= lm_e((string) ini_get('upload_max_filesize')) ?>).</p>
                </div>
                <div class="lm-field">
                    <label for="release_keep">Releases kept per project</label>
                    <input class="lm-input" type="number" min="1" max="50" id="release_keep" name="release_keep"
                           value="<?= (int) ($settings['release_keep'] ?? 1) ?>">
                    <p class="lm-help"><code>1</code> keeps only the current release: the previous ZIP is
                        deleted as soon as a new one is published. Raise it only if you need to go back.</p>
                </div>
                <div class="lm-field">
                    <label for="release_keep_days">Keep releases for at least (days)</label>
                    <input class="lm-input" type="number" min="0" max="3650" id="release_keep_days" name="release_keep_days"
                           value="<?= (int) ($settings['release_keep_days'] ?? 0) ?>">
                    <p class="lm-help"><code>0</code> means the count above is the only rule. Otherwise a release
                        younger than this stays even when it falls outside the count.</p>
                </div>
                <div class="lm-field">
                    <label for="github_api_base">GitHub API base</label>
                    <input class="lm-input lm-mono" type="url" id="github_api_base" name="github_api_base"
                           value="<?= lm_e((string) ($settings['github_api_base'] ?? 'https://api.github.com')) ?>">
                    <p class="lm-help">Only change this for GitHub Enterprise.</p>
                </div>
            </div>

            <label class="lm-check" style="margin-top:16px">
                <input type="checkbox" name="release_auto_prune" value="1"
                    <?= !empty($settings['release_auto_prune']) ? 'checked' : '' ?>>
                <span class="txt">
                    <strong>Delete the old release automatically after every publish</strong>
                    <small>Applies to GitHub pulls and manual uploads. The current release is never deleted, and
                        anything that cannot be deleted is reported on the dashboard and in GitHub Pull instead of
                        failing quietly.</small>
                </span>
            </label>

            <div class="lm-field" style="margin-bottom:0">
                <span class="lm-label">Cron URL</span>
                <div class="lm-keyrow">
                    <code class="lm-key"><?= lm_e($cronUrl) ?></code>
                    <?= lm_app_copy($cronUrl, 'Copy') ?>
                </div>
                <p class="lm-help">Call this every few minutes from cPanel → Cron Jobs to send queued notifications.
                    The secret is generated on first use and stored in settings.json.</p>
            </div>
        </div>
    </section>

    <div class="lm-btnrow" style="margin-bottom:30px">
        <button type="submit" class="lm-btn lm-btn--glow"><?= lm_icon('check') ?> Save settings</button>
        <a class="lm-btn lm-btn--ghost" href="settings.php">Discard changes</a>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var oauthForm = document.getElementById('ghOAuthForm');
    if (!oauthForm) return;

    var pollTimer = null;
    var methodLabels = {
        oauth: 'GitHub OAuth (One-Click)',
        device: 'GitHub OAuth (Device Flow)',
        pat: 'Personal Access Token'
    };

    function byId(id) { return document.getElementById(id); }

    function showFeedback(message, kind) {
        var box = byId('ghFeedback');
        if (!box) return;
        if (!message) {
            box.hidden = true;
            box.innerHTML = '';
            return;
        }
        var cls = 'lm-note';
        if (kind === 'ok') cls += ' lm-note--ok';
        else if (kind === 'warn') cls += ' lm-note--warn';
        else if (kind === 'err') cls += ' lm-note--bad';
        var esc = window.escapeHtml ? window.escapeHtml(String(message)) : String(message).replace(/[&<>"]/g, '');
        box.className = cls;
        box.innerHTML = '<span>' + esc + '</span>';
        box.hidden = false;
    }

    function markConnected(payload) {
        var badge = byId('ghConnBadge');
        var login = payload.login ? '@' + payload.login : '';
        if (badge) {
            badge.className = 'lm-badge lm-badge--ok';
            badge.textContent = 'Connected' + (login ? ' · ' + login : '');
        }
        var unreadable = byId('ghUnreadableBanner');
        if (unreadable) unreadable.hidden = true;

        var card = byId('ghConnectedCard');
        if (card) card.hidden = false;

        var who = byId('ghConnectedWho');
        if (who) who.textContent = login ? ('Connected as ' + login) : 'GitHub account connected';

        var methodEl = byId('ghConnectedMethod');
        if (methodEl && payload.auth_method) {
            methodEl.textContent = methodLabels[payload.auth_method] || 'Shared GitHub Token';
        }
        var maskEl = byId('ghConnectedMask');
        if (maskEl && payload.masked) {
            maskEl.textContent = payload.masked;
        }
        var scopesEl = byId('ghConnectedScopes');
        var scopesWrap = byId('ghConnectedScopesWrap');
        if (scopesEl && Array.isArray(payload.scopes) && payload.scopes.length > 0) {
            scopesEl.textContent = payload.scopes.join(', ');
            if (scopesWrap) scopesWrap.hidden = false;
        }
        var label = byId('ghConnectBtnLabel');
        if (label) label.textContent = 'Reconnect with GitHub';

        var revealBtn = byId('ghPatRevealBtn');
        if (revealBtn) {
            revealBtn.hidden = (payload.auth_method === 'oauth' || payload.auth_method === 'device');
        }
    }

    function stopDevicePolling() {
        if (pollTimer) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }
    }

    async function pollDevice(intervalSec) {
        stopDevicePolling();
        var waitMs = Math.max(5, Number(intervalSec || 5)) * 1000;
        pollTimer = window.setTimeout(async function () {
            var res = await window.lmPost('ajax_github_token.php', { action: 'device_poll' });
            if (!res) return;
            if (res.status === 'success' && res.state === 'connected') {
                stopDevicePolling();
                byId('ghDeviceBox').hidden = true;
                markConnected(res);
                var msg = res.message || 'Connected to GitHub.';
                if (Array.isArray(res.warnings) && res.warnings.length > 0) {
                    msg += ' ' + res.warnings.join(' ');
                    showFeedback(msg, 'warn');
                } else {
                    showFeedback(msg, 'ok');
                }
                if (window.toast) window.toast('GitHub connected!', 'ok');
                return;
            }
            if (res.status === 'success' && res.state === 'pending') {
                pollDevice(res.interval || intervalSec);
                return;
            }
            stopDevicePolling();
            byId('ghDeviceBox').hidden = true;
            showFeedback(res.message || 'Device authorization ended.', 'err');
        }, waitMs);
    }

    oauthForm.addEventListener('submit', async function (ev) {
        var clientId = (byId('ghClientId').value || '').trim();
        var typedSecret = (byId('ghClientSecret').value || '').trim();
        var hasStoredSecret = oauthForm.getAttribute('data-has-secret') === '1';

        if (!clientId) {
            ev.preventDefault();
            showFeedback('Paste your GitHub OAuth App Client ID first (or use a Personal Access Token below).', 'err');
            byId('ghClientId').focus();
            return;
        }

        // Redirect OAuth when a Client Secret is stored or just entered: let POST navigate cleanly.
        if (hasStoredSecret || typedSecret !== '') {
            stopDevicePolling();
            return;
        }

        // Client ID only: run GitHub Device Flow without needing a Client Secret or callback redirect.
        ev.preventDefault();
        stopDevicePolling();
        showFeedback('', 'ok');
        var connectBtn = byId('ghConnectBtn');
        connectBtn.disabled = true;
        var res = await window.lmPost('ajax_github_token.php', {
            action: 'device_start',
            client_id: clientId
        });
        connectBtn.disabled = false;

        if (!res || res.status !== 'success') {
            showFeedback((res && res.message) ? res.message : 'Could not start GitHub Device Flow.', 'err');
            return;
        }

        byId('ghDeviceUserCode').textContent = res.user_code;
        byId('ghDeviceOpenLink').href = res.verification_uri || 'https://github.com/login/device';
        byId('ghDeviceBox').hidden = false;
        pollDevice(res.interval || 5);
    });

    byId('ghSaveOAuthBtn').addEventListener('click', async function () {
        var clientId = (byId('ghClientId').value || '').trim();
        var clientSecret = (byId('ghClientSecret').value || '').trim();
        var btn = byId('ghSaveOAuthBtn');
        btn.disabled = true;
        var res = await window.lmPost('ajax_github_token.php', {
            action: 'save_oauth',
            client_id: clientId,
            client_secret: clientSecret
        });
        btn.disabled = false;
        if (!res || res.status !== 'success') {
            showFeedback((res && res.message) ? res.message : 'Could not save OAuth App credentials.', 'err');
            return;
        }
        oauthForm.setAttribute('data-has-secret', res.has_secret ? '1' : '0');
        byId('ghClientSecret').value = '';
        if (res.has_secret) {
            byId('ghClientSecret').placeholder = 'Encrypted secret stored — leave blank to keep';
            byId('ghSecretHelp').innerHTML = 'Encrypted with <code>app_secret.key</code>. Leave blank to keep it.';
        }
        showFeedback(res.message, 'ok');
        if (window.toast) window.toast('OAuth App settings saved.', 'ok');
    });

    byId('ghCopyDeviceCodeBtn').addEventListener('click', function () {
        var code = (byId('ghDeviceUserCode').textContent || '').trim();
        if (!code || code === '—') return;
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(code);
            if (window.toast) window.toast('Verification code copied!', 'ok');
        }
    });

    byId('ghDeviceCancelBtn').addEventListener('click', async function () {
        stopDevicePolling();
        byId('ghDeviceBox').hidden = true;
        await window.lmPost('ajax_github_token.php', { action: 'device_cancel' });
    });

    byId('ghVerifyBtn').addEventListener('click', async function () {
        var btn = byId('ghVerifyBtn');
        btn.disabled = true;
        var res = await window.lmPost('ajax_github_token.php', { action: 'test' });
        btn.disabled = false;
        if (!res || res.status !== 'success') {
            showFeedback((res && res.message) ? res.message : 'Connection verification failed.', 'err');
            return;
        }
        var extra = '';
        if (typeof res.repositories === 'number') {
            extra += ' Accessible repositories (private + public): ' + res.repositories + '.';
        }
        if (typeof res.remaining === 'number' && typeof res.limit === 'number') {
            extra += ' API quota: ' + res.remaining + '/' + res.limit + '.';
        }
        if (Array.isArray(res.warnings) && res.warnings.length > 0) {
            showFeedback(res.message + extra + ' ' + res.warnings.join(' '), 'warn');
        } else {
            showFeedback(res.message + extra, 'ok');
        }
        markConnected({ login: res.login, scopes: res.scopes });
    });

    byId('ghDisconnectBtn').addEventListener('click', async function () {
        if (!window.confirm('Disconnect this GitHub account from License Manager? Projects without their own token will stop pulling until you reconnect.')) {
            return;
        }
        stopDevicePolling();
        var res = await window.lmPost('ajax_github_token.php', { action: 'clear' });
        if (!res || res.status !== 'success') {
            showFeedback((res && res.message) ? res.message : 'Could not disconnect GitHub.', 'err');
            return;
        }
        byId('ghConnectedCard').hidden = true;
        var badge = byId('ghConnBadge');
        if (badge) {
            badge.className = 'lm-badge lm-badge--info';
            badge.textContent = 'Not connected';
        }
        var label = byId('ghConnectBtnLabel');
        if (label) label.textContent = 'Connect with GitHub';
        showFeedback(res.message, 'ok');
        if (window.toast) window.toast('GitHub disconnected.', 'ok');
    });

    byId('ghPatSaveBtn').addEventListener('click', async function () {
        var token = (byId('ghManualToken').value || '').trim();
        var res = await window.lmPost('ajax_github_token.php', { action: 'save', token: token });
        if (!res || res.status !== 'success') {
            showFeedback((res && res.message) ? res.message : 'Could not save token.', 'err');
            return;
        }
        byId('ghManualToken').value = '';
        markConnected(res);
        showFeedback(res.message, 'ok');
        if (window.toast) window.toast('Token saved encrypted.', 'ok');
    });

    byId('ghPatTestBtn').addEventListener('click', async function () {
        var token = (byId('ghManualToken').value || '').trim();
        var res = await window.lmPost('ajax_github_token.php', { action: 'test', token: token });
        if (!res || res.status !== 'success') {
            showFeedback((res && res.message) ? res.message : 'Token test failed.', 'err');
            return;
        }
        var kind = (Array.isArray(res.warnings) && res.warnings.length > 0) ? 'warn' : 'ok';
        showFeedback(res.message + (res.warnings && res.warnings.length ? ' ' + res.warnings.join(' ') : ''), kind);
    });

    var revealBtn = byId('ghPatRevealBtn');
    if (revealBtn) {
        revealBtn.addEventListener('click', async function () {
            var input = byId('ghManualToken');
            if (input.type === 'text' && input.value !== '') {
                input.type = 'password';
                input.value = '';
                revealBtn.textContent = 'Reveal saved token';
                return;
            }
            var res = await window.lmPost('ajax_github_token.php', { action: 'reveal' });
            if (!res || res.status !== 'success') {
                showFeedback((res && res.message) ? res.message : 'Could not reveal token.', 'err');
                return;
            }
            input.type = 'text';
            input.value = res.token || '';
            revealBtn.textContent = 'Hide token';
        });
    }
});
</script>

<?php lm_app_end(); ?>
