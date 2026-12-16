<?php
/**
 * DGV6.90 — PHP 8.3 Compatibility Shim & Security Hardening
 * Included by bc-config.php before any other library.
 *
 * This version is optimized for maximum compatibility (PHP 7.0+).
 */

if (defined('BC_PHP_COMPAT_LOADED')) return;
define('BC_PHP_COMPAT_LOADED', true);

// ── Environment detection ──────────────────────────────────────────────────────
$_bc_app_env = strtolower((string)(getenv('APP_ENV') ?: 'production'));
$_bc_is_dev  = ($_bc_app_env === 'development' || $_bc_app_env === 'dev');

// ── Error display: Temporary Diagnostic Mode (Disable after fixing) ───────────
$_bc_show_diagnostics = true;
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors', $_bc_show_diagnostics ? '1' : '0');
ini_set('display_startup_errors', $_bc_show_diagnostics ? '1' : '0');

// ── Log errors to file ────────────────────────────────────────────────────────
$_bc_log_dir = dirname(__DIR__) . '/logs';
if (!is_dir($_bc_log_dir)) {
    @mkdir($_bc_log_dir, 0750, true);
    @file_put_contents($_bc_log_dir . '/.htaccess', "Order deny,allow\nDeny from all\n");
}
ini_set('log_errors', '1');
ini_set('error_log', $_bc_log_dir . '/php_errors.log');

// ── Custom error handler (Legacy-Safe) ────────────────────────────────────────
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    if (!(error_reporting() & $errno)) return false;

    $level = 'INFO';
    if ($errno & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) {
        $level = 'FATAL';
    } elseif ($errno & (E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING)) {
        $level = 'WARNING';
    } elseif ($errno & E_NOTICE) {
        $level = 'NOTICE';
    }

    $short_file = str_replace(dirname(__DIR__), '', $errfile);
    error_log("[DGV-$level] $errstr in $short_file:$errline");
    return false;
});

