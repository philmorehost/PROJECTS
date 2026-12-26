<?php
declare(strict_types=1);

function flowfi_load_environment(): void
{
    $GLOBALS['flowfi_env_file_keys'] = [];
    $environmentFile = dirname(__DIR__) . '/.env';
    if (!is_file($environmentFile) || !is_readable($environmentFile)) {
        return;
    }

    $lines = file($environmentFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException('Unable to read the application environment file.');
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);
        if ($name === '' || getenv($name) !== false) {
            continue;
        }
        if (strlen($value) >= 2 && $value[0] === '"' && $value[-1] === '"') {
            $decoded = json_decode($value, true);
            $value = is_string($decoded) ? $decoded : substr($value, 1, -1);
        } elseif (strlen($value) >= 2 && $value[0] === "'" && $value[-1] === "'") {
            $value = substr($value, 1, -1);
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $GLOBALS['flowfi_env_file_keys'][$name] = true;
    }
}

flowfi_load_environment();
require_once dirname(__DIR__) . '/src/License/LicenseManagerClient.php';
require_once dirname(__DIR__) . '/src/Install/Migrator.php';
require_once dirname(__DIR__) . '/src/Tenancy/Tenancy.php';
require_once dirname(__DIR__) . '/src/Mail/Mailer.php';
require_once dirname(__DIR__) . '/src/Vouchers/Vouchers.php';

function flowfi_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
        || (
            flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true'
            && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        );
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function flowfi_env(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    return $value === false ? $default : $value;
}

function flowfi_process_environment_value(string $name): ?string
{
    $value = getenv($name);
    if ($value === false || !empty($GLOBALS['flowfi_env_file_keys'][$name])) {
        return null;
    }
    return $value;
}

function flowfi_config(string $name, ?string $default = null): ?string
{
    if (!preg_match('/^[A-Z][A-Z0-9_]{0,55}$/', $name)) {
        throw new InvalidArgumentException('Invalid application configuration name.');
    }

    static $cache = [];
    if (array_key_exists($name, $cache)) {
        return $cache[$name];
    }

    $storedValue = flowfi_setting(flowfi_db(), 'config_' . $name);
    return $cache[$name] = $storedValue ?? flowfi_env($name, $default);
}

function flowfi_public_base_url(): string
{
    $configured = trim((string)flowfi_env('APP_BASE_URL', ''));
    if ($configured !== '') {
        $parts = parse_url($configured);
        $host = is_array($parts) ? flowfi_normalize_license_domain((string)($parts['host'] ?? '')) : null;
        if (
            $host !== null &&
            in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
        ) {
            $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
            return strtolower((string)$parts['scheme']) . '://' . $host . $port;
        }
    }

    $requestHost = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (
        flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true'
        && !empty($_SERVER['HTTP_X_FORWARDED_HOST'])
    ) {
        $forwardedHosts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_HOST']);
        $requestHost = trim($forwardedHosts[0]);
    }
    $parts = parse_url('https://' . $requestHost);
    $host = is_array($parts) ? flowfi_normalize_license_domain((string)($parts['host'] ?? '')) : null;
    if ($host === null) {
        return '';
    }

    $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
    return (flowfi_request_is_https() ? 'https' : 'http') . '://' . $host . $port;
}

function flowfi_require_bearer(string $environmentKey): void
{
    $expected = flowfi_env($environmentKey, '');
    if ($expected === '') {
        flowfi_json(['error' => 'This API is not configured.'], 503);
    }

    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+(.+)$/i', $header, $matches) || !hash_equals($expected, trim($matches[1]))) {
        flowfi_json(['error' => 'Unauthorized.'], 401);
    }
}

function flowfi_db(bool $enforceLicense = true): PDO
{
    static $connection;
    static $licenseChecked = false;
    if ($connection instanceof PDO) {
        if ($enforceLicense && !$licenseChecked) {
            flowfi_enforce_license($connection);
            $licenseChecked = true;
        }
        return $connection;
    }

    $host = flowfi_env('DB_HOST', '127.0.0.1');
    $port = flowfi_env('DB_PORT', '3306');
    $name = flowfi_env('DB_NAME', 'flowfi');
    $user = flowfi_env('DB_USER', 'flowfi');
    $password = flowfi_env('DB_PASSWORD', '');
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);

    $connection = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $connection->exec("SET time_zone = '+00:00'");

    if ($enforceLicense) {
        flowfi_run_migrations($connection);
        flowfi_enforce_license($connection);
        $licenseChecked = true;
    }

    return $connection;
}

