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
$contactAddress = trim((string)flowfi_env('FLOWFI_CONTACT_ADDRESS', ''));

flowfi_public_page_start('Contact', 'Contact the ' . $hotspotName . ' guest WiFi team for help with plans, payments, or connectivity.');
?>
<article class="prose">
    <span class="section-kicker">CONTACT</span>
    <h1>Talk to the venue team</h1>
    <p class="prose-lead">The venue that runs this guest network manages plans and access. Have your payment reference ready if your question is about a purchase.</p>

    <div class="contact-card">
        <?php if ($contactEmail !== ''): ?><p><strong>Email:</strong> <a href="mailto:<?= flowfi_h($contactEmail) ?>"><?= flowfi_h($contactEmail) ?></a></p><?php endif; ?>
        <?php if ($contactPhone !== ''): ?><p><strong>Phone:</strong> <?= flowfi_h($contactPhone) ?></p><?php endif; ?>
        <?php if ($contactAddress !== ''): ?><p><strong>Address:</strong> <?= flowfi_h($contactAddress) ?></p><?php endif; ?>
        <?php if ($contactEmail === '' && $contactPhone === ''): ?><p>Contact details for this venue have not been published yet. Please ask at the reception desk.</p><?php endif; ?>
    </div>

    <h2>Checking a payment</h2>
    <p>If you have a payment reference (it starts with <code>FF-</code>), you can check its status at <code>/payment.php?ref=YOUR-REFERENCE</code>.</p>
</article>
<?php flowfi_public_page_end(); ?>
