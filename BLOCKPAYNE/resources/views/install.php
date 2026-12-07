<?php
declare(strict_types=1);

use App\Services\AccountSecurity;
use App\Services\LicenseService;
use App\Support\Env;
use App\Support\QrCode;
use App\Support\Icons;
use App\Support\Security;

/**
 * 4-Stage Dynamic Web Installer View
 * Expects: $stage (int 1..4), $reqs (array), $error (?string), $message (?string), $old (array)
 */
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$detectedDomain = LicenseService::normalizeDomain($host);
$old = is_array($old ?? null) ? $old : [];
$setupToken = is_string($setupToken ?? null) ? $setupToken : '';
$installPostUrl = bp_url('install/index.php');
$selectedAdminMfa = (string) ($old['mfa_method'] ?? 'totp');

ob_start();
?>
<main class="bp-container" style="max-width:640px;padding-top:36px;padding-bottom:60px;">
  <div class="bp-row-between bp-mb-4">
    <div class="bp-brand-row">
      <span id="bp-install-badge-preview" class="bp-brand-badge">B</span>
      <div>
        <div style="font-weight:800;font-size:18px;">BlockPayne Setup</div>
        <div class="bp-subtle" style="font-size:12.5px;">4-Stage Non-Custodial Gateway Installer</div>
      </div>
    </div>
    <span class="bp-badge bp-badge-info">Stage <?= (int) $stage ?> of 4</span>
  </div>

  <!-- Progress Stepper -->
  <div class="bp-grid-4 bp-mb-4" style="grid-template-columns:repeat(4,1fr);gap:6px;">
    <?php foreach ([1 => '1. License', 2 => '2. Database', 3 => '3. Branding', 4 => '4. Ready'] as $num => $lbl): ?>
      <div class="bp-step <?= $stage === $num ? 'active' : ($stage > $num ? 'done' : '') ?>"><?= bp_e($lbl) ?></div>
    <?php endforeach; ?>
  </div>

  <?php if (!empty($error)): ?>
    <div class="bp-card-compact bp-mb-4" role="alert" style="border-color:rgba(239,68,68,0.55);background:rgba(239,68,68,0.12);color:#fca5a5;">
      <strong style="display:block;margin-bottom:2px;">Action Required</strong>
      <span><?= bp_e($error) ?></span>
    </div>
  <?php endif; ?>

  <?php if (!empty($message) && empty($error)): ?>
    <div class="bp-card-compact bp-mb-4" role="status" style="border-color:rgba(16,185,129,0.45);background:rgba(16,185,129,0.1);color:#6ee7b7;">
      <?= bp_e($message) ?>
    </div>
  <?php endif; ?>

  <?php if ($stage === 1): ?>
    <div class="bp-card">
      <h2 style="margin:0 0 6px;font-size:19px;">Stage 1: System &amp; License Verification</h2>
      <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;">
        Verify server extensions and activate your license for <code class="bp-mono"><?= bp_e($detectedDomain) ?></code>.
      </p>

      <div class="bp-table-wrap bp-mb-4">
        <table class="bp-table">
          <thead>
            <tr><th>Check</th><th>Required</th><th>Status</th></tr>
          </thead>
          <tbody>
            <?php foreach ($reqs['checks'] as $chk): ?>
              <tr>
                <td><?= bp_e($chk['label']) ?></td>
                <td class="bp-subtle"><?= bp_e($chk['required']) ?></td>
                <td>
                  <?php if ($chk['passed']): ?>
                    <span class="bp-badge bp-badge-success">&#10003; <?= bp_e($chk['current']) ?></span>
                  <?php else: ?>
                    <span class="bp-badge bp-badge-danger">&#10007; <?= bp_e($chk['current']) ?></span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <form method="post" action="<?= bp_e($installPostUrl) ?>" onsubmit="var b=this.querySelector('button[type=submit]');if(b){b.disabled=true;b.textContent='Verifying with License Manager...';}">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <input type="hidden" name="stage" value="1">

        <div class="bp-field">
          <label class="bp-label" for="bp-lic-domain">Licensed Domain</label>
          <input
            id="bp-lic-domain"
            type="text"
            name="license_domain"
            class="bp-input bp-mono"
            required
            value="<?= bp_e((string) ($old['license_domain'] ?? $detectedDomain)) ?>"
          >
          <div class="bp-subtle" style="font-size:11.5px;margin-top:4px;">
            Auto-detected from your URL. Adjust only if your license is registered to your root domain behind a proxy/subdomain.
          </div>
        </div>

        <div class="bp-field">
          <label class="bp-label" for="bp-lic-key">License Key</label>
          <input
            id="bp-lic-key"
            type="text"
            name="license_key"
            class="bp-input bp-mono"
            required
            autocomplete="off"
            value="<?= bp_e((string) ($old['license_key'] ?? '')) ?>"
            placeholder="Paste your active license key"
          >
          <div class="bp-subtle bp-mt-2" style="font-size:12px;">
            Validated via <a href="<?= bp_e(LicenseService::DOCS_URL) ?>" target="_blank" rel="noopener" style="color:#34d399;text-decoration:underline;">License Manager API</a>
            &middot; Need a key? <a href="<?= bp_e(LicenseService::ORDER_URL) ?>" target="_blank" rel="noopener" style="color:#34d399;text-decoration:underline;">Order for <?= bp_e($detectedDomain) ?></a>
          </div>
        </div>

        <button type="submit" class="bp-btn bp-btn-primary bp-btn-block" <?= !$reqs['all_passed'] ? 'disabled' : '' ?>>
          <span>Verify License &amp; Continue</span>
          <?= Icons::svg('arrow-right', 16) ?>
        </button>
      </form>
    </div>

  <?php elseif ($stage === 2): ?>
    <div class="bp-card">
      <div class="bp-row-between bp-mb-2">
        <h2 style="margin:0;font-size:19px;">Stage 2: Database Connection</h2>
        <a href="<?= bp_e($installPostUrl . '?setup=' . rawurlencode($setupToken) . '&back=1') ?>" class="bp-subtle" style="font-size:12.5px;text-decoration:underline;">&larr; Change License</a>
      </div>
      <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;">
        Connect your MySQL / MariaDB database, auto-generate <code class="bp-mono">.env</code>, and run schema migrations.
      </p>

      <form method="post" action="<?= bp_e($installPostUrl) ?>" onsubmit="var b=this.querySelector('button[type=submit]');if(b){b.disabled=true;b.textContent='Connecting & Running Migrations...';}">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <input type="hidden" name="stage" value="2">
        <input type="hidden" name="_setup_token" value="<?= bp_e($setupToken) ?>">
        <?php if (Env::get('DB_CONNECTION') === 'pglite'): ?>
          <input type="hidden" name="db_driver" value="pglite">
        <?php endif; ?>

        <div class="bp-grid-2">
          <div class="bp-field">
            <label class="bp-label">Database Host</label>
            <input type="text" name="db_host" class="bp-input" value="<?= bp_e((string) ($old['db_host'] ?? Env::get('DB_HOST', 'localhost') ?? 'localhost')) ?>" required>
          </div>
          <div class="bp-field">
            <label class="bp-label">Port</label>
            <input type="text" name="db_port" class="bp-input" value="<?= bp_e((string) ($old['db_port'] ?? Env::get('DB_PORT', '3306') ?? '3306')) ?>" required>
          </div>
        </div>

        <div class="bp-field">
          <label class="bp-label">Database Name</label>
          <input type="text" name="db_database" class="bp-input" value="<?= bp_e((string) ($old['db_database'] ?? Env::get('DB_DATABASE', '') ?? '')) ?>" placeholder="cpaneluser_blockpayne" required>
        </div>

        <div class="bp-grid-2">
          <div class="bp-field">
            <label class="bp-label">Database Username</label>
            <input type="text" name="db_username" class="bp-input" value="<?= bp_e((string) ($old['db_username'] ?? Env::get('DB_USERNAME', '') ?? '')) ?>" placeholder="cpaneluser_dbuser" required>
          </div>
          <div class="bp-field">
            <label class="bp-label">Database Password</label>
            <input type="password" name="db_password" class="bp-input" placeholder="Database password">
          </div>
        </div>

        <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">
          <span>Test Connection &amp; Run Migrations</span>
          <?= Icons::svg('arrow-right', 16) ?>
        </button>
      </form>
    </div>

  <?php elseif ($stage === 3): ?>
    <div class="bp-card">
      <div class="bp-row-between bp-mb-2">
        <h2 style="margin:0;font-size:19px;">Stage 3: Super Admin &amp; Branding</h2>
        <a href="<?= bp_e($installPostUrl . '?setup=' . rawurlencode($setupToken) . '&back=2') ?>" class="bp-subtle" style="font-size:12.5px;text-decoration:underline;">&larr; Database Settings</a>
      </div>
      <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;">
        Your SVG Favicon &amp; Logo Badge auto-generate from the first letter of your Site Title.
      </p>

      <form id="bp-install-admin-form" method="post" action="<?= bp_e($installPostUrl) ?>">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <input type="hidden" name="stage" value="3">
        <input type="hidden" name="_setup_token" value="<?= bp_e($setupToken) ?>">

        <div class="bp-grid-3">
          <div class="bp-field" style="grid-column: span 2;">
            <label class="bp-label">Site Title</label>
            <input id="bp-install-title" type="text" name="site_title" class="bp-input" value="<?= bp_e((string) ($old['site_title'] ?? 'BlockPayne')) ?>" required>
          </div>
          <div class="bp-field">
            <label class="bp-label">Accent Color</label>
            <input id="bp-install-color" type="color" name="brand_color" class="bp-input" value="<?= bp_e((string) ($old['brand_color'] ?? '#10b981')) ?>" style="padding:4px;height:44px;">
          </div>
        </div>

        <div class="bp-field">
          <label class="bp-label">Gateway Operational Fee (%)</label>
          <input type="number" step="0.01" min="0" max="15" name="gateway_fee_percent" class="bp-input" value="<?= bp_e((string) ($old['gateway_fee_percent'] ?? '0.50')) ?>" required>
        </div>

        <hr style="border:none;border-top:1px solid #1e293b;margin:16px 0;">

        <div class="bp-field">
          <label class="bp-label">Super Admin Name</label>
          <input type="text" name="admin_name" class="bp-input" value="<?= bp_e((string) ($old['admin_name'] ?? '')) ?>" placeholder="Platform Administrator" required>
        </div>

        <div class="bp-grid-2">
          <div class="bp-field">
            <label class="bp-label" for="bp-install-admin-email">Admin Email</label>
            <input id="bp-install-admin-email" type="email" name="admin_email" class="bp-input" value="<?= bp_e((string) ($old['admin_email'] ?? '')) ?>" placeholder="admin@yourdomain.com" required>
          </div>
          <div class="bp-field">
            <label class="bp-label">Admin Password (min 12 chars)</label>
            <input type="password" name="admin_password" class="bp-input" minlength="12" autocomplete="new-password" required>
          </div>
        </div>

        <hr style="border:none;border-top:1px solid #1e293b;margin:18px 0;">
        <h3 style="margin:0 0 12px;font-size:16px;">Protect your Admin Account</h3>
        <div class="bp-grid-2">
          <div class="bp-field">
            <label class="bp-label">Security PIN (6–12 digits)</label>
            <input type="password" name="admin_pin" class="bp-input" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="new-password" required>
          </div>
          <div class="bp-field">
            <label class="bp-label">Confirm PIN</label>
            <input type="password" name="admin_pin_confirm" class="bp-input" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="new-password" required>
          </div>
        </div>
        <div class="bp-field">
          <label class="bp-label" for="bp-install-mfa-method">Second Factor</label>
          <select id="bp-install-mfa-method" name="mfa_method" class="bp-select">
            <option value="totp" <?= $selectedAdminMfa === 'totp' ? 'selected' : '' ?>>Google Authenticator / compatible app (recommended)</option>
            <option value="email" <?= $selectedAdminMfa === 'email' ? 'selected' : '' ?>>Email one-time code</option>
          </select>
        </div>
        <div id="bp-install-totp" class="bp-card-compact bp-mb-4 <?= $selectedAdminMfa === 'email' ? 'bp-hidden' : '' ?>" style="text-align:center;">
          <p class="bp-muted" style="margin:0 0 10px;font-size:13px;">Scan with Google Authenticator, Microsoft Authenticator or any TOTP app, then enter its six-digit code below.</p>
          <?php if (!empty($adminTotpSecret)): ?>
            <div style="display:inline-block;background:#fff;padding:8px;border-radius:10px;"><?= QrCode::svg(AccountSecurity::totpUri($adminTotpSecret, 'admin'), 170) ?></div>
            <div class="bp-mono" style="font-size:12px;letter-spacing:1px;word-break:break-all;margin:8px 0;" aria-label="Authenticator setup key"><?= bp_e($adminTotpSecret) ?></div>
          <?php endif; ?>
          <p class="bp-subtle" style="font-size:11px;margin:0;">Keep this setup key private. It expires in 10 minutes; reload if it does.</p>
        </div>
        <div class="bp-field"><label class="bp-label">cPanel Sender Email (for merchant verification codes)</label>
          <input type="email" name="mail_from_address" class="bp-input" value="<?= bp_e((string) ($old['mail_from_address'] ?? ('security@' . $detectedDomain))) ?>" placeholder="security@yourdomain.com" required>
          <div class="bp-subtle" style="font-size:11.5px;margin-top:4px;">Set up this mailbox on your hosted domain before opening merchant signups.</div>
        </div>
        <div id="bp-install-email" class="bp-card-compact bp-mb-4 <?= $selectedAdminMfa === 'email' ? '' : 'bp-hidden' ?>">
          <button id="bp-install-send-code" type="submit" name="install_action" value="send_admin_code" formnovalidate class="bp-btn bp-btn-secondary bp-btn-sm">Send Email Code</button>
          <p class="bp-subtle" style="font-size:11.5px;margin:8px 0 0;">Email must work on this server. If it cannot send, choose an authenticator instead.</p>
        </div>
        <div class="bp-field">
          <label class="bp-label" for="bp-install-security-code">Six-Digit <?= $selectedAdminMfa === 'email' ? 'Email' : 'Authenticator' ?> Code</label>
          <input id="bp-install-security-code" type="text" name="security_code" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required placeholder="123456">
        </div>
        <div class="bp-field">
          <label style="display:flex;align-items:center;gap:9px;font-size:13px;cursor:pointer;">
            <input type="checkbox" name="kyc_enabled" value="1" <?= !empty($old['kyc_enabled']) ? 'checked' : '' ?>>
            Require approved merchant KYC/KYB before accepting payments
          </label>
        </div>
        <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">
          <span>Create Secure Admin &amp; Finish Setup</span>
          <?= Icons::svg('check', 16) ?>
        </button>
      </form>
    </div>

  <?php else: ?>
    <div class="bp-card" style="text-align:center;">
      <div class="bp-badge bp-badge-success bp-mb-2">Installation Locked &amp; Complete</div>
      <h2 style="margin:6px 0 8px;font-size:22px;">Your Crypto Gateway is Ready!</h2>
      <p class="bp-muted" style="margin:0 0 18px;font-size:14px;">
        Lock file written to <code class="bp-mono">storage/installed</code>. Add this 1-minute Cron job in cPanel to poll blockchain nodes automatically:
      </p>

      <div class="bp-card-compact bp-mono" style="text-align:left;font-size:12.5px;background:#020617;margin-bottom:20px;overflow-x:auto;">
        * * * * * php <?= bp_e(BP_ROOT) ?>/artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1
      </div>

      <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary bp-btn-block">
        <span>Enter Admin Panel</span>
        <?= Icons::svg('arrow-right', 16) ?>
      </a>
    </div>
  <?php endif; ?>
</main>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Installer';
require __DIR__ . '/layout.php';
