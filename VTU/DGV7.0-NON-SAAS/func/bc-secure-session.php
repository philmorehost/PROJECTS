<?php
/** Must run before session_start; do not trust arbitrary forwarded-protocol headers. */

if (!function_exists('bc_session_extract_dir')) {
    function bc_session_extract_dir($save_path) {
        $raw = trim((string)$save_path);
        if ($raw === '') return '';
        $semi = strrpos($raw, ';');
        if ($semi !== false) {
            $raw = substr($raw, $semi + 1);
        }
        return rtrim(trim($raw), "/\\");
    }
}

if (!function_exists('bc_session_dir_usable')) {
    function bc_session_dir_usable($dir) {
        return $dir !== '' && @is_dir($dir) && @is_writable($dir);
    }
}

if (!function_exists('bc_session_fallback_dir')) {
    function bc_session_fallback_dir() {
        $tag = substr(hash('sha256', __DIR__), 0, 16);
        $candidates = array();

        $sys_tmp = @sys_get_temp_dir();
        if (is_string($sys_tmp) && trim($sys_tmp) !== '') {
            $candidates[] = rtrim($sys_tmp, "/\\") . DIRECTORY_SEPARATOR . 'bc_sess_' . $tag;
        }
        $candidates[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'sessions';

        foreach ($candidates as $index => $dir) {
            if (!@is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            if (@is_dir($dir)) {
                @chmod($dir, 0700);
                // If inside webroot fallback, enforce deny-all guard files.
                if ($index > 0) {
                    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
                    if (!@is_file($ht)) {
                        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
                    }
                    $idx = $dir . DIRECTORY_SEPARATOR . 'index.php';
                    if (!@is_file($idx)) {
                        @file_put_contents($idx, "<?php http_response_code(403); exit;\n");
                    }
                }
                if (@is_writable($dir)) {
                    return $dir;
                }
            }
        }
        return '';
    }
}

function bc_secure_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) return true;
    if (PHP_SAPI !== 'cli' && headers_sent()) return false;

    if (PHP_SAPI !== 'cli') {
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        session_set_cookie_params(array('lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'));
    }

    $handler = strtolower((string)@ini_get('session.save_handler'));
    $used_fallback = false;
    if ($handler === '' || $handler === 'files') {
        $configured_dir = bc_session_extract_dir(@session_save_path());
        if (!bc_session_dir_usable($configured_dir)) {
            $fallback = bc_session_fallback_dir();
            if ($fallback !== '') {
                @session_save_path($fallback);
                $used_fallback = true;
            }
        }
    }

    $started = false;
    set_error_handler(function ($severity) {
        return ($severity === E_WARNING || $severity === E_NOTICE);
    });
    try {
        $started = @session_start();
        if (!$started && ($handler === '' || $handler === 'files') && !$used_fallback) {
            $fallback = bc_session_fallback_dir();
            if ($fallback !== '') {
                @session_save_path($fallback);
                $started = @session_start();
            }
        }
    } finally {
        restore_error_handler();
    }

    return (bool)$started;
}
