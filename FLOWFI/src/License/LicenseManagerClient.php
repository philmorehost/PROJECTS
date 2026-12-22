<?php
declare(strict_types=1);

final class FlowFiLicenseException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 503)
    {
        parent::__construct($message);
    }
}

function flowfi_license_api_check(string $licenseKey, string $domain): array
{
    if (!extension_loaded('curl')) {
        return ['status' => 'unavailable', 'message' => 'The PHP cURL extension is required to contact the license service.'];
    }

    $handle = curl_init('https://manager.pmhserver.name.ng/api.php');
    if ($handle === false) {
        return ['status' => 'unavailable', 'message' => 'The license service could not be contacted.'];
    }

    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(
            ['key' => $licenseKey, 'domain' => $domain],
            '',
            '&',
            PHP_QUERY_RFC1738
        ),
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'FlowFi-License-Client/1.0',
    ]);

    $response = curl_exec($handle);
    $httpStatus = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($handle);
    curl_close($handle);

    if (!is_string($response) || strlen($response) > 8192) {
        error_log('FlowFi license API transport failed: ' . ($curlError !== '' ? $curlError : 'invalid response size'));
        return ['status' => 'unavailable', 'message' => 'The license service is temporarily unavailable. Please try again.'];
    }

    try {
        $result = json_decode($response, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        $firstLine = strtok($response, "\r\n");
        error_log('FlowFi license API returned an unexpected response: ' . substr((string)$firstLine, 0, 200));
        return ['status' => 'unavailable', 'message' => 'The license service returned an unexpected response. Please try again.'];
    }

    if (!is_array($result) || !array_key_exists('status', $result)) {
        return ['status' => 'unavailable', 'message' => 'The license service returned an unexpected response. Please try again.'];
    }

    $message = trim((string)($result['message'] ?? ''));
    $message = preg_replace('/[\x00-\x1F\x7F]/', ' ', $message) ?? '';
    $message = substr($message, 0, 500);

    if ($httpStatus !== 200) {
        return ['status' => 'unavailable', 'message' => 'The license service is temporarily unavailable. Please try again.'];
    }

    if ((int)$result['status'] === 0) {
        return [
            'status' => 'invalid',
            'message' => $message !== '' ? $message : 'The license key or domain was refused.',
        ];
    }
    if ((int)$result['status'] === 1) {
        return [
            'status' => 'valid',
            'message' => $message !== '' ? $message : 'License is valid.',
        ];
    }

    return ['status' => 'unavailable', 'message' => 'The license service is temporarily unavailable. Please try again.'];
}

function flowfi_current_domain(): ?string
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

function flowfi_normalize_license_domain(string $value): ?string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > 300 || preg_match('/[\s,\/?#@]/', $value)) {
        return null;
    }

    $parts = parse_url('https://' . $value);
    if (
        $parts === false ||
        isset($parts['user']) ||
        isset($parts['pass']) ||
        isset($parts['query']) ||
        isset($parts['fragment']) ||
        (isset($parts['path']) && $parts['path'] !== '')
    ) {
        return null;
    }

    $domain = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
    if (filter_var($domain, FILTER_VALIDATE_IP) || $domain === 'localhost') {
        return $domain;
    }
    if (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        return null;
    }

    return $domain;
}

function flowfi_setting(PDO $db, string $key): ?string
{
    $statement = $db->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1');
    $statement->execute([$key]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string)$value;
}

function flowfi_save_settings(PDO $db, array $settings): void
{
    $statement = $db->prepare(
        'INSERT INTO app_settings (setting_key, setting_value)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    foreach ($settings as $key => $value) {
        $statement->execute([(string)$key, (string)$value]);
    }
}

function flowfi_application_is_installed(PDO $db): bool
{
    try {
        return flowfi_setting($db, 'installation_complete') === '1';
    } catch (PDOException $exception) {
        $driverCode = (int)($exception->errorInfo[1] ?? 0);
        if ((string)$exception->getCode() === '42S02' || $driverCode === 1146) {
            return false;
        }
        throw $exception;
    }
}

function flowfi_enforce_license(PDO $db): void
{
    if (!flowfi_application_is_installed($db)) {
        return;
    }

    $licenseKey = flowfi_setting($db, 'lm_api_key') ?? '';
    $storedDomain = flowfi_setting($db, 'license_domain') ?? '';
    $domain = $storedDomain;
    $baseUrl = (string)flowfi_env('APP_BASE_URL', '');
    if ($baseUrl !== '') {
        $configuredHost = parse_url($baseUrl, PHP_URL_HOST);
        $configuredDomain = is_string($configuredHost)
            ? flowfi_normalize_license_domain($configuredHost)
            : null;
        if ($configuredDomain === null) {
            throw new FlowFiLicenseException('The configured APP_BASE_URL is not a valid license domain.', 403);
        }
        $domain = $configuredDomain;
    }
    $domainChanged = $storedDomain === '' || !hash_equals($storedDomain, $domain);
    $cachedStatus = flowfi_setting($db, 'license_status') ?? '';
    $checkedAt = flowfi_setting($db, 'license_checked_at') ?? '';
    $checkedTimestamp = $checkedAt !== '' ? strtotime($checkedAt . ' UTC') : false;
    $age = $checkedTimestamp === false ? PHP_INT_MAX : max(0, time() - $checkedTimestamp);

    if ($licenseKey === '' || $domain === '') {
        throw new FlowFiLicenseException('The saved license is missing. Contact the site administrator.', 403);
    }
    $requestDomain = flowfi_current_domain();
    if ($requestDomain !== null && !hash_equals($domain, $requestDomain)) {
        throw new FlowFiLicenseException('This hostname does not match the configured APP_BASE_URL.', 403);
    }
    if (!$domainChanged && $cachedStatus === 'valid' && $age <= 21600) {
        return;
    }

    $result = flowfi_license_api_check($licenseKey, $domain);
    if ($result['status'] === 'valid') {
        flowfi_save_settings($db, [
            'license_domain' => $domain,
            'license_status' => 'valid',
            'license_checked_at' => gmdate('Y-m-d H:i:s'),
            'license_message' => $result['message'],
        ]);
        return;
    }

    if ($result['status'] === 'invalid') {
        flowfi_save_settings($db, [
            'license_status' => 'invalid',
            'license_checked_at' => gmdate('Y-m-d H:i:s'),
            'license_message' => $result['message'],
        ]);
        throw new FlowFiLicenseException($result['message'], 403);
    }

    if (!$domainChanged && $cachedStatus === 'valid' && $age <= 86400) {
        return;
    }

    throw new FlowFiLicenseException($result['message'], 503);
}
