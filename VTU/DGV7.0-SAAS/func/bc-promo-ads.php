<?php
/**
 * bc-promo-ads.php — Promotional Popup Ads, Traffic-Aware AI Recommendations & Email Promo Cards
 *
 * Powers:
 *  - Admin creation/editing/theming of 3D promotional popup cards (bc-admin/AIMarketing.php)
 *  - Display mode control: None (off), Specific Ad, or Random rotation (ServiceControl + AIMarketing)
 *  - Automatic web & mobile app traffic tracking per service (sas_service_traffic_stats)
 *  - Website dashboard login popup overlay (web/Dashboard.php)
 *  - Mobile app JSON payload (web/api/mobile-home.php)
 *  - Inline-styled email promo cards (bc_promo_ad_render_email_card)
 */

if (function_exists('bc_promo_ad_themes')) return;

function bc_promo_ad_themes(): array
{
    return [
        'purple_glow' => [
            'name'           => 'Data Deal Purple',
            'swatch'         => 'linear-gradient(135deg,#8b5cf6,#4338ca)',
            'card_start'     => '#8b5cf6',
            'card_end'       => '#4c1d95',
            'glow_rgba'      => 'rgba(139,92,246,0.58)',
            'headline_start' => '#f8fafc',
            'headline_end'   => '#38bdf8',
            'cta_start'      => '#38bdf8',
            'cta_end'        => '#0284c7',
            'cta_text'       => '#ffffff',
            'pill_bg'        => 'rgba(255,255,255,0.18)',
            'pill_text'      => '#ffffff',
            'motif'          => 'wifi_coins',
        ],
        'emerald_wallet' => [
            'name'           => 'Referral Emerald',
            'swatch'         => 'linear-gradient(135deg,#22c55e,#065f46)',
            'card_start'     => '#22c55e',
            'card_end'       => '#065f46',
            'glow_rgba'      => 'rgba(34,197,94,0.52)',
            'headline_start' => '#fef08a',
            'headline_end'   => '#f59e0b',
            'cta_start'      => '#fde047',
            'cta_end'        => '#f59e0b',
            'cta_text'       => '#451a03',
            'pill_bg'        => '#fde047',
            'pill_text'      => '#451a03',
            'motif'          => 'wallet_cash',
        ],
        'coral_gold' => [
            'name'           => 'Cash Rewards Red',
            'swatch'         => 'linear-gradient(135deg,#f87171,#dc2626)',
            'card_start'     => '#f87171',
            'card_end'       => '#b91c1c',
            'glow_rgba'      => 'rgba(239,68,68,0.55)',
            'headline_start' => '#fef3c7',
            'headline_end'   => '#f97316',
            'cta_start'      => '#fde047',
            'cta_end'        => '#f59e0b',
            'cta_text'       => '#451a03',
            'pill_bg'        => '#fde047',
            'pill_text'      => '#451a03',
            'motif'          => 'gifts_coins',
        ],
        'ocean_blue' => [
            'name'           => 'Fintech Ocean',
            'swatch'         => 'linear-gradient(135deg,#0ea5e9,#1d4ed8)',
            'card_start'     => '#0ea5e9',
            'card_end'       => '#1e3a8a',
            'glow_rgba'      => 'rgba(14,165,233,0.55)',
            'headline_start' => '#e0f2fe',
            'headline_end'   => '#38bdf8',
            'cta_start'      => '#fde047',
            'cta_end'        => '#eab308',
            'cta_text'       => '#0f172a',
            'pill_bg'        => 'rgba(255,255,255,0.2)',
            'pill_text'      => '#ffffff',
            'motif'          => 'globe_stars',
        ],
        'sunset_amber' => [
            'name'           => 'Flash Gold',
            'swatch'         => 'linear-gradient(135deg,#f97316,#b91c1c)',
            'card_start'     => '#fb923c',
            'card_end'       => '#c2410c',
            'glow_rgba'      => 'rgba(249,115,22,0.55)',
            'headline_start' => '#fef9c3',
            'headline_end'   => '#fbbf24',
            'cta_start'      => '#ffffff',
            'cta_end'        => '#fef3c7',
            'cta_text'       => '#9a3412',
            'pill_bg'        => '#fef08a',
            'pill_text'      => '#7c2d12',
            'motif'          => 'gifts_coins',
        ],
        'midnight_neon' => [
            'name'           => 'VIP Midnight',
            'swatch'         => 'linear-gradient(135deg,#1e293b,#090d16)',
            'card_start'     => '#334155',
            'card_end'       => '#0f172a',
            'glow_rgba'      => 'rgba(56,189,248,0.50)',
            'headline_start' => '#67e8f9',
            'headline_end'   => '#a855f7',
            'cta_start'      => '#38bdf8',
            'cta_end'        => '#6366f1',
            'cta_text'       => '#ffffff',
            'pill_bg'        => '#38bdf8',
            'pill_text'      => '#0f172a',
            'motif'          => 'wifi_coins',
        ],
    ];
}

function bc_promo_ad_services($connection_server = null, int $vendor_id = 0): array
{
    $defs = [
        'data'           => ['label' => 'Buy Data Bundle',        'web_page' => 'Data.php',          'mobile_slug' => 'data',          'sc_key' => 'data'],
        'airtime'        => ['label' => 'Buy Airtime VTU',        'web_page' => 'Airtime.php',       'mobile_slug' => 'airtime',       'sc_key' => 'airtime'],
        'intl_airtime'   => ['label' => 'Global Airtime',         'web_page' => 'GlobalAirtime.php', 'mobile_slug' => 'intl_airtime',  'sc_key' => 'intl_airtime'],
        'cable'          => ['label' => 'Cable TV Subscription',  'web_page' => 'Cable.php',         'mobile_slug' => 'cable',         'sc_key' => 'cable'],
        'electric'       => ['label' => 'Electricity Token',      'web_page' => 'Electric.php',      'mobile_slug' => 'electric',      'sc_key' => 'electric'],
        'exam'           => ['label' => 'Exam PINs',              'web_page' => 'Exam.php',          'mobile_slug' => 'exam',          'sc_key' => 'exam'],
        'betting'        => ['label' => 'Betting Funding',        'web_page' => 'Betting.php',       'mobile_slug' => 'betting',       'sc_key' => 'betting'],
        'bulk_sms'       => ['label' => 'Bulk SMS',               'web_page' => 'BulkSMS.php',       'mobile_slug' => 'sms',           'sc_key' => 'bulk_sms'],
        'data_card'      => ['label' => 'Print Hub / PIN Cards',  'web_page' => 'PrintHub.php',      'mobile_slug' => 'print',         'sc_key' => 'data_card'],
        'referral'       => ['label' => 'Refer & Earn',           'web_page' => 'Referral.php',      'mobile_slug' => 'referral',      'sc_key' => 'referral'],
        'vtu_coins'      => ['label' => 'VTU Coins & Rewards',    'web_page' => 'PointsHistory.php', 'mobile_slug' => 'points',        'sc_key' => 'vtu_coins'],
        'virtual_card'   => ['label' => 'Virtual Cards',          'web_page' => 'VirtualCard.php',   'mobile_slug' => 'cards',         'sc_key' => 'virtual_card'],
        'gift_card'      => ['label' => 'Gift Cards',             'web_page' => 'GiftCard.php',      'mobile_slug' => 'giftcards',     'sc_key' => 'gift_card'],
        'crypto_hub'     => ['label' => 'Crypto Hub',             'web_page' => 'CryptoHub.php',     'mobile_slug' => 'crypto',        'sc_key' => 'crypto_hub'],
        'finpay'         => ['label' => 'FinPay Multi-Currency',  'web_page' => 'FinPay.php',        'mobile_slug' => 'finpay',        'sc_key' => 'intl_transfer'],
        'intl_transfer'  => ['label' => 'Send Money Abroad',      'web_page' => 'IntlTransfer.php',  'mobile_slug' => 'international', 'sc_key' => 'intl_transfer'],
        'tuition'        => ['label' => 'Pay Tuition Worldwide',  'web_page' => 'Tuition.php',       'mobile_slug' => 'tuition',       'sc_key' => 'tuition'],
        'esim'           => ['label' => 'Travel eSIM',            'web_page' => 'ESIM.php',          'mobile_slug' => 'esim',          'sc_key' => 'esim'],
        'pos_request'    => ['label' => 'Request POS Device',     'web_page' => 'POSRequest.php',    'mobile_slug' => 'pos',           'sc_key' => 'pos_request'],
        'wallet_funding' => ['label' => 'Fund Wallet',            'web_page' => 'Fund.php',          'mobile_slug' => 'fund',          'sc_key' => ''],
    ];

    foreach ($defs as $k => &$d) {
        $enabled = true;
        if ($vendor_id > 0 && $d['sc_key'] !== '' && function_exists('isServiceEnabled')) {
            $enabled = isServiceEnabled($d['sc_key'], $vendor_id);
        }
        $d['key'] = $k;
        $d['enabled'] = $enabled;
    }
    return $defs;
}

