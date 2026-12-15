<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\BruteForceProtection;
use App\Services\AccountSecurity;
use App\Services\LicenseService;
use App\Services\NotificationService;
use App\Support\Database;
use App\Support\DynamicBrand;
use App\Support\Env;
use App\Support\Security;
use App\Support\Settings;

/**
 * Manages the 4-Stage Dynamic Web Installer:
 * Stage 1: System Requirements & License Manager Verification (manager.pmhserver.name.ng)
 * Stage 2: Database Connection, .env Auto-Writer & Schema Migrations
 * Stage 3: Super Admin Account & Dynamic First-Letter SVG Branding
 * Stage 4: Completion Lockfile (`storage/installed`) & Cron Instructions
 *
 * Persists stage progress in BOTH `$_SESSION` AND `storage/install-state.json` (mode 0600).
 * A random setup token binds disk state to the installer even if cPanel drops the session cookie;
 * unrelated visitors cannot access database or administrator setup.
 */
final class InstallController
{
    private const STATE_FILE = BP_STORAGE . '/install-state.json';

    /**
     * Evaluate server requirements for Stage 1.
     *
     * @return array{all_passed:bool,checks:list<array{label:string,required:string,current:string,passed:bool,advisory?:bool}>}
     */
    public function checkRequirements(): array
    {
        $hasTransport = LicenseService::hasCustomTransport();
        $testDatabase = Env::get('BP_PREBOUND_PDO', '0') === '1' && Env::get('DB_CONNECTION') === 'pglite';
        $phpOk = version_compare(PHP_VERSION, '8.2.0', '>=');
        // Payment initialization, node receipts and callbacks require cURL in production.
        // A stream can verify the license alone but would leave the gateway inoperable.
        $canHttps = extension_loaded('curl') || ($testDatabase && $hasTransport);

        $checks = [
            [
                'label'    => 'PHP Runtime Version',
                'required' => '>= 8.2.0',
                'current'  => PHP_VERSION,
                'passed'   => $phpOk,
            ],
            [
                'label'    => 'BCMath Extension (secp256k1 ECC)',
                'required' => 'Enabled',
                'current'  => extension_loaded('bcmath') ? 'Enabled' : 'Missing',
                'passed'   => extension_loaded('bcmath'),
            ],
            [
                'label'    => 'PDO Database Layer',
                'required' => 'Enabled',
                'current'  => extension_loaded('pdo') ? 'Enabled' : 'Missing',
                'passed'   => extension_loaded('pdo'),
            ],
            [
                'label'    => 'PDO MySQL Driver',
                'required' => 'Enabled',
                'current'  => extension_loaded('pdo_mysql') ? 'Enabled' : ($testDatabase ? 'Test Database Only' : 'Missing'),
                'passed'   => extension_loaded('pdo_mysql') || $testDatabase,
            ],
            [
                'label'    => 'Image Inspection (KYC)',
                'required' => 'Enabled',
                'current'  => function_exists('getimagesizefromstring') ? 'Enabled' : 'Missing',
                'passed'   => function_exists('getimagesizefromstring'),
            ],
            [
                'label'    => 'OpenSSL Extension',
                'required' => 'Enabled',
                'current'  => extension_loaded('openssl') ? 'Enabled' : ($testDatabase && $hasTransport ? 'Test Crypto Shim Only' : 'Missing'),
                'passed'   => extension_loaded('openssl') || ($testDatabase && $hasTransport),
            ],
            [
                'label'    => 'cURL / HTTPS Transport',
                'required' => 'cURL Enabled',
                'current'  => extension_loaded('curl') ? 'cURL Enabled' : ($canHttps ? 'Test Transport Only' : 'Missing'),
                'passed'   => $canHttps,
            ],
            [
                'label'    => 'Mbstring Support',
                'required' => 'Enabled',
                'current'  => extension_loaded('mbstring') ? 'Enabled' : 'Polyfill Active',
                'passed'   => extension_loaded('mbstring') || function_exists('mb_substr'),
            ],
            [
                'label'    => 'Redis Extension (Optional Cache)',
                'required' => 'Optional (File Cache Fallback)',
                'current'  => extension_loaded('redis') ? 'Enabled' : 'File Cache Active',
                'passed'   => true,
                'advisory' => !extension_loaded('redis'),
            ],
            [
                'label'    => 'Storage Directory Writable',
                'required' => 'Writable',
                'current'  => is_writable(BP_STORAGE) ? 'Writable' : 'Read-Only',
                'passed'   => is_writable(BP_STORAGE),
            ],
        ];

        $allPassed = true;
        foreach ($checks as $c) {
            if (!$c['passed']) {
                $allPassed = false;
                break;
            }
        }

        return [
            'all_passed' => $allPassed,
            'checks'     => $checks,
        ];
    }

