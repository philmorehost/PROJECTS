<?php
/**
 * Shared International Airtime ("Global Airtime") multi-provider engine.
 * Supports 7 global airtime APIs:
 *   - vtpass (VTPass Foreign Airtime, NGN settlement)
 *   - reloadly (Reloadly Topups v1, OAuth2, USD settlement)
 *   - dingconnect (DingConnect v1, USD settlement)
 *   - dtone (DT One DVS v1, Basic Auth, USD settlement)
 *   - sochitel (Sochitel / ARTX v5, USD/NGN settlement)
 *   - zendit (Zendit v1, Bearer Auth, USD settlement)
 *   - phaze (Phaze Airtime v1, USD settlement)
 *
 * Includes automated country/operator/product fetching, session/file caching,
 * Personal vs. Business pricing tiers, FX conversion, and margin safety floors.
 */

if (!function_exists('bc_intl_airtime_providers')) {
    function bc_intl_airtime_providers(): array
    {
        return [
            'vtpass' => [
                'slug' => 'vtpass',
                'name' => 'VTPass Foreign Airtime',
                'short_name' => 'VTPass',
                'coverage' => '150+ Countries (Africa, UK, US, Europe, Asia)',
                'settlement' => 'NGN',
                'supports_sandbox' => true,
                'has_product_types' => true,
                'supports_giftcards' => true,
                'default_provider_discount' => 3.0,
                'default_personal_discount' => 1.5,
                'default_business_discount' => 2.5,
                'default_min_margin' => 0.5,
                'fields' => [
                    'api_key' => ['label' => 'VTPass API Key or Email:Password', 'placeholder' => 'email:password or api-key', 'secret' => true],
                    'api_secret' => ['label' => 'VTPass Secret Key (if using API keys)', 'placeholder' => 'Optional if using email:password', 'secret' => true],
                    'api_extra' => ['label' => 'VTPass Public Key (optional for GET)', 'placeholder' => 'Optional public-key', 'secret' => false],
                ],
                'docs_hint' => 'Uses VTPass /get-international-airtime-countries, product-types, operators, service-variations & /pay (serviceID=foreign-airtime). Settles directly in NGN.',
            ],
            'reloadly' => [
                'slug' => 'reloadly',
                'name' => 'Reloadly Airtime API',
                'short_name' => 'Reloadly',
                'coverage' => '170+ Countries · 800+ Operators (54 African Countries)',
                'settlement' => 'USD',
                'supports_sandbox' => true,
                'has_product_types' => false,
                'supports_giftcards' => true,
                'default_provider_discount' => 3.5,
                'default_personal_discount' => 1.5,
                'default_business_discount' => 2.5,
                'default_min_margin' => 0.5,
                'fields' => [
                    'api_key' => ['label' => 'Reloadly Client ID', 'placeholder' => 'Client ID from Reloadly dashboard', 'secret' => false],
                    'api_secret' => ['label' => 'Reloadly Client Secret', 'placeholder' => 'Client Secret', 'secret' => true],
                ],
                'docs_hint' => 'OAuth 2.0 REST API. Automatically fetches live per-operator internationalDiscount % and supports phone auto-detection.',
            ],
            'dingconnect' => [
                'slug' => 'dingconnect',
                'name' => 'DingConnect (Ding)',
                'short_name' => 'DingConnect',
                'coverage' => '150+ Countries · 700+ Operators (52 African Countries)',
                'settlement' => 'USD',
                'supports_sandbox' => false,
                'has_product_types' => false,
                'default_provider_discount' => 4.0,
                'default_personal_discount' => 1.5,
                'default_business_discount' => 2.5,
                'default_min_margin' => 0.5,
                'fields' => [
                    'api_key' => ['label' => 'DingConnect API Key', 'placeholder' => 'X-API-Key / api_key header value', 'secret' => true],
                ],
                'docs_hint' => 'Uses GetCountries, GetProviders, GetProducts (with CommissionRate) and SendTransfer.',
            ],
            'dtone' => [
                'slug' => 'dtone',
                'name' => 'DT One (DVS API)',
                'short_name' => 'DT One',
                'coverage' => '190 Countries · 2,800+ Operators',
                'settlement' => 'USD',
                'supports_sandbox' => true,
                'has_product_types' => false,
                'default_provider_discount' => 3.5,
                'default_personal_discount' => 1.5,
                'default_business_discount' => 2.5,
                'default_min_margin' => 0.5,
                'fields' => [
                    'api_key' => ['label' => 'DT One API Key', 'placeholder' => 'DVS API Key', 'secret' => false],
                    'api_secret' => ['label' => 'DT One API Secret', 'placeholder' => 'DVS API Secret', 'secret' => true],
                ],
                'docs_hint' => 'Enterprise global catalog via Basic Auth (/v1/countries, /operators, /products, /sync/transactions).',
            ],
            'sochitel' => [
                'slug' => 'sochitel',
                'name' => 'Sochitel / ARTX',
                'short_name' => 'Sochitel',
                'coverage' => '160+ Countries · 450+ Operators (Strong Nigeria & Africa)',
                'settlement' => 'USD',
                'supports_sandbox' => true,
                'has_product_types' => false,
                'default_provider_discount' => 3.5,
                'default_personal_discount' => 1.5,
                'default_business_discount' => 2.5,
                'default_min_margin' => 0.5,
                'fields' => [
                    'api_key' => ['label' => 'Sochitel / ARTX Username', 'placeholder' => 'Account username', 'secret' => false],
                    'api_secret' => ['label' => 'Sochitel / ARTX Password / Key', 'placeholder' => 'Account password or API secret', 'secret' => true],
                    'base_url' => ['label' => 'Endpoint URL (optional)', 'placeholder' => 'https://api.sochitel.com/api.php', 'secret' => false],
                ],
                'docs_hint' => 'Uses Sochitel JSON command protocol (getCountries, getOperators, getProducts, execTransaction) with salted SHA1 auth.',
            ],
            'zendit' => [
                'slug' => 'zendit',
                'name' => 'Zendit Global Top-Up',
                'short_name' => 'Zendit',
                'coverage' => '130+ Countries (LatAm, SEA, Middle East, Africa, US)',
                'settlement' => 'USD',
                'supports_sandbox' => true,
                'has_product_types' => false,
                'default_provider_discount' => 3.5,
                'default_personal_discount' => 1.5,
                'default_business_discount' => 2.5,
                'default_min_margin' => 0.5,
                'fields' => [
                    'api_key' => ['label' => 'Zendit Bearer API Key', 'placeholder' => 'Bearer token from Zendit console', 'secret' => true],
                ],
                'docs_hint' => 'Bearer token REST API (/v1/topups/offers & /v1/topups/purchases). Test keys map directly to sandbox mode.',
            ],
            'phaze' => [
                'slug' => 'phaze',
                'name' => 'Phaze Airtime API',
                'short_name' => 'Phaze',
                'coverage' => '150+ Countries · Global Carriers',
                'settlement' => 'USD',
                'supports_sandbox' => true,
                'has_product_types' => false,
                'default_provider_discount' => 4.0,
                'default_personal_discount' => 1.5,
                'default_business_discount' => 2.5,
                'default_min_margin' => 0.5,
                'fields' => [
                    'api_key' => ['label' => 'Phaze API Key', 'placeholder' => 'API-Key header value', 'secret' => false],
                    'api_secret' => ['label' => 'Phaze API Secret', 'placeholder' => 'API-Secret header value', 'secret' => true],
                    'base_url' => ['label' => 'Custom Base URL (optional)', 'placeholder' => 'https://api.phaze.io', 'secret' => false],
                ],
                'docs_hint' => 'Global digital goods & airtime REST API with 3%–5% partner margins.',
            ],
            'dgv7' => [
                'slug' => 'dgv7',
                'name' => 'DGV7 Vendor / Reseller API',
                'short_name' => 'DGV7 Vendor',
                'coverage' => '170+ Countries (via Parent DGV7 Vendor)',
                'settlement' => 'NGN',
                'supports_sandbox' => false,
                'has_product_types' => false,
                'default_provider_discount' => 0.0,
                'default_personal_discount' => -2.0,
                'default_business_discount' => -1.0,
                'default_min_margin' => 0.0,
                'fields' => [
                    'base_url' => ['label' => 'Parent Vendor Domain / URL', 'placeholder' => 'https://parentvendor.com', 'secret' => false],
                    'api_key' => ['label' => 'Business Developer API Key', 'placeholder' => 'Approved Business api_key from parent vendor', 'secret' => true],
                ],
                'docs_hint' => 'Connect to another vendor on this platform or any external DGV7 server via /web/api/global-airtime.php. Parent wholesale cost becomes your NGN base; use negative discount % (e.g. -2) to add your markup.',
            ],
        ];
    }
}

if (!function_exists('bc_intl_airtime_has_giftcards')) {
    function bc_intl_airtime_has_giftcards($connection_server, int $vendor_id, ?string $provider_override = null): bool
    {
        if (function_exists('isServiceEnabled') && !isServiceEnabled('gift_card', $vendor_id)) {
            return false;
        }
        $providers = bc_intl_airtime_providers();
        $provider = strtolower(trim($provider_override ?: bc_intl_airtime_active_provider($connection_server, $vendor_id)));
        $meta = $providers[$provider] ?? [];
        if (!empty($meta['supports_giftcards'])) {
            return true;
        }
        $inst = bc_intl_airtime_get_installed_catalog($connection_server, $vendor_id, $provider);
        if (!empty($inst['installed']) && !empty($inst['operators']) && is_array($inst['operators'])) {
            foreach ($inst['operators'] as $ops) {
                if (!is_array($ops)) continue;
                foreach ($ops as $op) {
                    if (!is_array($op)) continue;
                    $hay = strtolower((string)($op['name'] ?? '') . ' ' . (string)($op['product_type_name'] ?? ''));
                    if (strpos($hay, 'gift') !== false || strpos($hay, 'voucher') !== false) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}

if (!function_exists('bc_intl_airtime_service_branding')) {
    function bc_intl_airtime_service_branding($connection_server, int $vendor_id, ?string $provider_override = null): array
    {
        $has_gc = bc_intl_airtime_has_giftcards($connection_server, $vendor_id, $provider_override);
        if ($has_gc) {
            return [
                'has_giftcards' => true,
                'title' => 'Global Airtime & Gift Cards',
                'topbar' => 'GLOBAL AIRTIME & GIFT CARDS',
                'heading' => 'Global Airtime & Gift Cards',
                'subtitle' => 'Send instant mobile airtime, data bundles & digital gift cards to 170+ countries in Naira.',
                'button_label' => 'SEND GLOBAL AIRTIME / GIFT CARD',
            ];
        }
        return [
            'has_giftcards' => false,
            'title' => 'Global Airtime',
            'topbar' => 'GLOBAL AIRTIME',
            'heading' => 'Global Airtime Top-Up',
            'subtitle' => 'Send instant mobile airtime & bundles to 170+ countries in Naira.',
            'button_label' => 'SEND GLOBAL AIRTIME',
        ];
    }
}

if (!function_exists('bc_intl_airtime_get_setting')) {
    function bc_intl_airtime_get_setting($connection_server, int $vendor_id, string $name, string $default = ''): string
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) {
            return $default;
        }
        $name_e = mysqli_real_escape_string($connection_server, $name);
        $q = @mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name='$name_e' LIMIT 1");
        if ($q && ($row = mysqli_fetch_assoc($q))) {
            return (string)$row['setting_value'];
        }
        return $default;
    }
}

if (!function_exists('bc_intl_airtime_ensure_settings_value_column')) {
    function bc_intl_airtime_ensure_settings_value_column($connection_server, bool $force = false): void
    {
        static $checked = false;
        if (($checked && !$force) || !($connection_server instanceof mysqli)) {
            return;
        }
        $checked = true;
        $q = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_settings LIKE 'setting_value'");
        if ($q && ($row = mysqli_fetch_assoc($q))) {
            $type = strtolower((string)($row['Type'] ?? ''));
            if (strpos($type, 'varchar') === 0 || strpos($type, 'char(') === 0 || $type === 'text') {
                @mysqli_query($connection_server, "ALTER TABLE sas_settings MODIFY COLUMN setting_value LONGTEXT NOT NULL");
            }
        }
    }
}

if (!function_exists('bc_intl_airtime_set_setting')) {
    function bc_intl_airtime_set_setting($connection_server, int $vendor_id, string $name, string $value): bool
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) {
            return false;
        }
        if (strlen($value) > 200) {
            bc_intl_airtime_ensure_settings_value_column($connection_server);
        }
        $name_e = mysqli_real_escape_string($connection_server, $name);
        $val_e = mysqli_real_escape_string($connection_server, $value);
        $q = @mysqli_query($connection_server, "SELECT id FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name='$name_e' LIMIT 1");
        $exists = ($q && mysqli_num_rows($q) > 0);
        $sql = $exists
            ? "UPDATE sas_settings SET setting_value='$val_e' WHERE vendor_id='$vendor_id' AND setting_name='$name_e'"
            : "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES ('$vendor_id', '$name_e', '$val_e')";
        $ok = (bool)@mysqli_query($connection_server, $sql);
        if (!$ok) {
            bc_intl_airtime_ensure_settings_value_column($connection_server, true);
            $ok = (bool)@mysqli_query($connection_server, $sql);
        }
        return $ok;
    }
}

if (!function_exists('bc_intl_airtime_active_provider')) {
    function bc_intl_airtime_active_provider($connection_server, int $vendor_id): string
    {
        $providers = bc_intl_airtime_providers();
        $saved = strtolower(trim(bc_intl_airtime_get_setting($connection_server, $vendor_id, 'intl_airtime_active_provider', 'vtpass')));
        return isset($providers[$saved]) ? $saved : 'vtpass';
    }
}

if (!function_exists('bc_intl_airtime_set_active_provider')) {
    function bc_intl_airtime_set_active_provider($connection_server, int $vendor_id, string $provider): bool
    {
        $providers = bc_intl_airtime_providers();
        $provider = strtolower(trim($provider));
        if (!isset($providers[$provider])) {
            return false;
        }
        return bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_active_provider', $provider);
    }
}

