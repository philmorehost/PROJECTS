<?php
declare(strict_types=1);

namespace App\Livewire;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GatewayController;
use App\Http\Controllers\PrefundController;
use App\Http\Controllers\SecurityController;
use App\Services\AccountSecurity;
use App\Services\BitcoinHDWalletService;
use App\Services\KycService;
use App\Services\BlockchainNodeService;
use App\Services\Providers\MerchantOutbox;
use App\Services\Providers\NowPaymentsClient;
use App\Services\Providers\ProviderAccounts;
use App\Services\Providers\ProviderPayments;
use App\Support\Database;
use App\Support\Security;
use App\Support\Settings;

/**
 * Reactive SPA Dashboard Navigation & State Container.
 * Eliminates full-page reloads across Merchant & Admin views.
 */
final class DashboardManager
{
    /**
     * Build complete reactive state snapshot for the signed-in user.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function buildState(array $user, bool $includeCountries = false): array
    {
        $pdo = Database::connection();
        GatewayController::processIncompleteAndExpiredInvoices($pdo);
        $userId = (int) $user['id'];
        $isAdmin = (($user['role'] ?? '') === 'admin');

        // Refresh user record
        $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $freshUser = $uStmt->fetch() ?: $user;

        // Prefund balance
        $bStmt = $pdo->prepare("SELECT balance FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
        $bStmt->execute([$userId]);
        $balance = (float) ($bStmt->fetchColumn() ?: 0.0);

        // Merchant wallets
        $wStmt = $pdo->prepare('SELECT * FROM merchant_wallets WHERE user_id = ? ORDER BY id DESC');
        $wStmt->execute([$userId]);
        $hdWallet = new BitcoinHDWalletService();
        $wallets = [];
        $sampleCacheFile = BP_STORAGE . '/cache/wallet_samples.json';
        $sampleCache = is_file($sampleCacheFile) ? json_decode((string) @file_get_contents($sampleCacheFile), true) : [];
        if (!is_array($sampleCache)) {
            $sampleCache = [];
        }
        $cacheDirty = false;

        foreach ($wStmt->fetchAll() as $w) {
            $keyStr = (string) $w['xpub_key'];
            $coin = (string) $w['coin_symbol'];
            $masked = strlen($keyStr) > 22
                ? substr($keyStr, 0, 12) . '…' . substr($keyStr, -8)
                : $keyStr;

            $cacheKey = md5($keyStr . ':' . $coin);
            if (isset($sampleCache[$cacheKey]) && is_array($sampleCache[$cacheKey])) {
                $sampleAddresses = $sampleCache[$cacheKey];
            } else {
                $sampleAddresses = [];
                if (BitcoinHDWalletService::isExtendedPubKey($keyStr)) {
                    try {
                        for ($idx = 0; $idx < 3; $idx++) {
                            $sampleAddresses[] = [
                                'index'   => $idx,
                                'path'    => "m/0/{$idx}",
                                'address' => $hdWallet->deriveAddress($keyStr, $idx, $coin),
                            ];
                        }
                        $sampleCache[$cacheKey] = $sampleAddresses;
                        $cacheDirty = true;
                    } catch (\Throwable) {}
                }
            }

            $wallets[] = [
                'id'               => (int) $w['id'],
                'coin_symbol'      => $coin,
                'wallet_label'     => (string) $w['wallet_label'],
                'derivation_mode'  => (string) $w['derivation_mode'],
                'xpub_masked'      => $masked,
                'derived_index'    => (int) $w['derived_index'],
                'sample_addresses' => $sampleAddresses,
                'status'           => (string) $w['status'],
                'created_at'       => (string) $w['created_at'],
            ];
        }

        if ($cacheDirty) {
            if (!is_dir(BP_STORAGE . '/cache')) {
                @mkdir(BP_STORAGE . '/cache', 0755, true);
            }
            @file_put_contents($sampleCacheFile, json_encode($sampleCache), LOCK_EX);
        }

        // Merchant invoices (latest 60)
        $gw = new GatewayController();
        $invStmt = $pdo->prepare('SELECT * FROM invoices WHERE user_id = ? ORDER BY id DESC LIMIT 60');
        $invStmt->execute([$userId]);
        $invoices = [];
        foreach ($invStmt->fetchAll() as $inv) {
            $invoices[] = $gw->formatInvoice($inv);
        }

        // Merchant payment links
        $lnkStmt = $pdo->prepare('SELECT * FROM payment_links WHERE user_id = ? ORDER BY id DESC LIMIT 40');
        $lnkStmt->execute([$userId]);
        $links = [];
        foreach ($lnkStmt->fetchAll() as $l) {
            $links[] = [
                'id'                  => (int) $l['id'],
                'slug'                => (string) $l['slug'],
                'title'               => (string) $l['title'],
                'description'         => (string) ($l['description'] ?? ''),
                'fiat_amount'         => (string) $l['fiat_amount'],
                'fiat_currency'       => (string) $l['fiat_currency'],
                'allow_custom_amount' => !empty($l['allow_custom_amount']),
                'accepted_coins'      => (string) $l['accepted_coins'],
                'status'              => (string) $l['status'],
                'url'                 => bp_abs_url('link/' . $l['slug']),
                'path'                => bp_url('link/' . $l['slug']),
            ];
        }

        // Prefund & Fee ledger transactions
        $txStmt = $pdo->prepare('SELECT * FROM transactions WHERE user_id = ? ORDER BY id DESC LIMIT 500');
        $txStmt->execute([$userId]);
        $transactions = [];
        foreach ($txStmt->fetchAll() as $t) {
            $transactions[] = [
                'id'          => (int) $t['id'],
                'type'        => (string) $t['type'],
                'amount'      => number_format((float) $t['amount'], 4, '.', ''),
                'currency'    => (string) $t['currency'],
                'tx_hash'     => (string) ($t['tx_hash'] ?? ''),
                'gateway'     => (string) ($t['gateway'] ?? ''),
                'description' => (string) ($t['description'] ?? ''),
                'status'      => (string) $t['status'],
                'created_at'  => (string) $t['created_at'],
            ];
        }

        // Summary KPIs
        $volStmt = $pdo->prepare("SELECT COALESCE(SUM(fiat_amount), 0) FROM invoices WHERE user_id = ? AND status = 'confirmed' AND is_prefund = ?");
        $volStmt->execute([$userId, Database::boolVal(false, $pdo)]);
        $confirmedVolume = (float) $volStmt->fetchColumn();

        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE user_id = ? AND status = 'confirmed' AND is_prefund = ?");
        $cntStmt->execute([$userId, Database::boolVal(false, $pdo)]);
        $confirmedCount = (int) $cntStmt->fetchColumn();

        $pendStmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE user_id = ? AND status IN ('pending', 'detected')");
        $pendStmt->execute([$userId]);
        $pendingCount = (int) $pendStmt->fetchColumn();

        $node = new BlockchainNodeService();
        $ngnDetails = $node->getUsdNgnRateDetails(true);
        $state = [
            'user'                => AuthController::sanitizeUser($freshUser),
            'prefund_balance'     => number_format($balance, 2, '.', ''),
            'min_prefund_deposit' => (float) Settings::get('min_prefund_deposit_usd', '1.00'),
            'max_prefund_deposit' => (float) Settings::get('max_prefund_deposit_usd', '10000.00'),
            'payhub_fee_bearer'   => Settings::get('payhub_fee_bearer', 'merchant'),
            'fee_percent'         => Settings::get('gateway_fee_percent', '0.50'),
            'custody_fee_percent' => Settings::get('custody_fee_percent', '0.60'),
            'custody_fee_mode'    => Settings::get('custody_fee_mode', 'prefund'),
            'usd_ngn_rate'        => (string) $ngnDetails['effective_rate'],
            'usd_ngn_base'    => (string) $ngnDetails['base_rate'],
            'usd_ngn_is_auto' => !$ngnDetails['is_manual'],
            'usd_ngn_markup'       => (string) $ngnDetails['markup_percent'],
            'supported_coins'      => array_values(BitcoinHDWalletService::supportedCoins()),
            'prefund_crypto_coins' => PrefundController::getConfiguredCryptoCoins($pdo),
            'rates'                => $node->getUsdRates(true),
            'kpis'            => [
                'confirmed_volume_usd' => number_format($confirmedVolume, 2, '.', ''),
                'confirmed_count'      => $confirmedCount,
                'pending_count'        => $pendingCount,
                'wallets_count'        => count($wallets),
            ],
            'wallets'         => $wallets,
            'invoices'        => $invoices,
            'payment_links'   => $links,
            'transactions'    => $transactions,
            'provider'        => [
                'account'        => ProviderAccounts::publicView(ProviderAccounts::forMerchant($userId)),
                'pilot_eligible' => ProviderAccounts::isPilotEligible($userId),
                'rails'          => [
                    'direct'      => (bool) Settings::bool('direct_new_invoices'),
                    'nowpayments' => (static function () use ($userId): bool {
                        $account = ProviderAccounts::forMerchant($userId);
                        return is_array($account)
                            && ProviderAccounts::isPilotEligible($userId)
                            && ProviderAccounts::canCreate($account)['ok'];
                    })(),
                ],
                'assets'         => array_values(NowPaymentsClient::assetMap()),
                'outbox_health'  => MerchantOutbox::health(),
                'outbox_recent'  => MerchantOutbox::recentForMerchant($userId, 8),
            ],
            'security'        => [
                'method' => AccountSecurity::method($freshUser),
                'unlocked_until' => AccountSecurity::isUnlocked($freshUser) ? (int) ($_SESSION['bp_stepup_until'] ?? 0) : 0,
                'kyc_status' => $isAdmin ? 'not_applicable' : KycService::status($userId),
            ],
            'referral'        => \App\Services\ReferralService::summary($userId),
            'referrals'       => \App\Services\ReferralService::summary($userId),
            'companies'       => $isAdmin ? ['ok' => true, 'companies' => []] : (new \App\Http\Controllers\CompanyController())->listCompanies($freshUser),
            'pending_deletion'=> (($freshUser['status'] ?? '') === 'pending_deletion'),
            'deletion_requested_at' => (string) ($freshUser['deletion_requested_at'] ?? ''),
            'oracle_status'   => $node->getOracleStatus(false),
            'company'         => [
                'name'             => Settings::get('company_name', 'BlockPayne Technologies Limited'),
                'rc_number'        => Settings::get('company_rc_number', 'RC 1894203'),
                'primary_domain'   => Settings::get('primary_domain', 'payhub.com.ng'),
                'address'          => Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria'),
                'hotline'          => Settings::get('company_hotline', '+234 1 800 2562'),
                'support_email'    => Settings::get('company_support_email', 'support@blockpayne.com'),
                'compliance_email' => Settings::get('company_compliance_email', 'compliance@blockpayne.com'),
                'vasp_statement'   => Settings::get('company_vasp_statement', 'BlockPayne operates as a non-custodial decentralized payment software provider under Nigerian SEC and CBN Virtual Asset Service Provider (VASP) guidance. Direct-to-Wallet settlement is peer-to-peer and watch-only.'),
                'custom_domain'    => Settings::get('custom_domain', ''),
            ],
            'prefund_guarantee' => [
                'guarantee_percent' => 100,
                'min_commitment'    => '$0.00 (Free $2.00 Welcome Credit Included)',
                'turnaround'        => '1-2 Business Days',
                'cancellation_fee'  => '$0.00 (Zero Penalty)',
            ],
        ];

        if ($isAdmin) {
            $state['admin'] = $this->buildAdminState($pdo, $freshUser, $includeCountries);
        }

        if (!empty($_SESSION['bp_impersonator_admin_id'])) {
            $state['is_impersonating'] = true;
            $state['impersonator_admin_id'] = (int) $_SESSION['bp_impersonator_admin_id'];
        }

        return $state;
    }

    /**
     * Dispatch an SPA action and return updated reactive state without full-page reload.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function dispatch(array $user, string $action, array $payload): array
    {
        // Impersonated Super Admin can exit back to admin account at any time
        if ($action === 'account.exit_impersonate' || $action === 'admin.exit_impersonate') {
            return self::exitImpersonation();
        }

        if (AccountSecurity::needsOnboarding($user)) {
            return ['ok' => false, 'error' => 'Complete security setup and any required identity review first.', 'redirect' => bp_url('onboarding')];
        }

        // Accounts pending deletion can ONLY revoke deletion request or refresh
        if (($user['status'] ?? '') === 'pending_deletion' && !in_array($action, ['account.revoke_delete', 'refresh'], true)) {
            return ['ok' => false, 'error' => 'Your account is pending deletion and actions are locked. Revoke your deletion request to resume access.'];
        }

        // Read-only refresh/preview can run without repeatedly prompting. Every dashboard
        // mutation requires a recent PIN + email OTP or authenticator step-up, checked server-side.
        if (!in_array($action, ['refresh', 'wallet.preview', 'wallet.verify_derivation'], true) && !AccountSecurity::isUnlocked($user)) {
            return [
                'ok' => false,
                'error' => 'Verify your security PIN and ' . (AccountSecurity::method($user) === 'email' ? 'email code' : 'authenticator code') . ' to continue.',
                'security_required' => true,
                'method' => AccountSecurity::method($user),
            ];
        }
        $gw = new GatewayController();
        $pf = new PrefundController();
        $auth = new AuthController();
        $sec = new SecurityController();

        $result = match ($action) {
            'refresh'               => ['ok' => true],
            'wallet.add'            => $gw->addWallet($user, $payload),
            'wallet.preview'        => $gw->previewDerivation((string) ($payload['xpub_key'] ?? ''), (string) ($payload['coin_symbol'] ?? 'BTC')),
            'wallet.toggle'         => $gw->toggleWallet($user, (int) ($payload['wallet_id'] ?? 0)),
            'wallet.delete'         => $gw->deleteWallet($user, (int) ($payload['wallet_id'] ?? 0)),
            'invoice.create'        => $gw->createInvoice((int) $user['id'], $payload, true),
            'invoice.create_provider' => ProviderPayments::createInvoice($user, $payload),
            'provider.connect'      => ProviderAccounts::connect(
                $user,
                (string) ($payload['provider_api_key'] ?? ''),
                (string) ($payload['provider_ipn_secret'] ?? ''),
                (string) ($payload['provider_payout_address'] ?? ''),
                is_array($payload['provider_assets'] ?? null) ? $payload['provider_assets'] : [],
                !empty($payload['provider_activate_now'])
            ),
            'provider.activate'     => ProviderAccounts::activateForMerchant($user),
            'provider.disconnect'   => self::disconnectProvider((int) $user['id']),
            'link.create'           => $gw->createPaymentLink($user, $payload),
            'link.delete'           => $gw->deletePaymentLink($user, (int) ($payload['link_id'] ?? 0)),
            'prefund.payhub_quote'  => (new \App\Services\PayhubService())->quoteNgnDetails((float) ($payload['usd_amount'] ?? 1.0)),
            'prefund.payhub_init'   => $pf->initializePayhub($user, $payload),
            'prefund.payhub_verify' => $pf->confirmPayhubReference((string) ($payload['reference'] ?? ''), (int) $user['id']),
            'prefund.crypto_create' => $pf->createCryptoTopUp($user, $payload),
            'prefund.request_refund',
            'merchant.request_prefund_refund' => $pf->requestRefund($user, $payload),
            'wallet.verify_derivation'        => $this->verifyWalletDerivation($user, $payload),
            'profile.update'        => $auth->updateProfile($user, $payload),
            'profile.credentials'   => $this->revealCredentials($user),

            // Account deletion & Referral system
            'account.request_delete'        => self::requestAccountDeletion($user, $payload),
            'account.revoke_delete'         => self::revokeAccountDeletion($user),
            'referral.convert_credit'       => \App\Services\ReferralService::convertRewardToCredit((int) $user['id']),

            // Multi-Company Sub-Accounts
            'company.create'                => (new \App\Http\Controllers\CompanyController())->createCompany($user, $payload),
            'company.update'                => (new \App\Http\Controllers\CompanyController())->updateCompany($user, $payload),
            'company.switch'                => (new \App\Http\Controllers\CompanyController())->switchCompany($user, (int) ($payload['company_id'] ?? 0)),
            'company.verify_with_primary'   => (new \App\Http\Controllers\CompanyController())->verifyWithPrimaryKyc($user, (int) ($payload['company_id'] ?? 0)),
            'company.terminate'             => (new \App\Http\Controllers\CompanyController())->terminateCompany($user, $payload),

            // Admin actions
            'admin.credit_merchant' => $pf->adminAdjustBalance($user, $payload),
            'admin.manual_topup_confirm' => $pf->confirmManualCryptoTopUp($user, $payload),
            'admin.manual_invoice_confirm' => $pf->confirmManualInvoice($user, $payload),
            'admin.merchant_status' => $sec->setMerchantStatus($user, $payload),
            'admin.login_as_merchant',
            'admin.impersonate_merchant'    => $sec->loginAsMerchant($user, (int) ($payload['user_id'] ?? $payload['merchant_id'] ?? 0)),
            'admin.update_merchant_details' => $sec->updateMerchantDetails($user, $payload),
            'admin.reset_merchant_password' => $sec->resetMerchantPassword($user, $payload),
            'admin.country_rule'    => $sec->updateCountryRule($user, $payload),
            'admin.bf_settings'     => $sec->saveBruteForceConfig($user, $payload),
            'admin.ip_rule'         => $sec->manageIpRule($user, $payload),
            'admin.platform_save'   => $sec->savePlatformSettings($user, $payload),
            'admin.upload_logo'     => $this->uploadSiteLogo($user, $payload),
            'admin.profile_save'    => $this->saveAdminProfile($user, $payload),
            'admin.kyc_review'      => KycService::review($user, (int) ($payload['user_id'] ?? 0), (string) ($payload['decision'] ?? ''), (string) ($payload['reason'] ?? '')),
            'admin.kyc_scan_merchant_files',
            'admin.kyc_scan'        => KycService::scanMerchantFiles($user, (int) ($payload['user_id'] ?? 0)),
            'admin.terminate_merchant',
            'admin.permanently_delete_merchant' => self::terminateMerchantPermanently($user, (int) ($payload['merchant_id'] ?? $payload['user_id'] ?? 0), $payload),
            'admin.approve_delete',
            'admin.approve_delete_merchant' => self::terminateMerchantPermanently($user, (int) ($payload['merchant_id'] ?? $payload['user_id'] ?? 0), $payload),
            'admin.reject_delete',
            'admin.reject_delete_merchant'  => self::rejectDeleteMerchant($user, (int) ($payload['merchant_id'] ?? $payload['user_id'] ?? 0)),
            'admin.security_policy_toggle'  => \App\Services\SecurityPolicyService::requestToggle($user, $payload),
            'admin.security_policy_otp'     => \App\Services\SecurityPolicyService::sendToggleOtp($user),
            'admin.security_policy_confirm' => \App\Services\SecurityPolicyService::confirmToggle((string) ($payload['token'] ?? ''), $user),
            'admin.security_policies_get'   => ['ok' => true, 'policies' => \App\Services\SecurityPolicyService::getPoliciesSummary((int) ($payload['merchant_id'] ?? 0))],
            'admin.antimalware_scan'        => \App\Services\AntimalwareService::runFullScan('manual'),
            'admin.save_antimalware_frequency' => $this->saveAntimalwareFrequency($user, $payload),
            default                 => ['ok' => false, 'error' => 'Unknown SPA action: ' . $action],
        };

        // Preview or redirect actions return immediately without rebuilding state
        if ($action === 'wallet.preview' || !empty($result['redirect'])) {
            return $result;
        }

        $includeCountries = str_starts_with($action, 'admin.country') || !empty($payload['include_countries']);
        $result['state'] = $this->buildState($user, $includeCountries);
        return $result;
    }

    /**
     * Restore original Super Admin session when exiting merchant impersonation.
     *
     * @return array<string, mixed>
     */
    public static function exitImpersonation(): array
    {
        Security::startSession();
        $adminId = (int) ($_SESSION['bp_impersonator_admin_id'] ?? 0);
        if ($adminId <= 0) {
            return ['ok' => false, 'error' => 'No active admin session to restore.'];
        }
        $pdo = Database::connection();
        $adminStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'admin' AND status = 'active' LIMIT 1");
        $adminStmt->execute([$adminId]);
        $adminUser = $adminStmt->fetch();
        if (!is_array($adminUser)) {
            return ['ok' => false, 'error' => 'Original admin account not found or inactive.'];
        }
        $_SESSION['bp_user_id'] = $adminId;
        unset($_SESSION['bp_impersonator_admin_id'], $_SESSION['bp_active_sub_id']);
        return [
            'ok'       => true,
            'message'  => 'Returned to Super Admin dashboard.',
            'redirect' => bp_url('dashboard'),
        ];
    }

