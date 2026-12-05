<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Settings;

/**
 * Live Payhub Fiat Gateway Client (for Merchant Prefund Credit Top-Ups).
 *
 * Official Payhub API contract:
 * - POST {base}/api/transaction/initialize (Authorization: Bearer sk_live_..., amount in kobo)
 * - GET  {base}/api/transaction/verify/{reference}
 * - Webhook X-Payhub-Signature = HMAC-SHA256(raw JSON body, secret_key)
 */
final class PayhubService
{
    public function isConfigured(): bool
    {
        return Settings::bool('payhub_enabled')
            && trim(Settings::get('payhub_secret_key', '')) !== ''
            && $this->secureBaseUrl() !== null;
    }

    private function secureBaseUrl(): ?string
    {
        $raw = trim((string) Settings::get('payhub_base_url', ''));
        $url = rtrim($raw !== '' ? $raw : 'https://merchant.payhub.com.ng', '/');
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return null;
        }
        return $url;
    }

    public function baseUrl(): string
    {
        return $this->secureBaseUrl() ?? '';
    }

    public function inlineScriptUrl(): string
    {
        $base = $this->baseUrl();
        return ($base !== '' ? $base : 'https://merchant.payhub.com.ng') . '/inline.js';
    }

    /**
     * Fetch or estimate PayHub's transaction fee for a given NGN deposit amount.
     *
     * @return array{fee:float,fee_kobo:int,total:float,total_kobo:int,source:string}
     */
    public function fetchFeeQuote(float $amountNgn): array
    {
        $amount = max(0.0, round($amountNgn, 2));
        $base = $this->baseUrl();
        $secretKey = trim(Settings::get('payhub_secret_key', ''));

        // Attempt live API fee lookup if cURL and HTTPS base are ready
        if ($base !== '' && function_exists('curl_init') && $amount > 0) {
            $ch = curl_init($base . '/api/transaction/fee?amount=' . rawurlencode((string) $amount) . '&amount_unit=naira');
            if ($ch !== false) {
                $headers = ['Accept: application/json'];
                if ($secretKey !== '') {
                    $headers[] = 'Authorization: Bearer ' . $secretKey;
                }
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER     => $headers,
                    CURLOPT_TIMEOUT        => 4,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                $raw = curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if (is_string($raw) && $httpCode >= 200 && $httpCode < 300) {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded) && !empty($decoded['status']) && is_array($decoded['data'] ?? null)
                        && isset($decoded['data']['fee']) && is_numeric($decoded['data']['fee'])) {
                        $fee = round((float) $decoded['data']['fee'], 2);
                        $total = round((float) ($decoded['data']['total'] ?? ($amount + $fee)), 2);
                        return [
                            'fee'        => $fee,
                            'fee_kobo'   => (int) ($decoded['data']['fee_kobo'] ?? round($fee * 100)),
                            'total'      => $total,
                            'total_kobo' => (int) ($decoded['data']['total_kobo'] ?? round($total * 100)),
                            'source'     => 'api',
                        ];
                    }
                }
            }
        }

        // Authoritative fallback matching PayHub's published fee structure:
        // 1.5% + ₦100 (flat ₦100 waived below ₦2,500), capped at ₦2,000 maximum fee.
        $percent = 1.5;
        $flat = ($amount < 2500.0) ? 0.0 : 100.0;
        $cap = 2000.0;
        $fee = ($amount * $percent / 100.0) + $flat;
        if ($cap > 0 && $fee > $cap) {
            $fee = $cap;
        }
        $fee = round($fee, 2);
        $total = round($amount + $fee, 2);

        return [
            'fee'        => $fee,
            'fee_kobo'   => (int) round($fee * 100),
            'total'      => $total,
            'total_kobo' => (int) round($total * 100),
            'source'     => 'calculated',
        ];
    }

    /**
     * Compute full NGN quote breakdown for a USD prefund deposit, including live FX and PayHub fees.
     *
     * @return array{rate:float,usd_amount:float,base_ngn:float,base_kobo:int,fee_ngn:float,fee_kobo:int,total_billed_ngn:float,total_billed_kobo:int,fee_bearer:string}
     */
    public function quoteNgnDetails(float $usdAmount): array
    {
        $node = new BlockchainNodeService();
        $rate = (float) $node->getLiveUsdNgnRate(true);
        $baseNgn = round($usdAmount * $rate, 2);
        $baseKobo = (int) round($baseNgn * 100);

        $feeData = $this->fetchFeeQuote($baseNgn);
        $feeNgn = (float) $feeData['fee'];
        $feeKobo = (int) $feeData['fee_kobo'];

        $feeBearer = Settings::get('payhub_fee_bearer', 'merchant');
        if ($feeBearer === 'merchant') {
            $totalBilledNgn = round($baseNgn + $feeNgn, 2);
            $totalBilledKobo = (int) round($totalBilledNgn * 100);
        } else {
            $totalBilledNgn = $baseNgn;
            $totalBilledKobo = $baseKobo;
        }

        return [
            'rate'              => $rate,
            'usd_amount'        => $usdAmount,
            'base_ngn'          => $baseNgn,
            'base_kobo'         => $baseKobo,
            'fee_ngn'           => $feeNgn,
            'fee_kobo'          => $feeKobo,
            'total_billed_ngn'  => $totalBilledNgn,
            'total_billed_kobo' => $totalBilledKobo,
            'fee_bearer'        => $feeBearer,
        ];
    }

    public function quoteNgnKobo(float $usdAmount): int
    {
        $details = $this->quoteNgnDetails($usdAmount);
        $minor = $details['total_billed_kobo'];
        return is_finite($minor) && $minor >= 100 && $minor <= PHP_INT_MAX ? (int) $minor : 0;
    }

    /**
     * Initialize a live Payhub transaction for NGN equivalent of a USD prefund top-up.
     *
     * @return array{ok:bool,authorization_url?:string,reference?:string,amount_ngn?:float,amount_kobo?:int,public_key?:string,inline_script?:string,error?:string}
     */
    public function initializeTopUp(string $email, string $name, string $reference, int $amountKobo, ?float $amountNgn = null): array
    {
        $amountNgn = $amountNgn !== null ? round($amountNgn, 2) : round($amountKobo / 100, 2);

        $secretKey = trim(Settings::get('payhub_secret_key', ''));
        $publicKey = trim(Settings::get('payhub_public_key', ''));
        $base = $this->baseUrl();

        if ($secretKey === '' || $base === '' || $amountKobo <= 0) {
            return [
                'ok'    => false,
                'error' => 'Payhub requires a live secret key, HTTPS base URL and valid payment amount. Configure it in Admin -> Gateway Setup.',
            ];
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'Server PHP cURL extension is required for live Payhub API requests.'];
        }

        $ch = curl_init($base . '/api/transaction/initialize');
        if ($ch === false) {
            return ['ok' => false, 'error' => 'Unable to initialize HTTP client for Payhub.'];
        }

        // Pass amount in Naira with explicit amount_unit=naira (and amount_kobo)
        // to prevent PayHub from mistaking kobo units for whole Naira!
        $postFields = http_build_query([
            'email'        => $email,
            'name'         => $name,
            'amount'       => $amountNgn,
            'amount_unit'  => 'naira',
            'amount_kobo'  => $amountKobo,
            'reference'    => $reference,
            'callback_url' => bp_abs_url('dashboard?tab=prefund&payhub_ref=' . rawurlencode($reference)),
        ]);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $secretKey,
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($raw) || $httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'error' => 'Payhub gateway rejected initialization (HTTP ' . $httpCode . '). Check your live secret key.'];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['status']) || empty($decoded['data']['authorization_url'])) {
            return ['ok' => false, 'error' => (string) ($decoded['message'] ?? 'Unexpected response from Payhub.')];
        }

        $effectiveRef = !empty($decoded['data']['reference']) && is_string($decoded['data']['reference'])
            ? trim($decoded['data']['reference'])
            : $reference;

        $authorizationUrl = (string) $decoded['data']['authorization_url'];
        $parts = parse_url($authorizationUrl);
        if (!filter_var($authorizationUrl, FILTER_VALIDATE_URL) || !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $authorizationUrl)) {
            return ['ok' => false, 'error' => 'Payhub returned an invalid HTTPS checkout URL.'];
        }

        return [
            'ok'                => true,
            'authorization_url' => $authorizationUrl,
            'reference'         => $effectiveRef,
            'access_code'       => (string) ($decoded['data']['access_code'] ?? ''),
            'amount_ngn'        => $amountNgn,
            'amount_kobo'       => $amountKobo,
            'public_key'        => $publicKey,
            'inline_script'     => $this->inlineScriptUrl(),
        ];
    }

    /**
     * Authoritatively verify a live Payhub transaction reference (`paid === true` or `data.status === 'success'`).
     *
     * @return array{ok:bool,paid:bool,amount_kobo:int,currency:string,message:string}
     */
    public function verifyTransaction(string $reference): array
    {
        $secretKey = trim(Settings::get('payhub_secret_key', ''));
        if ($secretKey === '' || $this->secureBaseUrl() === null || !function_exists('curl_init')) {
            return ['ok' => false, 'paid' => false, 'amount_kobo' => 0, 'currency' => 'NGN', 'message' => 'Payhub live secret key and HTTPS URL are required.'];
        }

        $url = $this->baseUrl() . '/api/transaction/verify/' . rawurlencode($reference);
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'paid' => false, 'amount_kobo' => 0, 'currency' => 'NGN', 'message' => 'cURL initialization failed.'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $secretKey,
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        if (!is_string($raw)) {
            return ['ok' => false, 'paid' => false, 'amount_kobo' => 0, 'currency' => 'NGN', 'message' => 'Empty response from Payhub.'];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['status'])) {
            return ['ok' => false, 'paid' => false, 'amount_kobo' => 0, 'currency' => 'NGN', 'message' => (string) ($decoded['message'] ?? 'Verification failed.')];
        }

        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        if ((string) ($data['reference'] ?? '') !== $reference) {
            return ['ok' => false, 'paid' => false, 'amount_kobo' => 0, 'currency' => '', 'message' => 'Payhub returned a different transaction reference.'];
        }
        $paid = ($decoded['paid'] ?? false) === true
            || ($data['paid'] ?? false) === true
            || strtolower((string) ($data['status'] ?? '')) === 'success';
        // Never truncate a fractional/malformed gateway amount into an apparently
        // exact match with the original NGN minor-unit quote.
        $amountKobo = filter_var($data['amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($paid && $amountKobo === false) {
            return ['ok' => false, 'paid' => false, 'amount_kobo' => 0,
                'currency' => '', 'message' => 'Payhub returned a non-integer payment amount.'];
        }

        return [
            'ok'          => true,
            'paid'        => $paid,
            'amount_kobo' => $amountKobo === false ? 0 : $amountKobo,
            'currency'    => (string) ($data['currency'] ?? ''),
            'message'     => (string) ($decoded['message'] ?? 'Verified'),
        ];
    }

    /**
     * Verify HMAC-SHA256 webhook signature from `X-Payhub-Signature`.
     */
    public function verifyWebhookSignature(string $rawBody, string $signatureHeader, ?string $explicitSecret = null): bool
    {
        $secret = trim($explicitSecret ?? Settings::get('payhub_secret_key', ''));
        $sig = trim($signatureHeader);
        if ($secret === '' || $sig === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, $sig);
    }
}
