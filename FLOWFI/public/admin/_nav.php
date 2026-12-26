<?php
/**
 * Shared admin header. Expects $admin and $hotspotName to be defined.
 */
$currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$navCandidates = [
    'index.php' => ['label' => 'Dashboard', 'capability' => 'dashboard'],
    'orders.php' => ['label' => 'Orders', 'capability' => 'view_orders'],
    'plans.php' => ['label' => 'Plans', 'capability' => 'manage_plans'],
    'vouchers.php' => ['label' => 'Vouchers', 'capability' => 'manage_vouchers'],
    'devices.php' => ['label' => 'Devices', 'capability' => 'manage_devices'],
    'structure.php' => ['label' => 'Structure', 'capability' => 'manage_structure'],
    'staff.php' => ['label' => 'Staff', 'capability' => 'manage_staff'],
    'settings.php' => ['label' => 'Settings', 'capability' => 'manage_settings'],
    'audit.php' => ['label' => 'Audit', 'capability' => 'view_audit'],
    'network-guides.php' => ['label' => 'Network guides', 'capability' => 'dashboard'],
];
$navItems = [];
foreach ($navCandidates as $file => $candidate) {
    if (flowfi_admin_can($admin, $candidate['capability'])) {
        $navItems[$file] = $candidate['label'];
    }
}
$accessibleBusinesses = $admin['businesses'] ?? [];
?>
<header class="site-header">
    <nav class="admin-nav page-shell" aria-label="Admin navigation">
        <a class="brand admin-brand" href="/admin/" aria-label="<?= flowfi_h($hotspotName) ?> admin home">
            <img src="/assets/images/flowfi-mark.svg" width="36" height="36" alt="">
            <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
        </a>
        <div class="admin-nav-actions">
            <?php if (count($accessibleBusinesses) > 1): ?>
                <form class="admin-business-switcher" method="post" action="/admin/switch-business.php">
                    <input type="hidden" name="csrf_token" value="<?= flowfi_h(flowfi_admin_csrf_token()) ?>">
                    <select name="business_id" aria-label="Active business">
                        <?php foreach ($accessibleBusinesses as $accessibleBusiness): ?>
                            <option value="<?= (int)$accessibleBusiness['id'] ?>"<?= (int)$accessibleBusiness['id'] === (int)$admin['business_id'] ? ' selected' : '' ?>>
                                <?= flowfi_h((string)$accessibleBusiness['name']) ?><?= (string)$accessibleBusiness['status'] !== 'active' ? ' (suspended)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button class="admin-logout" type="submit">Switch</button>
                </form>
            <?php endif; ?>
            <div class="admin-nav-links">
                <?php foreach ($navItems as $file => $label): ?>
                    <a href="/admin/<?= flowfi_h($file) ?>"<?= $currentPage === $file ? ' class="is-active" aria-current="page"' : '' ?>><?= flowfi_h($label) ?></a>
                <?php endforeach; ?>
                <?php if (flowfi_admin_is_super($admin)): ?>
                    <a href="/admin/businesses.php"<?= $currentPage === 'businesses.php' ? ' class="is-active" aria-current="page"' : '' ?>>Businesses</a>
                <?php endif; ?>
            </div>
            <form method="post" action="/admin/logout.php">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h(flowfi_admin_csrf_token()) ?>">
                <button class="admin-logout" type="submit">Sign out</button>
            </form>
        </div>
    </nav>
</header>