function bc_promo_ads_ensure_schema($connection_server): void
{
    static $done_conns = [];
    if (!($connection_server instanceof mysqli)) return;
    $cid = spl_object_id($connection_server);
    if (!empty($done_conns[$cid])) return;
    $done_conns[$cid] = true;

    @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_promo_ads (
        id INT AUTO_INCREMENT PRIMARY KEY,
        vendor_id INT UNSIGNED NOT NULL,
        title VARCHAR(120) NOT NULL,
        color_theme VARCHAR(40) NOT NULL DEFAULT 'purple_glow',
        top_headline VARCHAR(120) NOT NULL,
        badge_label VARCHAR(60) NOT NULL,
        hero_value VARCHAR(60) NOT NULL,
        sub_value VARCHAR(90) NOT NULL DEFAULT '',
        tagline VARCHAR(120) NOT NULL DEFAULT '',
        cta_text VARCHAR(50) NOT NULL DEFAULT 'Explore Now',
        target_service VARCHAR(50) NOT NULL DEFAULT 'data',
        is_data_promo TINYINT(1) NOT NULL DEFAULT 0,
        promo_data_type VARCHAR(30) NOT NULL DEFAULT '',
        promo_network VARCHAR(30) NOT NULL DEFAULT '',
        promo_api_id INT UNSIGNED NOT NULL DEFAULT 0,
        promo_product_id INT UNSIGNED NOT NULL DEFAULT 0,
        promo_plan_code VARCHAR(120) NOT NULL DEFAULT '',
        promo_plan_label VARCHAR(160) NOT NULL DEFAULT '',
        promo_price DECIMAL(12,2) DEFAULT NULL,
        promo_target_levels VARCHAR(20) NOT NULL DEFAULT 'all',
        promo_starts_at DATETIME DEFAULT NULL,
        promo_expires_at DATETIME DEFAULT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        ai_generated TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_vendor_active (vendor_id, is_active),
        INDEX idx_vendor_data_promo (vendor_id, is_data_promo, is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $existing_cols = [];
    $col_q = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_promo_ads");
    if ($col_q) {
        while ($c = mysqli_fetch_assoc($col_q)) {
            $existing_cols[strtolower((string)$c['Field'])] = true;
        }
    }
    $migrations = [
        'is_data_promo'       => "ALTER TABLE sas_promo_ads ADD COLUMN is_data_promo TINYINT(1) NOT NULL DEFAULT 0 AFTER target_service",
        'promo_data_type'     => "ALTER TABLE sas_promo_ads ADD COLUMN promo_data_type VARCHAR(30) NOT NULL DEFAULT '' AFTER is_data_promo",
        'promo_network'       => "ALTER TABLE sas_promo_ads ADD COLUMN promo_network VARCHAR(30) NOT NULL DEFAULT '' AFTER promo_data_type",
        'promo_api_id'        => "ALTER TABLE sas_promo_ads ADD COLUMN promo_api_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER promo_network",
        'promo_product_id'    => "ALTER TABLE sas_promo_ads ADD COLUMN promo_product_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER promo_api_id",
        'promo_plan_code'     => "ALTER TABLE sas_promo_ads ADD COLUMN promo_plan_code VARCHAR(120) NOT NULL DEFAULT '' AFTER promo_product_id",
        'promo_plan_label'    => "ALTER TABLE sas_promo_ads ADD COLUMN promo_plan_label VARCHAR(160) NOT NULL DEFAULT '' AFTER promo_plan_code",
        'promo_price'         => "ALTER TABLE sas_promo_ads ADD COLUMN promo_price DECIMAL(12,2) DEFAULT NULL AFTER promo_plan_label",
        'promo_target_levels' => "ALTER TABLE sas_promo_ads ADD COLUMN promo_target_levels VARCHAR(20) NOT NULL DEFAULT 'all' AFTER promo_price",
        'promo_starts_at'     => "ALTER TABLE sas_promo_ads ADD COLUMN promo_starts_at DATETIME DEFAULT NULL AFTER promo_target_levels",
        'promo_expires_at'    => "ALTER TABLE sas_promo_ads ADD COLUMN promo_expires_at DATETIME DEFAULT NULL AFTER promo_starts_at",
    ];
    foreach ($migrations as $col_name => $sql) {
        if (empty($existing_cols[$col_name])) {
            @mysqli_query($connection_server, $sql);
        }
    }
    $idx_q = @mysqli_query($connection_server, "SHOW INDEX FROM sas_promo_ads WHERE Key_name='idx_vendor_data_promo'");
    if (!$idx_q || mysqli_num_rows($idx_q) === 0) {
        @mysqli_query($connection_server, "ALTER TABLE sas_promo_ads ADD INDEX idx_vendor_data_promo (vendor_id, is_data_promo, is_active)");
    }

    @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_traffic_stats (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        vendor_id INT UNSIGNED NOT NULL,
        service_key VARCHAR(50) NOT NULL,
        channel VARCHAR(12) NOT NULL DEFAULT 'web',
        stat_date DATE NOT NULL,
        views INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY uq_traffic (vendor_id, service_key, channel, stat_date),
        INDEX idx_vendor_date (vendor_id, stat_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function bc_promo_data_promo_cache_store(?string $op = null, $connection_server = null, int $vendor_id = 0, ?array $rows = null): ?array
{
    static $cache = [];
    if ($op === 'clear') {
        if ($vendor_id > 0) {
            foreach (array_keys($cache) as $k) {
                if (substr($k, -strlen(':' . $vendor_id)) === ':' . $vendor_id) {
                    unset($cache[$k]);
                }
            }
        } else {
            $cache = [];
        }
        return null;
    }
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return null;
    $key = spl_object_id($connection_server) . ':' . $vendor_id;
    if ($op === 'set' && is_array($rows)) {
        $cache[$key] = $rows;
        return $rows;
    }
    if ($op === 'get') {
        return $cache[$key] ?? null;
    }
    return null;
}

function bc_promo_clear_data_promo_cache(?int $vendor_id = null): void
{
    bc_promo_data_promo_cache_store('clear', null, (int)($vendor_id ?? 0));
}

function bc_promo_parse_datetime(?string $raw): ?string
{
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    $normalized = str_replace('T', ' ', $raw);
    $ts = strtotime($normalized);
    if ($ts === false) return null;
    return date('Y-m-d H:i:s', $ts);
}

function bc_promo_is_ad_currently_valid(array $ad, ?int $now_ts = null): bool
{
    if (empty($ad['is_active'])) return false;
    $now = $now_ts ?? time();

    if (!empty($ad['promo_starts_at'])) {
        $starts = strtotime((string)$ad['promo_starts_at']);
        if ($starts !== false && $now < $starts) return false;
    }
    if (!empty($ad['promo_expires_at'])) {
        $expires = strtotime((string)$ad['promo_expires_at']);
        if ($expires !== false && $now > $expires) return false;
    }

    if (!empty($ad['is_data_promo'])) {
        $dtype = trim((string)($ad['promo_data_type'] ?? ''));
        $net   = trim((string)($ad['promo_network'] ?? ''));
        $code  = trim((string)($ad['promo_plan_code'] ?? ''));
        $price = $ad['promo_price'] ?? null;
        if ($dtype === '' || $net === '' || $code === '' || !is_numeric($price) || (float)$price <= 0) {
            return false;
        }
    }
    return true;
}

function bc_promo_ad_validity_status(array $ad, ?int $now_ts = null): array
{
    $now = $now_ts ?? time();
    if (empty($ad['is_active'])) {
        return ['status' => 'paused', 'label' => 'Paused', 'badge_class' => 'secondary'];
    }
    if (!empty($ad['promo_starts_at'])) {
        $starts = strtotime((string)$ad['promo_starts_at']);
        if ($starts !== false && $now < $starts) {
            return ['status' => 'scheduled', 'label' => 'Scheduled', 'badge_class' => 'info'];
        }
    }
    if (!empty($ad['promo_expires_at'])) {
        $expires = strtotime((string)$ad['promo_expires_at']);
        if ($expires !== false && $now > $expires) {
            return ['status' => 'expired', 'label' => 'Expired', 'badge_class' => 'danger'];
        }
    }
    return ['status' => 'active', 'label' => 'Live', 'badge_class' => 'success'];
}

function bc_promo_get_available_data_plans($connection_server, int $vendor_id): array
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return [];
    $data_types = [
        'shared-data' => ['table' => 'sas_shared_data_status', 'label' => 'Shared Data'],
        'sme-data'    => ['table' => 'sas_sme_data_status',    'label' => 'SME Data'],
        'cg-data'     => ['table' => 'sas_cg_data_status',     'label' => 'Corporate Data'],
        'dd-data'     => ['table' => 'sas_dd_data_status',     'label' => 'Direct Data'],
    ];
    $plans = [];
    $seen = [];
    foreach ($data_types as $dtype => $meta) {
        $st_tbl = $meta['table'];
        $sql = "SELECT v.api_id, v.product_id, v.val_1, v.val_2 AS smart_price, v.val_3 AS days, v.val_4 AS plan_name,
                       LOWER(p.product_name) AS network,
                       COALESCE(api_v.val_2, v.val_2) AS api_price
                FROM sas_smart_parameter_values v
                JOIN sas_products p ON v.product_id = p.id AND v.vendor_id = p.vendor_id
                JOIN sas_apis a ON v.api_id = a.id AND v.vendor_id = a.vendor_id
                JOIN $st_tbl st ON st.vendor_id = v.vendor_id AND LOWER(st.product_name) = LOWER(p.product_name) AND st.api_id = v.api_id AND st.status = 1
                LEFT JOIN sas_api_parameter_values api_v ON api_v.vendor_id = v.vendor_id AND api_v.api_id = v.api_id AND api_v.product_id = v.product_id AND api_v.val_1 = v.val_1
                WHERE v.vendor_id = '$vendor_id' AND v.status = 1 AND p.status = 1 AND a.status = 1 AND a.api_type = '$dtype' AND CAST(v.val_2 AS DECIMAL(12,2)) > 0
                ORDER BY LOWER(p.product_name) ASC, CAST(v.val_2 AS DECIMAL(12,2)) ASC";
        $q = @mysqli_query($connection_server, $sql);
        if (!$q) continue;
        while ($row = mysqli_fetch_assoc($q)) {
            $net = strtolower(trim((string)$row['network']));
            $code = trim((string)$row['val_1']);
            if ($net === '' || $code === '') continue;
            $dedup_key = $dtype . '|' . $net . '|' . strtolower($code) . '|' . (int)$row['api_id'];
            if (isset($seen[$dedup_key])) continue;
            $seen[$dedup_key] = true;

            $disp_name = trim((string)$row['plan_name']) !== '' ? trim((string)$row['plan_name']) : strtoupper(str_replace(['_', '-'], ' ', $code));
            $plans[] = [
                'key'             => $dedup_key,
                'data_type'       => $dtype,
                'data_type_label' => $meta['label'],
                'network'         => $net,
                'api_id'          => (int)$row['api_id'],
                'product_id'      => (int)$row['product_id'],
                'plan_code'       => $code,
                'plan_name'       => $disp_name,
                'smart_price'     => (float)$row['smart_price'],
                'api_price'       => (float)$row['api_price'],
                'days'            => trim((string)$row['days']) !== '' ? trim((string)$row['days']) : '30',
            ];
        }
    }
    return $plans;
}

function bc_promo_get_active_data_promos($connection_server, int $vendor_id, ?int $now_ts = null): array
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return [];
    bc_promo_ads_ensure_schema($connection_server);

    $rows = bc_promo_data_promo_cache_store('get', $connection_server, $vendor_id);
    if ($rows === null) {
        $rows = [];
        $q = @mysqli_query($connection_server, "SELECT * FROM sas_promo_ads WHERE vendor_id='$vendor_id' AND is_data_promo=1 AND is_active=1 ORDER BY id DESC");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $rows[] = $r;
            }
        }
        bc_promo_data_promo_cache_store('set', $connection_server, $vendor_id, $rows);
    }

    $active = [];
    foreach ($rows as $ad) {
        if (bc_promo_is_ad_currently_valid($ad, $now_ts)) {
            $active[] = $ad;
        }
    }
    return $active;
}

function bc_promo_normalize_network(string $network): string
{
    $net = strtolower(trim($network));
    if (substr($net, -5) === '-data') {
        $net = substr($net, 0, -5);
    }
    if ($net === 'etisalat') {
        $net = '9mobile';
    }
    return $net;
}

function bc_promo_normalize_plan_code(string $plan_code, bool $fold_separators = false): string
{
    $code = strtolower(trim((string)preg_replace('/\s+/', ' ', $plan_code)));
    if ($fold_separators) {
        $code = str_replace([' ', '-', '_'], '', $code);
    }
    return $code;
}

function bc_promo_resolve_data_plan_price($connection_server, int $vendor_id, string $data_type, string $network, string $plan_code, float $base_price, int $account_level = 1, int $api_id = 0, ?int $now_ts = null): array
{
    $fallback = [
        'is_promo'         => false,
        'effective_price'  => $base_price,
        'original_price'   => $base_price,
        'promo_price'      => null,
        'savings'          => 0.0,
        'discount_percent' => 0,
        'ad_id'            => 0,
        'ad_title'         => '',
        'expires_at'       => null,
    ];

    if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $base_price <= 0) {
        return $fallback;
    }

    $dtype = strtolower(trim($data_type));
    $net = bc_promo_normalize_network($network);
    $code = bc_promo_normalize_plan_code($plan_code, false);
    $code_folded = bc_promo_normalize_plan_code($plan_code, true);
    if ($dtype === '' || $net === '' || $code === '') {
        return $fallback;
    }

    $promos = bc_promo_get_active_data_promos($connection_server, $vendor_id, $now_ts);
    $exact_api_matches = [];
    $fallback_api_matches = [];
    foreach ($promos as $ad) {
        if (strtolower(trim((string)($ad['promo_data_type'] ?? ''))) !== $dtype) continue;
        if (bc_promo_normalize_network((string)($ad['promo_network'] ?? '')) !== $net) continue;

        $ad_code = bc_promo_normalize_plan_code((string)($ad['promo_plan_code'] ?? ''), false);
        $ad_code_folded = bc_promo_normalize_plan_code((string)($ad['promo_plan_code'] ?? ''), true);
        if ($ad_code !== $code && ($code_folded === '' || $ad_code_folded !== $code_folded)) continue;

        $levels = strtolower(trim((string)($ad['promo_target_levels'] ?? 'all')));
        if ($levels === 'smart' && $account_level === 3) continue;
        if ($levels === 'api' && $account_level !== 3) continue;

        $p_price = (float)$ad['promo_price'];
        if ($p_price <= 0) continue;

        $ad_api_id = (int)($ad['promo_api_id'] ?? 0);
        if ($api_id <= 0 || $ad_api_id <= 0 || $ad_api_id === $api_id) {
            $exact_api_matches[] = $ad;
        } else {
            // Keep cross-API matches as a fallback in case the vendor switched their active gateway API
            $fallback_api_matches[] = $ad;
        }
    }

    $pool = !empty($exact_api_matches) ? $exact_api_matches : $fallback_api_matches;
    $best = null;
    foreach ($pool as $ad) {
        $p_price = (float)$ad['promo_price'];
        $savings = ($base_price > $p_price) ? round($base_price - $p_price, 2) : 0.0;
        $disc_pct = ($base_price > 0 && $p_price < $base_price) ? (int)round((($base_price - $p_price) / $base_price) * 100) : 0;
        if ($best === null || $p_price < (float)$best['promo_price']) {
            $best = [
                'is_promo'         => true,
                'effective_price'  => $p_price,
                'original_price'   => $base_price,
                'promo_price'      => $p_price,
                'savings'          => $savings,
                'discount_percent' => $disc_pct,
                'ad_id'            => (int)$ad['id'],
                'ad_title'         => (string)$ad['title'],
                'expires_at'       => !empty($ad['promo_expires_at']) ? (string)$ad['promo_expires_at'] : null,
            ];
        }
    }

    return $best ?? $fallback;
}