    /**
     * Revoke a provider connection in one pass (never call the revoker twice).
     *
     * @return array<string,mixed>
     */
    private static function disconnectProvider(int $userId): array
    {
        if (!ProviderAccounts::disconnect($userId)) {
            return ['ok' => false, 'error' => 'No provider connection to revoke.'];
        }
        return ['ok' => true, 'message' => 'Provider connection revoked. Existing invoices keep their original evidence.'];
    }

    /**
     * Verify first 3 child addresses derived from an extended public key for cryptographic audit.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function verifyWalletDerivation(array $user, array $payload): array
    {
        $xpub = trim((string) ($payload['xpub'] ?? $payload['xpub_key'] ?? ''));
        $coin = strtoupper(trim((string) ($payload['coin_symbol'] ?? 'BTC')));
        if ($xpub === '') {
            return ['ok' => false, 'error' => 'Enter a valid extended public key (xPub/zPub).'];
        }
        if (!BitcoinHDWalletService::isExtendedPubKey($xpub)) {
            return ['ok' => false, 'error' => 'Invalid extended public key format. Never enter private xprv keys.'];
        }
        $hd = new BitcoinHDWalletService();
        $addresses = [];
        try {
            for ($i = 0; $i < 3; $i++) {
                $addresses[] = [
                    'index'   => $i,
                    'path'    => "m/0/{$i}",
                    'address' => $hd->deriveAddress($xpub, $i, $coin),
                ];
            }
            return [
                'ok'        => true,
                'coin'      => $coin,
                'addresses' => $addresses,
                'message'   => "Successfully derived first 3 child addresses for cryptographic verification.",
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Derivation error: ' . $e->getMessage()];
        }
    }

    /** @return array<string,mixed> */
    private function revealCredentials(array $user): array
    {
        $stmt = Database::connection()->prepare('SELECT api_key, webhook_secret FROM users WHERE id = ? AND status = ?');
        $stmt->execute([(int) $user['id'], 'active']);
        $row = $stmt->fetch();
        if (!is_array($row) || empty($row['api_key'])) {
            return ['ok' => false, 'error' => 'API credentials are unavailable until onboarding is complete.'];
        }

        try {
            Database::connection()->prepare(
                "INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at) VALUES (?, ?, 'admin_alert', ?, ?)"
            )->execute([Security::clientIp(), (string) ($user['email'] ?? ($user['name'] ?? 'user_' . ($user['id'] ?? 0))), 'credentials_revealed: Live API credentials revealed after step-up authentication', bp_now()]);
        } catch (\Throwable) {}

        return [
            'ok'             => true,
            'api_key'        => (string) $row['api_key'],
            'webhook_secret' => (string) ($row['webhook_secret'] ?? ''),
            'revealed_at'    => time(),
            'auto_mask_secs' => 60,
        ];
    }