if (!function_exists('bc_intl_airtime_get_fx_details')) {
    function bc_intl_airtime_get_fx_details($connection_server, int $vendor_id, bool $force_refresh = false): array
    {
        if (!function_exists('getLiveExchangeRate') && is_file(__DIR__ . '/bc-giftcard-func.php')) {
            include_once __DIR__ . '/bc-giftcard-func.php';
        }
        $manual = (float)bc_intl_airtime_get_setting($connection_server, $vendor_id, 'intl_airtime_usd_ngn_rate', '1650');
        if ($manual <= 0) {
            $manual = 1650.0;
        }
        $use_live = bc_intl_airtime_get_setting($connection_server, $vendor_id, 'intl_airtime_use_live_fx', '0') === '1';

        $live_rate = null;
        $live_ok = false;
        $source = 'Manual';
        $as_of = '';
        $error = '';

        $cache_raw = bc_intl_airtime_get_setting($connection_server, $vendor_id, 'intl_airtime_live_fx_cache', '');
        $cache = $cache_raw !== '' ? json_decode($cache_raw, true) : null;
        if (!$force_refresh && is_array($cache) && isset($cache['rate'], $cache['fetched_at'])) {
            $age = time() - (int)$cache['fetched_at'];
            $c_rate = (float)$cache['rate'];
            if ($age >= 0 && $age < 900 && $c_rate > 100) {
                $live_rate = round($c_rate, 2);
                $live_ok = true;
                $source = (string)($cache['source'] ?? 'ExchangeRate-API (cached)');
                $as_of = (string)($cache['as_of'] ?? gmdate('Y-m-d H:i:s', (int)$cache['fetched_at']) . ' UTC');
            }
        }

        if (!$live_ok) {
            $fx_key = '';
            if (function_exists('getVendorOption') && $vendor_id > 0) {
                $fx_key = trim((string)getVendorOption($vendor_id, 'fx_api_key', ''));
            }
            $endpoints = [];
            if ($fx_key !== '') {
                $endpoints[] = ['label' => 'ExchangeRate-API (Vendor Key)', 'url' => 'https://v6.exchangerate-api.com/v6/' . rawurlencode($fx_key) . '/latest/USD', 'field' => 'conversion_rates'];
            }
            $endpoints[] = ['label' => 'ExchangeRate-API (Live Feed)', 'url' => 'https://open.er-api.com/v6/latest/USD', 'field' => 'rates'];
            $endpoints[] = ['label' => 'ExchangeRate-API v4', 'url' => 'https://api.exchangerate-api.com/v4/latest/USD', 'field' => 'rates'];

            foreach ($endpoints as $ep) {
                if (!function_exists('curl_init')) {
                    $error = 'cURL extension unavailable';
                    break;
                }
                $ch = curl_init($ep['url']);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                curl_setopt($ch, CURLOPT_TIMEOUT, 6);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
                $raw = curl_exec($ch);
                $cerr = curl_error($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($cerr === '' && $code >= 200 && $code < 300 && is_string($raw)) {
                    $json = json_decode($raw, true);
                    $rates = is_array($json) ? ($json[$ep['field']] ?? ($json['rates'] ?? ($json['conversion_rates'] ?? null))) : null;
                    $ngn = is_array($rates) ? (float)($rates['NGN'] ?? 0) : 0.0;
                    if ($ngn > 100) {
                        $live_rate = round($ngn, 2);
                        $live_ok = true;
                        $source = $ep['label'];
                        $as_of = gmdate('Y-m-d H:i:s') . ' UTC';
                        bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_live_fx_cache', json_encode([
                            'rate' => $live_rate,
                            'source' => $source,
                            'as_of' => $as_of,
                            'fetched_at' => time(),
                        ]));
                        $error = '';
                        break;
                    }
                } else {
                    $error = $cerr !== '' ? $cerr : "FX endpoint HTTP {$code}";
                }
            }

            if (!$live_ok && is_array($cache) && isset($cache['rate']) && (float)$cache['rate'] > 100) {
                $live_rate = round((float)$cache['rate'], 2);
                $live_ok = true;
                $source = (string)($cache['source'] ?? 'Cached Live FX') . ' (last known)';
                $as_of = (string)($cache['as_of'] ?? '');
            }
        }

        $effective = ($use_live && $live_ok && $live_rate !== null && $live_rate > 100) ? $live_rate : $manual;
        return [
            'effective_rate' => round($effective, 2),
            'manual_rate' => round($manual, 2),
            'live_rate' => $live_rate,
            'live_ok' => $live_ok,
            'use_live_fx' => $use_live,
            'source' => $use_live ? ($live_ok ? $source : 'Manual fallback (' . ($error ?: 'Live FX unavailable') . ')') : 'Manual',
            'as_of' => $as_of,
            'error' => $error,
        ];
    }
}

if (!function_exists('bc_intl_airtime_get_fx_rate')) {
    function bc_intl_airtime_get_fx_rate($connection_server, int $vendor_id): float
    {
        $fx = bc_intl_airtime_get_fx_details($connection_server, $vendor_id, false);
        return (float)$fx['effective_rate'];
    }
}

if (!function_exists('bc_intl_airtime_get_provider_config')) {
    function bc_intl_airtime_get_provider_config($connection_server, int $vendor_id, string $provider): array
    {
        $providers = bc_intl_airtime_providers();
        $provider = strtolower(trim($provider));
        $meta = $providers[$provider] ?? $providers['vtpass'];
        $defaults = [
            'provider' => $meta['slug'],
            'enabled' => true,
            'mode' => 'live',
            'api_key' => '',
            'api_secret' => '',
            'api_extra' => '',
            'base_url' => '',
            'settlement' => $meta['settlement'],
            'discount_mode' => 'fixed', // 'fixed' or 'margin_keep'
            'provider_discount_pct' => (float)$meta['default_provider_discount'],
            'personal_discount_pct' => (float)$meta['default_personal_discount'],
            'business_discount_pct' => (float)$meta['default_business_discount'],
            'personal_keep_pct' => 1.5,
            'business_keep_pct' => 0.5,
            'min_margin_pct' => (float)$meta['default_min_margin'],
            'fx_buffer_pct' => 0.0,
        ];
        $raw = bc_intl_airtime_get_setting($connection_server, $vendor_id, 'intl_airtime_cfg_' . $meta['slug'], '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $defaults = array_merge($defaults, $decoded);
            }
        }
        $defaults['provider'] = $meta['slug'];
        return $defaults;
    }
}

if (!function_exists('bc_intl_airtime_save_provider_config')) {
    function bc_intl_airtime_save_provider_config($connection_server, int $vendor_id, string $provider, array $input): bool
    {
        $providers = bc_intl_airtime_providers();
        $provider = strtolower(trim($provider));
        if (!isset($providers[$provider])) {
            return false;
        }
        $current = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $provider);

        // Keep existing secrets if submitted blank unless explicitly cleared
        $api_key = isset($input['api_key']) ? trim((string)$input['api_key']) : '';
        if (!empty($input['clear_credentials'])) {
            $api_key = '';
        } elseif ($api_key === '') {
            $api_key = (string)$current['api_key'];
        }

        $api_secret = isset($input['api_secret']) ? trim((string)$input['api_secret']) : '';
        if (!empty($input['clear_credentials'])) {
            $api_secret = '';
        } elseif ($api_secret === '') {
            $api_secret = (string)$current['api_secret'];
        }

        $api_extra = isset($input['api_extra']) ? trim((string)$input['api_extra']) : (string)$current['api_extra'];
        if (!empty($input['clear_credentials'])) {
            $api_extra = '';
        }

        $discount_mode = (($input['discount_mode'] ?? $current['discount_mode']) === 'margin_keep') ? 'margin_keep' : 'fixed';
        $settlement = strtoupper(trim((string)($input['settlement'] ?? $current['settlement'])));
        if (!in_array($settlement, ['NGN', 'USD'], true)) {
            $settlement = $providers[$provider]['settlement'];
        }

        $new_cfg = [
            'provider' => $provider,
            'enabled' => true,
            'mode' => (($input['mode'] ?? $current['mode']) === 'sandbox') ? 'sandbox' : 'live',
            'api_key' => $api_key,
            'api_secret' => $api_secret,
            'api_extra' => $api_extra,
            'base_url' => trim((string)($input['base_url'] ?? $current['base_url'])),
            'settlement' => $settlement,
            'discount_mode' => $discount_mode,
            'provider_discount_pct' => max(0.0, min(50.0, (float)($input['provider_discount_pct'] ?? $current['provider_discount_pct']))),
            'personal_discount_pct' => max(-25.0, min(40.0, (float)($input['personal_discount_pct'] ?? $current['personal_discount_pct']))),
            'business_discount_pct' => max(-25.0, min(40.0, (float)($input['business_discount_pct'] ?? $current['business_discount_pct']))),
            'personal_keep_pct' => max(0.0, min(30.0, (float)($input['personal_keep_pct'] ?? $current['personal_keep_pct']))),
            'business_keep_pct' => max(0.0, min(30.0, (float)($input['business_keep_pct'] ?? $current['business_keep_pct']))),
            'min_margin_pct' => max(0.0, min(20.0, (float)($input['min_margin_pct'] ?? $current['min_margin_pct']))),
            'fx_buffer_pct' => max(0.0, min(20.0, (float)($input['fx_buffer_pct'] ?? $current['fx_buffer_pct']))),
        ];
        return bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_cfg_' . $provider, json_encode($new_cfg));
    }
}

if (!function_exists('bc_intl_airtime_provider_is_configured')) {
    function bc_intl_airtime_provider_is_configured(array $cfg): bool
    {
        $p = $cfg['provider'] ?? '';
        $has_key = trim((string)($cfg['api_key'] ?? '')) !== '';
        $has_secret = trim((string)($cfg['api_secret'] ?? '')) !== '';
        $has_base = trim((string)($cfg['base_url'] ?? '')) !== '';
        if ($p === 'dgv7') {
            return $has_key && $has_base;
        }
        if (in_array($p, ['reloadly', 'dtone', 'sochitel', 'phaze'], true)) {
            return $has_key && $has_secret;
        }
        return $has_key;
    }
}

if (!function_exists('bc_intl_airtime_dgv7_call')) {
    function bc_intl_airtime_dgv7_call(array $cfg, array $payload): array
    {
        require_once __DIR__ . '/bc-vtu-runtime.php';
        $base = trim((string)($cfg['base_url'] ?? ''));
        $url = function_exists('bc_vtu_local_url') ? bc_vtu_local_url($base, 'global-airtime') : '';
        if ($url === '') {
            return ['ok' => false, 'http' => 0, 'json' => null, 'error' => 'Invalid parent DGV7 vendor domain'];
        }
        $payload['api_key'] = (string)($cfg['api_key'] ?? '');
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-BC-VTU-Hop: ' . (function_exists('bc_vtu_forward_hop') ? bc_vtu_forward_hop() : 1),
        ]);
        $raw = function_exists('bc_vtu_curl_exec') ? bc_vtu_curl_exec($ch, true) : curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        $ok = ($err === '' && $code >= 200 && $code < 300 && is_array($json) && (($json['status'] ?? '') === 'success'));
        return [
            'ok' => $ok,
            'http' => $code,
            'json' => is_array($json) ? $json : null,
            'error' => is_array($json) && !empty($json['message']) ? (string)$json['message'] : ($err !== '' ? $err : "HTTP {$code}"),
        ];
    }
}

/**
 * Computes exact NGN quote & Personal/Business discount breakdown.
 *
 * @param array      $cfg                 Provider config from bc_intl_airtime_get_provider_config()
 * @param float      $face_value_ngn      Gross retail face value in NGN (after FX conversion if USD)
 * @param float|null $live_commission_pct Optional live commission % returned by operator/product API
 * @param int        $account_level       1/2 = Personal, 3+ = Business
 */
if (!function_exists('bc_intl_airtime_calculate_quote')) {
    function bc_intl_airtime_calculate_quote(array $cfg, float $face_value_ngn, ?float $live_commission_pct = null, int $account_level = 1): array
    {
        $face_value_ngn = max(0.0, round($face_value_ngn, 2));
        $effective_comm = ($live_commission_pct !== null && $live_commission_pct >= 0)
            ? (float)$live_commission_pct
            : (float)($cfg['provider_discount_pct'] ?? 0.0);

        $min_margin = max(0.0, (float)($cfg['min_margin_pct'] ?? 0.0));
        $mode = ($cfg['discount_mode'] ?? 'fixed') === 'margin_keep' ? 'margin_keep' : 'fixed';
        $safety_capped = false;

        if ($mode === 'margin_keep') {
            $personal_disc = $effective_comm - (float)($cfg['personal_keep_pct'] ?? 1.5);
            $business_disc = $effective_comm - (float)($cfg['business_keep_pct'] ?? 0.5);
        } else {
            $personal_disc = (float)($cfg['personal_discount_pct'] ?? 0.0);
            $business_disc = (float)($cfg['business_discount_pct'] ?? 0.0);
            if ($min_margin > 0) {
                $max_allowed = $effective_comm - $min_margin;
                if ($personal_disc > $max_allowed) {
                    $personal_disc = $max_allowed;
                    $safety_capped = true;
                }
                if ($business_disc > $max_allowed) {
                    $business_disc = $max_allowed;
                    $safety_capped = true;
                }
            }
        }

        $personal_disc = round($personal_disc, 2);
        $business_disc = round($business_disc, 2);

        $provider_cost_ngn = round($face_value_ngn * (1 - ($effective_comm / 100.0)), 2);
        $personal_ngn = round($face_value_ngn * (1 - ($personal_disc / 100.0)), 2);
        $business_ngn = round($face_value_ngn * (1 - ($business_disc / 100.0)), 2);

        $is_business = ($account_level >= 3);
        $user_ngn = $is_business ? $business_ngn : $personal_ngn;
        $user_disc = $is_business ? $business_disc : $personal_disc;

        return [
            'face_ngn' => $face_value_ngn,
            'effective_commission_pct' => round($effective_comm, 2),
            'provider_cost_ngn' => $provider_cost_ngn,
            'discount_mode' => $mode,
            'safety_capped' => $safety_capped,
            'personal_discount_pct' => $personal_disc,
            'personal_ngn' => $personal_ngn,
            'personal_profit_ngn' => round($personal_ngn - $provider_cost_ngn, 2),
            'business_discount_pct' => $business_disc,
            'business_ngn' => $business_ngn,
            'business_profit_ngn' => round($business_ngn - $provider_cost_ngn, 2),
            'user_tier' => $is_business ? 'business' : 'personal',
            'user_discount_pct' => $user_disc,
            'user_ngn' => $user_ngn,
        ];
    }
}

if (!function_exists('bc_intl_airtime_format_discount_label')) {
    function bc_intl_airtime_format_discount_label(float $pct, string $tier): string
    {
        $abs = rtrim(rtrim(number_format(abs($pct), 2, '.', ''), '0'), '.');
        if ($abs === '') {
            $abs = '0';
        }
        if ($pct > 0) {
            return $tier . ': ' . $abs . '% Off';
        }
        if ($pct < 0) {
            return $tier . ': +' . $abs . '% Fee';
        }
        return $tier . ': 0%';
    }
}

if (!function_exists('bc_intl_airtime_http')) {
    function bc_intl_airtime_http(string $method, string $url, array $headers = [], $body = null, int $timeout = 25): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'code' => 0, 'body' => '', 'json' => null, 'error' => 'cURL extension is not enabled'];
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 12);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $method = strtoupper($method);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($body !== null) {
                $payload = is_string($body) ? $body : json_encode($body);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
            }
        }

        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp === false) {
            return ['ok' => false, 'code' => $code, 'body' => '', 'json' => null, 'error' => $err ?: 'Network request failed'];
        }
        $json = json_decode($resp, true);
        return [
            'ok' => ($code >= 200 && $code < 300),
            'code' => $code,
            'body' => $resp,
            'json' => is_array($json) ? $json : null,
            'error' => ($code >= 200 && $code < 300) ? '' : ('HTTP ' . $code . ': ' . substr(strip_tags($resp), 0, 220)),
        ];
    }
}

if (!function_exists('bc_intl_airtime_http_multi')) {
    /**
     * Executes multiple HTTP requests in parallel via curl_multi (up to $max_concurrency).
     *
     * @param array<string,array{method?:string,url:string,headers?:array,body?:mixed}> $requests
     * @return array<string,array{ok:bool,code:int,body:string,json:?array,error:string}>
     */
    function bc_intl_airtime_http_multi(array $requests, int $timeout = 12, int $max_concurrency = 12): array
    {
        $out = [];
        if (empty($requests)) {
            return $out;
        }
        if (!function_exists('curl_multi_init')) {
            foreach ($requests as $k => $req) {
                $out[$k] = bc_intl_airtime_http(
                    (string)($req['method'] ?? 'GET'),
                    (string)($req['url'] ?? ''),
                    is_array($req['headers'] ?? null) ? $req['headers'] : [],
                    $req['body'] ?? null,
                    $timeout
                );
            }
            return $out;
        }

        $chunks = array_chunk($requests, max(1, $max_concurrency), true);
        foreach ($chunks as $chunk) {
            $mh = curl_multi_init();
            $handles = [];
            foreach ($chunk as $k => $req) {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, (string)($req['url'] ?? ''));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

                $method = strtoupper((string)($req['method'] ?? 'GET'));
                $body = $req['body'] ?? null;
                if ($method === 'POST') {
                    curl_setopt($ch, CURLOPT_POST, true);
                    if ($body !== null) {
                        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
                    }
                } elseif ($method !== 'GET') {
                    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
                    if ($body !== null) {
                        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
                    }
                }
                if (!empty($req['headers']) && is_array($req['headers'])) {
                    curl_setopt($ch, CURLOPT_HTTPHEADER, $req['headers']);
                }
                curl_multi_add_handle($mh, $ch);
                $handles[$k] = $ch;
            }

            $running = null;
            do {
                $mrc = curl_multi_exec($mh, $running);
                if ($running > 0) {
                    curl_multi_select($mh, 0.25);
                }
            } while ($running > 0 && ($mrc === CURLM_OK || $mrc === CURLM_CALL_MULTI_PERFORM));

            foreach ($handles as $k => $ch) {
                $resp = curl_multi_getcontent($ch);
                $err = curl_error($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);

                if ($resp === false || $resp === null || ($resp === '' && $err !== '')) {
                    $out[$k] = ['ok' => false, 'code' => $code, 'body' => '', 'json' => null, 'error' => $err ?: 'Network request failed'];
                } else {
                    $json = json_decode($resp, true);
                    $ok = ($code >= 200 && $code < 300);
                    $out[$k] = [
                        'ok' => $ok,
                        'code' => $code,
                        'body' => $resp,
                        'json' => is_array($json) ? $json : null,
                        'error' => $ok ? '' : ('HTTP ' . $code . ': ' . substr(strip_tags($resp), 0, 220)),
                    ];
                }
            }
            curl_multi_close($mh);
        }

        return $out;
    }
}

