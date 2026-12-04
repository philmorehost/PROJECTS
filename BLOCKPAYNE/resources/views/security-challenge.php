<?php
declare(strict_types=1);

use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Security;
use App\Support\Settings;

$isLoginChallenge = $route === 'login/verify';
$actionUrl = bp_url($isLoginChallenge ? 'login/verify' : 'security/unlock');
$account = $isLoginChallenge ? $pendingUser : $user;
ob_start();
?>
<header class="bp-topbar"><div class="bp-container bp-topbar-inner">
  <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row bp-brand-has-logo" aria-label="<?= bp_e(Settings::get('site_title')) ?>"><?= DynamicBrand::renderLogoBadge(Settings::get('site_title')) ?><span class="<?= DynamicBrand::titleClass() ?>"><?= bp_e(Settings::get('site_title')) ?></span></a>
  <a href="<?= bp_e(bp_url($isLoginChallenge ? 'login' : 'dashboard')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">&larr; Back</a>
</div></header>
<main class="bp-container" style="max-width:450px;padding-top:45px;padding-bottom:64px;">
  <div class="bp-card">
    <span class="bp-badge bp-badge-info">PIN + <?= $securityMethod === 'email' ? 'Email OTP' : 'Authenticator' ?></span>
    <h1 style="font-size:22px;margin:12px 0 5px;"><?= $isLoginChallenge ? 'Verify your sign-in' : 'Unlock secure actions' ?></h1>
    <p class="bp-muted" style="font-size:13px;margin:0 0 18px;">
      Enter your security PIN and a fresh <?= $securityMethod === 'email' ? 'code sent to ' . bp_e($account['email']) : 'six-digit Google Authenticator code' ?>.
      Verification protects account changes for the next five minutes.
    </p>
    <?php if (!empty($error)): ?><div class="bp-card-compact bp-mb-4" role="alert" style="border-color:#ef4444;color:#fca5a5;"><?= bp_e($error) ?></div><?php endif; ?>
    <?php if (!empty($message)): ?><div class="bp-card-compact bp-mb-4" role="status" style="border-color:#10b981;color:#6ee7b7;"><?= bp_e($message) ?></div><?php endif; ?>
    <form method="post" action="<?= bp_e($actionUrl) ?>" autocomplete="off">
      <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
      <?php if (!$isLoginChallenge): ?><input type="hidden" name="next" value="<?= bp_e($next) ?>"><?php endif; ?>
      <div class="bp-field"><label class="bp-label">Security PIN</label><input type="password" name="security_pin" class="bp-input" inputmode="numeric" pattern="[0-9]{6,12}" autocomplete="off" required autofocus></div>
      <div class="bp-field"><label class="bp-label">Six-digit <?= $securityMethod === 'email' ? 'email' : 'authenticator' ?> code</label><input type="text" name="security_code" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></div>
      <button type="submit" class="bp-btn bp-btn-primary bp-btn-block"><span>Verify &amp; Continue</span><?= Icons::svg('arrow-right', 16) ?></button>
    </form>
    <?php if ($securityMethod === 'email'): ?>
      <form method="post" action="<?= bp_e($actionUrl) ?>" style="margin-top:12px;text-align:center;">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <input type="hidden" name="security_action" value="send_code">
        <?php if (!$isLoginChallenge): ?><input type="hidden" name="next" value="<?= bp_e($next) ?>"><?php endif; ?>
        <button type="submit" class="bp-btn bp-btn-ghost bp-btn-sm">Send another code</button>
      </form>
    <?php endif; ?>
  </div>
</main>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = $isLoginChallenge ? 'Verify Sign-in' : 'Unlock Actions';
require __DIR__ . '/layout.php';
