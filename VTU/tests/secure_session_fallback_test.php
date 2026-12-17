<?php
/**
 * Regression test: cPanel / CloudLinux alt-php83 missing session.save_path fallback
 * for func/bc-secure-session.php across DGV7.0-SAAS and DGV7.0-NON-SAAS.
 */

$saasFile = __DIR__ . '/../DGV7.0-SAAS/func/bc-secure-session.php';
$nonSaasFile = __DIR__ . '/../DGV7.0-NON-SAAS/func/bc-secure-session.php';
$saasInstaller = __DIR__ . '/../DGV7.0-SAAS/install/index.php';
$nonSaasInstaller = __DIR__ . '/../DGV7.0-NON-SAAS/install.php';

assert(is_file($saasFile) && is_file($nonSaasFile), 'bc-secure-session.php must exist in both editions');
assert(file_get_contents($saasFile) === file_get_contents($nonSaasFile), 'SAAS and NON-SAAS bc-secure-session.php must stay byte-identical');
assert(strpos(file_get_contents($saasInstaller), 'bc_secure_session_start()') !== false, 'SAAS installer must use bc_secure_session_start()');
assert(strpos(file_get_contents($nonSaasInstaller), 'bc_secure_session_start()') !== false, 'NON-SAAS installer must use bc_secure_session_start()');

require_once $saasFile;

// 1. Directory extraction with and without N; / N;MODE; prefixes
assert(bc_session_extract_dir('/var/cpanel/php/sessions/alt-php83') === '/var/cpanel/php/sessions/alt-php83', 'plain path');
assert(bc_session_extract_dir('2;/var/cpanel/php/sessions/alt-php83/') === '/var/cpanel/php/sessions/alt-php83', 'N;path');
assert(bc_session_extract_dir('2;0600;/var/cpanel/php/sessions/alt-php83') === '/var/cpanel/php/sessions/alt-php83', 'N;MODE;path');
assert(bc_session_extract_dir('') === '', 'empty path');

// 2. Fallback behavior when session.save_path points to non-existent cPanel alt-php83 path
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$warnings = array();
set_error_handler(function ($severity, $message) use (&$warnings) {
    $warnings[] = $severity . ': ' . $message;
    return true;
});

@ini_set('session.save_handler', 'files');
session_save_path('/var/cpanel/php/sessions/alt-php83');

$ok = bc_secure_session_start();
restore_error_handler();

assert($ok === true, 'bc_secure_session_start() must succeed when /var/cpanel/php/sessions/alt-php83 is missing');
assert(count($warnings) === 0, 'bc_secure_session_start() must emit zero warnings, got: ' . implode('; ', $warnings));
assert(session_status() === PHP_SESSION_ACTIVE, 'session must be active');
assert(session_save_path() !== '/var/cpanel/php/sessions/alt-php83', 'session_save_path must fall back to writable directory');
assert(is_dir(session_save_path()) && is_writable(session_save_path()), 'fallback session_save_path must exist and be writable');

$_SESSION['bc_session_smoke'] = 'ok_alt_php83';
assert($_SESSION['bc_session_smoke'] === 'ok_alt_php83', 'session read/write must succeed');
session_write_close();

// 3. Preserve healthy configured writable session.save_path
$healthyDir = rtrim(sys_get_temp_dir(), "/\\") . '/bc_healthy_sess_' . getmypid();
@mkdir($healthyDir, 0700, true);
session_save_path($healthyDir);
$warningsHealthy = array();
set_error_handler(function ($severity, $message) use (&$warningsHealthy) {
    $warningsHealthy[] = $severity . ': ' . $message;
    return true;
});
$okHealthy = bc_secure_session_start();
restore_error_handler();
assert($okHealthy === true, 'healthy save_path must start session');
assert(count($warningsHealthy) === 0, 'healthy save_path must emit zero warnings');
assert(bc_session_extract_dir(session_save_path()) === $healthyDir, 'healthy save_path must be preserved unchanged');
session_write_close();
@rmdir($healthyDir);

echo "PASS: secure_session_fallback_test\n";
