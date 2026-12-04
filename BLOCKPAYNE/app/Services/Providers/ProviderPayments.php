<?php
declare(strict_types=1);

namespace App\Services\Providers;

use App\Support\Database;
use App\Support\Settings;

/**
 * Processed-provider invoices: create once, reconcile by authentic evidence,
 * settle at most once.
 *
 * Invariants this class keeps:
 *  - a provider attempt is written *before* the outbound call, so a timeout
 *    becomes `creation_unknown` instead of a silent second payment;
 *  - the same merchant + idempotency key returns the same invoice;
 *  - only a provider `finished` status, re-read server-to-server with the key
 *    that created the payment, may settle;
 *  - the BLOCKPAYNE fee is debited once, keyed by a unique ledger signature.
 */
final class ProviderPayments
{
    public const RAIL_DIRECT = 'direct';
    public const RAIL_NOWPAYMENTS = 'nowpayments';

    public static function adapter(string $provider = ProviderAccounts::PROVIDER): PaymentProvider
    {
        return match ($provider) {
            'nowpayments' => new NowPaymentsProvider(),
            default       => throw new \RuntimeException('No adapter is registered for provider ' . $provider),
        };
    }

    /**
     * Create a processed invoice for a merchant.
     *
     * @param array<string,mixed> $merchant
     * @param array<string,mixed> $input
     * @return array{ok:bool,error?:string,code?:string,invoice_id?:string,checkout_path?:string,reconciliation_required?:bool}
     */
    public static function createInvoice(array $merchant, array $input): array
    {
        $merchantId = (int) ($merchant['id'] ?? 0);
        if ($merchantId < 1) {
            return ['ok' => false, 'error' => 'A signed-in merchant is required.', 'code' => 'merchant_required'];
        }

        $amount = number_format((float) ($input['fiat_amount'] ?? $input['amount'] ?? 0), 2, '.', '');
        if ((float) $amount <= 0) {
            return ['ok' => false, 'error' => 'Enter a payment amount greater than 0.', 'code' => 'invalid_amount'];
        }
        $priceCurrency = strtoupper(trim((string) ($input['fiat_currency'] ?? 'USD')));
        if ($priceCurrency !== 'USD') {
            return [
                'ok'    => false,
                'error' => 'Provider checkout is quoted in USD only. Use the direct rail for ' . $priceCurrency . '.',
                'code'  => 'currency_not_supported',
            ];
        }

        $payCurrency = NowPaymentsClient::payCurrencyFor((string) ($input['currency'] ?? $input['coin_symbol'] ?? 'BTC'));
        if ($payCurrency === null) {
            return [
                'ok'    => false,
                'error' => 'Provider checkout currently supports BTC and USDT-TRC20 only.',
                'code'  => 'asset_not_supported',
            ];
        }

        $account = ProviderAccounts::forMerchant($merchantId);
        if ($account === null) {
            return ['ok' => false, 'error' => 'Connect a NOWPayments account before using provider checkout.', 'code' => 'provider_not_connected'];
        }
        if (!ProviderAccounts::isPilotEligible($merchantId)) {
            return [
                'ok'    => false,
                'error' => 'Provider checkout is in a limited pilot. Ask the administrator to approve this merchant for it.',
                'code'  => 'pilot_not_approved',
            ];
        }
        $gate = ProviderAccounts::canCreate($account);
        if (!$gate['ok']) {
            return ['ok' => false, 'error' => $gate['reason'], 'code' => 'provider_unavailable'];
        }
        $allowed = array_map('strtolower', array_filter(array_map('trim', explode(',', (string) $account['allowed_assets']))));
        if (!in_array($payCurrency, $allowed, true)) {
            return ['ok' => false, 'error' => 'That asset is not enabled on this provider account.', 'code' => 'asset_not_allowed'];
        }

        $apiKey = ProviderAccounts::apiKeyFor($account);
        if ($apiKey === '') {
            return ['ok' => false, 'error' => 'The stored provider credential could not be read.', 'code' => 'credential_unreadable'];
        }

        $pdo = Database::connection();
        $idempotencyKey = self::idempotencyKey($input);
        if ($idempotencyKey !== null) {
            $existing = self::findByIdempotency($merchantId, $idempotencyKey);
            if ($existing !== null) {
                $reuse = self::reuse($existing, $amount, $priceCurrency, $payCurrency);
                if ($reuse !== null) {
                    return $reuse;
                }
            }
        }

        // Quote the pair before writing anything: a refused quote never becomes a payable invoice.
        $probe = NowPaymentsClient::probe($apiKey, $payCurrency, $amount);
        if (!$probe['ok']) {
            self::touchHealth((int) $account['id'], 'degraded', implode(' ', $probe['errors']));
            return ['ok' => false, 'error' => implode(' ', $probe['errors']), 'code' => 'quote_unavailable'];
        }

        $orderId = ProviderPayments::invoiceReference();
        $title = trim((string) ($input['title'] ?? 'Crypto Payment'));
        $buyerEmail = trim((string) ($input['buyer_email'] ?? ''));
        $redirect = trim((string) ($input['redirect_url'] ?? ''));
        $metadata = self::encodeMetadata($input['metadata'] ?? null);

        $pdo->beginTransaction();
        try {
            // Columns and VALUES are kept in one-to-one order; booleans are bound
            // through Database::boolVal so MySQL and PostgreSQL behave identically.
            $ins = $pdo->prepare(
                "INSERT INTO invoices (
                    user_id, wallet_id, invoice_id, order_id, title, buyer_email,
                    crypto_amount, received_amount, fiat_amount, fiat_currency, currency,
                    deposit_address, derivation_index, is_prefund, fee_deducted,
                    status, confirmations, callback_url, callback_token_hash, manual_review,
                    redirect_url, metadata, rail, provider, provider_account_id,
                    idempotency_key, expires_at, created_at
                ) VALUES (?, NULL, ?, ?, ?, ?, '0', '0', ?, 'USD', ?, '', 0, ?, ?, 'pending', 0, NULL, NULL, ?,
                          ?, ?, 'nowpayments', 'nowpayments', ?, ?, ?, ?)"
            );
            $expires = bp_now(max(5, (int) Settings::int('invoice_expiry_minutes', 30)) * 60);
            $ins->execute([
                $merchantId,
                $orderId,
                self::nullIfEmpty($input['order_id'] ?? ''),
                $title !== '' ? $title : 'Crypto Payment',
                self::nullIfEmpty($buyerEmail),
                $amount,
                strtoupper($payCurrency),
                Database::boolVal(false, $pdo),
                Database::boolVal(false, $pdo),
                Database::boolVal(true, $pdo), // unknown until the provider answers: manual review by default
                self::nullIfEmpty($redirect),
                $metadata,
                (int) $account['id'],
                $idempotencyKey,
                $expires,
                bp_now(),
            ]);
            $invoiceRowId = (int) $pdo->lastInsertId();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Could not record the invoice: ' . $e->getMessage(), 'code' => 'invoice_write_failed'];
        }

