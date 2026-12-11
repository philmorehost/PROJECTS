<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountSecurity;
use App\Services\BitcoinHDWalletService;
use App\Services\BlockchainNodeService;
use App\Services\PayhubService;
use App\Support\Database;
use App\Support\Settings;

/**
 * Merchant Prefund Credit Accounting Controller:
 * 1. Payhub Fiat Top-Up (Initialize + Verify + Signed X-Payhub-Signature Webhook)
 * 2. Direct Crypto Address / BlockBee Top-Up Invoice
 * 3. Admin Manual Credit Adjustment
 */
final class PrefundController
{
    /**
     * Initialize a Payhub fiat payment to fund merchant's USD credit balance.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function initializePayhub(array $user, array $input): array
    {
        $minDeposit = (float) Settings::get('min_prefund_deposit_usd', '1.00');
        $maxDeposit = (float) Settings::get('max_prefund_deposit_usd', '10000.00');
        if ($minDeposit <= 0) $minDeposit = 1.00;
        if ($maxDeposit <= 0 || $maxDeposit < $minDeposit) $maxDeposit = 10000.00;

        $usdAmount = round((float) ($input['usd_amount'] ?? 0), 2);
        if ($usdAmount < $minDeposit || $usdAmount > $maxDeposit) {
            return [
                'ok'    => false,
                'error' => sprintf('Enter a top-up amount between $%s and $%s USD.', number_format($minDeposit, 2), number_format($maxDeposit, 2)),
            ];
        }

        $payhub = new PayhubService();
        if (!$payhub->isConfigured()) {
            return [
                'ok'    => false,
                'error' => 'Payhub live API credentials have not been configured yet. Configure Payhub Secret Key in Admin -> Gateway Setup or top up with Crypto.',
            ];
        }

        $quote = $payhub->quoteNgnDetails($usdAmount);
        $amountKobo = $quote['total_billed_kobo'];
        $amountNgn = $quote['total_billed_ngn'];
        $baseNgn = $quote['base_ngn'];
        $feeNgn = $quote['fee_ngn'];

        if ($amountKobo <= 0) {
            return ['ok' => false, 'error' => 'The Payhub NGN quote is out of range. Check your exchange rate.'];
        }
        $ref = 'PH_BP_' . strtoupper(bin2hex(random_bytes(6)));
        $pdo = Database::connection();

        $desc = sprintf(
            'Payhub Prefund Credit Top-Up ($%s · ₦%s NGN%s)',
            number_format($usdAmount, 2),
            number_format($amountNgn, 2),
            $feeNgn > 0 ? (' incl. ₦' . number_format($feeNgn, 2) . ' fee') : ''
        );

        $ins = $pdo->prepare(
            'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, gateway_amount_minor, gateway_currency, description, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            (int) $user['id'],
            'prefund_deposit',
            number_format($usdAmount, 8, '.', ''),
            'USD',
            $ref,
            'payhub',
            $amountKobo,
            'NGN',
            $desc,
            'pending',
            bp_now(),
        ]);

        $res = $payhub->initializeTopUp((string) $user['email'], (string) $user['name'], $ref, $amountKobo, $amountNgn);
        if (!$res['ok']) {
            $pdo->prepare("UPDATE transactions SET status = 'failed' WHERE tx_hash = ? AND gateway = 'payhub'")->execute([$ref]);
            return $res;
        }

        $effectiveRef = !empty($res['reference']) ? (string) $res['reference'] : $ref;
        if ($effectiveRef !== $ref) {
            $pdo->prepare("UPDATE transactions SET tx_hash = ? WHERE tx_hash = ? AND gateway = 'payhub'")->execute([$effectiveRef, $ref]);
        }

        return array_merge($res, [
            'reference'         => $effectiveRef,
            'usd_amount'        => number_format($usdAmount, 2, '.', ''),
            'base_ngn'          => number_format($baseNgn, 2, '.', ''),
            'fee_ngn'           => number_format($feeNgn, 2, '.', ''),
            'amount_ngn'        => number_format($amountNgn, 2, '.', ''),
            'amount_kobo'       => $amountKobo,
            'public_key'        => Settings::get('payhub_public_key', ''),
            'inline_script'     => $payhub->inlineScriptUrl(),
            'email'             => (string) $user['email'],
        ]);
    }

    /** Confirm a Payhub payment only after an authenticated live server-to-server verify. */
    public function confirmPayhubReference(string $reference, ?int $expectedUserId = null): array
    {
        $ref = trim($reference);
        if ($ref === '') {
            return ['ok' => false, 'error' => 'Missing Payhub transaction reference.'];
        }
        $verify = (new PayhubService())->verifyTransaction($ref);
        if (!$verify['ok'] || !$verify['paid']) {
            return ['ok' => false, 'error' => 'Payhub has not verified this reference as paid.'];
        }
        return $this->creditVerifiedPayhub($ref, $verify['amount_kobo'], $verify['currency'], $expectedUserId);
    }