    /**
     * Merchant requests account deletion. Account becomes locked pending administrator approval.
     *
     * @param array<string,mixed> $user
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function requestAccountDeletion(array $user, array $payload): array
    {
        if (($user['role'] ?? '') === 'admin') {
            return ['ok' => false, 'error' => 'Super Administrator accounts cannot be queued for deletion.'];
        }
        $pdo = Database::connection();
        $upd = $pdo->prepare("UPDATE users SET status = 'pending_deletion', deletion_requested_at = ? WHERE id = ? AND status = 'active'");
        $upd->execute([bp_now(), (int) $user['id']]);
        if ($upd->rowCount() < 1) {
            return ['ok' => false, 'error' => 'Account is already pending deletion or cannot be modified.'];
        }

        try {
            $pdo->prepare("INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at) VALUES (?, ?, 'admin_alert', ?, ?)")
                ->execute([Security::clientIp(), (string) ($user['email'] ?? ($user['name'] ?? 'user_' . ($user['id'] ?? 0))), 'account_delete_requested: Merchant submitted request for permanent account deletion', bp_now()]);
        } catch (\Throwable) {}

        return [
            'ok'      => true,
            'message' => 'Account deletion requested. Your account is now locked pending administrator review. You can revoke this request at any time prior to approval.',
        ];
    }

    /**
     * Merchant revokes their deletion request, immediately restoring full account & API access.
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private static function revokeAccountDeletion(array $user): array
    {
        $pdo = Database::connection();
        $upd = $pdo->prepare("UPDATE users SET status = 'active', deletion_requested_at = NULL WHERE id = ? AND status = 'pending_deletion'");
        $upd->execute([(int) $user['id']]);
        if ($upd->rowCount() < 1) {
            return ['ok' => false, 'error' => 'Your account is not pending deletion.'];
        }

        try {
            $pdo->prepare("INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at) VALUES (?, ?, 'admin_alert', ?, ?)")
                ->execute([Security::clientIp(), (string) ($user['email'] ?? ($user['name'] ?? 'user_' . ($user['id'] ?? 0))), 'account_delete_revoked: Merchant revoked deletion request; account restored to active', bp_now()]);
        } catch (\Throwable) {}

        return [
            'ok'      => true,
            'message' => 'Account deletion request revoked! Your account, wallet derivation, and API access are fully active.',
        ];
    }

    /**
     * Super Admin securely and permanently terminates a merchant account, completely wiping everything.
     * Wipes KYC documents on disk, financial transactions, invoices, claims, wallets, balances,
     * provider accounts, outbox, credentials, and all sub-accounts.
     *
     * @param array<string,mixed> $admin
     * @param int $merchantId
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public static function terminateMerchantPermanently(array $admin, int $merchantId, array $options = []): array
    {
        if (($admin['role'] ?? '') !== 'admin') {
            return ['ok' => false, 'error' => 'Only administrators can permanently terminate merchant accounts.'];
        }
        if ($merchantId <= 0) {
            return ['ok' => false, 'error' => 'Invalid merchant account specified.'];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'merchant' LIMIT 1");
        $stmt->execute([$merchantId]);
        $target = $stmt->fetch();
        if (!is_array($target)) {
            return ['ok' => false, 'error' => 'Target merchant account was not found.'];
        }

        $mEmail = (string) ($target['email'] ?? '');
        $mName = (string) ($target['name'] ?? 'Merchant');
        $mIp = (string) ($target['registration_ip'] ?? $target['last_login_ip'] ?? '');
        $domain = '';
        if (strpos($mEmail, '@') !== false) {
            $domain = strtolower(substr(strrchr($mEmail, '@') ?: '', 1));
        }

        // Find sub-accounts
        $subStmt = $pdo->prepare("SELECT id FROM users WHERE parent_user_id = ?");
        $subStmt->execute([$merchantId]);
        $subIds = array_map('intval', $subStmt->fetchAll(\PDO::FETCH_COLUMN, 0) ?: []);
        $allTargetIds = array_merge([$merchantId], $subIds);

        $pdo->beginTransaction();
        try {
            foreach ($allTargetIds as $uid) {
                // 1. Delete encrypted KYC documents from disk
                $kStmt = $pdo->prepare('SELECT document_file, selfie_file, business_file FROM merchant_kyc WHERE user_id = ?');
                $kStmt->execute([$uid]);
                $kycRow = $kStmt->fetch();
                if (is_array($kycRow)) {
                    KycService::remove($kycRow['document_file'] ?? null);
                    KycService::remove($kycRow['selfie_file'] ?? null);
                    KycService::remove($kycRow['business_file'] ?? null);
                }
                $pdo->prepare('DELETE FROM merchant_kyc WHERE user_id = ?')->execute([$uid]);

                // 2. Delete transactions
                $pdo->prepare('DELETE FROM transactions WHERE user_id = ?')->execute([$uid]);

                // 3. Delete invoices and dependent claims / provider attempts / events
                $invStmt = $pdo->prepare('SELECT id FROM invoices WHERE user_id = ?');
                $invStmt->execute([$uid]);
                $invIds = array_map('intval', $invStmt->fetchAll(\PDO::FETCH_COLUMN, 0) ?: []);
                if (!empty($invIds)) {
                    $invPh = implode(',', array_fill(0, count($invIds), '?'));
                    $pdo->prepare("DELETE FROM chain_tx_claims WHERE invoice_id IN ({$invPh})")->execute($invIds);
                    $pdo->prepare("DELETE FROM provider_payment_events WHERE attempt_id IN (SELECT id FROM provider_payment_attempts WHERE invoice_id IN ({$invPh}))")->execute($invIds);
                    $pdo->prepare("DELETE FROM provider_payment_attempts WHERE invoice_id IN ({$invPh})")->execute($invIds);
                }
                $pdo->prepare('DELETE FROM invoices WHERE user_id = ?')->execute([$uid]);

                // 4. Delete payment links
                $pdo->prepare('DELETE FROM payment_links WHERE user_id = ?')->execute([$uid]);

                // 5. Delete merchant wallets and balances
                $pdo->prepare('DELETE FROM merchant_wallets WHERE user_id = ?')->execute([$uid]);
                $pdo->prepare('DELETE FROM merchant_balances WHERE user_id = ?')->execute([$uid]);

                // 6. Delete provider accounts & outbox
                $pdo->prepare('DELETE FROM provider_accounts WHERE user_id = ?')->execute([$uid]);
                $pdo->prepare('DELETE FROM merchant_outbox WHERE user_id = ?')->execute([$uid]);

                // 7. Delete security entries, challenges, toggle requests & password reset tokens
                $pdo->prepare('DELETE FROM security_challenges WHERE user_id = ?')->execute([$uid]);
                $pdo->prepare('DELETE FROM user_security WHERE user_id = ?')->execute([$uid]);
                $pdo->prepare('DELETE FROM security_toggle_requests WHERE target_user_id = ?')->execute([$uid]);
                $pdo->prepare('DELETE FROM antimalware_findings WHERE user_id = ?')->execute([$uid]);
                $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$uid]);
                $pdo->prepare('DELETE FROM referrals WHERE user_id = ? OR source_user_id = ?')->execute([$uid, $uid]);
                $pdo->prepare('DELETE FROM notification_logs WHERE user_id = ?')->execute([$uid]);

                // If sub-account, delete from users
                if ($uid !== $merchantId) {
                    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
                }
            }

            // Wipe notification logs by merchant email
            if ($mEmail !== '') {
                try {
                    $pdo->prepare('DELETE FROM notification_logs WHERE recipient_email = ?')->execute([$mEmail]);
                } catch (\Throwable) {}
            }

            // Delete the primary merchant account
            $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'merchant'")->execute([$merchantId]);

            // Automatic domain & IP pool bans if requested (default true)
            $banDomain = !empty($options['ban_domain'] ?? true);
            $banIpPool = !empty($options['ban_ip_pool'] ?? true);
            $banDetails = [];

            $publicDoms = ['gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'icloud.com', 'proton.me', 'protonmail.com', 'mail.com', 'aol.com'];
            if ($banDomain && $domain !== '' && !in_array($domain, $publicDoms, true)) {
                $cur = array_filter(array_map('trim', explode(',', Settings::get('blocked_registration_domains', ''))));
                if (!in_array($domain, $cur, true)) {
                    $cur[] = $domain;
                    Settings::set('blocked_registration_domains', implode(',', array_unique($cur)));
                }
                $banDetails[] = "domain @{$domain} banned";
            }

            if ($banIpPool) {
                // Collect IPs
                $ipList = [];
                if ($mIp !== '' && !in_array($mIp, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                    $ipList[] = $mIp;
                }
                try {
                    $sStmt = $pdo->prepare("SELECT DISTINCT ip_address FROM security_logs WHERE username_attempted = ? AND ip_address IS NOT NULL AND ip_address <> ''");
                    $sStmt->execute([$mEmail]);
                    foreach ($sStmt->fetchAll() as $sr) {
                        $cand = trim((string) $sr['ip_address']);
                        if ($cand !== '' && !in_array($cand, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                            $ipList[] = $cand;
                        }
                    }
                } catch (\Throwable) {}
                $ipList = array_values(array_unique($ipList));

                foreach ($ipList as $tgtIp) {
                    \App\Http\Middleware\BruteForceProtection::blockIp($tgtIp, 'permanent', "Merchant #{$merchantId} ({$mEmail}) permanently terminated & banned");
                    $pool = \App\Http\Middleware\BruteForceProtection::computeSubnetPool($tgtIp);
                    if ($pool !== '') {
                        \App\Http\Middleware\BruteForceProtection::blockIp($pool, 'permanent', "Merchant #{$merchantId} ({$mEmail}) subnet pool permanently terminated & banned");
                        $banDetails[] = "IP pool {$pool} banned";
                    }
                }
            }

            $banSuffix = !empty($banDetails) ? ' (' . implode(', ', array_unique($banDetails)) . ')' : '';

            // Security audit log
            try {
                $pdo->prepare(
                    'INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([
                    Security::clientIp(),
                    (string) ($admin['email'] ?? ($admin['name'] ?? 'admin')),
                    'admin_alert',
                    "merchant_terminated_permanently: Admin permanently terminated merchant {$mName} (#{$merchantId}, {$mEmail}). All records, KYC documents, transactions, and sub-accounts were completely wiped.{$banSuffix}",
                    bp_now(),
                ]);
            } catch (\Throwable) {}

            $pdo->commit();

            return [
                'ok'      => true,
                'message' => "Merchant {$mName} ({$mEmail}) has been securely and permanently terminated. All merchant records, files, wallets, and transactions have been completely wiped.{$banSuffix}",
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Failed to permanently terminate merchant: ' . $e->getMessage()];
        }
    }

    /**
     * Super Admin approves permanent deletion of a merchant account.
     *
     * @param array<string,mixed> $admin
     * @param int $merchantId
     * @return array<string,mixed>
     */
    private static function approveDeleteMerchant(array $admin, int $merchantId): array
    {
        return self::terminateMerchantPermanently($admin, $merchantId, ['ban_domain' => true, 'ban_ip_pool' => true]);
    }

