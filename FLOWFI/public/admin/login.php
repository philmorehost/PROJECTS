<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';
flowfi_admin_require_https();
flowfi_start_session();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$installation = flowfi_installation_state();
if ($installation['state'] === 'not_installed') {
    header('Location: /install/');
    exit;
}
if ($installation['state'] !== 'installed') {
    http_response_code(503);
    $pageError = 'The database is not available. Restore the configured database connection and try again.';
} else {
    $pageError = null;
}

if (isset($_SESSION['flowfi_admin_id']) && $pageError === null) {
    header('Location: /admin/');
    exit;
}

$csrfToken = flowfi_admin_csrf_token();
$email = '';
$error = $pageError;
$expired = ($_GET['expired'] ?? '') === '1';
$hotspotName = flowfi_hotspot_name();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $pageError === null) {
    $providedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    $emailInput = is_string($_POST['email'] ?? null) ? strtolower(trim((string)$_POST['email'])) : '';
    $password = is_string($_POST['password'] ?? null) ? (string)$_POST['password'] : '';
    $email = $emailInput;

    if ($providedToken === '' || !hash_equals($csrfToken, $providedToken)) {
        http_response_code(419);
        $error = 'Your sign-in form expired. Refresh the page and try again.';
    } elseif (!filter_var($emailInput, FILTER_VALIDATE_EMAIL) || strlen($emailInput) > 254 || strlen($password) > 1024) {
        $error = 'The email or password is incorrect.';
    } else {
        try {
            $db = flowfi_db();
            $clientIp = flowfi_client_ip();
            $lockedSeconds = flowfi_login_lock_remaining($db, $emailInput, $clientIp);
            if ($lockedSeconds > 0) {
                http_response_code(429);
                $waitMinutes = (int)ceil($lockedSeconds / 60);
                $error = 'Too many failed sign-in attempts. Try again in ' . $waitMinutes . ' minute' . ($waitMinutes === 1 ? '' : 's') . '.';
            } else {
            $statement = $db->prepare('SELECT id, email, password_hash, is_super FROM admins WHERE email = ? LIMIT 1');
            $statement->execute([$emailInput]);
            $admin = $statement->fetch();
            if (!$admin || !password_verify($password, (string)$admin['password_hash'])) {
                flowfi_login_record_attempt($db, $emailInput, $clientIp, false);
                $error = 'The email or password is incorrect.';
            } else {
                if (password_needs_rehash((string)$admin['password_hash'], PASSWORD_DEFAULT)) {
                    $rehash = $db->prepare('UPDATE admins SET password_hash = ? WHERE id = ?');
                    $rehash->execute([password_hash($password, PASSWORD_DEFAULT), (int)$admin['id']]);
                }
                flowfi_login_record_attempt($db, $emailInput, $clientIp, true);
                $db->prepare('UPDATE admins SET last_login_at = UTC_TIMESTAMP() WHERE id = ?')
                    ->execute([(int)$admin['id']]);
                flowfi_admin_audit($db, (int)$admin['id'], (string)$admin['email'], 'admin_login', 'Signed in');
                session_regenerate_id(true);
                $_SESSION['flowfi_admin_id'] = (int)$admin['id'];
                $_SESSION['flowfi_admin_email'] = (string)$admin['email'];
                $_SESSION['flowfi_admin_last_activity'] = time();
                $_SESSION['flowfi_csrf'] = bin2hex(random_bytes(32));
                $context = flowfi_admin_context($db, ['id' => (int)$admin['id'], 'is_super' => (int)$admin['is_super']], false);
                if ($context['business_id'] > 0) {
                    $_SESSION['flowfi_business_id'] = $context['business_id'];
                }
                header('Location: /admin/');
                exit;
            }
            }
        } catch (FlowFiLicenseException $exception) {
            http_response_code($exception->httpStatus);
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('FlowFi administrator login failed: ' . $exception->getMessage());
            http_response_code(503);
            $error = 'Administrator sign-in is temporarily unavailable.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>Admin sign in — <?= flowfi_h($hotspotName) ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/installer.css">
</head>
<body>
    <header class="site-header">
        <nav class="installer-nav page-shell" aria-label="Administrator sign in">
            <a class="brand installer-brand" href="/" aria-label="<?= flowfi_h($hotspotName) ?> guest portal">
                <img src="/assets/images/flowfi-mark.svg" width="36" height="36" alt="">
                <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
            </a>
            <a class="installer-label" href="/">Guest portal</a>
        </nav>
    </header>
    <main class="installer-shell page-shell">
        <section class="installer-heading">
            <span class="section-kicker">ADMIN AREA</span>
            <h1>Welcome back.</h1>
            <p>Sign in with the administrator account you created during installation.</p>
        </section>
        <section class="installer-card">
            <div class="stage-heading">
                <span class="stage-index" aria-hidden="true">↗</span>
                <div><h2>Administrator sign in</h2><p>Your session expires after 30 minutes of inactivity.</p></div>
            </div>
            <?php if ($expired): ?><div class="installer-alert" role="status">Your session expired. Please sign in again.</div><?php endif; ?>
            <?php if ($error !== null): ?><div class="installer-alert installer-alert-error" role="alert"><?= flowfi_h($error) ?></div><?php endif; ?>
            <form method="post" class="installer-form">
                <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrfToken) ?>">
                <label for="admin-email">Email address</label>
                <input id="admin-email" name="email" type="email" required maxlength="254" value="<?= flowfi_h($email) ?>" autocomplete="username">
                <label for="admin-password">Password</label>
                <input id="admin-password" name="password" type="password" required maxlength="1024" autocomplete="current-password">
                <button class="button button-dark installer-submit" type="submit" <?= $pageError !== null ? 'disabled' : '' ?>>Sign in <span aria-hidden="true">→</span></button>
            </form>
        </section>
    </main>
</body>
</html>