    /**
     * Return the setup token only when it matches the private on-disk state.
     * A URL token is used on PRG redirects because cPanel proxies can lose PHP sessions.
     */
    public function setupToken(?string $provided = null): string
    {
        Security::startSession();
        $disk = $this->readStateFile();
        $hash = $disk['token_hash'] ?? null;
        if (!is_string($hash)) {
            return '';
        }
        foreach ([$provided, $_SESSION['bp_install_token'] ?? null] as $candidate) {
            if (is_string($candidate) && preg_match('/\A[a-f0-9]{64}\z/D', $candidate)
                && hash_equals($hash, hash('sha256', $candidate))) {
                return $candidate;
            }
        }
        return '';
    }

    /**
     * Read persisted stage only for the person who verified the license.
     * Session state is a convenience; the private disk state is authoritative.
     */
    public function currentStage(?string $providedToken = null): int
    {
        $token = $this->setupToken($providedToken);
        if ($token === '') {
            return 1;
        }

        $disk = $this->readStateFile();
        $stage = max(1, min(4, (int) ($disk['stage'] ?? 1)));

        // Guard against stale Stage >= 2 if license.php was removed
        if ($stage >= 2 && $stage < 4 && !is_file(BP_STORAGE . '/license.php')) {
            $this->clearInstallState();
            return 1;
        }

        $_SESSION['bp_install_stage'] = $stage;
        $_SESSION['bp_install_token'] = $token;
        return $stage;
    }

    /**
     * Consume any one-time flash message stored during a PRG redirect.
     */
    public function pullFlashMessage(?string $providedToken = null): ?string
    {
        if ($this->currentStage($providedToken) < 2) {
            return null;
        }
        $msg = null;
        if (!empty($_SESSION['bp_install_flash'])) {
            $msg = (string) $_SESSION['bp_install_flash'];
            unset($_SESSION['bp_install_flash']);
        }
        $disk = $this->readStateFile();
        if (!empty($disk['flash'])) {
            $msg = $msg ?? (string) $disk['flash'];
            $disk['flash'] = null;
            $this->writeStateFile($disk);
        }
        return $msg;
    }

    public function resetToStage(int $targetStage, ?string $providedToken = null): void
    {
        $clamped = max(1, min(3, $targetStage));
        if ($clamped < $this->currentStage($providedToken)) {
            $this->saveStageState($clamped, null);
        }
    }

    public function clearInstallState(): void
    {
        Security::startSession();
        unset($_SESSION['bp_install_stage'], $_SESSION['bp_install_flash'], $_SESSION['bp_install_token'], $_SESSION['bp_install_domain']);
        @unlink(self::STATE_FILE);
    }

    /** Authenticator seed belongs to this verified setup, never to an unrelated visitor. */
    public function adminTotpSecret(?string $token = null): string
    {
        if ($this->currentStage($token) !== 3) {
            return '';
        }
        $disk = $this->readStateFile();
        if (is_string($disk['admin_totp_secret'] ?? null) && strlen($disk['admin_totp_secret']) === 32
            && time() - (int) ($disk['admin_totp_at'] ?? 0) < 600) {
            return $disk['admin_totp_secret'];
        }
        $disk['admin_totp_secret'] = AccountSecurity::newTotpSecret();
        $disk['admin_totp_at'] = time();
        $this->writeStateFile($disk);
        return $disk['admin_totp_secret'];
    }

