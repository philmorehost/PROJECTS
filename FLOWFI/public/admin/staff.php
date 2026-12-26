<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';

$admin = flowfi_admin_require();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$hotspotName = flowfi_hotspot_name();
flowfi_admin_guard($admin, 'manage_staff');
$businessId = (int)$admin['business_id'];
$businessName = (string)($admin['business']['name'] ?? '');
$db = flowfi_db();
$csrf = flowfi_admin_csrf_token();
$flash = (string)($_SESSION['flowfi_admin_flash'] ?? '');
$errors = [];

$roleLabels = [
    'owner' => 'Owner — full access including settings, structure and staff',
    'manager' => 'Manager — orders, plans, vouchers, devices and audit log',
    'support' => 'Support — dashboard, order history and devices',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($postedToken === '' || !hash_equals($csrf, $postedToken)) {
        http_response_code(419);
        exit('Your session expired. Refresh and try again.');
    }
    $action = (string)($_POST['action'] ?? '');
    $targetAdminId = (int)($_POST['admin_id'] ?? 0);

    if ($action === 'add_staff') {
        $rawEmail = (string)($_POST['email'] ?? '');
        $emailInput = strtolower(trim($rawEmail));
        $emailInput = filter_var($emailInput, FILTER_VALIDATE_EMAIL) === false ? '' : $emailInput;
        $role = (string)($_POST['role'] ?? '');
        $password = (string)($_POST['password'] ?? '');

        if ($emailInput === '' || flowfi_strlen($emailInput) > 254) {
            $errors[] = 'Enter a valid email address.';
        }
        if (!in_array($role, FLOWFI_TENANCY_ROLES, true)) {
            $errors[] = 'Choose a valid role.';
        }
        if (!$errors) {
            $lookup = $db->prepare('SELECT id, is_super FROM admins WHERE email = ? LIMIT 1');
            $lookup->execute([$emailInput]);
            $existing = $lookup->fetch() ?: null;
            if ($existing === null) {
                if (flowfi_strlen($password) < 12 || strlen($password) > 1024) {
                    $errors[] = 'New staff accounts need a temporary password of at least 12 characters.';
                }
                if (!$errors) {
                    $db->beginTransaction();
                    try {
                        $db->prepare('INSERT INTO admins (email, password_hash, is_super) VALUES (?, ?, 0)')
                           ->execute([$emailInput, password_hash($password, PASSWORD_DEFAULT)]);
                        $newAdminId = (int)$db->lastInsertId();
                        $db->prepare('INSERT INTO admin_businesses (admin_id, business_id, role) VALUES (?, ?, ?)')
                           ->execute([$newAdminId, $businessId, $role]);
                        $db->commit();
                        flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'staff_create', $emailInput . ' as ' . $role);
                        $_SESSION['flowfi_admin_flash'] = 'Staff account "' . $emailInput . '" created as ' . $role . '. Share the temporary password privately; it is not shown again.';
                        header('Location: /admin/staff.php');
                        exit;
                    } catch (Throwable $exception) {
                        if ($db->inTransaction()) {
                            $db->rollBack();
                        }
                        error_log('FlowFi staff create failed: ' . $exception->getMessage());
                        $errors[] = 'The staff account could not be created. Try again.';
                    }
                }
            } else {
                $existingId = (int)$existing['id'];
                if ((int)$existing['is_super'] === 1) {
                    $_SESSION['flowfi_admin_flash'] = 'That account is a platform super-admin and already has access.';
                } else {
                    $db->prepare(
                        'INSERT INTO admin_businesses (admin_id, business_id, role) VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE role = VALUES(role)'
                    )->execute([$existingId, $businessId, $role]);
                    flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'staff_add', $emailInput . ' as ' . $role);
                    $_SESSION['flowfi_admin_flash'] = 'Existing account "' . $emailInput . '" added as ' . $role . '.';
                }
                header('Location: /admin/staff.php');
                exit;
            }
        }
    } elseif ($action === 'change_role') {
        $role = (string)($_POST['role'] ?? '');
        if (!in_array($role, FLOWFI_TENANCY_ROLES, true)) {
            $errors[] = 'Choose a valid role.';
        } else {
            $member = $db->prepare(
                'SELECT a.id, a.email, a.is_super, ab.role
                 FROM admin_businesses ab JOIN admins a ON a.id = ab.admin_id
                 WHERE ab.admin_id = ? AND ab.business_id = ? LIMIT 1'
            );
            $member->execute([$targetAdminId, $businessId]);
            $memberRow = $member->fetch() ?: null;
            if ($memberRow === null) {
                $_SESSION['flowfi_admin_flash'] = 'That staff member was not found for this business.';
                header('Location: /admin/staff.php');
                exit;
            }
            if ((int)$memberRow['is_super'] === 1) {
                $_SESSION['flowfi_admin_flash'] = 'Platform super-admins keep full access and are not edited here.';
                header('Location: /admin/staff.php');
                exit;
            }
            if ((string)$memberRow['role'] === 'owner' && $role !== 'owner' && flowfi_staff_is_last_owner($db, $businessId, $targetAdminId)) {
                $errors[] = 'Each business needs at least one owner. Promote another owner first.';
            } elseif ((string)$memberRow['role'] !== $role) {
                $db->prepare('UPDATE admin_businesses SET role = ? WHERE admin_id = ? AND business_id = ?')
                   ->execute([$role, $targetAdminId, $businessId]);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'staff_role', (string)$memberRow['email'] . ' → ' . $role);
                $_SESSION['flowfi_admin_flash'] = (string)$memberRow['email'] . ' is now ' . $role . '.';
                header('Location: /admin/staff.php');
                exit;
            }
        }
    } elseif ($action === 'remove_staff') {
        $member = $db->prepare(
            'SELECT a.id, a.email, a.is_super, ab.role
             FROM admin_businesses ab JOIN admins a ON a.id = ab.admin_id
             WHERE ab.admin_id = ? AND ab.business_id = ? LIMIT 1'
        );
        $member->execute([$targetAdminId, $businessId]);
        $memberRow = $member->fetch() ?: null;
        if ($memberRow === null) {
            $_SESSION['flowfi_admin_flash'] = 'That staff member was not found for this business.';
            header('Location: /admin/staff.php');
            exit;
        }
        if ((int)$memberRow['is_super'] === 1) {
            $_SESSION['flowfi_admin_flash'] = 'Platform super-admins keep full access and are not removed here.';
            header('Location: /admin/staff.php');
            exit;
        }
        if ((string)$memberRow['role'] === 'owner' && flowfi_staff_is_last_owner($db, $businessId, $targetAdminId)) {
            $errors[] = 'Each business needs at least one owner. Promote another owner first.';
        } else {
            $db->prepare('DELETE FROM admin_businesses WHERE admin_id = ? AND business_id = ?')
               ->execute([$targetAdminId, $businessId]);
            flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'staff_remove', (string)$memberRow['email']);
            if ($targetAdminId === (int)$admin['id']) {
                unset($_SESSION['flowfi_business_id']);
            }
            $_SESSION['flowfi_admin_flash'] = (string)$memberRow['email'] . ' was removed from ' . ($businessName !== '' ? $businessName : 'this business') . '.';
            header('Location: /admin/staff.php');
            exit;
        }
    }
}

