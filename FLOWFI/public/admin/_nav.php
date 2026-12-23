<?php
/**
 * Shared admin header. Expects $admin and $hotspotName to be defined.
 */
$currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$navItems = [
    'index.php' => 'Dashboard',
    'orders.php' => 'Orders',
    'plans.php' => 'Plans',
    'vouchers.php' => 'Vouchers',
    'devices.php' => 'Devices',
    'settings.php' => 'Settings',
    'audit.php' => 'Audit',
    'network-guides.php' => 'Network guides',
];
?>
<header class="site-header">
    <nav class="admin-nav page-shell" aria-label="Admin navigation">
        <a class="brand admin-brand" href="/admin/" aria-label="<?= flowfi_h($hotspotName) ?> admin home">
            <img src="/assets/images/flowfi-mark.svg" width="36" height="36" alt="">
            <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
        </a>
        <div class="admin-nav-actions">
            <div class="admin-nav-links">
                <?php foreach ($navItems as $file => $label): ?>
                    <a href="/admin/<?= flowfi_h($file) ?>"<?= $currentPage === $file ? ' class="is-active" aria-current="page"' : '' ?>><?= flowfi_h($label) ?></a>
                <?php endforeach; ?>
            </div>
            <form method="post" action="/admin/logout.php">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h(flowfi_admin_csrf_token()) ?>">
                <button class="admin-logout" type="submit">Sign out</button>
            </form>
        </div>
    </nav>
</header>
