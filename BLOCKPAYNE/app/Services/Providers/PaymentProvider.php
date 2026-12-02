<?php
declare(strict_types=1);

namespace App\Services\Providers;

/**
 * A checkout provider BLOCKPAYNE can create, poll and reconcile payments with.
 *
 * Binding an invoice to the adapter that created it is what lets a later
 * provider switch stay harmless: old invoices keep their provider, account,
 * destination and callbacks forever.
 */
interface PaymentProvider
{
    /** Stable machine name stored on every invoice/attempt row. */
    public function name(): string;

    /** @return array<string,string> pay currency => human network label */
    public function supportedPairs(): array;

    /**
     * Create exactly one provider payment for an invoice.
     *
     * @param array{price_amount:string,price_currency:string,pay_currency:string,order_id:string,ipn_callback_url:string,payout_address?:string} $request
     * @return array{ok:bool,ambiguous:bool,error:string,payment_id:string,address:string,memo:string,pay_amount:string,pay_currency:string,network:string,status:string,raw:array<string,mixed>}
     */
    public function create(string $apiKey, array $request): array;

    /**
     * @return array{ok:bool,error:string,status:string,pay_amount:string,pay_address:string,raw:array<string,mixed>}
     */
    public function getStatus(string $apiKey, string $paymentId): array;

    /**
     * Map a provider status onto BLOCKPAYNE's own vocabulary.
     *
     * `finished` is the only status that may settle an invoice; `partially_paid`
     * and anything unusual become manual review, never an automatic "paid".
     */
    public function normalizeEvent(string $providerStatus): string;
}
