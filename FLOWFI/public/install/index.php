<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';

if (
    flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true' &&
    strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
) {
    $_SERVER['HTTPS'] = 'on';
}
flowfi_start_session();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

$installation = flowfi_installation_state();
$showCompletion = !empty($_SESSION['flowfi_install_complete_display']);
if ($installation['state'] === 'installed' && !$showCompletion) {
    header('Location: /admin/login.php');
    exit;
}

$errors = [];
$requirements = flowfi_installer_requirements();
$requirementsPassed = count(array_filter($requirements, static fn(array $item): bool => !$item['passed'])) === 0;
$currentDomain = flowfi_installer_current_domain() ?? '';
if (!isset($_SESSION['flowfi_installer']) || !is_array($_SESSION['flowfi_installer'])) {
    $_SESSION['flowfi_installer'] = ['stage' => 1];
}
$installerState = &$_SESSION['flowfi_installer'];
$installerState['stage'] = max(1, min(4, (int)($installerState['stage'] ?? 1)));
$stage = $installerState['stage'];
$notice = $installation['state'] === 'unavailable' && $stage > 2
    ? $installation['message']
    : null;
$csrfToken = (string)($_SESSION['flowfi_install_csrf'] ?? '');
if ($csrfToken === '') {
    $csrfToken = bin2hex(random_bytes(32));
    $_SESSION['flowfi_install_csrf'] = $csrfToken;
}
$submittedEmail = '';
$databaseForm = [
    'host' => (string)flowfi_env('DB_HOST', '127.0.0.1'),
    'port' => (string)flowfi_env('DB_PORT', '3306'),
    'name' => (string)flowfi_env('DB_NAME', ''),
    'user' => (string)flowfi_env('DB_USER', ''),
];

