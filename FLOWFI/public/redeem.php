<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';

$installation = flowfi_installation_state();
if ($installation['state'] !== 'installed') {
    header('Location: /install/');
    exit;
}
flowfi_start_session();

$businessSlug = 'default';
$portalParams = [];
$portalMac = is_string($_GET['mac'] ?? null) ? strtoupper(str_replace('-', ':', trim((string)$_GET['mac']))) : '';
if (preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $portalMac)) {
    $portalParams['mac'] = $portalMac;
}
try {
    $business = flowfi_portal_business_or_404(flowfi_db());
    $businessSlug = (string)$business['slug'];
} catch (Throwable $exception) {
    error_log('FlowFi redeem page business resolution failed: ' . $exception->getMessage());
}
$portalHome = flowfi_portal_path('/', $portalParams, $businessSlug);
$aboutHref = flowfi_portal_path('/about.php', $portalParams, $businessSlug);
$termsHref = flowfi_portal_path('/terms.php', $portalParams, $businessSlug);
$privacyHref = flowfi_portal_path('/privacy.php', $portalParams, $businessSlug);
$contactHref = flowfi_portal_path('/contact.php', $portalParams, $businessSlug);
$plansHref = $portalHome . '#plans';

$csrfToken = (string)($_SESSION['flowfi_csrf'] ?? '');
if ($csrfToken === '') {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['flowfi_csrf'] = $csrfToken;
}
$nonce = flowfi_public_headers();
$hotspotName = flowfi_hotspot_name();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <meta name="robots" content="noindex, nofollow">
    <meta name="description" content="Redeem a <?= flowfi_h($hotspotName) ?> WiFi voucher code.">
    <title>Redeem a voucher — <?= flowfi_h($hotspotName) ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
</head>
<body>
<header class="site-header">
    <nav class="nav-shell" aria-label="Main navigation">
        <a class="brand" href="<?= flowfi_h($portalHome) ?>" aria-label="<?= flowfi_h($hotspotName) ?> home">
            <img src="/assets/images/flowfi-mark.svg" width="38" height="38" alt="">
            <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
        </a>
        <div class="nav-links">
            <a href="<?= flowfi_h($plansHref) ?>">Plans</a>
        </div>
        <a class="nav-cta" href="<?= flowfi_h($plansHref) ?>">Get connected <span aria-hidden="true">↗</span></a>
    </nav>
</header>
<main class="status-page page-shell">
    <section class="status-card" aria-labelledby="redeem-title">
        <span class="section-kicker">VOUCHER</span>
        <h1 id="redeem-title">Redeem your voucher.</h1>
        <p>Enter the code from your voucher card and the email address for your receipt. Your WiFi plan starts as soon as the code is accepted.</p>

        <form id="redeem-form" class="redeem-form" novalidate>
            <label class="email-label" for="redeem-code">Voucher code</label>
            <input id="redeem-code" name="code" class="email-input mono" type="text" inputmode="text" autocomplete="off"
                   autocapitalize="characters" spellcheck="false" maxlength="24" placeholder="XXXX-XXXX-XXXX" required>
            <label class="email-label" for="redeem-email">Email for your receipt</label>
            <input id="redeem-email" name="email" class="email-input" type="email" autocomplete="email"
                   placeholder="you@example.com" required>
            <p class="dialog-error" id="redeem-error" role="alert" hidden></p>
            <p class="dialog-status" id="redeem-status" role="status" hidden></p>
            <button class="button button-dark redeem-submit" id="redeem-submit" type="submit">Redeem voucher <span aria-hidden="true">→</span></button>
        </form>

        <p class="status-hint">No voucher? <a href="<?= flowfi_h($plansHref) ?>">Choose a plan and pay</a> instead.</p>
    </section>
</main>
<footer class="site-footer">
    <div class="page-shell footer-inner">
        <a class="brand footer-brand" href="<?= flowfi_h($portalHome) ?>" aria-label="<?= flowfi_h($hotspotName) ?> home"><img src="/assets/images/flowfi-mark.svg" width="34" height="34" alt=""><span class="brand-name"><?= flowfi_h($hotspotName) ?></span></a>
        <nav class="footer-links" aria-label="Legal and information">
            <a href="<?= flowfi_h($aboutHref) ?>">About</a>
            <a href="<?= flowfi_h($termsHref) ?>">Terms</a>
            <a href="<?= flowfi_h($privacyHref) ?>">Privacy</a>
            <a href="<?= flowfi_h($contactHref) ?>">Contact</a>
        </nav>
        <span>© <?= date('Y') ?> <?= flowfi_h($hotspotName) ?></span>
    </div>
</footer>
<script nonce="<?= flowfi_h($nonce) ?>">
    window.FLOWFI = {
        csrfToken: <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        businessSlug: <?= json_encode($businessSlug === 'default' ? '' : $businessSlug, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        mode: 'redeem'
    };
</script>
<script src="/assets/js/redeem.js" defer></script>
</body>
</html>
