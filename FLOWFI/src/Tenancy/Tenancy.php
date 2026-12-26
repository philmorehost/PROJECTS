<?php
declare(strict_types=1);

const FLOWFI_TENANCY_ROLES = ['owner', 'manager', 'support'];

function flowfi_slugify(string $value, string $fallback = 'item'): string
{
    $slug = strtolower(trim($value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim(substr($slug, 0, 48), '-');
    return $slug === '' ? $fallback : $slug;
}

function flowfi_business_setting(PDO $db, int $businessId, string $key): ?string
{
    $statement = $db->prepare(
        'SELECT setting_value FROM business_settings WHERE business_id = ? AND setting_key = ? LIMIT 1'
    );
    $statement->execute([$businessId, $key]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string)$value;
}

function flowfi_business_save_settings(PDO $db, int $businessId, array $settings): void
{
    $statement = $db->prepare(
        'INSERT INTO business_settings (business_id, setting_key, setting_value)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    foreach ($settings as $key => $value) {
        $statement->execute([$businessId, (string)$key, (string)$value]);
    }
}

function flowfi_set_runtime_business_id(?int $businessId): void
{
    $GLOBALS['flowfi_runtime_business_id'] = $businessId;
}

function flowfi_runtime_business_id(): ?int
{
    $value = $GLOBALS['flowfi_runtime_business_id'] ?? null;
    return $value === null ? null : (int)$value;
}

function flowfi_business_name(PDO $db, int $businessId): string
{
    $name = trim((string)(flowfi_business_setting($db, $businessId, 'site_title') ?? ''));
    if ($name !== '') {
        return $name;
    }
    $statement = $db->prepare('SELECT name FROM businesses WHERE id = ? LIMIT 1');
    $statement->execute([$businessId]);
    $name = trim((string)($statement->fetchColumn() ?: ''));
    return $name;
}

function flowfi_ensure_default_tenant(PDO $db, ?string $name = null): int
{
    $existing = $db->query('SELECT id FROM businesses ORDER BY id LIMIT 1')->fetchColumn();
    if ($existing !== false) {
        return (int)$existing;
    }

    $name = trim((string)($name ?? ''));
    if ($name === '') {
        try {
            $name = trim((string)(flowfi_setting($db, 'site_title') ?? ''));
        } catch (Throwable) {
            $name = '';
        }
    }
    if ($name === '') {
        $name = trim((string)flowfi_env('FLOWFI_HOTSPOT_NAME', 'FlowFi'));
    }
    if ($name === '') {
        $name = 'FlowFi';
    }
    $name = substr($name, 0, 100);

    $statement = $db->prepare("INSERT INTO businesses (name, slug, status) VALUES (?, 'default', 'active')");
    $statement->execute([$name]);
    $businessId = (int)$db->lastInsertId();
    flowfi_ensure_business_starter($db, $businessId, 'Main branch', 'Main location', 'Main gateway');
    flowfi_business_save_settings($db, $businessId, ['site_title' => substr($name, 0, 60)]);
    return $businessId;
}

function flowfi_ensure_business_starter(
    PDO $db,
    int $businessId,
    string $branchName = 'Main branch',
    string $locationName = 'Main location',
    string $gatewayName = 'Main gateway'
): void {
    $branch = $db->prepare('SELECT id FROM branches WHERE business_id = ? ORDER BY id LIMIT 1');
    $branch->execute([$businessId]);
    $branchId = (int)($branch->fetchColumn() ?: 0);
    if ($branchId === 0) {
        $insert = $db->prepare('INSERT INTO branches (business_id, name, slug) VALUES (?, ?, ?)');
        $insert->execute([$businessId, substr($branchName, 0, 100), 'main']);
        $branchId = (int)$db->lastInsertId();
    }

    $location = $db->prepare('SELECT id FROM locations WHERE business_id = ? AND branch_id = ? ORDER BY id LIMIT 1');
    $location->execute([$businessId, $branchId]);
    $locationId = (int)($location->fetchColumn() ?: 0);
    if ($locationId === 0) {
        $insert = $db->prepare('INSERT INTO locations (business_id, branch_id, name, address) VALUES (?, ?, ?, \'\')');
        $insert->execute([$businessId, $branchId, substr($locationName, 0, 100)]);
        $locationId = (int)$db->lastInsertId();
    }

    $gateway = $db->prepare('SELECT id FROM gateways WHERE business_id = ? ORDER BY id LIMIT 1');
    $gateway->execute([$businessId]);
    if ($gateway->fetchColumn() === false) {
        $insert = $db->prepare(
            "INSERT INTO gateways (business_id, branch_id, location_id, name, router_id, vendor, is_active)
             VALUES (?, ?, ?, ?, NULL, '', 1)"
        );
        $insert->execute([$businessId, $branchId, $locationId, substr($gatewayName, 0, 100)]);
    }
}

function flowfi_business_slug_available(PDO $db, string $slug, int $excludeId = 0): bool
{
    $statement = $db->prepare('SELECT COUNT(*) FROM businesses WHERE slug = ? AND id <> ?');
    $statement->execute([$slug, $excludeId]);
    return (int)$statement->fetchColumn() === 0;
}

function flowfi_create_business(PDO $db, string $name, ?string $slug = null, bool $withStarter = true): int
{
    $name = trim($name);
    $slug = $slug === null || trim($slug) === '' ? '' : flowfi_slugify($slug, '');
    if ($slug !== '' && !preg_match('/^[a-z0-9-]{1,64}$/', $slug)) {
        throw new InvalidArgumentException('The business slug may only contain lowercase letters, numbers and hyphens.');
    }
    if ($slug === '') {
        $base = flowfi_slugify($name, 'business');
        $slug = $base;
        $suffix = 2;
        while (!flowfi_business_slug_available($db, $slug)) {
            $slug = substr($base, 0, 48) . '-' . $suffix;
            $suffix++;
        }
    } elseif (!flowfi_business_slug_available($db, $slug)) {
        throw new InvalidArgumentException('That business slug is already in use.');
    }

    $statement = $db->prepare("INSERT INTO businesses (name, slug, status) VALUES (?, ?, 'active')");
    $statement->execute([substr($name, 0, 100), $slug]);
    $businessId = (int)$db->lastInsertId();
    flowfi_business_save_settings($db, $businessId, ['site_title' => substr($name, 0, 60)]);
    if ($withStarter) {
        flowfi_ensure_business_starter($db, $businessId);
    }
    return $businessId;
}

function flowfi_admin_is_super(array $admin): bool
{
    return (int)($admin['is_super'] ?? 0) === 1;
}

function flowfi_admin_membership_role(PDO $db, int $adminId, int $businessId): ?string
{
    $statement = $db->prepare('SELECT role FROM admin_businesses WHERE admin_id = ? AND business_id = ? LIMIT 1');
    $statement->execute([$adminId, $businessId]);
    $role = $statement->fetchColumn();
    return $role === false ? null : (string)$role;
}

/**
 * Businesses the admin may open, each with its effective role for that business.
 */
function flowfi_admin_businesses(PDO $db, array $admin): array
{
    $adminId = (int)($admin['id'] ?? 0);
    $isSuper = flowfi_admin_is_super($admin);
    if ($isSuper) {
        $statement = $db->prepare(
            'SELECT b.*, ab.role AS membership_role
             FROM businesses b
             LEFT JOIN admin_businesses ab ON ab.business_id = b.id AND ab.admin_id = ?
             ORDER BY b.name, b.id'
        );
        $statement->execute([$adminId]);
    } else {
        $statement = $db->prepare(
            "SELECT b.*, ab.role AS membership_role
             FROM businesses b
             JOIN admin_businesses ab ON ab.business_id = b.id
             WHERE ab.admin_id = ? AND b.status = 'active'
             ORDER BY b.name, b.id"
        );
        $statement->execute([$adminId]);
    }

    $rows = [];
    foreach ($statement->fetchAll() as $row) {
        $role = (string)($row['membership_role'] ?? '');
        if (!in_array($role, FLOWFI_TENANCY_ROLES, true)) {
            if (!$isSuper) {
                continue;
            }
            $role = 'owner';
        }
        unset($row['membership_role']);
        $row['role'] = $role;
        $row['is_super'] = $isSuper ? 1 : 0;
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Resolves the active business for an admin and stores it in the session.
 * Returns businesses (accessible list), business (active row or null), business_id and role.
 */
function flowfi_admin_context(PDO $db, array $admin, bool $useSession = true): array
{
    $businesses = flowfi_admin_businesses($db, $admin);
    if ($businesses === []) {
        try {
            flowfi_ensure_default_tenant($db);
        } catch (Throwable) {
        }
        $businesses = flowfi_admin_businesses($db, $admin);
    }

    $selectedId = 0;
    if ($useSession && isset($_SESSION['flowfi_business_id'])) {
        $selectedId = (int)$_SESSION['flowfi_business_id'];
    }
    $active = null;
    foreach ($businesses as $business) {
        if ($selectedId > 0 && (int)$business['id'] === $selectedId) {
            $active = $business;
            break;
        }
    }
    if ($active === null && $businesses !== []) {
        $active = $businesses[0];
    }
    if ($active !== null && $useSession) {
        $_SESSION['flowfi_business_id'] = (int)$active['id'];
    }

    return [
        'businesses' => $businesses,
        'business' => $active,
        'business_id' => $active === null ? 0 : (int)$active['id'],
        'role' => $active === null ? '' : (string)$active['role'],
        'is_super' => flowfi_admin_is_super($admin),
    ];
}

function flowfi_role_can(string $role, string $capability): bool
{
    $matrix = [
        'owner' => [
            'dashboard', 'view_orders', 'manage_orders', 'manage_plans', 'manage_vouchers',
            'manage_devices', 'view_audit', 'manage_settings', 'manage_structure', 'manage_staff',
        ],
        'manager' => [
            'dashboard', 'view_orders', 'manage_orders', 'manage_plans', 'manage_vouchers',
            'manage_devices', 'view_audit',
        ],
        'support' => ['dashboard', 'view_orders', 'manage_devices'],
    ];
    return in_array($capability, $matrix[$role] ?? [], true);
}

function flowfi_admin_can(array $admin, string $capability): bool
{
    if (flowfi_admin_is_super($admin)) {
        return true;
    }
    return flowfi_role_can((string)($admin['business_role'] ?? ''), $capability);
}

function flowfi_admin_forbid(string $message = 'You do not have permission to access this section.'): never
{
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Access denied</title><link rel="stylesheet" href="/assets/css/admin.css"></head>'
        . '<body><main class="shell admin-page"><section class="admin-panel">'
        . '<h1>Access denied</h1><p class="admin-sub">' . $safe . '</p>'
        . '<p><a class="link-button" href="/admin/">Back to dashboard</a></p>'
        . '</section></main></body></html>';
    exit;
}

function flowfi_admin_guard(array $admin, string $capability): void
{
    if (!flowfi_admin_can($admin, $capability)) {
        flowfi_admin_forbid();
    }
}

function flowfi_find_business_by_slug(PDO $db, string $slug): ?array
{
    $slug = strtolower(trim($slug));
    if ($slug === '' || !preg_match('/^[a-z0-9-]{1,64}$/', $slug)) {
        return null;
    }
    $statement = $db->prepare("SELECT * FROM businesses WHERE slug = ? AND status = 'active' LIMIT 1");
    $statement->execute([$slug]);
    $row = $statement->fetch();
    return $row ?: null;
}

function flowfi_find_business(PDO $db, string $slugOrId): ?array
{
    $raw = trim($slugOrId);
    if ($raw === '') {
        return null;
    }
    if (ctype_digit($raw)) {
        $statement = $db->prepare('SELECT * FROM businesses WHERE id = ? LIMIT 1');
        $statement->execute([(int)$raw]);
        $row = $statement->fetch();
        return $row ?: null;
    }
    return flowfi_find_business_by_slug($db, $raw);
}

/**
 * Resolves the business for a public (guest-facing) request using ?b=slug, falling back
 * to the first active business. Also exposes it as the runtime business for branding.
 */
function flowfi_portal_business(PDO $db, ?string $slug = null): array
{
    if ($slug === null) {
        $slug = isset($_GET['b']) && is_string($_GET['b']) ? trim($_GET['b']) : '';
    }
    $business = $slug !== '' ? flowfi_find_business_by_slug($db, $slug) : null;
    if ($business === null) {
        $business = $db->query("SELECT * FROM businesses WHERE status = 'active' ORDER BY id LIMIT 1")->fetch() ?: null;
    }
    if ($business === null) {
        $businessId = flowfi_ensure_default_tenant($db);
        $statement = $db->prepare('SELECT * FROM businesses WHERE id = ?');
        $statement->execute([$businessId]);
        $business = $statement->fetch() ?: ['id' => $businessId, 'name' => 'FlowFi', 'slug' => 'default', 'status' => 'active'];
    }
    flowfi_set_runtime_business_id((int)$business['id']);
    return $business;
}

function flowfi_resolve_gateway(PDO $db, string $routerId): ?array
{
    $routerId = trim($routerId);
    if ($routerId === '') {
        return null;
    }
    $statement = $db->prepare(
        "SELECT g.*, b.name AS business_name, b.slug AS business_slug, b.status AS business_status
         FROM gateways g
         JOIN businesses b ON b.id = g.business_id
         WHERE g.router_id = ? LIMIT 1"
    );
    $statement->execute([$routerId]);
    $row = $statement->fetch();
    if (!$row || (string)$row['business_status'] !== 'active') {
        return null;
    }
    return $row;
}

/**
 * Registers an unknown router_id as a gateway only when the install has a single business
 * (single-venue upgrades); otherwise routers must be added in the admin area first.
 */
function flowfi_register_gateway_for_router(PDO $db, string $routerId): ?array
{
    $routerId = trim($routerId);
    if ($routerId === '') {
        return null;
    }
    $count = (int)$db->query('SELECT COUNT(*) FROM businesses')->fetchColumn();
    if ($count !== 1) {
        return null;
    }
    $businessId = flowfi_ensure_default_tenant($db);
    $branch = $db->prepare('SELECT id FROM branches WHERE business_id = ? ORDER BY id LIMIT 1');
    $branch->execute([$businessId]);
    $branchId = (int)($branch->fetchColumn() ?: 0) ?: null;
    $locationId = null;
    if ($branchId !== null) {
        $location = $db->prepare('SELECT id FROM locations WHERE business_id = ? AND branch_id = ? ORDER BY id LIMIT 1');
        $location->execute([$businessId, $branchId]);
        $locationId = (int)($location->fetchColumn() ?: 0) ?: null;
    }
    $statement = $db->prepare(
        "INSERT INTO gateways (business_id, branch_id, location_id, name, router_id, vendor, is_active)
         VALUES (?, ?, ?, ?, ?, '', 1)"
    );
    $statement->execute([$businessId, $branchId, $locationId, substr('Gateway ' . $routerId, 0, 100), substr($routerId, 0, 64)]);
    return flowfi_resolve_gateway($db, $routerId);
}

function flowfi_portal_url(string $mac = '', ?string $businessSlug = null): string
{
    $base = flowfi_public_base_url();
    $query = [];
    if ($businessSlug !== null && $businessSlug !== '' && $businessSlug !== 'default') {
        $query['b'] = $businessSlug;
    }
    if ($mac !== '') {
        $query['mac'] = $mac;
    }
    return $base . '/' . ($query === [] ? '' : '?' . http_build_query($query));
}

function flowfi_portal_path(string $path, array $params = [], ?string $businessSlug = null): string
{
    if ($businessSlug !== null && $businessSlug !== '' && $businessSlug !== 'default') {
        $params['b'] = $businessSlug;
    }
    return $path . ($params === [] ? '' : '?' . http_build_query($params));
}

/**
 * Public-page variant of flowfi_portal_business(): an explicit unknown ?b=slug returns 404
 * rather than silently showing a different venue's portal.
 */
function flowfi_portal_business_or_404(PDO $db): array
{
    $requested = isset($_GET['b']) && is_string($_GET['b']) ? trim($_GET['b']) : '';
    $business = flowfi_portal_business($db, $requested);
    if ($requested !== '' && strtolower($requested) !== strtolower((string)$business['slug'])) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>Venue not found</title><link rel="stylesheet" href="/assets/css/main.css"></head>'
            . '<body><main class="status-page page-shell"><section class="status-card status-error">'
            . '<span class="section-kicker">NOT FOUND</span><h1>Venue not found</h1>'
            . '<p>We could not find a guest portal for that address. Check the link or scan the venue QR code again.</p>'
            . '</section></main></body></html>';
        exit;
    }
    return $business;
}
