<?php
declare(strict_types=1);

function flowfi_installation_state(): array
{
    try {
        $db = flowfi_db(false);
    } catch (Throwable $exception) {
        return [
            'state' => 'unavailable',
            'message' => 'No configured database connection is available yet. Enter database details in the installer to continue.',
        ];
    }

    try {
        $complete = flowfi_setting($db, 'installation_complete') === '1';
        return ['state' => $complete ? 'installed' : 'not_installed'];
    } catch (PDOException $exception) {
        $sqlState = (string)$exception->getCode();
        $driverCode = (int)($exception->errorInfo[1] ?? 0);
        if ($sqlState === '42S02' || $driverCode === 1146) {
            return ['state' => 'not_installed'];
        }
        return [
            'state' => 'unavailable',
            'message' => 'The installation status could not be read from the database.',
        ];
    }
}

function flowfi_installer_requirements(): array
{
    $applicationRoot = dirname(__DIR__, 2);
    $environmentPath = $applicationRoot . '/.env';
    $environmentWritable = is_file($environmentPath)
        ? is_writable($environmentPath)
        : is_writable($applicationRoot);

    return [
        ['name' => 'PHP 8.2 or newer', 'passed' => PHP_VERSION_ID >= 80200, 'detail' => PHP_VERSION],
        ['name' => 'PDO and PDO MySQL', 'passed' => extension_loaded('pdo') && extension_loaded('pdo_mysql'), 'detail' => extension_loaded('pdo_mysql') ? 'Available' : 'PDO MySQL is required'],
        ['name' => 'cURL', 'passed' => extension_loaded('curl'), 'detail' => extension_loaded('curl') ? 'Available' : 'Required to verify your license'],
        ['name' => 'JSON', 'passed' => extension_loaded('json'), 'detail' => extension_loaded('json') ? 'Available' : 'Required by the application'],
        ['name' => 'Private configuration writable', 'passed' => $environmentWritable, 'detail' => $environmentWritable ? 'The installer can save database settings outside public/' : 'Make the application root writable during setup'],
    ];
}

function flowfi_installer_is_https(): bool
{
    $directHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    $trustedProxy = flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true'
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    return $directHttps || $trustedProxy;
}

function flowfi_installer_current_domain(): ?string
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (
        flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true' &&
        !empty($_SERVER['HTTP_X_FORWARDED_HOST'])
    ) {
        $forwardedHosts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_HOST']);
        $host = trim($forwardedHosts[0]);
    }

    return flowfi_normalize_license_domain($host);
}

function flowfi_installer_environment_updates(array $database, string $domain): array
{
    $isDevelopment = strtolower((string)flowfi_env('APP_ENV', 'production')) === 'development';
    $scheme = flowfi_installer_is_https() || !$isDevelopment ? 'https' : 'http';
    $currentDomain = flowfi_installer_current_domain();
    $host = $domain;
    if ($currentDomain !== null && hash_equals($currentDomain, $domain)) {
        $requestHost = (string)($_SERVER['HTTP_HOST'] ?? '');
        if (
            flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true'
            && !empty($_SERVER['HTTP_X_FORWARDED_HOST'])
        ) {
            $forwardedHosts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_HOST']);
            $requestHost = trim($forwardedHosts[0]);
        }
        $parts = parse_url('https://' . $requestHost);
        if (is_array($parts) && isset($parts['port'])) {
            $host .= ':' . $parts['port'];
        }
    }

    return [
        'APP_BASE_URL' => $scheme . '://' . $host,
        'DB_HOST' => $database['host'],
        'DB_PORT' => (string)$database['port'],
        'DB_NAME' => $database['name'],
        'DB_USER' => $database['user'],
        'DB_PASSWORD' => $database['password'],
    ];
}

