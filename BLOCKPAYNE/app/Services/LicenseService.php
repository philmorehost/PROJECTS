<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Env;

/**
 * Live License Manager Verification & Update Service
 * Endpoint: https://manager.pmhserver.name.ng/api.php (see https://manager.pmhserver.name.ng/api-docs.php)
 */
final class LicenseService
{
    public const ENDPOINT        = 'https://manager.pmhserver.name.ng/api.php';
    public const UPDATE_ENDPOINT = 'https://manager.pmhserver.name.ng/check-update.php';
    public const ORDER_URL       = 'https://manager.pmhserver.name.ng/order.php';
    public const DOCS_URL        = 'https://manager.pmhserver.name.ng/api-docs.php';

    private const CACHE_TTL     = 21600; // 6 hours
    private const GRACE_SECONDS = 86400; // 24 hours temporary network outage grace for active live sites

    /** @var null|callable(string,string):array{code:int,body:string,error:string} */
    private static $transport = null;

    /**
     * Optional custom HTTP transport for automated test harnesses.
     *
     * @param null|callable(string,string):array{code:int,body:string,error:string} $handler
     */
    public static function setTransport(?callable $handler): void
    {
        self::$transport = $handler;
    }

    public static function hasCustomTransport(): bool
    {
        return self::$transport !== null;
    }

    public static function normalizeDomain(string $host): string
    {
        $domain = strtolower(trim($host));
        $domain = preg_replace('#^[a-z]+://#', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0];
        $domain = explode('?', $domain)[0];
        $domain = preg_replace('/:\d+$/', '', $domain) ?? $domain;
        $domain = preg_replace('/^www\./', '', rtrim($domain, '.')) ?? $domain;
        // A licensed domain is also used for canonical callback URLs. Never persist a
        // Host/header value containing userinfo, ports, control characters or URL syntax.
        if (strlen($domain) > 253 || $domain === '' || !preg_match(
            '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/D',
            $domain
        )) {
            return '';
        }
        return $domain;
    }

    /**
     * Clean invisible copy-paste characters and surrounding whitespace from a license key.
     */
    public static function sanitizeKey(string $rawKey): string
    {
        $clean = preg_replace('/[\x00-\x20\x7F\x{200B}-\x{200D}\x{FEFF}]+/u', '', trim($rawKey));
        return is_string($clean) ? $clean : trim($rawKey);
    }

