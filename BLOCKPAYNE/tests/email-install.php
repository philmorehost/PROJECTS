<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\AuthController;
use App\Http\Controllers\InstallController;
use App\Services\AccountSecurity;
use App\Services\LicenseService;
use App\Services\NotificationService;
use App\Support\Database;
use App\Support\Env;
use App\Support\Settings;

$passed = 0;
$failed = 0;
function email_install_assert(string $name, bool $condition): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . " [email-install] {$name}\n";
    $condition ? $passed++ : $failed++;
}

Env::setRuntime('DB_CONNECTION', 'pglite');
Env::setRuntime('DB_DATABASE', 'memory://');
Env::setRuntime('BP_PREBOUND_PDO', '1');
$pdo = new PDO('pgsql:memory://', 'postgres', 'postgres', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Database::setConnection($pdo);
$lastCode = '';
NotificationService::setImmediateTransport(static function (string $to, string $subject, string $body) use (&$lastCode): bool {
    if (preg_match('/\b([0-9]{6})\b/', $body, $match)) {
        $lastCode = $match[1];
    }
    return true;
});
LicenseService::setTransport(static fn(string $key, string $domain): array => [
    'code' => 200,
    'body' => $key === 'EMAIL-SETUP-KEY' && $domain === 'email.example.com'
        ? '{"status":1}' : '{"status":0}',
    'error' => '',
]);
$_SERVER['HTTP_HOST'] = 'email.example.com';
$_SERVER['REMOTE_ADDR'] = '198.51.100.14';
$_SESSION = [];
@unlink(BP_STORAGE . '/installed');
$install = new InstallController();
$install->clearInstallState();
$s1 = $install->submitStage(1, ['license_key' => 'EMAIL-SETUP-KEY', 'license_domain' => 'email.example.com']);
$token = (string) ($s1['setup_token'] ?? '');
$_SERVER['HTTP_HOST'] = 'www.email.example.com';
$s2 = $install->submitStage(2, ['_setup_token' => $token, 'db_driver' => 'pglite', 'db_database' => 'memory://']);
email_install_assert('Email-OTP installer reaches administrator setup with a verified proof and canonical www host',
    $s1['ok'] && $s2['ok'] && $install->currentStage($token) === 3
    && bp_abs_url('api/webhooks/payhub') === 'https://www.email.example.com/api/webhooks/payhub');

$_SESSION = [];
$unauthorized = $install->sendAdminEmailCode(null, 'owner@email.example.com', 'security@email.example.com');
$sent = $install->sendAdminEmailCode($token, 'owner@email.example.com', 'security@email.example.com');
email_install_assert('Only the installer token holder can send administrator OTP', !$unauthorized['ok'] && $sent['ok'] && strlen($lastCode) === 6 && !isset($sent['code']));

$form = [
    '_setup_token' => $token,
    'site_title' => 'BlockPayne',
    'admin_name' => 'Email Administrator',
    'admin_email' => 'owner@email.example.com',
    'admin_password' => 'AdminPassword567!',
    'admin_pin' => '493851',
    'admin_pin_confirm' => '493851',
    'mfa_method' => 'email',
    'mail_from_address' => 'security@email.example.com',
    'security_code' => $lastCode,
];
$wrongRecipient = $install->submitStage(3, array_merge($form, ['admin_email' => 'attacker@example.com']));
$wrongCode = $install->submitStage(3, array_merge($form, ['security_code' => $lastCode === '000000' ? '999999' : '000000']));
email_install_assert('Setup code is recipient-bound and fails closed on incorrect codes', !$wrongRecipient['ok'] && !$wrongCode['ok'] && !bp_installed());
$finished = $install->submitStage(3, $form);
$admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch();
$record = is_array($admin) ? AccountSecurity::record((int) $admin['id']) : null;
email_install_assert('Email-OTP setup saves hashed PIN, verified email, sender, and install lock',
    $finished['ok'] && bp_installed() && is_array($record)
    && $record['mfa_method'] === 'email' && !empty($record['email_verified_at'])
    && empty($record['totp_secret']) && password_verify('493851', $record['pin_hash'])
    && Settings::get('mail_from_address') === 'security@email.example.com');

$_SESSION = [];
$auth = new AuthController();
$login = $auth->login(['email' => 'owner@email.example.com', 'password' => 'AdminPassword567!']);
email_install_assert('Admin password prompts email OTP instead of granting dashboard access',
    $login['ok'] && empty($_SESSION['bp_user_id']) && !empty($_SESSION['bp_pending_user_id']));
$verified = $auth->verifyLogin('493851', $lastCode);
email_install_assert('Admin PIN plus fresh login email code grant a short step-up',
    $verified['ok'] && (int) ($_SESSION['bp_user_id'] ?? 0) === (int) $admin['id']
    && AccountSecurity::isUnlocked($admin));

echo sprintf("\nEmail Installer Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed) { exit(1); }
