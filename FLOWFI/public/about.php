<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';
flowfi_require_installed();
flowfi_public_headers();
require_once __DIR__ . '/_public.php';

flowfi_public_business();
$hotspotName = flowfi_hotspot_name();
$contactEmail = trim((string)flowfi_env('FLOWFI_CONTACT_EMAIL', ''));
$contactPhone = trim((string)flowfi_env('FLOWFI_CONTACT_PHONE', ''));

flowfi_public_page_start(
    'About',
    'About ' . $hotspotName . ' guest WiFi — how the portal works and how to get help.'
);
?>
<article class="prose">
    <span class="section-kicker">ABOUT</span>
    <h1>About <?= flowfi_h($hotspotName) ?> guest WiFi</h1>
    <p class="prose-lead"><?= flowfi_h($hotspotName) ?> is the guest WiFi service for this venue. Guests choose a plan, pay securely, and get online — no account or app required.</p>

    <h2>How it works</h2>
    <ol>
        <li>Connect to the venue's guest WiFi network.</li>
        <li>Choose a plan on this page and enter your email for the receipt.</li>
        <li>Pay in Naira (card, bank transfer, USSD) or with cryptocurrency.</li>
        <li>Once the payment is verified, your device is activated automatically.</li>
    </ol>

    <h2>Payments</h2>
    <p>Naira payments are processed by Payhub and settled through Paystack, a CBN-licensed payment service provider. Cryptocurrency payments are processed by BlockPayne and go directly to the venue's wallet. Payment status on this site is always confirmed with the provider before a plan is activated — a browser redirect or message is never treated as proof of payment.</p>

    <h2>Help</h2>
    <p>If something does not work, keep the order reference shown after checkout and contact the venue team<?php if ($contactEmail !== '' || $contactPhone !== ''): ?>: <?php if ($contactEmail !== ''): ?><a href="mailto:<?= flowfi_h($contactEmail) ?>"><?= flowfi_h($contactEmail) ?></a><?php endif; ?><?php if ($contactPhone !== ''): ?><?= $contactEmail !== '' ? ' · ' : '' ?><?= flowfi_h($contactPhone) ?><?php endif; ?><?php endif; ?>.</p>
</article>
<?php flowfi_public_page_end(); ?>