    /** @return array{ok:bool,stage:int,message?:string,error?:string} */
    public function sendAdminEmailCode(?string $token, string $email, string $from): array
    {
        if ($this->currentStage($token) !== 3 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'stage' => 3, 'error' => 'Enter a valid administrator and sender email address.'];
        }
        $disk = $this->readStateFile();
        $sentAt = (int) ($disk['admin_otp_at'] ?? 0);
        if (time() - $sentAt < 45) {
            return ['ok' => false, 'stage' => 3, 'error' => 'Please wait 45 seconds before requesting another code.'];
        }
        $window = (int) ($disk['admin_otp_hour'] ?? 0);
        $count = time() - $window < 3600 ? (int) ($disk['admin_otp_count'] ?? 0) : 0;
        if ($count >= 6) {
            return ['ok' => false, 'stage' => 3, 'error' => 'Too many email codes requested. Try again later.'];
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $body = "An administrator setup requires verification.\n\nEnter this verification code on the challenge page to continue:\n{$code}\n\nThis code expires in 5 minutes.\nIf you did not request this code, you can safely ignore this email.";
        if (!NotificationService::sendImmediate($email, 'Your administrator verification code', $body, $from)) {
            return ['ok' => false, 'stage' => 3, 'error' => 'Email could not be sent. Check cPanel mail settings or choose Google Authenticator instead.'];
        }
        $disk['admin_otp_email'] = strtolower(trim($email));
        $disk['admin_otp_hash'] = password_hash($code, PASSWORD_DEFAULT);
        $disk['admin_otp_at'] = time();
        $disk['admin_otp_attempts'] = 0;
        $disk['admin_otp_hour'] = $count === 0 ? time() : $window;
        $disk['admin_otp_count'] = $count + 1;
        $this->writeStateFile($disk);
        return ['ok' => true, 'stage' => 3, 'message' => 'A one-time code was sent to your administrator email.'];
    }

