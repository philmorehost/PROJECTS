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

$hotspotName = flowfi_hotspot_name();
$businessSlug = 'default';

$csrfToken = (string)($_SESSION['flowfi_csrf'] ?? '');
if ($csrfToken === '') {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['flowfi_csrf'] = $csrfToken;
}
$nonce = flowfi_public_headers();
$packages = [];
$databaseReady = true;
$licenseError = null;
try {
    $portalDb = flowfi_db();
    $business = flowfi_portal_business_or_404($portalDb);
    $businessSlug = (string)$business['slug'];
    $hotspotName = flowfi_hotspot_name((int)$business['id']);
    $packageStatement = $portalDb->prepare(
        'SELECT id, name, description, price_kobo, duration_minutes, data_limit_mb, speed_down_kbps, speed_up_kbps
         FROM packages WHERE is_active = 1 AND business_id = ? ORDER BY sort_order, id'
    );
    $packageStatement->execute([(int)$business['id']]);
    $packages = $packageStatement->fetchAll();
} catch (FlowFiLicenseException $exception) {
    error_log('FlowFi license check failed: ' . $exception->getMessage());
    $databaseReady = false;
    $licenseError = $exception->getMessage();
    http_response_code($exception->httpStatus);
} catch (Throwable $exception) {
    error_log('FlowFi package listing failed: ' . $exception->getMessage());
    $databaseReady = false;
    http_response_code(503);
}

$canonicalBase = rtrim((string)flowfi_env('APP_BASE_URL', ''), '/');
if ($canonicalBase === '') {
    $canonicalBase = flowfi_request_is_https() ? 'https' : 'http';
    $canonicalBase .= '://' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
}
$canonicalUrl = flowfi_portal_path($canonicalBase . '/', [], $businessSlug);
$description = $hotspotName . ' guest WiFi — pick a plan, pay securely in Naira or crypto, and get online.';

