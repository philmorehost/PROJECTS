<?php
declare(strict_types=1);

namespace App\Services\Providers;

/**
 * NOWPayments adapter for the processed checkout rail.
 *
 * Quoting starts with USD-priced payments only: the provider's public estimate
 * list includes NGN, but that does not establish support for `price_currency`
 * on `POST /v1/payment`, so NGN never gets improvised from a static rate here.
 */
final class NowPaymentsProvider implements PaymentProvider
{
    public function name(): string
    {
        return 'nowpayments';
    }

    /** @return array<string,string> */
    public function supportedPairs(): array
    {
        return NowPaymentsClient::assetMap();
    }

    public function create(string $apiKey, array $request): array
    {
        $empty = [
            'ok' => false, 'ambiguous' => false, 'error' => '', 'payment_id' => '',
            'address' => '', 'memo' => '', 'pay_amount' => '', 'pay_currency' => '',
            'network' => '', 'status' => '', 'raw' => [],
        ];

        $priceCurrency = strtolower(trim((string) ($request['price_currency'] ?? 'usd')));
        if ($priceCurrency !== 'usd') {
            return ['error' => 'Provider checkout is quoted in USD only.'] + $empty;
        }
        $payCurrency = strtolower(trim((string) ($request['pay_currency'] ?? '')));
        if (!NowPaymentsClient::isAllowedAsset($payCurrency)) {
            return ['error' => 'That asset is not enabled for provider checkout.'] + $empty;
        }
        $amount = (string) ($request['price_amount'] ?? '');
        if (!preg_match('/\A[0-9]{1,9}(\.[0-9]{1,2})?\z/', $amount) || (float) $amount <= 0) {
            return ['error' => 'A positive USD amount (two decimals) is required.'] + $empty;
        }
        $orderId = (string) ($request['order_id'] ?? '');
        if (!preg_match('/\A[A-Za-z0-9\-_]{1,100}\z/', $orderId)) {
            return ['error' => 'A BLOCKPAYNE invoice reference is required as the provider order id.'] + $empty;
        }
        $callback = (string) ($request['ipn_callback_url'] ?? '');
        if (!str_starts_with($callback, 'https://')) {
            return ['error' => 'A fixed HTTPS IPN callback URL is required.'] + $empty;
        }

        $payload = [
            'price_amount'      => number_format((float) $amount, 2, '.', ''),
            'price_currency'    => 'usd',
            'pay_currency'      => $payCurrency,
            'order_id'          => $orderId,
            'ipn_callback_url'  => $callback,
        ];
        // Only ever a wallet the account owner already verified — never a caller-supplied address.
        $payout = trim((string) ($request['payout_address'] ?? ''));
        if ($payout !== '') {
            $payload['payout_address'] = $payout;
        }

        $result = NowPaymentsClient::createPayment($apiKey, $payload);
        if (!$result['ok']) {
            return [
                'ok'        => false,
                'ambiguous' => $result['ambiguous'],
                'error'     => $result['error'],
            ] + $empty;
        }

        $data = $result['data'];
        $paymentId = (string) ($data['payment_id'] ?? '');
        $address = (string) ($data['pay_address'] ?? '');
        if (!preg_match('/\A[0-9]{1,30}\z/', $paymentId)) {
            // The provider accepted the call but returned nothing we can watch: do not
            // show an address, and let reconciliation resolve it rather than re-POSTing.
            return ['ambiguous' => true, 'error' => 'The provider response carried no usable payment id.'] + $empty;
        }

        return [
            'ok'           => true,
            'ambiguous'    => false,
            'error'        => '',
            'payment_id'   => $paymentId,
            'address'      => $address,
            'memo'         => (string) ($data['payin_extra_id'] ?? ''),
            'pay_amount'   => (string) ($data['pay_amount'] ?? ''),
            'pay_currency' => strtolower((string) ($data['pay_currency'] ?? $payCurrency)),
            'network'      => (string) ($data['network'] ?? NowPaymentsClient::assetMap()[$payCurrency] ?? ''),
            'status'       => strtolower((string) ($data['payment_status'] ?? 'waiting')),
            'raw'          => $data,
        ];
    }

    public function getStatus(string $apiKey, string $paymentId): array
    {
        $result = NowPaymentsClient::getPayment($apiKey, $paymentId);
        if (!$result['ok']) {
            return ['ok' => false, 'error' => $result['error'], 'status' => '', 'pay_amount' => '', 'pay_address' => '', 'raw' => []];
        }
        $data = $result['data'];
        return [
            'ok'          => true,
            'error'       => '',
            'status'      => strtolower((string) ($data['payment_status'] ?? '')),
            'pay_amount'  => (string) ($data['pay_amount'] ?? $data['actually_paid'] ?? ''),
            'pay_address' => (string) ($data['pay_address'] ?? ''),
            'raw'         => $data,
        ];
    }

    public function normalizeEvent(string $providerStatus): string
    {
        return match (strtolower(trim($providerStatus))) {
            'waiting'                                => 'waiting',
            'confirming', 'confirmed', 'sending'     => 'processing',
            'finished'                              => 'finished',
            'partially_paid'                        => 'underpaid',
            'expired'                               => 'expired',
            'failed'                                => 'failed',
            'refunded'                              => 'refunded',
            default                                 => 'review',
        };
    }

    /**
     * Statuses that are safe to display as terminal without new money moving.
     */
    public static function isTerminal(string $providerStatus): bool
    {
        return in_array(strtolower($providerStatus), ['finished', 'expired', 'failed', 'refunded'], true);
    }
}
