<?php
declare(strict_types=1);

namespace App\Services\Providers;

use App\Services\AccountSecurity;
use App\Support\Database;
use App\Support\PrivateCrypto;
use App\Support\Settings;

/**
 * One account-isolated provider connection per merchant.
 *
 * Credentials are sealed with AES-256-GCM under the server's private key file
 * and every read is scoped to a single merchant. Nothing here ever returns a
 * secret to a caller that is rendering a page or an API response.
 */
final class ProviderAccounts
{
    public const PROVIDER = 'nowpayments';
    public const OWNERSHIPS = ['merchant_owned', 'operator_owned'];

    /** Lifecycle the blueprint requires: a connection is never active by accident. */
    public const STATUSES = ['unconfigured', 'testable', 'verified_for_pilot', 'active', 'paused', 'revoked'];

    /**
     * @return array<string,mixed>|null
     */
    public static function forMerchant(int $userId, string $provider = self::PROVIDER): ?array
    {
        try {
            $pdo = Database::connection();
            $stmt = $pdo->prepare('SELECT * FROM provider_accounts WHERE user_id = ? AND provider = ? LIMIT 1');
            $stmt->execute([$userId, $provider]);
            $row = $stmt->fetch();
            return is_array($row) ? $row : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Public, secret-free view of a connection for dashboards and API payloads.
     *
     * @param array<string,mixed>|null $account
     * @return array<string,mixed>
     */
    public static function publicView(?array $account): array
    {
        if ($account === null) {
            return [
                'configured'      => false,
                'provider'        => self::PROVIDER,
                'ownership'       => 'merchant_owned',
                'status'          => 'unconfigured',
                'has_credential'  => false,
                'has_ipn_secret'  => false,
                'payout_address'  => '',
                'allowed_assets'  => [],
                'health'          => 'unknown',
                'last_error'      => '',
                'last_checked_at' => '',
            ];
        }
        return [
            'configured'      => true,
            'provider'        => (string) $account['provider'],
            'ownership'       => (string) $account['ownership'],
            'status'          => (string) $account['status'],
            'has_credential'  => !empty($account['credential_sealed']),
            'has_ipn_secret'  => !empty($account['ipn_sealed']),
            'payout_address'  => (string) ($account['payout_address'] ?? ''),
            'allowed_assets'  => array_values(array_filter(array_map('trim', explode(',', (string) $account['allowed_assets'])))),
            'health'          => (string) $account['health'],
            'last_error'      => (string) ($account['last_error'] ?? ''),
            'last_checked_at' => (string) ($account['last_checked_at'] ?? ''),
        ];
    }

    /**
     * Store or rotate a merchant's provider credential + IPN secret.
     *
     * The sealed values are bound to `provider:<account id>:api|ipn`, so a copy
     * of one merchant's blob cannot be replayed into another merchant's row.
     *
     * @param array<string,mixed> $merchant
     * @return array{ok:bool,error?:string}
     */
    public static function connect(array $merchant, string $apiKey, string $ipnSecret, string $payoutAddress, array $assets): array
    {
        $userId = (int) ($merchant['id'] ?? 0);
        if ($userId < 1) {
            return ['ok' => false, 'error' => 'A signed-in merchant account is required.'];
        }
        if (!AccountSecurity::gatewayReady($merchant)) {
            return ['ok' => false, 'error' => 'Finish security enrollment and any required identity approval before connecting a provider.'];
        }
        $apiKey = trim($apiKey);
        $ipnSecret = trim($ipnSecret);
        $payoutAddress = trim($payoutAddress);
        if ($apiKey === '' || strlen($apiKey) < 16) {
            return ['ok' => false, 'error' => 'Paste the account API key from your NOWPayments dashboard (at least 16 characters).'];
        }
        if (preg_match('/[\x00-\x20\x7f]/', $apiKey)) {
            return ['ok' => false, 'error' => 'The API key contains spaces or control characters.'];
        }
        if ($ipnSecret === '' || strlen($ipnSecret) < 16) {
            return ['ok' => false, 'error' => 'Paste the IPN secret from your NOWPayments account settings.'];
        }
        if ($payoutAddress !== '' && !preg_match('#\A[A-Za-z0-9:_\-]{20,120}\z#', $payoutAddress)) {
            return ['ok' => false, 'error' => 'The outcome wallet address does not look like a crypto address.'];
        }

        $allowed = [];
        foreach ($assets as $asset) {
            $pay = NowPaymentsClient::payCurrencyFor((string) $asset);
            if ($pay !== null) {
                $allowed[$pay] = strtoupper($pay);
            }
        }
        if ($allowed === []) {
            return ['ok' => false, 'error' => 'Select at least one approved asset (BTC or USDT-TRC20).'];
        }

        $pdo = Database::connection();
        $existing = self::forMerchant($userId);
        if ($existing !== null) {
            $accountId = (int) $existing['id'];
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO provider_accounts (user_id, provider, ownership, status, allowed_assets, health, created_at, updated_at)
                 VALUES (?, ?, 'merchant_owned', 'unconfigured', ?, 'unknown', ?, ?)"
            );
            $ins->execute([$userId, self::PROVIDER, implode(',', array_values($allowed)), bp_now(), bp_now()]);
            $accountId = (int) $pdo->lastInsertId();
        }

        $sealedKey = PrivateCrypto::encrypt($apiKey, 'provider:' . $accountId . ':api');
        $sealedIpn = PrivateCrypto::encrypt($ipnSecret, 'provider:' . $accountId . ':ipn');

        $upd = $pdo->prepare(
            "UPDATE provider_accounts
                SET credential_sealed = ?, ipn_sealed = ?, payout_address = ?, allowed_assets = ?,
                    ownership = 'merchant_owned', status = 'testable', health = 'unknown', last_error = NULL,
                    updated_at = ?
              WHERE id = ? AND user_id = ?"
        );
        $upd->execute([$sealedKey, $sealedIpn, $payoutAddress !== '' ? $payoutAddress : null,
            implode(',', array_values($allowed)), bp_now(), $accountId, $userId]);

        return ['ok' => true];
    }

    public static function disconnect(int $userId): bool
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            "UPDATE provider_accounts
                SET credential_sealed = NULL, ipn_sealed = NULL, status = 'revoked', health = 'unknown', updated_at = ?
              WHERE user_id = ? AND provider = ?"
        );
        $stmt->execute([bp_now(), $userId, self::PROVIDER]);
        return $stmt->rowCount() > 0;
    }

    /** Server-side only: never call this while building a view or API response. */
    public static function apiKeyFor(array $account): string
    {
        $sealed = (string) ($account['credential_sealed'] ?? '');
        if ($sealed === '') {
            return '';
        }
        try {
            return PrivateCrypto::decrypt($sealed, 'provider:' . (int) $account['id'] . ':api');
        } catch (\Throwable) {
            return '';
        }
    }

    /** Server-side only: used exclusively to verify inbound IPN signatures. */
    public static function ipnSecretFor(array $account): string
    {
        $sealed = (string) ($account['ipn_sealed'] ?? '');
        if ($sealed === '') {
            return '';
        }
        try {
            return PrivateCrypto::decrypt($sealed, 'provider:' . (int) $account['id'] . ':ipn');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Is this account permitted to create a *new* provider invoice right now?
     * Global switches can never overrule an account hold.
     *
     * @return array{ok:bool,reason:string}
     */
    public static function canCreate(array $account): array
    {
        // Account-specific state first: it is the durable, actionable reason, and a
        // global switch can never mask an account hold.
        if ((string) $account['status'] !== 'active') {
            return ['ok' => false, 'reason' => 'This provider connection is not active yet.'];
        }
        if ((string) $account['health'] === 'held') {
            return ['ok' => false, 'reason' => 'New provider invoices are paused for this account. Existing payments are unaffected.'];
        }
        if ((string) ($account['credential_sealed'] ?? '') === '') {
            return ['ok' => false, 'reason' => 'This provider connection has no stored credential.'];
        }
        if (!Settings::bool('nowpayments_new_invoices')) {
            return ['ok' => false, 'reason' => 'NOWPayments checkout is temporarily unavailable.'];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * One eligible merchant per pilot run: an allowlist entry must exist.
     */
    public static function isPilotEligible(int $userId): bool
    {
        $allow = trim(Settings::get('provider_pilot_allowlist', ''));
        if ($allow === '') {
            return false;
        }
        foreach (preg_split('/[\s,]+/', $allow) ?: [] as $entry) {
            if ($entry !== '' && (int) $entry === $userId) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    public static function allForAdmin(): array
    {
        try {
            $pdo = Database::connection();
            $stmt = $pdo->query(
                'SELECT pa.*, u.name, u.email FROM provider_accounts pa
                 JOIN users u ON u.id = pa.user_id ORDER BY pa.id DESC LIMIT 200'
            );
            $rows = $stmt ? $stmt->fetchAll() : [];
            $out = [];
            foreach ($rows as $row) {
                $out[] = self::publicView($row) + [
                    'account_id' => (int) $row['id'],
                    'user_id'    => (int) $row['user_id'],
                    'name'       => (string) $row['name'],
                    'email'      => (string) $row['email'],
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }
}