$offerList = [];
foreach ($packages as $package) {
    $offerList[] = [
        '@type' => 'Offer',
        'name' => (string)$package['name'],
        'description' => (string)$package['description'],
        'price' => number_format(((int)$package['price_kobo']) / 100, 2, '.', ''),
        'priceCurrency' => 'NGN',
        'availability' => 'https://schema.org/InStock',
        'url' => $canonicalUrl . '#plans',
    ];
}
$structuredData = [
    '@context' => 'https://schema.org',
    '@graph' => [
        [
            '@type' => 'Organization',
            'name' => $hotspotName,
            'url' => $canonicalUrl,
            'logo' => $canonicalBase . '/assets/images/flowfi-mark.svg',
        ],
        [
            '@type' => 'Service',
            'name' => $hotspotName . ' guest WiFi',
            'serviceType' => 'WiFi internet access',
            'provider' => ['@type' => 'Organization', 'name' => $hotspotName],
            'areaServed' => 'Venue',
            'offers' => $offerList,
        ],
    ],
];
$structuredJson = json_encode($structuredData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <meta name="description" content="<?= flowfi_h($description) ?>">
    <title><?= flowfi_h($hotspotName) ?> — Good WiFi. No friction.</title>
    <link rel="canonical" href="<?= flowfi_h($canonicalUrl) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= flowfi_h($hotspotName) ?>">
    <meta property="og:title" content="<?= flowfi_h($hotspotName) ?> — Good WiFi. No friction.">
    <meta property="og:description" content="<?= flowfi_h($description) ?>">
    <meta property="og:url" content="<?= flowfi_h($canonicalUrl) ?>">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?= flowfi_h($hotspotName) ?> — Good WiFi. No friction.">
    <meta name="twitter:description" content="<?= flowfi_h($description) ?>">
    <link rel="preconnect" href="https://merchant.payhub.com.ng" crossorigin>
    <link rel="preconnect" href="https://blockpayne.payhub.com.ng" crossorigin>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <?php if ($structuredJson !== false): ?><script type="application/ld+json"><?= $structuredJson ?></script><?php endif; ?>
</head>
<body>
    <header class="site-header">
        <nav class="nav-shell" aria-label="Main navigation">
            <a class="brand" href="<?= flowfi_h($portalHome) ?>" aria-label="<?= flowfi_h($hotspotName) ?> home">
                <img src="/assets/images/flowfi-mark.svg" width="38" height="38" alt="">
                <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
            </a>
            <div class="nav-links">
                <a href="#how-it-works">How it works</a>
                <a href="#plans">Plans</a>
                <a href="#venues">For venues</a>
            </div>
            <a class="nav-cta" href="#plans">Get connected <span aria-hidden="true">↗</span></a>
        </nav>
    </header>

    <main>
        <section class="hero page-shell">
            <div class="hero-copy">
                <div class="eyebrow"><span class="live-dot"></span> A better kind of guest WiFi</div>
                <h1>Good WiFi.<br><span>No friction.</span></h1>
                <p class="hero-description">A smoother online welcome for your guests, and a little more breathing room for your team.</p>
                <div class="hero-actions">
                    <a class="button button-dark" href="#plans">Find your WiFi plan <span aria-hidden="true">→</span></a>
                    <a class="text-link" href="#how-it-works">See how it works <span aria-hidden="true">↓</span></a>
                </div>
                <div class="hero-proof">
                    <div class="avatar-stack" aria-hidden="true">
                        <span>M</span><span>A</span><span>J</span><span>+</span>
                    </div>
                    <p><strong>Made for real places</strong><br>From the lobby to the last table.</p>
                </div>
            </div>

            <div class="hero-art" role="img" aria-label="Illustration of the <?= flowfi_h($hotspotName) ?> guest WiFi experience">
                <div class="art-wash"></div>
                <img src="/assets/images/hotspot-orbit.svg" alt="" class="hotspot-art">
                <div class="floating-note note-top"><span class="note-icon note-icon-green">↗</span><span><strong>You're online</strong><small>Connection secured</small></span></div>
                <div class="floating-note note-bottom"><span class="signal-icon" aria-hidden="true"><i></i><i></i><i></i></span><span><strong><?= flowfi_h($hotspotName) ?> Guest</strong><small>Fast, friendly, connected</small></span><span class="signal-check">✓</span></div>
                <span class="art-sparkle sparkle-one" aria-hidden="true">✳</span>
                <span class="art-sparkle sparkle-two" aria-hidden="true">✳</span>
            </div>
        </section>

        <section class="trust-strip page-shell" aria-label="<?= flowfi_h($hotspotName) ?> WiFi benefits">
            <p>A warm welcome, built into <?= flowfi_h($hotspotName) ?> WiFi.</p>
            <div><span class="checkmark">✓</span> Simple for guests</div>
            <div><span class="checkmark">✓</span> Easy for your team</div>
            <div><span class="checkmark">✓</span> Ready for every device</div>
        </section>

        <section class="how-section" id="how-it-works">
            <div class="page-shell how-grid">
                <div class="section-intro">
                    <span class="section-kicker">IT JUST FLOWS</span>
                    <h2>Less logging in.<br><span>More settling in.</span></h2>
                    <p>Getting online shouldn't be the hardest part of someone's visit. <?= flowfi_h($hotspotName) ?> keeps the welcome simple, from the first tap to the last scroll.</p>
                    <a class="text-link" href="#plans">Choose a plan <span aria-hidden="true">→</span></a>
                </div>
                <div class="steps-list">
                    <article class="step-card">
                        <span class="step-number">01</span>
                        <div class="step-icon step-icon-lilac" aria-hidden="true">⌁</div>
                        <div><h3>Pick your place</h3><p>Connect to the venue's guest network and <?= flowfi_h($hotspotName) ?> takes it from there.</p></div>
                        <span class="step-arrow" aria-hidden="true">↗</span>
                    </article>
                    <article class="step-card">
                        <span class="step-number">02</span>
                        <div class="step-icon step-icon-mint" aria-hidden="true">◈</div>
                        <div><h3>Choose your pace</h3><p>Find a WiFi plan that fits your visit, with clear pricing up front.</p></div>
                        <span class="step-arrow" aria-hidden="true">↗</span>
                    </article>
                    <article class="step-card">
                        <span class="step-number">03</span>
                        <div class="step-icon step-icon-peach" aria-hidden="true">✳</div>
                        <div><h3>You're good to go</h3><p>Pay securely, get verified, and get back to what brought you here.</p></div>
                        <span class="step-arrow" aria-hidden="true">↗</span>
                    </article>
                </div>
            </div>
        </section>

        <section class="plans-section" id="plans">
            <div class="page-shell">
                <div class="plans-heading">
                    <div><span class="section-kicker">YOUR TIME, YOUR TERMS</span><h2>Pick a plan.<br><span>Get on with it.</span></h2></div>
                    <p>Transparent pricing, no surprises.<br>Choose the connection that works for you.</p>
                </div>
                <?php if (!$databaseReady): ?>
                    <div class="notice-card" role="status">
                        <span class="notice-icon" aria-hidden="true">!</span>
                        <div><strong><?= $licenseError !== null ? 'License verification needs attention.' : 'Plans will be right here.' ?></strong><p><?= $licenseError !== null ? flowfi_h($licenseError) : flowfi_h($hotspotName) . ' needs a database connection before it can show current plans. Follow the setup steps in the project README.' ?></p></div>
                    </div>
                <?php elseif (!$packages): ?>
                    <div class="notice-card" role="status">
                        <span class="notice-icon" aria-hidden="true">i</span>
                        <div><strong>No plans are available just yet.</strong><p>Please check back with the venue team.</p></div>
                    </div>
                <?php else: ?>
                    <div class="plans-grid">
                        <?php foreach ($packages as $index => $package): ?>
                            <?php $featured = count($packages) > 1 && $index === 1; ?>
                            <article class="plan-card<?= $featured ? ' plan-card-featured' : '' ?>">
                                <?php if ($featured): ?><span class="popular-label">A guest favourite</span><?php endif; ?>
                                <div class="plan-topline"><span class="plan-dot"></span><?= flowfi_h((string)$package['name']) ?></div>
                                <p class="plan-description"><?= flowfi_h((string)$package['description']) ?></p>
                                <p class="plan-price"><?= flowfi_h(flowfi_format_kobo((int)$package['price_kobo'])) ?><span class="price-note"> / plan</span></p>
                                <div class="plan-includes">
                                    <span><span aria-hidden="true">✓</span> <?= flowfi_h(flowfi_duration_label((int)$package['duration_minutes'])) ?> online</span>
                                    <span><span aria-hidden="true">✓</span> <?= $package['data_limit_mb'] === null ? 'Unlimited data' : flowfi_h(number_format(((float)$package['data_limit_mb']) / 1024, 0) . ' GB data') ?></span>
                                    <span><span aria-hidden="true">✓</span> Download <?= flowfi_h(flowfi_speed_limit_label($package['speed_down_kbps'] === null ? null : (int)$package['speed_down_kbps'])) ?></span>
                                    <span><span aria-hidden="true">✓</span> Upload <?= flowfi_h(flowfi_speed_limit_label($package['speed_up_kbps'] === null ? null : (int)$package['speed_up_kbps'])) ?></span>
                                    <span><span aria-hidden="true">✓</span> Secure checkout</span>
                                </div>
                                <button class="button plan-button<?= $featured ? ' button-dark' : ' button-light' ?>"
                                        type="button" data-plan-id="<?= (int)$package['id'] ?>"
                                        data-plan-name="<?= flowfi_h((string)$package['name']) ?>"
                                        data-plan-price="<?= flowfi_h(number_format((int)$package['price_kobo'] / 100)) ?>">
                                    Choose this plan <span aria-hidden="true">→</span>
                                </button>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php
                $portalMac = is_string($_GET['mac'] ?? null) ? strtoupper(str_replace('-', ':', trim((string)$_GET['mac']))) : '';
                $redeemParams = preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $portalMac) ? ['mac' => $portalMac] : [];
                $redeemHref = flowfi_portal_path('/redeem.php', $redeemParams, $businessSlug);
                $portalHome = flowfi_portal_path('/', [], $businessSlug);
                $aboutHref = flowfi_portal_path('/about.php', [], $businessSlug);
                $termsHref = flowfi_portal_path('/terms.php', [], $businessSlug);
                $privacyHref = flowfi_portal_path('/privacy.php', [], $businessSlug);
                $contactHref = flowfi_portal_path('/contact.php', [], $businessSlug);
                ?>
                <p class="payment-note"><span class="lock-icon" aria-hidden="true">▣</span> Secure payments powered by Payhub. NGN and cryptocurrency options available. Have a voucher? <a class="text-link" href="<?= flowfi_h($redeemHref) ?>">Redeem it here <span aria-hidden="true">→</span></a></p>
            </div>
        </section>

        <section class="venue-section" id="venues">
            <div class="page-shell venue-card">
                <div class="venue-copy">
                    <span class="section-kicker">FOR THE PEOPLE WHO HOST</span>
                    <h2>Your venue.<br><span>A better connection.</span></h2>
                    <p><?= flowfi_h($hotspotName) ?> is built for the places where people come to stay, work, meet, and unwind. A thoughtful WiFi experience should feel like part of the hospitality.</p>
                    <a class="button button-dark" href="#plans">See the guest experience <span aria-hidden="true">→</span></a>
                </div>
                <div class="venue-stats" aria-label="Designed to make WiFi simpler">
                    <div class="stat-block"><span class="stat-number">One</span><span class="stat-caption">simple guest experience</span></div>
                    <div class="stat-divider"></div>
                    <div class="stat-block"><span class="stat-number">Every</span><span class="stat-caption">device, ready to connect</span></div>
                    <div class="stat-divider"></div>
                    <div class="stat-block"><span class="stat-number">Zero</span><span class="stat-caption">guesswork at checkout</span></div>
                </div>
                <span class="venue-orb venue-orb-one" aria-hidden="true"></span>
                <span class="venue-orb venue-orb-two" aria-hidden="true"></span>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="page-shell footer-inner">
            <a class="brand footer-brand" href="<?= flowfi_h($portalHome) ?>" aria-label="<?= flowfi_h($hotspotName) ?> home"><img src="/assets/images/flowfi-mark.svg" width="34" height="34" alt=""><span class="brand-name"><?= flowfi_h($hotspotName) ?></span></a>
            <p>A better connection, wherever you're staying.</p>
            <nav class="footer-links" aria-label="Legal and information">
                <a href="<?= flowfi_h($aboutHref) ?>">About</a>
                <a href="<?= flowfi_h($termsHref) ?>">Terms</a>
                <a href="<?= flowfi_h($privacyHref) ?>">Privacy</a>
                <a href="<?= flowfi_h($contactHref) ?>">Contact</a>
            </nav>
            <span>© <?= date('Y') ?> <?= flowfi_h($hotspotName) ?></span>
        </div>
    </footer>

    <dialog class="checkout-dialog" id="checkout-dialog" aria-labelledby="dialog-title">
        <form method="dialog" class="dialog-close-form"><button class="dialog-close" aria-label="Close checkout">&times;</button></form>
        <div class="dialog-content">
            <span class="section-kicker">ALMOST THERE</span>
            <h2 id="dialog-title">Let's get you<br><span>connected.</span></h2>
            <p class="dialog-plan" id="dialog-plan"></p>
            <label class="email-label" for="buyer-email">Where can we send your receipt?</label>
            <input id="buyer-email" class="email-input" type="email" autocomplete="email" placeholder="you@example.com" required>
            <p class="crypto-note" id="crypto-note" hidden>Some coins or networks may require manual payment review before access is activated.</p>
            <p class="dialog-error" id="dialog-error" role="alert" hidden></p>
            <p class="dialog-status" id="dialog-status" role="status" hidden></p>
            <button class="button button-light retry-action" id="retry-action" type="button" hidden></button>
            <div class="payment-options" id="payment-options">
                <button class="button button-dark payment-option" type="button" data-gateway="payhub_ngn">Pay in Naira <span aria-hidden="true">→</span></button>
                <button class="button button-light payment-option" type="button" data-gateway="blockpayne_crypto">Pay with crypto <span aria-hidden="true">↗</span></button>
            </div>
            <p class="dialog-footnote"><span class="lock-icon" aria-hidden="true">▣</span> Your payment is processed securely by Payhub.</p>
        </div>
    </dialog>

    <script nonce="<?= flowfi_h($nonce) ?>">
        window.FLOWFI = {
            csrfToken: <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            businessSlug: <?= json_encode($businessSlug === 'default' ? '' : $businessSlug, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
        };
    </script>
    <script src="/assets/js/main.js" defer></script>
</body>
</html>