$requestIsLocal = in_array($currentDomain, ['localhost', '127.0.0.1', '::1'], true);
$developmentMode = strtolower((string)flowfi_env('APP_ENV', 'production')) === 'development';
$httpsRequired = !$requestIsLocal && !$developmentMode;
if ($httpsRequired && !flowfi_installer_is_https()) {
    http_response_code(403);
    $notice = 'Run the installer over HTTPS. Configure the trusted HTTPS proxy setting only when your proxy overwrites the forwarded protocol and direct app access is blocked.';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !($httpsRequired && !flowfi_installer_is_https())) {
    $providedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
    if ($providedToken === '' || !hash_equals($csrfToken, $providedToken)) {
        http_response_code(419);
        $errors[] = 'Your installer session expired. Refresh the page and try again.';
    } else {
        $postedStage = filter_var($_POST['stage'] ?? null, FILTER_VALIDATE_INT);
        if ($postedStage !== $stage) {
            http_response_code(409);
            $errors[] = 'The installer step changed. Refresh the page and continue from the current step.';
        } elseif ($stage === 1) {
            if (!$requirementsPassed) {
                $errors[] = 'Install the required PHP version/extensions and make the private configuration writable before continuing.';
            } else {
                $licenseKey = is_string($_POST['license_key'] ?? null) ? trim((string)$_POST['license_key']) : '';
                $domainInput = is_string($_POST['domain'] ?? null) ? trim((string)$_POST['domain']) : '';
                $domain = flowfi_normalize_license_domain($domainInput);
                if ($licenseKey === '' || strlen($licenseKey) > 255 || preg_match('/[\x00-\x1F\x7F]/', $licenseKey)) {
                    $errors[] = 'Enter a valid license key.';
                } elseif ($domain === null) {
                    $errors[] = 'Enter a valid domain name without a scheme or path.';
                } elseif (!$requestIsLocal && $domain !== $currentDomain) {
                    $errors[] = 'The licensed domain must match the hostname serving this installer.';
                } else {
                    $licenseResult = flowfi_license_api_check($licenseKey, $domain);
                    if ($licenseResult['status'] !== 'valid') {
                        http_response_code($licenseResult['status'] === 'invalid' ? 403 : 503);
                        $errors[] = $licenseResult['message'];
                    } else {
                        $installerState['license_domain'] = $domain;
                        $installerState['license_key'] = $licenseKey;
                        $installerState['stage'] = 2;
                        session_regenerate_id(true);
                        $_SESSION['flowfi_install_csrf'] = bin2hex(random_bytes(32));
                        header('Location: /install/?stage=2');
                        exit;
                    }
                }
            }
        } elseif ($stage === 2) {
            $databaseForm = [
                'host' => is_string($_POST['db_host'] ?? null) ? trim((string)$_POST['db_host']) : '',
                'port' => is_string($_POST['db_port'] ?? null) ? trim((string)$_POST['db_port']) : '',
                'name' => is_string($_POST['db_name'] ?? null) ? trim((string)$_POST['db_name']) : '',
                'user' => is_string($_POST['db_user'] ?? null) ? trim((string)$_POST['db_user']) : '',
                'password' => is_string($_POST['db_password'] ?? null) ? (string)$_POST['db_password'] : '',
            ];
            if (empty($installerState['license_key']) || empty($installerState['license_domain'])) {
                $installerState['stage'] = 1;
                $errors[] = 'Verify the license before configuring the database.';
            } elseif (!$requirementsPassed) {
                $errors[] = 'Resolve the requirements shown in Stage 1 before installing the schema.';
            } else {
                try {
                    $environmentUpdates = flowfi_installer_environment_updates(
                        $databaseForm,
                        (string)$installerState['license_domain']
                    );
                    foreach ($environmentUpdates as $name => $value) {
                        $serverValue = flowfi_process_environment_value($name);
                        if ($serverValue !== null && $serverValue !== (string)$value) {
                            throw new InvalidArgumentException(
                                'The server-level ' . $name . ' variable overrides the installer. Update it to match the database settings.'
                            );
                        }
                    }

                    $db = flowfi_installer_connect_database($databaseForm);
                    $notice = null;
                    flowfi_installer_install_schema($db);
                    flowfi_installer_write_environment($environmentUpdates);
                    flowfi_save_settings($db, [
                        'lm_api_key' => (string)$installerState['license_key'],
                        'license_domain' => (string)$installerState['license_domain'],
                        'license_status' => 'valid',
                        'license_checked_at' => gmdate('Y-m-d H:i:s'),
                        'license_message' => 'License is valid.',
                        'installation_complete' => '0',
                        'schema_version' => (string)FLOWFI_SCHEMA_VERSION,
                    ]);
                    unset($installerState['license_key']);
                    $installerState['stage'] = 3;
                    $_SESSION['flowfi_install_csrf'] = bin2hex(random_bytes(32));
                    session_regenerate_id(true);
                    header('Location: /install/?stage=3');
                    exit;
                } catch (Throwable $exception) {
                    error_log('FlowFi installer database stage failed: ' . $exception->getMessage());
                    $errors[] = $exception instanceof InvalidArgumentException
                        ? $exception->getMessage()
                        : 'The database could not be configured. Check the credentials, ensure the database already exists, and verify that the account can create tables.';
                }
            }
        } elseif ($stage === 3) {
            $emailInput = is_string($_POST['admin_email'] ?? null) ? strtolower(trim((string)$_POST['admin_email'])) : '';
            $password = is_string($_POST['admin_password'] ?? null) ? (string)$_POST['admin_password'] : '';
            $passwordConfirmation = is_string($_POST['admin_password_confirmation'] ?? null)
                ? (string)$_POST['admin_password_confirmation']
                : '';
            $submittedEmail = $emailInput;

            if (!filter_var($emailInput, FILTER_VALIDATE_EMAIL) || strlen($emailInput) > 254) {
                $errors[] = 'Enter a valid administrator email address.';
            } elseif (
                preg_match_all('/./us', $password) < 12 ||
                strlen($password) > 1024 ||
                str_contains($password, "\0")
            ) {
                $errors[] = 'Choose a password with at least 12 characters.';
            } elseif (!hash_equals($password, $passwordConfirmation)) {
                $errors[] = 'The password confirmation does not match.';
            } else {
                try {
                    $db = flowfi_db(false);
                    $licenseKey = flowfi_setting($db, 'lm_api_key') ?? '';
                    $licenseDomain = flowfi_setting($db, 'license_domain') ?? '';
                    $configuredHost = parse_url((string)flowfi_env('APP_BASE_URL', ''), PHP_URL_HOST);
                    if (is_string($configuredHost)) {
                        $licenseDomain = flowfi_normalize_license_domain($configuredHost) ?? $licenseDomain;
                    }
                    $licenseResult = flowfi_license_api_check($licenseKey, $licenseDomain);
                    if ($licenseResult['status'] !== 'valid') {
                        if ($licenseResult['status'] === 'invalid') {
                            flowfi_save_settings($db, [
                                'license_domain' => $licenseDomain,
                                'license_status' => 'invalid',
                                'license_checked_at' => gmdate('Y-m-d H:i:s'),
                                'license_message' => $licenseResult['message'],
                            ]);
                        }
                        http_response_code($licenseResult['status'] === 'invalid' ? 403 : 503);
                        $errors[] = $licenseResult['message'];
                    } else {
                        $db->beginTransaction();
                        $installationComplete = $db->prepare(
                            'SELECT setting_value FROM app_settings WHERE setting_key = ? FOR UPDATE'
                        );
                        $installationComplete->execute(['installation_complete']);
                        if ($installationComplete->fetchColumn() === '1') {
                            throw new RuntimeException('This installation is already complete. Sign in instead.');
                        }
                        $existingAdmin = $db->query('SELECT id FROM admins LIMIT 1 FOR UPDATE')->fetch();
                        if ($existingAdmin) {
                            throw new RuntimeException('An administrator already exists. Sign in instead.');
                        }

                        $insertAdmin = $db->prepare(
                            'INSERT INTO admins (email, password_hash) VALUES (?, ?)'
                        );
                        $insertAdmin->execute([$emailInput, password_hash($password, PASSWORD_DEFAULT)]);
                        $adminId = (int)$db->lastInsertId();
                        $db->prepare('UPDATE admins SET is_super = 1 WHERE id = ?')->execute([$adminId]);
                        $businessName = trim((string)flowfi_env('FLOWFI_HOTSPOT_NAME', ''));
                        if ($businessName === '') {
                            $businessName = 'FlowFi';
                        }
                        $businessId = flowfi_ensure_default_tenant($db, $businessName);
                        if ($businessName !== 'FlowFi') {
                            // Schema seed uses a placeholder name; align the starter business with the configured hotspot name.
                            $db->prepare("UPDATE businesses SET name = ? WHERE id = ? AND slug = 'default' AND name = 'FlowFi'")
                                ->execute([substr($businessName, 0, 100), $businessId]);
                            $db->prepare("UPDATE business_settings SET setting_value = ? WHERE business_id = ? AND setting_key = 'site_title' AND setting_value = 'FlowFi'")
                                ->execute([substr($businessName, 0, 60), $businessId]);
                        }
                        $db->prepare("INSERT INTO admin_businesses (admin_id, business_id, role) VALUES (?, ?, 'owner') ON DUPLICATE KEY UPDATE role = 'owner'")
                            ->execute([$adminId, $businessId]);
                        flowfi_save_settings($db, [
                            'installation_complete' => '1',
                            'license_domain' => $licenseDomain,
                            'license_status' => 'valid',
                            'license_checked_at' => gmdate('Y-m-d H:i:s'),
                            'license_message' => $licenseResult['message'],
                        ]);
                        $db->commit();

                        $installerState['admin_email'] = $emailInput;
                        $installerState['stage'] = 4;
                        $_SESSION['flowfi_install_complete_display'] = true;
                        $_SESSION['flowfi_install_csrf'] = bin2hex(random_bytes(32));
                        session_regenerate_id(true);
                        header('Location: /install/?stage=4');
                        exit;
                    }
                } catch (Throwable $exception) {
                    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
                        $db->rollBack();
                    }
                    error_log('FlowFi installer administrator stage failed: ' . $exception->getMessage());
                    $errors[] = $exception instanceof RuntimeException
                        ? $exception->getMessage()
                        : 'The administrator account could not be created. Please try again.';
                }
            }
        }
    }
}

