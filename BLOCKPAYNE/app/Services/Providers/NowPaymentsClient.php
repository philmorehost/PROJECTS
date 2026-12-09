<?php
declare(strict_types=1);

namespace App\Services\Providers;

/**
 * NOWPayments REST client — the only place that talks to the provider.
 *
 * Every call is fixed-path HTTPS against an allowlisted host and carries the
 * server-side `x-api-key` of one bound account. Credentials never leave the
 * server: no browser, plugin ZIP, log line or dashboard payload sees them.
 */
final class NowPaymentsClient
{
    public const BASE_URL = 'https://api.nowpayments.io/v1';
    public const IPN_PATH = 'api/webhooks/nowpayments';

    private const TIMEOUT_CONNECT = 6;
    private const TIMEOUT_TOTAL = 20;

    /** Test seam: when set, returns a canned [status, body] instead of the network. */
    private static ?\Closure $transport = null;

    /** Test seam: fixed clock. */
    private static ?int $clock = null;

    public static function setTransport(?callable $transport): void
    {
        self::$transport = $transport === null ? null : \Closure::fromCallable($transport);
    }

    public static function setClock(?int $timestamp): void
    {
        self::$clock = $timestamp;
    }

    public static function now(): int
    {
        return self::$clock ?? time();
    }

    /**
     * Complete list of supported assets quoted through NOWPayments.
     * Includes native platform currencies and top high-volume cryptocurrencies.
     *
     * @return array<string,string> pay currency => network label
     */
    public static function assetMap(): array
    {
        return [
            'btc'         => 'Bitcoin',
            'usdttrc20'   => 'USDT (TRC-20)',
            'eth'         => 'Ethereum',
            'ltc'         => 'Litecoin',
            'bch'         => 'Bitcoin Cash',
            'usdterc20'   => 'USDT (ERC-20)',
            'usdc'        => 'USD Coin',
            'trx'         => 'Tron',
            'sol'         => 'Solana',
            'doge'        => 'Dogecoin',
            'xrp'         => 'XRP',
            'bnbbsc'      => 'BNB (BSC)',
            'matic'       => 'Polygon (MATIC)',
        ];
    }

    /**
     * Detailed metadata for all supported custody assets.
     *
     * @return array<string, array{pay:string, name:string, network:string, decimals:int, uri_scheme:string}>
     */
    public static function supportedSymbols(): array
    {
        return [
            'BTC'        => ['pay' => 'btc',       'name' => 'Bitcoin',            'network' => 'Bitcoin Mainnet',        'decimals' => 8, 'uri_scheme' => 'bitcoin'],
            'USDT-TRC20' => ['pay' => 'usdttrc20', 'name' => 'Tether USDT (TRC-20)', 'network' => 'Tron TRC-20',           'decimals' => 2, 'uri_scheme' => 'tron'],
            'ETH'        => ['pay' => 'eth',       'name' => 'Ethereum',           'network' => 'Ethereum (native ETH)',  'decimals' => 6, 'uri_scheme' => 'ethereum'],
            'LTC'        => ['pay' => 'ltc',       'name' => 'Litecoin',           'network' => 'Litecoin',               'decimals' => 8, 'uri_scheme' => 'litecoin'],
            'BCH'        => ['pay' => 'bch',       'name' => 'Bitcoin Cash',       'network' => 'Bitcoin Cash',           'decimals' => 8, 'uri_scheme' => 'bitcoincash'],
            'USDT-ERC20' => ['pay' => 'usdterc20', 'name' => 'Tether USDT (ERC-20)', 'network' => 'Ethereum ERC-20',       'decimals' => 2, 'uri_scheme' => 'ethereum'],
            'USDC'       => ['pay' => 'usdc',      'name' => 'USD Coin',           'network' => 'Ethereum ERC-20',       'decimals' => 2, 'uri_scheme' => 'ethereum'],
            'TRX'        => ['pay' => 'trx',       'name' => 'Tron',               'network' => 'Tron Mainnet',           'decimals' => 6, 'uri_scheme' => 'tron'],
            'SOL'        => ['pay' => 'sol',       'name' => 'Solana',             'network' => 'Solana Mainnet',         'decimals' => 6, 'uri_scheme' => 'solana'],
            'DOGE'       => ['pay' => 'doge',      'name' => 'Dogecoin',           'network' => 'Dogecoin Network',       'decimals' => 8, 'uri_scheme' => 'dogecoin'],
            'XRP'        => ['pay' => 'xrp',       'name' => 'XRP (Ripple)',       'network' => 'XRP Ledger',             'decimals' => 6, 'uri_scheme' => 'ripple'],
            'BNB'        => ['pay' => 'bnbbsc',    'name' => 'BNB (BSC)',          'network' => 'BNB Smart Chain BEP-20', 'decimals' => 8, 'uri_scheme' => 'binance'],
            'MATIC'      => ['pay' => 'matic',     'name' => 'Polygon (MATIC)',    'network' => 'Polygon Mainnet',        'decimals' => 6, 'uri_scheme' => 'polygon'],
        ];
    }