    /**
     * Handle POST submission for Stages 1..3 and return state array.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,stage:int,error?:string,message?:string,setup_token?:string}
     */
    public function submitStage(int $stage, array $input): array
    {
        Security::startSession();

        if ($stage === 1) {
            $reqs = $this->checkRequirements();
            if (!$reqs['all_passed']) {
                return ['ok' => false, 'stage' => 1, 'error' => 'Please resolve all failed server requirement checks before continuing.'];
            }

            $licenseKey = trim((string) ($input['license_key'] ?? ''));
            $detectedHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $submittedDomain = trim((string) ($input['license_domain'] ?? ''));
            $targetHost = $submittedDomain !== '' ? $submittedDomain : $detectedHost;

            $licSvc = new LicenseService();
            $res = $licSvc->verifyKeyOnline($licenseKey, $targetHost);

            if (!$res['valid']) {
                return ['ok' => false, 'stage' => 1, 'error' => $res['message']];
            }

            $licSvc->saveLicense($licenseKey, $res['domain']);
            if (!is_file(BP_STORAGE . '/license.php')) {
                return [
                    'ok'    => false,
                    'stage' => 1,
                    'error' => 'License verified, but could not write storage/license.php. Ensure storage/ has 0755/0775 permissions.',
                ];
            }

            $msg = 'License verified for ' . $res['domain'] . '. Connect your MySQL database below.';
            $token = bin2hex(random_bytes(32));
            $this->saveStageState(2, $msg, $res['domain'], $token);
            if ($this->setupToken($token) === '') {
                return ['ok' => false, 'stage' => 1, 'error' => 'Could not save setup progress in storage/install-state.json. Check storage/ permissions and retry.'];
            }
            return ['ok' => true, 'stage' => 2, 'message' => $msg, 'setup_token' => $token];
        }

        if ($stage === 2) {
            $submittedToken = is_string($input['_setup_token'] ?? null) ? $input['_setup_token'] : null;
            if ($this->currentStage($submittedToken) < 2) {
                return ['ok' => false, 'stage' => 1, 'error' => 'Complete Stage 1 license verification first.'];
            }

            $driver = strtolower(trim((string) ($input['db_driver'] ?? 'mysql')));
            if ($driver !== 'mysql' && !($driver === 'pglite' && Env::get('BP_PREBOUND_PDO', '0') === '1')) {
                return ['ok' => false, 'stage' => 2, 'error' => 'The web installer requires a MySQL database.'];
            }

            $host = trim((string) ($input['db_host'] ?? 'localhost'));
            $port = trim((string) ($input['db_port'] ?? '3306'));
            $database = trim((string) ($input['db_database'] ?? ''));
            $username = trim((string) ($input['db_username'] ?? ''));
            $password = (string) ($input['db_password'] ?? '');

            if ($driver === 'mysql' && ($host === '' || $database === '' || $username === '')) {
                return ['ok' => false, 'stage' => 2, 'error' => 'Database host, database name, and username are required.'];
            }

            try {
                if ($driver === 'pglite' && Env::get('BP_PREBOUND_PDO', '0') === '1') {
                    $pdo = Database::connection();
                } else {
                    // On cPanel, if 127.0.0.1 TCP socket fails because MySQL listens only on unix socket, auto-try localhost
                    try {
                        $pdo = Database::testCredentials([
                            'driver'   => $driver,
                            'host'     => $host,
                            'port'     => $port,
                            'database' => $database ?: '/tmp/blockpayne_pglite',
                            'username' => $username,
                            'password' => $password,
                        ]);
                    } catch (\Throwable $firstErr) {
                        if ($driver === 'mysql' && $host === '127.0.0.1') {
                            $host = 'localhost';
                            $pdo = Database::testCredentials([
                                'driver'   => $driver,
                                'host'     => $host,
                                'port'     => $port,
                                'database' => $database,
                                'username' => $username,
                                'password' => $password,
                            ]);
                        } else {
                            throw $firstErr;
                        }
                    }
                    Database::setConnection($pdo);
                }

                $license = @include BP_STORAGE . '/license.php';
                $licensedDomain = is_array($license)
                    ? LicenseService::normalizeDomain((string) ($license['domain'] ?? '')) : '';
                if ($licensedDomain === '') {
                    throw new \RuntimeException('Verified installation domain is unavailable; restart license verification.');
                }
                // Preserve a legitimate www vhost only when it resolves to the
                // same license-verified domain; never accept arbitrary Host/ports.
                $requestHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
                $publicDomain = str_starts_with($requestHost, 'www.') && !str_contains($requestHost, ':')
                    && LicenseService::normalizeDomain($requestHost) === $licensedDomain
                    ? $requestHost : $licensedDomain;
                $appOrigin = ($licensedDomain === 'localhost' ? 'http' : 'https') . '://' . $publicDomain;
                $envPairs = [
                    'APP_NAME'      => 'BlockPayne',
                    'APP_ENV'       => 'production',
                    'APP_URL'       => $appOrigin . bp_base_path() . '/',
                    'DB_CONNECTION' => $driver,
                    'DB_HOST'       => $host,
                    'DB_PORT'       => $port,
                    'DB_DATABASE'   => $database ?: '/tmp/blockpayne_pglite',
                    'DB_USERNAME'   => $username,
                    'DB_PASSWORD'   => $password,
                ];

                if (!Env::write(BP_ROOT . '/.env', $envPairs)) {
                    return ['ok' => false, 'stage' => 2, 'error' => 'Could not write .env configuration file in root directory. Check folder permissions.'];
                }

                Database::migrate($pdo);
                $msg = 'Database connected and all tables migrated successfully.';
                $this->saveStageState(3, $msg);
                return ['ok' => true, 'stage' => 3, 'message' => $msg];
            } catch (\Throwable $e) {
                return ['ok' => false, 'stage' => 2, 'error' => 'Database error: ' . $e->getMessage()];
            }
        }

        if ($stage === 3) {
            $submittedToken = is_string($input['_setup_token'] ?? null) ? $input['_setup_token'] : null;
            $authorizedStage = $this->currentStage($submittedToken);
            if ($authorizedStage < 3) {
                return ['ok' => false, 'stage' => $authorizedStage, 'error' => 'Complete Stage 2 database setup first.'];
            }

            $siteTitle  = trim((string) ($input['site_title'] ?? 'BlockPayne'));
            $brandColor = DynamicBrand::accentColor((string) ($input['brand_color'] ?? '#10b981'));
            $feePercent = (float) ($input['gateway_fee_percent'] ?? 0.5);
            $adminName  = trim((string) ($input['admin_name'] ?? ''));
            $adminEmail = strtolower(trim((string) ($input['admin_email'] ?? '')));
            $adminPass  = (string) ($input['admin_password'] ?? '');
            $adminPin   = (string) ($input['admin_pin'] ?? '');
            $mfaMethod  = (string) ($input['mfa_method'] ?? 'totp');
            $mfaCode    = (string) ($input['security_code'] ?? '');
            $mailFrom   = strtolower(trim((string) ($input['mail_from_address'] ?? '')));

            if ($siteTitle === '' || mb_strlen($siteTitle) > 60) {
                return ['ok' => false, 'stage' => 3, 'error' => 'Enter a site title (1–60 characters).'];
            }
            if ($adminName === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'stage' => 3, 'error' => 'Enter a valid administrator name and email address.'];
            }
            if (strlen($adminPass) < 12) {
                return ['ok' => false, 'stage' => 3, 'error' => 'Administrator password must be at least 12 characters.'];
            }
            if (!AccountSecurity::validPin($adminPin) || $adminPin !== (string) ($input['admin_pin_confirm'] ?? '')) {
                return ['ok' => false, 'stage' => 3, 'error' => 'Choose and confirm a non-trivial 6–12 digit security PIN.'];
            }
            if (!in_array($mfaMethod, ['email', 'totp'], true)) {
                return ['ok' => false, 'stage' => 3, 'error' => 'Choose email OTP or Google Authenticator.'];
            }
            if (!filter_var($mailFrom, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'stage' => 3, 'error' => 'Configure a valid cPanel sender email for merchant verification and security codes.'];
            }
            $totpSecret = null;
            $totpStep = 0;
            if ($mfaMethod === 'totp') {
                $totpSecret = $this->adminTotpSecret($submittedToken);
                $totpStep = AccountSecurity::matchingTotpStep($totpSecret, $mfaCode) ?? 0;
                if ($totpSecret === '' || $totpStep === 0) {
                    return ['ok' => false, 'stage' => 3, 'error' => 'Enter the current six-digit code from your authenticator app.'];
                }
            } else {
                $disk = $this->readStateFile();
                $otpValid = strtolower((string) ($disk['admin_otp_email'] ?? '')) === $adminEmail
                    && time() - (int) ($disk['admin_otp_at'] ?? 0) <= 300
                    && (int) ($disk['admin_otp_attempts'] ?? 0) < 5
                    && preg_match('/\A[0-9]{6}\z/D', $mfaCode)
                    && password_verify($mfaCode, (string) ($disk['admin_otp_hash'] ?? ''));
                if (!$otpValid) {
                    $disk['admin_otp_attempts'] = (int) ($disk['admin_otp_attempts'] ?? 0) + 1;
                    $this->writeStateFile($disk);
                    return ['ok' => false, 'stage' => 3, 'error' => 'Invalid or expired administrator email code. Request a fresh code.'];
                }
            }
            $feePercent = max(0.0, min(15.0, $feePercent));

            try {
                $pdo = Database::connection();
                Settings::setMany([
                    'site_title'          => $siteTitle,
                    'brand_color'         => $brandColor,
                    'gateway_fee_percent' => number_format($feePercent, 2, '.', ''),
                    'admin_alert_email'   => $adminEmail,
                    'mail_from_name'      => $siteTitle . ' Security',
                    'mail_from_address'   => $mailFrom,
                    'kyc_enabled'         => !empty($input['kyc_enabled']) ? '1' : '0',
                ]);

                // Generate and cache dynamic First-Letter SVG favicon
                $svg = DynamicBrand::faviconSvg($siteTitle, $brandColor);
                @file_put_contents(BP_STORAGE . '/cache/favicon.svg', $svg);

                // Create or update primary Super Admin account
                $apiKey = 'bp_live_' . bin2hex(random_bytes(20));
                $whSecret = 'whsec_' . bin2hex(random_bytes(18));
                $hashed = Security::hashPassword($adminPass);

                $existingStmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
                $existingStmt->execute([$adminEmail]);
                $existingId = $existingStmt->fetchColumn();

                if ($existingId) {
                    $uStmt = $pdo->prepare("UPDATE users SET name = ?, password = ?, role = 'admin', status = 'active', updated_at = ? WHERE id = ?");
                    $uStmt->execute([$adminName, $hashed, bp_now(), (int) $existingId]);
                    $adminId = (int) $existingId;
                } else {
                    $ins = $pdo->prepare(
                        'INSERT INTO users (name, email, password, role, status, enable_login_notifications, api_key, webhook_secret, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $ins->execute([
                        $adminName,
                        $adminEmail,
                        $hashed,
                        'admin',
                        'active',
                        Database::boolVal(true, $pdo),
                        $apiKey,
                        $whSecret,
                        bp_now(),
                        bp_now(),
                    ]);
                    $adminId = (int) $pdo->lastInsertId();
                }

                AccountSecurity::storeEnrollment($adminId, $adminPin, $mfaMethod, $totpSecret, $mfaMethod === 'email', $totpStep);

                Database::upsert(
                    'merchant_balances',
                    [
                        'user_id'    => $adminId,
                        'currency'   => 'USD',
                        'balance'    => '100.00000000',
                        'updated_at' => bp_now(),
                    ],
                    ['user_id', 'currency'],
                    ['balance', 'updated_at'],
                    $pdo
                );

                // Whitelist installer's IP with King Crown green status immediately so owner isn't locked out
                BruteForceProtection::whitelistIp(Security::clientIp(), 'Primary Administrator Installation IP');
                BruteForceProtection::logEvent(
                    Security::clientIp(),
                    $adminEmail,
                    'whitelisted_success',
                    'Super Admin created & IP whitelisted during installation',
                    Security::clientCountry() ?: null,
                    true,
                    5
                );

                // Write installation lockfile (`storage/installed`)
                $lockPayload = json_encode([
                    'installed_at' => gmdate('c'),
                    'version'      => BP_VERSION,
                    'site_title'   => $siteTitle,
                ], JSON_PRETTY_PRINT);
                $written = is_string($lockPayload)
                    ? @file_put_contents(BP_STORAGE . '/installed', $lockPayload, LOCK_EX) : false;
                if (!is_string($lockPayload) || $written !== strlen($lockPayload)) {
                    @unlink(BP_STORAGE . '/installed');
                    return ['ok' => false, 'stage' => 3, 'error' => 'Could not write the installation lockfile in storage/. Check folder permissions and retry.'];
                }
                @chmod(BP_STORAGE . '/installed', 0600);

                Env::write(BP_ROOT . '/.env', ['APP_NAME' => $siteTitle]);

                $_SESSION['bp_user_id'] = $adminId;
                AccountSecurity::markUnlocked($adminId);
                $this->saveStageState(4, 'Installation complete!');

                return ['ok' => true, 'stage' => 4, 'message' => 'Installation complete!'];
            } catch (\Throwable $e) {
                return ['ok' => false, 'stage' => 3, 'error' => 'Setup error: ' . $e->getMessage()];
            }
        }

        return ['ok' => false, 'stage' => $this->currentStage(), 'error' => 'Invalid installation stage.'];
    }

    private function saveStageState(int $stage, ?string $flashMessage, ?string $domain = null, ?string $token = null): void
    {
        Security::startSession();
        $_SESSION['bp_install_stage'] = $stage;
        if ($flashMessage !== null) {
            $_SESSION['bp_install_flash'] = $flashMessage;
        }
        if ($domain !== null) {
            $_SESSION['bp_install_domain'] = $domain;
        }
        if ($token !== null) {
            $_SESSION['bp_install_token'] = $token;
        }

        $prev = $token !== null ? [] : $this->readStateFile();
        $this->writeStateFile(array_merge($prev, [
            'stage'      => $stage,
            'domain'     => $domain ?? ($prev['domain'] ?? null),
            'flash'      => $flashMessage,
            'token_hash' => $token !== null ? hash('sha256', $token) : ($prev['token_hash'] ?? null),
            'updated_at' => time(),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function readStateFile(): array
    {
        if (!is_file(self::STATE_FILE)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents(self::STATE_FILE), true);
        if (!is_array($data)) {
            return [];
        }
        // Expire abandoned setup state files after 2 hours
        if (isset($data['updated_at']) && (time() - (int) $data['updated_at']) > 7200) {
            @unlink(self::STATE_FILE);
            return [];
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeStateFile(array $data): void
    {
        @file_put_contents(self::STATE_FILE, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
        @chmod(self::STATE_FILE, 0600);
    }
}