function flowfi_installer_connect_database(array $database): PDO
{
    $host = trim((string)($database['host'] ?? ''));
    $name = trim((string)($database['name'] ?? ''));
    $user = trim((string)($database['user'] ?? ''));
    $password = (string)($database['password'] ?? '');
    $port = filter_var($database['port'] ?? null, FILTER_VALIDATE_INT);

    if (
        $host === '' || strlen($host) > 255 ||
        preg_match('/[\x00-\x20;\/]/', $host) ||
        !preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) ||
        $user === '' || strlen($user) > 128 ||
        preg_match('/[\x00\r\n]/', $user) ||
        preg_match('/[\x00\r\n]/', $password) ||
        strlen($password) > 1024 ||
        $port === false || $port < 1 || $port > 65535
    ) {
        throw new InvalidArgumentException('Enter a valid database host, port, name, username, and password.');
    }

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
    return new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function flowfi_installer_write_environment(array $updates): void
{
    $applicationRoot = dirname(__DIR__, 2);
    $environmentPath = $applicationRoot . '/.env';
    $sourcePath = is_file($environmentPath)
        ? $environmentPath
        : $applicationRoot . '/.env.example';
    $lines = is_file($sourcePath) ? file($sourcePath, FILE_IGNORE_NEW_LINES) : [];
    if ($lines === false) {
        throw new RuntimeException('The existing environment configuration could not be read.');
    }

    foreach ($updates as $name => $value) {
        $serverValue = flowfi_process_environment_value($name);
        if ($serverValue !== null && $serverValue !== (string)$value) {
            throw new InvalidArgumentException(
                'The server-level ' . $name . ' variable overrides the installer. Update it to match the database settings.'
            );
        }
    }

    $written = [];
    $output = [];
    foreach ($lines as $line) {
        if (preg_match('/^([A-Z][A-Z0-9_]*)=/', $line, $matches)) {
            $name = $matches[1];
            if (array_key_exists($name, $updates)) {
                if (!isset($written[$name])) {
                    $output[] = $name . '=' . json_encode(
                        (string)$updates[$name],
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    );
                    $written[$name] = true;
                }
                continue;
            }
        }
        $output[] = $line;
    }

    foreach ($updates as $name => $value) {
        if (!isset($written[$name])) {
            $output[] = $name . '=' . json_encode(
                (string)$value,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
        }
    }

    $contents = implode(PHP_EOL, $output) . PHP_EOL;
    $temporaryPath = tempnam($applicationRoot, '.flowfi-env-');
    if ($temporaryPath === false) {
        throw new RuntimeException('The private environment file could not be created.');
    }

    $bytes = file_put_contents($temporaryPath, $contents, LOCK_EX);
    if ($bytes === false || $bytes !== strlen($contents)) {
        @unlink($temporaryPath);
        throw new RuntimeException('The private environment file could not be written.');
    }
    @chmod($temporaryPath, 0600);

    if (!@rename($temporaryPath, $environmentPath)) {
        $bytes = file_put_contents($environmentPath, $contents, LOCK_EX);
        @unlink($temporaryPath);
        if ($bytes === false || $bytes !== strlen($contents)) {
            throw new RuntimeException('The private environment file could not be saved.');
        }
    }
    @chmod($environmentPath, 0600);
}

/**
 * Splits a SQL script into statements on semicolons that are outside quoted
 * strings and comments, so seed data containing ';' imports correctly.
 */
function flowfi_installer_split_sql(string $sql): array
{
    $statements = [];
    $current = '';
    $length = strlen($sql);
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($char === "\n") {
                $inLineComment = false;
                $current .= $char;
            }
            continue;
        }
        if ($inBlockComment) {
            if ($char === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }
        if ($inSingle || $inDouble || $inBacktick) {
            $current .= $char;
            if ($char === '\\' && ($inSingle || $inDouble)) {
                if ($next !== '') {
                    $current .= $next;
                    $i++;
                }
                continue;
            }
            if ($inSingle && $char === "'") {
                if ($next === "'") {
                    $current .= $next;
                    $i++;
                } else {
                    $inSingle = false;
                }
            } elseif ($inDouble && $char === '"') {
                $inDouble = false;
            } elseif ($inBacktick && $char === '`') {
                $inBacktick = false;
            }
            continue;
        }

        if ($char === '-' && $next === '-' ) {
            $inLineComment = true;
            $i++;
            continue;
        }
        if ($char === '#') {
            $inLineComment = true;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $inBlockComment = true;
            $i++;
            continue;
        }
        if ($char === "'") {
            $inSingle = true;
            $current .= $char;
            continue;
        }
        if ($char === '"') {
            $inDouble = true;
            $current .= $char;
            continue;
        }
        if ($char === '`') {
            $inBacktick = true;
            $current .= $char;
            continue;
        }
        if ($char === ';') {
            $statement = trim($current);
            if ($statement !== '') {
                $statements[] = $statement;
            }
            $current = '';
            continue;
        }
        $current .= $char;
    }
    $statement = trim($current);
    if ($statement !== '') {
        $statements[] = $statement;
    }
    return $statements;
}

function flowfi_installer_install_schema(PDO $db): void
{
    $schemaPath = dirname(__DIR__, 2) . '/database/schema.sql';
    $schema = file_get_contents($schemaPath);
    if ($schema === false) {
        throw new RuntimeException('The database schema file could not be read.');
    }

    $schema = preg_replace(
        '/\A\s*CREATE DATABASE IF NOT EXISTS flowfi\s+CHARACTER SET utf8mb4\s+COLLATE utf8mb4_unicode_ci;\s*USE flowfi;\s*/i',
        '',
        $schema,
        1,
        $matches
    );
    if (!is_string($schema) || $matches !== 1) {
        throw new RuntimeException('The database schema header is not in the expected format.');
    }

    foreach (flowfi_installer_split_sql($schema) as $statement) {
        $db->exec($statement);
    }
}

/**
 * Sends every visitor to the installer while FlowFi has never been installed.
 *
 * - HTML pages: 302 to /install/
 * - API / webhook endpoints: JSON 503 (they must never answer as if configured)
 *
 * Returns the installation state so callers may still branch on 'unavailable'.
 */
function flowfi_require_installed(bool $json = false): array
{
    $installation = flowfi_installation_state();
    if ($installation['state'] === 'not_installed') {
        if ($json) {
            flowfi_json([
                'error' => 'FlowFi is not installed yet. Open /install/ to set it up.',
                'install' => '/install/',
            ], 503);
        }
        header('Location: /install/', true, 302);
        exit;
    }
    return $installation;
}
