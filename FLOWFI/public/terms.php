<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';
flowfi_require_installed();
flowfi_public_headers();
require_once __DIR__ . '/_public.php';

flowfi_public_business();
$hotspotName = flowfi_hotspot_name();
flowfi_public_page_start('Terms of Service', 'Terms of Service for ' . $hotspotName . ' guest WiFi.');
?>
<article class="prose">
    <span class="section-kicker">LEGAL</span>
    <h1>Terms of Service</h1>
    <p class="prose-lead">These terms cover the <?= flowfi_h($hotspotName) ?> guest WiFi service. The venue may update them; the latest version is always on this page.</p>

    <h2>1. The service</h2>
    <p><?= flowfi_h($hotspotName) ?> provides paid and limited free guest WiFi access at the venue. Plans, prices, durations, and data allowances are shown on the portal before payment.</p>

    <h2>2. Plans and payment</h2>
    <p>Prices are in Nigerian Naira (NGN) and must be paid in full before a plan is activated. Naira payments are processed by Payhub (settled via Paystack); cryptocurrency payments are processed by BlockPayne. A plan starts only after the payment is verified with the payment provider. Plan duration begins at the moment of verification.</p>

    <h2>3. Fair use</h2>
    <p>Guest WiFi is for lawful, personal use. The venue may limit bandwidth, block devices that abuse the network, or interrupt access for maintenance or security reasons. A device without an active plan may use up to 1 GB per rolling hour before it is asked to subscribe.</p>

    <h2>4. Refunds</h2>
    <p>If a payment was taken but a plan was not activated, contact the venue team with your payment reference. Refunds are reviewed case by case; approved refunds are returned through the original payment method where the provider supports it.</p>

    <h2>5. Acceptable use</h2>
    <p>You must not use the network to break any law, send spam, attack other systems, or access content that is illegal in Nigeria. The venue may suspend access for violations.</p>

    <h2>6. Liability</h2>
    <p>The service is provided "as is". The venue aims for reliable connectivity but does not guarantee uninterrupted access. The venue is not responsible for the content of websites you visit.</p>

    <h2>7. Contact</h2>
    <p>Questions about these terms: see the <a href="/contact.php">contact page</a>.</p>
    <p class="prose-meta">Last updated: <?= date('F Y') ?></p>
</article>
<?php flowfi_public_page_end(); ?>
