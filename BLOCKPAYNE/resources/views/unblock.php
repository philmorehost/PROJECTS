<?php
declare(strict_types=1);

use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Security;
use App\Support\Settings;

$siteTitle = Settings::get('site_title', 'BlockPayne');
$presetEmail = trim((string) ($_POST['email'] ?? $_GET['email'] ?? ''));

ob_start();
?>
<header class="bp-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
      <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
      <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
    </a>
    <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">&larr; Back to Login</a>
  </div>
</header>

<main class="bp-container" style="max-width:460px;padding-top:45px;padding-bottom:64px;">
  <div class="bp-card">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
      <span class="bp-badge bp-badge-info" style="display:inline-flex;align-items:center;gap:5px;">
        <?= Icons::svg('shield', 13) ?>
        <span>Security &amp; Firewall Recovery</span>
      </span>
      <span class="bp-badge bp-badge-success" style="font-size:11px;">Admin Self-Help</span>
    </div>

    <h1 style="font-size:22px;margin:10px 0 6px;">Administrator Self-Unblock</h1>
    <p class="bp-muted" style="font-size:13px;line-height:1.5;margin:0 0 18px;">
      If you are locked out or your IP was blocked by the security firewall, enter your administrator credentials, <strong>Security PIN</strong>, and <strong>Google Authenticator</strong> or <strong>Email OTP</strong> to restore access immediately.
    </p>

    <?php if (!empty($error)): ?>
      <div class="bp-card-compact bp-mb-4" role="alert" style="border-color:#ef4444;background:rgba(239,68,68,0.1);color:#fca5a5;font-size:13px;line-height:1.4;">
        <?= bp_e($error) ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($message)): ?>
      <div class="bp-card-compact bp-mb-4" role="status" style="border-color:#10b981;background:rgba(16,185,129,0.1);color:#6ee7b7;font-size:13px;line-height:1.4;">
        <?= bp_e($message) ?>
      </div>
    <?php endif; ?>

    <form method="post" action="<?= bp_e(bp_url('unblock')) ?>" autocomplete="off">
      <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">

      <div class="bp-field">
        <label class="bp-label">1. Administrator Email or Username</label>
        <input type="text" name="email" class="bp-input" value="<?= bp_e($presetEmail) ?>" placeholder="admin@example.com" required autofocus>
      </div>

      <div class="bp-field">
        <label class="bp-label">2. Administrator Password</label>
        <input type="password" name="password" class="bp-input" placeholder="Your current administrator password" required>
      </div>

      <div class="bp-field">
        <label class="bp-label">3. Master Security PIN (6–12 Digits)</label>
        <input type="password" name="security_pin" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{4,12}" maxlength="12" placeholder="Enter Security PIN" required>
      </div>

      <div class="bp-field">
        <div class="bp-row-between" style="margin-bottom:4px;">
          <label class="bp-label" style="margin:0;">4. Google Authenticator OR Email OTP</label>
          <button type="submit" name="action" value="send_otp" formnovalidate class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:11.5px;padding:2px 8px;color:var(--bp-accent);">
            <?= Icons::svg('mail', 12) ?> <span>Send Email OTP</span>
          </button>
        </div>
        <input type="text" name="security_code" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="Enter 6-digit code from Google Auth or Email" required>
        <p class="bp-subtle" style="font-size:11.5px;margin:4px 0 0;">
          Open your <strong>Google Authenticator</strong> app and enter the live 6-digit code, or click <em>Send Email OTP</em> to receive a code in your inbox.
        </p>
      </div>

      <div class="bp-flex-gap bp-mt-4" style="flex-direction:column;">
        <button type="submit" name="action" value="unblock" class="bp-btn bp-btn-primary bp-btn-block" style="padding:11px;font-size:14px;font-weight:700;">
          <?= Icons::svg('shield', 16) ?>
          <span>Verify &amp; Unblock Administrator Access</span>
        </button>

        <div style="text-align:center;margin-top:12px;">
          <a href="<?= bp_e(bp_url('login')) ?>" class="bp-subtle" style="font-size:12.5px;text-decoration:none;">
            &larr; Return to Sign In
          </a>
        </div>
      </div>
    </form>
  </div>
</main>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Administrator Self-Unblock';
require __DIR__ . '/layout.php';
