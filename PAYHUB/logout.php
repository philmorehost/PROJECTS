<?php
// php-version/logout.php
require_once __DIR__ . '/includes/functions.php';

if (isset($_SESSION['user_id'])) {
    log_security_event('logout', 'User signed out.', 'info', (int)$_SESSION['user_id']);
}
invalidate_current_session();
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'] ?? '/',
        $params['domain'] ?? '',
        (bool)($params['secure'] ?? false),
        (bool)($params['httponly'] ?? true)
    );
}
@session_destroy();
header("Location: login.php");
exit;
