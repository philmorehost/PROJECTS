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
    static $done = false;
    if ($done || !($connection_server instanceof mysqli)) return;
    $done = true;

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
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        ai_generated TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_vendor_active (vendor_id, is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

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
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return 0;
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

    $e_title = mysqli_real_escape_string($connection_server, $title);
    $e_theme = mysqli_real_escape_string($connection_server, $color_theme);
    $e_head  = mysqli_real_escape_string($connection_server, $top_headline);
    $e_badge = mysqli_real_escape_string($connection_server, $badge_label);
    $e_hero  = mysqli_real_escape_string($connection_server, $hero_value);
    $e_sub   = mysqli_real_escape_string($connection_server, $sub_value);
    $e_tag   = mysqli_real_escape_string($connection_server, $tagline);
    $e_cta   = mysqli_real_escape_string($connection_server, $cta_text);
    $e_svc   = mysqli_real_escape_string($connection_server, $target_service);

    if ($id > 0) {
        $ok = @mysqli_query($connection_server, "UPDATE sas_promo_ads SET
            title='$e_title', color_theme='$e_theme', top_headline='$e_head', badge_label='$e_badge',
            hero_value='$e_hero', sub_value='$e_sub', tagline='$e_tag', cta_text='$e_cta',
            target_service='$e_svc', is_active='$is_active'
            WHERE id='$id' AND vendor_id='$vendor_id'");
        return $ok ? $id : 0;
    }

    $ok = @mysqli_query($connection_server, "INSERT INTO sas_promo_ads
        (vendor_id, title, color_theme, top_headline, badge_label, hero_value, sub_value, tagline, cta_text, target_service, is_active, ai_generated)
        VALUES ('$vendor_id', '$e_title', '$e_theme', '$e_head', '$e_badge', '$e_hero', '$e_sub', '$e_tag', '$e_cta', '$e_svc', '$is_active', '$ai_generated')");
    return $ok ? (int)mysqli_insert_id($connection_server) : 0;
}

function bc_promo_ads_delete($connection_server, int $vendor_id, int $ad_id): bool
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $ad_id <= 0) return false;
    bc_promo_ads_ensure_schema($connection_server);
    $ok = @mysqli_query($connection_server, "DELETE FROM sas_promo_ads WHERE id='$ad_id' AND vendor_id='$vendor_id'");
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

function bc_promo_resolve_active_ad($connection_server, int $vendor_id): ?array
{
    if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return null;
    bc_promo_ads_ensure_schema($connection_server);

    $cfg = bc_promo_ads_get_config($connection_server, $vendor_id);
    if (!$cfg['service_enabled'] || $cfg['mode'] === 'none') return null;

    $ad = null;
    if ($cfg['mode'] === 'single' && $cfg['active_ad_id'] > 0) {
        $aid = (int)$cfg['active_ad_id'];
        $q = @mysqli_query($connection_server, "SELECT * FROM sas_promo_ads WHERE id='$aid' AND vendor_id='$vendor_id' AND is_active=1 LIMIT 1");
        if ($q && ($r = mysqli_fetch_assoc($q))) $ad = $r;
    } elseif ($cfg['mode'] === 'random') {
        $q = @mysqli_query($connection_server, "SELECT * FROM sas_promo_ads WHERE vendor_id='$vendor_id' AND is_active=1 ORDER BY RAND() LIMIT 1");
        if ($q && ($r = mysqli_fetch_assoc($q))) $ad = $r;
    }

    if (!$ad) return null;

    $themes = bc_promo_ad_themes();
    $services = bc_promo_ad_services($connection_server, $vendor_id);
    $svc = $services[$ad['target_service']] ?? $services['data'];
    $theme_key = isset($themes[$ad['color_theme']]) ? $ad['color_theme'] : 'purple_glow';

    $ad['mode']        = $cfg['mode'];
    $ad['theme']       = $themes[$theme_key];
    $ad['color_theme'] = $theme_key;
    $ad['web_url']     = $svc['web_page'];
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
    $cta_url = $host !== '' ? ('https://' . $host . '/web/' . $svc['web_page']) : ('/web/' . $svc['web_page']);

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

    $card_html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:18px 0;">'
        . '<tr><td align="center" style="background:#0f172a;background:radial-gradient(circle at top,' . $theme['card_start'] . ' 0%,#0b1120 75%);border-radius:24px;padding:28px 18px;">'
        . $headline_html
        . '<table role="presentation" width="290" cellpadding="0" cellspacing="0" border="0" style="margin:18px auto 18px;background:linear-gradient(155deg,' . $theme['card_start'] . ' 0%,' . $theme['card_end'] . ' 100%);border:2px solid rgba(255,255,255,0.35);border-radius:22px;box-shadow:0 16px 36px ' . $theme['glow_rgba'] . ';">'
        . '<tr><td align="center" style="padding:22px 18px;font-family:Arial,Helvetica,sans-serif;color:#ffffff;">'
        . '<div style="font-size:14px;font-weight:700;letter-spacing:0.4px;color:rgba(255,255,255,0.92);margin-bottom:4px;">' . htmlspecialchars((string)($ad['badge_label'] ?? ''), ENT_QUOTES) . '</div>'
        . '<div style="font-size:38px;line-height:1.08;font-weight:900;color:#ffffff;letter-spacing:-0.5px;">' . htmlspecialchars((string)($ad['hero_value'] ?? ''), ENT_QUOTES) . '</div>'
        . $sub_html
        . $tagline_html
        . '</td></tr></table>'
        . '<a href="' . htmlspecialchars($cta_url, ENT_QUOTES) . '" target="_blank" style="display:inline-block;background:linear-gradient(180deg,' . $theme['cta_start'] . ' 0%,' . $theme['cta_end'] . ' 100%);color:' . $theme['cta_text'] . ';font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:900;text-decoration:none;padding:13px 38px;border-radius:999px;border:2px solid rgba(255,255,255,0.45);box-shadow:0 10px 24px rgba(0,0,0,0.35);">'
        . htmlspecialchars((string)($ad['cta_text'] ?? 'Explore Now'), ENT_QUOTES)
        . '</a></td></tr></table>';
    return $card_html;
}

function bc_promo_ad_render_web_modal(array $ad, string $login_nonce = ''): string
{
    $theme = $ad['theme'] ?? bc_promo_ad_themes()['purple_glow'];
    $ad_id = (int)($ad['id'] ?? 0);
    $mode  = (string)($ad['mode'] ?? 'single');
    $sig   = $login_nonce . ':' . $mode . ':' . ($mode === 'single' ? ($ad_id . '_' . (string)($ad['updated_at'] ?? '')) : 'active');

    $lines = array_values(array_filter(array_map('trim', explode("\n", (string)($ad['top_headline'] ?? '')))));
    $headline_html = '';
    foreach ($lines as $idx => $ln) {
        $headline_html .= '<div class="bc-promo-headline-line">' . htmlspecialchars($ln, ENT_QUOTES) . '</div>';
    }

    $sub_val = trim((string)($ad['sub_value'] ?? ''));
    $is_price_sub = $sub_val !== '' && mb_strlen($sub_val) <= 14 && preg_match('/[₦\$€£0-9]/', $sub_val);

    $motif = $theme['motif'] ?? 'wifi_coins';
    $decor_svg = '';
    if ($motif === 'wifi_coins') {
        $decor_svg = '
        <svg class="bc-promo-decor bc-decor-tl" viewBox="0 0 64 64" fill="none"><path d="M12 42c10-12 30-12 40 0" stroke="#7dd3fc" stroke-width="5" stroke-linecap="round"/><path d="M20 50c6-7 18-7 24 0" stroke="#c4b5fd" stroke-width="5" stroke-linecap="round"/><circle cx="32" cy="56" r="4" fill="#fff"/></svg>
        <svg class="bc-promo-decor bc-decor-tr" viewBox="0 0 64 64" fill="none"><path d="M12 42c10-12 30-12 40 0" stroke="#c4b5fd" stroke-width="5" stroke-linecap="round"/><path d="M20 50c6-7 18-7 24 0" stroke="#7dd3fc" stroke-width="5" stroke-linecap="round"/><circle cx="32" cy="56" r="4" fill="#fff"/></svg>
        <div class="bc-promo-coin bc-coin-bl">₦</div>
        <div class="bc-promo-coin bc-coin-br">★</div>';
    } elseif ($motif === 'wallet_cash') {
        $decor_svg = '
        <div class="bc-promo-bill bc-bill-tl">$</div>
        <div class="bc-promo-bill bc-bill-tr">$</div>
        <div class="bc-promo-coin bc-coin-bl">$</div>
        <div class="bc-promo-coin bc-coin-br">$</div>';
    } else {
        $decor_svg = '
        <div class="bc-promo-coin bc-coin-tl">★</div>
        <div class="bc-promo-coin bc-coin-tr">₦</div>
        <div class="bc-promo-coin bc-coin-bl">₦</div>
        <div class="bc-promo-coin bc-coin-br">★</div>';
    }

    $web_url = htmlspecialchars((string)($ad['web_url'] ?? 'Dashboard.php'), ENT_QUOTES);

    ob_start(); ?>
<style>
#bcPromoOverlay{
    position:fixed;inset:0;z-index:2050;
    background:rgba(7,11,22,0.72);
    backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);
    display:none;align-items:center;justify-content:center;padding:18px;
    animation:bcPromoFadeIn .28s ease forwards;
}
#bcPromoOverlay.is-open{display:flex;}
@keyframes bcPromoFadeIn{from{opacity:0}to{opacity:1}}
@keyframes bcPromoFloat{0%,100%{transform:translateY(0)}50%{transform:translateY(-6px)}}
.bc-promo-stage{
    position:relative;width:100%;max-width:340px;text-align:center;
    display:flex;flex-direction:column;align-items:center;
}
.bc-promo-headline{
    margin-bottom:18px;
    filter:drop-shadow(0 6px 22px <?php echo $theme['glow_rgba']; ?>);
}
.bc-promo-headline-line{
    font-size:clamp(1.55rem,5.4vw,2rem);font-weight:900;line-height:1.12;letter-spacing:-.02em;
    background:linear-gradient(180deg,<?php echo $theme['headline_start']; ?> 10%,<?php echo $theme['headline_end']; ?> 100%);
    -webkit-background-clip:text;-webkit-text-fill-color:transparent;
    text-shadow:0 2px 18px <?php echo $theme['glow_rgba']; ?>;
}
.bc-promo-card-wrap{
    position:relative;width:100%;max-width:292px;
    animation:bcPromoFloat 3.4s ease-in-out infinite;
}
.bc-promo-card{
    position:relative;border-radius:26px;padding:26px 22px 24px;
    background:linear-gradient(155deg,<?php echo $theme['card_start']; ?> 0%,<?php echo $theme['card_end']; ?> 100%);
    border:2px solid rgba(255,255,255,0.42);
    box-shadow:0 22px 54px -10px <?php echo $theme['glow_rgba']; ?>,inset 0 2px 1px rgba(255,255,255,0.45);
    color:#fff;overflow:hidden;
}
.bc-promo-card::before{
    content:'';position:absolute;top:-45%;left:-20%;width:140%;height:80%;
    background:radial-gradient(ellipse at center,rgba(255,255,255,0.34),transparent 68%);
    pointer-events:none;
}
.bc-promo-badge{font-size:.95rem;font-weight:700;letter-spacing:.02em;color:rgba(255,255,255,.94);margin-bottom:4px;position:relative;}
.bc-promo-hero{font-size:clamp(2.3rem,8vw,3.1rem);font-weight:900;line-height:1.02;letter-spacing:-.03em;color:#fff;text-shadow:0 4px 18px rgba(0,0,0,.28);position:relative;}
.bc-promo-sub-price{font-size:1.75rem;font-weight:900;color:#fff;margin-top:4px;position:relative;}
.bc-promo-sub-pill{display:inline-block;margin-top:10px;padding:6px 14px;border-radius:999px;background:<?php echo $theme['pill_bg']; ?>;color:<?php echo $theme['pill_text']; ?>;font-size:.78rem;font-weight:800;box-shadow:0 4px 12px rgba(0,0,0,.18);position:relative;}
.bc-promo-tagline{font-size:.86rem;font-weight:600;color:rgba(255,255,255,.92);margin-top:10px;position:relative;}
.bc-promo-decor{position:absolute;width:54px;height:54px;z-index:2;pointer-events:none;filter:drop-shadow(0 6px 12px rgba(0,0,0,.35));}
.bc-decor-tl{top:-22px;left:-18px;transform:rotate(-16deg);}
.bc-decor-tr{top:-22px;right:-18px;transform:rotate(16deg);}
.bc-promo-coin{
    position:absolute;width:36px;height:36px;border-radius:50%;z-index:3;
    background:linear-gradient(145deg,#fef08a,#f59e0b);border:2px solid #fffbeb;
    color:#78350f;font-weight:900;font-size:.95rem;display:grid;place-items:center;
    box-shadow:0 8px 18px rgba(0,0,0,.38);pointer-events:none;
}
.bc-coin-tl{top:-14px;left:-12px;transform:rotate(-14deg);}
.bc-coin-tr{top:-14px;right:-12px;transform:rotate(14deg);}
.bc-coin-bl{bottom:-12px;left:-12px;transform:rotate(-10deg);}
.bc-coin-br{bottom:-12px;right:-12px;transform:rotate(12deg);}
.bc-promo-bill{
    position:absolute;width:48px;height:28px;border-radius:7px;z-index:2;
    background:linear-gradient(135deg,#86efac,#16a34a);border:1.5px solid #dcfce7;
    color:#052e16;font-weight:900;font-size:.9rem;display:grid;place-items:center;
    box-shadow:0 8px 18px rgba(0,0,0,.34);pointer-events:none;
}
.bc-bill-tl{top:-14px;left:-14px;transform:rotate(-18deg);}
.bc-bill-tr{top:-14px;right:-14px;transform:rotate(18deg);}
.bc-promo-cta{
    margin-top:20px;display:inline-flex;align-items:center;justify-content:center;
    min-width:230px;padding:13px 34px;border-radius:999px;text-decoration:none!important;
    background:linear-gradient(180deg,<?php echo $theme['cta_start']; ?> 0%,<?php echo $theme['cta_end']; ?> 100%);
    color:<?php echo $theme['cta_text']; ?>!important;font-size:1.1rem;font-weight:900;
    border:2px solid rgba(255,255,255,.55);
    box-shadow:0 12px 28px <?php echo $theme['glow_rgba']; ?>,inset 0 2px 2px rgba(255,255,255,.55);
    transition:transform .16s ease;
}
.bc-promo-cta:hover{transform:translateY(-2px) scale(1.02);}
.bc-promo-close{
    margin-top:16px;width:40px;height:40px;border-radius:50%;
    border:1.5px solid rgba(255,255,255,.65);background:rgba(15,23,42,.55);
    color:#fff;font-size:1.15rem;display:grid;place-items:center;cursor:pointer;
    transition:background .15s ease;
}
.bc-promo-close:hover{background:rgba(255,255,255,.22);}
</style>
<div id="bcPromoOverlay" role="dialog" aria-modal="true" aria-label="Promotional Offer">
    <div class="bc-promo-stage">
        <div class="bc-promo-headline"><?php echo $headline_html; ?></div>
        <div class="bc-promo-card-wrap">
            <?php echo $decor_svg; ?>
            <div class="bc-promo-card">
                <div class="bc-promo-badge"><?php echo htmlspecialchars((string)($ad['badge_label'] ?? ''), ENT_QUOTES); ?></div>
                <div class="bc-promo-hero"><?php echo htmlspecialchars((string)($ad['hero_value'] ?? ''), ENT_QUOTES); ?></div>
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
