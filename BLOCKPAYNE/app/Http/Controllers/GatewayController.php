<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountSecurity;
use App\Services\BitcoinHDWalletService;
use App\Services\BlockchainNodeService;
use App\Services\NotificationService;
use App\Support\Database;
use App\Support\Settings;
use App\Support\WebhookTarget;

/**
 * Non-Custodial Crypto Gateway Controller:
 * - Merchant xPub / Forwarding Wallets
 * - Deterministic Child Address Derivation
 * - Invoices, Payment Links, Polling, BlockBee Webhooks & Merchant REST API v1
 */
final class GatewayController
{
    private BitcoinHDWalletService $hd;
    private BlockchainNodeService $node;

    public function __construct()
    {
        $this->hd = new BitcoinHDWalletService();
        $this->node = new BlockchainNodeService();
    }

    /**
     * Add a non-custodial wallet (either BIP32/84 xPub/yPub/zPub/Ltub OR direct address / BlockBee).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array{ok:bool,wallet?:array<string,mixed>,sample_address?:string,message?:string,error?:string}
     */
    public function addWallet(array $user, array $input): array
    {
        $userId = (int) $user['id'];
        $coin = strtoupper(trim((string) ($input['coin_symbol'] ?? 'BTC')));
        $label = trim((string) ($input['wallet_label'] ?? ($coin . ' Wallet')));
        $keyOrAddr = trim((string) ($input['xpub_key'] ?? ''));
        $requestedMode = strtolower(trim((string) ($input['derivation_mode'] ?? 'auto')));

        $supported = BitcoinHDWalletService::supportedCoins();
        if (!isset($supported[$coin])) {
            return ['ok' => false, 'error' => 'Unsupported cryptocurrency selected.'];
        }
        if ($keyOrAddr === '') {
            return ['ok' => false, 'error' => 'Paste your wallet xPub/zPub key or destination crypto address.'];
        }

        // Security check: never allow merchants to accidentally paste an xprv private key!
        if (preg_match('/^(xprv|yprv|zprv|tprv|uprv|vprv|Ltpv)/', $keyOrAddr)) {
            return ['ok' => false, 'error' => 'Never paste a private key (xprv)! BLOCKPAYNE is 100% non-custodial — use your public xpub/ypub/zpub or receiving address only.'];
        }

        $mode = 'xpub';
        $sampleAddress = '';

        if (BitcoinHDWalletService::isExtendedPubKey($keyOrAddr)) {
            $mode = 'xpub';
            try {
                $sampleAddress = $this->hd->deriveAddress($keyOrAddr, 0, $coin);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'Could not derive child address from xPub: ' . $e->getMessage()];
            }
        } elseif (BitcoinHDWalletService::isValidAddress($coin, $keyOrAddr)) {
            $mode = ($requestedMode === 'blockbee' || Settings::get('blockchain_provider', 'auto') === 'blockbee')
                ? 'blockbee'
                : 'address';
            $sampleAddress = $keyOrAddr;
        } else {
            return [
                'ok'    => false,
                'error' => "Invalid {$coin} xPub/zPub or wallet address format. Check your wallet export and try again.",
            ];
        }

        $pdo = Database::connection();
        $ins = $pdo->prepare(
            'INSERT INTO merchant_wallets (user_id, coin_symbol, wallet_label, derivation_mode, xpub_key, derived_index, status, created_at)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?)'
        );
        $ins->execute([$userId, $coin, $label ?: ($coin . ' Wallet'), $mode, $keyOrAddr, 'active', bp_now()]);
        $walletId = (int) $pdo->lastInsertId();