if ($stage === 4 && empty($_SESSION['flowfi_install_complete_display'])) {
    header('Location: /admin/login.php');
    exit;
}
if ($stage === 3 && $installation['state'] === 'installed' && !$showCompletion) {
    header('Location: /admin/login.php');
    exit;
}

$hotspotName = trim((string)flowfi_env('FLOWFI_HOTSPOT_NAME', 'FlowFi'));
if ($hotspotName === '') {
    $hotspotName = 'FlowFi';
}
$stepNames = ['Welcome & license', 'Database', 'Admin account', 'Complete'];
$adminEmail = (string)($installerState['admin_email'] ?? $submittedEmail);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7fb">
    <title>FlowFi installer — <?= flowfi_h($hotspotName) ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/flowfi-mark.svg">
    <link rel="stylesheet" href="/assets/css/main.css">
    <link rel="stylesheet" href="/assets/css/installer.css">
</head>
<body>
    <header class="site-header">
        <nav class="installer-nav page-shell" aria-label="Installer">
            <a class="brand installer-brand" href="/" aria-label="<?= flowfi_h($hotspotName) ?> home">
                <img src="/assets/images/flowfi-mark.svg" width="36" height="36" alt="">
                <span class="brand-name"><?= flowfi_h($hotspotName) ?></span>
            </a>
            <span class="installer-label">Secure setup</span>
        </nav>
    </header>

    <main class="installer-shell page-shell">
        <section class="installer-heading">
            <span class="section-kicker">FLOWFI SETUP</span>
            <h1><?= $stage === 4 ? 'You’re all set.' : 'A few steps to get started.' ?></h1>
            <p><?= $stage === 4 ? 'Your site is installed, licensed, and ready for its first administrator sign-in.' : 'We’ll check your server, connect your database, and create your administrator account.' ?></p>
        </section>

        <?php if ($stage < 4): ?>
            <ol class="installer-progress" aria-label="Installation progress">
                <?php foreach ($stepNames as $index => $stepName): ?>
                    <?php $stepNumber = $index + 1; ?>
                    <li class="<?= $stepNumber < $stage ? 'is-complete' : ($stepNumber === $stage ? 'is-current' : '') ?>">
                        <span class="progress-number"><?= $stepNumber < $stage ? '✓' : $stepNumber ?></span>
                        <span class="progress-name"><?= flowfi_h($stepName) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>

        <?php if ($notice !== null): ?>
            <div class="installer-alert" role="status"><?= flowfi_h($notice) ?></div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="installer-alert installer-alert-error" role="alert">
                <?php foreach ($errors as $error): ?><p><?= flowfi_h($error) ?></p><?php endforeach; ?>
            </div>
        <?php endif; ?>

        <section class="installer-card">
            <?php if ($stage === 1): ?>
                <div class="stage-heading">
                    <span class="stage-index">01</span>
                    <div><h2>Welcome to FlowFi</h2><p>Confirm this server can run FlowFi and verify your domain license.</p></div>
                </div>
                <div class="requirements">
                    <h3>Server requirements</h3>
                    <ul>
                        <?php foreach ($requirements as $requirement): ?>
                            <li class="<?= $requirement['passed'] ? 'requirement-ok' : 'requirement-failed' ?>">
                                <span aria-hidden="true"><?= $requirement['passed'] ? '✓' : '!' ?></span>
                                <span><strong><?= flowfi_h($requirement['name']) ?></strong><small><?= flowfi_h($requirement['detail']) ?></small></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <form method="post" class="installer-form">
                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrfToken) ?>">
                    <input type="hidden" name="stage" value="1">
                    <label for="license-key">License Manager license key</label>
                    <input id="license-key" name="license_key" type="password" autocomplete="off" required maxlength="255" placeholder="Enter your license key" <?= $requirementsPassed ? '' : 'disabled' ?>>
                    <label for="license-domain">Licensed domain</label>
                    <input id="license-domain" name="domain" type="text" inputmode="url" autocomplete="url" required maxlength="253" value="<?= flowfi_h($currentDomain) ?>" placeholder="example.com" <?= $requirementsPassed ? '' : 'disabled' ?>>
                    <p class="form-hint">Use this site's hostname only—no scheme or path. The key is verified on this server and held temporarily in your secure setup session; it is saved to the database after the database and schema step.</p>
                    <button class="button button-dark installer-submit" type="submit" <?= $requirementsPassed ? '' : 'disabled' ?>>Verify license & continue <span aria-hidden="true">→</span></button>
                </form>
                <div class="license-links">
                    <a href="https://manager.pmhserver.name.ng/api-docs.php" target="_blank" rel="noopener noreferrer">License API documentation ↗</a>
                    <a href="https://manager.pmhserver.name.ng/order.php" target="_blank" rel="noopener noreferrer">Get a license ↗</a>
                </div>
            <?php elseif ($stage === 2): ?>
                <div class="stage-heading">
                    <span class="stage-index">02</span>
                    <div><h2>Connect your database</h2><p>Choose an existing MySQL database. The installer will add FlowFi’s tables and starter plans without deleting existing data, then save your verified license key in that database.</p></div>
                </div>
                <form method="post" class="installer-form">
                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrfToken) ?>">
                    <input type="hidden" name="stage" value="2">
                    <div class="form-grid">
                        <div><label for="db-host">Database host</label><input id="db-host" name="db_host" required maxlength="255" value="<?= flowfi_h($databaseForm['host']) ?>" autocomplete="off" placeholder="127.0.0.1"></div>
                        <div><label for="db-port">Port</label><input id="db-port" name="db_port" type="number" min="1" max="65535" required value="<?= flowfi_h($databaseForm['port']) ?>" inputmode="numeric"></div>
                        <div><label for="db-name">Database name</label><input id="db-name" name="db_name" required maxlength="64" pattern="[A-Za-z0-9_]+" value="<?= flowfi_h($databaseForm['name']) ?>" autocomplete="off" placeholder="flowfi"></div>
                        <div><label for="db-user">Database username</label><input id="db-user" name="db_user" required maxlength="128" value="<?= flowfi_h($databaseForm['user']) ?>" autocomplete="username"></div>
                    </div>
                    <label for="db-password">Database password</label>
                    <input id="db-password" name="db_password" type="password" maxlength="1024" autocomplete="new-password">
                    <p class="form-hint">The database must already exist and this account must be able to create and update tables. Credentials are saved in the private `.env` file, outside `public/`.</p>
                    <button class="button button-dark installer-submit" type="submit">Test connection & install schema <span aria-hidden="true">→</span></button>
                </form>
            <?php elseif ($stage === 3): ?>
                <div class="stage-heading">
                    <span class="stage-index">03</span>
                    <div><h2>Create your administrator</h2><p>Use a unique email and a strong password. The password is stored as a one-way hash.</p></div>
                </div>
                <form method="post" class="installer-form">
                    <input type="hidden" name="csrf_token" value="<?= flowfi_h($csrfToken) ?>">
                    <input type="hidden" name="stage" value="3">
                    <label for="admin-email">Administrator email</label>
                    <input id="admin-email" name="admin_email" type="email" required maxlength="254" value="<?= flowfi_h($submittedEmail) ?>" autocomplete="email">
                    <label for="admin-password">Password</label>
                    <input id="admin-password" name="admin_password" type="password" required minlength="12" maxlength="1024" autocomplete="new-password">
                    <label for="admin-password-confirmation">Confirm password</label>
                    <input id="admin-password-confirmation" name="admin_password_confirmation" type="password" required minlength="12" maxlength="1024" autocomplete="new-password">
                    <p class="form-hint">Use at least 12 characters. This account can sign in to the FlowFi admin area.</p>
                    <button class="button button-dark installer-submit" type="submit">Create admin & finish setup <span aria-hidden="true">→</span></button>
                </form>
            <?php else: ?>
                <div class="completion-mark" aria-hidden="true">✓</div>
                <div class="completion-copy">
                    <h2>Congratulations, <?= flowfi_h($adminEmail) ?>.</h2>
                    <p>FlowFi is installed and the license key is saved in your database. Keep your database and private `.env` configuration when updating the site files; the installer will not ask for the license key again.</p>
                </div>
                <ol class="completion-steps">
                    <li><span>1</span><div><strong>Sign in as administrator</strong><small>Use the email and password you created at <code>/admin/login.php</code>.</small></div></li>
                    <li><span>2</span><div><strong>Review the router and AP checklists</strong><small>Choose the hardware you use and follow its guide. A compatible adapter is still required for live enforcement.</small></div></li>
                    <li><span>3</span><div><strong>Configure your payment and hotspot settings</strong><small>Add provider credentials in Admin → Settings, verify your plans, and test with provider sandbox keys.</small></div></li>
                </ol>
                <a class="button button-dark installer-submit" href="/admin/login.php">Sign in to FlowFi admin <span aria-hidden="true">→</span></a>
            <?php endif; ?>
        </section>
        <p class="installer-footnote">License checks use the License Manager API over HTTPS. The last valid result is cached briefly to avoid locking out a site during a short network interruption.</p>
    </main>
    <script src="/assets/js/installer.js" defer></script>
</body>
</html>
