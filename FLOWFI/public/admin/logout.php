<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';
flowfi_admin_require_https();
flowfi_start_session();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$providedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
$expectedToken = (string)($_SESSION['flowfi_csrf'] ?? '');
if ($providedToken === '' || $expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    http_response_code(419);
    exit('Your session expired. Refresh and try again.');
}

$_SESSION = [];
session_regenerate_id(true);
session_destroy();
header('Location: /admin/login.php');
exit;
