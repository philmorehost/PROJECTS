<?php
declare(strict_types=1);

use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Security;
use App\Support\Settings;

/**
 * Forgot Password View
 * Expects: $error (?string), $success (?string)
 */
$siteTitle = Settings::get('site_title', 'BlockPayne');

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
    <div style="display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:12px;background:rgba(16,185,129,0.12);color:#34d399;margin-bottom:16px;">
      <?= Icons::svg('lock', 22) ?>
    </div>

    <h1 style="margin:0 0 6px;font-size:22px;">
      Reset Your Password
    </h1>
    <p class="bp-muted" style="margin:0 0 20px;font-size:13.5px;line-height:1.5;">
      Enter your account email address. We will send you a secure, time-limited link to reset your password.
    </p>

    <?php if (!empty($error)): ?>
      <div class="bp-card-compact bp-mb-4" style="border-color:rgba(239,68,68,0.45);background:rgba(239,68,68,0.1);color:#fca5a5;font-size:13.5px;line-height:1.5;">
        <?= bp_e($error) ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($success)): ?>
      <div class="bp-card-compact bp-mb-4" style="border-color:rgba(16,185,129,0.45);background:rgba(16,185,129,0.1);color:#6ee7b7;font-size:13.5px;line-height:1.5;">
        <?= bp_e($success) ?>
      </div>
      <div style="margin-top:20px;text-align:center;">
        <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-primary bp-btn-block">
          <span>Return to Sign In</span>
          <?= Icons::svg('arrow-right', 16) ?>
        </a>
      </div>
    <?php else: ?>
      <form method="post" action="<?= bp_e(bp_url('forgot-password')) ?>">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">

        <div class="bp-field">
          <label class="bp-label">Registered Email Address</label>
          <input type="email" name="email" class="bp-input" placeholder="you@business.com" required autofocus>
        </div>

        <button type="submit" class="bp-btn bp-btn-primary bp-btn-block bp-mt-2">
          <span>Send Password Reset Link</span>
          <?= Icons::svg('arrow-right', 16) ?>
        </button>
      </form>
    <?php endif; ?>

    <div style="text-align:center;margin-top:20px;font-size:13.5px;" class="bp-muted">
      Remember your password? <a href="<?= bp_e(bp_url('login')) ?>" style="color:#34d399;font-weight:600;">Sign In</a>
    </div>
  </div>
</main>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Forgot Password';
require __DIR__ . '/layout.php';