// ── Custom exception handler (Legacy-Safe) ────────────────────────────────────
set_exception_handler(function ($e) use ($_bc_show_diagnostics) {
    $short_file = str_replace(dirname(__DIR__), '', $e->getFile());
    $log_msg = '[DGV-EXCEPTION] ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $short_file . ':' . $e->getLine();
    error_log($log_msg);
    @file_put_contents(dirname(__DIR__) . '/logs/php_errors.log', '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $log_msg . "\n", FILE_APPEND | LOCK_EX);

    // Detect if client expects JSON or if it's an API route
    $is_json_route = false;
    if (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        $is_json_route = true;
    } elseif (isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
        $is_json_route = true;
    } elseif (isset($_SERVER['HTTP_X_APP_SOURCE']) && !empty($_SERVER['HTTP_X_APP_SOURCE'])) {
        $is_json_route = true;
    } elseif (isset($_SERVER['REQUEST_URI']) && (
        stripos($_SERVER['REQUEST_URI'], '/api/') !== false ||
        stripos($_SERVER['REQUEST_URI'], 'ai-handler') !== false ||
        stripos($_SERVER['REQUEST_URI'], 'api-handler') !== false ||
        stripos($_SERVER['REQUEST_URI'], '-ajax') !== false ||
        stripos($_SERVER['REQUEST_URI'], '-json') !== false
    )) {
        $is_json_route = true;
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: ' . ($is_json_route ? 'application/json' : 'text/html') . '; charset=utf-8');
    }

    if (!defined('CRON_CLI')) {
        if ($is_json_route) {
            $payload = [
                'status'  => 'error',
                'code'    => 'SYSTEM_ERROR',
                'message' => 'System error occurred. Please try again.'
            ];
            if ($_bc_show_diagnostics) {
                $payload['debug'] = [
                    'type' => get_class($e),
                    'error' => $e->getMessage(),
                    'file' => $short_file,
                    'line' => (int)$e->getLine(),
                    'trace' => array_slice(explode("\n", str_replace(dirname(__DIR__), '', $e->getTraceAsString())), 0, 10),
                ];
            }
            echo json_encode($payload);
        } else {
            $diag_html = '';
            if ($_bc_show_diagnostics) {
                $trace_lines = array_slice(explode("\n", str_replace(dirname(__DIR__), '', $e->getTraceAsString())), 0, 12);
                $diag_html = '<div style="margin-top:20px;text-align:left;background:#0f172a;color:#f8fafc;padding:16px;border-radius:10px;font-family:monospace;font-size:12px;overflow:auto;max-height:360px;white-space:pre-wrap;word-break:break-word;">'
                    . '<strong style="color:#fca5a5;">' . htmlspecialchars(get_class($e) . ': ' . $e->getMessage(), ENT_QUOTES, 'UTF-8') . "</strong>\n"
                    . '<span style="color:#93c5fd;">Location: ' . htmlspecialchars($short_file . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8') . "</span>\n\n"
                    . htmlspecialchars(implode("\n", $trace_lines), ENT_QUOTES, 'UTF-8')
                    . '</div>';
            }
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>System Error</title>'
                . '<style>body{font-family:sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px;background:#f8fafc}'
                . '.card{text-align:center;padding:32px;background:#fff;border-radius:16px;box-shadow:0 4px 24px rgba(0,0,0,.08);max-width:720px;width:100%}'
                . 'h2{color:#dc2626;margin-bottom:8px}p{color:#6b7280;margin:0}</style></head>'
                . '<body><div class="card"><h2>Something went wrong</h2>'
                . '<p>The system encountered an error. Our team has been notified.</p>'
                . $diag_html
                . '<p style="margin-top:16px"><a href="javascript:history.back()" style="color:#3b82f6">← Go Back</a></p>'
                . '</div></body></html>';
        }
    }
    exit(1);
});

// ── Fatal shutdown handler (prevents 0-byte blank pages on E_ERROR / timeouts) ─
register_shutdown_function(function () use ($_bc_show_diagnostics) {
    $err = error_get_last();
    if (!$err) return;
    $fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    if (!($err['type'] & $fatal_types)) return;

    $short_file = str_replace(dirname(__DIR__), '', (string)($err['file'] ?? ''));
    $log_msg = '[DGV-FATAL-SHUTDOWN] ' . ($err['message'] ?? 'Fatal error') . ' in ' . $short_file . ':' . (int)($err['line'] ?? 0);
    error_log($log_msg);
    @file_put_contents(dirname(__DIR__) . '/logs/php_errors.log', '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $log_msg . "\n", FILE_APPEND | LOCK_EX);

    if (defined('CRON_CLI')) return;
    if (headers_sent()) {
        if ($_bc_show_diagnostics) {
            echo '<div style="margin:16px;padding:16px;background:#0f172a;color:#f8fafc;border-radius:10px;font-family:monospace;font-size:12px;white-space:pre-wrap;word-break:break-word;">'
                . '<strong style="color:#fca5a5;">FATAL: ' . htmlspecialchars((string)($err['message'] ?? 'Fatal error'), ENT_QUOTES, 'UTF-8') . '</strong><br>'
                . '<span style="color:#93c5fd;">Location: ' . htmlspecialchars($short_file . ':' . (int)($err['line'] ?? 0), ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div>';
        }
        return;
    }

    $is_json_route = false;
    if (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        $is_json_route = true;
    } elseif (isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
        $is_json_route = true;
    } elseif (isset($_SERVER['HTTP_X_APP_SOURCE']) && !empty($_SERVER['HTTP_X_APP_SOURCE'])) {
        $is_json_route = true;
    } elseif (isset($_SERVER['REQUEST_URI']) && (
        stripos($_SERVER['REQUEST_URI'], '/api/') !== false ||
        stripos($_SERVER['REQUEST_URI'], 'transaction-details') !== false ||
        stripos($_SERVER['REQUEST_URI'], 'ai-handler') !== false ||
        stripos($_SERVER['REQUEST_URI'], 'api-handler') !== false ||
        stripos($_SERVER['REQUEST_URI'], '-ajax') !== false ||
        stripos($_SERVER['REQUEST_URI'], '-json') !== false
    )) {
        $is_json_route = true;
    }

    http_response_code(500);
    header('Content-Type: ' . ($is_json_route ? 'application/json' : 'text/html') . '; charset=utf-8');
    if ($is_json_route) {
        $payload = [
            'status'  => 'error',
            'code'    => 'SYSTEM_ERROR',
            'message' => 'System error occurred. Please try again.'
        ];
        if ($_bc_show_diagnostics) {
            $payload['debug'] = [
                'type' => 'FATAL',
                'error' => (string)($err['message'] ?? 'Fatal error'),
                'file' => $short_file,
                'line' => (int)($err['line'] ?? 0),
            ];
        }
        echo json_encode($payload);
    } else {
        $diag_html = '';
        if ($_bc_show_diagnostics) {
            $diag_html = '<div style="margin-top:20px;text-align:left;background:#0f172a;color:#f8fafc;padding:16px;border-radius:10px;font-family:monospace;font-size:12px;overflow:auto;max-height:360px;white-space:pre-wrap;word-break:break-word;">'
                . '<strong style="color:#fca5a5;">FATAL: ' . htmlspecialchars((string)($err['message'] ?? 'Fatal error'), ENT_QUOTES, 'UTF-8') . "</strong>\n"
                . '<span style="color:#93c5fd;">Location: ' . htmlspecialchars($short_file . ':' . (int)($err['line'] ?? 0), ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div>';
        }
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>System Error</title>'
            . '<style>body{font-family:sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:16px;background:#f8fafc}'
            . '.card{text-align:center;padding:32px;background:#fff;border-radius:16px;box-shadow:0 4px 24px rgba(0,0,0,.08);max-width:720px;width:100%}'
            . 'h2{color:#dc2626;margin-bottom:8px}p{color:#6b7280;margin:0}</style></head>'
            . '<body><div class="card"><h2>Something went wrong</h2>'
            . '<p>The system encountered an error. Our team has been notified.</p>'
            . $diag_html
            . '<p style="margin-top:16px"><a href="javascript:history.back()" style="color:#3b82f6">← Go Back</a></p>'
            . '</div></body></html>';
    }
});

// ── Session security & 72-Hour Lifetime (Legacy-Safe Compatibility) ────────────
$lifetime = 259200; // 72 hours in seconds
$path = '/';
$domain = '';
$secure = true; // Production sessions require HTTPS, including behind a trusted TLS proxy.
$httponly = true;

// Ensure server does not collect/expire session files early
@ini_set('session.gc_maxlifetime', $lifetime);
@ini_set('session.cookie_lifetime', $lifetime);

if (PHP_SESSION_NONE === session_status()) {
    if (version_compare(PHP_VERSION, '7.3.0', '>=')) {
        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => $httponly,
            'samesite' => 'Lax'
        ]);
    } else {
        session_set_cookie_params($lifetime, $path, $domain, $secure, $httponly);
    }
} else if (PHP_SESSION_ACTIVE === session_status()) {
    // If the session was already started (e.g. at line 1 of files before including config),
    // manually update the session cookie to be persistent for 72 hours instead of session-only.
    $name = session_name();
    $id = session_id();
    if (version_compare(PHP_VERSION, '7.3.0', '>=')) {
        @setcookie($name, $id, [
            'expires' => time() + $lifetime,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httponly' => $httponly,
            'samesite' => 'Lax'
        ]);
    } else {
        @setcookie($name, $id, time() + $lifetime, $path, $domain, $secure, $httponly);
    }
}

// ── PHP 8.0 polyfills ────────────────────────────────────────────────────────
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle) {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle) {
        return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
    }
}

// ── Secure headers ────────────────────────────────────────────────────────────
if (!headers_sent() && !defined('CRON_CLI')) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('Permissions-Policy: camera=(self), microphone=(self), clipboard-write=(self "https://merchant.payhub.com.ng" "https://checkout.paystack.com" "https://checkout.flutterwave.com")');
    @header_remove('X-Powered-By');
}
