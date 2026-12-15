<?php
declare(strict_types=1);

namespace App\Support;

final class Settings
{
    /** @var array<string, string>|null */
    private static ?array $cache = null;

    /**
     * Default system & security settings.
     *
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            'site_title'                  => 'BlockPayne',
            'site_tagline'                => 'Direct-to-Wallet Crypto Payments',
            'brand_color'                 => '#c27848',
            'custom_logo_url'             => '/assets/logo.png',
            'custom_domain'               => '', // Optional canonical custom primary domain (e.g. blockpayne.com)

            // Corporate & Regulatory Identity (Nigeria & Global)
            'primary_domain'              => 'payhub.com.ng',
            'company_name'                => 'BlockPayne Technologies Limited',
            'company_rc_number'           => 'RC 1894203',
            'company_address'             => 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria',
            'company_hotline'             => '+234 1 800 2562',
            'company_support_email'       => 'support@blockpayne.com',
            'company_compliance_email'    => 'compliance@blockpayne.com',
            'company_vasp_statement'      => 'BlockPayne operates as a non-custodial decentralized payment software provider under Nigerian SEC and CBN Virtual Asset Service Provider (VASP) guidance. Direct-to-Wallet settlement is peer-to-peer and watch-only without platform custody.',
            'status_page_enabled'         => '1',

            'gateway_fee_percent'         => '1.00',
            'welcome_credit_usd'          => '2.00',
            'min_prefund_balance_usd'     => '0.00',
            'kyc_enabled'                 => '0', // admin can require approved KYC/KYB for all merchants
            'blocked_registration_domains'=> '',
            'invoice_expiry_minutes'      => '30',
            'required_confirmations_btc'  => '1',
            'enabled_coins'               => 'BTC,LTC,BCH,ETH,USDT-TRC20,USDT-ERC20',
            'usd_ngn_rate'                => '1600',

            // Blockchain Node / Live Crypto API Configuration
            'blockchain_provider'         => 'auto', // auto (Mempool/Explorers) | blockbee | custom_rpc
            'blockbee_api_key'            => '',
            'btc_rpc_or_api_url'          => 'https://mempool.space/api',
            'ltc_api_url'                 => 'https://litecoinspace.org/api',
            'eth_rpc_url'                 => 'https://cloudflare-eth.com',
            'tron_api_url'                => 'https://api.trongrid.io',

            // Admin Master Crypto Deposit Addresses (for Merchant Prefund Top-Ups)
            'admin_btc_address'           => '',
            'admin_ltc_address'           => '',
            'admin_bch_address'           => '',
            'admin_usdt_trc20_address'    => '',
            'admin_eth_address'           => '',

            // Prefund Deposit Limits & Fee Configuration
            'min_prefund_deposit_usd'     => '1.00',
            'max_prefund_deposit_usd'     => '10000.00',

            // Payhub Fiat Gateway Integration (for Merchant Prefund Top-Ups)
            'payhub_enabled'              => '1',
            'payhub_base_url'             => 'https://merchant.payhub.com.ng',
            'payhub_public_key'           => '',
            'payhub_secret_key'           => '',
            'payhub_fee_bearer'           => 'merchant', // merchant (fee added to billing) | platform (platform absorbs)

            // cPHulk / Imunify360-Grade Brute-Force & Firewall Parameters
            'firewall_enabled'            => '1',
            'bf_period_minutes'           => '15',
            'bf_max_failures_account'     => '5',
            'bf_max_failures_ip'          => '10',
            'bf_protect_default_admin'    => '0', // Privilege Exception: 0 = exempt default admin/administrator from username lock, 1 = lock them too
            'bf_lock_account_on_fail'     => '1',
            'bf_ip_block_duration'        => '1_day', // 1_day | 1_week | 1_month | 1_year
            'smart_whitelist_threshold'   => '5',

            // Email / Notifications / SMTP
            'mail_from_address'           => 'security@blockpayne.local',
            'mail_from_name'              => 'BlockPayne Security',
            'admin_alert_email'           => '',
            'smtp_host'                   => '',
            'smtp_port'                   => '587',
            'smtp_user'                   => '',
            'smtp_pass'                   => '',
            'smtp_secure'                 => 'tls',
            'smtp_from'                   => '',
            'maintenance_mode'            => '0',

            // Processed provider rail (NOWPayments) — off until an operator turns it on
            // for an approved account, and only ever in a pilot allowlist.
            'direct_new_invoices'         => '1',
            'nowpayments_new_invoices'    => '0',
            'custody_fee_percent'         => '0.50',
            'custody_fee_mode'            => 'prefund', // prefund (bills merchant USD prefund wallet)
            'usd_ngn_auto'                => '1',
            'usd_ngn_mode'                => 'auto', // auto | manual
            'provider_account_model'      => 'merchant_owned', // merchant_owned | operator_owned
            'provider_pilot_allowlist'    => '',
            'nowpayments_new_invoice_asset' => 'BTC,USDT-TRC20',

            // Antivirus & Anti-Malware Deep Inspection & Defense
            'antimalware_enabled'         => '1',
            'antimalware_scan_interval_hours' => '6', // 1, 6, 12, 24, 0 (disabled)
            'antimalware_auto_quarantine' => '1',
            'antimalware_max_strikes'     => '3', // 3 strikes before merchant account lockout
            'last_antimalware_scan_at'    => '',
        ];
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $merged = self::defaults();
        try {
            $pdo = Database::connection();
            $rows = $pdo->query('SELECT key_name, key_value FROM settings')->fetchAll();
            foreach ($rows as $row) {
                $k = (string) $row['key_name'];
                $v = (string) ($row['key_value'] ?? '');
                // Auto-heal legacy HTML5 step-increment artifacts
                if ($k === 'min_prefund_deposit_usd' && ($v === '10.10' || $v === '10.1')) {
                    $v = '10.00';
                } elseif ($k === 'max_prefund_deposit_usd' && ($v === '100001.00' || $v === '100001')) {
                    $v = '100000.00';
                }
                $merged[$k] = $v;
            }
            self::$cache = $merged;
        } catch (\Throwable) {
            return $merged;
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): string
    {
        $all = self::all();
        if (array_key_exists($key, $all)) {
            return $all[$key];
        }
        return $default ?? '';
    }

    public static function bool(string $key): bool
    {
        $val = strtolower(trim(self::get($key, '0')));
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $val = self::get($key, (string) $default);
        return is_numeric($val) ? (int) $val : $default;
    }

    public static function float(string $key, float $default = 0.0): float
    {
        $val = self::get($key, (string) $default);
        return is_numeric($val) ? (float) $val : $default;
    }

    public static function set(string $key, string $value): void
    {
        Database::upsert(
            'settings',
            [
                'key_name'   => $key,
                'key_value'  => $value,
                'updated_at' => bp_now(),
            ],
            ['key_name'],
            ['key_value', 'updated_at']
        );
        if (self::$cache !== null) {
            self::$cache[$key] = $value;
        }
    }

    /**
     * @param array<string, scalar|null> $pairs
     */
    public static function setMany(array $pairs): void
    {
        foreach ($pairs as $k => $v) {
            self::set((string) $k, (string) ($v ?? ''));
        }
    }
}