        $attempt = self::openAttempt($invoiceRowId, (int) $account['id'], $amount, $payCurrency);
        $adapter = self::adapter();
        $result = $adapter->create($apiKey, [
            'price_amount'     => $amount,
            'price_currency'   => 'usd',
            'pay_currency'     => $payCurrency,
            'order_id'         => $orderId,
            'ipn_callback_url' => bp_abs_url(NowPaymentsClient::IPN_PATH),
            'payout_address'   => trim((string) ($account['payout_address'] ?? '')),
        ]);

        if (!$result['ok']) {
            $unknown = (bool) $result['ambiguous'];
            self::closeAttempt($attempt, $unknown ? 'creation_unknown' : 'denied', $result['error'], []);
            self::markInvoice($invoiceRowId, [
                'manual_review' => Database::boolVal(true, $pdo),
                'status'        => 'pending',
            ]);
            self::touchHealth((int) $account['id'], $unknown ? 'degraded' : 'degraded', $result['error']);
            return [
                'ok'    => false,
                'error' => $unknown
                    ? 'The provider did not confirm the payment in time. No address is shown; the operator will reconcile this attempt rather than create a second payment.'
                    : $result['error'],
                'code'  => $unknown ? 'creation_unknown' : 'provider_refused',
                'invoice_id' => $orderId,
            ];
        }