function bc_promo_ads_seed_defaults($connection_server, int $vendor_id): void
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return;
    bc_promo_ads_ensure_schema($connection_server);

    $already = function_exists('getVendorOption') ? getVendorOption($vendor_id, 'promo_ads_seeded', '0') : '0';
    if ($already === '1') return;

    $q = @mysqli_query($connection_server, "SELECT COUNT(*) AS c FROM sas_promo_ads WHERE vendor_id='$vendor_id'");
    $cnt = ($q && ($r = mysqli_fetch_assoc($q))) ? (int)$r['c'] : 0;
    if ($cnt === 0) {
        $defaults = [
            [
                'title'          => '5GB Data Deal',
                'color_theme'    => 'purple_glow',
                'top_headline'   => "5GB Data\nFor ₦1,400",
                'badge_label'    => 'Data Deal',
                'hero_value'     => '5GB',
                'sub_value'      => '₦1,400',
                'tagline'        => 'Fast data bundle',
                'cta_text'       => 'Buy Now',
                'target_service' => 'data',
            ],
            [
                'title'          => 'Refer & Earn Bonus',
                'color_theme'    => 'emerald_wallet',
                'top_headline'   => "Refer & Earn \$10\nPer Referral",
                'badge_label'    => 'Referral Bonus',
                'hero_value'     => '$10',
                'sub_value'      => '',
                'tagline'        => 'Invite friends to earn',
                'cta_text'       => 'Claim Now',
                'target_service' => 'referral',
            ],
            [
                'title'          => 'Spend & Earn Coins',
                'color_theme'    => 'coral_gold',
                'top_headline'   => "Spend ₦50K,\nGet 50K Coins!",
                'badge_label'    => 'Cash Rewards',
                'hero_value'     => '50,000 COINS',
                'sub_value'      => 'Convertible to Wallet Funds',
                'tagline'        => 'Spend ₦50K to unlock',
                'cta_text'       => 'Spend & Earn Now',
                'target_service' => 'vtu_coins',
            ],
        ];
        foreach ($defaults as $ad) {
            bc_promo_ads_save($connection_server, $vendor_id, $ad);
        }
    }
    if (function_exists('setVendorOption')) {
        setVendorOption($vendor_id, 'promo_ads_seeded', '1');
    }
}

function bc_promo_ads_list($connection_server, int $vendor_id, bool $seed_if_empty = true): array
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return [];
    bc_promo_ads_ensure_schema($connection_server);
    if ($seed_if_empty) {
        bc_promo_ads_seed_defaults($connection_server, $vendor_id);
    }
    $out = [];
    $q = @mysqli_query($connection_server, "SELECT * FROM sas_promo_ads WHERE vendor_id='$vendor_id' ORDER BY id DESC");
    if ($q) {
        while ($row = mysqli_fetch_assoc($q)) {
            $out[] = $row;
        }
    }
    return $out;
}

function bc_promo_ads_get($connection_server, int $vendor_id, int $ad_id): ?array
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $ad_id <= 0) return null;
    bc_promo_ads_ensure_schema($connection_server);
    $q = @mysqli_query($connection_server, "SELECT * FROM sas_promo_ads WHERE id='$ad_id' AND vendor_id='$vendor_id' LIMIT 1");
    if ($q && ($row = mysqli_fetch_assoc($q))) return $row;
    return null;
}