function flowfi_staff_is_last_owner(PDO $db, int $businessId, int $excludeAdminId): bool
{
    $statement = $db->prepare(
        "SELECT COUNT(*) FROM admin_businesses WHERE business_id = ? AND role = 'owner' AND admin_id <> ?"
    );
    $statement->execute([$businessId, $excludeAdminId]);
    return (int)$statement->fetchColumn() === 0;
}

$staffStatement = $db->prepare(
    "SELECT a.id, a.email, a.is_super, a.created_at, a.last_login_at, ab.role, ab.created_at AS member_since
     FROM admin_businesses ab JOIN admins a ON a.id = ab.admin_id
     WHERE ab.business_id = ?
     ORDER BY FIELD(ab.role, 'owner', 'manager', 'support'), a.email"
);
$staffStatement->execute([$businessId]);
$staffRows = $staffStatement->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Staff — <?= flowfi_h($hotspotName) ?> admin</title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/admin.css">
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="admin-page page-shell">
    <section class="admin-page-head">
        <div>
            <span class="section-kicker">TEAM ACCESS</span>
            <h1>Staff</h1>
            <p class="admin-sub">Who can sign in to <strong><?= flowfi_h($businessName !== '' ? $businessName : $hotspotName) ?></strong>, and what they can do. Platform super-admins always retain access and are not listed here.</p>
        </div>
    </section>

    <?php if ($flash !== ''): ?><div class="admin-flash" role="status"><?= flowfi_h($flash) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="admin-flash admin-flash-error" role="alert"><?= flowfi_h(implode(' ', $errors)) ?></div><?php endif; ?>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Team</h2><span class="admin-panel-link"><?= count($staffRows) ?> member<?= count($staffRows) === 1 ? '' : 's' ?></span></div>
        <?php if (!$staffRows): ?>
            <p class="admin-empty">No staff have been added to this business yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Account</th><th>Role</th><th>Added</th><th>Last sign-in</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($staffRows as $member): ?>
                        <?php $isSuperRow = (int)$member['is_super'] === 1; ?>
                        <tr>
                            <td>
                                <strong><?= flowfi_h((string)$member['email']) ?></strong>
                                <?php if ($isSuperRow): ?><span class="badge badge-warning">Super-admin</span><?php endif; ?>
                                <?php if ((int)$member['id'] === (int)$admin['id']): ?><span class="badge badge-muted">You</span><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isSuperRow): ?>
                                    <span class="badge badge-warning">Platform</span>
                                <?php else: ?>
                                    <form method="post" action="/admin/staff.php" class="inline-form-row">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="change_role">
                                        <input type="hidden" name="admin_id" value="<?= (int)$member['id'] ?>">
                                        <label class="sr-only" for="role-<?= (int)$member['id'] ?>">Role for <?= flowfi_h((string)$member['email']) ?></label>
                                        <select id="role-<?= (int)$member['id'] ?>" name="role">
                                            <?php foreach (FLOWFI_TENANCY_ROLES as $roleOption): ?>
                                                <option value="<?= flowfi_h($roleOption) ?>"<?= (string)$member['role'] === $roleOption ? ' selected' : '' ?>><?= flowfi_h(ucfirst($roleOption)) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="link-button" type="submit">Save</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td><?= flowfi_h((string)$member['member_since']) ?></td>
                            <td><?= $member['last_login_at'] !== null ? flowfi_h((string)$member['last_login_at']) : '<span class="muted">Never</span>' ?></td>
                            <td class="actions-cell">
                                <?php if (!$isSuperRow): ?>
                                    <form method="post" action="/admin/staff.php" onsubmit="return confirm('Remove this member from this business?');">
                                        <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
                                        <input type="hidden" name="action" value="remove_staff">
                                        <input type="hidden" name="admin_id" value="<?= (int)$member['id'] ?>">
                                        <button class="link-button link-danger" type="submit">Remove</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="admin-panel">
        <div class="admin-panel-head"><h2>Add staff</h2></div>
        <form method="post" action="/admin/staff.php" class="admin-form" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrf) ?>">
            <input type="hidden" name="action" value="add_staff">
            <div class="admin-form-row">
                <div>
                    <label for="staff-email">Email address</label>
                    <input id="staff-email" name="email" type="email" maxlength="254" required placeholder="staff@example.com">
                </div>
                <div>
                    <label for="staff-role">Role</label>
                    <select id="staff-role" name="role" required>
                        <?php foreach (FLOWFI_TENANCY_ROLES as $roleOption): ?>
                            <option value="<?= flowfi_h($roleOption) ?>"<?= $roleOption === 'manager' ? ' selected' : '' ?>><?= flowfi_h($roleLabels[$roleOption] ?? ucfirst($roleOption)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <label for="staff-password">Temporary password</label>
            <input id="staff-password" name="password" type="password" minlength="12" maxlength="1024" autocomplete="new-password" placeholder="At least 12 characters">
            <p class="admin-hint">Only needed when the email is not already an admin account. For an existing account, the role is simply added for this business. Share temporary passwords privately; they are never shown again.</p>
            <button class="button button-dark" type="submit">Add staff</button>
        </form>
    </div>
</main>
</body>
</html>