        return [
            'ok'             => true,
            'message'        => "{$coin} wallet connected ({$mode} mode).",
            'sample_address' => $sampleAddress,
            'wallet'         => [
                'id'              => $walletId,
                'coin_symbol'     => $coin,
                'wallet_label'    => $label,
                'derivation_mode' => $mode,
                'derived_index'   => 0,
                'status'          => 'active',
            ],
        ];
    }

    /**
     * Preview the first 3 derived addresses for an xPub so merchants can match against their wallet app.
     *
     * @return array<string, mixed>
     */
    public function previewDerivation(string $xpub, string $coin = 'BTC'): array
    {
        $coin = strtoupper(trim($coin));
        $key = trim($xpub);
        if (!BitcoinHDWalletService::isExtendedPubKey($key)) {
            return ['ok' => false, 'error' => 'Enter a valid xpub, ypub, zpub, or Ltub extended public key.'];
        }
        try {
            $list = [];
            for ($i = 0; $i < 3; $i++) {
                $list[] = [
                    'index'   => $i,
                    'path'    => "m/0/{$i}",
                    'address' => $this->hd->deriveAddress($key, $i, $coin),
                ];
            }
            return ['ok' => true, 'coin' => $coin, 'addresses' => $list];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function deleteWallet(array $user, int $walletId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('DELETE FROM merchant_wallets WHERE id = ? AND user_id = ?');
        $stmt->execute([$walletId, (int) $user['id']]);
        return ['ok' => true, 'message' => 'Wallet removed.'];
    }

    public function toggleWallet(array $user, int $walletId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT status FROM merchant_wallets WHERE id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$walletId, (int) $user['id']]);
        $curr = $stmt->fetchColumn();
        if (!$curr) {
            return ['ok' => false, 'error' => 'Wallet not found.'];
        }
        $next = ($curr === 'active') ? 'inactive' : 'active';
        $upd = $pdo->prepare('UPDATE merchant_wallets SET status = ? WHERE id = ? AND user_id = ?');
        $upd->execute([$next, $walletId, (int) $user['id']]);
        return ['ok' => true, 'status' => $next, 'message' => 'Wallet marked ' . $next . '.'];
    }

    /**
     * Create a new non-custodial crypto invoice for a merchant.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createInvoice(int $merchantId, array $input, bool $allowNetworkRates = true): array
    {
        $fiatAmount = round((float) ($input['fiat_amount'] ?? $input['amount'] ?? 0), 2);
        $fiatCurrency = strtoupper(trim((string) ($input['fiat_currency'] ?? 'USD')));
        $coin = strtoupper(trim((string) ($input['currency'] ?? $input['coin_symbol'] ?? 'AUTO')));
        if ($coin === '') {
            $coin = 'AUTO';
        }
        $orderId = trim((string) ($input['order_id'] ?? ''));
        $title = trim((string) ($input['title'] ?? ($orderId !== '' ? "Order #{$orderId}" : 'Crypto Payment')));
        $buyerEmail = trim((string) ($input['buyer_email'] ?? ''));
        $callbackUrl = trim((string) ($input['callback_url'] ?? ''));
        $redirectUrl = trim((string) ($input['redirect_url'] ?? ''));
        if ($callbackUrl !== '' && !WebhookTarget::isValid($callbackUrl)) {
            return ['ok' => false, 'error' => 'Merchant webhook callbacks require a public HTTPS URL.'];
        }
        if ($redirectUrl !== '' && !preg_match('#^https?://#i', $redirectUrl)) {
            $redirectUrl = '';
        }

        $rawMeta = $input['metadata'] ?? null;
        $metadataJson = null;
        $metadataDecoded = null;
        if (is_array($rawMeta)) {
            $metadataJson = json_encode($rawMeta, JSON_UNESCAPED_SLASHES);
            $metadataDecoded = $rawMeta;
        } elseif (is_string($rawMeta) && trim($rawMeta) !== '') {
            $parsedMeta = json_decode($rawMeta, true);
            if (is_array($parsedMeta)) {
                $metadataJson = json_encode($parsedMeta, JSON_UNESCAPED_SLASHES);
                $metadataDecoded = $parsedMeta;
            } else {
                $metadataJson = json_encode(['note' => trim($rawMeta)], JSON_UNESCAPED_SLASHES);
                $metadataDecoded = ['note' => trim($rawMeta)];
            }
        }

        if ($fiatAmount <= 0) {
            return ['ok' => false, 'error' => 'Enter a payment amount greater than 0.'];
        }
        if (!in_array($fiatCurrency, ['USD', 'NGN', 'EUR', 'GBP'], true)) {
            $fiatCurrency = 'USD';
        }

        $pdo = Database::connection();

        // Check merchant prefund balance
        $minBalance = Settings::float('min_prefund_balance_usd', 0.00);
        $balStmt = $pdo->prepare("SELECT balance FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
        $balStmt->execute([$merchantId]);
        $currentBalance = (float) ($balStmt->fetchColumn() ?: 0.0);

        $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND status = ? LIMIT 1');
        $uStmt->execute([$merchantId, 'active']);
        $merchantRow = $uStmt->fetch();
        if (!is_array($merchantRow) || !AccountSecurity::gatewayReady($merchantRow)) {
            return ['ok' => false, 'error' => 'Merchant security enrollment or identity approval is required before creating invoices.'];
        }

        if (($merchantRow['role'] ?? 'merchant') !== 'admin' && $currentBalance <= $minBalance && Settings::float('gateway_fee_percent', 0.50) > 0) {
            return [
                'ok'    => false,
                'error' => 'Insufficient Prefund Credit balance ($' . number_format($currentBalance, 2) . '). Top up your fee credit via Payhub or Crypto first.',
            ];
        }

        // Locate merchant's active wallet (supports "AUTO" coin selection for CMS/plugin checkouts)
        if ($coin === 'AUTO') {
            $autoStmt = $pdo->prepare("SELECT * FROM merchant_wallets WHERE user_id = ? AND status = 'active' ORDER BY id ASC LIMIT 1");
            $autoStmt->execute([$merchantId]);
            $wallet = $autoStmt->fetch();
            if (!is_array($wallet)) {
                return [
                    'ok'    => false,
                    'error' => 'No active crypto wallet connected yet. Add at least one xPub or wallet address in Wallets first.',
                ];
            }
            $coin = strtoupper((string) $wallet['coin_symbol']);
        } else {
            $wStmt = $pdo->prepare("SELECT * FROM merchant_wallets WHERE user_id = ? AND coin_symbol = ? AND status = 'active' ORDER BY id ASC LIMIT 1");
            $wStmt->execute([$merchantId, $coin]);
            $wallet = $wStmt->fetch();
            if (!is_array($wallet)) {
                return [
                    'ok'    => false,
                    'error' => "No active {$coin} wallet connected yet. Add your {$coin} xPub or address in Wallets first.",
                ];
            }
        }

        $merchantMarkup = (float) ($merchantRow['exchange_markup_percent'] ?? 0.0);
        $cryptoAmount = $this->node->fiatToCrypto($fiatAmount, $fiatCurrency, $coin, $allowNetworkRates, $merchantMarkup);
        $invoiceId = 'INV-' . strtoupper(bin2hex(random_bytes(6)));
        $expiryMin = max(5, Settings::int('invoice_expiry_minutes', 30));
        $expiresAt = bp_now($expiryMin * 60);
        $finalCallback = $callbackUrl !== '' ? $callbackUrl : (string) ($merchantRow['callback_url'] ?? '');
        $callbackTokenHash = null;

        $pdo->beginTransaction();
        try {
            $lockSql = 'SELECT id, derived_index, derivation_mode, xpub_key FROM merchant_wallets WHERE id = ? FOR UPDATE';
            $lockStmt = $pdo->prepare($lockSql);
            $lockStmt->execute([(int) $wallet['id']]);
            $lockedWallet = $lockStmt->fetch() ?: $wallet;

            $index = (int) ($lockedWallet['derived_index'] ?? 0);
            $mode = (string) ($lockedWallet['derivation_mode'] ?? 'xpub');
            $keyOrAddr = trim((string) $lockedWallet['xpub_key']);

            if ($mode === 'xpub') {
                $depositAddress = $this->hd->deriveAddress($keyOrAddr, $index, $coin);
            } elseif ($mode === 'blockbee') {
                $token = bin2hex(random_bytes(32));
                $cbHook = bp_abs_url('api/webhooks/blockbee?invoice_id=' . rawurlencode($invoiceId)
                    . '&callback_token=' . $token);
                $bb = $this->node->createBlockBeeForwardingAddress($coin, $keyOrAddr, $cbHook);
                $forwarded = (string) ($bb['address'] ?? '');
                if ($bb['ok'] && BitcoinHDWalletService::isValidAddress($coin, $forwarded) && $forwarded !== $keyOrAddr) {
                    $depositAddress = $forwarded;
                    $callbackTokenHash = hash('sha256', $token);
                } else {
                    $depositAddress = $keyOrAddr; // direct fallback; no callback is authorized
                }
            } else {
                $depositAddress = $keyOrAddr;
            }

            $autoAddress = $mode === 'xpub' || $callbackTokenHash !== null;
            // ETH/ERC20 and BCH cannot be safely auto-attributed by balance polling.
            // They need a provider callback with a transaction hash or admin review.
            $needsReview = !$autoAddress
                || (in_array($coin, ['ETH', 'USDT-ERC20', 'BCH'], true) && $callbackTokenHash === null);
            $existingAddress = $pdo->prepare('SELECT currency FROM invoices WHERE LOWER(deposit_address) = LOWER(?)');
            $existingAddress->execute([$depositAddress]);
            foreach ($existingAddress->fetchAll() as $addressRow) {
                if (self::networkForCoin((string) $addressRow['currency']) === self::networkForCoin($coin)) {
                    $needsReview = true;
                    $pdo->prepare("UPDATE invoices SET manual_review = ? WHERE LOWER(deposit_address) = LOWER(?)
                        AND status IN ('pending', 'detected')")
                        ->execute([Database::boolVal(true, $pdo), $depositAddress]);
                    break;
                }
            }

            $updW = $pdo->prepare('UPDATE merchant_wallets SET derived_index = ? WHERE id = ?');
            $updW->execute([$index + 1, (int) $wallet['id']]);

            $ins = $pdo->prepare(
                'INSERT INTO invoices (
                    user_id, wallet_id, invoice_id, order_id, title, buyer_email,
                    crypto_amount, received_amount, fiat_amount, fiat_currency, currency,
                    deposit_address, derivation_index, is_prefund, fee_deducted,
                    status, confirmations, callback_url, callback_token_hash, manual_review, redirect_url, metadata, expires_at, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $merchantId,
                (int) $wallet['id'],
                $invoiceId,
                $orderId ?: null,
                $title,
                $buyerEmail ?: null,
                $cryptoAmount,
                '0.00000000',
                number_format($fiatAmount, 2, '.', ''),
                $fiatCurrency,
                $coin,
                $depositAddress,
                $index,
                Database::boolVal(false, $pdo),
                Database::boolVal(false, $pdo),
                'pending',
                0,
                $finalCallback ?: null,
                $callbackTokenHash,
                Database::boolVal($needsReview, $pdo),
                $redirectUrl ?: null,
                $metadataJson,
                $expiresAt,
                bp_now(),
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Failed to create invoice: ' . $e->getMessage()];
        }

        return [
            'ok'              => true,
            'invoice_id'      => $invoiceId,
            'order_id'        => $orderId,
            'title'           => $title,
            'fiat_amount'     => number_format($fiatAmount, 2, '.', ''),
            'fiat_currency'   => $fiatCurrency,
            'crypto_amount'   => $cryptoAmount,
            'currency'        => $coin,
            'available_coins' => $this->getMerchantActiveCoins($merchantId),
            'deposit_address' => $depositAddress,
            'payment_uri'     => BitcoinHDWalletService::buildPaymentUri($coin, $depositAddress, $cryptoAmount),
            'checkout_url'        => bp_abs_url('pay/' . $invoiceId),
            'checkout_path'       => bp_url('pay/' . $invoiceId),
            'inline_checkout_url' => bp_abs_url('pay/' . $invoiceId . '?inline=1'),
            'inline_script_url'   => bp_abs_url('inline.js'),
            'redirect_url'        => $redirectUrl,
            'metadata'        => $metadataDecoded,
            'status'          => 'pending',
            'manual_review'   => $needsReview,
            'expires_at'      => $expiresAt,
        ];
    }

    /**
     * Return distinct active coin symbols connected by a merchant.
     *
     * @return list<string>
     */
    public function getMerchantActiveCoins(int $merchantId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare("SELECT coin_symbol FROM merchant_wallets WHERE user_id = ? AND status = 'active' ORDER BY id ASC");
        $stmt->execute([$merchantId]);
        $coins = [];
        foreach ($stmt->fetchAll() as $row) {
            $sym = strtoupper((string) ($row['coin_symbol'] ?? ''));
            if ($sym !== '' && !in_array($sym, $coins, true)) {
                $coins[] = $sym;
            }
        }
        return $coins;
    }

    /**
     * Return accepted cryptocurrency metadata for a merchant or platform.
     * Allows merchant websites and API developers to dynamically sync accepted coins without hardcoding.
     *
     * @return array{ok:bool,merchant_id:int,accepted_coins:list<string>,currencies:list<array<string,mixed>>,count:int}
     */
    public function getAcceptedCurrencies(int $merchantId): array
    {
        $allCoins = BitcoinHDWalletService::supportedCoins();
        $activeCoins = $merchantId > 0 ? $this->getMerchantActiveCoins($merchantId) : [];

        $hasCustodial = false;
        $allowedCustodialPay = [];
        if ($merchantId > 0) {
            $account = \App\Services\Providers\ProviderAccounts::forMerchant($merchantId);
            if (is_array($account) && \App\Services\Providers\ProviderAccounts::canCreate($account)['ok']) {
                $hasCustodial = true;
                foreach (explode(',', (string) ($account['allowed_assets'] ?? '')) as $entry) {
                    $p = \App\Services\Providers\NowPaymentsClient::payCurrencyFor(trim($entry));
                    if ($p !== null) {
                        $allowedCustodialPay[$p] = true;
                    }
                }
            }
        }

        // Merge any custody-supported assets into the global list
        $custodyMap = \App\Services\Providers\NowPaymentsClient::supportedSymbols();
        foreach ($custodyMap as $cSym => $cMeta) {
            if (!isset($allCoins[$cSym])) {
                $allCoins[$cSym] = [
                    'symbol'     => $cSym,
                    'name'       => $cMeta['name'],
                    'network'    => $cMeta['network'],
                    'decimals'   => $cMeta['decimals'],
                    'uri_scheme' => $cMeta['uri_scheme'],
                ];
            }
        }

        $currencies = [];
        $acceptedCoins = [];

        foreach ($allCoins as $sym => $meta) {
            $hasDirect = in_array($sym, $activeCoins, true);
            $payCur = \App\Services\Providers\NowPaymentsClient::payCurrencyFor($sym);
            $hasNp = $hasCustodial && ($payCur !== null && isset($allowedCustodialPay[$payCur]));

            $directEligible = isset(BitcoinHDWalletService::supportedCoins()[$sym]);
            $isAccepted = ($merchantId <= 0) || empty($activeCoins) ? $directEligible : ($hasDirect || $hasNp);

            $rails = [];
            if ($hasDirect || (empty($activeCoins) && $directEligible)) {
                $rails[] = 'direct';
            }
            if ($hasNp || ($merchantId <= 0 && $payCur !== null)) {
                $rails[] = 'nowpayments';
            }

            if ($isAccepted && !empty($rails)) {
                $acceptedCoins[] = $sym;
            }

            $currencies[] = [
                'symbol'        => $sym,
                'name'          => $meta['name'],
                'network'       => $meta['network'],
                'decimals'      => (int) $meta['decimals'],
                'uri_scheme'    => $meta['uri_scheme'],
                'is_accepted'   => $isAccepted && !empty($rails),
                'has_direct'    => $hasDirect,
                'has_custodial' => $hasNp,
                'rails'         => array_values(array_unique($rails)),
            ];
        }

        return [
            'ok'             => true,
            'merchant_id'    => $merchantId,
            'accepted_coins' => $acceptedCoins,
            'currencies'     => $currencies,
            'count'          => count($acceptedCoins),
        ];
    }

    /**
     * Allow a buyer on `/pay/{invoice_id}` to switch payment cryptocurrency while invoice is still unpaid (`pending`).
     * Ideal for WHMCS, WooCommerce, Shopify, Wix, PrestaShop, Joomla, FOSSBilling, Invoice Ninja & Telegram checkouts.
     *
     * @return array<string, mixed>
     */
    public function switchInvoiceCoin(string $invoiceId, string $newCoin, bool $allowNetworkRates = true): array
    {
        $invoiceId = trim($invoiceId);
        $newCoin = strtoupper(trim($newCoin));
        if ($invoiceId === '' || $newCoin === '') {
            return ['ok' => false, 'error' => 'Missing invoice_id or coin symbol.'];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_id = ? LIMIT 1');
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if (!is_array($inv)) {
            return ['ok' => false, 'error' => 'Invoice not found.'];
        }
        if (!empty($inv['is_prefund'])) {
            return ['ok' => false, 'error' => 'Prefund invoices are locked to the selected network.'];
        }
        if ((string) $inv['status'] !== 'pending' || ((float) ($inv['received_amount'] ?? 0)) > 0) {
            return ['ok' => false, 'error' => 'Payment is already detected or settled; coin can no longer be changed.'];
        }
        if (!empty($inv['expires_at']) && strtotime((string) $inv['expires_at'] . ' UTC') < time()) {
            return ['ok' => false, 'error' => 'This invoice has expired.'];
        }

        if (strtoupper((string) $inv['currency']) === $newCoin) {
            $fmt = $this->formatInvoice($inv);
            $fmt['qr_svg'] = \App\Support\QrCode::svg($fmt['payment_uri'], 212);
            return ['ok' => true, 'invoice' => $fmt];
        }

        $merchantId = (int) $inv['user_id'];
        $merchantStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND status = 'active' LIMIT 1");
        $merchantStmt->execute([$merchantId]);
        $merchant = $merchantStmt->fetch();
        if (!is_array($merchant) || !AccountSecurity::gatewayReady($merchant)) {
            return ['ok' => false, 'error' => 'Merchant security enrollment or identity approval is required before changing payment networks.'];
        }
        $wStmt = $pdo->prepare("SELECT * FROM merchant_wallets WHERE user_id = ? AND coin_symbol = ? AND status = 'active' ORDER BY id ASC LIMIT 1");
        $wStmt->execute([$merchantId, $newCoin]);
        $wallet = $wStmt->fetch();
        if (!is_array($wallet)) {
            return ['ok' => false, 'error' => "Merchant does not have an active {$newCoin} wallet."];
        }

        $fiatAmount = (float) $inv['fiat_amount'];
        $fiatCurrency = (string) ($inv['fiat_currency'] ?: 'USD');
        $merchantMarkup = (float) ($merchant['exchange_markup_percent'] ?? 0.0);
        $cryptoAmount = $this->node->fiatToCrypto($fiatAmount, $fiatCurrency, $newCoin, $allowNetworkRates, $merchantMarkup);
        $callbackTokenHash = null;

        $pdo->beginTransaction();
        try {
            $invoiceLock = $pdo->prepare('SELECT status, received_amount, expires_at FROM invoices WHERE id = ? FOR UPDATE');
            $invoiceLock->execute([(int) $inv['id']]);
            $current = $invoiceLock->fetch();
            if (!is_array($current) || $current['status'] !== 'pending'
                || (float) $current['received_amount'] > 0
                || (!empty($current['expires_at']) && strtotime((string) $current['expires_at'] . ' UTC') < time())) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Payment status changed. Refresh checkout before switching networks.'];
            }
            $lockStmt = $pdo->prepare('SELECT id, derived_index, derivation_mode, xpub_key FROM merchant_wallets WHERE id = ? FOR UPDATE');
            $lockStmt->execute([(int) $wallet['id']]);
            $lockedWallet = $lockStmt->fetch() ?: $wallet;

            $index = (int) ($lockedWallet['derived_index'] ?? 0);
            $mode = (string) ($lockedWallet['derivation_mode'] ?? 'xpub');
            $keyOrAddr = trim((string) $lockedWallet['xpub_key']);

            if ($mode === 'xpub') {
                $depositAddress = $this->hd->deriveAddress($keyOrAddr, $index, $newCoin);
            } elseif ($mode === 'blockbee') {
                $token = bin2hex(random_bytes(32));
                $cbHook = bp_abs_url('api/webhooks/blockbee?invoice_id=' . rawurlencode($invoiceId)
                    . '&callback_token=' . $token);
                $bb = $this->node->createBlockBeeForwardingAddress($newCoin, $keyOrAddr, $cbHook);
                $forwarded = (string) ($bb['address'] ?? '');
                if ($bb['ok'] && BitcoinHDWalletService::isValidAddress($newCoin, $forwarded) && $forwarded !== $keyOrAddr) {
                    $depositAddress = $forwarded;
                    $callbackTokenHash = hash('sha256', $token);
                } else {
                    $depositAddress = $keyOrAddr;
                }
            } else {
                $depositAddress = $keyOrAddr;
            }

            $needsReview = !($mode === 'xpub' || $callbackTokenHash !== null)
                || (in_array($newCoin, ['ETH', 'USDT-ERC20', 'BCH'], true) && $callbackTokenHash === null);
            $addressCheck = $pdo->prepare('SELECT currency FROM invoices WHERE LOWER(deposit_address) = LOWER(?) AND id <> ?');
            $addressCheck->execute([$depositAddress, (int) $inv['id']]);
            foreach ($addressCheck->fetchAll() as $addressRow) {
                if (self::networkForCoin((string) $addressRow['currency']) === self::networkForCoin($newCoin)) {
                    $needsReview = true;
                    $pdo->prepare("UPDATE invoices SET manual_review = ? WHERE LOWER(deposit_address) = LOWER(?)
                        AND status IN ('pending', 'detected')")
                        ->execute([Database::boolVal(true, $pdo), $depositAddress]);
                    break;
                }
            }
            $pdo->prepare('UPDATE merchant_wallets SET derived_index = ? WHERE id = ?')
                ->execute([$index + 1, (int) $wallet['id']]);

            $updInv = $pdo->prepare(
                "UPDATE invoices
                 SET wallet_id = ?, currency = ?, crypto_amount = ?, deposit_address = ?, derivation_index = ?, callback_token_hash = ?, manual_review = ?
                 WHERE id = ? AND status = 'pending'"
            );
            $updInv->execute([
                (int) $wallet['id'],
                $newCoin,
                $cryptoAmount,
                $depositAddress,
                $index,
                $callbackTokenHash,
                Database::boolVal($needsReview, $pdo),
                (int) $inv['id'],
            ]);
            if ($updInv->rowCount() !== 1) {
                throw new \RuntimeException('Invoice was no longer pending.');
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Could not switch coin: ' . $e->getMessage()];
        }

        $reStmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? LIMIT 1');
        $reStmt->execute([(int) $inv['id']]);
        $updated = $reStmt->fetch() ?: $inv;
        $fmt = $this->formatInvoice($updated);
        $fmt['qr_svg'] = \App\Support\QrCode::svg($fmt['payment_uri'], 212);

        return ['ok' => true, 'invoice' => $fmt];
    }

    /**
     * List invoices belonging to a merchant (used by REST API v1 `GET /api/v1/invoices`).
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function listMerchantInvoices(int $merchantId, array $filters = []): array
    {
        $pdo = Database::connection();
        $where = ['user_id = ?'];
        $params = [$merchantId];

        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        if (in_array($status, ['pending', 'detected', 'confirmed', 'expired'], true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        }

        $orderId = trim((string) ($filters['order_id'] ?? ''));
        if ($orderId !== '') {
            $where[] = 'order_id = ?';
            $params[] = $orderId;
        }

        $limit = max(1, min(100, (int) ($filters['limit'] ?? 25)));
        $sql = 'SELECT * FROM invoices WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT ' . $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return array_map([$this, 'formatInvoice'], $stmt->fetchAll());
    }

    /**
     * Fetch invoice and optionally poll live blockchain nodes if still pending/detected.
     *
     * @return array<string, mixed>|null
     */
    public function getAndPollInvoice(string $invoiceId, bool $pollChain = true): ?array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_id = ? LIMIT 1');
        $stmt->execute([trim($invoiceId)]);
        $inv = $stmt->fetch();
        if (!is_array($inv)) {
            return null;
        }

        // Expire stale pending invoices
        if ($inv['status'] === 'pending' && !empty($inv['expires_at']) && strtotime((string) $inv['expires_at'] . ' UTC') < time()) {
            $exp = $pdo->prepare("UPDATE invoices SET status = 'expired' WHERE id = ? AND status = 'pending'");
            $exp->execute([(int) $inv['id']]);
            $inv['status'] = 'expired';
            return $this->formatInvoice($inv);
        }

        // A provider invoice has no chain address to watch. Its only settlement
        // path is ProviderPayments::reconcile(), which re-reads the provider.
        if ((string) ($inv['rail'] ?? 'direct') !== 'direct') {
            return $this->formatInvoice($inv);
        }

        $manualReview = $this->requiresManualReview($inv, $pdo);
        if ($manualReview && empty($inv['manual_review']) && in_array($inv['status'], ['pending', 'detected'], true)) {
            $pdo->prepare('UPDATE invoices SET manual_review = ? WHERE id = ?')
                ->execute([Database::boolVal(true, $pdo), (int) $inv['id']]);
            $inv['manual_review'] = Database::boolVal(true, $pdo);
        }
        if ($pollChain && !$manualReview && in_array($inv['status'], ['pending', 'detected'], true)) {
            $createdTs = strtotime((string) $inv['created_at'] . ' UTC') ?: 0;
            $check = $this->node->checkAddressPayment(
                (string) $inv['currency'],
                (string) $inv['deposit_address'],
                (float) $inv['crypto_amount'],
                $createdTs,
                !empty($inv['tx_hash']) ? (string) $inv['tx_hash'] : null
            );

            if ($check['confirmed']) {
                $this->markInvoiceConfirmed(
                    (string) $inv['invoice_id'],
                    (string) $check['received_amount'],
                    max(1, (int) $check['confirmations']),
                    $check['tx_hash'],
                    (string) $inv['deposit_address']
                );
                $stmt->execute([trim($invoiceId)]);
                $inv = $stmt->fetch() ?: $inv;
            } elseif ($check['detected'] && $inv['status'] === 'pending') {
                $upd = $pdo->prepare("UPDATE invoices SET status = 'detected', received_amount = ?, tx_hash = ? WHERE id = ? AND status = 'pending' AND deposit_address = ?");
                $upd->execute([$check['received_amount'], $check['tx_hash'], (int) $inv['id'], (string) $inv['deposit_address']]);
                if ($upd->rowCount() === 1) {
                    $inv['status'] = 'detected';
                    $inv['received_amount'] = $check['received_amount'];
                    $inv['tx_hash'] = $check['tx_hash'];
                    $this->dispatchMerchantWebhook((string) $inv['invoice_id'], 'invoice.detected');
                } else {
                    $stmt->execute([trim($invoiceId)]);
                    $inv = $stmt->fetch() ?: $inv;
                }
            }
        }

        return $this->formatInvoice($inv);
    }

    private static function networkForCoin(string $coin): string
    {
        return match (strtoupper($coin)) {
            'ETH', 'USDT-ERC20' => 'eth',
            'USDT-TRC20' => 'tron',
            default => strtolower($coin),
        };
    }

    /** An address reused on the same chain cannot identify which invoice was paid. */
    private function requiresManualReview(array $invoice, \PDO $pdo): bool
    {
        if (!empty($invoice['manual_review'])) {
            return true;
        }
        $stmt = $pdo->prepare('SELECT id, currency FROM invoices
            WHERE LOWER(deposit_address) = LOWER(?) AND id <> ?');
        $stmt->execute([(string) $invoice['deposit_address'], (int) $invoice['id']]);
        $network = self::networkForCoin((string) $invoice['currency']);
        foreach ($stmt->fetchAll() as $other) {
            if (self::networkForCoin((string) $other['currency']) === $network) {
                return true;
            }
        }
        return false;
    }

    /**
     * Atomically finalize a confirmed invoice:
     * - If `is_prefund`: credits merchant's internal USD prefund balance!
     * - Otherwise: deducts 1% operational gateway fee from merchant's prefund balance & fires webhook!
     */
    public function markInvoiceConfirmed(string $invoiceId, string $receivedCrypto, int $confirmations = 1, ?string $txHash = null, ?string $expectedAddress = null, ?string $expectedCallbackHash = null, ?array $reviewingAdmin = null): bool
    {
        $pdo = Database::connection();
        // A provider invoice is settled by its verified provider status, never by an
        // operator typing a chain tx hash against it. Manual provider settlement is a
        // separate, audited adjustment and is deliberately not wired into this path.
        $railStmt = $pdo->prepare('SELECT rail FROM invoices WHERE invoice_id = ? LIMIT 1');
        $railStmt->execute([$invoiceId]);
        if ((string) ($railStmt->fetchColumn() ?: 'direct') !== 'direct') {
            return false;
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_id = ? FOR UPDATE');
            $stmt->execute([$invoiceId]);
            $inv = $stmt->fetch();
            if (!is_array($inv)
                || ($expectedAddress !== null && !hash_equals((string) ($inv['deposit_address'] ?? ''), $expectedAddress))
                || ($expectedCallbackHash !== null && !hash_equals((string) ($inv['callback_token_hash'] ?? ''), $expectedCallbackHash))) {
                $pdo->rollBack();
                return false;
            }

            if ($inv['status'] === 'confirmed' && !empty($inv['fee_deducted'])) {
                $pdo->commit();
                return true;
            }
            $manual = $this->requiresManualReview($inv, $pdo);
            if (!in_array($inv['status'], $manual ? ['pending', 'detected', 'expired'] : ['pending', 'detected'], true)
                || !is_string($txHash) || !preg_match('/\A(?:0x)?[a-fA-F0-9]{64}\z/D', $txHash)
                || $confirmations < 1
                || !BlockchainNodeService::meetsInvoiceAmount($receivedCrypto, (string) $inv['crypto_amount'])) {
                $pdo->rollBack();
                return false;
            }
            $reviewedBy = null;
            if ($manual) {
                if (!is_array($reviewingAdmin) || ($reviewingAdmin['role'] ?? '') !== 'admin'
                    || !AccountSecurity::isUnlocked($reviewingAdmin)) {
                    $pdo->rollBack();
                    return false;
                }
                $reviewer = $pdo->prepare("SELECT role, status FROM users WHERE id = ? LIMIT 1");
                $reviewer->execute([(int) $reviewingAdmin['id']]);
                $reviewerRow = $reviewer->fetch();
                if (!is_array($reviewerRow) || $reviewerRow['role'] !== 'admin' || $reviewerRow['status'] !== 'active') {
                    $pdo->rollBack();
                    return false;
                }
                $reviewedBy = (int) $reviewingAdmin['id'];
            }
            $normalHash = strtolower(preg_replace('/^0x/i', '', $txHash));
            $network = self::networkForCoin((string) $inv['currency']);
            $prior = $pdo->prepare("SELECT id, currency FROM invoices
                WHERE status = 'confirmed' AND LOWER(tx_hash) IN (?, ?) AND id <> ?");
            $prior->execute([$normalHash, '0x' . $normalHash, (int) $inv['id']]);
            foreach ($prior->fetchAll() as $other) {
                if (self::networkForCoin((string) $other['currency']) === $network) {
                    $pdo->rollBack();
                    return false; // historic invoices may predate the unique-claim table
                }
            }
            $finalTxHash = $network === 'eth' ? '0x' . $normalHash : $normalHash;
            // Unique primary key provides the concurrency guarantee (a SELECT alone
            // cannot prevent two callbacks from racing to spend the same chain TX).
            $claim = $pdo->prepare('INSERT INTO chain_tx_claims (chain_tx_key, invoice_id, tx_hash, currency, reviewed_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?)');
            $claim->execute([hash('sha256', $network . ':' . $normalHash), (int) $inv['id'],
                $finalTxHash, (string) $inv['currency'], $reviewedBy, bp_now()]);

            $userId = (int) $inv['user_id'];
            $mStmt = $pdo->prepare('SELECT exchange_markup_percent FROM users WHERE id = ? LIMIT 1');
            $mStmt->execute([$userId]);
            $merchantMarkup = (float) ($mStmt->fetchColumn() ?: 0.0);
            $usdValue = $this->node->toUsd((float) $inv['fiat_amount'], (string) ($inv['fiat_currency'] ?? 'USD'), $merchantMarkup);

            $updInv = $pdo->prepare(
                "UPDATE invoices
                 SET status = 'confirmed', received_amount = ?, confirmations = ?, tx_hash = ?, fee_deducted = ?, confirmed_at = ?
                 WHERE id = ?"
            );
            $updInv->execute([
                $receivedCrypto,
                max(1, $confirmations),
                $finalTxHash,
                Database::boolVal(true, $pdo),
                bp_now(),
                (int) $inv['id'],
            ]);

            if (!empty($inv['is_prefund'])) {
                // Credit merchant's internal prefund balance
                $balChk = $pdo->prepare("SELECT id FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
                $balChk->execute([$userId]);
                if (!$balChk->fetchColumn()) {
                    $bIns = $pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', '0.00000000', ?)");
                    $bIns->execute([$userId, bp_now()]);
                }
                $cred = $pdo->prepare("UPDATE merchant_balances SET balance = balance + ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'");
                $cred->execute([number_format($usdValue, 8, '.', ''), bp_now(), $userId]);
                $txIns = $pdo->prepare(
                    'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $txIns->execute([
                    $userId,
                    'prefund_deposit',
                    number_format($usdValue, 8, '.', ''),
                    'USD',
                    $finalTxHash,
                    'crypto_' . strtolower((string) $inv['currency']),
                    'Crypto prefund deposit (' . $inv['invoice_id'] . ')',
                    'confirmed',
                    bp_now(),
                ]);
            } else {
                // Deduct gateway operational fee (e.g. 1%) from merchant's prefund balance
                $feePct = max(0.0, Settings::float('gateway_fee_percent', 0.50));
                $feeUsd = round($usdValue * ($feePct / 100.0), 8);

                if ($feeUsd > 0) {
                    $balChk = $pdo->prepare("SELECT id FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
                    $balChk->execute([$userId]);
                    if (!$balChk->fetchColumn()) {
                        $bIns = $pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', '0.00000000', ?)");
                        $bIns->execute([$userId, bp_now()]);
                    }

                    $deb = $pdo->prepare("UPDATE merchant_balances SET balance = balance - ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'");
                    $deb->execute([number_format($feeUsd, 8, '.', ''), bp_now(), $userId]);

                    $txIns = $pdo->prepare(
                        'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $txIns->execute([
                        $userId,
                        'fee_debit',
                        number_format($feeUsd, 8, '.', ''),
                        'USD',
                        $inv['invoice_id'],
                        'gateway_fee',
                        number_format($feePct, 2) . '% fee on ' . $inv['invoice_id'],
                        'confirmed',
                        bp_now(),
                    ]);
                }

                // Sub-account revenue cut to main account
                $subUserStmt = $pdo->prepare('SELECT id, name, parent_user_id, parent_cut_percent, parent_cut_mode FROM users WHERE id = ? LIMIT 1');
                $subUserStmt->execute([$userId]);
                $subUser = $subUserStmt->fetch();
                if ($subUser && !empty($subUser['parent_user_id'])) {
                    $parentUid = (int) $subUser['parent_user_id'];
                    $cutPct = max(0.0, min(50.0, (float) ($subUser['parent_cut_percent'] ?? 0.0)));
                    if ($cutPct > 0.0) {
                        $cutUsd = round($usdValue * ($cutPct / 100.0), 8);
                        if ($cutUsd > 0.0) {
                            $pBal = $pdo->prepare("SELECT id FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
                            $pBal->execute([$parentUid]);
                            if (!$pBal->fetchColumn()) {
                                $pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', '0.00000000', ?)")
                                    ->execute([$parentUid, bp_now()]);
                            }
                            $pdo->prepare("UPDATE merchant_balances SET balance = balance + ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'")
                                ->execute([number_format($cutUsd, 8, '.', ''), bp_now(), $parentUid]);

                            $pdo->prepare(
                                "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                                 VALUES (?, 'subaccount_cut_credit', ?, 'USD', ?, 'subaccount_cut', ?, 'confirmed', ?)"
                            )->execute([
                                $parentUid,
                                number_format($cutUsd, 8, '.', ''),
                                $inv['invoice_id'],
                                number_format($cutPct, 2) . '% cut from ' . $subUser['name'] . ' on invoice ' . $inv['invoice_id'],
                                bp_now(),
                            ]);

                            $pdo->prepare(
                                "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                                 VALUES (?, 'parent_cut_debit', ?, 'USD', ?, 'parent_cut', ?, 'confirmed', ?)"
                            )->execute([
                                $userId,
                                number_format($cutUsd, 8, '.', ''),
                                $inv['invoice_id'],
                                number_format($cutPct, 2) . '% revenue cut to main account on invoice ' . $inv['invoice_id'],
                                bp_now(),
                            ]);

                            $pdo->prepare('UPDATE invoices SET parent_cut_percent = ?, parent_cut_amount = ? WHERE id = ?')
                                ->execute([$cutPct, number_format($cutUsd, 8, '.', ''), (int) $inv['id']]);
                        }
                    }
                }
            }

            $pdo->commit();

            if (empty($inv['is_prefund'])) {
                \App\Services\ReferralService::onInvoiceConfirmed($userId);
            }
        } catch (\Throwable) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return false;
        }

        // Dispatch merchant webhook callback outside DB transaction
        $this->dispatchMerchantWebhook($invoiceId, 'invoice.confirmed');
        return true;
    }

    /**
     * Create a reusable hosted Payment Link / Button (`/link/{slug}`).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createPaymentLink(array $user, array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        $desc = trim((string) ($input['description'] ?? ''));
        $amount = round((float) ($input['fiat_amount'] ?? 0), 2);
        $currency = strtoupper(trim((string) ($input['fiat_currency'] ?? 'USD')));
        $custom = !empty($input['allow_custom_amount']) || $amount <= 0;
        $coins = trim((string) ($input['accepted_coins'] ?? 'BTC,LTC,BCH,ETH,USDT-TRC20'));

        if ($title === '') {
            return ['ok' => false, 'error' => 'Enter a title for your payment link.'];
        }

        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $title));
        $slug = trim($slug, '-') . '-' . substr(bin2hex(random_bytes(3)), 0, 5);

        $pdo = Database::connection();
        $ins = $pdo->prepare(
            'INSERT INTO payment_links (user_id, slug, title, description, fiat_amount, fiat_currency, allow_custom_amount, accepted_coins, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            (int) $user['id'],
            $slug,
            $title,
            $desc ?: null,
            number_format(max(0, $amount), 2, '.', ''),
            in_array($currency, ['USD', 'NGN', 'EUR', 'GBP'], true) ? $currency : 'USD',
            Database::boolVal($custom, $pdo),
            $coins,
            'active',
            bp_now(),
        ]);

        return [
            'ok'      => true,
            'message' => 'Payment link created.',
            'slug'    => $slug,
            'url'     => bp_abs_url('link/' . $slug),
        ];
    }

    public function deletePaymentLink(array $user, int $linkId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('DELETE FROM payment_links WHERE id = ? AND user_id = ?');
        $stmt->execute([$linkId, (int) $user['id']]);
        return ['ok' => true, 'message' => 'Payment link deleted.'];
    }

    /**
     * Handle incoming BlockBee / CryptAPI instant payment notification callback.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function handleBlockBeeCallback(array $params): array
    {
        $invoiceId = trim((string) ($params['invoice_id'] ?? ''));
        if ($invoiceId === '') {
            return ['ok' => false, 'error' => 'Missing invoice_id.'];
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE invoice_id = ? LIMIT 1');
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if (!is_array($inv)) {
            return ['ok' => false, 'error' => 'Invoice not found.'];
        }

        // Provider callbacks have no cryptographic signature. Bind each callback URL to
        // a random per-invoice token, store only its hash, and NEVER trust claimed amounts,
        // confirmation counts or transaction IDs to credit merchant prefund balances.
        $provided = $params['callback_token'] ?? null;
        $storedHash = (string) ($inv['callback_token_hash'] ?? '');
        if (!is_string($provided) || !preg_match('/\A[a-f0-9]{64}\z/D', $provided)
            || !preg_match('/\A[a-f0-9]{64}\z/D', $storedHash)
            || !hash_equals($storedHash, hash('sha256', $provided))) {
            return ['ok' => false, 'error' => 'Unauthorized payment callback.'];
        }
        if ($inv['status'] === 'confirmed') {
            return ['ok' => true, 'status' => 'confirmed'];
        }
        if ($this->requiresManualReview($inv, $pdo)) {
            return ['ok' => false, 'error' => 'This address requires administrator reconciliation.'];
        }
        if (!in_array($inv['status'], ['pending', 'detected'], true)) {
            return ['ok' => false, 'error' => 'Invoice is no longer payable.'];
        }

        $chain = $this->node->checkAddressPayment(
            (string) $inv['currency'], (string) $inv['deposit_address'],
            (float) $inv['crypto_amount'], strtotime((string) $inv['created_at'] . ' UTC') ?: 0,
            trim((string) ($params['txid_in'] ?? '')) ?: (!empty($inv['tx_hash']) ? (string) $inv['tx_hash'] : null)
        );
        if (!$chain['detected']) {
            return ['ok' => false, 'error' => 'No matching on-chain payment detected yet.'];
        }
        if ($chain['confirmed']) {
            $settled = $this->markInvoiceConfirmed($invoiceId, (string) $chain['received_amount'],
                (int) $chain['confirmations'], $chain['tx_hash'],
                (string) $inv['deposit_address'], $storedHash);
            return $settled ? ['ok' => true, 'status' => 'confirmed']
                : ['ok' => false, 'error' => 'Payment status changed during verification.'];
        }
        $upd = $pdo->prepare("UPDATE invoices SET status = 'detected', received_amount = ?, tx_hash = ?
            WHERE id = ? AND status = 'pending' AND deposit_address = ? AND callback_token_hash = ?");
        $upd->execute([$chain['received_amount'], $chain['tx_hash'], (int) $inv['id'],
            (string) $inv['deposit_address'], $storedHash]);
        if ($upd->rowCount() === 1) {
            $this->dispatchMerchantWebhook($invoiceId, 'invoice.detected');
            return ['ok' => true, 'status' => 'detected'];
        }
        $stmt->execute([$invoiceId]);
        $current = $stmt->fetch();
        if (is_array($current) && $current['status'] === 'detected'
            && hash_equals((string) ($current['callback_token_hash'] ?? ''), $storedHash)) {
            return ['ok' => true, 'status' => 'detected'];
        }
        return ['ok' => false, 'error' => 'Payment status changed during verification.'];
    }

    private function dispatchMerchantWebhook(string $invoiceId, string $eventName = 'invoice.confirmed'): void
    {
        if (!function_exists('curl_init')) {
            return;
        }
        try {
            $pdo = Database::connection();
            $stmt = $pdo->prepare(
                'SELECT i.*, u.webhook_secret, u.callback_url AS default_callback_url
                 FROM invoices i
                 JOIN users u ON u.id = i.user_id
                 WHERE i.invoice_id = ? LIMIT 1'
            );
            $stmt->execute([$invoiceId]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                return;
            }
            $targetUrl = trim((string) ($row['callback_url'] ?: $row['default_callback_url'] ?: ''));
            $resolution = WebhookTarget::curlResolution($targetUrl);
            if ($resolution === null) {
                return; // reject legacy HTTP, private IP and unresolvable destinations
            }

            $decodedMeta = null;
            if (!empty($row['metadata'])) {
                $tmpMeta = json_decode((string) $row['metadata'], true);
                if (is_array($tmpMeta)) {
                    $decodedMeta = $tmpMeta;
                }
            }

            $body = json_encode([
                'event'           => $eventName,
                'invoice_id'      => $row['invoice_id'],
                'order_id'        => $row['order_id'],
                'status'          => $row['status'],
                'fiat_amount'     => $row['fiat_amount'],
                'fiat_currency'   => $row['fiat_currency'],
                'crypto_amount'   => $row['crypto_amount'],
                'received_amount' => $row['received_amount'],
                'currency'        => $row['currency'],
                'deposit_address' => $row['deposit_address'],
                'tx_hash'         => $row['tx_hash'],
                'confirmations'   => (int) $row['confirmations'],
                'confirmed_at'    => $row['confirmed_at'],
                'metadata'        => $decodedMeta,
                'timestamp'       => time(),
            ], JSON_UNESCAPED_SLASHES);

            $sig = hash_hmac('sha256', (string) $body, (string) ($row['webhook_secret'] ?? ''));
            $ch = curl_init($targetUrl);
            if ($ch === false) {
                return;
            }
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'X-BlockPayne-Event: ' . $eventName,
                    'X-BlockPayne-Signature: ' . $sig,
                    'User-Agent: BlockPayne-Webhook/' . BP_VERSION,
                ],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_CONNECTTIMEOUT => 4,
            ];
            if ($resolution !== '') {
                $options[CURLOPT_RESOLVE] = [$resolution];
            }
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            curl_setopt_array($ch, $options);
            curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable) {
            // Delivery is best-effort; merchants should poll invoice status if it fails.
        }
    }

    /**
     * @param array<string, mixed> $inv
     * @return array<string, mixed>
     */
    public function formatInvoice(array $inv): array
    {
        $createdTs = strtotime((string) ($inv['created_at'] ?? 'now') . ' UTC');
        if ($createdTs <= 0) {
            $createdTs = time();
        }
        $expTs = !empty($inv['expires_at']) ? strtotime((string) $inv['expires_at'] . ' UTC') : ($createdTs + 1800);
        $remSec = $expTs > 0 ? max(0, $expTs - time()) : 0;
        $status = (string) $inv['status'];
        if ($status === 'pending' && $remSec <= 0) {
            $status = 'expired';
        }
        $txHash = (string) ($inv['tx_hash'] ?? '');
        $addr = (string) $inv['deposit_address'];
        $coin = (string) $inv['currency'];

        $decodedMeta = null;
        if (!empty($inv['metadata'])) {
            $tmpMeta = json_decode((string) $inv['metadata'], true);
            if (is_array($tmpMeta)) {
                $decodedMeta = $tmpMeta;
            }
        }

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
            'deposit_address'   => $addr,
            'payment_uri'       => BitcoinHDWalletService::buildPaymentUri($coin, $addr, (string) $inv['crypto_amount']),
            'tx_hash'           => $txHash,
            'explorer_url'      => BlockchainNodeService::explorerUrl($coin, $txHash ?: null, $addr),
            'is_prefund'        => !empty($inv['is_prefund']),
            'rail'              => (string) ($inv['rail'] ?? 'direct'),
            'provider'          => (string) ($inv['provider'] ?? ''),
            'manual_review'     => $this->requiresManualReview($inv, Database::connection()),
            'status'            => $status,
            'confirmations'     => (int) ($inv['confirmations'] ?? 0),
            'remaining_seconds' => $remSec,
            'expires_at'        => (string) ($inv['expires_at'] ?? ''),
            'confirmed_at'      => (string) ($inv['confirmed_at'] ?? ''),
            'created_at'        => (string) ($inv['created_at'] ?? ''),
            'redirect_url'      => (string) ($inv['redirect_url'] ?? ''),
            'metadata'          => $decodedMeta,
            'checkout_url'      => bp_abs_url('pay/' . $inv['invoice_id']),
            'checkout_path'     => bp_url('pay/' . $inv['invoice_id']),
        ];
    }

    /**
     * Sweep pending invoices:
     * 1. Expire stale pending invoices after 30 minutes.
     * 2. Send incomplete transaction notifications to merchant and admin every 10 minutes (at 10m and 20m) till expiry.
     *
     * @param \PDO|null $pdo
     * @return array{expired: int, reminded: int}
     */
    public static function processIncompleteAndExpiredInvoices(?\PDO $pdo = null): array
    {
        $pdo = $pdo ?? Database::connection();
        $now = time();
        $nowSql = bp_now();

        try {
            $stmt = $pdo->query("SELECT i.*, u.email as merchant_email, u.name as merchant_name
                                 FROM invoices i
                                 JOIN users u ON u.id = i.user_id
                                 WHERE i.status = 'pending'");
            $pendingInvoices = $stmt->fetchAll();
        } catch (\Throwable) {
            return ['expired' => 0, 'reminded' => 0];
        }

        $expiredCount = 0;
        $remindedCount = 0;

        foreach ($pendingInvoices as $inv) {
            $createdTs = strtotime((string) ($inv['created_at'] ?? 'now') . ' UTC');
            if ($createdTs <= 0) {
                $createdTs = $now;
            }
            $expTs = !empty($inv['expires_at']) ? strtotime((string) $inv['expires_at'] . ' UTC') : ($createdTs + 1800);
            $elapsedSec = $now - $createdTs;
            $remSec = $expTs - $now;
            $notifyCount = (int) ($inv['notify_count'] ?? 0);

            // 1. Expire after 30 minutes (or past expires_at)
            if ($remSec <= 0 || $elapsedSec >= 1800) {
                try {
                    $upd = $pdo->prepare("UPDATE invoices SET status = 'expired', notify_count = 3, last_notified_at = ? WHERE id = ? AND status = 'pending'");
                    $upd->execute([$nowSql, (int) $inv['id']]);
                    if ($upd->rowCount() > 0) {
                        $expiredCount++;
                        self::sendInvoiceExpirationNotice($inv, $pdo);
                    }
                } catch (\Throwable) {}
                continue;
            }

            // 2. Incomplete transaction reminder at 20 minutes (10 minutes remaining)
            if ($elapsedSec >= 1200 && $notifyCount < 2) {
                self::sendIncompleteTransactionReminder($inv, 20, max(1, (int) round($remSec / 60)), $pdo);
                try {
                    $upd = $pdo->prepare("UPDATE invoices SET notify_count = 2, last_notified_at = ? WHERE id = ?");
                    $upd->execute([$nowSql, (int) $inv['id']]);
                    $remindedCount++;
                } catch (\Throwable) {}
                continue;
            }

            // 3. Incomplete transaction reminder at 10 minutes (20 minutes remaining)
            if ($elapsedSec >= 600 && $notifyCount < 1) {
                self::sendIncompleteTransactionReminder($inv, 10, max(1, (int) round($remSec / 60)), $pdo);
                try {
                    $upd = $pdo->prepare("UPDATE invoices SET notify_count = 1, last_notified_at = ? WHERE id = ?");
                    $upd->execute([$nowSql, (int) $inv['id']]);
                    $remindedCount++;
                } catch (\Throwable) {}
                continue;
            }
        }

        return [
            'expired'  => $expiredCount,
            'reminded' => $remindedCount,
        ];
    }

    /**
     * Dispatch incomplete transaction reminder to merchant, admin, and buyer (if email present).
     *
     * @param array<string, mixed> $inv
     * @param int $minutesElapsed
     * @param int $minutesRemaining
     * @param \PDO $pdo
     */
    public static function sendIncompleteTransactionReminder(array $inv, int $minutesElapsed, int $minutesRemaining, \PDO $pdo): void
    {
        $invId = (string) $inv['invoice_id'];
        $fiatAmount = number_format((float) ($inv['fiat_amount'] ?? 0), 2);
        $fiatCur = (string) ($inv['fiat_currency'] ?? 'USD');
        $cryptoAmt = (string) ($inv['crypto_amount'] ?? '');
        $coin = (string) ($inv['currency'] ?? '');
        $orderId = (string) ($inv['order_id'] ?? '');
        $depositAddress = (string) ($inv['deposit_address'] ?? '');
        $checkoutUrl = bp_abs_url('pay/' . $invId);

        $subject = sprintf(
            'Incomplete Transaction Alert: %s (%s %s — %d mins remaining)',
            $invId,
            $fiatAmount,
            $fiatCur,
            $minutesRemaining
        );

        $orderInfo = $orderId !== '' ? "• Order Reference: {$orderId}\n" : '';
        $body = "An incomplete transaction was triggered on your website/account and is awaiting blockchain payment:\n\n"
            . "• Invoice ID: {$invId}\n"
            . $orderInfo
            . "• Amount Due: \${$fiatAmount} {$fiatCur} ({$cryptoAmt} {$coin})\n"
            . "• Deposit Address: {$depositAddress}\n"
            . "• Time Elapsed: {$minutesElapsed} minutes\n"
            . "• Time Remaining: ~{$minutesRemaining} minutes before expiration\n\n"
            . "Merchants and buyers must complete their transaction within the 30-minute window before the rate lock and deposit address automatically expire.\n\n"
            . "View / Complete Payment: {$checkoutUrl}";

        // Notify Merchant
        $merchantEmail = (string) ($inv['merchant_email'] ?? '');
        if ($merchantEmail !== '' && filter_var($merchantEmail, FILTER_VALIDATE_EMAIL)) {
            NotificationService::queue((int) $inv['user_id'], $merchantEmail, $subject, $body, 'incomplete_transaction');
        }

        // Notify Buyer (if provided)
        $buyerEmail = (string) ($inv['buyer_email'] ?? '');
        if ($buyerEmail !== '' && filter_var($buyerEmail, FILTER_VALIDATE_EMAIL) && strcasecmp($buyerEmail, $merchantEmail) !== 0) {
            NotificationService::queue(null, $buyerEmail, $subject, $body, 'incomplete_transaction');
        }

        // Notify Admin
        NotificationService::notifyAdmins($subject, $body, 'incomplete_transaction');
    }

    /**
     * Dispatch invoice expiration notice to merchant, admin, and buyer (if email present).
     *
     * @param array<string, mixed> $inv
     * @param \PDO $pdo
     */
    public static function sendInvoiceExpirationNotice(array $inv, \PDO $pdo): void
    {
        $invId = (string) $inv['invoice_id'];
        $fiatAmount = number_format((float) ($inv['fiat_amount'] ?? 0), 2);
        $fiatCur = (string) ($inv['fiat_currency'] ?? 'USD');
        $cryptoAmt = (string) ($inv['crypto_amount'] ?? '');
        $coin = (string) ($inv['currency'] ?? '');
        $orderId = (string) ($inv['order_id'] ?? '');

        $subject = sprintf('Transaction Expired: %s (%s %s)', $invId, $fiatAmount, $fiatCur);

        $orderInfo = $orderId !== '' ? "• Order Reference: {$orderId}\n" : '';
        $body = "Notice: The 30-minute transaction completion window has elapsed without confirmed blockchain payment.\n\n"
            . "• Invoice ID: {$invId}\n"
            . $orderInfo
            . "• Amount: \${$fiatAmount} {$fiatCur} ({$cryptoAmt} {$coin})\n"
            . "• Status: Expired (30-minute window elapsed)\n\n"
            . "This transaction is now expired and its locked exchange rate has been released. If the customer transfers cryptocurrency after expiration, manual reconciliation with the transaction hash will be required.";

        // Notify Merchant
        $merchantEmail = (string) ($inv['merchant_email'] ?? '');
        if ($merchantEmail !== '' && filter_var($merchantEmail, FILTER_VALIDATE_EMAIL)) {
            NotificationService::queue((int) $inv['user_id'], $merchantEmail, $subject, $body, 'incomplete_transaction');
        }

        // Notify Buyer (if provided)
        $buyerEmail = (string) ($inv['buyer_email'] ?? '');
        if ($buyerEmail !== '' && filter_var($buyerEmail, FILTER_VALIDATE_EMAIL) && strcasecmp($buyerEmail, $merchantEmail) !== 0) {
            NotificationService::queue(null, $buyerEmail, $subject, $body, 'incomplete_transaction');
        }

        // Notify Admin
        NotificationService::notifyAdmins($subject, $body, 'incomplete_transaction');
    }
}
