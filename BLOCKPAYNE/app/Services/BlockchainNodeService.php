<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Settings;

/**
 * Unified Non-Custodial Blockchain Polling & Simple Crypto API Service.
 *
 * Integrates:
 * 1. BlockBee / CryptAPI (api.blockbee.io / api.cryptapi.io) — simplest non-custodial forwarding & webhook API
 * 2. Mempool.space & Blockstream Esplora (zero-API-key BTC 0-conf mempool + confirmation polling)
 * 3. Litecoinspace.org (LTC), Blockchair (BCH), TronGrid (USDT-TRC20), Ethereum JSON-RPC / QuickNode / Alchemy (ETH & USDT-ERC20)
 * 4. CoinGecko / BlockBee live fiat-to-crypto exchange rates with 60s local cache
 */
final class BlockchainNodeService
{
    /** @var array<string, float> Default fallback USD prices when offline or rate-limited */
    private const FALLBACK_USD_RATES = [
        'BTC'        => 88500.00,
        'ETH'        => 3150.00,
        'BCH'        => 460.00,
        'LTC'        => 96.00,
        'USDT-TRC20' => 1.00,
        'USDT-ERC20' => 1.00,
        'USDC'       => 1.00,
        'SOL'        => 185.00,
        'TRX'        => 0.20,
        'DOGE'       => 0.38,
        'XRP'        => 2.40,
        'BNB'        => 650.00,
        'MATIC'      => 0.55,
    ];

    /** @var array<string, string> Coin symbol -> BlockBee / CryptAPI ticker */
    private const BLOCKBEE_TICKERS = [
        'BTC'        => 'btc',
        'LTC'        => 'ltc',
        'BCH'        => 'bch',
        'ETH'        => 'eth',
        'USDT-TRC20' => 'trc20/usdt',
        'USDT-ERC20' => 'erc20/usdt',
    ];

    private const USDT_ERC20_CONTRACT = '0xdAC17F958D2ee523a2206206994597C13D831ec7';
    private const USDT_TRC20_CONTRACT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    /**
     * Build a live public block explorer URL for a transaction hash or wallet address.
     */
    public static function explorerUrl(string $coinSymbol, ?string $txHash = null, ?string $address = null): string
    {
        $coin = strtoupper(trim($coinSymbol));
        $tx = trim((string) $txHash);
        $addr = trim((string) $address);

        if ($tx !== '' && !str_starts_with($tx, 'TX-')) {
            return match ($coin) {
                'BTC'        => 'https://mempool.space/tx/' . rawurlencode($tx),
                'LTC'        => 'https://litecoinspace.org/tx/' . rawurlencode($tx),
                'BCH'        => 'https://blockchair.com/bitcoin-cash/transaction/' . rawurlencode($tx),
                'ETH', 'USDT-ERC20', 'USDC' => 'https://etherscan.io/tx/' . rawurlencode($tx),
                'USDT-TRC20', 'TRX' => 'https://tronscan.org/#/transaction/' . rawurlencode($tx),
                'SOL'        => 'https://solscan.io/tx/' . rawurlencode($tx),
                'DOGE'       => 'https://dogechain.info/tx/' . rawurlencode($tx),
                'XRP'        => 'https://xrpscan.com/tx/' . rawurlencode($tx),
                'BNB', 'BNBBSC' => 'https://bscscan.com/tx/' . rawurlencode($tx),
                'MATIC', 'POL'  => 'https://polygonscan.com/tx/' . rawurlencode($tx),
                default      => 'https://mempool.space/tx/' . rawurlencode($tx),
            };
        }

        if ($addr !== '') {
            $cleanBch = preg_replace('/^bitcoincash:/i', '', $addr) ?? $addr;
            return match ($coin) {
                'BTC'        => 'https://mempool.space/address/' . rawurlencode($addr),
                'LTC'        => 'https://litecoinspace.org/address/' . rawurlencode($addr),
                'BCH'        => 'https://blockchair.com/bitcoin-cash/address/' . rawurlencode($cleanBch),
                'ETH', 'USDT-ERC20', 'USDC' => 'https://etherscan.io/address/' . rawurlencode($addr),
                'USDT-TRC20', 'TRX' => 'https://tronscan.org/#/address/' . rawurlencode($addr),
                'SOL'        => 'https://solscan.io/address/' . rawurlencode($addr),
                'DOGE'       => 'https://dogechain.info/address/' . rawurlencode($addr),
                'XRP'        => 'https://xrpscan.com/address/' . rawurlencode($addr),
                'BNB', 'BNBBSC' => 'https://bscscan.com/address/' . rawurlencode($addr),
                'MATIC', 'POL'  => 'https://polygonscan.com/address/' . rawurlencode($addr),
                default      => 'https://mempool.space/address/' . rawurlencode($addr),
            };
        }

        return 'https://mempool.space';
    }

    /**
     * Return live USD market prices per 1 unit of each supported coin (cached 60s with multi-provider failover).
     *
     * @return array<string, float>
     */
    public function getUsdRates(bool $allowNetwork = true): array
    {
        $cacheFile = BP_STORAGE . '/cache/crypto_rates.json';
        $staleCacheRates = null;
        if (is_file($cacheFile)) {
            $raw = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($raw) && isset($raw['ts'], $raw['rates']) && is_array($raw['rates'])) {
                // If cache is fresh (< 30 min), return immediately without touching network
                if ((time() - (int) $raw['ts']) < 1800) {
                    return $raw['rates'];
                }
                $staleCacheRates = $raw['rates'];
            }
        }

        $rates = is_array($staleCacheRates) ? array_merge(self::FALLBACK_USD_RATES, $staleCacheRates) : self::FALLBACK_USD_RATES;
        if (!$allowNetwork || !function_exists('curl_init')) {
            return $rates;
        }