function flowfi_json(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function flowfi_require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        flowfi_json(['error' => 'Method not allowed.'], 405);
    }
}

function flowfi_request_data(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false) {
        flowfi_json(['error' => 'Unable to read the request.'], 400);
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        flowfi_json(['error' => 'Send a valid JSON request.'], 400);
    }
    if (!is_array($data)) {
        flowfi_json(['error' => 'Send a JSON object.'], 400);
    }
    return $data;
}

function flowfi_require_csrf(array $data): void
{
    $provided = (string)($data['csrf_token'] ?? '');
    $expected = (string)($_SESSION['flowfi_csrf'] ?? '');
    if ($provided === '' || $expected === '' || !hash_equals($expected, $provided)) {
        flowfi_json(['error' => 'Your session has expired. Refresh the page and try again.'], 419);
    }
}

function flowfi_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function flowfi_nonnegative_integer(mixed $value): ?int
{
    if (is_int($value)) {
        return $value >= 0 ? $value : null;
    }
    if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/', $value)) {
        $maximum = (string)PHP_INT_MAX;
        if (strlen($value) > strlen($maximum) || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0)) {
            return null;
        }

        return (int)$value;
    }
    if (is_float($value) && is_finite($value) && $value >= 0 && floor($value) === $value && $value < (float)PHP_INT_MAX) {
        return (int)$value;
    }
    return null;
}

function flowfi_request_is_https(): bool
{
    $direct = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    $proxy = flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true'
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    return $direct || $proxy;
}

function flowfi_speed_limit_label(?int $speedKbps): string
{
    if ($speedKbps === null) {
        return 'full speed';
    }
    return $speedKbps < 1000
        ? number_format($speedKbps) . ' kbps'
        : number_format($speedKbps / 1000, 1) . ' Mbps';
}

function flowfi_client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if (flowfi_env('FLOWFI_ADMIN_TRUSTED_HTTPS_PROXY', 'false') === 'true' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        foreach (explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']) as $candidate) {
            $candidate = trim($candidate);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                $ip = $candidate;
                break;
            }
        }
    }
    return $ip !== '' ? substr($ip, 0, 45) : '0.0.0.0';
}

function flowfi_format_kobo(int $kobo): string
{
    $sign = $kobo < 0 ? '-' : '';
    $abs = abs($kobo);
    $naira = intdiv($abs, 100);
    $rem = $abs % 100;
    return $sign . '₦' . number_format($naira) . ($rem === 0 ? '' : '.' . str_pad((string)$rem, 2, '0', STR_PAD_LEFT));
}

function flowfi_parse_naira_to_kobo(string $value): ?int
{
    $value = trim(str_replace([',', ' '], '', $value));
    if ($value === '' || !preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/', $value, $matches)) {
        return null;
    }
    $naira = (int)$matches[1];
    $kobo = isset($matches[2]) ? (int)str_pad($matches[2], 2, '0') : 0;
    return ($naira * 100) + $kobo;
}

function flowfi_duration_label(int $minutes): string
{
    if ($minutes >= 1440 && $minutes % 1440 === 0) {
        $days = intdiv($minutes, 1440);
        return $days === 30 ? '30 days' : $days . ' day' . ($days === 1 ? '' : 's');
    }
    if ($minutes >= 60 && $minutes % 60 === 0) {
        $hours = intdiv($minutes, 60);
        return $hours . ' hour' . ($hours === 1 ? '' : 's');
    }
    return $minutes . ' minutes';
}

