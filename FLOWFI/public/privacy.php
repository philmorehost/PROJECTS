<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';
flowfi_require_installed();
flowfi_public_headers();
require_once __DIR__ . '/_public.php';

flowfi_public_business();
$hotspotName = flowfi_hotspot_name();
flowfi_public_page_start('Privacy Policy', 'How ' . $hotspotName . ' guest WiFi handles your email address, payment records, and device data.');
?>
<article class="prose">
    <span class="section-kicker">LEGAL</span>
    <h1>Privacy Policy</h1>
    <p class="prose-lead">This policy explains what <?= flowfi_h($hotspotName) ?> collects when you use the guest WiFi portal, why, and how long it is kept.</p>

    <h2>What we collect</h2>
    <ul>
        <li><strong>Email address</strong> — to send your receipt and to link your payment to your WiFi plan. It is the only detail you type in.</li>
        <li><strong>Order details</strong> — plan, amount, payment reference, payment status, and timestamps. We never see or store card numbers; Naira payments are handled by Payhub/Paystack, and crypto payments by BlockPayne.</li>
        <li><strong>Device details</strong> — when you connect to the venue's guest network, the router/RADIUS adapter reports your device's MAC address, IP address, connection times, and traffic counters so the venue can enforce the fair-use limit and activate your plan.</li>
        <li><strong>Webhook events</strong> — signed payment notifications from the providers, kept for audit and dispute resolution.</li>
    </ul>

    <h2>Why we use it</h2>
    <ul>
        <li>To verify your payment and activate your plan (this is part of the contract you enter when buying a plan).</li>
        <li>To send your receipt and service messages about your order.</li>
        <li>To operate, secure, and troubleshoot the guest network.</li>
    </ul>

    <h2>What we share</h2>
    <p>We share your email address and order amount with the payment provider you choose (Payhub or BlockPayne) so the payment can be verified. We do not sell your data.</p>

    <h2>How long we keep it</h2>
    <ul>
        <li>Payment webhook events: up to 180 days.</li>
        <li>Connection usage records: up to 30 days.</li>
        <li>Orders and subscriptions: kept while they are needed for the venue's records and accounting.</li>
    </ul>

    <h2>Your choices</h2>
    <p>You can ask the venue to correct or delete your email address and associated order data where the law allows. Use the <a href="/contact.php">contact page</a> and include your payment reference.</p>

    <h2>Cookies and local storage</h2>
    <p>The portal uses one essential session cookie (for security tokens) and no advertising or analytics cookies. The payment checkout scripts are loaded only while you are paying and are governed by the payment providers' own policies.</p>
    <p class="prose-meta">Last updated: <?= date('F Y') ?></p>
</article>
<?php flowfi_public_page_end(); ?>