    /**
     * Validate a license key online against https://manager.pmhserver.name.ng/api.php.
     *
     * @return array{valid:bool,status:string|int,message:string,domain:string}
     */
    public function verifyKeyOnline(string $licenseKey, string $host): array
    {
        $key = self::sanitizeKey($licenseKey);
        $domain = self::normalizeDomain($host);

        if ($key === '' || strlen($key) < 4 || strlen($key) > 255 || !preg_match('/^[\x21-\x7E]+$/D', $key)) {
            return [
                'valid'   => false,
                'status'  => 0,
                'message' => 'Please enter a valid license key (copy the complete single-line key without spaces).',
                'domain'  => $domain,
            ];
        }

        if ($domain === '') {
            return [
                'valid'   => false,
                'status'  => 0,
                'message' => 'Could not detect website domain. Enter your domain name and try again.',
                'domain'  => '',
            ];
        }

        if (self::$transport !== null) {
            $res = (self::$transport)($key, $domain);
            if ($res['code'] !== 200 || $res['body'] === '') {
                return [
                    'valid'   => false,
                    'status'  => 'network_error',
                    'message' => 'Could not reach License Manager (' . ($res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['code']) . ').',
                    'domain'  => $domain,
                ];
            }
            return self::interpretResponse($res['body'], $domain);
        }

        $endpoint = trim((string) Env::get('LICENSE_API_URL', self::ENDPOINT)) ?: self::ENDPOINT;
        $urlParts = parse_url($endpoint);
        if (!is_array($urlParts) || ($urlParts['scheme'] ?? '') !== 'https'
            || empty($urlParts['host']) || isset($urlParts['user']) || isset($urlParts['pass'])
            || isset($urlParts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $endpoint)) {
            return ['valid' => false, 'status' => 'network_error',
                'message' => 'License Manager endpoint must be a valid HTTPS URL.', 'domain' => $domain];
        }
        $postBody = http_build_query(['key' => $key, 'domain' => $domain]);

        $raw = null;
        $code = 0;
        $err = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            if ($ch !== false) {
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $postBody,
                    CURLOPT_HTTPHEADER     => [
                        'Content-Type: application/x-www-form-urlencoded',
                        'Accept: application/json',
                    ],
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 3,
                    CURLOPT_TIMEOUT        => 4,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_USERAGENT      => 'BlockPayne-LicenseClient/' . BP_VERSION,
                ];
                if (defined('CURL_HTTP_VERSION_1_1')) {
                    $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
                }
                if (defined('CURLPROTO_HTTPS')) {
                    $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
                    $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
                }
                curl_setopt_array($ch, $opts);
                $execRes = curl_exec($ch);
                $err = curl_error($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                if (is_string($execRes) && $code >= 200 && $code < 300) {
                    $raw = $execRes;
                }
            }
        } elseif (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)) {
            // Stream fallback only if cURL extension is completely absent
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\nUser-Agent: BlockPayne-LicenseClient/" . BP_VERSION . "\r\n",
                    'content'       => $postBody,
                    'timeout'       => 4,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                ],
                'ssl' => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $streamRes = @file_get_contents($endpoint, false, $ctx);
            $streamCode = self::streamHttpStatus($http_response_header ?? []);
            if (is_string($streamRes) && $streamRes !== '' && $streamCode >= 200 && $streamCode < 300) {
                $raw = $streamRes;
                $code = $streamCode;
            } elseif ($streamCode !== 0) {
                $code = $streamCode;
            }
        }

        if (!is_string($raw) || $raw === '' || $code < 200 || $code >= 300) {
            return [
                'valid'   => false,
                'status'  => 'network_error',
                'message' => 'Could not reach License Manager at manager.pmhserver.name.ng (' . ($err !== '' ? $err : 'HTTP ' . $code) . '). Ensure outbound HTTPS (port 443) is open on your server.',
                'domain'  => $domain,
            ];
        }

        return self::interpretResponse($raw, $domain);
    }

    /** @param list<string> $headers */
    private static function streamHttpStatus(array $headers): int
    {
        $status = 0;
        foreach ($headers as $header) {
            if (preg_match('~\AHTTP/[1-9](?:\.[0-9]+)?\s+([1-5][0-9]{2})(?:\s|\z)~i', $header, $match)) {
                $status = (int) $match[1];
            }
        }
        return $status; // unknown status must not be mistaken for success
    }

    /**
     * Parse License Manager JSON payload (`{"status": 1, "message": "..."}`).
     *
     * @return array{valid:bool,status:string|int,message:string,domain:string}
     */
    public static function interpretResponse(string $rawJson, string $domain): array
    {
        // Strip UTF-8 BOM & leading/trailing whitespace
        $clean = trim(preg_replace('/^\xEF\xBB\xBF/', '', $rawJson) ?? $rawJson);
        $decoded = json_decode($clean, true);

        // If upstream emitted any text before JSON, try extracting the JSON object cleanly
        if (!is_array($decoded) && preg_match('/\{[^{}]*"status"\s*:[^{}]*\}/s', $clean, $m)) {
            $decoded = json_decode($m[0], true);
        }

        if (!is_array($decoded) || !array_key_exists('status', $decoded)) {
            return [
                'valid'   => false,
                'status'  => 0,
                'message' => 'Malformed response from License Manager.',
                'domain'  => $domain,
            ];
        }

        $status = $decoded['status'];
        $msg = trim((string) ($decoded['message'] ?? ''));

        if ($status === 1 || $status === '1' || $status === true) {
            return [
                'valid'   => true,
                'status'  => 1,
                'message' => $msg !== '' ? $msg : 'License is valid.',
                'domain'  => $domain,
            ];
        }

        if ($status === 'suspended') {
            return [
                'valid'   => false,
                'status'  => 'suspended',
                'message' => $msg !== '' ? $msg : 'This license has been suspended.',
                'domain'  => $domain,
            ];
        }

        return [
            'valid'   => false,
            'status'  => 0,
            'message' => ($msg !== '' ? $msg : 'Invalid license key or unauthorized domain.') . " (Checked domain: {$domain})",
            'domain'  => $domain,
        ];
    }

    public function saveLicense(string $key, string $domain): void
    {
        $cleanKey = self::sanitizeKey($key);
        $normDomain = self::normalizeDomain($domain);
        $file = BP_STORAGE . '/license.php';
        $payload = "<?php\nreturn " . var_export([
            'key'         => $cleanKey,
            'domain'      => $normDomain,
            'verified_at' => time(),
        ], true) . ";\n";
        @file_put_contents($file, $payload, LOCK_EX);
        @chmod($file, 0600);

        $this->writeCache(true, 'License is valid.', $normDomain);
    }

    /**
     * Runtime license check with 6-hour cache and 24-hour upstream-outage grace.
     *
     * @return array{valid:bool,message:string,domain:string}
     */
    public function checkRuntime(string $host, bool $forceRefresh = false): array
    {
        $detectedDomain = self::normalizeDomain($host);

        $licFile = BP_STORAGE . '/license.php';
        if (!is_file($licFile)) {
            return ['valid' => false, 'message' => 'License file is missing.', 'domain' => $detectedDomain];
        }
        $lic = include $licFile;
        if (!is_array($lic) || empty($lic['key'])) {
            return ['valid' => false, 'message' => 'License configuration is unreadable.', 'domain' => $detectedDomain];
        }

        $targetDomain = !empty($lic['domain'])
            ? self::normalizeDomain((string) $lic['domain'])
            : $detectedDomain;

        // 1. Fast in-session memory check (avoids disk read and network latency during active browsing)
        if (!$forceRefresh && !empty($_SESSION['bp_license_cache']) && is_array($_SESSION['bp_license_cache'])) {
            $sess = $_SESSION['bp_license_cache'];
            if (($sess['valid'] ?? false) === true && (time() - (int) ($sess['checked_at'] ?? 0)) < 3600) {
                return ['valid' => true, 'message' => (string) ($sess['message'] ?? 'Valid'), 'domain' => $targetDomain];
            }
        }

        $cacheFile = BP_STORAGE . '/license-cache.json';
        $cache = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;

        if (!$forceRefresh && is_array($cache) && isset($cache['checked_at'], $cache['valid'])) {
            $age = time() - (int) $cache['checked_at'];
            if ($cache['valid'] === true && $age < self::CACHE_TTL) {
                if (isset($_SESSION) && is_array($_SESSION)) {
                    $_SESSION['bp_license_cache'] = ['valid' => true, 'message' => (string) ($cache['message'] ?? 'Valid'), 'checked_at' => time()];
                }
                return ['valid' => true, 'message' => (string) ($cache['message'] ?? 'Valid'), 'domain' => $targetDomain];
            }
            if ($cache['valid'] === false && $age < 60) {
                return ['valid' => false, 'message' => (string) ($cache['message'] ?? 'Invalid license'), 'domain' => $targetDomain];
            }
        }

        $live = $this->verifyKeyOnline((string) $lic['key'], $targetDomain);
        if ($live['valid']) {
            $this->writeCache(true, $live['message'], $targetDomain);
            return ['valid' => true, 'message' => $live['message'], 'domain' => $targetDomain];
        }

        if ($live['status'] === 'network_error' && is_array($cache) && ($cache['valid'] ?? false) === true) {
            $lastVerified = (int) ($cache['last_verified_at'] ?? $cache['checked_at'] ?? 0);
            if ((time() - $lastVerified) < self::GRACE_SECONDS) {
                if (isset($_SESSION) && is_array($_SESSION)) {
                    $_SESSION['bp_license_cache'] = ['valid' => true, 'message' => 'Active grace window', 'checked_at' => time()];
                }
                return [
                    'valid'   => true,
                    'message' => 'Active (offline grace window while License Manager reconnects).',
                    'domain'  => $targetDomain,
                ];
            }
        }

        $this->writeCache(false, $live['message'], $targetDomain);
        return ['valid' => false, 'message' => $live['message'], 'domain' => $targetDomain];
    }

    private function writeCache(bool $valid, string $message, string $domain): void
    {
        $cacheFile = BP_STORAGE . '/license-cache.json';
        $existing = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        $lastVerified = $valid ? time() : (int) ($existing['last_verified_at'] ?? 0);

        if (!is_dir(BP_STORAGE)) {
            @mkdir(BP_STORAGE, 0755, true);
        }

        $payload = json_encode([
            'valid'            => $valid,
            'message'          => $message,
            'domain'           => self::normalizeDomain($domain),
            'checked_at'       => time(),
            'last_verified_at' => $lastVerified,
        ], JSON_PRETTY_PRINT);
        @file_put_contents($cacheFile, $payload, LOCK_EX);
        @chmod($cacheFile, 0600);

        if (isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['bp_license_cache'] = [
                'valid'      => $valid,
                'message'    => $message,
                'checked_at' => time(),
            ];
        }
    }
}