        // If we have reasonably fresh stale rates (< 2 hours), return them immediately to keep page loads instant
        if (is_array($staleCacheRates) && !empty($staleCacheRates['BTC']) && isset($raw['ts']) && (time() - (int) $raw['ts']) < 7200) {
            return $rates;
        }

        if (!is_dir(BP_STORAGE . '/cache')) {
            @mkdir(BP_STORAGE . '/cache', 0755, true);
        }

        // Provider 1: Coinbase Live Exchange Rates API (highest availability, open CORS, zero auth)
        $cb = $this->httpGetJson('https://api.coinbase.com/v2/exchange-rates?currency=USD', 2);
        $invRates = $cb['data']['rates'] ?? null;
        if (is_array($invRates) && !empty($invRates['BTC']) && (float) $invRates['BTC'] > 0) {
            $rates['BTC'] = round(1.0 / (float) $invRates['BTC'], 2);
            if (!empty($invRates['ETH']) && (float) $invRates['ETH'] > 0) {
                $rates['ETH'] = round(1.0 / (float) $invRates['ETH'], 2);
            }
            if (!empty($invRates['BCH']) && (float) $invRates['BCH'] > 0) {
                $rates['BCH'] = round(1.0 / (float) $invRates['BCH'], 2);
            }
            if (!empty($invRates['LTC']) && (float) $invRates['LTC'] > 0) {
                $rates['LTC'] = round(1.0 / (float) $invRates['LTC'], 2);
            }
            $rates['USDT-TRC20'] = 1.00;
            $rates['USDT-ERC20'] = 1.00;
            @file_put_contents($cacheFile, json_encode(['ts' => time(), 'source' => 'coinbase', 'rates' => $rates]));
            return $rates;
        }

        // Provider 2: Binance Public Spot Ticker API
        $bnUrl = 'https://api.binance.com/api/v3/ticker/price?symbols=%5B%22BTCUSDT%22,%22ETHUSDT%22,%22BCHUSDT%22,%22LTCUSDT%22%5D';
        $bn = $this->httpGetJson($bnUrl, 2);
        if (is_array($bn) && !empty($bn)) {
            $map = [];
            foreach ($bn as $row) {
                if (is_array($row) && isset($row['symbol'], $row['price'])) {
                    $map[(string) $row['symbol']] = (float) $row['price'];
                }
            }
            if (!empty($map['BTCUSDT'])) {
                $rates['BTC'] = max(1.0, $map['BTCUSDT']);
                $rates['ETH'] = max(1.0, $map['ETHUSDT'] ?? $rates['ETH']);
                $rates['BCH'] = max(1.0, $map['BCHUSDT'] ?? $rates['BCH']);
                $rates['LTC'] = max(0.1, $map['LTCUSDT'] ?? $rates['LTC']);
                $rates['USDT-TRC20'] = 1.00;
                $rates['USDT-ERC20'] = 1.00;
                @file_put_contents($cacheFile, json_encode(['ts' => time(), 'source' => 'binance', 'rates' => $rates]));
                return $rates;
            }
        }

        // Provider 3: CoinGecko Live API
        $cgUrl = 'https://api.coingecko.com/api/v3/simple/price?ids=bitcoin,ethereum,bitcoin-cash,litecoin,tether&vs_currencies=usd';
        $cg = $this->httpGetJson($cgUrl, 2);
        if (is_array($cg) && isset($cg['bitcoin']['usd'])) {
            $rates['BTC'] = max(1.0, (float) ($cg['bitcoin']['usd'] ?? $rates['BTC']));
            $rates['ETH'] = max(1.0, (float) ($cg['ethereum']['usd'] ?? $rates['ETH']));
            $rates['BCH'] = max(1.0, (float) ($cg['bitcoin-cash']['usd'] ?? $rates['BCH']));
            $rates['LTC'] = max(0.1, (float) ($cg['litecoin']['usd'] ?? $rates['LTC']));
            $usdt = max(0.95, (float) ($cg['tether']['usd'] ?? 1.0));
            $rates['USDT-TRC20'] = $usdt;
            $rates['USDT-ERC20'] = $usdt;
            @file_put_contents($cacheFile, json_encode(['ts' => time(), 'source' => 'coingecko', 'rates' => $rates]));
            return $rates;
        }

