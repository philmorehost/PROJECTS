<?php
declare(strict_types=1);

/**
 * Shared chrome for the simple public pages (about, terms, privacy, contact, 404).
 */
function flowfi_public_page_start(string $title, string $description, ?string $nonce = null): void
{
    $hotspotName = flowfi_hotspot_name();
    $base = rtrim((string)flowfi_env('APP_BASE_URL', ''), '/');
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <meta name="description" content="<?= flowfi_h($description) ?>">
    <title><?= flowfi_h($title) ?> — <?= flowfi_h($hotspotName) ?></title>
    <?php if ($base !== ''): ?><link rel="canonical" href="<?= flowfi_h($base . $path) ?>"><?php endif; ?>
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= flowfi_h($hotspotName) ?>">
    <meta property="og:title" content="<?= flowfi_h($title) ?> — <?= flowfi_h($hotspotName) ?>">
    <meta property="og:description" content="<?= flowfi_h($description) ?>">
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body>
<header class="site-header">
    <nav class="nav-shell" aria-label="Main navigation">
        <a class="brand" href="/" aria-label="<?= flowfi_h($hotspotName) ?> home">
            <img src="/assets/images/flowfi-mark.svg" width="38" height="38" alt="">
            <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
        </a>
        <div class="nav-links">
            <a href="/#how-it-works">How it works</a>
            <a href="/#plans">Plans</a>
            <a href="/about.php">About</a>
        </div>
        <a class="nav-cta" href="/#plans">Get connected <span aria-hidden="true">↗</span></a>
    </nav>
</header>
<main class="prose-page page-shell">
    <?php
}

function flowfi_public_page_end(): void
{
    $hotspotName = flowfi_hotspot_name();
    ?>
</main>
<footer class="site-footer">
    <div class="page-shell footer-inner">
        <a class="brand footer-brand" href="/" aria-label="<?= flowfi_h($hotspotName) ?> home"><img src="/assets/images/flowfi-mark.svg" width="34" height="34" alt=""><span class="brand-name"><?= flowfi_h($hotspotName) ?></span></a>
        <nav class="footer-links" aria-label="Legal and information">
            <a href="/about.php">About</a>
            <a href="/terms.php">Terms</a>
            <a href="/privacy.php">Privacy</a>
            <a href="/contact.php">Contact</a>
        </nav>
        <span>© <?= date('Y') ?> <?= flowfi_h($hotspotName) ?></span>
    </div>
</footer>
</body>
</html>
    <?php
}
