<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';
require_once dirname(__DIR__) . '/src/Install/Installer.php';
require_once dirname(__DIR__) . '/src/Payments/PayhubClient.php';

$installation = flowfi_installation_state();
if ($installation['state'] !== 'installed') {
    header('Location: /install/');
    exit;
}
flowfi_start_session();

$hotspotName = flowfi_hotspot_name();
$businessSlug = 'default';
$business = null;
try {
    $business = flowfi_portal_business_or_404(flowfi_db());
    $businessSlug = (string)$business['slug'];
    $hotspotName = flowfi_hotspot_name((int)$business['id']);
} catch (FlowFiLicenseException $exception) {
    error_log('FlowFi payment page license check failed: ' . $exception->getMessage());
} catch (Throwable $exception) {
    error_log('FlowFi payment page business resolution failed: ' . $exception->getMessage());
}
$portalHome = flowfi_portal_path('/', [], $businessSlug);
$plansHref = $portalHome . '#plans';
$aboutHref = flowfi_portal_path('/about.php', [], $businessSlug);
$termsHref = flowfi_portal_path('/terms.php', [], $businessSlug);
$privacyHref = flowfi_portal_path('/privacy.php', [], $businessSlug);
$contactHref = flowfi_portal_path('/contact.php', [], $businessSlug);

$reference = trim((string)($_GET['ref'] ?? ''));
$order = null;
$package = null;
$status = 'unknown';
$error = null;

if (preg_match('/^FF-[A-F0-9]{24}$/', $reference)) {
    try {
        $db = flowfi_db();
        $statement = $db->prepare(
            'SELECT o.*, p.name AS package_name, p.duration_minutes, p.data_limit_mb
             FROM payment_orders o JOIN packages p ON p.id = o.package_id
             WHERE o.reference = ? LIMIT 1'
        );
        $statement->execute([$reference]);
        $order = $statement->fetch() ?: null;
        if ($order) {
            if ((int)($order['business_id'] ?? 0) > 0) {
                flowfi_set_runtime_business_id((int)$order['business_id']);
                $hotspotName = flowfi_hotspot_name((int)$order['business_id']);
            }
            $status = (string)$order['status'];
            if (in_array($status, ['pending', 'verification_required'], true)) {
                try {
                    $status = flowfi_reconcile_order($db, $order);
                } catch (Throwable $exception) {
                    error_log('FlowFi payment page verify failed: ' . $exception->getMessage());
                }
                if (in_array($status, ['pending', 'detected'], true)
                    && !empty($order['expires_at'])
                    && strtotime((string)$order['expires_at'] . ' UTC') !== false
                    && strtotime((string)$order['expires_at'] . ' UTC') < time()
                ) {
                    $db->prepare("UPDATE payment_orders SET status = 'expired' WHERE id = ? AND status IN ('pending','verification_required')")
                       ->execute([(int)$order['id']]);
                    $status = 'expired';
                }
            }
        }
    } catch (Throwable $exception) {
        error_log('FlowFi payment page failed: ' . $exception->getMessage());
        http_response_code(503);
        $error = 'Payment status is temporarily unavailable. Please try again shortly.';
    }
} elseif ($reference !== '') {
    http_response_code(400);
    $error = 'That payment reference is not valid.';
}