    public static function isAllowedAsset(string $payCurrency): bool
    {
        return isset(self::assetMap()[strtolower(trim($payCurrency))]);
    }

    public static function isSupportedSymbol(string $sym): bool
    {
        return self::payCurrencyFor($sym) !== null;
    }

    /**
     * Map a provider pay currency to its canonical BlockPayne symbol.
     */
    public static function canonicalSymbolFor(string $payCurrency): ?string
    {
        $pay = strtolower(trim($payCurrency));
        $reverse = [
            'btc'         => 'BTC',
            'usdttrc20'   => 'USDT-TRC20',
            'eth'         => 'ETH',
            'ltc'         => 'LTC',
            'bch'         => 'BCH',
            'usdterc20'   => 'USDT-ERC20',
            'usdc'        => 'USDC',
            'trx'         => 'TRX',
            'sol'         => 'SOL',
            'doge'        => 'DOGE',
            'xrp'         => 'XRP',
            'bnbbsc'      => 'BNB',
            'bnb'         => 'BNB',
            'matic'       => 'MATIC',
            'pol'         => 'MATIC',
        ];
        return $reverse[$pay] ?? (isset(self::assetMap()[$pay]) ? strtoupper($pay) : null);
    }

    /**
     * Normalize an internal coin symbol (`USDT-TRC20`, `SOL`, `ETH`, etc.) to a provider pay currency.
     */
    public static function payCurrencyFor(string $coin): ?string
    {
        $map = [
            'BTC'        => 'btc',
            'USDT-TRC20' => 'usdttrc20',
            'USDT'       => 'usdttrc20',
            'ETH'        => 'eth',
            'LTC'        => 'ltc',
            'BCH'        => 'bch',
            'USDT-ERC20' => 'usdterc20',
            'USDC'       => 'usdc',
            'TRX'        => 'trx',
            'SOL'        => 'sol',
            'DOGE'       => 'doge',
            'XRP'        => 'xrp',
            'BNB'        => 'bnbbsc',
            'BNBBSC'     => 'bnbbsc',
            'MATIC'      => 'matic',
            'POL'        => 'matic',
        ];
        $key = strtoupper(trim($coin));
        $value = $map[$key] ?? null;
        if ($value === null && isset(self::assetMap()[strtolower($key)])) {
            $value = strtolower($key);
        }
        return $value !== null && self::isAllowedAsset($value) ? $value : null;
    }

    /**
     * `POST /v1/payment`.
     *
     * @param array{price_amount:string,price_currency:string,pay_currency:string,order_id:string,ipn_callback_url:string,payout_address?:string} $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>,error:string,ambiguous:bool}
     */
    public static function createPayment(string $apiKey, array $payload): array
    {
        return self::request('POST', '/payment', $apiKey, $payload);
    }

