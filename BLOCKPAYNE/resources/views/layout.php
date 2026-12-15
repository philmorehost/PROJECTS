<?php
declare(strict_types=1);

use App\Support\DynamicBrand;
use App\Support\Security;
use App\Support\Settings;

/**
 * Shared HTML5 shell.
 * Expects $pageTitle (string) and $bodyContent (string).
 */
$siteTitle = bp_installed() ? Settings::get('site_title', 'BlockPayne') : 'BlockPayne';
$accent = bp_installed() ? DynamicBrand::accentColor() : '#10b981';
$fullTitle = isset($pageTitle) && $pageTitle !== '' ? ($pageTitle . ' · ' . $siteTitle) : $siteTitle;
$isDashboard = (($pageTitle ?? '') === 'Dashboard');
$themeColor = '#ffffff';

$bodyClasses = ['bp-theme-light'];
if (!empty($_GET['inline'])) {
    $bodyClasses[] = 'bp-inline-body';
}
if (!empty($bodyClass) && !in_array($bodyClass, $bodyClasses, true)) {
    $bodyClasses[] = $bodyClass;
}
$bodyClassAttr = ' class="' . bp_e(implode(' ', array_unique($bodyClasses))) . '"';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title><?= bp_e($fullTitle) ?></title>
  <meta name="theme-color" content="<?= bp_e($themeColor) ?>">
  <meta name="csrf-token" content="<?= bp_e(Security::csrfToken()) ?>">
  <meta name="bp-base" content="<?= bp_e(bp_base_path()) ?>">
  <link rel="icon" type="image/png" sizes="64x64" href="<?= bp_e(bp_url('assets/favicon-64.png')) ?>">
  <link rel="icon" type="image/png" sizes="32x32" href="<?= bp_e(bp_url('assets/favicon-32.png')) ?>">
  <link rel="icon" type="image/svg+xml" href="<?= bp_e(bp_url('favicon.svg')) ?>">
  <link rel="apple-touch-icon" href="<?= bp_e(bp_url('assets/logo-icon.png')) ?>">
  <link rel="manifest" href="<?= bp_e(bp_url('manifest.webmanifest')) ?>">
  <link rel="stylesheet" href="<?= bp_e(bp_asset('app.css')) ?>">
  <?php if (($pageTitle ?? '') === 'Pricing'): ?>
    <link rel="stylesheet" href="<?= bp_e(bp_asset('pricing.css')) ?>">
  <?php endif; ?>
  <style>:root { --bp-accent: <?= bp_e($accent) ?>; }</style>

  <?php
  // 100% SEO Meta Tags & AI Visibility Schema Script (AEO / GEO / Schema.org)
  $rawUri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
  $basePath = bp_base_path();
  $currentRoute = trim(substr($rawUri, strlen($basePath)), '/');
  if (isset($_GET['route'])) {
      $currentRoute = trim((string) $_GET['route'], '/');
  }
  echo \App\Services\AiVisibilityService::renderMetaTags($currentRoute, $fullTitle) . "\n";
  echo \App\Services\AiVisibilityService::renderJsonLdScript($currentRoute, $fullTitle) . "\n";
  ?>
</head>
<body<?= $bodyClassAttr ?>>
<?php if (empty($_GET['inline']) && !$isDashboard): ?>
<!-- Cinematic Thunder & Lightning Preloader -->
<div id="bp-preloader" class="bp-preloader" aria-hidden="true">
  <div class="bp-preloader-backdrop"></div>
  <canvas id="bp-lightning-canvas" class="bp-lightning-canvas"></canvas>
  <div class="bp-preloader-content">
    <div class="bp-preloader-logo-wrap">
      <div class="bp-preloader-glow-orb"></div>
      <div class="bp-preloader-shockwave bp-shockwave-1"></div>
      <div class="bp-preloader-shockwave bp-shockwave-2"></div>
      <picture>
        <source srcset="<?= bp_e(bp_url('assets/logo-icon.webp')) ?>" type="image/webp">
        <img src="<?= bp_e(bp_url('assets/logo-icon.png')) ?>" alt="<?= bp_e($siteTitle) ?>" class="bp-preloader-logo" id="bp-preloader-logo-img" width="70" height="82" fetchpriority="high" decoding="async">
      </picture>
    </div>
    <div class="bp-preloader-brand">
      <div class="bp-preloader-title"><?= bp_e($siteTitle) ?></div>
      <div class="bp-preloader-sub">Decentralized Payment Rails</div>
    </div>
    <div class="bp-preloader-track">
      <div class="bp-preloader-bar" id="bp-preloader-bar"></div>
    </div>
    <div class="bp-preloader-status" id="bp-preloader-status">Initializing payment rails...</div>
  </div>
</div>
<script src="<?= bp_e(bp_asset('preloader.js')) ?>" defer></script>
<?php endif; ?>
<?= $bodyContent ?? '' ?>
<script src="<?= bp_e(bp_asset('app.js')) ?>" defer></script>
</body>
</html>
