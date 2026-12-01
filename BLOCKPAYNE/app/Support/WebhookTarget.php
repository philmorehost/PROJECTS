<?php
declare(strict_types=1);

namespace App\Support;

/** Restrict merchant-supplied outbound webhook destinations to public HTTPS hosts. */
final class WebhookTarget
{
    private static function publicIp(string $ip): bool
    {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /** Validation does not require DNS; it can run when the merchant saves a callback. */
    public static function isValid(string $url): bool
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
            return false;
        }
        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::publicIp($host);
        }
        // No localhost/single-label, numeric shortcuts, or internal pseudo-TLDs.
        if (!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}\z/D', $host)
            || preg_match('/\.(?:localhost|local|internal|test|invalid|example)\z/D', $host)) {
            return false;
        }
        return true;
    }

    /**
     * Resolve public DNS only; pin the checked address so cURL cannot re-resolve to
     * a private IP between this check and the request (DNS rebinding). An empty
     * string means the URL itself already contains a validated public IP literal.
     */
    public static function curlResolution(string $url): ?string
    {
        if (!self::isValid($url)) {
            return null;
        }
        $parts = parse_url($url);
        $host = (string) $parts['host'];
        $unbracketed = trim($host, '[]');
        if (filter_var($unbracketed, FILTER_VALIDATE_IP)) {
            return '';
        }
        if (!defined('CURLOPT_RESOLVE') || !function_exists('dns_get_record')) {
            return null; // cannot enforce DNS pinning
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records) || $records === []) {
            return null;
        }
        $addresses = [];
        foreach ($records as $record) {
            $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if (!filter_var($ip, FILTER_VALIDATE_IP) || !self::publicIp($ip)) {
                return null; // mixed public/private answers are unsafe too
            }
            $addresses[] = $ip;
        }
        if ($addresses === []) {
            return null;
        }
        $selected = $addresses[0];
        if (str_contains($selected, ':')) {
            $selected = '[' . $selected . ']';
        }
        return $host . ':' . (int) ($parts['port'] ?? 443) . ':' . $selected;
    }
}