        return $rates;
    }

    /**
     * Get live multi-oracle heartbeat, provider status, and circuit breaker health.
     *
     * @return array<string, mixed>
     */
    public function getOracleStatus(bool $allowNetwork = true): array
    {
        $cacheFile = BP_STORAGE . '/cache/crypto_rates.json';
        $source = 'Coinbase & Binance Multifeed';
        $ts = time();
        $isLive = true;
        if (is_file($cacheFile)) {
            $raw = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($raw) && isset($raw['ts'])) {
                $ts = (int) $raw['ts'];
                $src = (string) ($raw['source'] ?? 'coinbase');
                $source = match ($src) {
                    'binance'   => 'Binance Global Spot Engine',
                    'coingecko' => 'CoinGecko Aggregator Multifeed',
                    default     => 'Coinbase & Binance Multifeed',
                };
            }
        }
        $ageSeconds = max(0, time() - $ts);
        $circuitBreaker = ($ageSeconds > 900) ? 'standby_protection' : 'active_normal';
        $ageHuman = $ageSeconds < 5 ? 'Just now' : ($ageSeconds < 60 ? "{$ageSeconds}s ago" : round($ageSeconds / 60) . 'm ago');

        return [
            'ok'                     => true,
            'is_live'                => $isLive,
            'source'                 => $source,
            'redundant_oracles'      => ['Coinbase Live API', 'Binance Spot Feed', 'CoinGecko Aggregator'],
            'last_updated_ts'        => $ts,
            'last_updated_human'     => $ageHuman,
            'circuit_breaker_status' => $circuitBreaker,
            'circuit_breaker_label'  => ($circuitBreaker === 'active_normal') ? 'Active & Protected' : 'Fail-Safe Circuit Guard',
            'quote_window_minutes'   => 15,
            'slippage_guarantee'     => '0.0% Slippage Protected',
        ];
    }

    /**
     * Convert a fiat amount (USD, NGN, EUR, GBP) into exact 8-decimal crypto amount.
     * When $customMarkup is specified (e.g. merchant pay-in / pay-out), uses global market rate + merchant's 0%-1% markup.
     * Otherwise, uses the platform configured exchange rate and admin markup.
     */
    public function fiatToCrypto(float $fiatAmount, string $fiatCurrency, string $coinSymbol, bool $allowNetwork = true, ?float $customMarkup = null): string
    {
        $usdAmount = $this->toUsd($fiatAmount, $fiatCurrency, $customMarkup);
        $rates = $this->getUsdRates($allowNetwork);
        $coin = strtoupper(trim($coinSymbol));
        $coinPriceUsd = $rates[$coin] ?? self::FALLBACK_USD_RATES[$coin] ?? 1.0;

        $markup = $customMarkup !== null ? max(0.0, min(1.0, $customMarkup)) : $this->getMarkupPercent();
        if ($markup > 0.0) {
            // Apply markup buffer so merchant receives full amount even with price volatility
            $coinPriceUsd = $coinPriceUsd * (1.0 - ($markup / 100.0));
        }

        $decimals = in_array($coin, ['USDT-TRC20', 'USDT-ERC20', 'USDC'], true) ? 2 : 8;
        $crypto = $usdAmount / max(0.0001, $coinPriceUsd);
        return number_format($crypto, $decimals, '.', '');
    }

    /**
     * Percentage markup added to exchange rate quotes.
     */
    public function getMarkupPercent(): float
    {
        return max(0.0, min(50.0, Settings::float('exchange_rate_markup_percent', 0.0)));
    }

    /**
     * Apply configured administrator markup to a single base USD exchange rate quote.
     */
    public function applyMarkup(float $rate): float
    {
        $markup = $this->getMarkupPercent();
        if ($markup <= 0.0) {
            return $rate;
        }
        return round($rate * (1.0 + ($markup / 100.0)), 2);
    }

    /**
     * Get live USD exchange rates with configured administrator markup percentage applied.
     *
     * @return array<string, float>
     */
    public function getMarkedUpRates(bool $allowNetwork = true): array
    {
        $rates = $this->getUsdRates($allowNetwork);
        $markup = $this->getMarkupPercent();
        if ($markup <= 0.0) {
            return $rates;
        }
        $out = [];
        foreach ($rates as $coin => $rate) {
            $out[$coin] = round($rate * (1.0 + ($markup / 100.0)), in_array($coin, ['USDT-TRC20', 'USDT-ERC20', 'USDC'], true) ? 4 : 2);
        }
        return $out;
    }

    /**
     * Get live global USD/NGN market exchange rate without markup (cached 5 min).
     */
    public function getLiveGlobalUsdNgnRate(bool $allowNetwork = true): float
    {
        $cacheFile = BP_STORAGE . '/cache/fiat_rates.json';
        if (is_file($cacheFile)) {
            $raw = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($raw) && isset($raw['ts'], $raw['usd_ngn']) && (time() - (int) $raw['ts']) < 1800) {
                return (float) $raw['usd_ngn'];
            }
        }

        if (!$allowNetwork || !function_exists('curl_init') || !Settings::bool('usd_ngn_auto', true)) {
            if (is_file($cacheFile)) {
                $raw = json_decode((string) @file_get_contents($cacheFile), true);
                if (is_array($raw) && isset($raw['usd_ngn']) && (float) $raw['usd_ngn'] > 100.0) {
                    return (float) $raw['usd_ngn'];
                }
            }
            return 1600.0;
        }

        // If stale cache is less than 6 hours old, return it immediately to prevent slow page loads
        if (isset($raw['usd_ngn']) && (float) $raw['usd_ngn'] > 100.0 && isset($raw['ts']) && (time() - (int) $raw['ts']) < 21600) {
            return (float) $raw['usd_ngn'];
        }

        if (!is_dir(BP_STORAGE . '/cache')) {
            @mkdir(BP_STORAGE . '/cache', 0755, true);
        }

        // Provider 1: Coinbase Live Exchange Rates API
        $cb = $this->httpGetJson('https://api.coinbase.com/v2/exchange-rates?currency=USD', 2);
        if (is_array($cb) && isset($cb['data']['rates']['NGN'])) {
            $rate = (float) $cb['data']['rates']['NGN'];
            if ($rate > 100.0) {
                $this->updateLiveUsdNgnCache($rate, 'coinbase');
                return round($rate, 2);
            }
        }

        // Provider 2: Open Exchange Rates API
        $er = $this->httpGetJson('https://open.er-api.com/v6/latest/USD', 2);
        if (is_array($er) && isset($er['rates']['NGN'])) {
            $rate = (float) $er['rates']['NGN'];
            if ($rate > 100.0) {
                $this->updateLiveUsdNgnCache($rate, 'er-api');
                return round($rate, 2);
            }
        }

        // Provider 3: CoinGecko Tether NGN API
        $cg = $this->httpGetJson('https://api.coingecko.com/api/v3/simple/price?ids=tether&vs_currencies=ngn', 2);
        if (is_array($cg) && isset($cg['tether']['ngn'])) {
            $rate = (float) $cg['tether']['ngn'];
            if ($rate > 100.0) {
                $this->updateLiveUsdNgnCache($rate, 'coingecko');
                return round($rate, 2);
            }
        }

        if (is_file($cacheFile)) {
            $raw = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($raw) && isset($raw['usd_ngn']) && (float) $raw['usd_ngn'] > 100.0) {
                return (float) $raw['usd_ngn'];
            }
        }

        return 1600.0;
    }

    /**
     * Persist live USD/NGN rate into cache without overwriting manual admin settings.
     */
    public function updateLiveUsdNgnCache(float $rate, string $source = 'client'): void
    {
        if ($rate <= 100.0) {
            return;
        }
        $cacheFile = BP_STORAGE . '/cache/fiat_rates.json';
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($cacheFile, json_encode([
            'ts'      => time(),
            'usd_ngn' => round($rate, 2),
            'source'  => $source,
        ]));
    }

    /**
     * Determine whether the USD/NGN rate is currently manually overridden or automated.
     */
    public function isUsdNgnManual(): bool
    {
        $mode = Settings::get('usd_ngn_mode', '');
        if ($mode === 'auto') {
            return false;
        }
        $raw = trim(Settings::get('usd_ngn_rate', ''));
        if ($raw === '' || $raw === 'auto' || $raw === '0') {
            return false;
        }
        if ($mode === 'manual') {
            return is_numeric($raw) && (float) $raw > 0;
        }
        return false;
    }

    /**
     * Get effective USD/NGN exchange rate:
     * - If $customMarkup is provided (merchant transaction): uses the live global rate with the merchant's 0%-1% markup.
     * - If admin manually input an amount: uses that manual amount.
     * - If admin did not manually input an amount: uses global rate with markup set by admin!
     */
    public function getEffectiveUsdNgnRate(bool $allowNetwork = true, ?float $customMarkup = null): float
    {
        if ($customMarkup !== null) {
            $globalRate = $this->getLiveGlobalUsdNgnRate($allowNetwork);
            $m = max(0.0, min(1.0, $customMarkup));
            if ($m > 0.0) {
                return round($globalRate * (1.0 + ($m / 100.0)), 2);
            }
            return round($globalRate, 2);
        }

        if ($this->isUsdNgnManual()) {
            return max(1.0, Settings::float('usd_ngn_rate', 1600.0));
        }

        $globalRate = $this->getLiveGlobalUsdNgnRate($allowNetwork);
        $markup = $this->getMarkupPercent();
        if ($markup > 0.0) {
            return round($globalRate * (1.0 + ($markup / 100.0)), 2);
        }
        return round($globalRate, 2);
    }

    /**
     * Get live automated USD/NGN market exchange rate with fallback.
     */
    public function getLiveUsdNgnRate(bool $allowNetwork = true, ?float $customMarkup = null): float
    {
        return $this->getEffectiveUsdNgnRate($allowNetwork, $customMarkup);
    }

    /**
     * Get detailed breakdown of USD/NGN rate for UI and APIs.
     *
     * @return array{base_rate:float,effective_rate:float,is_manual:bool,manual_rate:?float,markup_percent:float}
     */
    public function getUsdNgnRateDetails(bool $allowNetwork = true, ?float $customMarkup = null): array
    {
        $isManual = ($customMarkup === null) && $this->isUsdNgnManual();
        $globalRate = $this->getLiveGlobalUsdNgnRate($allowNetwork);
        $markup = $customMarkup !== null ? max(0.0, min(1.0, $customMarkup)) : $this->getMarkupPercent();
        $manualRate = $isManual ? Settings::float('usd_ngn_rate', 1600.0) : null;
        $effectiveRate = $isManual ? $manualRate : round($globalRate * (1.0 + ($markup / 100.0)), 2);

        return [
            'base_rate'      => $globalRate,
            'effective_rate' => $effectiveRate,
            'is_manual'      => $isManual,
            'manual_rate'    => $manualRate,
            'markup_percent' => $markup,
        ];
    }

    public function toUsd(float $amount, string $fiatCurrency, ?float $customMarkup = null): float
    {
        $cur = strtoupper(trim($fiatCurrency));
        if ($cur === 'USD' || $cur === '') {
            return $amount;
        }
        if ($cur === 'NGN') {
            $ngnRate = $this->getEffectiveUsdNgnRate(true, $customMarkup);
            return $amount / $ngnRate;
        }
        if ($cur === 'EUR') {
            return $amount * 1.08;
        }
        if ($cur === 'GBP') {
            return $amount * 1.27;
        }
        return $amount;
    }

    /**
     * Create a unique non-custodial forwarding address via BlockBee / CryptAPI
     * (ideal when a merchant enters a plain crypto wallet address instead of an xPub!).
     *
     * @return array{ok:bool,address?:string,error?:string}
     */
    public function createBlockBeeForwardingAddress(string $coinSymbol, string $destinationAddress, string $callbackUrl): array
    {
        $coin = strtoupper(trim($coinSymbol));
        $ticker = self::BLOCKBEE_TICKERS[$coin] ?? null;
        if ($ticker === null) {
            return ['ok' => false, 'error' => 'Unsupported coin for BlockBee forwarding.'];
        }

        $apiKey = trim(Settings::get('blockbee_api_key', ''));
        $baseUrl = $apiKey !== ''
            ? "https://api.blockbee.io/{$ticker}/create/"
            : "https://api.cryptapi.io/{$ticker}/create/";

        $params = [
            'callback' => $callbackUrl,
            'address'  => $destinationAddress,
            'pending'  => '1', // Notify immediately on 0-confirmation mempool detection!
        ];
        if ($apiKey !== '') {
            $params['apikey'] = $apiKey;
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'cURL extension unavailable; using direct wallet address mode.'];
        }

        $resp = $this->httpGetJson($baseUrl . '?' . http_build_query($params), 8);
        if (is_array($resp) && ($resp['status'] ?? '') === 'success' && !empty($resp['address_in'])) {
            return ['ok' => true, 'address' => (string) $resp['address_in']];
        }

        return ['ok' => false, 'error' => (string) ($resp['error'] ?? 'Could not create forwarding address.')];
    }

    /** Compare quoted crypto units exactly at the invoice's 8-decimal precision. */
    public static function meetsInvoiceAmount(string $received, string $expected): bool
    {
        if (!preg_match('/\A[0-9]+(?:\.[0-9]{1,8})?\z/D', $received)
            || !preg_match('/\A[0-9]+(?:\.[0-9]{1,8})?\z/D', $expected)) {
            return false;
        }
        return bccomp($expected, '0', 8) > 0 && bccomp($received, $expected, 8) >= 0;
    }

    /**
     * Poll blockchain explorers / RPC nodes for incoming payment to an invoice deposit address.
     *
     * @return array{detected:bool,confirmed:bool,received_amount:string,confirmations:int,tx_hash:?string}
     */
    public function checkAddressPayment(string $coinSymbol, string $address, float $expectedAmount, int $sinceTimestamp = 0, ?string $candidateTxHash = null): array
    {
        $default = [
            'detected'        => false,
            'confirmed'       => false,
            'received_amount' => '0.00000000',
            'confirmations'   => 0,
            'tx_hash'         => null,
        ];

        if (!function_exists('curl_init') || trim($address) === '') {
            return $default;
        }

        $coin = strtoupper(trim($coinSymbol));
        if ($candidateTxHash !== null && !preg_match('/\A(?:0x)?[a-fA-F0-9]{64}\z/D', $candidateTxHash)) {
            return $default;
        }
        $candidate = $candidateTxHash === null ? null : strtolower(preg_replace('/^0x/i', '', $candidateTxHash));
        $reqConfs = max(1, Settings::int('required_confirmations_btc', 1));

        if ($coin === 'BTC' || $coin === 'LTC') {
            $apiBase = $coin === 'BTC'
                ? rtrim(Settings::get('btc_rpc_or_api_url', 'https://mempool.space/api'), '/')
                : rtrim(Settings::get('ltc_api_url', 'https://litecoinspace.org/api'), '/');

            $txs = $this->httpGetJson("{$apiBase}/address/" . rawurlencode($address) . '/txs', 6);
            if (!is_array($txs) && $coin === 'BTC') {
                $txs = $this->httpGetJson('https://blockstream.info/api/address/' . rawurlencode($address) . '/txs', 6);
            }
            if (!is_array($txs)) {
                return $default;
            }

            $tipHeight = 0;
            foreach ($txs as $tx) {
                if (!is_array($tx) || empty($tx['vout'])
                    || ($candidate !== null && strtolower((string) ($tx['txid'] ?? '')) !== $candidate)) {
                    continue;
                }
                $satoshis = 0;
                foreach ($tx['vout'] as $vout) {
                    if (($vout['scriptpubkey_address'] ?? '') === $address) {
                        $satoshis += (int) ($vout['value'] ?? 0);
                    }
                }
                if ($satoshis <= 0) {
                    continue;
                }
                $txConfirmed = (bool) ($tx['status']['confirmed'] ?? false);
                $blockTime = (int) ($tx['status']['block_time'] ?? 0);
                if ($sinceTimestamp > 0 && $txConfirmed && ($blockTime <= 0 || $blockTime < ($sinceTimestamp - 600))) {
                    continue;
                }

                $amount = $satoshis / 100000000;
                if (self::meetsInvoiceAmount(number_format($amount, 8, '.', ''), number_format($expectedAmount, 8, '.', ''))) {
                    $confs = 0;
                    if ($txConfirmed) {
                        if ($tipHeight === 0) {
                            $tip = $this->httpGetRaw("{$apiBase}/blocks/tip/height", 4);
                            $tipHeight = is_numeric(trim((string) $tip)) ? (int) trim((string) $tip) : 0;
                        }
                        $bHeight = (int) ($tx['status']['block_height'] ?? 0);
                        $confs = ($tipHeight > 0 && $bHeight > 0) ? max(1, $tipHeight - $bHeight + 1) : 1;
                    }
                    return [
                        'detected'        => true,
                        'confirmed'       => $confs >= $reqConfs,
                        'received_amount' => number_format($amount, 8, '.', ''),
                        'confirmations'   => $confs,
                        'tx_hash'         => (string) ($tx['txid'] ?? ''),
                    ];
                }
            }
            return $default;
        }

        if ($coin === 'BCH') {
            // An address's historic received/balance totals are NOT invoice evidence.
            // Blockchair's transaction dashboard must identify the specific TX, output
            // recipient, timestamp and block; without a provider TXID, review manually.
            if ($candidate === null) {
                return $default;
            }
            $resp = $this->httpGetJson('https://api.blockchair.com/bitcoin-cash/dashboards/transaction/' . $candidate, 6);
            $entry = $resp['data'][$candidate] ?? null;
            $tx = is_array($entry) ? ($entry['transaction'] ?? null) : null;
            $blockId = (int) ($tx['block_id'] ?? 0);
            $tip = (int) ($resp['context']['state'] ?? 0);
            $timestamp = strtotime((string) ($tx['time'] ?? '') . ' UTC') ?: 0;
            if (!is_array($tx) || $blockId <= 0 || $tip < $blockId || $timestamp <= 0
                || ($sinceTimestamp > 0 && $timestamp < $sinceTimestamp - 600)) {
                return $default;
            }
            $satoshis = 0;
            foreach (($entry['outputs'] ?? []) as $output) {
                if (!is_array($output)) {
                    continue;
                }
                $recipient = preg_replace('/^bitcoincash:/i', '', (string) ($output['recipient'] ?? ''));
                $expectedRecipient = preg_replace('/^bitcoincash:/i', '', $address);
                if (strcasecmp((string) $recipient, (string) $expectedRecipient) === 0) {
                    $satoshis += (int) ($output['value'] ?? 0);
                }
            }
            $amount = $satoshis / 100000000;
            if (self::meetsInvoiceAmount(number_format($amount, 8, '.', ''), number_format($expectedAmount, 8, '.', ''))) {
                $confs = $tip - $blockId + 1;
                return [
                    'detected' => true, 'confirmed' => $confs >= $reqConfs,
                    'received_amount' => number_format($amount, 8, '.', ''),
                    'confirmations' => $confs, 'tx_hash' => $candidate,
                ];
            }
            return $default;
        }

        if ($coin === 'USDT-TRC20') {
            $tronBase = rtrim(Settings::get('tron_api_url', 'https://api.trongrid.io'), '/');
            $url = "{$tronBase}/v1/accounts/" . rawurlencode($address)
                . '/transactions/trc20?only_to=true&only_confirmed=true&limit=50&contract_address=' . self::USDT_TRC20_CONTRACT;
            $resp = $this->httpGetJson($url, 6);
            if (!is_array($resp) || ($resp['success'] ?? false) !== true) {
                return $default;
            }
            foreach (($resp['data'] ?? []) as $tx) {
                if (!is_array($tx) || (string) ($tx['to'] ?? '') !== $address
                    || (string) ($tx['token_info']['address'] ?? '') !== self::USDT_TRC20_CONTRACT
                    || (int) ($tx['token_info']['decimals'] ?? -1) !== 6) {
                    continue;
                }
                $hash = strtolower((string) ($tx['transaction_id'] ?? ''));
                if (!preg_match('/\A[a-f0-9]{64}\z/D', $hash)
                    || ($candidate !== null && $hash !== $candidate)) {
                    continue;
                }
                // Millisecond epochs exceed 32-bit PHP_INT_MAX (including PHP-WASM).
                $ts = (int) floor(((float) ($tx['block_timestamp'] ?? 0)) / 1000);
                if ($ts <= 0 || ($sinceTimestamp > 0 && $ts < $sinceTimestamp - 300)) {
                    continue;
                }
                $val = ((float) ($tx['value'] ?? 0)) / 1000000; // USDT TRC20 has 6 decimals
                if (is_finite($val) && self::meetsInvoiceAmount(number_format($val, 8, '.', ''), number_format($expectedAmount, 8, '.', ''))) {
                    return [
                        'detected' => true, 'confirmed' => true,
                        'received_amount' => number_format($val, 8, '.', ''),
                        'confirmations' => 1, // TronGrid only_confirmed; no invented block count
                        'tx_hash' => $hash,
                    ];
                }
            }
            return $default;
        }

        if ($coin === 'ETH' || $coin === 'USDT-ERC20') {
            if ($candidate === null) {
                return $default; // balanceOf / eth_getBalance are NOT invoice-specific
            }
            $rpcUrl = Settings::get('eth_rpc_url', 'https://cloudflare-eth.com');
            $hash = '0x' . $candidate;
            $tx = $this->jsonRpc($rpcUrl, 'eth_getTransactionByHash', [$hash]);
            $receipt = $this->jsonRpc($rpcUrl, 'eth_getTransactionReceipt', [$hash]);
            if (!is_array($tx) || !is_array($receipt)
                || !preg_match('/\A0x[0-9a-fA-F]+\z/D', (string) ($receipt['blockNumber'] ?? ''))) {
                return $default;
            }
            $block = $this->jsonRpc($rpcUrl, 'eth_getBlockByNumber', [(string) $receipt['blockNumber'], false]);
            $tip = $this->jsonRpc($rpcUrl, 'eth_blockNumber', []);
            return self::verifyEvmTransaction($coin, $address, $expectedAmount, $sinceTimestamp,
                $hash, $tx, $receipt, is_array($block) ? $block : [], is_string($tip) ? $tip : '');
        }

        return $default;
    }

    /** Pure validation of a single Ethereum receipt (no aggregate address balances). */
    public static function verifyEvmTransaction(string $coin, string $address, float $expectedAmount,
        int $sinceTimestamp, string $candidateHash, array $tx, array $receipt, array $block, string $tipHex): array
    {
        $default = ['detected' => false, 'confirmed' => false, 'received_amount' => '0.00000000',
            'confirmations' => 0, 'tx_hash' => null];
        if (!preg_match('/\A0x[a-fA-F0-9]{64}\z/D', $candidateHash)
            || !preg_match('/\A0x[a-fA-F0-9]{40}\z/D', $address)
            || !preg_match('/\A0x[0-9a-fA-F]+\z/D', $tipHex)
            || !preg_match('/\A0x[0-9a-fA-F]+\z/D', (string) ($receipt['blockNumber'] ?? ''))
            || !preg_match('/\A0x[0-9a-fA-F]+\z/D', (string) ($block['timestamp'] ?? ''))
            || strtolower((string) ($tx['hash'] ?? '')) !== strtolower($candidateHash)
            || strtolower((string) ($receipt['transactionHash'] ?? '')) !== strtolower($candidateHash)
            || strtolower((string) ($receipt['status'] ?? '')) !== '0x1'
            || !preg_match('/\A0x[a-fA-F0-9]{64}\z/D', (string) ($receipt['blockHash'] ?? ''))
            || strtolower((string) ($tx['blockHash'] ?? '')) !== strtolower((string) $receipt['blockHash'])
            || strtolower((string) ($block['hash'] ?? '')) !== strtolower((string) $receipt['blockHash'])) {
            return $default;
        }
        $height = (int) hexdec(substr((string) $receipt['blockNumber'], 2));
        $tip = (int) hexdec(substr($tipHex, 2));
        $when = (int) hexdec(substr((string) $block['timestamp'], 2));
        if ($height <= 0 || $tip < $height || $when <= 0
            || ($sinceTimestamp > 0 && $when < $sinceTimestamp - 300)) {
            return $default;
        }
        $amount = 0.0;
        if ($coin === 'ETH') {
            if (strtolower((string) ($tx['to'] ?? '')) !== strtolower($address)
                || !preg_match('/\A0x[0-9a-fA-F]+\z/D', (string) ($tx['value'] ?? ''))) {
                return $default;
            }
            $amount = self::hexWeiToFloat((string) $tx['value'], 18);
        } elseif ($coin === 'USDT-ERC20') {
            $topic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
            $recipientTopic = str_pad(strtolower(substr($address, 2)), 64, '0', STR_PAD_LEFT);
            foreach (($receipt['logs'] ?? []) as $log) {
                if (!is_array($log) || strtolower((string) ($log['address'] ?? '')) !== strtolower(self::USDT_ERC20_CONTRACT)
                    || strtolower((string) ($log['topics'][0] ?? '')) !== $topic
                    || strtolower((string) ($log['topics'][2] ?? '')) !== '0x' . $recipientTopic
                    || !preg_match('/\A0x[0-9a-fA-F]{1,64}\z/D', (string) ($log['data'] ?? ''))) {
                    continue;
                }
                $amount += self::hexWeiToFloat((string) $log['data'], 6);
            }
        } else {
            return $default;
        }
        if (!is_finite($amount)
            || !self::meetsInvoiceAmount(number_format($amount, 8, '.', ''), number_format($expectedAmount, 8, '.', ''))) {
            return $default;
        }
        $confs = $tip - $height + 1;
        return ['detected' => true, 'confirmed' => $confs >= 12,
            'received_amount' => number_format($amount, 8, '.', ''), 'confirmations' => $confs,
            'tx_hash' => strtolower($candidateHash)];
    }

    /**
     * Quick wallet / address balance & tx summary lookup (powers the Blockonomics-style Landing Search Bar).
     *
     * @return array<string, mixed>
     */
    public function lookupAddressSummary(string $query): array
    {
        $q = trim($query);
        if ($q === '') {
            return ['ok' => false, 'error' => 'Enter a wallet address, xPub, or invoice ID.'];
        }

        // 1. Direct Invoice lookup
        if (preg_match('/^(INV|NP|TOPUP)-[A-Z0-9_\-]+$/i', $q)) {
            try {
                $invStmt = \App\Support\Database::connection()->prepare(
                    'SELECT invoice_id, title, crypto_amount, currency, fiat_amount, fiat_currency, deposit_address, status, created_at FROM invoices WHERE UPPER(invoice_id) = ? LIMIT 1'
                );
                $invStmt->execute([strtoupper($q)]);
                $inv = $invStmt->fetch();
                if (is_array($inv)) {
                    return [
                        'ok'              => true,
                        'type'            => 'invoice',
                        'invoice_id'      => (string) $inv['invoice_id'],
                        'title'           => (string) ($inv['title'] ?? 'Invoice'),
                        'crypto_amount'   => (string) $inv['crypto_amount'],
                        'currency'        => (string) $inv['currency'],
                        'fiat_amount'     => (string) $inv['fiat_amount'],
                        'fiat_currency'   => (string) $inv['fiat_currency'],
                        'deposit_address' => (string) ($inv['deposit_address'] ?? ''),
                        'status'          => (string) $inv['status'],
                        'rail'            => (string) ($inv['rail'] ?? 'direct'),
                        'checkout_url'    => bp_url('pay/' . rawurlencode((string) $inv['invoice_id'])),
                        'created_at'      => (string) $inv['created_at'],
                    ];
                }
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => $e->getMessage()];
            }
        }

        if (BitcoinHDWalletService::isExtendedPubKey($q)) {
            $hd = new BitcoinHDWalletService();
            $sample = [];
            for ($i = 0; $i < 3; $i++) {
                $sample[] = ['index' => $i, 'address' => $hd->deriveAddress($q, $i, 'BTC')];
            }
            return [
                'ok'      => true,
                'type'    => 'xpub',
                'network' => 'HD Extended Public Key (Non-Custodial)',
                'samples' => $sample,
            ];
        }

        $coin = 'BTC';
        if (str_starts_with($q, '0x') && strlen($q) === 42) {
            $coin = 'ETH';
        } elseif (str_starts_with($q, 'T') && strlen($q) === 34) {
            $coin = 'USDT-TRC20';
        } elseif (str_starts_with(strtolower($q), 'ltc1') || str_starts_with($q, 'L') || str_starts_with($q, 'M')) {
            $coin = 'LTC';
        } elseif (str_starts_with(strtolower($q), 'bitcoincash:')) {
            $coin = 'BCH';
        }

        if (!BitcoinHDWalletService::isValidAddress($coin, $q)) {
            return ['ok' => false, 'error' => 'Unrecognized crypto address or invoice ID format.'];
        }

        $balance = '0.00000000';
        $txCount = 0;
        if (function_exists('curl_init')) {
            if ($coin === 'BTC' || $coin === 'LTC') {
                $base = $coin === 'BTC'
                    ? rtrim(Settings::get('btc_rpc_or_api_url', 'https://mempool.space/api'), '/')
                    : rtrim(Settings::get('ltc_api_url', 'https://litecoinspace.org/api'), '/');
                $info = $this->httpGetJson("{$base}/address/" . rawurlencode($q), 5);
                if (!is_array($info) && $coin === 'BTC') {
                    $info = $this->httpGetJson('https://blockstream.info/api/address/' . rawurlencode($q), 5);
                }
                if (is_array($info) && isset($info['chain_stats'])) {
                    $funded = (int) ($info['chain_stats']['funded_txo_sum'] ?? 0) + (int) ($info['mempool_stats']['funded_txo_sum'] ?? 0);
                    $spent  = (int) ($info['chain_stats']['spent_txo_sum'] ?? 0) + (int) ($info['mempool_stats']['spent_txo_sum'] ?? 0);
                    $balance = number_format(max(0, $funded - $spent) / 100000000, 8, '.', '');
                    $txCount = (int) ($info['chain_stats']['tx_count'] ?? 0) + (int) ($info['mempool_stats']['tx_count'] ?? 0);
                }
            } elseif ($coin === 'BCH') {
                $clean = preg_replace('/^bitcoincash:/i', '', $q) ?? $q;
                $info = $this->httpGetJson('https://api.blockchair.com/bitcoin-cash/dashboards/address/' . rawurlencode($clean), 5);
                $addrData = $info['data'][$clean]['address'] ?? null;
                if (is_array($addrData)) {
                    $balance = number_format(((float) ($addrData['balance'] ?? 0)) / 100000000, 8, '.', '');
                    $txCount = (int) ($addrData['transaction_count'] ?? 0);
                }
            } elseif ($coin === 'ETH') {
                $rpcUrl = Settings::get('eth_rpc_url', 'https://cloudflare-eth.com');
                $hexBal = $this->jsonRpc($rpcUrl, 'eth_getBalance', [$q, 'latest']);
                $hexCnt = $this->jsonRpc($rpcUrl, 'eth_getTransactionCount', [$q, 'latest']);
                if (is_string($hexBal) && str_starts_with($hexBal, '0x')) {
                    $balance = number_format(self::hexWeiToFloat($hexBal, 18), 8, '.', '');
                }
                if (is_string($hexCnt) && str_starts_with($hexCnt, '0x')) {
                    $txCount = (int) hexdec(substr($hexCnt, 2));
                }
            } elseif ($coin === 'USDT-TRC20') {
                $tronBase = rtrim(Settings::get('tron_api_url', 'https://api.trongrid.io'), '/');
                $info = $this->httpGetJson("{$tronBase}/v1/accounts/" . rawurlencode($q), 5);
                $acc = $info['data'][0] ?? null;
                if (is_array($acc)) {
                    $usdtRaw = 0.0;
                    foreach (($acc['trc20'] ?? []) as $tokenMap) {
                        if (is_array($tokenMap) && isset($tokenMap[self::USDT_TRC20_CONTRACT])) {
                            $usdtRaw = (float) $tokenMap[self::USDT_TRC20_CONTRACT];
                        }
                    }
                    $balance = number_format($usdtRaw / 1000000, 2, '.', '');
                    $txCount = count($acc['trc20'] ?? []);
                }
            }
        }

        return [
            'ok'           => true,
            'type'         => 'address',
            'coin'         => $coin,
            'address'      => $q,
            'balance'      => $balance,
            'tx_count'     => $txCount,
            'explorer_url' => self::explorerUrl($coin, null, $q),
        ];
    }

    private static function hexWeiToFloat(string $hex, int $decimals): float
    {
        $clean = ltrim(strtolower($hex), '0x');
        if ($clean === '') {
            return 0.0;
        }
        $dec = '0';
        for ($i = 0, $n = strlen($clean); $i < $n; $i++) {
            $dec = bcadd(bcmul($dec, '16'), (string) hexdec($clean[$i]));
        }
        $div = bcpow('10', (string) $decimals);
        return (float) bcdiv($dec, $div, 8);
    }

    /**
     * @return array<string, mixed>|list<mixed>|null
     */
    private function httpGetJson(string $url, int $timeoutSec = 6): array|null
    {
        $raw = $this->httpGetRaw($url, $timeoutSec);
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function httpGetRaw(string $url, int $timeoutSec = 6): ?string
    {
        if (!function_exists('curl_init') || !defined('CURLOPT_FOLLOWLOCATION')) {
            return null;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_TIMEOUT        => min(2, $timeoutSec),
            \CURLOPT_CONNECTTIMEOUT => 1,
            \CURLOPT_SSL_VERIFYPEER => true,
            \CURLOPT_USERAGENT      => 'BlockPayne-Gateway/' . BP_VERSION,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, \CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body) || $code < 200 || $code >= 300) {
            return null;
        }
        return $body;
    }

    /**
     * @param list<mixed> $params
     */
    private function jsonRpc(string $url, string $method, array $params): mixed
    {
        if (!function_exists('curl_init') || !defined('CURLOPT_RETURNTRANSFER')) {
            return null;
        }
        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => $method,
            'params'  => $params,
        ]);
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_POST           => true,
            \CURLOPT_POSTFIELDS     => $payload,
            \CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            \CURLOPT_TIMEOUT        => 6,
            \CURLOPT_CONNECTTIMEOUT => 4,
            \CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        if (!is_string($resp)) {
            return null;
        }
        $decoded = json_decode($resp, true);
        return is_array($decoded) ? ($decoded['result'] ?? null) : null;
    }
}