function bc_promo_ads_save($connection_server, int $vendor_id, array $data): int
{
    $GLOBALS['bc_promo_save_error'] = '';
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) {
        $GLOBALS['bc_promo_save_error'] = 'Invalid vendor context.';
        return 0;
    }
    bc_promo_ads_ensure_schema($connection_server);

    $themes = bc_promo_ad_themes();
    $services = bc_promo_ad_services($connection_server, $vendor_id);

    $id = (int)($data['id'] ?? 0);
    $title = mb_substr(trim(strip_tags((string)($data['title'] ?? 'Promo Offer'))), 0, 120);
    if ($title === '') $title = 'Promo Offer';
    $color_theme = (string)($data['color_theme'] ?? 'purple_glow');
    if (!isset($themes[$color_theme])) $color_theme = 'purple_glow';

    $top_headline = mb_substr(trim(str_replace("\r", "", strip_tags((string)($data['top_headline'] ?? '')))), 0, 120);
    $badge_label  = mb_substr(trim(strip_tags((string)($data['badge_label'] ?? 'Special Offer'))), 0, 60);
    $hero_value   = mb_substr(trim(strip_tags((string)($data['hero_value'] ?? ''))), 0, 60);
    $sub_value    = mb_substr(trim(strip_tags((string)($data['sub_value'] ?? ''))), 0, 90);
    $tagline      = mb_substr(trim(strip_tags((string)($data['tagline'] ?? ''))), 0, 120);
    $cta_text     = mb_substr(trim(strip_tags((string)($data['cta_text'] ?? 'Explore Now'))), 0, 50);
    if ($cta_text === '') $cta_text = 'Explore Now';
    $target_service = (string)($data['target_service'] ?? 'data');
    if (!isset($services[$target_service])) $target_service = 'data';
    $is_active    = isset($data['is_active']) ? ((int)$data['is_active'] ? 1 : 0) : 1;
    $ai_generated = !empty($data['ai_generated']) ? 1 : 0;

    $is_data_promo = !empty($data['is_data_promo']) ? 1 : 0;
    $promo_data_type = strtolower(trim(strip_tags((string)($data['promo_data_type'] ?? ''))));
    $promo_network   = strtolower(trim(strip_tags((string)($data['promo_network'] ?? ''))));
    $promo_api_id    = max(0, (int)($data['promo_api_id'] ?? 0));
    $promo_product_id = max(0, (int)($data['promo_product_id'] ?? 0));
    $promo_plan_code = mb_substr(trim(strip_tags((string)($data['promo_plan_code'] ?? ''))), 0, 120);
    $promo_plan_label = mb_substr(trim(strip_tags((string)($data['promo_plan_label'] ?? ''))), 0, 160);
    $promo_price_raw = $data['promo_price'] ?? null;
    $promo_price_val = (is_numeric($promo_price_raw) && (float)$promo_price_raw > 0) ? round((float)$promo_price_raw, 2) : null;
    $promo_target_levels = strtolower(trim((string)($data['promo_target_levels'] ?? 'all')));
    if (!in_array($promo_target_levels, ['all', 'smart', 'api'], true)) {
        $promo_target_levels = 'all';
    }
    $promo_starts_at  = bc_promo_parse_datetime($data['promo_starts_at'] ?? null);
    $promo_expires_at = bc_promo_parse_datetime($data['promo_expires_at'] ?? null);

    if ($is_data_promo === 1) {
        $allowed_dtypes = ['shared-data', 'sme-data', 'cg-data', 'dd-data'];
        if (!in_array($promo_data_type, $allowed_dtypes, true) || $promo_network === '' || $promo_plan_code === '') {
            $GLOBALS['bc_promo_save_error'] = 'Please select a valid data plan for this data promo ad.';
            return 0;
        }
        if ($promo_price_val === null || $promo_price_val <= 0) {
            $GLOBALS['bc_promo_save_error'] = 'Please enter a valid promo price greater than 0.';
            return 0;
        }
        if ($promo_expires_at === null) {
            $GLOBALS['bc_promo_save_error'] = 'Please set an expiration date/time for the data plan promo validity period.';
            return 0;
        }
        if ($promo_starts_at !== null && strtotime($promo_expires_at) <= strtotime($promo_starts_at)) {
            $GLOBALS['bc_promo_save_error'] = 'Promo expiration must be after the start date/time.';
            return 0;
        }
        $target_service = 'data';
    } else {
        $promo_data_type = '';
        $promo_network = '';
        $promo_api_id = 0;
        $promo_product_id = 0;
        $promo_plan_code = '';
        $promo_plan_label = '';
        $promo_price_val = null;
        $promo_target_levels = 'all';
        if ($promo_starts_at !== null && $promo_expires_at !== null && strtotime($promo_expires_at) <= strtotime($promo_starts_at)) {
            $GLOBALS['bc_promo_save_error'] = 'Ad expiration must be after the start date/time.';
            return 0;
        }
    }

    $e_title = mysqli_real_escape_string($connection_server, $title);
    $e_theme = mysqli_real_escape_string($connection_server, $color_theme);
    $e_head  = mysqli_real_escape_string($connection_server, $top_headline);
    $e_badge = mysqli_real_escape_string($connection_server, $badge_label);
    $e_hero  = mysqli_real_escape_string($connection_server, $hero_value);
    $e_sub   = mysqli_real_escape_string($connection_server, $sub_value);
    $e_tag   = mysqli_real_escape_string($connection_server, $tagline);
    $e_cta   = mysqli_real_escape_string($connection_server, $cta_text);
    $e_svc   = mysqli_real_escape_string($connection_server, $target_service);

    $e_dtype = mysqli_real_escape_string($connection_server, $promo_data_type);
    $e_net   = mysqli_real_escape_string($connection_server, $promo_network);
    $e_code  = mysqli_real_escape_string($connection_server, $promo_plan_code);
    $e_plab  = mysqli_real_escape_string($connection_server, $promo_plan_label);
    $e_lvl   = mysqli_real_escape_string($connection_server, $promo_target_levels);
    $sql_price  = $promo_price_val !== null ? ("'" . number_format($promo_price_val, 2, '.', '') . "'") : "NULL";
    $sql_starts = $promo_starts_at !== null ? ("'" . mysqli_real_escape_string($connection_server, $promo_starts_at) . "'") : "NULL";
    $sql_exp    = $promo_expires_at !== null ? ("'" . mysqli_real_escape_string($connection_server, $promo_expires_at) . "'") : "NULL";

    if ($id > 0) {
        $ok = @mysqli_query($connection_server, "UPDATE sas_promo_ads SET
            title='$e_title', color_theme='$e_theme', top_headline='$e_head', badge_label='$e_badge',
            hero_value='$e_hero', sub_value='$e_sub', tagline='$e_tag', cta_text='$e_cta',
            target_service='$e_svc',
            is_data_promo='$is_data_promo', promo_data_type='$e_dtype', promo_network='$e_net',
            promo_api_id='$promo_api_id', promo_product_id='$promo_product_id', promo_plan_code='$e_code',
            promo_plan_label='$e_plab', promo_price=$sql_price, promo_target_levels='$e_lvl',
            promo_starts_at=$sql_starts, promo_expires_at=$sql_exp,
            is_active='$is_active'
            WHERE id='$id' AND vendor_id='$vendor_id'");
        bc_promo_clear_data_promo_cache($vendor_id);
        return $ok ? $id : 0;
    }

    $ok = @mysqli_query($connection_server, "INSERT INTO sas_promo_ads
        (vendor_id, title, color_theme, top_headline, badge_label, hero_value, sub_value, tagline, cta_text, target_service,
         is_data_promo, promo_data_type, promo_network, promo_api_id, promo_product_id, promo_plan_code, promo_plan_label, promo_price, promo_target_levels, promo_starts_at, promo_expires_at,
         is_active, ai_generated)
        VALUES ('$vendor_id', '$e_title', '$e_theme', '$e_head', '$e_badge', '$e_hero', '$e_sub', '$e_tag', '$e_cta', '$e_svc',
                '$is_data_promo', '$e_dtype', '$e_net', '$promo_api_id', '$promo_product_id', '$e_code', '$e_plab', $sql_price, '$e_lvl', $sql_starts, $sql_exp,
                '$is_active', '$ai_generated')");
    bc_promo_clear_data_promo_cache($vendor_id);
    return $ok ? (int)mysqli_insert_id($connection_server) : 0;
}

function bc_promo_ads_toggle_active($connection_server, int $vendor_id, int $ad_id, int $active): bool
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $ad_id <= 0) return false;
    bc_promo_ads_ensure_schema($connection_server);
    $val = $active ? 1 : 0;
    $ok = @mysqli_query($connection_server, "UPDATE sas_promo_ads SET is_active='$val' WHERE id='$ad_id' AND vendor_id='$vendor_id'");
    bc_promo_clear_data_promo_cache($vendor_id);
    return (bool)$ok;
}

function bc_promo_ads_delete($connection_server, int $vendor_id, int $ad_id): bool
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $ad_id <= 0) return false;
    bc_promo_ads_ensure_schema($connection_server);
    $ok = @mysqli_query($connection_server, "DELETE FROM sas_promo_ads WHERE id='$ad_id' AND vendor_id='$vendor_id'");
    bc_promo_clear_data_promo_cache($vendor_id);
    if ($ok && function_exists('getVendorOption') && function_exists('setVendorOption')) {
        if ((int)getVendorOption($vendor_id, 'promo_ads_active_id', '0') === $ad_id) {
            setVendorOption($vendor_id, 'promo_ads_active_id', '0');
            if (getVendorOption($vendor_id, 'promo_ads_mode', 'none') === 'single') {
                bc_promo_ads_set_config($connection_server, $vendor_id, 'none', 0);
            }
        }
    }
    return (bool)$ok;
}

function bc_promo_ads_get_config($connection_server, int $vendor_id): array
{
    $service_on = !function_exists('isServiceEnabled') || isServiceEnabled('promo_ads', $vendor_id);
    $mode = function_exists('getVendorOption') ? strtolower(trim((string)getVendorOption($vendor_id, 'promo_ads_mode', 'none'))) : 'none';
    if (!in_array($mode, ['none', 'single', 'random'], true)) $mode = 'none';
    $active_id = function_exists('getVendorOption') ? (int)getVendorOption($vendor_id, 'promo_ads_active_id', '0') : 0;
    if (!$service_on) {
        $mode = 'none';
    }
    return [
        'service_enabled' => $service_on,
        'mode'            => $mode,
        'active_ad_id'    => $active_id,
    ];
}

function bc_promo_ads_set_config($connection_server, int $vendor_id, string $mode, int $active_ad_id = 0): void
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return;
    if (!in_array($mode, ['none', 'single', 'random'], true)) $mode = 'none';
    if (function_exists('setVendorOption')) {
        setVendorOption($vendor_id, 'promo_ads_mode', $mode);
        setVendorOption($vendor_id, 'promo_ads_active_id', (string)max(0, $active_ad_id));
    }
    $sc_status = ($mode === 'none') ? 0 : 1;
    $existing = @mysqli_query($connection_server, "SELECT id FROM sas_service_control WHERE vendor_id='$vendor_id' AND service_name='promo_ads' LIMIT 1");
    if ($existing && mysqli_num_rows($existing) > 0) {
        @mysqli_query($connection_server, "UPDATE sas_service_control SET status='$sc_status' WHERE vendor_id='$vendor_id' AND service_name='promo_ads'");
    } else {
        @mysqli_query($connection_server, "INSERT INTO sas_service_control (vendor_id, service_name, status) VALUES ('$vendor_id', 'promo_ads', '$sc_status')");
    }
}

function bc_promo_resolve_active_ad($connection_server, int $vendor_id, ?int $now_ts = null): ?array
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return null;
    bc_promo_ads_ensure_schema($connection_server);

    $cfg = bc_promo_ads_get_config($connection_server, $vendor_id);
    if (!$cfg['service_enabled'] || $cfg['mode'] === 'none') return null;

    $ad = null;
    if ($cfg['mode'] === 'single' && $cfg['active_ad_id'] > 0) {
        $aid = (int)$cfg['active_ad_id'];
        $q = @mysqli_query($connection_server, "SELECT * FROM sas_promo_ads WHERE id='$aid' AND vendor_id='$vendor_id' AND is_active=1 LIMIT 1");
        if ($q && ($r = mysqli_fetch_assoc($q)) && bc_promo_is_ad_currently_valid($r, $now_ts)) {
            $ad = $r;
        }
    } elseif ($cfg['mode'] === 'random') {
        $q = @mysqli_query($connection_server, "SELECT * FROM sas_promo_ads WHERE vendor_id='$vendor_id' AND is_active=1 ORDER BY id DESC");
        $valid_pool = [];
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                if (bc_promo_is_ad_currently_valid($r, $now_ts)) {
                    $valid_pool[] = $r;
                }
            }
        }
        if (!empty($valid_pool)) {
            $ad = $valid_pool[array_rand($valid_pool)];
        }
    }

    if (!$ad) return null;

    $themes = bc_promo_ad_themes();
    $services = bc_promo_ad_services($connection_server, $vendor_id);
    $svc = $services[$ad['target_service']] ?? $services['data'];
    $theme_key = isset($themes[$ad['color_theme']]) ? $ad['color_theme'] : 'purple_glow';

    $web_url = $svc['web_page'];
    if (!empty($ad['is_data_promo']) && !empty($ad['promo_data_type']) && !empty($ad['promo_plan_code'])) {
        $web_url = 'Data.php?' . http_build_query([
            'promo_type'    => (string)$ad['promo_data_type'],
            'promo_network' => (string)$ad['promo_network'],
            'promo_plan'    => (string)$ad['promo_plan_code'],
        ]);
    }

    $ad['mode']        = $cfg['mode'];
    $ad['theme']       = $themes[$theme_key];
    $ad['color_theme'] = $theme_key;
    $ad['web_url']     = $web_url;
    $ad['mobile_slug'] = $svc['mobile_slug'];
    $ad['service_label'] = $svc['label'];
    return $ad;
}

