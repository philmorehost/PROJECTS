<?php
declare(strict_types=1);

function flowfi_admin_require_https(): void
{
    $trustedProxyHttps = flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true'
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    if ($trustedProxyHttps) {
        $_SERVER['HTTPS'] = 'on';
    }

    $isDevelopment = strtolower((string)flowfi_env('APP_ENV', 'production')) === 'development';
    $domain = flowfi_installer_current_domain();
    $isLocal = in_array($domain, ['localhost', '127.0.0.1', '::1'], true);
    if (!$isDevelopment && !$isLocal && !flowfi_installer_is_https()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Use HTTPS to access the administrator area.');
    }
}

function flowfi_admin_require(): array
{
    flowfi_admin_require_https();
    $installation = flowfi_installation_state();
    if ($installation['state'] === 'not_installed') {
        header('Location: /install/');
        exit;
    }
    if ($installation['state'] !== 'installed') {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('The administrator area is unavailable until the database connection is restored.');
    }

    flowfi_start_session();
    $adminId = flowfi_nonnegative_integer($_SESSION['flowfi_admin_id'] ?? null);
    $lastActivity = flowfi_nonnegative_integer($_SESSION['flowfi_admin_last_activity'] ?? null);
    if ($adminId === null || $adminId < 1 || $lastActivity === null || time() - $lastActivity > 1800) {
        unset($_SESSION['flowfi_admin_id'], $_SESSION['flowfi_admin_email'], $_SESSION['flowfi_admin_last_activity']);
        header('Location: /admin/login.php?expired=1');
        exit;
    }

    try {
        $db = flowfi_db();
        $statement = $db->prepare('SELECT id, email, is_super FROM admins WHERE id = ? LIMIT 1');
        $statement->execute([$adminId]);
        $admin = $statement->fetch();
    } catch (FlowFiLicenseException $exception) {
        http_response_code($exception->httpStatus);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>License verification</title><p>'
            . flowfi_h($exception->getMessage())
            . '</p>';
        exit;
    }

    if (!$admin) {
        unset($_SESSION['flowfi_admin_id'], $_SESSION['flowfi_admin_email'], $_SESSION['flowfi_admin_last_activity']);
        header('Location: /admin/login.php');
        exit;
    }

    $_SESSION['flowfi_admin_email'] = (string)$admin['email'];
    $_SESSION['flowfi_admin_last_activity'] = time();
    if (empty($_SESSION['flowfi_csrf'])) {
        $_SESSION['flowfi_csrf'] = bin2hex(random_bytes(32));
    }

    $context = flowfi_admin_context($db, $admin);
    $admin['is_super'] = flowfi_admin_is_super($admin) ? 1 : 0;
    $admin['business_id'] = $context['business_id'];
    $admin['business_role'] = $context['role'];
    $admin['business'] = $context['business'];
    $admin['businesses'] = $context['businesses'];
    flowfi_set_runtime_business_id($context['business_id'] > 0 ? $context['business_id'] : null);

    return $admin;
}

function flowfi_admin_csrf_token(): string
{
    flowfi_start_session();
    if (empty($_SESSION['flowfi_csrf'])) {
        $_SESSION['flowfi_csrf'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['flowfi_csrf'];
}

const FLOWFI_LOGIN_MAX_FAILURES = 5;
const FLOWFI_LOGIN_WINDOW_MINUTES = 15;

/**
 * Returns seconds until the account or IP may try again (0 when not locked).
 */
function flowfi_login_lock_remaining(PDO $db, string $email, string $ip): int
{
    $window = FLOWFI_LOGIN_WINDOW_MINUTES;
    $max = FLOWFI_LOGIN_MAX_FAILURES;

    $byEmail = $db->prepare(
        "SELECT COUNT(*) AS failures, UNIX_TIMESTAMP(MIN(attempted_at)) AS first_at
         FROM login_attempts
         WHERE email = ? AND success = 0 AND attempted_at > (UTC_TIMESTAMP() - INTERVAL ? MINUTE)"
    );
    $byEmail->execute([$email, $window]);
    $emailRow = $byEmail->fetch() ?: ['failures' => 0, 'first_at' => null];

    $byIp = $db->prepare(
        "SELECT COUNT(*) AS failures, UNIX_TIMESTAMP(MIN(attempted_at)) AS first_at
         FROM login_attempts
         WHERE ip_address = ? AND success = 0 AND attempted_at > (UTC_TIMESTAMP() - INTERVAL ? MINUTE)"
    );
    $byIp->execute([$ip, $window]);
    $ipRow = $byIp->fetch() ?: ['failures' => 0, 'first_at' => null];

    // The email/IP combination counts per-account; an IP that hammers many accounts
    // is limited separately at FLOWFI_LOGIN_MAX_FAILURES * 2.
    $remaining = 0;
    if ((int)$emailRow['failures'] >= $max && $emailRow['first_at'] !== null) {
        $remaining = max($remaining, ((int)$emailRow['first_at'] + $window * 60) - time());
    }
    if ((int)$ipRow['failures'] >= $max * 2 && $ipRow['first_at'] !== null) {
        $remaining = max($remaining, ((int)$ipRow['first_at'] + $window * 60) - time());
    }
    return max(0, (int)$remaining);
}

function flowfi_login_record_attempt(PDO $db, string $email, string $ip, bool $success): void
{
    try {
        $statement = $db->prepare(
            'INSERT INTO login_attempts (email, ip_address, success) VALUES (?, ?, ?)'
        );
        $statement->execute([substr($email, 0, 254), substr($ip, 0, 45), $success ? 1 : 0]);
        if ($success) {
            $db->prepare('DELETE FROM login_attempts WHERE email = ? AND success = 0')->execute([substr($email, 0, 254)]);
        }
    } catch (Throwable $exception) {
        error_log('FlowFi login attempt record failed: ' . $exception->getMessage());
    }
}