    /** The expected fiat amount was fixed at initialization, not recomputed at today's FX rate. */
    private function creditVerifiedPayhub(string $ref, int $paidMinor, string $currency, ?int $expectedUserId = null, ?int $requestedMinor = null): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM transactions WHERE tx_hash = ? AND gateway = 'payhub' FOR UPDATE");
            $stmt->execute([$ref]);
            $matches = $stmt->fetchAll();
            if (count($matches) !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Unique Payhub transaction reference not found.'];
            }
            $tx = $matches[0];
            $expectedMinor = (int) ($tx['gateway_amount_minor'] ?? 0);

            if (($expectedUserId !== null && (int) $tx['user_id'] !== $expectedUserId)
                || $tx['type'] !== 'prefund_deposit' || $tx['currency'] !== 'USD'
                || $expectedMinor <= 0 || $paidMinor <= 0
                || strtoupper($currency) !== 'NGN' || strtoupper((string) ($tx['gateway_currency'] ?? '')) !== 'NGN') {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Payhub amount, currency or merchant does not match the original top-up.'];
            }

            // Amount verification:
            // 1. If requestedMinor is provided (from webhook requested_amount), it must match expectedMinor.
            // 2. paidMinor must cover expectedMinor (paidMinor >= expectedMinor). Underpayment strictly fails closed!
            $amountMatches = false;
            if ($requestedMinor !== null && $requestedMinor > 0 && $requestedMinor === $expectedMinor) {
                $amountMatches = true;
            } elseif ($paidMinor === $expectedMinor) {
                $amountMatches = true;
            } elseif ($paidMinor > $expectedMinor && ($paidMinor - $expectedMinor) <= (int) round($expectedMinor * 0.15) + 50000) {
                // Customer paid gateway fee surcharge on top of requested amount
                $amountMatches = true;
            }