function bc_promo_map_page_to_service(string $page_or_slug): ?string
{
    $clean = strtolower(trim(basename(explode('?', $page_or_slug, 2)[0])));
    static $map = [
        'data.php'          => 'data',
        'data'              => 'data',
        'bulkdata.php'      => 'data',
        'airtime.php'       => 'airtime',
        'airtime'           => 'airtime',
        'bulkairtime.php'   => 'airtime',
        'globalairtime.php' => 'intl_airtime',
        'intl_airtime'      => 'intl_airtime',
        'cable.php'         => 'cable',
        'cable'             => 'cable',
        'electric.php'      => 'electric',
        'electric'          => 'electric',
        'exam.php'          => 'exam',
        'exam'              => 'exam',
        'betting.php'       => 'betting',
        'betting'           => 'betting',
        'bulksms.php'       => 'bulk_sms',
        'sms'               => 'bulk_sms',
        'printhub.php'      => 'data_card',
        'print'             => 'data_card',
        'referral.php'      => 'referral',
        'referral'          => 'referral',
        'pointshistory.php' => 'vtu_coins',
        'coinconversion.php'=> 'vtu_coins',
        'coins'             => 'vtu_coins',
        'points'            => 'vtu_coins',
        'virtualcard.php'   => 'virtual_card',
        'cards'             => 'virtual_card',
        'giftcard.php'      => 'gift_card',
        'giftcards'         => 'gift_card',
        'cryptohub.php'     => 'crypto_hub',
        'crypto'            => 'crypto_hub',
        'finpay.php'        => 'finpay',
        'finpay'            => 'finpay',
        'intltransfer.php'  => 'intl_transfer',
        'international'     => 'intl_transfer',
        'tuition.php'       => 'tuition',
        'tuition'           => 'tuition',
        'esim.php'          => 'esim',
        'esim'              => 'esim',
        'posrequest.php'    => 'pos_request',
        'pos'               => 'pos_request',
        'fund.php'          => 'wallet_funding',
        'fund'              => 'wallet_funding',
    ];
    return $map[$clean] ?? null;
}

function bc_promo_track_traffic($connection_server, int $vendor_id, string $page_or_slug, string $channel = 'web'): void
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return;
    $svc = bc_promo_map_page_to_service($page_or_slug);
    if (!$svc) return;
    $ch = ($channel === 'app') ? 'app' : 'web';
    bc_promo_ads_ensure_schema($connection_server);

    $e_svc = mysqli_real_escape_string($connection_server, $svc);
    $today = date('Y-m-d');
    @mysqli_query($connection_server, "INSERT INTO sas_service_traffic_stats (vendor_id, service_key, channel, stat_date, views)
        VALUES ('$vendor_id', '$e_svc', '$ch', '$today', 1)
        ON DUPLICATE KEY UPDATE views = views + 1");
}