if (!function_exists('bc_intl_airtime_cache_get')) {
    function bc_intl_airtime_cache_get(string $key, int $ttl = 600)
    {
        $dir = sys_get_temp_dir() . '/bc_intl_airtime_cache';
        $file = $dir . '/' . md5($key) . '.json';
        if (!is_file($file)) {
            return null;
        }
        if ((time() - @filemtime($file)) > $ttl) {
            return null;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}

if (!function_exists('bc_intl_airtime_cache_set')) {
    function bc_intl_airtime_cache_set(string $key, array $data): void
    {
        $dir = sys_get_temp_dir() . '/bc_intl_airtime_cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $file = $dir . '/' . md5($key) . '.json';
        @file_put_contents($file, json_encode($data));
    }
}

if (!function_exists('bc_intl_airtime_clear_cache')) {
    function bc_intl_airtime_clear_cache(): void
    {
        $dir = sys_get_temp_dir() . '/bc_intl_airtime_cache';
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.json') ?: [] as $f) {
                @unlink($f);
            }
        }
    }
}

if (!function_exists('bc_intl_airtime_iso_directory')) {
    /**
     * Compact ISO2 directory for providers whose offer endpoint is country-scoped (e.g. Zendit).
     */
    function bc_intl_airtime_iso_directory(): array
    {
        return [
            ['code' => 'GH', 'name' => 'Ghana', 'prefix' => '233', 'currency' => 'GHS'],
            ['code' => 'KE', 'name' => 'Kenya', 'prefix' => '254', 'currency' => 'KES'],
            ['code' => 'ZA', 'name' => 'South Africa', 'prefix' => '27', 'currency' => 'ZAR'],
            ['code' => 'GB', 'name' => 'United Kingdom', 'prefix' => '44', 'currency' => 'GBP'],
            ['code' => 'US', 'name' => 'United States', 'prefix' => '1', 'currency' => 'USD'],
            ['code' => 'CA', 'name' => 'Canada', 'prefix' => '1', 'currency' => 'CAD'],
            ['code' => 'BJ', 'name' => 'Benin Republic', 'prefix' => '229', 'currency' => 'XOF'],
            ['code' => 'TG', 'name' => 'Togo', 'prefix' => '228', 'currency' => 'XOF'],
            ['code' => 'CM', 'name' => 'Cameroon', 'prefix' => '237', 'currency' => 'XAF'],
            ['code' => 'CI', 'name' => 'Cote d\'Ivoire', 'prefix' => '225', 'currency' => 'XOF'],
            ['code' => 'SN', 'name' => 'Senegal', 'prefix' => '221', 'currency' => 'XOF'],
            ['code' => 'UG', 'name' => 'Uganda', 'prefix' => '256', 'currency' => 'UGX'],
            ['code' => 'TZ', 'name' => 'Tanzania', 'prefix' => '255', 'currency' => 'TZS'],
            ['code' => 'RW', 'name' => 'Rwanda', 'prefix' => '250', 'currency' => 'RWF'],
            ['code' => 'ET', 'name' => 'Ethiopia', 'prefix' => '251', 'currency' => 'ETB'],
            ['code' => 'EG', 'name' => 'Egypt', 'prefix' => '20', 'currency' => 'EGP'],
            ['code' => 'MA', 'name' => 'Morocco', 'prefix' => '212', 'currency' => 'MAD'],
            ['code' => 'IN', 'name' => 'India', 'prefix' => '91', 'currency' => 'INR'],
            ['code' => 'PK', 'name' => 'Pakistan', 'prefix' => '92', 'currency' => 'PKR'],
            ['code' => 'BD', 'name' => 'Bangladesh', 'prefix' => '880', 'currency' => 'BDT'],
            ['code' => 'PH', 'name' => 'Philippines', 'prefix' => '63', 'currency' => 'PHP'],
            ['code' => 'ID', 'name' => 'Indonesia', 'prefix' => '62', 'currency' => 'IDR'],
            ['code' => 'AE', 'name' => 'United Arab Emirates', 'prefix' => '971', 'currency' => 'AED'],
            ['code' => 'SA', 'name' => 'Saudi Arabia', 'prefix' => '966', 'currency' => 'SAR'],
            ['code' => 'DE', 'name' => 'Germany', 'prefix' => '49', 'currency' => 'EUR'],
            ['code' => 'FR', 'name' => 'France', 'prefix' => '33', 'currency' => 'EUR'],
            ['code' => 'ES', 'name' => 'Spain', 'prefix' => '34', 'currency' => 'EUR'],
            ['code' => 'IT', 'name' => 'Italy', 'prefix' => '39', 'currency' => 'EUR'],
            ['code' => 'BR', 'name' => 'Brazil', 'prefix' => '55', 'currency' => 'BRL'],
            ['code' => 'MX', 'name' => 'Mexico', 'prefix' => '52', 'currency' => 'MXN'],
            ['code' => 'CO', 'name' => 'Colombia', 'prefix' => '57', 'currency' => 'COP'],
            ['code' => 'JM', 'name' => 'Jamaica', 'prefix' => '1876', 'currency' => 'JMD'],
            ['code' => 'AU', 'name' => 'Australia', 'prefix' => '61', 'currency' => 'AUD'],
            ['code' => 'CN', 'name' => 'China', 'prefix' => '86', 'currency' => 'CNY'],
        ];
    }
}

if (!function_exists('bc_intl_airtime_flag_emoji')) {
    function bc_intl_airtime_flag_emoji(string $iso2): string
    {
        $iso2 = strtoupper(trim($iso2));
        if (strlen($iso2) !== 2) {
            return '🌐';
        }
        $c1 = 0x1F1E6 + (ord($iso2[0]) - ord('A'));
        $c2 = 0x1F1E6 + (ord($iso2[1]) - ord('A'));
        if ($c1 < 0x1F1E6 || $c2 < 0x1F1E6) {
            return '🌐';
        }
        return mb_chr($c1, 'UTF-8') . mb_chr($c2, 'UTF-8');
    }
}

// ---------------------------------------------------------------------------
// Provider Auth & Base URL helpers
// ---------------------------------------------------------------------------

if (!function_exists('bc_intl_vtpass_headers')) {
    function bc_intl_vtpass_headers(array $cfg, bool $is_post = false): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        $key = trim((string)($cfg['api_key'] ?? ''));
        $secret = trim((string)($cfg['api_secret'] ?? ''));
        $pub = trim((string)($cfg['api_extra'] ?? ''));
        if (strpos($key, ':') !== false || ($secret === '' && $pub === '')) {
            $headers[] = 'Authorization: Basic ' . base64_encode($key);
        } else {
            $headers[] = 'api-key: ' . $key;
            if ($is_post && $secret !== '') {
                $headers[] = 'secret-key: ' . $secret;
            } elseif ($pub !== '') {
                $headers[] = 'public-key: ' . $pub;
            } elseif ($secret !== '') {
                $headers[] = 'secret-key: ' . $secret;
            }
        }
        return $headers;
    }
}

if (!function_exists('bc_intl_reloadly_token')) {
    function bc_intl_reloadly_token($connection_server, int $vendor_id, array $cfg): array
    {
        $mode = ($cfg['mode'] ?? 'live') === 'sandbox' ? 'sandbox' : 'live';
        $audience = $mode === 'sandbox' ? 'https://topups-sandbox.reloadly.com' : 'https://topups.reloadly.com';
        $cache_key = "intl_airtime_reloadly_tok_{$vendor_id}_{$mode}_" . substr(md5((string)$cfg['api_key']), 0, 8);
        $cached = bc_intl_airtime_cache_get($cache_key, 3600);
        if (is_array($cached) && !empty($cached['token']) && ($cached['exp'] ?? 0) > (time() + 120)) {
            return ['ok' => true, 'token' => $cached['token'], 'base_url' => $audience];
        }
        $res = bc_intl_airtime_http('POST', 'https://auth.reloadly.com/oauth/token', [
            'Content-Type: application/json',
            'Accept: application/json',
        ], [
            'client_id' => $cfg['api_key'],
            'client_secret' => $cfg['api_secret'],
            'grant_type' => 'client_credentials',
            'audience' => $audience,
        ]);
        if (!$res['ok'] || empty($res['json']['access_token'])) {
            $msg = $res['json']['message'] ?? $res['json']['error_description'] ?? $res['error'] ?? 'Reloadly OAuth failed';
            return ['ok' => false, 'error' => $msg];
        }
        $ttl = max(300, (int)($res['json']['expires_in'] ?? 3600));
        bc_intl_airtime_cache_set($cache_key, [
            'token' => (string)$res['json']['access_token'],
            'exp' => time() + $ttl,
        ]);
        return ['ok' => true, 'token' => (string)$res['json']['access_token'], 'base_url' => $audience];
    }
}

if (!function_exists('bc_intl_sochitel_call')) {
    function bc_intl_sochitel_call(array $cfg, string $command, array $params = []): array
    {
        $url = trim((string)($cfg['base_url'] ?? ''));
        if ($url === '') {
            $url = ($cfg['mode'] ?? 'live') === 'sandbox'
                ? 'https://api.stage.sochitel.com/api.php'
                : 'https://api.sochitel.com/api.php';
        }
        $salt = bin2hex(random_bytes(8));
        $password = (string)($cfg['api_secret'] ?? '');
        $payload = array_merge([
            'auth' => [
                'username' => (string)($cfg['api_key'] ?? ''),
                'salt' => $salt,
                'password' => sha1($salt . sha1($password)),
            ],
            'version' => 5,
            'command' => $command,
        ], $params);
        $res = bc_intl_airtime_http('POST', $url, ['Content-Type: application/json', 'Accept: application/json'], $payload);
        if (!$res['ok'] || !is_array($res['json'])) {
            return ['ok' => false, 'error' => $res['error'] ?: 'Sochitel request failed'];
        }
        $st = $res['json']['status'] ?? [];
        if (isset($st['id']) && (int)$st['id'] !== 0) {
            return ['ok' => false, 'error' => (string)($st['name'] ?? 'Sochitel error #' . $st['id']), 'raw' => $res['json']];
        }
        return ['ok' => true, 'result' => $res['json']['result'] ?? $res['json'], 'raw' => $res['json']];
    }
}

// ---------------------------------------------------------------------------
// Installed Catalog Persistence (Curated / Bulk-Synced Countries & Operators)
// ---------------------------------------------------------------------------

if (!function_exists('bc_intl_airtime_get_installed_catalog')) {
    function bc_intl_airtime_get_installed_catalog($connection_server, int $vendor_id, string $provider): array
    {
        $provider = strtolower(trim($provider));
        $empty = [
            'installed' => false,
            'installed_at' => '',
            'countries' => [],
            'operators' => [],
            'country_count' => 0,
            'operator_count' => 0,
        ];
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $provider === '') {
            return $empty;
        }
        $raw = bc_intl_airtime_get_setting($connection_server, $vendor_id, 'intl_airtime_installed_' . $provider, '');
        if ($raw === '') {
            return $empty;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['countries']) || !is_array($decoded['countries'])) {
            return $empty;
        }
        $countries = [];
        foreach ($decoded['countries'] as $code => $c) {
            if (!is_array($c)) continue;
            $cc = strtoupper(trim((string)($c['code'] ?? $code)));
            if ($cc === '') continue;
            $countries[$cc] = [
                'code' => $cc,
                'name' => (string)($c['name'] ?? $cc),
                'prefix' => ltrim((string)($c['prefix'] ?? ''), '+'),
                'currency' => (string)($c['currency'] ?? ''),
                'flag_url' => (string)($c['flag_url'] ?? ''),
                'emoji' => (string)($c['emoji'] ?? bc_intl_airtime_flag_emoji($cc)),
            ];
        }
        if (empty($countries)) {
            return $empty;
        }
        $operators = [];
        $op_count = 0;
        if (!empty($decoded['operators']) && is_array($decoded['operators'])) {
            foreach ($decoded['operators'] as $cc => $list) {
                $cc_u = strtoupper(trim((string)$cc));
                if (!isset($countries[$cc_u]) || !is_array($list)) continue;
                $clean_ops = [];
                foreach ($list as $op) {
                    if (!is_array($op)) continue;
                    $oid = trim((string)($op['id'] ?? ''));
                    if ($oid === '') continue;
                    $clean_ops[] = [
                        'id' => $oid,
                        'operator_id' => (string)($op['operator_id'] ?? $oid),
                        'product_type_id' => (string)($op['product_type_id'] ?? 'airtime'),
                        'product_type_name' => (string)($op['product_type_name'] ?? 'Mobile Top-Up'),
                        'name' => (string)($op['name'] ?? $oid),
                        'logo' => (string)($op['logo'] ?? ''),
                        'live_commission_pct' => isset($op['live_commission_pct']) && $op['live_commission_pct'] !== null ? (float)$op['live_commission_pct'] : null,
                    ];
                }
                if (!empty($clean_ops)) {
                    $operators[$cc_u] = $clean_ops;
                    $op_count += count($clean_ops);
                }
            }
        }
        return [
            'installed' => true,
            'installed_at' => (string)($decoded['installed_at'] ?? ''),
            'countries' => $countries,
            'operators' => $operators,
            'country_count' => count($countries),
            'operator_count' => $op_count,
        ];
    }
}

if (!function_exists('bc_intl_airtime_save_installed_catalog')) {
    function bc_intl_airtime_save_installed_catalog($connection_server, int $vendor_id, string $provider, array $countries_input, array $operators_input): array
    {
        $providers = bc_intl_airtime_providers();
        $provider = strtolower(trim($provider));
        if (!isset($providers[$provider])) {
            return ['ok' => false, 'error' => 'Invalid provider.'];
        }
        $clean_countries = [];
        foreach ($countries_input as $c) {
            if (!is_array($c)) continue;
            $cc = strtoupper(trim((string)($c['code'] ?? '')));
            if ($cc === '') continue;
            $clean_countries[$cc] = [
                'code' => $cc,
                'name' => (string)($c['name'] ?? $cc),
                'prefix' => ltrim((string)($c['prefix'] ?? ''), '+'),
                'currency' => (string)($c['currency'] ?? ''),
                'flag_url' => (string)($c['flag_url'] ?? ''),
                'emoji' => (string)($c['emoji'] ?? bc_intl_airtime_flag_emoji($cc)),
            ];
        }
        if (empty($clean_countries)) {
            return ['ok' => false, 'error' => 'Select at least one country to install.'];
        }
        $clean_operators = [];
        $op_total = 0;
        foreach ($operators_input as $cc => $list) {
            $cc_u = strtoupper(trim((string)$cc));
            if (!isset($clean_countries[$cc_u]) || !is_array($list)) continue;
            $seen = [];
            $ops_for_c = [];
            foreach ($list as $op) {
                if (!is_array($op)) continue;
                $oid = trim((string)($op['id'] ?? ''));
                if ($oid === '' || isset($seen[$oid])) continue;
                $seen[$oid] = true;
                $ops_for_c[] = [
                    'id' => $oid,
                    'operator_id' => (string)($op['operator_id'] ?? $oid),
                    'product_type_id' => (string)($op['product_type_id'] ?? 'airtime'),
                    'product_type_name' => (string)($op['product_type_name'] ?? 'Mobile Top-Up'),
                    'name' => (string)($op['name'] ?? $oid),
                    'logo' => (string)($op['logo'] ?? ''),
                    'live_commission_pct' => isset($op['live_commission_pct']) && $op['live_commission_pct'] !== null && $op['live_commission_pct'] !== '' ? (float)$op['live_commission_pct'] : null,
                ];
            }
            if (!empty($ops_for_c)) {
                $clean_operators[$cc_u] = $ops_for_c;
                $op_total += count($ops_for_c);
            }
        }
        $installed_at = gmdate('Y-m-d H:i:s') . ' UTC';
        $payload = json_encode([
            'installed_at' => $installed_at,
            'countries' => $clean_countries,
            'operators' => $clean_operators,
        ]);
        if ($payload === false) {
            return ['ok' => false, 'error' => 'Failed to encode catalog payload.'];
        }
        $saved = bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_installed_' . $provider, $payload);
        if (!$saved) {
            $db_err = ($connection_server instanceof mysqli) ? mysqli_error($connection_server) : '';
            return ['ok' => false, 'error' => 'Database save failed' . ($db_err !== '' ? ': ' . $db_err : '.')];
        }
        bc_intl_airtime_clear_cache();
        return [
            'ok' => true,
            'installed_at' => $installed_at,
            'country_count' => count($clean_countries),
            'operator_count' => $op_total,
        ];
    }
}