    /**
     * Super Admin rejects deletion request and restores merchant to active.
     *
     * @param array<string,mixed> $admin
     * @param int $merchantId
     * @return array<string,mixed>
     */
    private static function rejectDeleteMerchant(array $admin, int $merchantId): array
    {
        if (($admin['role'] ?? '') !== 'admin') {
            return ['ok' => false, 'error' => 'Only administrators can reject account deletions.'];
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = ? AND role = 'merchant' AND status = 'pending_deletion' LIMIT 1");
        $stmt->execute([$merchantId]);
        $target = $stmt->fetch();
        if (!is_array($target)) {
            return ['ok' => false, 'error' => 'Target merchant is not found or is not pending deletion.'];
        }

        $upd = $pdo->prepare("UPDATE users SET status = 'active', deletion_requested_at = NULL WHERE id = ?");
        $upd->execute([$merchantId]);

        try {
            $pdo->prepare("INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at) VALUES (?, ?, 'admin_alert', ?, ?)")
                ->execute([Security::clientIp(), (string) ($admin['email'] ?? ($admin['name'] ?? 'admin')), "merchant_delete_rejected: Admin rejected deletion request for merchant {$target['name']}; account restored to active", bp_now()]);
        } catch (\Throwable) {}

        return ['ok' => true, 'message' => "Deletion request rejected. Merchant {$target['name']} has been restored to active."];
    }

    /**
     * Upload and save custom site logo (or reset to default seeded logo).
     *
     * @param array<string,mixed> $user
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function uploadSiteLogo(array $user, array $payload): array
    {
        if (($user['role'] ?? '') !== 'admin') {
            return ['ok' => false, 'error' => 'Only administrators can update the site logo.'];
        }

        // 1. Direct Base64 data upload
        $b64 = trim((string) ($payload['logo_base64'] ?? ''));
        if ($b64 !== '') {
            $ext = 'png';
            if (preg_match('#^data:image/(png|jpeg|jpg|webp|svg\+xml);base64,#i', $b64, $m)) {
                $rawExt = strtolower($m[1]);
                $ext = $rawExt === 'svg+xml' ? 'svg' : ($rawExt === 'jpeg' ? 'jpg' : $rawExt);
                $data = base64_decode(substr($b64, strpos($b64, ',') + 1));
            } else {
                $data = base64_decode($b64);
            }

            if ($data === false || strlen($data) < 16) {
                return ['ok' => false, 'error' => 'Invalid image data uploaded.'];
            }
            if (strlen($data) > 3 * 1024 * 1024) {
                return ['ok' => false, 'error' => 'Uploaded logo exceeds maximum size limit (3MB).'];
            }

            // Antivirus inspection of uploaded logo payload
            $av = \App\Services\AntimalwareService::scanBytes($data, 'custom-logo.' . $ext);
            if (!$av['clean']) {
                \App\Services\AntimalwareService::quarantine($data, 'custom-logo.' . $ext, $av['signature'], (int) $user['id']);
                return ['ok' => false, 'error' => 'Antivirus blocked malicious logo file (' . $av['reason'] . '). File quarantined.'];
            }

            $uploadDir = BP_PUBLIC . '/assets/uploads';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            $targetPath = $uploadDir . '/custom-logo.' . $ext;
            if (@file_put_contents($targetPath, $data) === false) {
                return ['ok' => false, 'error' => 'Failed to save logo file to public assets.'];
            }

            $logoUrl = '/assets/uploads/custom-logo.' . $ext . '?v=' . time();
            Settings::set('custom_logo_url', $logoUrl);

            return [
                'ok'        => true,
                'logo_url'  => $logoUrl,
                'message'   => 'Site logo uploaded and saved successfully!',
            ];
        }

        // 2. Custom logo URL / reset to default seeded
        $url = trim((string) ($payload['custom_logo_url'] ?? ''));
        if (!empty($payload['reset_to_default'])) {
            $url = '/assets/logo.png';
        }
        if ($url !== '' && !preg_match('#^(https?://|/)#i', $url)) {
            return ['ok' => false, 'error' => 'Logo URL must start with / or https://'];
        }

        Settings::set('custom_logo_url', $url);
        return [
            'ok'       => true,
            'logo_url' => $url !== '' ? $url : '/assets/logo.png',
            'message'  => $url === '/assets/logo.png' ? 'Logo reset to default seeded transparent brand logo.' : 'Site logo URL updated successfully!',
        ];
    }

    /**
     * Dedicated Administrator Profile & Security Credentials Management.
     *
     * @param array<string,mixed> $admin
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function saveAdminProfile(array $admin, array $payload): array
    {
        if (($admin['role'] ?? '') !== 'admin') {
            return ['ok' => false, 'error' => 'Only administrators can update the administrator profile.'];
        }
        $pdo = Database::connection();
        $adminId = (int) $admin['id'];

        $adminEmail = (string) ($admin['email'] ?? ($pdo->query("SELECT email FROM users WHERE id = {$adminId}")->fetchColumn() ?: 'admin@blockpayne.com'));
        $adminName = (string) ($admin['name'] ?? 'Super Admin');

        $name = trim((string) ($payload['name'] ?? $adminName));
        $email = trim((string) ($payload['email'] ?? $adminEmail));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'A valid administrator name and email are required.'];
        }

        if (strcasecmp($email, $adminEmail) !== 0) {
            $check = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1');
            $check->execute([$email, $adminId]);
            if ($check->fetchColumn()) {
                return ['ok' => false, 'error' => 'The specified email address is already in use.'];
            }
        }

        $upd = $pdo->prepare('UPDATE users SET name = ?, email = ?, updated_at = ? WHERE id = ?');
        $upd->execute([$name, $email, bp_now(), $adminId]);

        if (isset($payload['admin_alert_email'])) {
            Settings::set('admin_alert_email', trim((string) $payload['admin_alert_email']));
        }
        foreach (['admin_btc_address', 'admin_ltc_address', 'admin_bch_address', 'admin_eth_address', 'admin_usdt_trc20_address'] as $addrKey) {
            if (isset($payload[$addrKey])) {
                Settings::set($addrKey, trim((string) $payload[$addrKey]));
            }
        }

        // Change password if requested
        $currentPass = (string) ($payload['current_password'] ?? '');
        $newPass = (string) ($payload['new_password'] ?? '');
        if ($newPass !== '') {
            if (strlen($newPass) < 8) {
                return ['ok' => false, 'error' => 'New password must be at least 8 characters.'];
            }
            $row = $pdo->query("SELECT password FROM users WHERE id = {$adminId}")->fetch();
            if (!is_array($row) || !password_verify($currentPass, (string) $row['password'])) {
                return ['ok' => false, 'error' => 'Current administrator password is incorrect.'];
            }
            $pUpd = $pdo->prepare('UPDATE users SET password = ?, updated_at = ? WHERE id = ?');
            $pUpd->execute([Security::hashPassword($newPass), bp_now(), $adminId]);
        }

        // Change Master Security PIN if requested
        $currentPin = (string) ($payload['current_pin'] ?? '');
        $newPin = (string) ($payload['new_pin'] ?? '');
        if ($newPin !== '') {
            if (!preg_match('/^[0-9]{6,12}$/', $newPin)) {
                return ['ok' => false, 'error' => 'Security PIN must be 6 to 12 digits.'];
            }
            $secRow = $pdo->query("SELECT pin_hash FROM user_security WHERE user_id = {$adminId}")->fetch();
            if (is_array($secRow) && !empty($secRow['pin_hash'])) {
                if (!password_verify($currentPin, (string) $secRow['pin_hash'])) {
                    return ['ok' => false, 'error' => 'Current Master Security PIN is incorrect.'];
                }
            }
            $pdo->prepare('UPDATE user_security SET pin_hash = ?, updated_at = ? WHERE user_id = ?')
                ->execute([Security::hashPassword($newPin), bp_now(), $adminId]);
        }

        try {
            $pdo->prepare("INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at) VALUES (?, ?, 'admin_alert', ?, ?)")
                ->execute([Security::clientIp(), $email, 'admin_profile_updated: Super Admin updated dedicated profile settings and security credentials', bp_now()]);
        } catch (\Throwable) {}

        return ['ok' => true, 'message' => 'Administrator profile and security settings saved successfully!'];
    }

    private function saveAntimalwareFrequency(array $user, array $payload): array
    {
        if (($user['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($user)) {
            return ['ok' => false, 'error' => 'Only unlocked administrators can configure scanner settings.'];
        }
        $hours = (string) max(0, (int) ($payload['interval_hours'] ?? 6));
        Settings::set('antimalware_scan_interval_hours', $hours);
        return ['ok' => true, 'message' => "Antivirus scan frequency updated to every {$hours} hour(s)."];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAdminState(\PDO $pdo, array $admin, bool $includeCountries): array
    {
        // Merchants list with balances & invoice counts (excluding Super Administrator accounts)
        $mSql = "SELECT u.id, u.name, u.email, u.role, u.status, u.failed_login_attempts, u.created_at,
                        u.company_name, u.callback_url, u.exchange_markup_percent, u.enable_login_notifications,
                        COALESCE(mb.balance, 0) AS prefund_balance,
                        (SELECT COUNT(*) FROM invoices i WHERE i.user_id = u.id AND i.status = 'confirmed') AS paid_invoices
                 FROM users u
                 LEFT JOIN merchant_balances mb ON mb.user_id = u.id AND mb.currency = 'USD'
                 WHERE u.role != 'admin'
                 ORDER BY u.id DESC LIMIT 100";
        $merchants = [];
        foreach ($pdo->query($mSql)->fetchAll() as $m) {
            $merchants[] = [
                'id'                         => (int) $m['id'],
                'name'                       => (string) $m['name'],
                'email'                      => (string) $m['email'],
                'role'                       => (string) $m['role'],
                'status'                     => (string) $m['status'],
                'failed_login_attempts'      => (int) $m['failed_login_attempts'],
                'company_name'               => (string) ($m['company_name'] ?? ''),
                'callback_url'               => (string) ($m['callback_url'] ?? ''),
                'exchange_markup_percent'    => (float) ($m['exchange_markup_percent'] ?? 0.0),
                'enable_login_notifications' => !empty($m['enable_login_notifications']),
                'prefund_balance'            => number_format((float) $m['prefund_balance'], 2, '.', ''),
                'paid_invoices'              => (int) $m['paid_invoices'],
                'created_at'                 => (string) $m['created_at'],
            ];
        }

        // Security Monitor logs (with King Crown Green Marking metadata!)
        $sSql = 'SELECT * FROM security_logs ORDER BY id DESC LIMIT 80';
        $secLogs = [];
        foreach ($pdo->query($sSql)->fetchAll() as $log) {
            $secLogs[] = [
                'id'                    => (int) $log['id'],
                'ip_address'            => (string) $log['ip_address'],
                'username_attempted'    => (string) ($log['username_attempted'] ?? '—'),
                'event_type'            => (string) $log['event_type'],
                'details'               => (string) ($log['details'] ?? ''),
                'country_code'          => (string) ($log['country_code'] ?? ''),
                'is_whitelisted'        => !empty($log['is_whitelisted']),
                'success_session_count' => (int) ($log['success_session_count'] ?? 0),
                'created_at'            => (string) $log['created_at'],
            ];
        }

        // IP Firewall active blocks & King whitelisted IPs
        $ipRules = [];
        foreach ($pdo->query("SELECT * FROM ip_firewall WHERE rule_type IN ('block', 'whitelist') ORDER BY updated_at DESC LIMIT 80")->fetchAll() as $r) {
            $ipRules[] = [
                'id'             => (int) $r['id'],
                'ip_address'     => (string) $r['ip_address'],
                'rule_type'      => (string) $r['rule_type'],
                'duration_label' => (string) $r['duration_label'],
                'clean_sessions' => (int) $r['clean_sessions'],
                'reason'         => (string) ($r['reason'] ?? ''),
                'expires_at'     => (string) ($r['expires_at'] ?? 'Never'),
            ];
        }

        $tvStmt = $pdo->prepare("SELECT COALESCE(SUM(fiat_amount), 0) FROM invoices WHERE status = 'confirmed' AND is_prefund = ?");
        $tvStmt->execute([Database::boolVal(false, $pdo)]);
        $totalVol = (float) ($tvStmt->fetchColumn() ?: 0);
        $totalFees = (float) ($pdo->query("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE type = 'fee_debit' AND status = 'confirmed'")->fetchColumn() ?: 0);
        $blockedCountriesCount = (int) ($pdo->query("SELECT COUNT(*) FROM country_firewall WHERE action = 'Blacklisted'")->fetchColumn() ?: 0);

        $publicSettings = Settings::all();
        // RPC URLs often contain provider tokens in their paths/query strings. Do not
        // embed any configured payment/provider endpoint or key in dashboard JSON/HTML.
        foreach (['payhub_secret_key', 'blockbee_api_key', 'payhub_base_url',
            'btc_rpc_or_api_url', 'ltc_api_url', 'eth_rpc_url', 'tron_api_url', 'smtp_pass'] as $privateKey) {
            unset($publicSettings[$privateKey]);
        }
        $unlockedAdmin = AccountSecurity::isUnlocked($admin);
        $manualPayments = [];
        if ($unlockedAdmin) {
            $stmt = $pdo->prepare("SELECT i.invoice_id, i.user_id, u.name, u.email, i.fiat_amount, i.fiat_currency,
                    i.crypto_amount, i.currency, i.deposit_address, i.status, i.is_prefund, i.created_at
                FROM invoices i JOIN users u ON u.id = i.user_id
                WHERE i.manual_review = ? AND i.status IN ('pending', 'detected', 'expired')
                ORDER BY i.id DESC LIMIT 60");
            $stmt->execute([Database::boolVal(true, $pdo)]);
            foreach ($stmt->fetchAll() as $item) {
                $item['explorer_url'] = BlockchainNodeService::explorerUrl((string) $item['currency'], null, (string) $item['deposit_address']);
                $item['is_prefund'] = !empty($item['is_prefund']);
                $manualPayments[] = $item;
            }
        }

        $pendingDeletions = [];
        try {
            $pdStmt = $pdo->query("SELECT u.id, u.name, u.email, u.role, u.status, u.deletion_requested_at, u.created_at,
                                    COALESCE(mb.balance, 0) AS prefund_balance
                             FROM users u
                             LEFT JOIN merchant_balances mb ON mb.user_id = u.id AND mb.currency = 'USD'
                             WHERE u.status = 'pending_deletion'
                             ORDER BY u.deletion_requested_at DESC LIMIT 50");
            if ($pdStmt) {
                foreach ($pdStmt->fetchAll() as $row) {
                    $pendingDeletions[] = [
                        'id'                    => (int) $row['id'],
                        'name'                  => (string) $row['name'],
                        'email'                 => (string) $row['email'],
                        'role'                  => (string) $row['role'],
                        'status'                => (string) $row['status'],
                        'prefund_balance'       => number_format((float) $row['prefund_balance'], 2, '.', ''),
                        'deletion_requested_at' => (string) ($row['deletion_requested_at'] ?? ''),
                        'created_at'            => (string) $row['created_at'],
                    ];
                }
            }
        } catch (\Throwable) {}

        $adminTransactions = [];
        try {
            $adminTxStmt = $pdo->query(
                "SELECT t.*, u.name AS merchant_name, u.email AS merchant_email
                 FROM transactions t
                 LEFT JOIN users u ON u.id = t.user_id
                 ORDER BY t.id DESC LIMIT 500"
            );
            if ($adminTxStmt) {
                foreach ($adminTxStmt->fetchAll() as $t) {
                    $adminTransactions[] = [
                        'id'             => (int) $t['id'],
                        'user_id'        => (int) ($t['user_id'] ?? 0),
                        'merchant_name'  => (string) ($t['merchant_name'] ?? 'Unknown Merchant'),
                        'merchant_email' => (string) ($t['merchant_email'] ?? ''),
                        'type'           => (string) $t['type'],
                        'amount'         => number_format((float) $t['amount'], 4, '.', ''),
                        'currency'       => (string) $t['currency'],
                        'tx_hash'        => (string) ($t['tx_hash'] ?? ''),
                        'gateway'        => (string) ($t['gateway'] ?? ''),
                        'description'    => (string) ($t['description'] ?? ''),
                        'status'         => (string) $t['status'],
                        'created_at'     => (string) $t['created_at'],
                    ];
                }
            }
        } catch (\Throwable) {}

        $out = [
            'stats' => [
                'total_merchants'     => count($merchants),
                'platform_volume_usd' => number_format($totalVol, 2, '.', ''),
                'total_fees_usd'      => number_format($totalFees, 2, '.', ''),
                'blocked_countries'   => $blockedCountriesCount,
                'active_ip_rules'     => count($ipRules),
                'pending_deletions_count' => count($pendingDeletions),
            ],
            'merchants'     => $merchants,
            'transactions'  => $adminTransactions,
            'security_logs' => $secLogs,
            'security_policies' => \App\Services\SecurityPolicyService::getPoliciesSummary(),
            'ip_rules'      => $ipRules,
            'settings'      => $publicSettings,
            'kyc_submissions' => $unlockedAdmin ? KycService::forAdmin($admin) : [],
            'antimalware'   => \App\Services\AntimalwareService::getForensicReport(),
            'manual_payments' => $manualPayments,
            'pending_deletions' => $pendingDeletions,
            'admin_profile' => [
                'id'                 => (int) $admin['id'],
                'name'               => (string) ($admin['name'] ?? 'Super Admin'),
                'email'              => (string) ($admin['email'] ?? 'admin@blockpayne.com'),
                'admin_alert_email'  => Settings::get('admin_alert_email', ''),
                'custom_logo_url'    => Settings::get('custom_logo_url', '/assets/logo.png'),
                'brand_color'        => Settings::get('brand_color', '#10b981'),
                'site_title'         => Settings::get('site_title', 'BlockPayne'),
                'site_tagline'       => Settings::get('site_tagline', 'Direct-to-Wallet Crypto Payments'),
                'admin_btc_address'  => Settings::get('admin_btc_address', ''),
                'admin_ltc_address'  => Settings::get('admin_ltc_address', ''),
                'admin_bch_address'  => Settings::get('admin_bch_address', ''),
                'admin_eth_address'  => Settings::get('admin_eth_address', ''),
                'admin_usdt_trc20_address' => Settings::get('admin_usdt_trc20_address', ''),
            ],
            'provider' => [
                'accounts'      => ProviderAccounts::allForAdmin(),
                'outbox_health' => MerchantOutbox::health(),
                'flags'         => [
                    'direct_new_invoices'      => Settings::bool('direct_new_invoices'),
                    'nowpayments_new_invoices' => Settings::bool('nowpayments_new_invoices'),
                    'provider_account_model'   => Settings::get('provider_account_model', 'merchant_owned'),
                    'provider_pilot_allowlist' => Settings::get('provider_pilot_allowlist', ''),
                ],
            ],
        ];

        if ($includeCountries) {
            $countries = [];
            foreach ($pdo->query('SELECT country_code, country_name, action FROM country_firewall ORDER BY country_name ASC')->fetchAll() as $c) {
                $countries[] = [
                    'country_code' => (string) $c['country_code'],
                    'country_name' => (string) $c['country_name'],
                    'action'       => (string) $c['action'],
                ];
            }
            $out['countries'] = $countries;
        }

        return $out;
    }
}