function bc_promo_service_traffic_report($connection_server, int $vendor_id, int $days = 30): array
{
    $services = bc_promo_ad_services($connection_server, $vendor_id);
    $rows = [];
    foreach ($services as $k => $s) {
        if (!$s['enabled']) continue;
        $rows[$k] = [
            'service_key'   => $k,
            'label'         => $s['label'],
            'web_views'     => 0,
            'app_views'     => 0,
            'tx_count'      => 0,
            'traffic_score' => 0,
        ];
    }

    if ($connection_server instanceof mysqli && $vendor_id > 0) {
        bc_promo_ads_ensure_schema($connection_server);
        $since = date('Y-m-d', strtotime('-' . max(1, $days) . ' days'));
        $qv = @mysqli_query($connection_server, "SELECT service_key, channel, SUM(views) AS total_views
            FROM sas_service_traffic_stats
            WHERE vendor_id='$vendor_id' AND stat_date >= '$since'
            GROUP BY service_key, channel");
        if ($qv) {
            while ($r = mysqli_fetch_assoc($qv)) {
                $sk = $r['service_key'];
                if (!isset($rows[$sk])) continue;
                if ($r['channel'] === 'app') $rows[$sk]['app_views'] += (int)$r['total_views'];
                else $rows[$sk]['web_views'] += (int)$r['total_views'];
            }
        }

        // Supplement with 30-day transaction counts so Day-1 traffic rankings reflect real usage
        $since_dt = $since . ' 00:00:00';
        $qt = @mysqli_query($connection_server, "SELECT LOWER(COALESCE(type_alternative, '')) AS t, COUNT(*) AS c
            FROM sas_transactions
            WHERE vendor_id='$vendor_id' AND date >= '$since_dt' AND status IN ('1','2')
            GROUP BY LOWER(COALESCE(type_alternative, ''))");
        if ($qt) {
            while ($tr = mysqli_fetch_assoc($qt)) {
                $t = (string)$tr['t'];
                $c = (int)$tr['c'];
                $sk = null;
                if (strpos($t, 'global airtime') !== false || strpos($t, 'intl airtime') !== false) $sk = 'intl_airtime';
                elseif (strpos($t, 'data') !== false && strpos($t, 'card') === false) $sk = 'data';
                elseif (strpos($t, 'airtime') !== false) $sk = 'airtime';
                elseif (strpos($t, 'cable') !== false || strpos($t, 'dstv') !== false || strpos($t, 'gotv') !== false || strpos($t, 'startimes') !== false) $sk = 'cable';
                elseif (strpos($t, 'electric') !== false) $sk = 'electric';
                elseif (strpos($t, 'exam') !== false || strpos($t, 'waec') !== false || strpos($t, 'neco') !== false || strpos($t, 'jamb') !== false) $sk = 'exam';
                elseif (strpos($t, 'bet') !== false) $sk = 'betting';
                elseif (strpos($t, 'sms') !== false) $sk = 'bulk_sms';
                elseif (strpos($t, 'gift') !== false) $sk = 'gift_card';
                elseif (strpos($t, 'virtual card') !== false) $sk = 'virtual_card';
                elseif (strpos($t, 'crypto') !== false) $sk = 'crypto_hub';
                elseif (strpos($t, 'esim') !== false) $sk = 'esim';
                elseif (strpos($t, 'tuition') !== false) $sk = 'tuition';
                elseif (strpos($t, 'finpay') !== false) $sk = 'finpay';
                elseif (strpos($t, 'abroad') !== false || strpos($t, 'intl') !== false) $sk = 'intl_transfer';
                elseif (strpos($t, 'coin') !== false) $sk = 'vtu_coins';
                elseif (strpos($t, 'referral') !== false) $sk = 'referral';
                elseif (strpos($t, 'fund') !== false || strpos($t, 'deposit') !== false || strpos($t, 'credit') !== false) $sk = 'wallet_funding';
                if ($sk && isset($rows[$sk])) {
                    $rows[$sk]['tx_count'] += $c;
                }
            }
        }
    }

    foreach ($rows as &$row) {
        $row['traffic_score'] = $row['web_views'] + $row['app_views'] + ($row['tx_count'] * 3);
    }
    unset($row);

    $most = array_values($rows);
    usort($most, function ($a, $b) {
        return $b['traffic_score'] <=> $a['traffic_score'];
    });
    $less = array_values($rows);
    usort($less, function ($a, $b) {
        return $a['traffic_score'] <=> $b['traffic_score'];
    });

    return [
        'all'          => array_values($rows),
        'most_traffic' => $most,
        'less_traffic' => $less,
    ];
}

function bc_promo_ad_render_email_card(array $ad, string $website_url = ''): string
{
    $themes = bc_promo_ad_themes();
    $theme = $themes[$ad['color_theme'] ?? 'purple_glow'] ?? $themes['purple_glow'];
    $services = bc_promo_ad_services();
    $svc = $services[$ad['target_service'] ?? 'data'] ?? $services['data'];

    $host = preg_replace('/^https?:\/\//i', '', trim($website_url));
    $host = rtrim($host, '/');
    $target_path = $svc['web_page'];
    if (!empty($ad['is_data_promo']) && !empty($ad['promo_data_type']) && !empty($ad['promo_plan_code'])) {
        $target_path = 'Data.php?' . http_build_query([
            'promo_type'    => (string)$ad['promo_data_type'],
            'promo_network' => (string)$ad['promo_network'],
            'promo_plan'    => (string)$ad['promo_plan_code'],
        ]);
    }
    $cta_url = $host !== '' ? ('https://' . $host . '/web/' . $target_path) : ('/web/' . $target_path);

    $headline_lines = array_values(array_filter(array_map('trim', explode("\n", (string)($ad['top_headline'] ?? '')))));
    $headline_html = '';
    foreach ($headline_lines as $hl) {
        $headline_html .= '<div style="font-size:24px;line-height:1.2;font-weight:900;color:' . htmlspecialchars($theme['headline_start'], ENT_QUOTES) . ';text-shadow:0 2px 10px rgba(0,0,0,0.35);">' . htmlspecialchars($hl, ENT_QUOTES) . '</div>';
    }

    $sub_html = '';
    if (trim((string)($ad['sub_value'] ?? '')) !== '') {
        $sub_val = htmlspecialchars(trim((string)$ad['sub_value']), ENT_QUOTES);
        if (mb_strlen($sub_val) <= 14 && preg_match('/[₦\$€£0-9]/', $sub_val)) {
            $sub_html = '<div style="font-size:26px;font-weight:900;color:#ffffff;margin:6px 0 4px;">' . $sub_val . '</div>';
        } else {
            $sub_html = '<div style="display:inline-block;background:' . $theme['pill_bg'] . ';color:' . $theme['pill_text'] . ';font-size:12px;font-weight:800;padding:6px 14px;border-radius:999px;margin:8px 0 4px;">' . $sub_val . '</div>';
        }
    }

    $tagline_html = trim((string)($ad['tagline'] ?? '')) !== ''
        ? '<div style="font-size:13px;color:rgba(255,255,255,0.92);font-weight:600;margin-top:6px;">' . htmlspecialchars((string)$ad['tagline'], ENT_QUOTES) . '</div>'
        : '';
    if (!empty($ad['is_data_promo']) && !empty($ad['promo_expires_at']) && ($exp_ts = strtotime((string)$ad['promo_expires_at'])) !== false) {
        $tagline_html .= '<div style="display:inline-block;margin-top:8px;padding:3px 10px;border-radius:999px;background:rgba(0,0,0,0.28);color:#fef08a;font-size:11px;font-weight:700;">Promo valid until ' . htmlspecialchars(date('M j, Y g:ia', $exp_ts), ENT_QUOTES) . '</div>';
    }

    $hero_raw = trim((string)($ad['hero_value'] ?? ''));
    $hero_main = $hero_raw;
    $hero_unit = '';
    if (preg_match('/^(.+?)\s+(COINS|POINTS|CASH|BONUS)$/i', $hero_raw, $hm)) {
        $hero_main = trim($hm[1]);
        $hero_unit = strtoupper(trim($hm[2]));
    }
    $hero_unit_html = $hero_unit !== '' ? ('<div style="font-size:18px;font-weight:900;letter-spacing:1px;color:#ffffff;margin-top:2px;">' . htmlspecialchars($hero_unit, ENT_QUOTES) . '</div>') : '';

    $card_html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:18px 0;">'
        . '<tr><td align="center" style="background:#090d18;background:radial-gradient(circle at 50% 38%,' . $theme['glow_rgba'] . ' 0%,#0b1120 68%,#060913 100%);border-radius:26px;padding:30px 18px;">'
        . $headline_html
        . '<table role="presentation" width="300" cellpadding="0" cellspacing="0" border="0" style="margin:18px auto 20px;background:' . $theme['card_start'] . ';background:linear-gradient(145deg,' . $theme['card_start'] . ' 0%,' . $theme['card_end'] . ' 100%);border:2px solid rgba(255,255,255,0.52);border-radius:24px;box-shadow:0 20px 44px ' . $theme['glow_rgba'] . ',inset 0 2px 0 rgba(255,255,255,0.45);">'
        . '<tr><td align="center" style="padding:24px 18px;font-family:Arial,Helvetica,sans-serif;color:#ffffff;border-radius:22px;background:linear-gradient(135deg,rgba(255,255,255,0.22) 0%,rgba(255,255,255,0.03) 48%,rgba(255,255,255,0) 100%);">'
        . '<div style="font-size:15px;font-weight:800;letter-spacing:0.3px;color:rgba(255,255,255,0.96);margin-bottom:4px;">' . htmlspecialchars((string)($ad['badge_label'] ?? ''), ENT_QUOTES) . '</div>'
        . '<div style="font-size:40px;line-height:1.06;font-weight:900;color:#ffffff;letter-spacing:-0.6px;text-shadow:0 3px 10px rgba(0,0,0,0.28);">' . htmlspecialchars($hero_main, ENT_QUOTES) . '</div>'
        . $hero_unit_html
        . $sub_html
        . $tagline_html
        . '</td></tr></table>'
        . '<a href="' . htmlspecialchars($cta_url, ENT_QUOTES) . '" target="_blank" style="display:inline-block;background:linear-gradient(180deg,' . $theme['cta_start'] . ' 0%,' . $theme['cta_end'] . ' 100%);color:' . $theme['cta_text'] . ';font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:900;text-decoration:none;padding:13px 42px;border-radius:999px;border:2px solid rgba(255,255,255,0.62);box-shadow:0 12px 26px ' . $theme['glow_rgba'] . ',inset 0 2px 0 rgba(255,255,255,0.55);">'
        . htmlspecialchars((string)($ad['cta_text'] ?? 'Explore Now'), ENT_QUOTES)
        . '</a></td></tr></table>';
    return $card_html;
}

function bc_promo_ad_motif_svg(string $motif): string
{
    if ($motif === 'wallet_cash') {
        return '<svg class="bc-glass-art" viewBox="0 0 380 310" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
            // Fanned bills behind wallet top
            . '<g transform="translate(88 18) rotate(-14)"><rect width="92" height="52" rx="8" fill="#4ade80" stroke="#dcfce7" stroke-width="2"/><rect x="8" y="8" width="76" height="36" rx="4" stroke="#166534" stroke-opacity=".45" stroke-width="1.5"/><circle cx="46" cy="26" r="11" fill="#16a34a" opacity=".5"/><text x="46" y="31" text-anchor="middle" fill="#ecfdf5" font-size="14" font-weight="900">$</text></g>'
            . '<g transform="translate(178 14) rotate(13)"><rect width="96" height="54" rx="8" fill="#22c55e" stroke="#dcfce7" stroke-width="2"/><rect x="8" y="8" width="80" height="38" rx="4" stroke="#14532d" stroke-opacity=".45" stroke-width="1.5"/><circle cx="48" cy="27" r="11" fill="#15803d" opacity=".55"/><text x="48" y="32" text-anchor="middle" fill="#ecfdf5" font-size="14" font-weight="900">$</text></g>'
            // Flying dollar bills left & right
            . '<g transform="translate(18 46) rotate(20)"><rect width="58" height="32" rx="6" fill="#4ade80" fill-opacity=".9" stroke="#dcfce7" stroke-width="1.5"/><text x="29" y="21" text-anchor="middle" fill="#065f46" font-size="14" font-weight="900">$</text></g>'
            . '<g transform="translate(302 42) rotate(-24)"><rect width="58" height="32" rx="6" fill="#4ade80" fill-opacity=".9" stroke="#dcfce7" stroke-width="1.5"/><text x="29" y="21" text-anchor="middle" fill="#065f46" font-size="14" font-weight="900">$</text></g>'
            . '<g transform="translate(12 192) rotate(-22)"><rect width="54" height="30" rx="5" fill="#22c55e" fill-opacity=".85" stroke="#bbf7d0" stroke-width="1.5"/><text x="27" y="20" text-anchor="middle" fill="#052e16" font-size="13" font-weight="900">$</text></g>'
            . '<g transform="translate(306 184) rotate(18)"><rect width="56" height="32" rx="5" fill="#22c55e" fill-opacity=".85" stroke="#bbf7d0" stroke-width="1.5"/><text x="28" y="21" text-anchor="middle" fill="#052e16" font-size="13" font-weight="900">$</text></g>'
            // Gold coins around wallet
            . '<g transform="translate(148 26)"><circle cx="18" cy="18" r="18" fill="url(#bcGold)" stroke="#fef9c3" stroke-width="2"/><text x="18" y="24" text-anchor="middle" fill="#78350f" font-size="16" font-weight="900">$</text></g>'
            . '<g transform="translate(22 128)"><circle cx="15" cy="15" r="15" fill="url(#bcGold)" stroke="#fef9c3" stroke-width="2"/><text x="15" y="20" text-anchor="middle" fill="#78350f" font-size="14" font-weight="900">$</text></g>'
            . '<g transform="translate(324 134)"><circle cx="15" cy="15" r="15" fill="url(#bcGold)" stroke="#fef9c3" stroke-width="2"/><text x="15" y="20" text-anchor="middle" fill="#78350f" font-size="14" font-weight="900">$</text></g>'
            . '<g transform="translate(36 244)"><circle cx="17" cy="17" r="17" fill="url(#bcGold)" stroke="#fef9c3" stroke-width="2"/><text x="17" y="23" text-anchor="middle" fill="#78350f" font-size="15" font-weight="900">$</text></g>'
            . '<g transform="translate(292 222)"><circle cx="24" cy="24" r="24" fill="url(#bcGold)" stroke="#fef9c3" stroke-width="2.5"/><circle cx="24" cy="24" r="18" stroke="#b45309" stroke-opacity=".4" stroke-width="1.5"/><text x="24" y="31" text-anchor="middle" fill="#78350f" font-size="22" font-weight="900">$</text></g>'
            // Sparkles
            . '<path d="M74 96l3 8 8 3-8 3-3 8-3-8-8-3 8-3z" fill="#fef08a"/>'
            . '<path d="M298 92l2 6 6 2-6 2-2 6-2-6-6-2 6-2z" fill="#fef08a"/>'
            . '<defs><linearGradient id="bcGold" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#fef08a"/><stop offset="55%" stop-color="#facc15"/><stop offset="100%" stop-color="#d97706"/></linearGradient></defs>'
            . '</svg>';
    }

    if ($motif === 'gifts_coins') {
        return '<svg class="bc-glass-art" viewBox="0 0 380 310" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
            // Open gift boxes top left & right
            . '<g transform="translate(46 28) rotate(-14)"><rect x="4" y="18" width="44" height="32" rx="5" fill="#fb7185" stroke="#fef2f2" stroke-width="1.8"/><rect x="21" y="18" width="10" height="32" fill="#fde047"/><rect x="0" y="10" width="52" height="12" rx="4" fill="#f43f5e" stroke="#fef2f2" stroke-width="1.5" transform="rotate(-12 4 16)"/></g>'
            . '<g transform="translate(274 28) rotate(14)"><rect x="4" y="18" width="44" height="32" rx="5" fill="#fb7185" stroke="#fef2f2" stroke-width="1.8"/><rect x="21" y="18" width="10" height="32" fill="#fde047"/><rect x="0" y="10" width="52" height="12" rx="4" fill="#f43f5e" stroke="#fef2f2" stroke-width="1.5" transform="rotate(12 48 16)"/></g>'
            // Floating Naira notes
            . '<g transform="translate(18 102) rotate(-20)"><rect width="54" height="28" rx="5" fill="#fef3c7" stroke="#f59e0b" stroke-width="1.5"/><text x="27" y="19" text-anchor="middle" fill="#92400e" font-size="13" font-weight="900">₦</text></g>'
            . '<g transform="translate(304 96) rotate(22)"><rect width="54" height="28" rx="5" fill="#fef3c7" stroke="#f59e0b" stroke-width="1.5"/><text x="27" y="19" text-anchor="middle" fill="#92400e" font-size="13" font-weight="900">₦</text></g>'
            // Red reward envelopes
            . '<g transform="translate(18 164) rotate(-16)"><rect width="46" height="32" rx="5" fill="#ef4444" stroke="#fecaca" stroke-width="1.6"/><path d="M2 4l21 15L44 4" stroke="#fde047" stroke-width="2"/><circle cx="23" cy="18" r="4" fill="#fde047"/></g>'
            . '<g transform="translate(314 156) rotate(18)"><rect width="46" height="32" rx="5" fill="#ef4444" stroke="#fecaca" stroke-width="1.6"/><path d="M2 4l21 15L44 4" stroke="#fde047" stroke-width="2"/><circle cx="23" cy="18" r="4" fill="#fde047"/></g>'
            // Top & side coin stacks + foreground medallions
            . '<g transform="translate(132 16)"><ellipse cx="20" cy="40" rx="18" ry="6" fill="#d97706"/><ellipse cx="20" cy="34" rx="18" ry="6" fill="#f59e0b"/><ellipse cx="20" cy="28" rx="18" ry="6" fill="#facc15"/><ellipse cx="20" cy="22" rx="18" ry="6" fill="#fef08a" stroke="#fffbeb" stroke-width="1.2"/></g>'
            . '<g transform="translate(174 8)"><circle cx="20" cy="20" r="20" fill="url(#bcGold2)" stroke="#fffbeb" stroke-width="2"/><text x="20" y="27" text-anchor="middle" fill="#78350f" font-size="18" font-weight="900">₵</text></g>'
            . '<g transform="translate(218 22)"><circle cx="17" cy="17" r="17" fill="url(#bcGold2)" stroke="#fffbeb" stroke-width="2"/><text x="17" y="23" text-anchor="middle" fill="#78350f" font-size="15" font-weight="900">₵</text></g>'
            // Bottom left & right coin stacks + medallions
            . '<g transform="translate(26 218)"><ellipse cx="18" cy="44" rx="16" ry="5" fill="#b45309"/><ellipse cx="18" cy="38" rx="16" ry="5" fill="#d97706"/><ellipse cx="18" cy="32" rx="16" ry="5" fill="#f59e0b"/><ellipse cx="18" cy="26" rx="16" ry="5" fill="#facc15"/><ellipse cx="18" cy="20" rx="16" ry="5" fill="#fef08a"/></g>'
            . '<g transform="translate(52 246)"><circle cx="21" cy="21" r="21" fill="url(#bcGold2)" stroke="#fffbeb" stroke-width="2.2"/><text x="21" y="28" text-anchor="middle" fill="#78350f" font-size="19" font-weight="900">★</text></g>'
            . '<g transform="translate(310 210)"><ellipse cx="18" cy="44" rx="16" ry="5" fill="#b45309"/><ellipse cx="18" cy="38" rx="16" ry="5" fill="#d97706"/><ellipse cx="18" cy="32" rx="16" ry="5" fill="#f59e0b"/><ellipse cx="18" cy="26" rx="16" ry="5" fill="#facc15"/><ellipse cx="18" cy="20" rx="16" ry="5" fill="#fef08a"/></g>'
            . '<g transform="translate(278 240)"><circle cx="22" cy="22" r="22" fill="url(#bcGold2)" stroke="#fffbeb" stroke-width="2.2"/><text x="22" y="29" text-anchor="middle" fill="#78350f" font-size="20" font-weight="900">₵</text></g>'
            // Confetti & sparkles
            . '<rect x="112" y="18" width="10" height="5" rx="2" fill="#fde047" transform="rotate(28 112 18)"/>'
            . '<rect x="256" y="16" width="10" height="5" rx="2" fill="#38bdf8" transform="rotate(-24 256 16)"/>'
            . '<path d="M104 268l3 7 7 3-7 3-3 7-3-7-7-3 7-3z" fill="#fef08a"/>'
            . '<path d="M336 126l3 7 7 3-7 3-3 7-3-7-7-3 7-3z" fill="#fef08a"/>'
            . '<defs><linearGradient id="bcGold2" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#fef08a"/><stop offset="55%" stop-color="#facc15"/><stop offset="100%" stop-color="#d97706"/></linearGradient></defs>'
            . '</svg>';
    }

    // Default / wifi_coins / globe_stars: Cyber glass cards, glowing WiFi arcs, signal bars, neon waves, & gold coins
    return '<svg class="bc-glass-art" viewBox="0 0 380 310" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        // WiFi arcs left & right
        . '<g transform="translate(28 24) rotate(-20)"><path d="M8 38c14-14 38-14 52 0" stroke="#7dd3fc" stroke-width="5.5" stroke-linecap="round"/><path d="M18 48c9-9 23-9 32 0" stroke="#c4b5fd" stroke-width="5.5" stroke-linecap="round"/><circle cx="34" cy="56" r="4.5" fill="#e0f2fe"/></g>'
        . '<g transform="translate(286 24) rotate(20)"><path d="M8 38c14-14 38-14 52 0" stroke="#c4b5fd" stroke-width="5.5" stroke-linecap="round"/><path d="M18 48c9-9 23-9 32 0" stroke="#7dd3fc" stroke-width="5.5" stroke-linecap="round"/><circle cx="34" cy="56" r="4.5" fill="#e0f2fe"/></g>'
        // Floating glass document / receipt top center-left
        . '<g transform="translate(118 6) rotate(-14)"><rect width="40" height="50" rx="7" fill="rgba(165,243,252,0.22)" stroke="rgba(224,242,254,0.7)" stroke-width="1.8"/><line x1="9" y1="16" x2="31" y2="16" stroke="#e0f2fe" stroke-width="2.5" stroke-linecap="round"/><line x1="9" y1="25" x2="26" y2="25" stroke="#c4b5fd" stroke-width="2.5" stroke-linecap="round"/><line x1="9" y1="34" x2="22" y2="34" stroke="#c4b5fd" stroke-width="2.5" stroke-linecap="round"/></g>'
        // Signal bars left
        . '<g transform="translate(20 132)"><rect x="0" y="28" width="9" height="16" rx="4" fill="#38bdf8" opacity=".85"/><rect x="13" y="18" width="9" height="26" rx="4" fill="#60a5fa" opacity=".9"/><rect x="26" y="8" width="9" height="36" rx="4" fill="#a78bfa"/><rect x="39" y="0" width="9" height="44" rx="4" fill="#7dd3fc"/></g>'
        // Glass chip cards left & right
        . '<g transform="translate(26 196) rotate(-18)"><rect width="58" height="36" rx="8" fill="rgba(196,181,253,0.25)" stroke="rgba(255,255,255,0.7)" stroke-width="1.6"/><rect x="10" y="11" width="14" height="10" rx="2" fill="rgba(255,255,255,0.55)"/></g>'
        . '<g transform="translate(292 108) rotate(14)"><rect width="58" height="36" rx="8" fill="rgba(125,211,252,0.25)" stroke="rgba(255,255,255,0.7)" stroke-width="1.6"/><rect x="10" y="11" width="14" height="10" rx="2" fill="rgba(255,255,255,0.55)"/></g>'
        // Neon wave right
        . '<path d="M294 188c14-14 28 14 42 0s20-12 30 0" stroke="#7dd3fc" stroke-width="4" stroke-linecap="round"/>'
        . '<path d="M292 198c14-14 28 14 42 0s20-12 30 0" stroke="#c4b5fd" stroke-width="3" stroke-linecap="round" opacity=".8"/>'
        // 3D Gold coins
        . '<g transform="translate(198 16)"><circle cx="13" cy="13" r="13" fill="url(#bcGold3)" stroke="#fffbeb" stroke-width="1.8"/><text x="13" y="18" text-anchor="middle" fill="#78350f" font-size="12" font-weight="900">₦</text></g>'
        . '<g transform="translate(36 244)"><circle cx="19" cy="19" r="19" fill="url(#bcGold3)" stroke="#fffbeb" stroke-width="2"/><text x="19" y="25" text-anchor="middle" fill="#78350f" font-size="16" font-weight="900">₦</text></g>'
        . '<g transform="translate(300 228)"><circle cx="17" cy="17" r="17" fill="url(#bcGold3)" stroke="#fffbeb" stroke-width="2"/><text x="17" y="23" text-anchor="middle" fill="#78350f" font-size="14" font-weight="900">★</text></g>'
        . '<g transform="translate(296 154)"><circle cx="14" cy="14" r="14" fill="url(#bcGold3)" stroke="#fffbeb" stroke-width="1.8"/><text x="14" y="19" text-anchor="middle" fill="#78350f" font-size="12" font-weight="900">₦</text></g>'
        // Lens sparkles
        . '<path d="M98 76l3 8 8 3-8 3-3 8-3-8-8-3 8-3z" fill="#e0f2fe"/>'
        . '<path d="M276 266l3 8 8 3-8 3-3 8-3-8-8-3 8-3z" fill="#fef08a"/>'
        . '<defs><linearGradient id="bcGold3" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="#fef08a"/><stop offset="55%" stop-color="#facc15"/><stop offset="100%" stop-color="#d97706"/></linearGradient></defs>'
        . '</svg>';
}

function bc_promo_ad_render_web_modal(array $ad, string $login_nonce = ''): string
{
    $theme = $ad['theme'] ?? bc_promo_ad_themes()['purple_glow'];
    $ad_id = (int)($ad['id'] ?? 0);
    $mode  = (string)($ad['mode'] ?? 'single');
    $sig   = $login_nonce . ':' . $mode . ':' . ($mode === 'single' ? ($ad_id . '_' . (string)($ad['updated_at'] ?? '')) : 'active');

    $lines = array_values(array_filter(array_map('trim', explode("\n", (string)($ad['top_headline'] ?? '')))));
    $headline_html = '';
    foreach ($lines as $ln) {
        $headline_html .= '<div class="bc-promo-headline-line">' . htmlspecialchars($ln, ENT_QUOTES) . '</div>';
    }

    $sub_val = trim((string)($ad['sub_value'] ?? ''));
    $is_price_sub = $sub_val !== '' && mb_strlen($sub_val) <= 14 && preg_match('/[₦\$€£0-9]/', $sub_val);

    $hero_raw = trim((string)($ad['hero_value'] ?? ''));
    $hero_main = $hero_raw;
    $hero_unit = '';
    if (preg_match('/^(.+?)\s+(COINS|POINTS|CASH|BONUS)$/i', $hero_raw, $hm)) {
        $hero_main = trim($hm[1]);
        $hero_unit = strtoupper(trim($hm[2]));
    }

    $motif = $theme['motif'] ?? 'wifi_coins';
    $decor_svg = bc_promo_ad_motif_svg($motif);
    $variant_cls = ($motif === 'wallet_cash') ? ' is-wallet' : (($motif === 'gifts_coins') ? ' is-rewards' : '');
    $web_url = htmlspecialchars((string)($ad['web_url'] ?? 'Dashboard.php'), ENT_QUOTES);

    ob_start(); ?>
<style>
#bcPromoOverlay{
    position:fixed;inset:0;z-index:2050;
    background:rgba(7,11,22,0.74);
    backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);
    display:none;align-items:center;justify-content:center;padding:18px;
    animation:bcPromoFadeIn .28s ease forwards;
}
#bcPromoOverlay.is-open{display:flex;}
@keyframes bcPromoFadeIn{from{opacity:0}to{opacity:1}}
@keyframes bcPromoFloat{0%,100%{transform:translateY(0)}50%{transform:translateY(-6px)}}
.bc-promo-stage{
    position:relative;width:100%;max-width:390px;text-align:center;
    display:flex;flex-direction:column;align-items:center;
}
.bc-promo-sunburst{
    position:absolute;top:50%;left:50%;width:380px;height:380px;
    transform:translate(-50%,-52%);border-radius:50%;pointer-events:none;z-index:0;
    background:
        radial-gradient(circle, <?php echo $theme['glow_rgba']; ?> 0%, transparent 62%),
        repeating-conic-gradient(from 0deg, rgba(255,255,255,0.12) 0deg 10deg, transparent 10deg 26deg);
    -webkit-mask-image:radial-gradient(circle, rgba(0,0,0,1) 18%, transparent 68%);
    mask-image:radial-gradient(circle, rgba(0,0,0,1) 18%, transparent 68%);
}
.bc-promo-headline{
    position:relative;z-index:4;margin-bottom:14px;
    filter:drop-shadow(0 0 18px <?php echo $theme['glow_rgba']; ?>) drop-shadow(0 4px 10px rgba(0,0,0,0.65));
}
.bc-promo-headline-line{
    font-size:clamp(1.65rem,5.6vw,2.15rem);font-weight:900;line-height:1.1;letter-spacing:-.02em;
    background:linear-gradient(180deg,<?php echo $theme['headline_start']; ?> 15%,<?php echo $theme['headline_end']; ?> 100%);
    -webkit-background-clip:text;-webkit-text-fill-color:transparent;
    -webkit-text-stroke:0.6px rgba(255,255,255,0.28);
}
.bc-promo-card-wrap{
    position:relative;width:100%;max-width:340px;height:252px;z-index:2;
    display:flex;align-items:center;justify-content:center;
    animation:bcPromoFloat 3.6s ease-in-out infinite;
}
.bc-glass-art{
    position:absolute;inset:-24px -18px;width:calc(100% + 36px);height:calc(100% + 48px);
    z-index:3;pointer-events:none;
    filter:drop-shadow(0 8px 18px rgba(0,0,0,0.36));
}
.bc-promo-card{
    position:relative;z-index:2;width:236px;border-radius:26px;padding:24px 20px 22px;
    background:linear-gradient(155deg,<?php echo $theme['card_start']; ?>cc 0%,<?php echo $theme['card_end']; ?>e0 100%);
    backdrop-filter:blur(18px) saturate(160%);-webkit-backdrop-filter:blur(18px) saturate(160%);
    border:2px solid rgba(255,255,255,0.56);
    box-shadow:0 24px 54px -8px <?php echo $theme['glow_rgba']; ?>,inset 0 2px 2px rgba(255,255,255,0.62),inset 0 -3px 10px rgba(0,0,0,0.28);
    color:#fff;overflow:visible;
}
.bc-promo-card::before{
    content:'';position:absolute;inset:0;border-radius:24px;
    background:linear-gradient(132deg,rgba(255,255,255,0.42) 0%,rgba(255,255,255,0.08) 42%,transparent 60%);
    pointer-events:none;
}
.bc-promo-card::after{
    content:'';position:absolute;inset:5px;border-radius:20px;
    border:1px solid rgba(255,255,255,0.26);pointer-events:none;
}
.bc-promo-card-wrap.is-wallet .bc-promo-card{
    width:260px;transform:rotate(-5deg);padding:24px 26px 22px;
}
.bc-promo-card-wrap.is-wallet .bc-promo-card::after{
    border:1.5px dashed rgba(255,255,255,0.34);
}
.bc-wallet-clasp{
    display:none;
}
.bc-promo-card-wrap.is-wallet .bc-wallet-clasp{
    display:flex;align-items:center;justify-content:center;
    position:absolute;right:-14px;top:50%;transform:translateY(-50%);
    width:40px;height:36px;border-radius:10px 18px 18px 10px;z-index:4;
    background:linear-gradient(160deg,#22c55e,#15803d);
    border:2px solid rgba(255,255,255,0.55);box-shadow:0 6px 14px rgba(0,0,0,0.35);
}
.bc-wallet-clasp::before{
    content:'';width:12px;height:12px;border-radius:50%;
    background:linear-gradient(145deg,#fef08a,#d97706);border:1.5px solid #fffbeb;
}
.bc-promo-card-wrap.is-rewards .bc-promo-card{
    width:262px;transform:rotate(-2.5deg);padding:22px 20px 20px;
}
.bc-promo-badge{font-size:.98rem;font-weight:800;letter-spacing:.02em;color:rgba(255,255,255,.96);margin-bottom:2px;position:relative;z-index:2;text-shadow:0 2px 6px rgba(0,0,0,.22);}
.bc-promo-hero{
    font-size:clamp(2.35rem,8vw,3.15rem);font-weight:900;line-height:1.02;letter-spacing:-.03em;position:relative;z-index:2;
    background:linear-gradient(180deg,#ffffff 30%,rgba(224,242,254,0.92) 100%);
    -webkit-background-clip:text;-webkit-text-fill-color:transparent;
    filter:drop-shadow(0 4px 10px rgba(0,0,0,0.32));
}
.bc-promo-card-wrap.is-wallet .bc-promo-hero,
.bc-promo-card-wrap.is-rewards .bc-promo-hero{
    background:linear-gradient(180deg,#fef9c3 15%,#facc15 65%,#f59e0b 100%);
    -webkit-background-clip:text;-webkit-text-fill-color:transparent;
}
.bc-promo-sub-price{font-size:1.75rem;font-weight:900;color:#fff;margin-top:4px;position:relative;z-index:2;text-shadow:0 2px 8px rgba(0,0,0,.28);}
.bc-promo-sub-pill{display:inline-block;margin-top:8px;padding:6px 14px;border-radius:999px;background:<?php echo $theme['pill_bg']; ?>;color:<?php echo $theme['pill_text']; ?>;font-size:.78rem;font-weight:900;box-shadow:0 4px 12px rgba(0,0,0,.22);position:relative;z-index:2;}
.bc-promo-tagline{font-size:.86rem;font-weight:700;color:rgba(255,255,255,.95);margin-top:8px;position:relative;z-index:2;}
.bc-promo-cta{
    position:relative;z-index:4;margin-top:16px;display:inline-flex;align-items:center;justify-content:center;
    min-width:240px;padding:13px 38px;border-radius:999px;text-decoration:none!important;overflow:hidden;
    background:linear-gradient(180deg,<?php echo $theme['cta_start']; ?> 0%,<?php echo $theme['cta_end']; ?> 100%);
    color:<?php echo $theme['cta_text']; ?>!important;font-size:1.15rem;font-weight:900;
    border:2px solid rgba(255,255,255,.68);
    box-shadow:0 12px 30px <?php echo $theme['glow_rgba']; ?>,inset 0 2px 2px rgba(255,255,255,.65);
    transition:transform .16s ease;
}
.bc-promo-cta::before{
    content:'';position:absolute;top:2px;left:8%;right:8%;height:44%;border-radius:999px;
    background:linear-gradient(180deg,rgba(255,255,255,0.52),rgba(255,255,255,0.06));pointer-events:none;
}
.bc-promo-cta:hover{transform:translateY(-2px) scale(1.02);}
.bc-promo-close{
    position:relative;z-index:4;margin-top:16px;width:42px;height:42px;border-radius:50%;
    border:1.5px solid rgba(255,255,255,.68);background:rgba(255,255,255,.12);
    backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
    color:#fff;font-size:1.15rem;display:grid;place-items:center;cursor:pointer;
    transition:background .15s ease;
}
.bc-promo-close:hover{background:rgba(255,255,255,.26);}
</style>
<div id="bcPromoOverlay" role="dialog" aria-modal="true" aria-label="Promotional Offer">
    <div class="bc-promo-stage">
        <div class="bc-promo-sunburst"></div>
        <div class="bc-promo-headline"><?php echo $headline_html; ?></div>
        <div class="bc-promo-card-wrap<?php echo $variant_cls; ?>">
            <?php echo $decor_svg; ?>
            <div class="bc-promo-card">
                <div class="bc-wallet-clasp"></div>
                <div class="bc-promo-badge"><?php echo htmlspecialchars((string)($ad['badge_label'] ?? ''), ENT_QUOTES); ?></div>
                <div class="bc-promo-hero"><?php echo htmlspecialchars($hero_main, ENT_QUOTES); ?></div>
                <?php if ($hero_unit !== ''): ?>
                    <div style="font-size:1.25rem;font-weight:900;letter-spacing:.06em;color:#fff;margin-top:2px;position:relative;z-index:2;text-shadow:0 2px 6px rgba(0,0,0,.28);"><?php echo htmlspecialchars($hero_unit, ENT_QUOTES); ?></div>
                <?php endif; ?>
                <?php if ($sub_val !== ''): ?>
                    <?php if ($is_price_sub): ?>
                        <div class="bc-promo-sub-price"><?php echo htmlspecialchars($sub_val, ENT_QUOTES); ?></div>
                    <?php else: ?>
                        <div class="bc-promo-sub-pill"><?php echo htmlspecialchars($sub_val, ENT_QUOTES); ?></div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (trim((string)($ad['tagline'] ?? '')) !== ''): ?>
                    <div class="bc-promo-tagline"><?php echo htmlspecialchars((string)$ad['tagline'], ENT_QUOTES); ?></div>
                <?php endif; ?>
                <?php if (!empty($ad['is_data_promo']) && !empty($ad['promo_expires_at']) && ($__exp_ts = strtotime((string)$ad['promo_expires_at'])) !== false): ?>
                    <div style="display:inline-block;margin-top:8px;padding:3px 10px;border-radius:999px;background:rgba(0,0,0,.32);color:#fef08a;font-size:.7rem;font-weight:800;position:relative;z-index:2;">Valid until <?php echo htmlspecialchars(date('M j, Y g:ia', $__exp_ts), ENT_QUOTES); ?></div>
                <?php endif; ?>
            </div>
        </div>
        <a href="<?php echo $web_url; ?>" class="bc-promo-cta" id="bcPromoCtaBtn">
            <?php echo htmlspecialchars((string)($ad['cta_text'] ?? 'Explore Now'), ENT_QUOTES); ?>
        </a>
        <button type="button" class="bc-promo-close" id="bcPromoCloseBtn" aria-label="Close promotion">
            <i class="bi bi-x-lg"></i>
        </button>
    </div>
</div>
<script>
(function () {
    var overlay = document.getElementById('bcPromoOverlay');
    if (!overlay) return;
    var key = 'bc_promo_seen_' + <?php echo json_encode($sig); ?>;
    var seen = false;
    try { seen = sessionStorage.getItem(key) === '1'; } catch (e) {}
    if (!seen) {
        overlay.classList.add('is-open');
    }
    function dismiss() {
        overlay.classList.remove('is-open');
        try { sessionStorage.setItem(key, '1'); } catch (e) {}
    }
    var closeBtn = document.getElementById('bcPromoCloseBtn');
    var ctaBtn = document.getElementById('bcPromoCtaBtn');
    if (closeBtn) closeBtn.addEventListener('click', dismiss);
    if (ctaBtn) ctaBtn.addEventListener('click', function () {
        try { sessionStorage.setItem(key, '1'); } catch (e) {}
    });
    overlay.addEventListener('click', function (e) {
        if (e.target === overlay) dismiss();
    });
})();
</script>
<?php
    return ob_get_clean();
}

function bc_promo_render_admin_plan_badge($connection_server, $vendor_id, $data_type, $network, $plan_code, $api_id = 0) {
    $vendor_id = (int)$vendor_id;
    if ($vendor_id <= 0 || !$connection_server) return '';
    $smart_res = bc_promo_resolve_data_plan_price($connection_server, $vendor_id, $data_type, $network, $plan_code, 1.0, 1, $api_id);
    $api_res = bc_promo_resolve_data_plan_price($connection_server, $vendor_id, $data_type, $network, $plan_code, 1.0, 3, $api_id);
    if (empty($smart_res['is_promo']) && empty($api_res['is_promo'])) return '';

    $parts = [];
    if (!empty($smart_res['is_promo'])) $parts[] = 'Personal: ₦' . number_format((float)$smart_res['promo_price'], 2);
    if (!empty($api_res['is_promo'])) $parts[] = 'Business: ₦' . number_format((float)$api_res['promo_price'], 2);
    $exp_raw = !empty($smart_res['expires_at']) ? $smart_res['expires_at'] : ($api_res['expires_at'] ?? '');
    $exp = $exp_raw !== '' ? (' until ' . date('M j, H:i', strtotime($exp_raw))) : '';
    $title = 'Active Data Promo (' . implode(', ', $parts) . $exp . ') — Regular base price below remains untouched. Click to manage in Promo Ads Studio.';
    $badge_amt = !empty($smart_res['is_promo']) ? $smart_res['promo_price'] : $api_res['promo_price'];
    return ' <a href="AIMarketing.php" class="badge bg-success text-white text-decoration-none ms-1" style="font-size:0.65rem;" title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"><i class="bi bi-tag-fill me-1"></i>PROMO ₦' . number_format((float)$badge_amt, 2) . '</a>';
}