    /**
     * `GET /v1/payment/{payment_id}` — the authoritative status for one payment.
     *
     * @return array{ok:bool,status:int,data:array<string,mixed>,error:string,ambiguous:bool}
     */
    public static function getPayment(string $apiKey, string $paymentId): array
    {
        if (!preg_match('/\A[0-9]{1,30}\z/', $paymentId)) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Invalid provider payment id.', 'ambiguous' => false];
        }
        return self::request('GET', '/payment/' . $paymentId, $apiKey);
    }

    /**
     * `GET /v1/status` + `/v1/currencies` + `/v1/min-amount` — connectivity and
     * pair eligibility before a payable invoice is created.
     *
     * @return array{ok:bool,errors:list<string>,checks:array<string,mixed>}
     */
    public static function probe(string $apiKey, string $payCurrency, string $priceAmount = '10.00'): array
    {
        $errors = [];
        $checks = [];

        $status = self::request('GET', '/status', $apiKey);
        $checks['status'] = $status['ok'] ? ($status['data'] ?? []) : ['http' => $status['status']];
        if (!$status['ok']) {
            $errors[] = 'Provider status endpoint unreachable' . ($status['error'] !== '' ? ': ' . $status['error'] : '.');
        }

        if (self::isAllowedAsset($payCurrency)) {
            $min = self::request('GET', '/min-amount?currency_from=usd&currency_to=' . rawurlencode($payCurrency) . '&fiat_equivalent=usd', $apiKey);
            $checks['min_amount'] = $min['ok'] ? ($min['data'] ?? []) : ['http' => $min['status']];
            if (!$min['ok']) {
                $errors[] = 'Minimum-amount lookup failed for ' . $payCurrency . '.';
            } else {
                $minAmount = (float) ($min['data']['min_amount'] ?? 0);
                if ($minAmount > 0 && (float) $priceAmount < $minAmount) {
                    $errors[] = sprintf('Amount %.2f USD is below the %s minimum of %.2f.', (float) $priceAmount, strtoupper($payCurrency), $minAmount);
                }
            }
        } else {
            $errors[] = 'Asset ' . $payCurrency . ' is not in the approved initial set.';
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'checks' => $checks];
    }

    /**
     * Canonical JSON for IPN verification: sorted keys, no whitespace, JSON_PRESERVE_ZERO_FRACTION.
     *
     * @param array<string,mixed> $payload
     */
    public static function canonicalJson(array $payload): string
    {
        self::sortKeys($payload);
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        return is_string($encoded) ? $encoded : '';
    }

    /**
     * Verify `x-nowpayments-sig` = HMAC-SHA512(canonical JSON, ipn_secret).
     *
     * @param array<string,mixed> $payload
     */
    public static function verifyIpn(string $rawBody, string $providedSignature, string $ipnSecret): bool
    {
        if ($ipnSecret === '' || $providedSignature === '') {
            return false;
        }
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return false;
        }
        $computed = hash_hmac('sha512', self::canonicalJson($decoded), $ipnSecret);
        return hash_equals($computed, strtolower(trim($providedSignature)));
    }

    /** @param array<string,mixed> $payload */
    private static function sortKeys(array &$payload): void
    {
        ksort($payload);
        foreach ($payload as &$value) {
            if (is_array($value)) {
                self::sortKeys($value);
            }
        }
        unset($value);
    }

    /**
     * @param array<string,mixed>|null $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>,error:string,ambiguous:bool}
     */
    private static function request(string $method, string $path, string $apiKey, ?array $payload = null): array
    {
        $fail = static fn(string $error, int $status = 0, bool $ambiguous = false): array =>
            ['ok' => false, 'status' => $status, 'data' => [], 'error' => $error, 'ambiguous' => $ambiguous];

        if (trim($apiKey) === '') {
            return $fail('This provider account has no stored API credential.');
        }
        if (!preg_match('#\A/(status|payment|min-amount)(/|\?|\z)#', $path)) {
            return $fail('Refusing a non-allowlisted provider path.');
        }

        $url = self::BASE_URL . $path;
        $body = null;
        if ($method === 'POST') {
            $encoded = json_encode($payload ?? [], JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) {
                return $fail('Could not encode the provider request.');
            }
            $body = $encoded;
        }

        if (self::$transport !== null) {
            $result = (self::$transport)($method, $url, $apiKey, $body);
            return self::interpret($result);
        }

        if (!function_exists('curl_init')) {
            return $fail('The server cannot make outbound HTTPS calls (cURL is unavailable).', 0, $method === 'POST');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return $fail('Could not start the provider request.');
        }
        $headers = ['Accept: application/json', 'x-api-key: ' . $apiKey];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => self::TIMEOUT_TOTAL,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_CONNECT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            // A timed-out POST may still have created a payment: never retry it blindly.
            return $fail('Provider request failed: ' . ($curlError !== '' ? $curlError : 'no response'), 0, $method === 'POST');
        }

        $data = json_decode((string) $response, true);
        if (!is_array($data)) {
            return $fail('Provider returned a non-JSON response (HTTP ' . $status . ').', $status, $method === 'POST' && $status >= 500);
        }
        if ($status < 200 || $status >= 300) {
            $message = (string) ($data['message'] ?? $data['error'] ?? ('HTTP ' . $status));
            return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => $message, 'ambiguous' => $method === 'POST' && $status >= 500];
        }
        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'ambiguous' => false];
    }

    /**
     * @param array{0:int,1:string}|\Throwable $result
     * @return array{ok:bool,status:int,data:array<string,mixed>,error:string,ambiguous:bool}
     */
    private static function interpret(mixed $result): array
    {
        if ($result instanceof \Throwable) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => $result->getMessage(), 'ambiguous' => true];
        }
        if (!is_array($result) || count($result) < 2) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Unexpected transport response.', 'ambiguous' => true];
        }
        [$status, $raw] = [(int) $result[0], (string) $result[1]];
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'status' => $status, 'data' => [], 'error' => 'Non-JSON provider response.', 'ambiguous' => $status >= 500];
        }
        if ($status < 200 || $status >= 300) {
            return [
                'ok'        => false,
                'status'    => $status,
                'data'      => $data,
                'error'     => (string) ($data['message'] ?? $data['error'] ?? ('HTTP ' . $status)),
                'ambiguous' => $status >= 500,
            ];
        }
        return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'ambiguous' => false];
    }
}