if (!function_exists('bc_intl_airtime_clear_installed_catalog')) {
    function bc_intl_airtime_clear_installed_catalog($connection_server, int $vendor_id, string $provider): bool
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) {
            return false;
        }
        $name_e = mysqli_real_escape_string($connection_server, 'intl_airtime_installed_' . strtolower(trim($provider)));
        $ok = (bool)@mysqli_query($connection_server, "DELETE FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name='$name_e'");
        bc_intl_airtime_clear_cache();
        return $ok;
    }
}

// ---------------------------------------------------------------------------
// Automated Country / Operator / Product Fetchers (Normalized Schema)
// ---------------------------------------------------------------------------

if (!function_exists('bc_intl_airtime_fetch_countries')) {
    function bc_intl_airtime_fetch_countries($connection_server, int $vendor_id, ?string $provider_override = null, bool $bypass_installed = false): array
    {
        $provider = $provider_override ?: bc_intl_airtime_active_provider($connection_server, $vendor_id);
        $cfg = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $provider);
        if (!bc_intl_airtime_provider_is_configured($cfg)) {
            return ['ok' => false, 'configured' => false, 'provider' => $provider, 'countries' => [], 'error' => 'API credentials not configured for ' . strtoupper($provider) . '.'];
        }

        if (!$bypass_installed) {
            $inst = bc_intl_airtime_get_installed_catalog($connection_server, $vendor_id, $provider);
            if (!empty($inst['installed']) && !empty($inst['countries'])) {
                $list = array_values($inst['countries']);
                usort($list, function ($a, $b) {
                    return strcmp((string)$a['name'], (string)$b['name']);
                });
                return [
                    'ok' => true,
                    'configured' => true,
                    'provider' => $provider,
                    'countries' => $list,
                    'installed' => true,
                    'installed_at' => $inst['installed_at'],
                    'error' => '',
                ];
            }
        }

        $cache_key = "countries_{$vendor_id}_{$provider}_{$cfg['mode']}_" . substr(md5((string)$cfg['api_key'] . '|' . ($cfg['base_url'] ?? '')), 0, 8);
        $cached = bc_intl_airtime_cache_get($cache_key, 900);
        if (is_array($cached) && !empty($cached['countries'])) {
            return $cached;
        }

        $countries = [];
        $err = '';

        if ($provider === 'vtpass') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.vtpass.com/api' : 'https://vtpass.com/api';
            $res = bc_intl_airtime_http('GET', $base . '/get-international-airtime-countries', bc_intl_vtpass_headers($cfg, false));
            $list = $res['json']['content']['countries'] ?? [];
            if ($res['ok'] && is_array($list) && count($list) > 0) {
                foreach ($list as $c) {
                    $code = strtoupper(trim((string)($c['code'] ?? '')));
                    if ($code === '') continue;
                    $countries[] = [
                        'code' => $code,
                        'name' => (string)($c['name'] ?? $code),
                        'prefix' => ltrim((string)($c['prefix'] ?? ''), '+'),
                        'currency' => (string)($c['currency'] ?? ''),
                        'flag_url' => (string)($c['flag'] ?? ''),
                        'emoji' => bc_intl_airtime_flag_emoji($code),
                    ];
                }
            } else {
                $err = $res['json']['response_description'] ?? $res['error'] ?: 'Failed to load VTPass countries';
            }
        } elseif ($provider === 'reloadly') {
            $auth = bc_intl_reloadly_token($connection_server, $vendor_id, $cfg);
            if (!$auth['ok']) {
                $err = $auth['error'];
            } else {
                $res = bc_intl_airtime_http('GET', $auth['base_url'] . '/countries', [
                    'Authorization: Bearer ' . $auth['token'],
                    'Accept: application/com.reloadly.topups-v1+json',
                ]);
                if ($res['ok'] && is_array($res['json'])) {
                    foreach ($res['json'] as $c) {
                        $code = strtoupper(trim((string)($c['isoName'] ?? '')));
                        if ($code === '') continue;
                        $prefixes = $c['callingCodes'] ?? [];
                        $countries[] = [
                            'code' => $code,
                            'name' => (string)($c['name'] ?? $code),
                            'prefix' => ltrim((string)($prefixes[0] ?? ''), '+'),
                            'currency' => (string)($c['currencyCode'] ?? ''),
                            'flag_url' => (string)($c['flag'] ?? ''),
                            'emoji' => bc_intl_airtime_flag_emoji($code),
                        ];
                    }
                } else {
                    $err = $res['json']['message'] ?? $res['error'] ?: 'Failed to load Reloadly countries';
                }
            }
        } elseif ($provider === 'dingconnect') {
            $res = bc_intl_airtime_http('GET', 'https://api.dingconnect.com/api/V1/GetCountries', [
                'api_key: ' . $cfg['api_key'],
                'Accept: application/json',
            ]);
            $items = $res['json']['Items'] ?? [];
            if ($res['ok'] && is_array($items) && count($items) > 0) {
                foreach ($items as $c) {
                    $code = strtoupper(trim((string)($c['CountryIso'] ?? '')));
                    if ($code === '') continue;
                    $dial = $c['InternationalDialingInformation'][0]['Prefix'] ?? '';
                    $countries[] = [
                        'code' => $code,
                        'name' => (string)($c['CountryName'] ?? $code),
                        'prefix' => ltrim((string)$dial, '+'),
                        'currency' => '',
                        'flag_url' => '',
                        'emoji' => bc_intl_airtime_flag_emoji($code),
                    ];
                }
            } else {
                $err = $res['json']['ErrorCodes'][0]['Code'] ?? $res['error'] ?: 'Failed to load DingConnect countries';
            }
        } elseif ($provider === 'dtone') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://preprod-dvs-api.dtone.com/v1' : 'https://dvs-api.dtone.com/v1';
            $res = bc_intl_airtime_http('GET', $base . '/countries?per_page=250&page=1', [
                'Authorization: Basic ' . base64_encode($cfg['api_key'] . ':' . $cfg['api_secret']),
                'Accept: application/json',
            ]);
            if ($res['ok'] && is_array($res['json'])) {
                foreach ($res['json'] as $c) {
                    $code = strtoupper(trim((string)($c['iso_code'] ?? '')));
                    if ($code === '') continue;
                    $countries[] = [
                        'code' => $code,
                        'name' => (string)($c['name'] ?? $code),
                        'prefix' => '',
                        'currency' => '',
                        'flag_url' => '',
                        'emoji' => bc_intl_airtime_flag_emoji($code),
                    ];
                }
            } else {
                $err = $res['json']['errors'][0]['message'] ?? $res['error'] ?: 'Failed to load DT One countries';
            }
        } elseif ($provider === 'sochitel') {
            $res = bc_intl_sochitel_call($cfg, 'getCountries');
            if ($res['ok'] && is_array($res['result'])) {
                foreach ($res['result'] as $k => $c) {
                    $code = strtoupper(trim((string)($c['id'] ?? $c['iso'] ?? $k)));
                    if (strlen($code) !== 2) continue;
                    $countries[] = [
                        'code' => $code,
                        'name' => (string)($c['name'] ?? $code),
                        'prefix' => ltrim((string)($c['prefix'] ?? $c['prefixes'][0] ?? ''), '+'),
                        'currency' => (string)($c['currency'] ?? ''),
                        'flag_url' => '',
                        'emoji' => bc_intl_airtime_flag_emoji($code),
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load Sochitel countries';
            }
        } elseif ($provider === 'zendit') {
            $res = bc_intl_airtime_http('GET', 'https://api.zendit.io/v1/topups/offers?_limit=100&_offset=0', [
                'Authorization: Bearer ' . $cfg['api_key'],
                'Accept: application/json',
            ]);
            if ($res['ok']) {
                $dir = bc_intl_airtime_iso_directory();
                $by_code = [];
                foreach ($dir as $d) {
                    $d['emoji'] = bc_intl_airtime_flag_emoji($d['code']);
                    $d['flag_url'] = '';
                    $by_code[$d['code']] = $d;
                }
                foreach (($res['json']['list'] ?? []) as $offer) {
                    $code = strtoupper(trim((string)($offer['country'] ?? '')));
                    if ($code !== '' && !isset($by_code[$code])) {
                        $by_code[$code] = [
                            'code' => $code,
                            'name' => $code,
                            'prefix' => '',
                            'currency' => (string)($offer['send']['currency'] ?? 'USD'),
                            'flag_url' => '',
                            'emoji' => bc_intl_airtime_flag_emoji($code),
                        ];
                    }
                }
                $countries = array_values($by_code);
            } else {
                $err = $res['json']['message'] ?? $res['error'] ?: 'Failed to authenticate Zendit API key';
            }
        } elseif ($provider === 'phaze') {
            $base = trim((string)($cfg['base_url'] ?? ''));
            if ($base === '') {
                $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.api.phaze.io' : 'https://api.phaze.io';
            }
            $res = bc_intl_airtime_http('GET', rtrim($base, '/') . '/v1/airtime/countries', [
                'API-Key: ' . $cfg['api_key'],
                'API-Secret: ' . $cfg['api_secret'],
                'Accept: application/json',
            ]);
            $items = $res['json']['countries'] ?? $res['json']['data'] ?? $res['json'] ?? [];
            if ($res['ok'] && is_array($items) && count($items) > 0) {
                foreach ($items as $c) {
                    if (!is_array($c)) continue;
                    $code = strtoupper(trim((string)($c['iso'] ?? $c['code'] ?? $c['countryCode'] ?? '')));
                    if ($code === '') continue;
                    $countries[] = [
                        'code' => $code,
                        'name' => (string)($c['name'] ?? $code),
                        'prefix' => ltrim((string)($c['callingCode'] ?? $c['prefix'] ?? ''), '+'),
                        'currency' => (string)($c['currency'] ?? ''),
                        'flag_url' => (string)($c['flag'] ?? ''),
                        'emoji' => bc_intl_airtime_flag_emoji($code),
                    ];
                }
            } else {
                $err = $res['json']['message'] ?? $res['error'] ?: 'Failed to load Phaze countries';
            }
        } elseif ($provider === 'dgv7') {
            $res = bc_intl_airtime_dgv7_call($cfg, ['action' => 'countries']);
            $items = $res['json']['countries'] ?? [];
            if ($res['ok'] && is_array($items) && count($items) > 0) {
                $countries = $items;
            } else {
                $err = $res['error'] ?: 'Failed to load countries from parent DGV7 vendor';
            }
        }

        if (count($countries) > 0) {
            usort($countries, function ($a, $b) {
                return strcmp((string)$a['name'], (string)$b['name']);
            });
            $out = ['ok' => true, 'configured' => true, 'provider' => $provider, 'countries' => $countries, 'error' => ''];
            bc_intl_airtime_cache_set($cache_key, $out);
            return $out;
        }

        return ['ok' => false, 'configured' => true, 'provider' => $provider, 'countries' => [], 'error' => $err ?: 'No countries returned by provider.'];
    }
}

