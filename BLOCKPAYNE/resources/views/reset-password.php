<?php
declare(strict_types=1);

use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Security;
use App\Support\Settings;

/**
 * Reset Password View
 * Expects: $tokenRow (?array), $rawToken (string), $error (?string), $success (?string)
 */
$siteTitle = Settings::get('site_title', 'BlockPayne');
$requiresPin = !empty($tokenRow['requires_pin']);
$requiresTotp = !empty($tokenRow['requires_totp']);

ob_start();
?>
<header class="bp-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
      <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
      <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
    </a>
    <div class="bp-flex-gap">
      <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">
        <span>Sign In</span>
      </a>
      <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm">
        <span>Create Account</span>
      </a>
    </div>
  </div>
</header>

<main class="bp-container" style="max-width:440px;padding-top:48px;padding-bottom:60px;">
  <div class="bp-card">
    <?php if (!empty($success)): ?>
      <div style="display:inline-flex;align-items:center;justify-content:center;width:48px;height:48px;border-radius:12px;background:rgba(16,185,129,0.15);color:#34d399;margin-bottom:16px;">
        <?= Icons::svg('check-circle', 24) ?>
      </div>
      <h1 style="margin:0 0 8px;font-size:22px;">Password Reset Complete</h1>
      <div class="bp-card-compact bp-mb-4" style="border-color:rgba(16,185,129,0.45);background:rgba(16,185,129,0.1);color:#6ee7b7;font-size:13.5px;line-height:1.5;">
        <?= bp_e($success) ?>
      </div>
      <div style="margin-top:24px;">
        <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-primary bp-btn-block">
          <span>Sign In With New Password</span>
          <?= Icons::svg('arrow-right', 16) ?>
        </a>
      </div>
    <?php elseif (!$tokenRow): ?>
      <div style="display:inline-flex;align-items:center;justify-content:center;width:48px;height:48px;border-radius:12px;background:rgba(239,68,68,0.15);color:#f87171;margin-bottom:16px;">
        <?= Icons::svg('alert-triangle', 24) ?>
      </div>
      <h1 style="margin:0 0 8px;font-size:22px;">Invalid or Expired Link</h1>
      <p class="bp-muted" style="margin:0 0 20px;font-size:13.5px;line-height:1.5;">
        <?= !empty($error) ? bp_e($error) : 'This password reset link is invalid, has expired (after 30 minutes), or was already used.' ?>
      </p>
      <a href="<?= bp_e(bp_url('forgot-password')) ?>" class="bp-btn bp-btn-primary bp-btn-block">
        <span>Request New Reset Link</span>
        <?= Icons::svg('arrow-right', 16) ?>
      </a>
    <?php else: ?>
      <div style="display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:12px;background:rgba(16,185,129,0.12);color:#34d399;margin-bottom:16px;">
        <?= Icons::svg('key', 22) ?>
      </div>

      <h1 style="margin:0 0 6px;font-size:22px;">Create New Password</h1>
      <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;line-height:1.5;">
        Setting new password for <strong style="color:var(--bp-text);"><?= bp_e((string) $tokenRow['email']) ?></strong>. Choose a strong password with at least 8 characters.
      </p>

      <?php if (!empty($error)): ?>
        <div class="bp-card-compact bp-mb-4" style="border-color:rgba(239,68,68,0.45);background:rgba(239,68,68,0.1);color:#fca5a5;font-size:13.5px;line-height:1.5;">
          <?= bp_e($error) ?>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= bp_e(bp_url('reset-password')) ?>">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <input type="hidden" name="token" value="<?= bp_e($rawToken) ?>">

        <div class="bp-field">
          <label class="bp-label">New Password</label>
          <input type="password" name="password" class="bp-input" minlength="8" required placeholder="At least 8 characters" autofocus>
        </div>

        <div class="bp-field">
          <label class="bp-label">Confirm New Password</label>
          <input type="password" name="confirm_password" class="bp-input" minlength="8" required placeholder="Repeat new password">
        </div>

        <?php if ($requiresPin): ?>
          <div class="bp-field">
            <label class="bp-label">Master Security PIN</label>
            <input type="password" name="security_pin" class="bp-input" inputmode="numeric" maxlength="12" pattern="[0-9]{6,12}" required placeholder="••••••" style="letter-spacing:0.25em;font-family:monospace;font-size:16px;">
            <p class="bp-muted" style="font-size:12px;margin:5px 0 0;">Enter your 6-12 digit Security PIN to authorize this reset.</p>
          </div>
        <?php endif; ?>

        <?php if ($requiresTotp): ?>
          <div class="bp-field">
            <label class="bp-label">Google Authenticator Code</label>
            <input type="text" name="totp_code" class="bp-input" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required placeholder="000000" style="letter-spacing:0.25em;font-family:monospace;font-size:16px;">
            <p class="bp-muted" style="font-size:12px;margin:5px 0 0;">Enter the 6-digit code from your authenticator app.</p>
          </div>
        <?php endif; ?>

        <button type="submit" class="bp-btn bp-btn-primary bp-btn-block bp-mt-2">
          <span>Update Password</span>
          <?= Icons::svg('arrow-right', 16) ?>
        </button>
      </form>
    <?php endif; ?>

    <div style="text-align:center;margin-top:20px;font-size:13.5px;" class="bp-muted">
      Return to <a href="<?= bp_e(bp_url('login')) ?>" style="color:#34d399;font-weight:600;">Sign In</a>
    </div>
  </div>
</main>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Reset Password';
require __DIR__ . '/layout.php';