        self::closeAttempt($attempt, 'created', '', [
            'payment_id'   => $result['payment_id'],
            'address'      => $result['address'],
            'memo'         => $result['memo'],
            'pay_amount'   => $result['pay_amount'],
            'pay_currency' => $result['pay_currency'],
            'network'      => $result['network'],
            'status'       => $result['status'],
            'raw'          => $result['raw'],
        ]);

        $payable = $result['address'] !== '' && $result['pay_amount'] !== '';
        self::markInvoice($invoiceRowId, [
            'manual_review'   => Database::boolVal(!$payable, $pdo),
            'crypto_amount'   => $result['pay_amount'] !== '' ? $result['pay_amount'] : '0',
            'deposit_address' => (string) $result['address'],
        ]);
        self::touchHealth((int) $account['id'], $payable ? 'healthy' : 'degraded', $payable ? '' : 'Provider returned no payable address.');

        if (!$payable) {
            return [
                'ok'    => false,
                'error' => 'The provider accepted the invoice but returned no payable address. Support will reconcile it; do not create another invoice.',
                'code'  => 'creation_ambiguous',
                'invoice_id' => $orderId,
            ];
        }

        return [
            'ok'            => true,
            'invoice_id'    => $orderId,
            'checkout_path' => bp_url('pay/' . $orderId),
            'checkout_url'  => bp_abs_url('pay/' . $orderId),
            'rail'          => self::RAIL_NOWPAYMENTS,
            'pay_currency'  => $payCurrency,
            'network'       => $result['network'],
            'payment_id'    => $result['payment_id'],
        ];
    }

    /**
     * Verify and apply one inbound IPN.
     *
     * Order matters: resolve the bound account from the stored payment id, verify
     * the signature with *that* account's secret, persist the event, then let the
     * caller reconcile. Nothing here fulfils synchronously.
     *
     * @return array{ok:bool,error:string,attempt_id?:int,invoice_id?:int}
     */
    public static function handleIpn(string $rawBody, string $signature, array $headers = []): array
    {
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'Malformed provider payload.'];
        }
        $paymentId = (string) ($decoded['payment_id'] ?? '');
        if (!preg_match('/\A[0-9]{1,30}\z/', $paymentId)) {
            return ['ok' => false, 'error' => 'Payload carries no provider payment id.'];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM provider_payment_attempts WHERE provider = ? AND provider_payment_id = ? LIMIT 1');
        $stmt->execute([ProviderAccounts::PROVIDER, $paymentId]);
        $attempt = $stmt->fetch();
        if (!is_array($attempt)) {
            return ['ok' => false, 'error' => 'Unknown provider payment id.'];
        }

        $accountStmt = $pdo->prepare('SELECT * FROM provider_accounts WHERE id = ? LIMIT 1');
        $accountStmt->execute([(int) $attempt['account_id']]);
        $account = $accountStmt->fetch();
        if (!is_array($account)) {
            return ['ok' => false, 'error' => 'The bound provider account no longer exists.'];
        }
        $secret = ProviderAccounts::ipnSecretFor($account);
        if ($secret === '' || !NowPaymentsClient::verifyIpn($rawBody, $signature, $secret)) {
            return ['ok' => false, 'error' => 'Signature verification failed for the bound account.'];
        }

        $status = strtolower((string) ($decoded['payment_status'] ?? ''));
        $digest = hash('sha256', $rawBody);
        $eventKey = hash('sha256', $paymentId . '|' . $status . '|' . $digest);
        $stored = json_encode($decoded, JSON_UNESCAPED_SLASHES);

        try {
            $ins = $pdo->prepare(
                'INSERT INTO provider_payment_events (attempt_id, provider, provider_payment_id, event_key, provider_status, payload_digest, payload, verified, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                (int) $attempt['id'], ProviderAccounts::PROVIDER, $paymentId, $eventKey,
                $status, $digest, is_string($stored) ? $stored : null,
                Database::boolVal(true, $pdo), bp_now(),
            ]);
        } catch (\Throwable) {
            // Duplicate delivery is expected and harmless: the event is already recorded.
        }

        return ['ok' => true, 'error' => '', 'attempt_id' => (int) $attempt['id'], 'invoice_id' => (int) $attempt['invoice_id']];
    }

    /**
     * Re-read a payment from the provider with the creating account's key and
     * apply the result. This is the only path that may settle an invoice.
     *
     * @return array{ok:bool,state:string,error:string}
     */
    public static function reconcile(int $attemptId, bool $settle = true): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM provider_payment_attempts WHERE id = ? LIMIT 1');
        $stmt->execute([$attemptId]);
        $attempt = $stmt->fetch();
        if (!is_array($attempt)) {
            return ['ok' => false, 'state' => 'missing', 'error' => 'Attempt not found.'];
        }
        $paymentId = (string) ($attempt['provider_payment_id'] ?? '');
        if ($paymentId === '') {
            return ['ok' => false, 'state' => 'unresolved', 'error' => 'This attempt never received a provider payment id.'];
        }

        $accountStmt = $pdo->prepare('SELECT * FROM provider_accounts WHERE id = ? LIMIT 1');
        $accountStmt->execute([(int) $attempt['account_id']]);
        $account = $accountStmt->fetch();
        if (!is_array($account)) {
            return ['ok' => false, 'state' => 'missing', 'error' => 'Bound account missing.'];
        }
        $apiKey = ProviderAccounts::apiKeyFor($account);
        if ($apiKey === '') {
            return ['ok' => false, 'state' => 'credential_missing', 'error' => 'Stored provider credential could not be read.'];
        }

        $adapter = self::adapter((string) $attempt['provider']);
        $status = $adapter->getStatus($apiKey, $paymentId);
        if (!$status['ok']) {
            return ['ok' => false, 'state' => 'unavailable', 'error' => $status['error']];
        }

        $providerStatus = (string) $status['status'];
        $normalized = $adapter->normalizeEvent($providerStatus);
        $upd = $pdo->prepare('UPDATE provider_payment_attempts SET provider_status = ?, state = ?, updated_at = ? WHERE id = ?');
        $upd->execute([$providerStatus, $providerStatus === '' ? 'created' : 'reconciled', bp_now(), $attemptId]);

        $invoiceStmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1');
        $invoiceStmt->execute([(int) $attempt['invoice_id']]);
        $invoice = $invoiceStmt->fetch();
        if (!is_array($invoice)) {
            return ['ok' => false, 'state' => 'missing', 'error' => 'Invoice missing.'];
        }

        // Guard against a status change on an invoice that is already settled.
        if ((string) $invoice['status'] === 'confirmed') {
            return ['ok' => true, 'state' => 'finished', 'error' => ''];
        }

        if ($normalized === 'finished') {
            if ($settle) {
                $settled = self::settle($invoice, $attempt, $status['pay_amount']);
                return $settled
                    ? ['ok' => true, 'state' => 'finished', 'error' => '']
                    : ['ok' => false, 'state' => 'settle_failed', 'error' => 'Settlement did not commit.'];
            }
            return ['ok' => true, 'state' => 'finished', 'error' => ''];
        }

        if ($normalized === 'processing') {
            if ((string) $invoice['status'] === 'pending') {
                $pdo->prepare("UPDATE invoices SET status = 'detected' WHERE id = ? AND status = 'pending'")
                    ->execute([(int) $invoice['id']]);
            }
            return ['ok' => true, 'state' => 'processing', 'error' => ''];
        }

        if ($normalized === 'expired' && (string) $invoice['status'] === 'pending') {
            $pdo->prepare("UPDATE invoices SET status = 'expired' WHERE id = ? AND status = 'pending'")
                ->execute([(int) $invoice['id']]);
        }
        if (in_array($normalized, ['underpaid', 'review'], true)) {
            $pdo->prepare('UPDATE invoices SET manual_review = ? WHERE id = ?')
                ->execute([Database::boolVal(true, $pdo), (int) $invoice['id']]);
        }

        return ['ok' => true, 'state' => $normalized, 'error' => ''];
    }

    /**
     * Mark a provider invoice paid exactly once and debit the BLOCKPAYNE fee once.
     *
     * The unique `chain_tx_claims` key is reused as the idempotency barrier: a
     * provider settlement is keyed by `provider:payment_id`, so a duplicate IPN,
     * a racing cron worker or an out-of-order callback cannot book it twice.
     */
    private static function settle(array $invoice, array $attempt, string $paidAmount): bool
    {
        $pdo = Database::connection();
        $claimKey = hash('sha256', 'provider|' . $attempt['provider'] . '|' . (string) $attempt['provider_payment_id']);
        $received = $paidAmount !== '' ? bp_crypto_fmt($paidAmount) : bp_crypto_fmt((string) $attempt['pay_amount']);

        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT * FROM invoices WHERE id = ? FOR UPDATE');
            $lock->execute([(int) $invoice['id']]);
            $current = $lock->fetch();
            if (!is_array($current) || (string) $current['status'] === 'confirmed') {
                $pdo->rollBack();
                return true;
            }

            $claim = $pdo->prepare(
                'INSERT INTO chain_tx_claims (chain_tx_key, invoice_id, tx_hash, currency, reviewed_by, created_at)
                 VALUES (?, ?, ?, ?, NULL, ?)'
            );
            try {
                $claim->execute([$claimKey, (int) $current['id'], 'provider:' . (string) $attempt['provider_payment_id'],
                    (string) $current['currency'], bp_now()]);
            } catch (\Throwable) {
                // Another worker already claimed this provider payment.
                $pdo->rollBack();
                return true;
            }

            $pdo->prepare("UPDATE invoices SET status = 'confirmed', received_amount = ?, fee_deducted = ?, manual_review = ?, confirmed_at = ? WHERE id = ?")
                ->execute([$received, Database::boolVal(false, $pdo), Database::boolVal(false, $pdo), bp_now(), (int) $current['id']]);

            $feePercent = max(0.0, Settings::float('custody_fee_percent', Settings::float('gateway_fee_percent', 1.0)));
            $feeMode = Settings::get('custody_fee_mode', 'prefund');
            $feeUsd = round(((float) $current['fiat_amount']) * $feePercent / 100, 2);

            if ($feeMode === 'markup') {
                // Custody fee is charged separately as markup without debiting merchant's prefund wallet
                $pdo->prepare(
                    "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                     VALUES (?, 'fee_debit', ?, 'USD', ?, 'nowpayments', ?, 'confirmed', ?)"
                )->execute([
                    (int) $current['user_id'],
                    number_format($feeUsd, 8, '.', ''),
                    'provider:' . (string) $attempt['provider_payment_id'],
                    'Custody processed settlement ' . $current['invoice_id'] . ' — ' . $feePercent . '% fee collected via markup (zero prefund debit)',
                    bp_now(),
                ]);
                $pdo->prepare('UPDATE invoices SET fee_deducted = ? WHERE id = ?')
                    ->execute([Database::boolVal(true, $pdo), (int) $current['id']]);
            } elseif ($feePercent > 0 && $feeUsd > 0) {
                $pdo->prepare("UPDATE merchant_balances SET balance = balance - ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'")
                    ->execute([number_format($feeUsd, 8, '.', ''), bp_now(), (int) $current['user_id']]);
                $pdo->prepare(
                    "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                     VALUES (?, 'fee_debit', ?, 'USD', ?, 'nowpayments', ?, 'confirmed', ?)"
                )->execute([
                    (int) $current['user_id'],
                    number_format($feeUsd, 8, '.', ''),
                    'provider:' . (string) $attempt['provider_payment_id'],
                    'Provider processed settlement ' . $current['invoice_id'] . ' — ' . $feePercent . '% gateway fee',
                    bp_now(),
                ]);
                $pdo->prepare('UPDATE invoices SET fee_deducted = ? WHERE id = ?')
                    ->execute([Database::boolVal(true, $pdo), (int) $current['id']]);
            }

            // Sub-account revenue cut to main account
            $mStmt = $pdo->prepare('SELECT id, name, parent_user_id, parent_cut_percent, parent_cut_mode FROM users WHERE id = ? LIMIT 1');
            $mStmt->execute([(int) $current['user_id']]);
            $subUser = $mStmt->fetch();
            if ($subUser && !empty($subUser['parent_user_id'])) {
                $pId = (int) $subUser['parent_user_id'];
                $cutPct = max(0.0, min(50.0, (float) ($subUser['parent_cut_percent'] ?? 0.0)));
                if ($cutPct > 0.0) {
                    $cutUsd = round(((float) $current['fiat_amount']) * ($cutPct / 100.0), 8);
                    if ($cutUsd > 0.0) {
                        $bCheck = $pdo->prepare("SELECT id FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
                        $bCheck->execute([$pId]);
                        if (!$bCheck->fetchColumn()) {
                            $pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', '0.00000000', ?)")->execute([$pId, bp_now()]);
                        }
                        $pdo->prepare("UPDATE merchant_balances SET balance = balance + ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'")
                            ->execute([number_format($cutUsd, 8, '.', ''), bp_now(), $pId]);
                        $pdo->prepare("INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                             VALUES (?, 'subaccount_cut_credit', ?, 'USD', ?, 'subaccount_cut', ?, 'confirmed', ?)")
                            ->execute([
                                $pId,
                                number_format($cutUsd, 8, '.', ''),
                                'provider:' . (string) $attempt['provider_payment_id'],
                                number_format($cutPct, 2) . '% cut from ' . $subUser['name'] . ' on invoice ' . $current['invoice_id'],
                                bp_now(),
                            ]);
                        $pdo->prepare("INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                             VALUES (?, 'parent_cut_debit', ?, 'USD', ?, 'parent_cut', ?, 'confirmed', ?)")
                            ->execute([
                                (int) $current['user_id'],
                                number_format($cutUsd, 8, '.', ''),
                                'provider:' . (string) $attempt['provider_payment_id'],
                                number_format($cutPct, 2) . '% cut to main account on invoice ' . $current['invoice_id'],
                                bp_now(),
                            ]);
                        $pdo->prepare('UPDATE invoices SET parent_cut_percent = ?, parent_cut_amount = ? WHERE id = ?')
                            ->execute([$cutPct, number_format($cutUsd, 8, '.', ''), (int) $current['id']]);
                    }
                }
            }

            MerchantOutbox::queue('invoice.confirmed', $current, [
                'rail'            => self::RAIL_NOWPAYMENTS,
                'provider'        => (string) $attempt['provider'],
                'payment_id'      => (string) $attempt['provider_payment_id'],
                'paid_amount'     => $received,
                'paid_currency'   => (string) $current['currency'],
                'fee_usd'         => number_format($feeUsd, 2, '.', ''),
                'fee_percent'     => number_format($feePercent, 2, '.', ''),
            ]);

            $pdo->commit();
            return true;
        } catch (\Throwable) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return false;
        }
    }

    /** @return array<string,mixed>|null */
    public static function attemptForInvoice(int $invoiceRowId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM provider_payment_attempts WHERE invoice_id = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$invoiceRowId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function attemptsNeedingAttention(int $limit = 25): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT a.*, i.invoice_id FROM provider_payment_attempts a
             JOIN invoices i ON i.id = a.invoice_id
             WHERE a.state IN ('pending', 'creation_unknown') OR (a.state <> 'denied' AND a.provider_status NOT IN ('finished', 'expired', 'failed', 'refunded'))
             ORDER BY a.id ASC LIMIT " . max(1, $limit)
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Cron entry point: reconcile non-terminal provider attempts with bounded work.
     *
     * @return int number of attempts touched
     */
    public static function pollDue(int $limit = 15): int
    {
        $touched = 0;
        foreach (self::attemptsNeedingAttention($limit) as $attempt) {
            if ((string) $attempt['provider_payment_id'] === '' || (string) $attempt['state'] === 'denied') {
                continue;
            }
            self::reconcile((int) $attempt['id']);
            $touched++;
        }
        return $touched;
    }

    /**
     * Buyer-view model for the checkout page: an invoice plus the bits of its
     * provider attempt the buyer is allowed to see (address, memo, network).
     *
     * @return array<string,mixed>|null
     */
    public static function formatForView(string $invoiceId): ?array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_id = ? LIMIT 1');
        $stmt->execute([trim($invoiceId)]);
        $inv = $stmt->fetch();
        if (!is_array($inv)) {
            return null;
        }
        $attempt = self::attemptForInvoice((int) $inv['id']);
        $expTs = !empty($inv['expires_at']) ? strtotime((string) $inv['expires_at'] . ' UTC') : 0;
        $memo = trim((string) ($attempt['payin_extra_id'] ?? ''));
        $network = trim((string) ($attempt['network'] ?? ''));
        $address = (string) $inv['deposit_address'];
        $coin = (string) $inv['currency'];
        return [
            'id'                => (int) $inv['id'],
            'invoice_id'        => (string) $inv['invoice_id'],
            'order_id'          => (string) ($inv['order_id'] ?? ''),
            'title'             => (string) ($inv['title'] ?? 'Crypto Payment'),
            'fiat_amount'       => (string) $inv['fiat_amount'],
            'fiat_currency'     => (string) ($inv['fiat_currency'] ?? 'USD'),
            'crypto_amount'     => bp_crypto_fmt((string) $inv['crypto_amount']),
            'received_amount'   => bp_crypto_fmt((string) ($inv['received_amount'] ?? '0')),
            'currency'          => $coin,
            'network'           => $network,
            'memo'              => $memo,
            'deposit_address'   => $address,
            'payment_uri'       => \App\Services\BitcoinHDWalletService::buildPaymentUri($coin, $address, (string) $inv['crypto_amount']),
            'tx_hash'           => '',
            'explorer_url'      => '',
            'is_prefund'        => false,
            'manual_review'     => !empty($inv['manual_review']),
            'status'            => (string) $inv['status'],
            'confirmations'     => (int) ($inv['confirmations'] ?? 0),
            'remaining_seconds' => $expTs > 0 ? max(0, $expTs - time()) : 0,
            'expires_at'        => (string) ($inv['expires_at'] ?? ''),
            'confirmed_at'      => (string) ($inv['confirmed_at'] ?? ''),
            'created_at'        => (string) ($inv['created_at'] ?? ''),
            'redirect_url'      => (string) ($inv['redirect_url'] ?? ''),
            'metadata'          => null,
            'rail'              => 'nowpayments',
            'provider'          => (string) ($inv['provider'] ?? 'nowpayments'),
            'provider_status'   => (string) ($attempt['provider_status'] ?? ''),
            'checkout_url'      => bp_abs_url('pay/' . $inv['invoice_id']),
            'checkout_path'     => bp_url('pay/' . $inv['invoice_id']),
        ];
    }

    /** @return array<string,mixed>|null */
    private static function findByIdempotency(int $merchantId, string $key): ?array
    {
        $stmt = Database::connection()->prepare(
            "SELECT * FROM invoices WHERE user_id = ? AND idempotency_key = ? AND rail = 'nowpayments' ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$merchantId, $key]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private static function reuse(array $invoice, string $amount, string $currency, string $payCurrency): ?array
    {
        if ((string) $invoice['fiat_amount'] !== $amount
            || strtoupper((string) $invoice['fiat_currency']) !== $currency
            || strtoupper((string) $invoice['currency']) !== strtoupper($payCurrency)) {
            return ['ok' => false, 'error' => 'This idempotency key was already used for a different invoice request.', 'code' => 'idempotency_conflict'];
        }
        $attempt = self::attemptForInvoice((int) $invoice['id']);
        if (is_array($attempt) && in_array((string) $attempt['state'], ['creation_unknown', 'pending'], true)) {
            return [
                'ok'    => false,
                'error' => 'An earlier attempt for this request is unresolved. Do not create a second payment; the operator will reconcile it.',
                'code'  => 'reconciliation_required',
                'reconciliation_required' => true,
                'invoice_id' => (string) $invoice['invoice_id'],
            ];
        }
        return [
            'ok'            => true,
            'invoice_id'    => (string) $invoice['invoice_id'],
            'checkout_path' => bp_url('pay/' . $invoice['invoice_id']),
            'checkout_url'  => bp_abs_url('pay/' . $invoice['invoice_id']),
            'rail'          => self::RAIL_NOWPAYMENTS,
            'pay_currency'  => strtolower($payCurrency),
            'replayed'      => true,
        ];
    }

    private static function openAttempt(int $invoiceRowId, int $accountId, string $amount, string $payCurrency): int
    {
        $pdo = Database::connection();
        $ins = $pdo->prepare(
            "INSERT INTO provider_payment_attempts
                (invoice_id, account_id, provider, state, price_amount, price_currency, pay_currency, created_at, updated_at)
             VALUES (?, ?, 'nowpayments', 'pending', ?, 'USD', ?, ?, ?)"
        );
        $ins->execute([$invoiceRowId, $accountId, $amount, $payCurrency, bp_now(), bp_now()]);
        return (int) $pdo->lastInsertId();
    }

    /** @param array<string,mixed> $result */
    private static function closeAttempt(int $attemptId, string $state, string $error, array $result): void
    {
        $pdo = Database::connection();
        $digest = $result !== [] ? hash('sha256', (string) json_encode($result['raw'] ?? [], JSON_UNESCAPED_SLASHES)) : null;
        $upd = $pdo->prepare(
            'UPDATE provider_payment_attempts
                SET state = ?, provider_payment_id = ?, pay_address = ?, payin_extra_id = ?, pay_amount = ?,
                    network = ?, provider_status = ?, response_digest = ?, last_error = ?, updated_at = ?
              WHERE id = ?'
        );
        $upd->execute([
            $state,
            isset($result['payment_id']) && $result['payment_id'] !== '' ? $result['payment_id'] : null,
            self::nullIfEmpty((string) ($result['address'] ?? '')),
            self::nullIfEmpty((string) ($result['memo'] ?? '')),
            isset($result['pay_amount']) && $result['pay_amount'] !== '' ? $result['pay_amount'] : null,
            self::nullIfEmpty((string) ($result['network'] ?? '')),
            isset($result['status']) && $result['status'] !== '' ? $result['status'] : null,
            $digest,
            self::nullIfEmpty($error),
            bp_now(),
            $attemptId,
        ]);
    }

    /**
     * Column names here are a fixed internal list, never caller input.
     *
     * @param array<string,mixed> $fields
     */
    private static function markInvoice(int $invoiceRowId, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $pdo = Database::connection();
        $allowed = ['status', 'manual_review', 'crypto_amount', 'deposit_address', 'fee_deducted', 'received_amount', 'confirmed_at'];
        $quote = Database::isPostgres($pdo) ? '"%s"' : '`%s`';
        $sets = [];
        $values = [];
        foreach ($fields as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                continue;
            }
            $sets[] = sprintf($quote, $column) . ' = ?';
            $values[] = $value;
        }
        if ($sets === []) {
            return;
        }
        $values[] = $invoiceRowId;
        $pdo->prepare('UPDATE invoices SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($values);
    }

    private static function touchHealth(int $accountId, string $health, string $error): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE provider_accounts SET health = ?, last_error = ?, last_checked_at = ?, updated_at = ? WHERE id = ?'
        );
        try {
            $stmt->execute([$health, self::nullIfEmpty($error), bp_now(), bp_now(), $accountId]);
        } catch (\Throwable) {
            // Health telemetry must never break a payment path.
        }
    }

    private static function idempotencyKey(array $input): ?string
    {
        $raw = trim((string) ($input['idempotency_key'] ?? ''));
        if ($raw === '') {
            return null;
        }
        if (!preg_match('/\A[A-Za-z0-9\-_:.]{8,120}\z/', $raw)) {
            return null;
        }
        return $raw;
    }

    private static function encodeMetadata(mixed $raw): ?string
    {
        if (is_array($raw)) {
            $encoded = json_encode($raw, JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? $encoded : null;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES);
                return is_string($encoded) ? $encoded : null;
            }
            $encoded = json_encode(['note' => mb_substr(trim($raw), 0, 500)], JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? $encoded : null;
        }
        return null;
    }

    private static function nullIfEmpty(string $value): ?string
    {
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    /** Locally generated merchant-facing reference; also the provider `order_id`. */
    public static function invoiceReference(): string
    {
        return 'NP-' . strtoupper(bin2hex(random_bytes(6)));
    }
}