$nonce = flowfi_public_headers();
$statusCopy = [
    'paid' => ['Payment confirmed', 'Your plan is active. If your device is already on the guest network it will be activated shortly — otherwise reconnect to the WiFi and open the plans page.', 'success'],
    'pending' => ['Waiting for payment', 'We have not received confirmation yet. This page refreshes automatically for a few minutes.', 'waiting'],
    'detected' => ['Payment detected', 'Your payment was seen on the network and is waiting for blockchain confirmation. This page refreshes automatically.', 'waiting'],
    'processing' => ['Payment processing', 'We are checking your payment with the provider.', 'waiting'],
    'verification_required' => ['Checking with the provider', 'This payment needs an extra verification step. Contact the venue with your reference before paying again. Do not start another payment.', 'waiting'],
    'partially_paid' => ['Partial payment received', 'Only part of the invoice was paid. Contact the venue with your reference — do not start another payment.', 'error'],
    'failed' => ['Payment did not complete', 'No charge was confirmed. You can start a new checkout from the plans page.', 'error'],
    'expired' => ['Checkout expired', 'This checkout window closed before payment was confirmed. You can start a new checkout from the plans page.', 'error'],
    'refunded' => ['Payment refunded', 'This order was refunded and its plan is no longer active.', 'error'],
];
$copy = $statusCopy[$status] ?? ['Order not found', 'We could not find an order for that reference. Check the link and try again.', 'error'];
$isWaiting = in_array($status, ['pending', 'detected', 'processing', 'verification_required'], true);
$refresh = $isWaiting ? 10 : 0;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <meta name="robots" content="noindex, nofollow">
    <title><?= flowfi_h($copy[0]) ?> — <?= flowfi_h($hotspotName) ?></title>
    <?php if ($refresh > 0): ?><meta http-equiv="refresh" content="<?= $refresh ?>"><?php endif; ?>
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
        <div class="nav-links"><a href="<?= flowfi_h($plansHref) ?>">Plans</a><a href="<?= flowfi_h($portalHome) ?>#how-it-works">How it works</a></div>
        <a class="nav-cta" href="<?= flowfi_h($plansHref) ?>">Get connected <span aria-hidden="true">↗</span></a>
    </nav>
</header>
<main class="status-page page-shell">
    <section class="status-card status-<?= flowfi_h($copy[2]) ?>" aria-live="polite">
        <span class="section-kicker">ORDER STATUS</span>
        <h1><?= flowfi_h($copy[0]) ?></h1>
        <p><?= flowfi_h($copy[1]) ?></p>
        <?php if ($error !== null): ?><p class="status-error"><?= flowfi_h($error) ?></p><?php endif; ?>
        <?php if ($order): ?>
            <dl class="status-details">
                <div><dt>Reference</dt><dd class="mono"><?= flowfi_h((string)$order['reference']) ?></dd></div>
                <div><dt>Plan</dt><dd><?= flowfi_h((string)$order['package_name']) ?></dd></div>
                <div><dt>Amount</dt><dd><?= flowfi_h(flowfi_format_kobo((int)$order['amount_kobo'])) ?></dd></div>
                <div><dt>Gateway</dt><dd><?= flowfi_h(flowfi_gateway_label((string)$order['gateway'], 'yes')) ?></dd></div>
            </dl>
        <?php endif; ?>
        <div class="status-actions">
            <a class="button button-dark" href="<?= flowfi_h($plansHref) ?>">Back to plans <span aria-hidden="true">→</span></a>
            <?php if ($isWaiting): ?><a class="text-link" href="<?= flowfi_h(flowfi_portal_path('/payment.php', ['ref' => $reference], $businessSlug)) ?>">Check now <span aria-hidden="true">↻</span></a><?php endif; ?>
        </div>
        <?php if ($isWaiting): ?><p class="status-hint">Keep this page open — it refreshes every <?= $refresh ?> seconds while we wait for the provider.</p><?php endif; ?>
    </section>
</main>
<footer class="site-footer">
    <div class="page-shell footer-inner">
        <a class="brand footer-brand" href="<?= flowfi_h($portalHome) ?>" aria-label="<?= flowfi_h($hotspotName) ?> home"><img src="/assets/images/flowfi-mark.svg" width="34" height="34" alt=""><span class="brand-name"><?= flowfi_h($hotspotName) ?></span></a>
        <nav class="footer-links" aria-label="Legal">
            <a href="<?= flowfi_h($aboutHref) ?>">About</a>
            <a href="<?= flowfi_h($termsHref) ?>">Terms</a>
            <a href="<?= flowfi_h($privacyHref) ?>">Privacy</a>
            <a href="<?= flowfi_h($contactHref) ?>">Contact</a>
        </nav>
        <span>© <?= date('Y') ?> <?= flowfi_h($hotspotName) ?></span>
    </div>
</footer>
</body>
</html>