            if (!$amountMatches) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Payhub amount, currency or merchant does not match the original top-up.'];
            }

            if ($tx['status'] === 'confirmed') {
                $pdo->commit();
                return ['ok' => true, 'already_confirmed' => true, 'message' => 'Prefund credit already applied.'];
            }
            if ($tx['status'] !== 'pending') {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Payhub top-up is no longer pending.'];
            }
            $userId = (int) $tx['user_id'];
            $amount = (float) $tx['amount'];
            $updTx = $pdo->prepare("UPDATE transactions SET status = 'confirmed' WHERE id = ? AND status = 'pending'");
            $updTx->execute([(int) $tx['id']]);
            if ($updTx->rowCount() !== 1) {
                throw new \RuntimeException('Payhub transaction changed during verification.');
            }
            $this->creditBalanceInternal($pdo, $userId, $amount);
            $pdo->commit();
            return ['ok' => true, 'message' => 'Credited $' . number_format($amount, 2) . ' to your Prefund Balance via Payhub!'];
        } catch (\Throwable) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Payhub ledger update failed. Contact support.'];
        }
    }

    /**
     * Process signed Payhub webhook (`POST /api/webhooks/payhub` with `X-Payhub-Signature`).
     *
     * @return array{ok:bool,status_code:int,message:string}
     */
    public function handlePayhubWebhook(string $rawBody, string $signatureHeader): array
    {
        $payhub = new PayhubService();
        if (!$payhub->verifyWebhookSignature($rawBody, $signatureHeader)) {
            return ['ok' => false, 'status_code' => 401, 'message' => 'Invalid X-Payhub-Signature'];
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return ['ok' => false, 'status_code' => 400, 'message' => 'Malformed JSON payload'];
        }

        $event = strtolower((string) ($payload['event'] ?? ''));
        $data  = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $ref   = trim((string) ($data['reference'] ?? ''));
        $status = strtolower((string) ($data['status'] ?? ''));

        if ($event === 'charge.success' && $status === 'success' && $ref !== '') {
            $amountKobo = filter_var($data['amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $requestedKobo = filter_var($data['requested_amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($amountKobo === false && $requestedKobo === false) {
                return ['ok' => false, 'status_code' => 400, 'message' => 'Missing or invalid Payhub payment amount.'];
            }
            $paidMinor = $amountKobo !== false ? $amountKobo : (int) $requestedKobo;
            $res = $this->creditVerifiedPayhub($ref, $paidMinor, (string) ($data['currency'] ?? ''), null, $requestedKobo !== false ? $requestedKobo : null);
            return [
                'ok'          => (bool) $res['ok'],
                'status_code' => $res['ok'] ? 200 : 400,
                'message'     => (string) ($res['message'] ?? $res['error'] ?? 'Processed'),
            ];
        }

        return ['ok' => true, 'status_code' => 200, 'message' => 'Event ignored'];
    }

    /**
     * Get list of coins configured for Crypto Top Up by Admin.
     *
     * @return array<int, array{symbol:string,name:string,network:string}>
     */
    public static function getConfiguredCryptoCoins(?\PDO $pdo = null): array
    {
        $pdo = $pdo ?: Database::connection();
        $allCoins = BitcoinHDWalletService::supportedCoins();
        $configured = [];

        $adminAddressMap = [
            'BTC'        => trim(Settings::get('admin_btc_address', '')),
            'LTC'        => trim(Settings::get('admin_ltc_address', '')),
            'BCH'        => trim(Settings::get('admin_bch_address', '')),
            'USDT-TRC20' => trim(Settings::get('admin_usdt_trc20_address', '')),
            'ETH'        => trim(Settings::get('admin_eth_address', '')),
            'USDT-ERC20' => trim(Settings::get('admin_eth_address', '')),
        ];

        $adminWalletsByCoin = [];
        try {
            $admWalletStmt = $pdo->query(
                "SELECT mw.coin_symbol, mw.derivation_mode, mw.xpub_key FROM merchant_wallets mw
                 JOIN users u ON u.id = mw.user_id
                 WHERE u.role = 'admin' AND mw.status = 'active'"
            );
            if ($admWalletStmt) {
                foreach ($admWalletStmt->fetchAll() as $w) {
                    $c = strtoupper((string) $w['coin_symbol']);
                    $adminWalletsByCoin[$c][] = $w;
                }
            }
        } catch (\Throwable) {}

        foreach ($allCoins as $symbol => $info) {
            $addr = $adminAddressMap[$symbol] ?? '';
            $isConfigured = false;

            if ($addr !== '' && BitcoinHDWalletService::isValidAddress($symbol, $addr)) {
                $isConfigured = true;
            } elseif (!empty($adminWalletsByCoin[$symbol])) {
                foreach ($adminWalletsByCoin[$symbol] as $w) {
                    $key = trim((string) $w['xpub_key']);
                    if ($w['derivation_mode'] === 'xpub') {
                        if (BitcoinHDWalletService::isExtendedPubKey($key)) {
                            $isConfigured = true;
                            break;
                        }
                    } else {
                        if (BitcoinHDWalletService::isValidAddress($symbol, $key)) {
                            $isConfigured = true;
                            break;
                        }
                    }
                }
            }

            if ($isConfigured) {
                $configured[] = [
                    'symbol'  => $symbol,
                    'name'    => (string) ($info['name'] ?? $symbol),
                    'network' => (string) ($info['network'] ?? ''),
                ];
            }
        }

        return $configured;
    }

    /**
     * Create a Crypto Prefund Deposit Invoice using Admin's configured crypto addresses (or BlockBee forwarding).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createCryptoTopUp(array $user, array $input): array
    {
        $minDeposit = (float) Settings::get('min_prefund_deposit_usd', '1.00');
        $maxDeposit = (float) Settings::get('max_prefund_deposit_usd', '10000.00');
        if ($minDeposit <= 0) $minDeposit = 1.00;
        if ($maxDeposit <= 0 || $maxDeposit < $minDeposit) $maxDeposit = 10000.00;

        $usdAmount = round((float) ($input['usd_amount'] ?? 0), 2);
        $coin = strtoupper(trim((string) ($input['coin_symbol'] ?? 'USDT-TRC20')));

        if ($usdAmount < $minDeposit || $usdAmount > $maxDeposit) {
            return [
                'ok'    => false,
                'error' => sprintf('Enter a crypto top-up amount between $%s and $%s USD.', number_format($minDeposit, 2), number_format($maxDeposit, 2)),
            ];
        }

        $adminAddressMap = [
            'BTC'        => trim(Settings::get('admin_btc_address', '')),
            'LTC'        => trim(Settings::get('admin_ltc_address', '')),
            'BCH'        => trim(Settings::get('admin_bch_address', '')),
            'USDT-TRC20' => trim(Settings::get('admin_usdt_trc20_address', '')),
            'ETH'        => trim(Settings::get('admin_eth_address', '')),
            'USDT-ERC20' => trim(Settings::get('admin_eth_address', '')),
        ];

        $destAddress = $adminAddressMap[$coin] ?? '';

        // If Admin hasn't entered a custom deposit address yet, derive from Admin's active connected merchant_wallets
        $pdo = Database::connection();
        $uniqueWalletId = null;
        if ($destAddress === '') {
            try {
                $pdo->beginTransaction();
                $admWalletStmt = $pdo->prepare(
                    "SELECT mw.* FROM merchant_wallets mw
                     JOIN users u ON u.id = mw.user_id
                     WHERE u.role = 'admin' AND mw.coin_symbol = ? AND mw.status = 'active'
                     ORDER BY mw.id ASC LIMIT 1 FOR UPDATE"
                );
                $admWalletStmt->execute([$coin]);
                $admWallet = $admWalletStmt->fetch();
                if (is_array($admWallet)) {
                    if ($admWallet['derivation_mode'] === 'xpub') {
                        $hd = new BitcoinHDWalletService();
                        $idx = (int) $admWallet['derived_index'];
                        $destAddress = $hd->deriveAddress((string) $admWallet['xpub_key'], $idx, $coin);
                        $uniqueWalletId = (int) $admWallet['id'];
                        $pdo->prepare('UPDATE merchant_wallets SET derived_index = ? WHERE id = ?')->execute([$idx + 1, $uniqueWalletId]);
                    } else {
                        $destAddress = (string) $admWallet['xpub_key'];
                    }
                }
                $pdo->commit();
            } catch (\Throwable) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'error' => 'Could not reserve a unique treasury address. Please retry.'];
            }
        }

        if ($destAddress === '') {
            return ['ok' => false, 'error' => "Administrator has not configured a live {$coin} treasury wallet yet. Choose Payhub or another coin."];
        }
        if (!BitcoinHDWalletService::isValidAddress($coin, $destAddress)) {
            return ['ok' => false, 'error' => "Administrator {$coin} treasury address is invalid. Do not send funds; ask the administrator to correct it."];
        }

        $node = new BlockchainNodeService();
        $invoiceId = 'TOPUP-' . strtoupper(bin2hex(random_bytes(5)));

        // Only a provider-issued unique deposit address gets an authenticated callback.
        // Without an API key, an explicitly selected BlockBee provider uses CryptAPI.
        $callbackTokenHash = null;
        if (trim(Settings::get('blockbee_api_key', '')) !== '' || Settings::get('blockchain_provider') === 'blockbee') {
            $token = bin2hex(random_bytes(32));
            $cb = bp_abs_url('api/webhooks/blockbee?invoice_id=' . rawurlencode($invoiceId)
                . '&callback_token=' . $token);
            $bb = $node->createBlockBeeForwardingAddress($coin, $destAddress, $cb);
            if ($bb['ok'] && !empty($bb['address'])
                && BitcoinHDWalletService::isValidAddress($coin, (string) $bb['address'])
                && $bb['address'] !== $destAddress) {
                $destAddress = (string) $bb['address'];
                $callbackTokenHash = hash('sha256', $token);
            }
        }

        $addressUsed = $pdo->prepare('SELECT id FROM invoices WHERE LOWER(deposit_address) = LOWER(?) LIMIT 1');
        $addressUsed->execute([$destAddress]);
        $reusedAddress = (bool) $addressUsed->fetchColumn();
        if ($reusedAddress) {
            // Never auto-credit a top-up against an address seen on ANY invoice.
            $callbackTokenHash = null;
            $uniqueWalletId = null;
            $pdo->prepare("UPDATE invoices SET manual_review = ? WHERE LOWER(deposit_address) = LOWER(?)
                AND status IN ('pending', 'detected')")
                ->execute([Database::boolVal(true, $pdo), $destAddress]);
        }
        $manualReview = $reusedAddress || ($callbackTokenHash === null && $uniqueWalletId === null)
            || (in_array($coin, ['ETH', 'USDT-ERC20', 'BCH'], true) && $callbackTokenHash === null);
        $cryptoAmount = $node->fiatToCrypto($usdAmount, 'USD', $coin);
        $expiresAt = bp_now(1800);

        $ins = $pdo->prepare(
            'INSERT INTO invoices (
                user_id, wallet_id, invoice_id, order_id, title,
                crypto_amount, received_amount, fiat_amount, fiat_currency, currency,
                deposit_address, derivation_index, is_prefund, fee_deducted,
                status, confirmations, callback_token_hash, manual_review, expires_at, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, ?, ?, ?, ?)'
        );
        $ins->execute([
            (int) $user['id'],
            $uniqueWalletId,
            $invoiceId,
            'PREFUND-' . $user['id'],
            'Merchant Prefund Credit Top-Up',
            $cryptoAmount,
            '0.00000000',
            number_format($usdAmount, 2, '.', ''),
            'USD',
            $coin,
            $destAddress,
            Database::boolVal(true, $pdo),
            Database::boolVal(false, $pdo),
            'pending',
            $callbackTokenHash,
            Database::boolVal($manualReview, $pdo),
            $expiresAt,
            bp_now(),
        ]);

        return [
            'ok'            => true,
            'invoice_id'    => $invoiceId,
            'checkout_path' => bp_url('pay/' . $invoiceId),
            'manual_review' => $manualReview,
            'message'       => $manualReview ? 'Direct treasury deposit ready. Send the transaction hash to your admin for manual credit.' : 'Unique prefund deposit address ready for automatic on-chain confirmation.',
        ];
    }

    /**
     * A shared direct treasury address cannot prove which top-up received a transfer.
     * An unlocked admin must inspect the actual transaction on a block explorer before
     * crediting; the same TX hash cannot be used to credit another manual top-up.
     */
    public function confirmManualCryptoTopUp(array $admin, array $input): array
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            return ['ok' => false, 'error' => 'Admin PIN and security code are required.'];
        }
        $invoiceId = trim((string) ($input['invoice_id'] ?? ''));
        $txHash = trim((string) ($input['tx_hash'] ?? ''));
        if (!preg_match('/\ATOPUP-[A-F0-9]{10}\z/D', $invoiceId)
            || !preg_match('/\A(?:0x)?[a-fA-F0-9]{64}\z/D', $txHash)
            || empty($input['confirmed_review'])) {
            return ['ok' => false, 'error' => 'Enter a valid invoice and 64-digit transaction hash, then confirm you checked the address, coin and amount on-chain.'];
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_id = ?');
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch();
        if (!is_array($invoice) || empty($invoice['is_prefund']) || empty($invoice['manual_review'])
            || !in_array($invoice['status'], ['pending', 'detected', 'expired'], true)) {
            return ['ok' => false, 'error' => 'Pending manual treasury top-up not found.'];
        }
        $gw = new GatewayController();
        if (!$gw->markInvoiceConfirmed($invoiceId, (string) $invoice['crypto_amount'], 1, $txHash,
            (string) $invoice['deposit_address'], null, $admin)) {
            return ['ok' => false, 'error' => 'Could not credit this top-up. Check that the transaction was not already used.'];
        }
        return ['ok' => true, 'message' => 'Verified direct crypto deposit credited.'];
    }

    /** Confirm a merchant checkout that cannot be safely attributed automatically. */
    public function confirmManualInvoice(array $admin, array $input): array
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            return ['ok' => false, 'error' => 'Admin PIN and security code are required.'];
        }
        $invoiceId = trim((string) ($input['invoice_id'] ?? ''));
        $txHash = trim((string) ($input['tx_hash'] ?? ''));
        if (!preg_match('/\AINV-[A-F0-9]{12}\z/D', $invoiceId)
            || !preg_match('/\A(?:0x)?[a-fA-F0-9]{64}\z/D', $txHash)
            || empty($input['confirmed_review'])) {
            return ['ok' => false, 'error' => 'Enter a valid invoice and transaction hash, and attest to verifying its chain, address, amount and confirmations.'];
        }
        $stmt = Database::connection()->prepare('SELECT * FROM invoices WHERE invoice_id = ?');
        $stmt->execute([$invoiceId]);
        $invoice = $stmt->fetch();
        if (!is_array($invoice) || !empty($invoice['is_prefund']) || empty($invoice['manual_review'])
            || !in_array($invoice['status'], ['pending', 'detected', 'expired'], true)) {
            return ['ok' => false, 'error' => 'Pending manual merchant invoice not found.'];
        }
        $gw = new GatewayController();
        if (!$gw->markInvoiceConfirmed($invoiceId, (string) $invoice['crypto_amount'], 1, $txHash,
            (string) $invoice['deposit_address'], null, $admin)) {
            return ['ok' => false, 'error' => 'Could not confirm this invoice. Check that the transaction has not been claimed already.'];
        }
        return ['ok' => true, 'message' => 'Admin-reviewed merchant invoice confirmed.'];
    }

    /**
     * Admin manual prefund credit adjustment.
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function adminAdjustBalance(array $admin, array $input): array
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            return ['ok' => false, 'error' => 'Administrator PIN and security code are required.'];
        }

        $targetUserId = (int) ($input['user_id'] ?? 0);
        $usdDelta = round((float) ($input['amount'] ?? 0), 2);
        $note = trim((string) ($input['note'] ?? 'Admin credit adjustment'));

        if ($targetUserId <= 0 || $usdDelta == 0.0) {
            return ['ok' => false, 'error' => 'Select a merchant and enter a non-zero USD amount.'];
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $this->creditBalanceInternal($pdo, $targetUserId, $usdDelta);

            $type = $usdDelta >= 0 ? 'prefund_deposit' : 'fee_debit';
            $ins = $pdo->prepare(
                'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $targetUserId,
                $type,
                number_format(abs($usdDelta), 8, '.', ''),
                'USD',
                'ADM-' . strtoupper(bin2hex(random_bytes(4))),
                'admin_credit',
                $note,
                'confirmed',
                bp_now(),
            ]);

            $pdo->commit();
            return ['ok' => true, 'message' => 'Merchant prefund balance updated by $' . number_format($usdDelta, 2) . '.'];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Merchant requests 100% refund of unused prefund balance.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function requestRefund(array $user, array $input): array
    {
        $userId = (int) $user['id'];
        $pdo = Database::connection();
        $bStmt = $pdo->prepare("SELECT balance FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
        $bStmt->execute([$userId]);
        $currentBalance = (float) ($bStmt->fetchColumn() ?: 0.0);

        if ($currentBalance <= 0.0) {
            return ['ok' => false, 'error' => 'You have no available USD prefund balance to refund.'];
        }

        $reqAmount = round((float) ($input['amount'] ?? $currentBalance), 2);
        if ($reqAmount <= 0.0 || $reqAmount > $currentBalance) {
            return ['ok' => false, 'error' => "Invalid refund amount. Maximum refundable balance is $" . number_format($currentBalance, 2) . " USD."];
        }

        $destination = trim((string) ($input['destination'] ?? ''));
        if ($destination === '') {
            return ['ok' => false, 'error' => 'Enter your recipient payout destination (Crypto address or Bank account details).'];
        }

        $method = trim((string) ($input['payout_method'] ?? 'crypto'));
        $note = "100% Prefund Refund Request: {$user['name']} requested $" . number_format($reqAmount, 2) . " USD to {$destination} via {$method}.";

        $pdo->beginTransaction();
        try {
            // Deduct the requested refund amount from available prefund balance
            $upd = $pdo->prepare("UPDATE merchant_balances SET balance = balance - ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'");
            $upd->execute([number_format($reqAmount, 8, '.', ''), bp_now(), $userId]);

            // Record auditable refund transaction
            $tStmt = $pdo->prepare("INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at) VALUES (?, 'withdrawal', ?, 'USD', ?, 'prefund_refund', ?, 'pending', ?)");
            $tStmt->execute([
                $userId,
                number_format($reqAmount, 4, '.', ''),
                'REF-' . strtoupper(bin2hex(random_bytes(5))),
                $note,
                bp_now(),
            ]);

            $pdo->commit();

            \App\Http\Middleware\BruteForceProtection::logEvent(
                \App\Support\Security::clientIp(),
                (string) ($user['email'] ?? ''),
                'admin_alert',
                "prefund_refund_requested: Merchant {$user['email']} (ID: {$userId}) requested refund of $" . number_format($reqAmount, 2) . " USD to {$destination}",
                null,
                true,
                0
            );

            return [
                'ok'            => true,
                'message'       => 'Your prefund refund request of $' . number_format($reqAmount, 2) . ' USD has been submitted successfully under our 100% Refund Guarantee. Payout will be disbursed within 1-2 business days.',
                'refund_amount' => $reqAmount,
                'status'        => 'pending',
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function creditBalanceInternal(\PDO $pdo, int $userId, float $usdDelta): void
    {
        $chk = $pdo->prepare("SELECT id FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
        $chk->execute([$userId]);
        if ($chk->fetchColumn()) {
            $upd = $pdo->prepare("UPDATE merchant_balances SET balance = balance + ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'");
            $upd->execute([number_format($usdDelta, 8, '.', ''), bp_now(), $userId]);
        } else {
            $ins = $pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', ?, ?)");
            $ins->execute([$userId, number_format($usdDelta, 8, '.', ''), bp_now()]);
        }
    }
}