function flowfi_verify_hmac_signature(string $rawBody, string $secret, string $signature): bool
{
    $signature = strtolower(trim($signature));
    if ($secret === '' || $signature === '' || $rawBody === '') {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
}

/**
 * Simple fixed-window limiter backed by the rate_limits table.
 * Returns true when the request is within the limit.
 */
function flowfi_rate_limit(string $key, int $max, int $windowSeconds): bool
{
    try {
        $db = flowfi_db();
        $key = substr($key, 0, 191);
        $bump = $db->prepare(
            'INSERT INTO rate_limits (rl_key, hits, window_started_at) VALUES (?, 1, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
               hits = IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND), 1, hits + 1),
               window_started_at = IF(window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND), UTC_TIMESTAMP(), window_started_at)'
        );
        $bump->execute([$key, $windowSeconds, $windowSeconds]);
        $read = $db->prepare('SELECT hits FROM rate_limits WHERE rl_key = ?');
        $read->execute([$key]);
        return (int)$read->fetchColumn() <= $max;
    } catch (Throwable $exception) {
        error_log('FlowFi rate limiter unavailable: ' . $exception->getMessage());
        return true;
    }
}

function flowfi_hotspot_name(?int $businessId = null): string
{
    $businessId ??= flowfi_runtime_business_id();
    static $cache = [];
    $key = $businessId === null ? 'default' : 'b:' . $businessId;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $name = '';
    if ($businessId !== null) {
        try {
            $name = flowfi_business_name(flowfi_db(), $businessId);
        } catch (Throwable) {
            $name = '';
        }
    }
    if ($name === '') {
        try {
            $name = trim((string)(flowfi_setting(flowfi_db(), 'site_title') ?? ''));
        } catch (Throwable) {
            $name = '';
        }
    }
    if ($name === '') {
        $name = trim((string)flowfi_env('FLOWFI_HOTSPOT_NAME', 'FlowFi'));
    }
    if ($name === '') {
        $name = 'FlowFi';
    }
    return $cache[$key] = $name;
}

function flowfi_setting_or_default(PDO $db, string $key, string $default): string
{
    try {
        $value = flowfi_setting($db, $key);
    } catch (Throwable) {
        return $default;
    }
    return $value === null || $value === '' ? $default : $value;
}

function flowfi_admin_audit(PDO $db, ?int $adminId, string $adminEmail, string $action, string $details = '', ?int $businessId = null): void
{
    try {
        if ($businessId === null) {
            $businessId = flowfi_runtime_business_id();
        }
        if ($businessId === null && $adminId !== null) {
            $lookup = $db->prepare('SELECT business_id FROM admin_businesses WHERE admin_id = ? ORDER BY business_id LIMIT 1');
            $lookup->execute([$adminId]);
            $membership = $lookup->fetchColumn();
            $businessId = $membership === false ? null : (int)$membership;
        }
        $statement = $db->prepare(
            'INSERT INTO admin_audit (business_id, admin_id, admin_email, action, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $businessId,
            $adminId,
            substr($adminEmail, 0, 254),
            substr($action, 0, 64),
            substr($details, 0, 500),
            flowfi_client_ip(),
        ]);
    } catch (Throwable $exception) {
        error_log('FlowFi audit write failed: ' . $exception->getMessage());
    }
}

/**
 * Sends the security headers used by public pages. Returns the CSP nonce
 * that inline <script> tags on the page must carry.
 */
function flowfi_public_headers(): string
{
    $nonce = base64_encode(random_bytes(16));
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header(
        "Content-Security-Policy: default-src 'self'; " .
        "script-src 'self' 'nonce-" . $nonce . "' https://merchant.payhub.com.ng https://blockpayne.payhub.com.ng; " .
        "style-src 'self'; img-src 'self' data:; font-src 'self'; " .
        "connect-src 'self' https://merchant.payhub.com.ng https://blockpayne.payhub.com.ng; " .
        "frame-src https://merchant.payhub.com.ng https://blockpayne.payhub.com.ng; " .
        "base-uri 'none'; form-action 'self'"
    );
    if (flowfi_request_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    return $nonce;
}

function flowfi_gateway_label(string $gateway, string $long = 'no'): string
{
    if ($long === 'yes') {
        return match ($gateway) {
            'payhub_ngn' => 'Payhub (Naira)',
            'blockpayne_crypto' => 'BlockPayne (Crypto)',
            'voucher' => 'Voucher',
            default => $gateway,
        };
    }
    return match ($gateway) {
        'payhub_ngn' => 'Naira',
        'blockpayne_crypto' => 'Crypto',
        'voucher' => 'Voucher',
        default => $gateway,
    };
}

function flowfi_strlen(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}
