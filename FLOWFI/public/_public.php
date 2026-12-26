<?php
declare(strict_types=1);

/**
 * Shared chrome for the simple public pages (about, terms, privacy, contact, 404).
 */
function flowfi_public_business(): array
{
    static $business = null;
    if ($business === null) {
        try {
            $business = flowfi_portal_business_or_404(flowfi_db());
        } catch (Throwable $exception) {
            error_log('FlowFi portal business resolution failed: ' . $exception->getMessage());
            $business = ['id' => 0, 'name' => '', 'slug' => 'default'];
        }
    }
    return $business;
}

function flowfi_public_page_start(string $title, string $description, ?string $nonce = null): void
{
    $business = flowfi_public_business();
    $businessSlug = (string)($business['slug'] ?? 'default');
    $hotspotName = flowfi_hotspot_name();
    $base = rtrim((string)flowfi_env('APP_BASE_URL', ''), '/');
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $link = static fn(string $target): string => flowfi_portal_path($target, [], $businessSlug);
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <meta name="description" content="<?= flowfi_h($description) ?>">
    <title><?= flowfi_h($title) ?> — <?= flowfi_h($hotspotName) ?></title>
    <?php if ($base !== ''): ?><link rel="canonical" href="<?= flowfi_h($base . $link($path)) ?>"><?php endif; ?>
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
        <a class="brand" href="<?= flowfi_h($link('/')) ?>" aria-label="<?= flowfi_h($hotspotName) ?> home">
            <img src="/assets/images/flowfi-mark.svg" width="38" height="38" alt="">
            <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
        </a>
        <div class="nav-links">
            <a href="<?= flowfi_h($link('/')) ?>#how-it-works">How it works</a>
            <a href="<?= flowfi_h($link('/')) ?>#plans">Plans</a>
            <a href="<?= flowfi_h($link('/about.php')) ?>">About</a>
        </div>
        <a class="nav-cta" href="<?= flowfi_h($link('/')) ?>#plans">Get connected <span aria-hidden="true">↗</span></a>
    </nav>
</header>
<main class="prose-page page-shell">
    <?php
}

function flowfi_public_page_end(): void
{
    $business = flowfi_public_business();
    $businessSlug = (string)($business['slug'] ?? 'default');
    $link = static fn(string $target): string => flowfi_portal_path($target, [], $businessSlug);
    $hotspotName = flowfi_hotspot_name();
    ?>
</main>
<footer class="site-footer">
    <div class="page-shell footer-inner">
        <a class="brand footer-brand" href="<?= flowfi_h($link('/')) ?>" aria-label="<?= flowfi_h($hotspotName) ?> home"><img src="/assets/images/flowfi-mark.svg" width="34" height="34" alt=""><span class="brand-name"><?= flowfi_h($hotspotName) ?></span></a>
        <nav class="footer-links" aria-label="Legal and information">
            <a href="<?= flowfi_h($link('/about.php')) ?>">About</a>
            <a href="<?= flowfi_h($link('/terms.php')) ?>">Terms</a>
            <a href="<?= flowfi_h($link('/privacy.php')) ?>">Privacy</a>
            <a href="<?= flowfi_h($link('/contact.php')) ?>">Contact</a>
        </nav>
        <span>© <?= date('Y') ?> <?= flowfi_h($hotspotName) ?></span>
    </div>
</footer>
</body>
</html>
    <?php
}