if (!function_exists('bc_intl_airtime_fetch_operators')) {
    function bc_intl_airtime_fetch_operators($connection_server, int $vendor_id, string $country_code, ?string $provider_override = null, bool $bypass_installed = false): array
    {
        $provider = $provider_override ?: bc_intl_airtime_active_provider($connection_server, $vendor_id);
        $cfg = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $provider);
        $country_code = strtoupper(trim($country_code));
        if ($country_code === '' || !bc_intl_airtime_provider_is_configured($cfg)) {
            return ['ok' => false, 'provider' => $provider, 'operators' => [], 'error' => 'Missing country or provider credentials.'];
        }

        if (!$bypass_installed) {
            $inst = bc_intl_airtime_get_installed_catalog($connection_server, $vendor_id, $provider);
            if (!empty($inst['installed']) && !empty($inst['operators'][$country_code])) {
                return [
                    'ok' => true,
                    'provider' => $provider,
                    'country' => $country_code,
                    'operators' => $inst['operators'][$country_code],
                    'installed' => true,
                    'error' => '',
                ];
            }
        }

        $cache_key = "ops_{$vendor_id}_{$provider}_{$cfg['mode']}_{$country_code}_" . substr(md5((string)$cfg['api_key'] . '|' . ($cfg['base_url'] ?? '')), 0, 8);
        $cached = bc_intl_airtime_cache_get($cache_key, 600);
        if (is_array($cached) && !empty($cached['operators'])) {
            return $cached;
        }

        $operators = [];
        $product_types = [];
        $err = '';

        if ($provider === 'vtpass') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.vtpass.com/api' : 'https://vtpass.com/api';
            $headers = bc_intl_vtpass_headers($cfg, false);
            $pt_res = bc_intl_airtime_http('GET', $base . '/get-international-airtime-product-types?code=' . urlencode($country_code), $headers);
            $pts = $pt_res['json']['content'] ?? [];
            if ($pt_res['ok'] && is_array($pts)) {
                foreach ($pts as $pt) {
                    $ptid = (string)($pt['product_type_id'] ?? '');
                    $ptname = (string)($pt['name'] ?? '');
                    if ($ptid === '') continue;
                    $product_types[] = ['id' => $ptid, 'name' => $ptname];
                    // Prioritize Mobile Top-up / Airtime first, also allow others
                    $op_res = bc_intl_airtime_http('GET', $base . '/get-international-airtime-operators?code=' . urlencode($country_code) . '&product_type_id=' . urlencode($ptid), $headers);
                    $ops = $op_res['json']['content'] ?? [];
                    if ($op_res['ok'] && is_array($ops)) {
                        foreach ($ops as $op) {
                            $oid = (string)($op['operator_id'] ?? '');
                            if ($oid === '') continue;
                            $operators[] = [
                                'id' => $oid . ':' . $ptid,
                                'operator_id' => $oid,
                                'product_type_id' => $ptid,
                                'product_type_name' => $ptname,
                                'name' => (string)($op['name'] ?? $oid) . (stripos($ptname, 'top') === false && count($pts) > 1 ? ' (' . $ptname . ')' : ''),
                                'logo' => (string)($op['operator_image'] ?? ''),
                                'live_commission_pct' => null,
                            ];
                        }
                    }
                }
            } else {
                $err = $pt_res['json']['response_description'] ?? $pt_res['error'] ?: 'Failed to load VTPass product types';
            }
        } elseif ($provider === 'reloadly') {
            $auth = bc_intl_reloadly_token($connection_server, $vendor_id, $cfg);
            if (!$auth['ok']) {
                $err = $auth['error'];
            } else {
                $res = bc_intl_airtime_http('GET', $auth['base_url'] . '/operators/countries/' . urlencode($country_code) . '?includeBundles=true&includeData=true&includePin=true', [
                    'Authorization: Bearer ' . $auth['token'],
                    'Accept: application/com.reloadly.topups-v1+json',
                ]);
                if ($res['ok'] && is_array($res['json'])) {
                    foreach ($res['json'] as $op) {
                        $oid = (string)($op['operatorId'] ?? '');
                        if ($oid === '') continue;
                        $logos = $op['logoUrls'] ?? [];
                        $comm = isset($op['internationalDiscount']) ? (float)$op['internationalDiscount'] : (isset($op['commission']) ? (float)$op['commission'] : null);
                        $operators[] = [
                            'id' => $oid,
                            'operator_id' => $oid,
                            'product_type_id' => 'airtime',
                            'product_type_name' => 'Mobile Top-Up',
                            'name' => (string)($op['name'] ?? $oid),
                            'logo' => (string)($logos[0] ?? ''),
                            'live_commission_pct' => $comm,
                            'raw_operator' => $op,
                        ];
                    }
                } else {
                    $err = $res['json']['message'] ?? $res['error'] ?: 'Failed to load Reloadly operators';
                }
            }
        } elseif ($provider === 'dingconnect') {
            $res = bc_intl_airtime_http('GET', 'https://api.dingconnect.com/api/V1/GetProviders?countryIsos=' . urlencode($country_code), [
                'api_key: ' . $cfg['api_key'],
                'Accept: application/json',
            ]);
            $items = $res['json']['Items'] ?? [];
            if ($res['ok'] && is_array($items)) {
                foreach ($items as $op) {
                    $oid = (string)($op['ProviderCode'] ?? '');
                    if ($oid === '') continue;
                    $operators[] = [
                        'id' => $oid,
                        'operator_id' => $oid,
                        'product_type_id' => 'airtime',
                        'product_type_name' => 'Mobile Top-Up',
                        'name' => (string)($op['Name'] ?? $oid),
                        'logo' => (string)($op['LogoUrl'] ?? ''),
                        'live_commission_pct' => null,
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load DingConnect operators';
            }
        } elseif ($provider === 'dtone') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://preprod-dvs-api.dtone.com/v1' : 'https://dvs-api.dtone.com/v1';
            $res = bc_intl_airtime_http('GET', $base . '/operators?country_iso_code=' . urlencode($country_code) . '&per_page=100', [
                'Authorization: Basic ' . base64_encode($cfg['api_key'] . ':' . $cfg['api_secret']),
                'Accept: application/json',
            ]);
            if ($res['ok'] && is_array($res['json'])) {
                foreach ($res['json'] as $op) {
                    $oid = (string)($op['id'] ?? '');
                    if ($oid === '') continue;
                    $operators[] = [
                        'id' => $oid,
                        'operator_id' => $oid,
                        'product_type_id' => 'airtime',
                        'product_type_name' => 'Mobile Top-Up',
                        'name' => (string)($op['name'] ?? $oid),
                        'logo' => '',
                        'live_commission_pct' => null,
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load DT One operators';
            }
        } elseif ($provider === 'sochitel') {
            $res = bc_intl_sochitel_call($cfg, 'getOperators', ['country' => $country_code]);
            if ($res['ok'] && is_array($res['result'])) {
                foreach ($res['result'] as $k => $op) {
                    $oid = (string)($op['id'] ?? $k);
                    if ($oid === '') continue;
                    $operators[] = [
                        'id' => $oid,
                        'operator_id' => $oid,
                        'product_type_id' => (string)($op['productType'] ?? 'airtime'),
                        'product_type_name' => 'Mobile Top-Up',
                        'name' => (string)($op['name'] ?? $oid),
                        'logo' => '',
                        'live_commission_pct' => isset($op['discount']) ? (float)$op['discount'] : null,
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load Sochitel operators';
            }
        } elseif ($provider === 'zendit') {
            $res = bc_intl_airtime_http('GET', 'https://api.zendit.io/v1/topups/offers?country=' . urlencode($country_code) . '&_limit=100', [
                'Authorization: Bearer ' . $cfg['api_key'],
                'Accept: application/json',
            ]);
            $offers = $res['json']['list'] ?? [];
            if ($res['ok'] && is_array($offers)) {
                $seen = [];
                foreach ($offers as $offer) {
                    $brand = trim((string)($offer['brand'] ?? ''));
                    if ($brand === '' || isset($seen[$brand])) continue;
                    $seen[$brand] = true;
                    $operators[] = [
                        'id' => $brand,
                        'operator_id' => $brand,
                        'product_type_id' => 'airtime',
                        'product_type_name' => 'Mobile Top-Up',
                        'name' => $brand,
                        'logo' => '',
                        'live_commission_pct' => null,
                    ];
                }
            } else {
                $err = $res['json']['message'] ?? $res['error'] ?: 'Failed to load Zendit operators';
            }
        } elseif ($provider === 'phaze') {
            $base = trim((string)($cfg['base_url'] ?? ''));
            if ($base === '') {
                $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.api.phaze.io' : 'https://api.phaze.io';
            }
            $res = bc_intl_airtime_http('GET', rtrim($base, '/') . '/v1/airtime/operators?country=' . urlencode($country_code), [
                'API-Key: ' . $cfg['api_key'],
                'API-Secret: ' . $cfg['api_secret'],
                'Accept: application/json',
            ]);
            $items = $res['json']['operators'] ?? $res['json']['data'] ?? $res['json'] ?? [];
            if ($res['ok'] && is_array($items)) {
                foreach ($items as $op) {
                    if (!is_array($op)) continue;
                    $oid = (string)($op['id'] ?? $op['operatorId'] ?? '');
                    if ($oid === '') continue;
                    $operators[] = [
                        'id' => $oid,
                        'operator_id' => $oid,
                        'product_type_id' => 'airtime',
                        'product_type_name' => 'Mobile Top-Up',
                        'name' => (string)($op['name'] ?? $oid),
                        'logo' => (string)($op['logo'] ?? ''),
                        'live_commission_pct' => isset($op['discount']) ? (float)$op['discount'] : null,
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load Phaze operators';
            }
        } elseif ($provider === 'dgv7') {
            $res = bc_intl_airtime_dgv7_call($cfg, ['action' => 'operators', 'country' => $country_code]);
            $items = $res['json']['operators'] ?? [];
            if ($res['ok'] && is_array($items)) {
                $operators = $items;
            } else {
                $err = $res['error'] ?: 'Failed to load operators from parent DGV7 vendor';
            }
        }

        if (count($operators) > 0) {
            $out = ['ok' => true, 'provider' => $provider, 'country' => $country_code, 'operators' => $operators, 'error' => ''];
            bc_intl_airtime_cache_set($cache_key, $out);
            return $out;
        }
        return ['ok' => false, 'provider' => $provider, 'country' => $country_code, 'operators' => [], 'error' => $err ?: 'No operators available for this country.'];
    }
}

if (!function_exists('bc_intl_airtime_fetch_operators_bulk')) {
    /**
     * Fetches operators for multiple countries in parallel via curl_multi, honoring per-country cache.
     *
     * @return array<string,array{ok:bool,operators:array,error:string}>
     */
    function bc_intl_airtime_fetch_operators_bulk($connection_server, int $vendor_id, array $country_codes, ?string $provider_override = null): array
    {
        $provider = strtolower(trim($provider_override ?: bc_intl_airtime_active_provider($connection_server, $vendor_id)));
        $cfg = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $provider);
        $results = [];

        $clean_codes = [];
        foreach ($country_codes as $cc) {
            $cc_u = strtoupper(trim((string)$cc));
            if (preg_match('/^[A-Z]{2}$/', $cc_u) === 1 && !isset($clean_codes[$cc_u])) {
                $clean_codes[$cc_u] = $cc_u;
            }
        }
        $codes = array_values($clean_codes);
        if (empty($codes) || !bc_intl_airtime_provider_is_configured($cfg)) {
            foreach ($codes as $cc_u) {
                $results[$cc_u] = ['ok' => false, 'operators' => [], 'error' => 'Missing provider credentials.'];
            }
            return $results;
        }

        $cfg_sig = substr(md5((string)$cfg['api_key'] . '|' . ($cfg['base_url'] ?? '')), 0, 8);
        $uncached = [];
        foreach ($codes as $cc_u) {
            $cache_key = "ops_{$vendor_id}_{$provider}_{$cfg['mode']}_{$cc_u}_{$cfg_sig}";
            $cached = bc_intl_airtime_cache_get($cache_key, 600);
            if (is_array($cached) && !empty($cached['operators'])) {
                $ops = [];
                foreach ($cached['operators'] as $op) {
                    if (!is_array($op)) continue;
                    unset($op['raw_operator']);
                    $ops[] = $op;
                }
                $results[$cc_u] = ['ok' => true, 'operators' => $ops, 'error' => ''];
            } else {
                $uncached[] = $cc_u;
            }
        }
        if (empty($uncached)) {
            return $results;
        }

        if ($provider === 'vtpass') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.vtpass.com/api' : 'https://vtpass.com/api';
            $headers = bc_intl_vtpass_headers($cfg, false);
            $pt_reqs = [];
            foreach ($uncached as $cc_u) {
                $pt_reqs[$cc_u] = [
                    'method' => 'GET',
                    'url' => $base . '/get-international-airtime-product-types?code=' . urlencode($cc_u),
                    'headers' => $headers,
                ];
            }
            $pt_resps = bc_intl_airtime_http_multi($pt_reqs, 10, 12);
            $op_reqs = [];
            $op_meta = [];
            $pt_errs = [];
            foreach ($uncached as $cc_u) {
                $r = $pt_resps[$cc_u] ?? ['ok' => false, 'json' => null, 'error' => 'No response'];
                $pts = $r['json']['content'] ?? [];
                if ($r['ok'] && is_array($pts) && !empty($pts)) {
                    $pt_count = count($pts);
                    foreach ($pts as $pt) {
                        $ptid = (string)($pt['product_type_id'] ?? '');
                        $ptname = (string)($pt['name'] ?? '');
                        if ($ptid === '') continue;
                        $key = $cc_u . '::' . $ptid;
                        $op_reqs[$key] = [
                            'method' => 'GET',
                            'url' => $base . '/get-international-airtime-operators?code=' . urlencode($cc_u) . '&product_type_id=' . urlencode($ptid),
                            'headers' => $headers,
                        ];
                        $op_meta[$key] = ['cc' => $cc_u, 'ptid' => $ptid, 'ptname' => $ptname, 'pt_count' => $pt_count];
                    }
                } else {
                    $pt_errs[$cc_u] = (string)($r['json']['response_description'] ?? $r['error'] ?? 'No product types');
                }
            }
            $op_resps = !empty($op_reqs) ? bc_intl_airtime_http_multi($op_reqs, 10, 16) : [];
            $by_cc = [];
            foreach ($uncached as $cc_u) {
                $by_cc[$cc_u] = [];
            }
            foreach ($op_resps as $key => $r) {
                $meta = $op_meta[$key];
                $cc_u = $meta['cc'];
                $ops = $r['json']['content'] ?? [];
                if ($r['ok'] && is_array($ops)) {
                    foreach ($ops as $op) {
                        $oid = (string)($op['operator_id'] ?? '');
                        if ($oid === '') continue;
                        $by_cc[$cc_u][] = [
                            'id' => $oid . ':' . $meta['ptid'],
                            'operator_id' => $oid,
                            'product_type_id' => $meta['ptid'],
                            'product_type_name' => $meta['ptname'],
                            'name' => (string)($op['name'] ?? $oid) . (stripos($meta['ptname'], 'top') === false && $meta['pt_count'] > 1 ? ' (' . $meta['ptname'] . ')' : ''),
                            'logo' => (string)($op['operator_image'] ?? ''),
                            'live_commission_pct' => null,
                        ];
                    }
                }
            }
            foreach ($uncached as $cc_u) {
                $ops = $by_cc[$cc_u] ?? [];
                if (!empty($ops)) {
                    $cache_key = "ops_{$vendor_id}_{$provider}_{$cfg['mode']}_{$cc_u}_{$cfg_sig}";
                    bc_intl_airtime_cache_set($cache_key, ['ok' => true, 'provider' => $provider, 'country' => $cc_u, 'operators' => $ops, 'error' => '']);
                    $results[$cc_u] = ['ok' => true, 'operators' => $ops, 'error' => ''];
                } else {
                    $results[$cc_u] = ['ok' => false, 'operators' => [], 'error' => $pt_errs[$cc_u] ?? 'No operators available.'];
                }
            }
            return $results;
        }

        if ($provider === 'reloadly') {
            $auth = bc_intl_reloadly_token($connection_server, $vendor_id, $cfg);
            if (!$auth['ok']) {
                foreach ($uncached as $cc_u) {
                    $results[$cc_u] = ['ok' => false, 'operators' => [], 'error' => (string)$auth['error']];
                }
                return $results;
            }
            $reqs = [];
            foreach ($uncached as $cc_u) {
                $reqs[$cc_u] = [
                    'method' => 'GET',
                    'url' => $auth['base_url'] . '/operators/countries/' . urlencode($cc_u) . '?includeBundles=true&includeData=true&includePin=true',
                    'headers' => ['Authorization: Bearer ' . $auth['token'], 'Accept: application/com.reloadly.topups-v1+json'],
                ];
            }
            $resps = bc_intl_airtime_http_multi($reqs, 12, 12);
            foreach ($uncached as $cc_u) {
                $r = $resps[$cc_u] ?? ['ok' => false, 'json' => null, 'error' => 'No response'];
                $ops_full = [];
                $ops_slim = [];
                if ($r['ok'] && is_array($r['json'])) {
                    foreach ($r['json'] as $op) {
                        $oid = (string)($op['operatorId'] ?? '');
                        if ($oid === '') continue;
                        $logos = $op['logoUrls'] ?? [];
                        $comm = isset($op['internationalDiscount']) ? (float)$op['internationalDiscount'] : (isset($op['commission']) ? (float)$op['commission'] : null);
                        $slim = [
                            'id' => $oid,
                            'operator_id' => $oid,
                            'product_type_id' => 'airtime',
                            'product_type_name' => 'Mobile Top-Up',
                            'name' => (string)($op['name'] ?? $oid),
                            'logo' => (string)($logos[0] ?? ''),
                            'live_commission_pct' => $comm,
                        ];
                        $ops_slim[] = $slim;
                        $slim['raw_operator'] = $op;
                        $ops_full[] = $slim;
                    }
                }
                if (!empty($ops_slim)) {
                    $cache_key = "ops_{$vendor_id}_{$provider}_{$cfg['mode']}_{$cc_u}_{$cfg_sig}";
                    bc_intl_airtime_cache_set($cache_key, ['ok' => true, 'provider' => $provider, 'country' => $cc_u, 'operators' => $ops_full, 'error' => '']);
                    $results[$cc_u] = ['ok' => true, 'operators' => $ops_slim, 'error' => ''];
                } else {
                    $results[$cc_u] = ['ok' => false, 'operators' => [], 'error' => (string)($r['json']['message'] ?? $r['error'] ?? 'No operators available.')];
                }
            }
            return $results;
        }

        if (in_array($provider, ['dingconnect', 'dtone', 'zendit', 'phaze'], true)) {
            $reqs = [];
            foreach ($uncached as $cc_u) {
                if ($provider === 'dingconnect') {
                    $reqs[$cc_u] = [
                        'method' => 'GET',
                        'url' => 'https://api.dingconnect.com/api/V1/GetProviders?countryIsos=' . urlencode($cc_u),
                        'headers' => ['api_key: ' . $cfg['api_key'], 'Accept: application/json'],
                    ];
                } elseif ($provider === 'dtone') {
                    $base = ($cfg['mode'] === 'sandbox') ? 'https://preprod-dvs-api.dtone.com/v1' : 'https://dvs-api.dtone.com/v1';
                    $reqs[$cc_u] = [
                        'method' => 'GET',
                        'url' => $base . '/operators?country_iso_code=' . urlencode($cc_u) . '&per_page=100',
                        'headers' => ['Authorization: Basic ' . base64_encode($cfg['api_key'] . ':' . $cfg['api_secret']), 'Accept: application/json'],
                    ];
                } elseif ($provider === 'zendit') {
                    $reqs[$cc_u] = [
                        'method' => 'GET',
                        'url' => 'https://api.zendit.io/v1/topups/offers?country=' . urlencode($cc_u) . '&_limit=100',
                        'headers' => ['Authorization: Bearer ' . $cfg['api_key'], 'Accept: application/json'],
                    ];
                } else {
                    $base = trim((string)($cfg['base_url'] ?? ''));
                    if ($base === '') {
                        $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.api.phaze.io' : 'https://api.phaze.io';
                    }
                    $reqs[$cc_u] = [
                        'method' => 'GET',
                        'url' => rtrim($base, '/') . '/v1/airtime/operators?country=' . urlencode($cc_u),
                        'headers' => ['API-Key: ' . $cfg['api_key'], 'API-Secret: ' . $cfg['api_secret'], 'Accept: application/json'],
                    ];
                }
            }
            $resps = bc_intl_airtime_http_multi($reqs, 12, 12);
            foreach ($uncached as $cc_u) {
                $r = $resps[$cc_u] ?? ['ok' => false, 'json' => null, 'error' => 'No response'];
                $ops = [];
                if ($r['ok'] && is_array($r['json'])) {
                    if ($provider === 'dingconnect') {
                        foreach (($r['json']['Items'] ?? []) as $op) {
                            $oid = (string)($op['ProviderCode'] ?? '');
                            if ($oid === '') continue;
                            $ops[] = ['id' => $oid, 'operator_id' => $oid, 'product_type_id' => 'airtime', 'product_type_name' => 'Mobile Top-Up', 'name' => (string)($op['Name'] ?? $oid), 'logo' => (string)($op['LogoUrl'] ?? ''), 'live_commission_pct' => null];
                        }
                    } elseif ($provider === 'dtone') {
                        foreach ($r['json'] as $op) {
                            $oid = (string)($op['id'] ?? '');
                            if ($oid === '') continue;
                            $ops[] = ['id' => $oid, 'operator_id' => $oid, 'product_type_id' => 'airtime', 'product_type_name' => 'Mobile Top-Up', 'name' => (string)($op['name'] ?? $oid), 'logo' => '', 'live_commission_pct' => null];
                        }
                    } elseif ($provider === 'zendit') {
                        $seen = [];
                        foreach (($r['json']['list'] ?? []) as $offer) {
                            $brand = trim((string)($offer['brand'] ?? ''));
                            if ($brand === '' || isset($seen[$brand])) continue;
                            $seen[$brand] = true;
                            $ops[] = ['id' => $brand, 'operator_id' => $brand, 'product_type_id' => 'airtime', 'product_type_name' => 'Mobile Top-Up', 'name' => $brand, 'logo' => '', 'live_commission_pct' => null];
                        }
                    } else {
                        $items = $r['json']['operators'] ?? $r['json']['data'] ?? $r['json'] ?? [];
                        if (is_array($items)) {
                            foreach ($items as $op) {
                                if (!is_array($op)) continue;
                                $oid = (string)($op['id'] ?? $op['operatorId'] ?? '');
                                if ($oid === '') continue;
                                $ops[] = ['id' => $oid, 'operator_id' => $oid, 'product_type_id' => 'airtime', 'product_type_name' => 'Mobile Top-Up', 'name' => (string)($op['name'] ?? $oid), 'logo' => (string)($op['logo'] ?? ''), 'live_commission_pct' => isset($op['discount']) ? (float)$op['discount'] : null];
                            }
                        }
                    }
                }
                if (!empty($ops)) {
                    $cache_key = "ops_{$vendor_id}_{$provider}_{$cfg['mode']}_{$cc_u}_{$cfg_sig}";
                    bc_intl_airtime_cache_set($cache_key, ['ok' => true, 'provider' => $provider, 'country' => $cc_u, 'operators' => $ops, 'error' => '']);
                    $results[$cc_u] = ['ok' => true, 'operators' => $ops, 'error' => ''];
                } else {
                    $results[$cc_u] = ['ok' => false, 'operators' => [], 'error' => (string)($r['error'] ?? 'No operators available.')];
                }
            }
            return $results;
        }

        foreach ($uncached as $cc_u) {
            $res = bc_intl_airtime_fetch_operators($connection_server, $vendor_id, $cc_u, $provider, true);
            $ops = !empty($res['operators']) && is_array($res['operators']) ? $res['operators'] : [];
            $results[$cc_u] = [
                'ok' => !empty($res['ok']),
                'operators' => $ops,
                'error' => (string)($res['error'] ?? ''),
            ];
        }
        return $results;
    }
}

if (!function_exists('bc_intl_airtime_job_get')) {
    function bc_intl_airtime_job_get($connection_server, int $vendor_id, string $provider): array
    {
        $provider = strtolower(trim($provider));
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $provider === '') {
            return ['exists' => false, 'status' => 'none'];
        }
        $raw = bc_intl_airtime_get_setting($connection_server, $vendor_id, 'intl_airtime_job_' . $provider, '');
        if ($raw === '') {
            return ['exists' => false, 'status' => 'none'];
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            return ['exists' => false, 'status' => 'none'];
        }
        $j['exists'] = true;
        return $j;
    }
}

if (!function_exists('bc_intl_airtime_job_public_view')) {
    function bc_intl_airtime_job_public_view(array $job): array
    {
        $total = max(0, (int)($job['total_countries'] ?? 0));
        $done = max(0, (int)($job['processed_countries'] ?? 0));
        $pct = $total > 0 ? min(100, (int)round(($done / $total) * 100)) : 0;
        return [
            'ok' => true,
            'exists' => !empty($job['exists']) || !empty($job['job_id']),
            'job_id' => (string)($job['job_id'] ?? ''),
            'provider' => (string)($job['provider'] ?? ''),
            'status' => (string)($job['status'] ?? 'none'),
            'total_countries' => $total,
            'processed_countries' => $done,
            'ok_countries' => (int)($job['ok_countries'] ?? 0),
            'operator_count' => (int)($job['operator_count'] ?? 0),
            'pct' => $pct,
            'started_at' => (string)($job['started_at'] ?? ''),
            'updated_at' => (string)($job['updated_at'] ?? ''),
            'installed_at' => (string)($job['installed_at'] ?? ''),
            'last_error' => (string)($job['last_error'] ?? ''),
        ];
    }
}

if (!function_exists('bc_intl_airtime_job_start')) {
    function bc_intl_airtime_job_start($connection_server, int $vendor_id, string $provider, array $countries_in, array $preloaded_ops = []): array
    {
        $providers = bc_intl_airtime_providers();
        $provider = strtolower(trim($provider));
        if (!isset($providers[$provider])) {
            return ['ok' => false, 'error' => 'Invalid provider.'];
        }

        $clean_countries = [];
        foreach ($countries_in as $c) {
            if (!is_array($c)) continue;
            $cc = strtoupper(trim((string)($c['code'] ?? '')));
            if (preg_match('/^[A-Z]{2}$/', $cc) !== 1) continue;
            $clean_countries[$cc] = [
                'code' => $cc,
                'name' => (string)($c['name'] ?? $cc),
                'prefix' => ltrim((string)($c['prefix'] ?? ''), '+'),
                'currency' => (string)($c['currency'] ?? ''),
                'flag_url' => (string)($c['flag_url'] ?? ''),
                'emoji' => (string)($c['emoji'] ?? bc_intl_airtime_flag_emoji($cc)),
            ];
        }
        if (empty($clean_countries)) {
            return ['ok' => false, 'error' => 'Select at least one country to install.'];
        }

        $operators = [];
        $queue = [];
        $op_count = 0;
        foreach ($clean_countries as $cc => $cmeta) {
            if (isset($preloaded_ops[$cc]) && is_array($preloaded_ops[$cc])) {
                $ops_clean = [];
                foreach ($preloaded_ops[$cc] as $op) {
                    if (!is_array($op)) continue;
                    $oid = trim((string)($op['id'] ?? ''));
                    if ($oid === '') continue;
                    $ops_clean[] = [
                        'id' => $oid,
                        'operator_id' => (string)($op['operator_id'] ?? $oid),
                        'product_type_id' => (string)($op['product_type_id'] ?? 'airtime'),
                        'product_type_name' => (string)($op['product_type_name'] ?? 'Mobile Top-Up'),
                        'name' => (string)($op['name'] ?? $oid),
                        'logo' => (string)($op['logo'] ?? ''),
                        'live_commission_pct' => isset($op['live_commission_pct']) && $op['live_commission_pct'] !== null && $op['live_commission_pct'] !== '' ? (float)$op['live_commission_pct'] : null,
                    ];
                }
                if (!empty($ops_clean)) {
                    $operators[$cc] = $ops_clean;
                    $op_count += count($ops_clean);
                }
            } else {
                $queue[] = $cc;
            }
        }

        $total = count($clean_countries);
        $processed = $total - count($queue);
        $job = [
            'exists' => true,
            'job_id' => bin2hex(random_bytes(8)),
            'provider' => $provider,
            'status' => empty($queue) ? 'completed' : 'running',
            'total_countries' => $total,
            'processed_countries' => $processed,
            'ok_countries' => count($operators),
            'operator_count' => $op_count,
            'countries' => $clean_countries,
            'queue' => $queue,
            'operators' => $operators,
            'started_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'updated_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'installed_at' => '',
            'last_error' => '',
        ];

        if (empty($queue)) {
            $save_res = bc_intl_airtime_save_installed_catalog($connection_server, $vendor_id, $provider, array_values($clean_countries), $operators);
            if (empty($save_res['ok'])) {
                return ['ok' => false, 'error' => $save_res['error'] ?? 'Failed to save installed catalog.'];
            }
            $job['installed_at'] = (string)($save_res['installed_at'] ?? '');
            bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_job_' . $provider, json_encode($job));
            return bc_intl_airtime_job_public_view($job);
        }

        if (!bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_job_' . $provider, json_encode($job))) {
            return ['ok' => false, 'error' => 'Failed to create background install job in database.'];
        }

        // Process the first parallel batch immediately so small installs finish in one round-trip
        return bc_intl_airtime_job_step($connection_server, $vendor_id, $provider, 8);
    }
}

if (!function_exists('bc_intl_airtime_job_step')) {
    function bc_intl_airtime_job_step($connection_server, int $vendor_id, string $provider, int $batch_size = 8): array
    {
        $job = bc_intl_airtime_job_get($connection_server, $vendor_id, $provider);
        if (empty($job['exists'])) {
            return ['ok' => false, 'status' => 'none', 'error' => 'No active install job found.'];
        }
        if (($job['status'] ?? '') !== 'running') {
            return bc_intl_airtime_job_public_view($job);
        }

        $queue = is_array($job['queue'] ?? null) ? array_values($job['queue']) : [];
        $batch_size = max(1, min(15, $batch_size));
        $batch = array_splice($queue, 0, $batch_size);

        $operators = is_array($job['operators'] ?? null) ? $job['operators'] : [];
        $ok_countries = (int)($job['ok_countries'] ?? count($operators));
        $op_count = (int)($job['operator_count'] ?? 0);
        $last_err = '';

        if (!empty($batch)) {
            $bulk = bc_intl_airtime_fetch_operators_bulk($connection_server, $vendor_id, $batch, $provider);
            foreach ($batch as $cc) {
                $r = $bulk[$cc] ?? ['ok' => false, 'operators' => [], 'error' => ''];
                if (!empty($r['ok']) && !empty($r['operators'])) {
                    $operators[$cc] = $r['operators'];
                    $ok_countries++;
                    $op_count += count($r['operators']);
                } elseif (!empty($r['error'])) {
                    $last_err = $cc . ': ' . $r['error'];
                }
            }
        }

        $total = max(1, (int)($job['total_countries'] ?? count($job['countries'] ?? [])));
        $done = $total - count($queue);
        $job['queue'] = $queue;
        $job['operators'] = $operators;
        $job['processed_countries'] = $done;
        $job['ok_countries'] = $ok_countries;
        $job['operator_count'] = $op_count;
        $job['updated_at'] = gmdate('Y-m-d H:i:s') . ' UTC';
        if ($last_err !== '') {
            $job['last_error'] = $last_err;
        }

        if (empty($queue)) {
            $save_res = bc_intl_airtime_save_installed_catalog(
                $connection_server,
                $vendor_id,
                $provider,
                array_values($job['countries'] ?? []),
                $operators
            );
            if (!empty($save_res['ok'])) {
                $job['status'] = 'completed';
                $job['installed_at'] = (string)($save_res['installed_at'] ?? '');
            } else {
                $job['status'] = 'error';
                $job['last_error'] = (string)($save_res['error'] ?? 'Failed to finalize catalog save.');
            }
        }

        bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_job_' . $provider, json_encode($job));
        return bc_intl_airtime_job_public_view($job);
    }
}

if (!function_exists('bc_intl_airtime_job_cancel')) {
    function bc_intl_airtime_job_cancel($connection_server, int $vendor_id, string $provider): array
    {
        $job = bc_intl_airtime_job_get($connection_server, $vendor_id, $provider);
        if (!empty($job['exists']) && ($job['status'] ?? '') === 'running') {
            $job['status'] = 'cancelled';
            $job['queue'] = [];
            $job['updated_at'] = gmdate('Y-m-d H:i:s') . ' UTC';
            bc_intl_airtime_set_setting($connection_server, $vendor_id, 'intl_airtime_job_' . $provider, json_encode($job));
        }
        return bc_intl_airtime_job_public_view($job);
    }
}

if (!function_exists('bc_intl_airtime_fetch_products')) {
    /**
     * Fetches normalized fixed packages or flexible range options for an operator,
     * pre-computed with Personal & Business NGN quotes.
     */
    function bc_intl_airtime_fetch_products($connection_server, int $vendor_id, string $country_code, string $operator_key, int $account_level = 1, ?string $provider_override = null): array
    {
        $provider = $provider_override ?: bc_intl_airtime_active_provider($connection_server, $vendor_id);
        $cfg = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $provider);
        $country_code = strtoupper(trim($country_code));
        $usd_ngn = bc_intl_airtime_get_fx_rate($connection_server, $vendor_id);
        $fx_mult = 1.0 + ((float)($cfg['fx_buffer_pct'] ?? 0.0) / 100.0);

        // Parse composite vtpass key operator_id:product_type_id
        $op_parts = explode(':', $operator_key, 2);
        $operator_id = $op_parts[0];
        $product_type_id = $op_parts[1] ?? '1';

        $packages = [];
        $err = '';

        if ($provider === 'vtpass') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.vtpass.com/api' : 'https://vtpass.com/api';
            $url = $base . '/service-variations?serviceID=foreign-airtime&operator_id=' . urlencode($operator_id) . '&product_type_id=' . urlencode($product_type_id);
            $res = bc_intl_airtime_http('GET', $url, bc_intl_vtpass_headers($cfg, false));
            $vars = $res['json']['content']['variations'] ?? [];
            if ($res['ok'] && is_array($vars)) {
                foreach ($vars as $v) {
                    $vcode = (string)($v['variation_code'] ?? '');
                    if ($vcode === '') continue;
                    $fixed = strtolower((string)($v['fixedPrice'] ?? 'Yes')) === 'yes';
                    $rate = (float)($v['variation_rate'] ?? 1);
                    if ($rate <= 0) $rate = 1;
                    $vamt = (float)($v['variation_amount'] ?? 0);
                    $face_ngn = $fixed ? ($vamt > 0 ? round($vamt * ($rate > 1 && $vamt < 500 ? $rate : 1), 2) : 0) : 0;
                    // Note: VTPass returns charged_amount / variation_amount in NGN for fixed NGN packages or unit * variation_rate
                    if ($fixed && isset($v['variation_amount_min']) && $vamt <= 0) {
                        $face_ngn = (float)$v['variation_amount_min'] * $rate;
                    }
                    $quote = bc_intl_airtime_calculate_quote($cfg, $face_ngn > 0 ? $face_ngn : 1000, null, $account_level);
                    $packages[] = [
                        'id' => $vcode,
                        'variation_code' => $vcode,
                        'operator_id' => $operator_id,
                        'product_type_id' => $product_type_id,
                        'name' => (string)($v['name'] ?? $vcode),
                        'type' => $fixed ? 'fixed' : 'range',
                        'send_currency' => 'NGN',
                        'min_send' => (float)($v['variation_amount_min'] ?? 1),
                        'max_send' => (float)($v['variation_amount_max'] ?? 500),
                        'unit_ngn_rate' => $rate,
                        'face_send' => $vamt,
                        'face_ngn' => $face_ngn,
                        'live_commission_pct' => null,
                        'quote' => $quote,
                    ];
                }
            } else {
                $err = $res['json']['response_description'] ?? $res['error'] ?: 'Failed to load VTPass packages';
            }
        } elseif ($provider === 'reloadly') {
            $ops_res = bc_intl_airtime_fetch_operators($connection_server, $vendor_id, $country_code, 'reloadly', true);
            $target = null;
            foreach ($ops_res['operators'] as $op) {
                if ((string)$op['operator_id'] === $operator_id) {
                    $target = $op['raw_operator'] ?? null;
                    break;
                }
            }
            if (!$target) {
                $err = $ops_res['error'] ?: 'Operator details not found';
            } else {
                $comm = isset($target['internationalDiscount']) ? (float)$target['internationalDiscount'] : (isset($target['commission']) ? (float)$target['commission'] : null);
                $denom_type = strtoupper((string)($target['denominationType'] ?? 'RANGE'));
                $fx_rate = (float)($target['fx']['rate'] ?? 0);
                $local_cur = (string)($target['fx']['currencyCode'] ?? '');
                $sender_cur = (string)($target['senderCurrencyCode'] ?? 'USD');
                $fixed_amts = $target['fixedAmounts'] ?? ($target['suggestedAmounts'] ?? []);
                $descs = $target['fixedAmountsDescriptions'] ?? [];

                if ($denom_type === 'FIXED' && is_array($fixed_amts) && count($fixed_amts) > 0) {
                    foreach ($fixed_amts as $amt) {
                        $usd = (float)$amt;
                        if ($usd <= 0) continue;
                        $face_ngn = round($usd * $usd_ngn * $fx_mult, 2);
                        $quote = bc_intl_airtime_calculate_quote($cfg, $face_ngn, $comm, $account_level);
                        $key_str = (string)$amt;
                        $desc = $descs[$key_str] ?? '';
                        $est_local = $fx_rate > 0 ? (' ≈ ' . number_format($usd * $fx_rate, 2) . ' ' . $local_cur) : '';
                        $packages[] = [
                            'id' => 'fixed_' . $key_str,
                            'variation_code' => $key_str,
                            'operator_id' => $operator_id,
                            'product_type_id' => 'airtime',
                            'name' => $sender_cur . ' ' . number_format($usd, 2) . $est_local . ($desc ? ' — ' . $desc : ''),
                            'type' => 'fixed',
                            'send_currency' => $sender_cur,
                            'local_currency' => $local_cur,
                            'local_fx_rate' => $fx_rate,
                            'face_send' => $usd,
                            'face_ngn' => $face_ngn,
                            'live_commission_pct' => $comm,
                            'quote' => $quote,
                        ];
                    }
                } else {
                    $min_usd = max(0.5, (float)($target['minAmount'] ?? 1.0));
                    $max_usd = max($min_usd, (float)($target['maxAmount'] ?? 100.0));
                    $sugg = $target['suggestedAmounts'] ?? [2, 5, 10, 20, 50];
                    $sample_ngn = round($min_usd * $usd_ngn * $fx_mult, 2);
                    $packages[] = [
                        'id' => 'range_' . $operator_id,
                        'variation_code' => 'RANGE',
                        'operator_id' => $operator_id,
                        'product_type_id' => 'airtime',
                        'name' => 'Custom Top-Up (' . $sender_cur . ' ' . number_format($min_usd, 2) . ' – ' . number_format($max_usd, 2) . ')',
                        'type' => 'range',
                        'send_currency' => $sender_cur,
                        'local_currency' => $local_cur,
                        'local_fx_rate' => $fx_rate,
                        'min_send' => $min_usd,
                        'max_send' => $max_usd,
                        'unit_ngn_rate' => round($usd_ngn * $fx_mult, 2),
                        'suggested_amounts' => array_values(array_filter(array_map('floatval', (array)$sugg), function ($v) use ($min_usd, $max_usd) {
                            return $v >= $min_usd && $v <= $max_usd;
                        })),
                        'face_send' => $min_usd,
                        'face_ngn' => $sample_ngn,
                        'live_commission_pct' => $comm,
                        'quote' => bc_intl_airtime_calculate_quote($cfg, $sample_ngn, $comm, $account_level),
                    ];
                }
            }
        } elseif ($provider === 'dingconnect') {
            $res = bc_intl_airtime_http('GET', 'https://api.dingconnect.com/api/V1/GetProducts?countryIsos=' . urlencode($country_code) . '&providerCodes=' . urlencode($operator_id), [
                'api_key: ' . $cfg['api_key'],
                'Accept: application/json',
            ]);
            $items = $res['json']['Items'] ?? [];
            if ($res['ok'] && is_array($items)) {
                foreach ($items as $p) {
                    $sku = (string)($p['SkuCode'] ?? '');
                    if ($sku === '') continue;
                    $min_usd = (float)($p['Minimum']['SendValue'] ?? 0);
                    $max_usd = (float)($p['Maximum']['SendValue'] ?? 0);
                    $send_cur = (string)($p['Minimum']['SendCurrencyIso'] ?? 'USD');
                    $comm = isset($p['CommissionRate']) ? (float)$p['CommissionRate'] * 100.0 : null;
                    if ($comm !== null && $comm <= 0) $comm = null;
                    $is_fixed = abs($max_usd - $min_usd) < 0.001;
                    $face_ngn = round(max(1.0, $min_usd) * $usd_ngn * $fx_mult, 2);
                    $packages[] = [
                        'id' => $sku,
                        'variation_code' => $sku,
                        'operator_id' => $operator_id,
                        'product_type_id' => 'airtime',
                        'name' => (string)($p['DefaultDisplayText'] ?? $sku),
                        'type' => $is_fixed ? 'fixed' : 'range',
                        'send_currency' => $send_cur,
                        'local_currency' => (string)($p['Minimum']['ReceiveCurrencyIso'] ?? ''),
                        'min_send' => $min_usd,
                        'max_send' => $max_usd,
                        'unit_ngn_rate' => round($usd_ngn * $fx_mult, 2),
                        'face_send' => $min_usd,
                        'face_ngn' => $face_ngn,
                        'live_commission_pct' => $comm,
                        'quote' => bc_intl_airtime_calculate_quote($cfg, $face_ngn, $comm, $account_level),
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load DingConnect products';
            }
        } elseif ($provider === 'dtone') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://preprod-dvs-api.dtone.com/v1' : 'https://dvs-api.dtone.com/v1';
            $res = bc_intl_airtime_http('GET', $base . '/products?country_iso_code=' . urlencode($country_code) . '&operator_id=' . urlencode($operator_id) . '&per_page=100', [
                'Authorization: Basic ' . base64_encode($cfg['api_key'] . ':' . $cfg['api_secret']),
                'Accept: application/json',
            ]);
            if ($res['ok'] && is_array($res['json'])) {
                foreach ($res['json'] as $p) {
                    $pid = (string)($p['id'] ?? '');
                    if ($pid === '') continue;
                    $retail = (float)($p['prices']['retail']['amount'] ?? $p['source']['amount'] ?? 0);
                    $wholesale = (float)($p['prices']['wholesale']['amount'] ?? 0);
                    $comm = ($retail > 0 && $wholesale > 0 && $retail >= $wholesale)
                        ? round((($retail - $wholesale) / $retail) * 100.0, 2)
                        : null;
                    $face_usd = $retail > 0 ? $retail : ($wholesale > 0 ? $wholesale : 1.0);
                    $face_ngn = round($face_usd * $usd_ngn * $fx_mult, 2);
                    $packages[] = [
                        'id' => $pid,
                        'variation_code' => $pid,
                        'operator_id' => $operator_id,
                        'product_type_id' => 'airtime',
                        'name' => (string)($p['name'] ?? $pid),
                        'type' => 'fixed',
                        'send_currency' => (string)($p['prices']['retail']['unit'] ?? 'USD'),
                        'face_send' => $face_usd,
                        'face_ngn' => $face_ngn,
                        'live_commission_pct' => $comm,
                        'quote' => bc_intl_airtime_calculate_quote($cfg, $face_ngn, $comm, $account_level),
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load DT One products';
            }
        } elseif ($provider === 'sochitel') {
            $res = bc_intl_sochitel_call($cfg, 'getProducts', ['operator' => $operator_id]);
            if ($res['ok'] && is_array($res['result'])) {
                $prods = $res['result']['products'] ?? $res['result'];
                foreach ((array)$prods as $p) {
                    if (!is_array($p)) continue;
                    $pid = (string)($p['id'] ?? '');
                    if ($pid === '') continue;
                    $price = (float)($p['price']['operator'] ?? $p['price']['user'] ?? 0);
                    $is_range = (($p['priceType'] ?? '') === 'range') || $price <= 0;
                    $mult = (($cfg['settlement'] ?? 'USD') === 'NGN') ? 1.0 : ($usd_ngn * $fx_mult);
                    $face_ngn = round(max(1.0, $price) * $mult, 2);
                    $packages[] = [
                        'id' => $pid,
                        'variation_code' => $pid,
                        'operator_id' => $operator_id,
                        'product_type_id' => 'airtime',
                        'name' => (string)($p['name'] ?? $pid),
                        'type' => $is_range ? 'range' : 'fixed',
                        'send_currency' => $cfg['settlement'] ?? 'USD',
                        'min_send' => (float)($p['price']['min'] ?? 1),
                        'max_send' => (float)($p['price']['max'] ?? 100),
                        'unit_ngn_rate' => round($mult, 2),
                        'face_send' => $price,
                        'face_ngn' => $face_ngn,
                        'live_commission_pct' => isset($p['discount']) ? (float)$p['discount'] : null,
                        'quote' => bc_intl_airtime_calculate_quote($cfg, $face_ngn, isset($p['discount']) ? (float)$p['discount'] : null, $account_level),
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load Sochitel products';
            }
        } elseif ($provider === 'zendit') {
            $res = bc_intl_airtime_http('GET', 'https://api.zendit.io/v1/topups/offers?country=' . urlencode($country_code) . '&_limit=100', [
                'Authorization: Bearer ' . $cfg['api_key'],
                'Accept: application/json',
            ]);
            $offers = $res['json']['list'] ?? [];
            if ($res['ok'] && is_array($offers)) {
                foreach ($offers as $o) {
                    if (strcasecmp((string)($o['brand'] ?? ''), $operator_id) !== 0) continue;
                    $oid = (string)($o['offerId'] ?? '');
                    if ($oid === '') continue;
                    $ptype = strtoupper((string)($o['priceType'] ?? 'FIXED'));
                    $price_fixed = (float)($o['price']['fixed'] ?? 0) / 100.0;
                    $price_min = (float)($o['price']['min'] ?? 100) / 100.0;
                    $price_max = (float)($o['price']['max'] ?? 10000) / 100.0;
                    $cost_fixed = (float)($o['cost']['fixed'] ?? 0) / 100.0;
                    $comm = ($price_fixed > 0 && $cost_fixed > 0 && $price_fixed >= $cost_fixed)
                        ? round((($price_fixed - $cost_fixed) / $price_fixed) * 100.0, 2)
                        : null;
                    $face_usd = $ptype === 'FIXED' ? max(0.5, $price_fixed) : max(0.5, $price_min);
                    $face_ngn = round($face_usd * $usd_ngn * $fx_mult, 2);
                    $packages[] = [
                        'id' => $oid,
                        'variation_code' => $oid,
                        'operator_id' => $operator_id,
                        'product_type_id' => 'airtime',
                        'name' => (string)($o['shortNotes'] ?? $o['brand'] ?? $oid) . ($ptype === 'FIXED' ? ' ($' . number_format($face_usd, 2) . ')' : ' (Custom)'),
                        'type' => $ptype === 'FIXED' ? 'fixed' : 'range',
                        'send_currency' => (string)($o['price']['currency'] ?? 'USD'),
                        'min_send' => $price_min,
                        'max_send' => $price_max,
                        'unit_ngn_rate' => round($usd_ngn * $fx_mult, 2),
                        'face_send' => $face_usd,
                        'face_ngn' => $face_ngn,
                        'live_commission_pct' => $comm,
                        'quote' => bc_intl_airtime_calculate_quote($cfg, $face_ngn, $comm, $account_level),
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load Zendit offers';
            }
        } elseif ($provider === 'phaze') {
            $base = trim((string)($cfg['base_url'] ?? ''));
            if ($base === '') {
                $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.api.phaze.io' : 'https://api.phaze.io';
            }
            $res = bc_intl_airtime_http('GET', rtrim($base, '/') . '/v1/airtime/products?country=' . urlencode($country_code) . '&operatorId=' . urlencode($operator_id), [
                'API-Key: ' . $cfg['api_key'],
                'API-Secret: ' . $cfg['api_secret'],
                'Accept: application/json',
            ]);
            $items = $res['json']['products'] ?? $res['json']['data'] ?? $res['json'] ?? [];
            if ($res['ok'] && is_array($items)) {
                foreach ($items as $p) {
                    if (!is_array($p)) continue;
                    $pid = (string)($p['id'] ?? $p['productId'] ?? '');
                    if ($pid === '') continue;
                    $usd = (float)($p['price'] ?? $p['amount'] ?? 0);
                    $is_range = ($usd <= 0) || !empty($p['isVariable']);
                    $face_ngn = round(max(1.0, $usd) * $usd_ngn * $fx_mult, 2);
                    $packages[] = [
                        'id' => $pid,
                        'variation_code' => $pid,
                        'operator_id' => $operator_id,
                        'product_type_id' => 'airtime',
                        'name' => (string)($p['name'] ?? $pid),
                        'type' => $is_range ? 'range' : 'fixed',
                        'send_currency' => 'USD',
                        'min_send' => (float)($p['minAmount'] ?? 1),
                        'max_send' => (float)($p['maxAmount'] ?? 100),
                        'unit_ngn_rate' => round($usd_ngn * $fx_mult, 2),
                        'face_send' => $usd,
                        'face_ngn' => $face_ngn,
                        'live_commission_pct' => isset($p['discount']) ? (float)$p['discount'] : null,
                        'quote' => bc_intl_airtime_calculate_quote($cfg, $face_ngn, isset($p['discount']) ? (float)$p['discount'] : null, $account_level),
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load Phaze products';
            }
        } elseif ($provider === 'dgv7') {
            $res = bc_intl_airtime_dgv7_call($cfg, [
                'action' => 'products',
                'country' => $country_code,
                'operator' => $operator_key,
            ]);
            $items = $res['json']['packages'] ?? [];
            if ($res['ok'] && is_array($items)) {
                foreach ($items as $p) {
                    if (!is_array($p)) continue;
                    $vcode = (string)($p['variation_code'] ?? $p['id'] ?? '');
                    if ($vcode === '') continue;
                    // Parent vendor's user_ngn is this child vendor's wholesale NGN cost.
                    $parent_user_ngn = (float)($p['quote']['user_ngn'] ?? $p['face_ngn'] ?? 0);
                    $parent_face_ngn = (float)($p['face_ngn'] ?? $parent_user_ngn);
                    $parent_disc_pct = (float)($p['quote']['user_discount_pct'] ?? 0);
                    $type = ($p['type'] ?? 'fixed') === 'range' ? 'range' : 'fixed';
                    $unit_rate = (float)($p['unit_ngn_rate'] ?? 1.0);
                    if ($type === 'range' && $parent_face_ngn > 0 && $parent_user_ngn > 0) {
                        $unit_rate = round($unit_rate * ($parent_user_ngn / $parent_face_ngn), 4);
                    }
                    $face_ngn = $parent_user_ngn > 0 ? $parent_user_ngn : $parent_face_ngn;
                    $packages[] = [
                        'id' => (string)($p['id'] ?? $vcode),
                        'variation_code' => $vcode,
                        'operator_id' => (string)($p['operator_id'] ?? $operator_id),
                        'operator_key' => $operator_key,
                        'product_type_id' => (string)($p['product_type_id'] ?? $product_type_id),
                        'name' => (string)($p['name'] ?? $vcode),
                        'type' => $type,
                        'send_currency' => (string)($p['send_currency'] ?? 'USD'),
                        'local_currency' => (string)($p['local_currency'] ?? ''),
                        'local_fx_rate' => (float)($p['local_fx_rate'] ?? 0),
                        'min_send' => (float)($p['min_send'] ?? 1),
                        'max_send' => (float)($p['max_send'] ?? 500),
                        'unit_ngn_rate' => $unit_rate,
                        'suggested_amounts' => $p['suggested_amounts'] ?? [],
                        'face_send' => (float)($p['face_send'] ?? 0),
                        'face_ngn' => $face_ngn,
                        'live_commission_pct' => null,
                        'quote' => bc_intl_airtime_calculate_quote($cfg, $face_ngn, null, $account_level),
                    ];
                }
            } else {
                $err = $res['error'] ?: 'Failed to load packages from parent DGV7 vendor';
            }
        }

        return [
            'ok' => count($packages) > 0,
            'provider' => $provider,
            'country' => $country_code,
            'operator_key' => $operator_key,
            'usd_ngn_rate' => $usd_ngn,
            'packages' => $packages,
            'error' => count($packages) > 0 ? '' : ($err ?: 'No packages returned for this operator.'),
        ];
    }
}

// ---------------------------------------------------------------------------
// Purchase Execution Adapter (All 7 Providers)
// ---------------------------------------------------------------------------

if (!function_exists('bc_intl_airtime_purchase')) {
    /**
     * Executes an international airtime purchase against the active provider.
     * Returns: ['status' => 'successful'|'pending'|'failed', 'reference' => ..., 'description' => ...]
     */
    function bc_intl_airtime_purchase($connection_server, int $vendor_id, array $order): array
    {
        $provider = strtolower(trim((string)($order['provider'] ?? bc_intl_airtime_active_provider($connection_server, $vendor_id))));
        $cfg = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $provider);
        if (!bc_intl_airtime_provider_is_configured($cfg)) {
            return ['status' => 'failed', 'reference' => '', 'description' => 'International airtime provider credentials are not configured.'];
        }

        $phone = preg_replace('/[^0-9]/', '', (string)($order['phone'] ?? ''));
        $country = strtoupper(trim((string)($order['country'] ?? '')));
        $operator_id = trim((string)($order['operator_id'] ?? ''));
        $product_type_id = trim((string)($order['product_type_id'] ?? '1'));
        $variation_code = trim((string)($order['variation_code'] ?? ''));
        $send_amount = (float)($order['send_amount'] ?? 0);
        $client_ref = (string)($order['reference'] ?? ('IA' . date('YmdHis') . rand(100, 999)));
        $email = trim((string)($order['email'] ?? 'support@example.com'));

        if ($provider === 'vtpass') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.vtpass.com/api' : 'https://vtpass.com/api';
            $req_id = date('YmdHi') . substr(preg_replace('/[^a-zA-Z0-9]/', '', $client_ref), 0, 14);
            $payload = [
                'request_id' => $req_id,
                'serviceID' => 'foreign-airtime',
                'billersCode' => $phone,
                'variation_code' => $variation_code,
                'amount' => $send_amount > 0 ? $send_amount : '',
                'phone' => $phone,
                'operator_id' => $operator_id,
                'country_code' => $country,
                'product_type_id' => $product_type_id,
                'email' => $email,
            ];
            $res = bc_intl_airtime_http('POST', $base . '/pay', bc_intl_vtpass_headers($cfg, true), $payload, 45);
            $j = $res['json'] ?? [];
            $code = (string)($j['code'] ?? '');
            $tx_status = strtolower((string)($j['content']['transactions']['status'] ?? ''));
            $tx_id = (string)($j['content']['transactions']['transactionId'] ?? $j['requestId'] ?? $req_id);
            if ($code === '000' && in_array($tx_status, ['delivered', 'successful', 'success'], true)) {
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => 'Global airtime delivered (' . $tx_id . ')'];
            }
            if ($code === '000' || $code === '099' || $tx_status === 'pending' || $tx_status === 'initiated') {
                return ['status' => 'pending', 'reference' => $tx_id, 'description' => (string)($j['response_description'] ?? 'Transaction pending confirmation')];
            }
            return ['status' => 'failed', 'reference' => $tx_id, 'description' => (string)($j['response_description'] ?? $res['error'] ?: 'VTPass foreign airtime failed')];
        }

        if ($provider === 'reloadly') {
            $auth = bc_intl_reloadly_token($connection_server, $vendor_id, $cfg);
            if (!$auth['ok']) {
                return ['status' => 'failed', 'reference' => '', 'description' => $auth['error']];
            }
            $payload = [
                'operatorId' => (int)$operator_id,
                'amount' => $send_amount,
                'useLocalAmount' => false,
                'customIdentifier' => $client_ref,
                'recipientPhone' => [
                    'countryCode' => $country,
                    'number' => $phone,
                ],
            ];
            $res = bc_intl_airtime_http('POST', $auth['base_url'] . '/topups', [
                'Authorization: Bearer ' . $auth['token'],
                'Accept: application/com.reloadly.topups-v1+json',
                'Content-Type: application/json',
            ], $payload, 45);
            $j = $res['json'] ?? [];
            $st = strtoupper((string)($j['status'] ?? ''));
            $tx_id = (string)($j['transactionId'] ?? $client_ref);
            if ($res['ok'] && ($st === 'SUCCESSFUL' || $st === '')) {
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => 'Reloadly top-up delivered (' . $tx_id . ')'];
            }
            if ($st === 'PENDING' || $st === 'PROCESSING') {
                return ['status' => 'pending', 'reference' => $tx_id, 'description' => 'Reloadly top-up processing (' . $tx_id . ')'];
            }
            return ['status' => 'failed', 'reference' => $tx_id, 'description' => (string)($j['message'] ?? $res['error'] ?: 'Reloadly top-up failed')];
        }

        if ($provider === 'dingconnect') {
            $payload = [
                'SkuCode' => $variation_code,
                'SendValue' => $send_amount,
                'AccountNumber' => $phone,
                'DistributorRef' => $client_ref,
                'ValidateOnly' => false,
            ];
            $res = bc_intl_airtime_http('POST', 'https://api.dingconnect.com/api/V1/SendTransfer', [
                'api_key: ' . $cfg['api_key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ], $payload, 45);
            $j = $res['json'] ?? [];
            $tr = $j['TransferRecord'] ?? [];
            $state = strtoupper((string)($tr['ProcessingState'] ?? ''));
            $tx_id = (string)($tr['TransferId']['TransferRef'] ?? $client_ref);
            if ($res['ok'] && $state === 'COMPLETE') {
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => 'DingConnect top-up completed (' . $tx_id . ')'];
            }
            if (in_array($state, ['SUBMITTED', 'PROCESSING'], true)) {
                return ['status' => 'pending', 'reference' => $tx_id, 'description' => 'DingConnect top-up processing (' . $tx_id . ')'];
            }
            return ['status' => 'failed', 'reference' => $tx_id, 'description' => (string)($j['ErrorCodes'][0]['Context'] ?? $j['ErrorCodes'][0]['Code'] ?? $res['error'] ?: 'DingConnect transfer failed')];
        }

        if ($provider === 'dtone') {
            $base = ($cfg['mode'] === 'sandbox') ? 'https://preprod-dvs-api.dtone.com/v1' : 'https://dvs-api.dtone.com/v1';
            $payload = [
                'external_id' => $client_ref,
                'product_id' => (int)$variation_code,
                'credit_party_identifier' => ['mobile_number' => '+' . $phone],
                'auto_confirm' => true,
            ];
            $res = bc_intl_airtime_http('POST', $base . '/sync/transactions', [
                'Authorization: Basic ' . base64_encode($cfg['api_key'] . ':' . $cfg['api_secret']),
                'Content-Type: application/json',
                'Accept: application/json',
            ], $payload, 45);
            $j = $res['json'] ?? [];
            $st = strtoupper((string)($j['status']['class']['message'] ?? $j['status']['message'] ?? ''));
            $tx_id = (string)($j['id'] ?? $client_ref);
            if ($res['ok'] && strpos($st, 'COMPLETED') !== false) {
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => 'DT One top-up delivered (' . $tx_id . ')'];
            }
            if ($res['ok'] || strpos($st, 'SUBMITTED') !== false || strpos($st, 'CREATED') !== false) {
                return ['status' => 'pending', 'reference' => $tx_id, 'description' => 'DT One transaction submitted (' . $tx_id . ')'];
            }
            return ['status' => 'failed', 'reference' => $tx_id, 'description' => (string)($j['errors'][0]['message'] ?? $res['error'] ?: 'DT One transaction failed')];
        }

        if ($provider === 'sochitel') {
            $res = bc_intl_sochitel_call($cfg, 'execTransaction', [
                'operator' => (int)$operator_id,
                'productId' => (int)$variation_code,
                'msisdn' => $phone,
                'amount' => $send_amount,
                'userReference' => $client_ref,
            ]);
            if ($res['ok']) {
                $tx_id = (string)($res['result']['id'] ?? $client_ref);
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => 'Sochitel top-up completed (' . $tx_id . ')'];
            }
            return ['status' => 'failed', 'reference' => $client_ref, 'description' => (string)($res['error'] ?: 'Sochitel transaction failed')];
        }

        if ($provider === 'zendit') {
            $payload = [
                'transactionId' => $client_ref,
                'offerId' => $variation_code,
                'recipientPhoneNumber' => '+' . $phone,
            ];
            if ($send_amount > 0) {
                $payload['value'] = ['type' => 'PRICE', 'amount' => (int)round($send_amount * 100)];
            }
            $res = bc_intl_airtime_http('POST', 'https://api.zendit.io/v1/topups/purchases', [
                'Authorization: Bearer ' . $cfg['api_key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ], $payload, 45);
            $j = $res['json'] ?? [];
            $st = strtoupper((string)($j['status'] ?? ''));
            $tx_id = (string)($j['transactionId'] ?? $client_ref);
            if ($res['ok'] && in_array($st, ['DONE', 'COMPLETED', 'SUCCESS'], true)) {
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => 'Zendit top-up delivered (' . $tx_id . ')'];
            }
            if ($res['ok'] || in_array($st, ['ACCEPTED', 'PENDING', 'IN_PROGRESS'], true)) {
                return ['status' => 'pending', 'reference' => $tx_id, 'description' => 'Zendit top-up processing (' . $tx_id . ')'];
            }
            return ['status' => 'failed', 'reference' => $tx_id, 'description' => (string)($j['message'] ?? $res['error'] ?: 'Zendit top-up failed')];
        }

        if ($provider === 'phaze') {
            $base = trim((string)($cfg['base_url'] ?? ''));
            if ($base === '') {
                $base = ($cfg['mode'] === 'sandbox') ? 'https://sandbox.api.phaze.io' : 'https://api.phaze.io';
            }
            $res = bc_intl_airtime_http('POST', rtrim($base, '/') . '/v1/airtime/topup', [
                'API-Key: ' . $cfg['api_key'],
                'API-Secret: ' . $cfg['api_secret'],
                'Content-Type: application/json',
                'Accept: application/json',
            ], [
                'orderId' => $client_ref,
                'productId' => $variation_code,
                'phoneNumber' => '+' . $phone,
                'amount' => $send_amount,
            ], 45);
            $j = $res['json'] ?? [];
            $st = strtoupper((string)($j['status'] ?? ''));
            $tx_id = (string)($j['orderId'] ?? $j['transactionId'] ?? $client_ref);
            if ($res['ok'] && in_array($st, ['SUCCESS', 'COMPLETED', 'DELIVERED', ''], true)) {
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => 'Phaze top-up completed (' . $tx_id . ')'];
            }
            if (in_array($st, ['PENDING', 'PROCESSING'], true)) {
                return ['status' => 'pending', 'reference' => $tx_id, 'description' => 'Phaze top-up processing (' . $tx_id . ')'];
            }
            return ['status' => 'failed', 'reference' => $tx_id, 'description' => (string)($j['message'] ?? $res['error'] ?: 'Phaze top-up failed')];
        }

        if ($provider === 'dgv7') {
            $op_key = trim((string)($order['operator_key'] ?? ''));
            if ($op_key === '') {
                $op_key = ($product_type_id !== '' && $product_type_id !== 'airtime' && is_numeric($product_type_id) && strpos($operator_id, ':') === false)
                    ? ($operator_id . ':' . $product_type_id)
                    : $operator_id;
            }
            $res = bc_intl_airtime_dgv7_call($cfg, [
                'action' => 'purchase',
                'country' => $country,
                'operator' => $op_key,
                'variation_code' => $variation_code,
                'send_amount' => $send_amount,
                'phone' => $phone,
                'request_key' => preg_replace('/[^a-zA-Z0-9_\-]/', '', $client_ref),
            ]);
            $j = $res['json'] ?? [];
            $api_st = strtolower((string)($j['api_status'] ?? ''));
            $tx_id = (string)($j['reference'] ?? $j['ref'] ?? $client_ref);
            if ($res['ok'] && ($api_st === 'successful' || $api_st === '')) {
                return ['status' => 'successful', 'reference' => $tx_id, 'description' => (string)($j['message'] ?? 'Global airtime delivered (' . $tx_id . ')')];
            }
            if ($res['ok'] && $api_st === 'pending') {
                return ['status' => 'pending', 'reference' => $tx_id, 'description' => (string)($j['message'] ?? 'Global airtime pending (' . $tx_id . ')')];
            }
            return ['status' => 'failed', 'reference' => $tx_id, 'description' => (string)($j['message'] ?? $res['error'] ?: 'Parent DGV7 vendor top-up failed')];
        }

        return ['status' => 'failed', 'reference' => '', 'description' => 'Unsupported provider selected.'];
    }
}

if (!function_exists('bc_render_intl_airtime_discount_strip')) {
    function bc_render_intl_airtime_discount_strip($connection_server, int $vendor_id): string
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) {
            return '';
        }
        $active = bc_intl_airtime_active_provider($connection_server, $vendor_id);
        $providers = bc_intl_airtime_providers();
        $meta = $providers[$active] ?? $providers['vtpass'];
        $cfg = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $active);
        $sample = bc_intl_airtime_calculate_quote($cfg, 10000.0, null, 1);

        $p_lbl = htmlspecialchars(bc_intl_airtime_format_discount_label((float)$sample['personal_discount_pct'], 'Personal'), ENT_QUOTES, 'UTF-8');
        $b_lbl = htmlspecialchars(bc_intl_airtime_format_discount_label((float)$sample['business_discount_pct'], 'Business'), ENT_QUOTES, 'UTF-8');
        $cov = htmlspecialchars((string)$meta['coverage'], ENT_QUOTES, 'UTF-8');
        $mode_lbl = $sample['discount_mode'] === 'margin_keep' ? 'Auto Margin Share' : 'Fixed Tier Rate';

        return '<div class="p-3 bg-light border-bottom d-flex flex-wrap align-items-center justify-content-between gap-2" id="intl-airtime-discounts">'
            . '<div class="small fw-bold text-uppercase text-muted d-flex align-items-center gap-2">'
            . '<i class="bi bi-globe2 text-primary"></i>'
            . '<span>Global Airtime · ' . $cov . '</span>'
            . '</div>'
            . '<div class="d-flex flex-wrap gap-2">'
            . '<div class="d-inline-flex align-items-center gap-2 bg-white border rounded-pill px-3 py-1 shadow-sm small">'
            . '<span class="badge bg-primary">' . htmlspecialchars($mode_lbl, ENT_QUOTES, 'UTF-8') . '</span>'
            . '<span class="fw-semibold text-success">' . $p_lbl . '</span>'
            . '<span class="text-muted">&middot;</span>'
            . '<span class="fw-semibold text-dark">' . $b_lbl . '</span>'
            . '</div></div></div>';
    }
}
