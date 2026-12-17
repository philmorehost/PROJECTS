<?php
/**
 * Shared VTU & Pay Bills Shell (Inner Sidebar + Responsive Mobile Bar +
 * Digitize Keypad + Quick Chips + Live Discount Preview + Anti-Autofill +
 * Speed Complete PIN + Buy Again support).
 */

if (!function_exists('bc_vtu_menu_groups')) {
    function bc_vtu_menu_groups($vendor_id) {
        $vid = (int)$vendor_id;
        $chk = function ($svc) use ($vid) {
            if (!function_exists('isServiceEnabled')) return true;
            if (is_array($svc)) {
                foreach ($svc as $s) {
                    if (!isServiceEnabled($s, $vid)) return false;
                }
                return true;
            }
            return isServiceEnabled($svc, $vid);
        };

        $groups = [
            [
                'heading' => 'Airtime & Data',
                'items' => [
                    ['key' => 'airtime',        'label' => 'Buy Airtime',    'href' => 'Airtime.php',       'icon' => 'phone',           'badge' => 'Single', 'show' => $chk('airtime')],
                    ['key' => 'bulk_airtime',   'label' => 'Bulk Airtime',   'href' => 'BulkAirtime.php',   'icon' => 'collection-play', 'badge' => 'Bulk',   'show' => $chk(['airtime', 'bulk_airtime'])],
                    ['key' => 'data',           'label' => 'Buy Data',       'href' => 'Data.php',          'icon' => 'diagram-3',       'badge' => 'Single', 'show' => $chk('data')],
                    ['key' => 'bulk_data',      'label' => 'Bulk Data',      'href' => 'BulkData.php',      'icon' => 'collection',      'badge' => 'Bulk',   'show' => $chk(['data', 'bulk_data'])],
                    ['key' => 'global_airtime', 'label' => 'Global Airtime', 'href' => 'GlobalAirtime.php', 'icon' => 'globe2',          'badge' => 'Intl',   'show' => $chk('intl_airtime')],
                ],
            ],
            [
                'heading' => 'TV, Power & Bills',
                'items' => [
                    ['key' => 'cable',    'label' => 'Cable TV',     'href' => 'Cable.php',    'icon' => 'tv',            'badge' => '', 'show' => $chk('cable')],
                    ['key' => 'electric', 'label' => 'Electricity',  'href' => 'Electric.php', 'icon' => 'plug',          'badge' => '', 'show' => $chk('electric')],
                    ['key' => 'betting',  'label' => 'Fund Betting', 'href' => 'Betting.php',  'icon' => 'trophy',        'badge' => '', 'show' => $chk('betting')],
                    ['key' => 'exam',     'label' => 'Exam PINs',    'href' => 'Exam.php',     'icon' => 'pencil-square', 'badge' => '', 'show' => $chk('exam')],
                ],
            ],
            [
                'heading' => 'Messaging',
                'items' => [
                    ['key' => 'bulk_sms', 'label' => 'Bulk SMS',     'href' => 'BulkSMS.php',  'icon' => 'chat-square-text', 'badge' => '', 'show' => $chk('bulk_sms')],
                ],
            ],
        ];

        $out = [];
        foreach ($groups as $g) {
            $vis = array_values(array_filter($g['items'], static function ($it) { return !empty($it['show']); }));
            if ($vis) {
                $g['items'] = $vis;
                $out[] = $g;
            }
        }
        return $out;
    }
}

if (!function_exists('bc_vtu_service_discounts')) {
    function bc_vtu_service_discounts($connection_server, $user) {
        $out = ['airtime' => [], 'electric' => [], 'betting' => []];
        if (!($connection_server instanceof mysqli) || !is_array($user) || empty($user['vendor_id'])) {
            return $out;
        }
        $vid = (int)$user['vendor_id'];
        $lvl = (int)($user['account_level'] ?? 1);
        $tbl = ($lvl === 3) ? 'sas_api_parameter_values' : 'sas_smart_parameter_values';

        $map = [
            'airtime'  => 'sas_airtime_status',
            'electric' => 'sas_electric_status',
            'betting'  => 'sas_betting_status',
        ];
        foreach ($map as $svc => $status_tbl) {
            $sql = "SELECT LOWER(p.product_name) AS pname, v.val_1
                    FROM $tbl v
                    JOIN sas_products p ON v.product_id = p.id AND v.vendor_id = p.vendor_id
                    JOIN sas_apis a ON v.api_id = a.id AND v.vendor_id = a.vendor_id
                    JOIN $status_tbl st ON st.vendor_id = v.vendor_id AND st.product_name = p.product_name AND st.api_id = v.api_id AND st.status = 1
                    WHERE v.vendor_id = '$vid' AND v.status = 1 AND p.status = 1 AND a.status = 1 AND a.api_type = '$svc'";
            $q = @mysqli_query($connection_server, $sql);
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) {
                    $pn = trim((string)($r['pname'] ?? ''));
                    $pct = is_numeric($r['val_1'] ?? null) ? (float)$r['val_1'] : 0.0;
                    if ($pn !== '') {
                        $out[$svc][$pn] = $pct;
                    }
                }
            }
        }
        return $out;
    }
}

if (!function_exists('bc_vtu_recent_targets')) {
    function bc_vtu_recent_targets($connection_server, $user, array $api_types, $include_my_number = false, $limit = 5) {
        $targets = [];
        $seen = [];
        if ($include_my_number && is_array($user)) {
            $my_num = preg_replace('/[^0-9]/', '', (string)($user['phone_number'] ?? ''));
            if (substr($my_num, 0, 3) === '234' && (strlen($my_num) === 13 || strlen($my_num) === 14)) {
                $my_num = '0' . substr($my_num, 3);
            }
            if (strlen($my_num) === 11 && preg_match('/^0[789][01][0-9]{8}$/', $my_num)) {
                $targets[] = ['value' => $my_num, 'label' => 'My Number · ' . $my_num, 'is_self' => true];
                $seen[$my_num] = true;
            }
        }
        if (!($connection_server instanceof mysqli) || !is_array($user) || empty($user['vendor_id']) || empty($user['username'])) {
            return $targets;
        }
        $vid = (int)$user['vendor_id'];
        $uname = mysqli_real_escape_string($connection_server, (string)$user['username']);
        $safe_types = [];
        foreach ($api_types as $t) {
            $t_clean = mysqli_real_escape_string($connection_server, strtolower(trim((string)$t)));
            if ($t_clean !== '') $safe_types[] = "'" . $t_clean . "'";
        }
        if (!$safe_types) return $targets;
        $in_clause = implode(',', $safe_types);
        $sql = "SELECT t.product_unique_id, MAX(t.date) AS last_dt
                FROM sas_transactions t
                LEFT JOIN sas_apis a ON t.api_id = a.id AND t.vendor_id = a.vendor_id
                WHERE t.vendor_id = '$vid' AND t.username = '$uname'
                  AND t.product_unique_id IS NOT NULL AND t.product_unique_id != ''
                  AND (a.api_type IN ($in_clause) OR t.type_alternative LIKE '%" . mysqli_real_escape_string($connection_server, (string)$api_types[0]) . "%')
                GROUP BY t.product_unique_id
                ORDER BY last_dt DESC
                LIMIT 12";
        $q = @mysqli_query($connection_server, $sql);
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                if (count($targets) >= ($limit + ($include_my_number ? 1 : 0))) break;
                $val = trim((string)($r['product_unique_id'] ?? ''));
                if ($val === '' || isset($seen[$val]) || !preg_match('/^[0-9]{5,20}$/', $val)) continue;
                $seen[$val] = true;
                $targets[] = ['value' => $val, 'label' => $val, 'is_self' => false];
            }
        }
        return $targets;
    }
}

if (!function_exists('bc_vtu_shell_styles')) {
    function bc_vtu_shell_styles() {
        static $printed = false;
        if ($printed) return;
        $printed = true;
        ?>
<style data-pkx="vtu-shell">
    .vtu-shell { display: grid; grid-template-columns: 248px minmax(0, 1fr); gap: 20px; align-items: start; }
    .vtu-shell > * { min-width: 0; }
    .vtu-nav {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 18px; padding: 14px;
        box-shadow: 0 6px 20px rgba(15, 23, 42, .05); position: sticky; top: 82px;
    }
    .vtu-nav-sec { font-size: .7rem; font-weight: 800; text-transform: uppercase; letter-spacing: .07em; color: #94a3b8; padding: 10px 10px 6px; }
    .vtu-nav-sec:first-child { padding-top: 2px; }
    .vtu-nav-btn {
        display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%; text-align: left;
        padding: 9px 12px; border-radius: 11px; border: 0; background: transparent;
        color: #334155; font-size: .85rem; font-weight: 600; text-decoration: none;
        transition: all .14s ease; margin-bottom: 3px;
    }
    .vtu-nav-btn:hover { background: #f8fafc; color: #0f172a; text-decoration: none; }
    .vtu-nav-btn.is-active {
        background: color-mix(in srgb, var(--brand, #0f766e) 12%, #fff);
        color: var(--brand, #0f766e); font-weight: 800;
    }
    .vtu-nav-btn .vtu-nav-left { display: inline-flex; align-items: center; gap: 9px; min-width: 0; }
    .vtu-nav-btn .vtu-nav-left i { font-size: 1rem; flex: 0 0 auto; }
    .vtu-badge {
        display: inline-flex; align-items: center; padding: 2px 7px; border-radius: 999px;
        font-size: .62rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase;
        background: rgba(15, 23, 42, .06); color: #475569; flex: none;
    }
    .vtu-nav-btn.is-active .vtu-badge { background: var(--brand, #0f766e); color: var(--brand-fg, #fff); }
    .vtu-mobile-bar {
        display: none; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 10px 14px;
        margin-bottom: 12px; box-shadow: 0 4px 12px rgba(15, 23, 42, .04);
    }
    .vtu-mobile-drawer {
        display: none; background: #fff; border: 1px solid #e2e8f0; border-radius: 16px;
        padding: 12px; margin-bottom: 14px; box-shadow: 0 10px 26px rgba(15, 23, 42, .08);
    }
    .vtu-mobile-drawer.is-open { display: block; }
    .vtu-board-pills { display: none; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
    .vtu-pill-btn {
        display: inline-flex; align-items: center; gap: 7px;
        padding: 8px 14px; border-radius: 999px; font-size: .82rem; font-weight: 700;
        border: 1px solid #e2e8f0; background: #fff; color: #334155; text-decoration: none;
        transition: all .14s ease; box-shadow: 0 2px 6px rgba(15, 23, 42, .03);
    }
    .vtu-pill-btn:hover { border-color: var(--brand, #0f766e); color: var(--brand, #0f766e); text-decoration: none; transform: translateY(-1px); }
    .vtu-pill-btn.is-active { background: var(--brand, #0f766e); border-color: var(--brand, #0f766e); color: var(--brand-fg, #fff); box-shadow: 0 6px 16px -6px var(--brand, #0f766e); }
    .vtu-pill-btn.is-active .vtu-badge { background: rgba(255,255,255,.22); color: var(--brand-fg, #fff); }

    /* Enhanced VTU Purchase Card */
    .vtu-card.pk-bill { border-radius: 22px !important; border: 1px solid #e2e8f0 !important; background: #fff; box-shadow: 0 12px 32px -12px rgba(15, 23, 42, .10) !important; }
    .vtu-mode-bar {
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;
        padding: 12px 22px; background: #f8fafc; border-bottom: 1px solid #e2e8f0;
    }
    .vtu-mode-switch {
        display: inline-flex; background: #e2e8f0; padding: 3px; border-radius: 999px; gap: 3px;
    }
    .vtu-mode-tab {
        display: inline-flex; align-items: center; gap: 6px; padding: 6px 15px; border-radius: 999px;
        font-size: .8rem; font-weight: 700; color: #475569; text-decoration: none; transition: all .14s ease;
    }
    .vtu-mode-tab:hover { color: #0f172a; text-decoration: none; }
    .vtu-mode-tab.is-active { background: var(--brand, #0f766e); color: var(--brand-fg, #fff); box-shadow: 0 3px 10px rgba(15, 23, 42, .16); }

    /* Balance strip inside card */
    .vtu-wallet-inline {
        display: inline-flex; align-items: center; gap: 8px; flex-wrap: wrap;
        background: color-mix(in srgb, var(--brand, #0f766e) 8%, #fff);
        border: 1px solid color-mix(in srgb, var(--brand, #0f766e) 22%, #e2e8f0);
        border-radius: 999px; padding: 3px 6px 3px 11px; font-size: .76rem;
    }
    .vtu-wallet-inline .vtu-bal-amt { font-weight: 800; color: #0f172a; }
    .vtu-wallet-inline .vtu-fund-link {
        display: inline-flex; align-items: center; gap: 4px; padding: 2px 9px; border-radius: 999px;
        background: var(--brand, #0f766e); color: var(--brand-fg, #fff); font-weight: 700; font-size: .72rem; text-decoration: none;
    }
    .vtu-wallet-inline .vtu-fund-link:hover { opacity: .92; text-decoration: none; }

    /* Quick chips (recent numbers & amounts) */
    .vtu-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
    .vtu-amt-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .vtu-chip {
        display: inline-flex; align-items: center; gap: 5px; padding: 5px 11px; border-radius: 999px;
        border: 1px solid #cbd5e1; background: #f8fafc; color: #1e293b; font-size: .77rem; font-weight: 700;
        cursor: pointer; transition: all .12s ease; line-height: 1.25;
    }
    .vtu-chip:hover { border-color: var(--brand, #0f766e); color: var(--brand, #0f766e); background: #fff; }
    .vtu-chip.is-self { background: color-mix(in srgb, var(--brand, #0f766e) 10%, #fff); border-color: color-mix(in srgb, var(--brand, #0f766e) 35%, #cbd5e1); color: var(--brand, #0f766e); }
    .vtu-chip.is-active { background: var(--brand, #0f766e); border-color: var(--brand, #0f766e); color: var(--brand-fg, #fff); }

    /* Live price / discount banner */
    .vtu-price-preview {
        display: none; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;
        margin-top: 8px; padding: 9px 13px; border-radius: 12px;
        background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; font-size: .82rem; font-weight: 700;
    }
    .vtu-price-preview.is-visible { display: flex; }
    .vtu-price-preview.is-low-bal { background: #fffbeb; border-color: #fde68a; color: #92400e; }

    /* Field input group with Digitize keypad & eye toggle */
    .vtu-input-wrap { position: relative; display: flex; align-items: stretch; }
    .vtu-input-wrap .form-control { padding-right: 48px; }
    .vtu-input-wrap.has-two-btns .form-control { padding-right: 88px; }
    .vtu-field-actions {
        position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
        display: inline-flex; align-items: center; gap: 4px; z-index: 4;
    }
    .vtu-icon-btn {
        width: 34px; height: 34px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc;
        color: #475569; display: inline-flex; align-items: center; justify-content: center;
        cursor: pointer; transition: all .12s ease; padding: 0; font-size: .92rem;
    }
    .vtu-icon-btn:hover, .vtu-icon-btn.is-active {
        background: var(--brand, #0f766e); border-color: var(--brand, #0f766e); color: var(--brand-fg, #fff);
    }

    /* Digitize on-screen numeric keypad */
    .vtu-keypad {
        display: none; margin-top: 10px; padding: 12px; border-radius: 16px;
        background: #0f172a; color: #fff; box-shadow: 0 18px 40px -12px rgba(2, 6, 23, .45);
    }
    .vtu-keypad.is-open { display: block; animation: vtuKpIn .16s ease; }
    @keyframes vtuKpIn { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: translateY(0); } }
    .vtu-keypad-head {
        display: flex; align-items: center; justify-content: space-between; gap: 8px;
        margin-bottom: 8px; font-size: .76rem; color: #cbd5e1; font-weight: 700;
    }
    .vtu-keypad-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 7px; }
    .vtu-kp-key {
        border: 1px solid rgba(255, 255, 255, .14); background: rgba(255, 255, 255, .08); color: #fff;
        border-radius: 11px; padding: 11px 6px; font-size: 1.05rem; font-weight: 800; cursor: pointer;
        transition: background .1s ease, transform .08s ease; user-select: none;
    }
    .vtu-kp-key:hover { background: rgba(255, 255, 255, .18); }
    .vtu-kp-key:active { transform: scale(.96); }
    .vtu-kp-key.is-fn { font-size: .82rem; font-weight: 700; background: rgba(255, 255, 255, .04); color: #e2e8f0; }
    .vtu-kp-key.is-done { grid-column: span 3; background: var(--brand, #0f766e); border-color: transparent; font-size: .86rem; padding: 9px; }

    /* Bypass tooltip */
    .vtu-tip-wrap { position: relative; display: inline-flex; align-items: center; gap: 6px; }
    .vtu-tip-btn {
        width: 20px; height: 20px; border-radius: 50%; border: 1px solid #cbd5e1; background: #f1f5f9;
        color: #475569; font-size: .72rem; font-weight: 800; display: inline-flex; align-items: center; justify-content: center;
        cursor: pointer; padding: 0; line-height: 1;
    }
    .vtu-tip-pop {
        display: none; position: absolute; left: 0; bottom: calc(100% + 8px); z-index: 30;
        width: min(290px, 78vw); padding: 10px 12px; border-radius: 12px;
        background: #0f172a; color: #f8fafc; font-size: .76rem; font-weight: 500; line-height: 1.4;
        box-shadow: 0 14px 32px rgba(2, 6, 23, .35);
    }
    .vtu-tip-wrap:hover .vtu-tip-pop,
    .vtu-tip-wrap.is-open .vtu-tip-pop,
    .vtu-tip-btn:focus + .vtu-tip-pop { display: block; }

    /* Speed Complete toggle */
    .vtu-speed-row {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        margin-top: 8px; padding: 8px 12px; border-radius: 11px;
        background: #f8fafc; border: 1px solid #e2e8f0; font-size: .78rem;
    }

    /* Carrier tiles crisp layout */
    .vtu-card .carrier-grid img {
        width: 84px !important; height: 84px !important; object-fit: contain;
        border-radius: 16px !important; border: 2px solid #e2e8f0 !important;
        padding: 8px !important; background: #fff; transition: all .15s ease;
    }
    .vtu-card .carrier-grid img.selected {
        border-color: var(--brand, #0f766e) !important;
        box-shadow: 0 8px 20px -6px color-mix(in srgb, var(--brand, #0f766e) 45%, transparent) !important;
        transform: translateY(-2px);
    }

    @media (max-width: 992px) {
        .vtu-shell { grid-template-columns: 1fr; }
        .vtu-nav { display: none; }
        .vtu-mobile-bar { display: flex; }
        .vtu-board-pills {
            display: flex;
            flex-wrap: nowrap; overflow-x: auto; -webkit-overflow-scrolling: touch;
            scrollbar-width: none; padding-bottom: 4px; margin-bottom: 14px;
        }
        .vtu-board-pills::-webkit-scrollbar { display: none; }
        .vtu-pill-btn { flex: 0 0 auto; white-space: nowrap; }
    }
    @media (max-width: 576px) {
        .vtu-card .carrier-grid { justify-content: flex-start !important; gap: .6rem !important; }
        .vtu-card .carrier-grid img { width: 68px !important; height: 68px !important; padding: 6px !important; }
        .vtu-mode-bar { padding: 10px 14px; }
    }
</style>
        <?php
    }
}

if (!function_exists('bc_vtu_shell_open')) {
    function bc_vtu_shell_open($active_key, array $opts = []) {
        global $connection_server, $get_logged_user_details;
        $vid = (int)($get_logged_user_details['vendor_id'] ?? 0);
        $groups = bc_vtu_menu_groups($vid);
        $bal = function_exists('toDecimal') ? toDecimal($get_logged_user_details['balance'] ?? 0, '2') : number_format((float)($get_logged_user_details['balance'] ?? 0), 2);
        $active_label = 'VTU Services';
        $all_items = [];
        foreach ($groups as $g) {
            foreach ($g['items'] as $it) {
                $all_items[] = $it;
                if ($it['key'] === $active_key) $active_label = $it['label'];
            }
        }
        $pricing = bc_vtu_service_discounts($connection_server ?? null, $get_logged_user_details ?? []);
        $wallet_raw = (float)($get_logged_user_details['balance'] ?? 0);

        bc_vtu_shell_styles();
        ?>
<script>
window.VTU_PRICING = <?php echo json_encode($pricing, JSON_UNESCAPED_SLASHES); ?>;
window.VTU_WALLET_BALANCE = <?php echo json_encode($wallet_raw); ?>;
</script>
<div class="vtu-shell">
    <aside class="vtu-nav" aria-label="VTU services navigation">
        <?php foreach ($groups as $g): ?>
            <div class="vtu-nav-sec"><?php echo htmlspecialchars($g['heading'], ENT_QUOTES, 'UTF-8'); ?></div>
            <?php foreach ($g['items'] as $it): $act = ($it['key'] === $active_key); ?>
                <a href="<?php echo htmlspecialchars($it['href'], ENT_QUOTES, 'UTF-8'); ?>"
                   class="vtu-nav-btn<?php echo $act ? ' is-active' : ''; ?>">
                    <span class="vtu-nav-left">
                        <i class="bi bi-<?php echo htmlspecialchars($it['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i>
                        <span><?php echo htmlspecialchars($it['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                    </span>
                    <?php if (!empty($it['badge'])): ?>
                        <span class="vtu-badge"><?php echo htmlspecialchars($it['badge'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </aside>

    <div class="vtu-main">
        <div class="vtu-mobile-bar">
            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill fw-bold px-3" onclick="var d=document.getElementById('vtuMobileDrawer');if(d){d.classList.toggle('is-open');}">
                <i class="bi bi-list me-1"></i>Services · <?php echo htmlspecialchars($active_label, ENT_QUOTES, 'UTF-8'); ?>
            </button>
            <div class="vtu-wallet-inline">
                <span class="text-muted">Bal:</span>
                <span class="vtu-bal-amt">₦<?php echo htmlspecialchars($bal, ENT_QUOTES, 'UTF-8'); ?></span>
                <a href="Fund.php" class="vtu-fund-link">+ Fund</a>
            </div>
        </div>

        <div class="vtu-mobile-drawer" id="vtuMobileDrawer">
            <?php foreach ($groups as $g): ?>
                <div class="vtu-nav-sec"><?php echo htmlspecialchars($g['heading'], ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="d-grid gap-1 mb-2">
                    <?php foreach ($g['items'] as $it): $act = ($it['key'] === $active_key); ?>
                        <a href="<?php echo htmlspecialchars($it['href'], ENT_QUOTES, 'UTF-8'); ?>"
                           class="vtu-nav-btn<?php echo $act ? ' is-active' : ''; ?>">
                            <span class="vtu-nav-left">
                                <i class="bi bi-<?php echo htmlspecialchars($it['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i>
                                <span><?php echo htmlspecialchars($it['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>
                            <?php if (!empty($it['badge'])): ?>
                                <span class="vtu-badge"><?php echo htmlspecialchars($it['badge'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="vtu-board-pills" aria-label="Quick VTU service switch">
            <?php foreach ($all_items as $it): $act = ($it['key'] === $active_key); ?>
                <a href="<?php echo htmlspecialchars($it['href'], ENT_QUOTES, 'UTF-8'); ?>"
                   class="vtu-pill-btn<?php echo $act ? ' is-active' : ''; ?>">
                    <i class="bi bi-<?php echo htmlspecialchars($it['icon'], ENT_QUOTES, 'UTF-8'); ?>"></i>
                    <span><?php echo htmlspecialchars($it['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php if (!empty($it['badge'])): ?>
                        <span class="vtu-badge"><?php echo htmlspecialchars($it['badge'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
        <?php
    }
}

if (!function_exists('bc_vtu_render_mode_switch')) {
    function bc_vtu_render_mode_switch($family, $active_mode) {
        global $get_logged_user_details;
        $vid = (int)($get_logged_user_details['vendor_id'] ?? 0);
        if ($family === 'airtime') {
            $has_bulk = !function_exists('isServiceEnabled') || isServiceEnabled('bulk_airtime', $vid);
            $single_href = 'Airtime.php';
            $bulk_href = 'BulkAirtime.php';
            $single_lbl = 'Single Airtime';
            $bulk_lbl = 'Bulk Airtime';
        } elseif ($family === 'data') {
            $has_bulk = !function_exists('isServiceEnabled') || isServiceEnabled('bulk_data', $vid);
            $single_href = 'Data.php';
            $bulk_href = 'BulkData.php';
            $single_lbl = 'Single Data';
            $bulk_lbl = 'Bulk Data';
        } else {
            return;
        }
        ?>
        <div class="vtu-mode-bar">
            <?php if ($has_bulk): ?>
            <div class="vtu-mode-switch" role="tablist" aria-label="Switch between single and bulk">
                <a href="<?php echo $single_href; ?>" class="vtu-mode-tab<?php echo ($active_mode === 'single') ? ' is-active' : ''; ?>">
                    <i class="bi bi-person"></i><span><?php echo $single_lbl; ?></span>
                </a>
                <a href="<?php echo $bulk_href; ?>" class="vtu-mode-tab<?php echo ($active_mode === 'bulk') ? ' is-active' : ''; ?>">
                    <i class="bi bi-people-fill"></i><span><?php echo $bulk_lbl; ?></span>
                </a>
            </div>
            <?php else: ?>
            <span class="small fw-bold text-muted"><i class="bi bi-lightning-charge-fill text-primary me-1"></i>Instant VTU</span>
            <?php endif; ?>
            <?php bc_vtu_render_wallet_inline($get_logged_user_details ?? []); ?>
        </div>
        <?php
    }
}

if (!function_exists('bc_vtu_render_wallet_inline')) {
    function bc_vtu_render_wallet_inline($user) {
        $bal = function_exists('toDecimal') ? toDecimal($user['balance'] ?? 0, '2') : number_format((float)($user['balance'] ?? 0), 2);
        ?>
        <span class="vtu-wallet-inline">
            <span class="text-muted fw-semibold">Balance:</span>
            <span class="vtu-bal-amt">₦<?php echo htmlspecialchars($bal, ENT_QUOTES, 'UTF-8'); ?></span>
            <a href="Fund.php" class="vtu-fund-link"><i class="bi bi-plus-circle"></i>Fund Wallet</a>
        </span>
        <?php
    }
}

if (!function_exists('bc_vtu_render_target_chips')) {
    function bc_vtu_render_target_chips(array $targets, $input_id, $is_bulk = false) {
        if (!$targets) return;
        ?>
        <div class="vtu-chips" aria-label="Recent numbers">
            <?php foreach ($targets as $t): ?>
                <button type="button"
                        class="vtu-chip<?php echo !empty($t['is_self']) ? ' is-self' : ''; ?>"
                        data-vtu-fill-target="<?php echo htmlspecialchars($input_id, ENT_QUOTES, 'UTF-8'); ?>"
                        data-vtu-fill-val="<?php echo htmlspecialchars($t['value'], ENT_QUOTES, 'UTF-8'); ?>"
                        data-vtu-fill-bulk="<?php echo $is_bulk ? '1' : '0'; ?>">
                    <i class="bi bi-<?php echo !empty($t['is_self']) ? 'person-check-fill' : 'clock-history'; ?>"></i>
                    <span><?php echo htmlspecialchars($t['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                </button>
            <?php endforeach; ?>
        </div>
        <?php
    }
}

if (!function_exists('bc_vtu_render_amount_chips')) {
    function bc_vtu_render_amount_chips(array $amounts = [100, 200, 500, 1000, 2000, 5000]) {
        ?>
        <div class="vtu-amt-chips" aria-label="Quick amount choices">
            <?php foreach ($amounts as $amt): ?>
                <button type="button" class="vtu-chip" data-vtu-amt="<?php echo (int)$amt; ?>">
                    ₦<?php echo number_format((int)$amt); ?>
                </button>
            <?php endforeach; ?>
        </div>
        <?php
    }
}

if (!function_exists('bc_vtu_render_bypass_control')) {
    function bc_vtu_render_bypass_control($onclick_expr, $is_switch = false) {
        ?>
        <div class="d-flex align-items-center gap-2 mb-3 mt-2">
            <div class="form-check<?php echo $is_switch ? ' form-switch' : ''; ?> mb-0">
                <input id="phone-bypass" onclick="<?php echo htmlspecialchars($onclick_expr, ENT_QUOTES, 'UTF-8'); ?>" type="checkbox" class="form-check-input" />
                <label for="phone-bypass" class="form-check-label small fw-semibold text-muted">
                    Bypass Phone Verification
                </label>
            </div>
            <span class="vtu-tip-wrap">
                <button type="button" class="vtu-tip-btn" aria-label="What is Bypass Phone Verification?" onclick="this.parentElement.classList.toggle('is-open');">?</button>
                <span class="vtu-tip-pop" role="tooltip">Check this when recharging a <strong>ported number</strong> (for example, an MTN number moved to Airtel) so you can pick the carrier manually instead of auto-detecting by prefix.</span>
            </span>
        </div>
        <?php
    }
}

if (!function_exists('bc_vtu_render_pin_field')) {
    function bc_vtu_render_pin_field($force_pin, $auto_submit_btn_id = 'proceedBtn') {
        if ((int)$force_pin !== 1) return;
        ?>
        <div class="mb-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="form-label small fw-bold text-uppercase mb-0" for="transaction-pin">Transaction PIN</label>
                <span class="small text-muted">4 digits</span>
            </div>
            <div class="vtu-input-wrap has-two-btns">
                <input id="transaction-pin"
                       name="pin"
                       type="password"
                       inputmode="numeric"
                       autocomplete="one-time-code"
                       data-lpignore="true"
                       data-1p-ignore="true"
                       data-form-type="other"
                       data-vtu-antiautofill="1"
                       data-vtu-speed-pin="<?php echo htmlspecialchars($auto_submit_btn_id, ENT_QUOTES, 'UTF-8'); ?>"
                       readonly
                       maxlength="4"
                       pattern="[0-9]{4}"
                       class="form-control form-control-lg text-center fw-bold"
                       placeholder="••••"
                       required />
                <div class="vtu-field-actions">
                    <button type="button" class="vtu-icon-btn" id="vtuPinEyeBtn" title="Show or hide PIN" aria-label="Toggle PIN visibility" onclick="window.vtuTogglePinVisibility && window.vtuTogglePinVisibility();">
                        <i class="bi bi-eye" id="vtuPinEyeIcon"></i>
                    </button>
                    <button type="button" class="vtu-icon-btn" data-vtu-kp-open="transaction-pin" title="Open Digitize Keypad" aria-label="Open numeric keypad for PIN">
                        <i class="bi bi-grid-3x3-gap-fill"></i>
                    </button>
                </div>
            </div>
            <div class="vtu-speed-row">
                <label class="form-check-label d-flex align-items-center gap-2 fw-semibold text-dark mb-0" for="vtuSpeedCompleteToggle" style="cursor:pointer;">
                    <i class="bi bi-lightning-charge-fill text-warning"></i>
                    <span>Speed Complete (auto-submit on 4th PIN digit)</span>
                </label>
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" id="vtuSpeedCompleteToggle" checked />
                </div>
            </div>
            <div class="form-text">Your account requires a transaction PIN for every purchase.</div>
        </div>
        <?php
    }
}

if (!function_exists('bc_vtu_render_keypad_html')) {
    function bc_vtu_render_keypad_html() {
        ?>
        <div class="vtu-keypad" id="vtuKeypadBox" aria-hidden="true">
            <div class="vtu-keypad-head">
                <span id="vtuKeypadLabel"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Digitize Keypad</span>
                <button type="button" class="btn btn-sm btn-outline-light py-0 px-2 rounded-pill" onclick="window.vtuCloseKeypad && window.vtuCloseKeypad();">Close</button>
            </div>
            <div class="vtu-keypad-grid">
                <?php foreach (['1','2','3','4','5','6','7','8','9'] as $d): ?>
                    <button type="button" class="vtu-kp-key" data-vtu-kp-key="<?php echo $d; ?>"><?php echo $d; ?></button>
                <?php endforeach; ?>
                <button type="button" class="vtu-kp-key is-fn" data-vtu-kp-fn="clear">Clear</button>
                <button type="button" class="vtu-kp-key" data-vtu-kp-key="0">0</button>
                <button type="button" class="vtu-kp-key is-fn" data-vtu-kp-fn="back"><i class="bi bi-backspace"></i></button>
                <button type="button" class="vtu-kp-key is-done" data-vtu-kp-fn="done">Done</button>
            </div>
        </div>
        <?php
    }
}

if (!function_exists('bc_vtu_shell_close')) {
    function bc_vtu_shell_close($service_type = '', $is_bulk = false) {
        bc_vtu_render_keypad_html();
        ?>
    </div><!-- /.vtu-main -->
</div><!-- /.vtu-shell -->
<script>
(function () {
    'use strict';
    var SVC = <?php echo json_encode((string)$service_type); ?>;
    var IS_BULK = <?php echo $is_bulk ? 'true' : 'false'; ?>;
    var activeKpTarget = null;

    function unlockAutofillGuard(el) {
        if (!el) return;
        if (el.hasAttribute('readonly') && el.getAttribute('data-vtu-antiautofill') === '1') {
            el.removeAttribute('readonly');
        }
    }

    document.querySelectorAll('[data-vtu-antiautofill="1"]').forEach(function (el) {
        ['focus', 'pointerdown', 'touchstart', 'keydown'].forEach(function (ev) {
            el.addEventListener(ev, function () { unlockAutofillGuard(el); }, { passive: true });
        });
        // Clear anything a password manager stuffed in before interaction
        setTimeout(function () {
            if (document.activeElement !== el && el.value && el.getAttribute('data-vtu-preval') !== '1') {
                if (el.id === 'transaction-pin' || /@/.test(el.value)) {
                    el.value = '';
                }
            }
        }, 60);
    });

    function fireInputEvents(el) {
        if (!el) return;
        ['input', 'keyup', 'change'].forEach(function (type) {
            try { el.dispatchEvent(new Event(type, { bubbles: true })); } catch (e) {}
        });
        if (typeof el.onkeyup === 'function') { try { el.onkeyup(); } catch (e) {} }
        if (typeof el.onchange === 'function') { try { el.onchange(); } catch (e) {} }
    }

    function fmtNaira(n) {
        return '₦' + Number(n || 0).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    window.vtuUpdatePricePreview = function () {
        var box = document.getElementById('vtuPricePreview');
        if (!box) return;
        var amtEl = document.getElementById('product-amount');
        if (!amtEl) return;
        var bal = Number(window.VTU_WALLET_BALANCE || 0);

        if (amtEl.tagName === 'SELECT') {
            var opt = amtEl.options[amtEl.selectedIndex];
            var price = opt ? Number(opt.getAttribute('data-price') || 0) : 0;
            if (!price || price <= 0) {
                box.classList.remove('is-visible', 'is-low-bal');
                return;
            }
            var origPrice = opt ? Number(opt.getAttribute('data-original-price') || 0) : 0;
            var isPromo = opt && opt.getAttribute('data-promo') === '1' && origPrice > 0;
            var count = 1;
            if (IS_BULK) {
                var fEl = document.getElementById('filtered-phone-number');
                var nums = fEl && fEl.value ? fEl.value.split(',').filter(Boolean) : [];
                count = Math.max(1, nums.length);
            }
            var total = price * count;
            var low = total > bal;
            box.classList.toggle('is-low-bal', low);
            box.classList.add('is-visible');
            var promoNote = '';
            if (isPromo) {
                var origTotal = origPrice * count;
                var diffTotal = Math.max(0, origTotal - total);
                var pct = origTotal > 0 ? Math.round((diffTotal / origTotal) * 100) : 0;
                promoNote = ' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small">' + fmtNaira(origTotal) + '</del>'
                    + (diffTotal > 0 ? (' <span class="text-success small fw-semibold">(Save ' + fmtNaira(diffTotal) + (pct > 0 ? ' · ' + pct + '% off' : '') + ')</span>') : '');
            }
            box.innerHTML = '<span><i class="bi bi-receipt me-1"></i>You pay: <strong>' + fmtNaira(total) + '</strong>' + promoNote + (IS_BULK && count > 1 ? ' (' + fmtNaira(price) + ' × ' + count + ')' : '') + '</span>'
                + (low ? '<a href="Fund.php" class="text-danger fw-bold text-decoration-underline">Low balance (' + fmtNaira(bal) + ') · Fund</a>' : '<span class="small">Wallet OK</span>');
            return;
        }

        var rawAmt = Number(String(amtEl.value || '').replace(/[^0-9.]/g, ''));
        if (!rawAmt || rawAmt < 100) {
            box.classList.remove('is-visible', 'is-low-bal');
            return;
        }
        var ispEl = document.getElementById('isprovider') || document.getElementById('electricname') || document.getElementById('bettingname');
        var ispRaw = ispEl ? String(ispEl.value || '').toLowerCase().split(',')[0].trim() : '';
        var svcMap = (window.VTU_PRICING && window.VTU_PRICING[SVC]) ? window.VTU_PRICING[SVC] : {};
        var discPct = Number(svcMap[ispRaw] || 0);
        var perPay = Math.max(0, rawAmt - (rawAmt * (discPct / 100)));
        var qty = 1;
        if (IS_BULK) {
            var fb = document.getElementById('filtered-phone-number');
            var arr = fb && fb.value ? fb.value.split(',').filter(Boolean) : [];
            qty = Math.max(1, arr.length);
        }
        var totalPay = perPay * qty;
        var saved = (rawAmt * qty) - totalPay;
        var lowBal = totalPay > bal;
        box.classList.toggle('is-low-bal', lowBal);
        box.classList.add('is-visible');
        var discNote = discPct > 0 ? ' (' + discPct.toFixed(2).replace(/\.00$/, '') + '% discount · Save ' + fmtNaira(saved) + ')' : '';
        box.innerHTML = '<span><i class="bi bi-tag-fill me-1"></i>You pay: <strong>' + fmtNaira(totalPay) + '</strong>' + discNote + '</span>'
            + (lowBal ? '<a href="Fund.php" class="text-danger fw-bold text-decoration-underline">Low balance (' + fmtNaira(bal) + ') · Fund</a>' : '<span class="small">Wallet OK</span>');
    };

    // Amount quick-select chips
    document.querySelectorAll('[data-vtu-amt]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var amtEl = document.getElementById('product-amount');
            if (!amtEl) return;
            unlockAutofillGuard(amtEl);
            amtEl.value = btn.getAttribute('data-vtu-amt');
            document.querySelectorAll('[data-vtu-amt]').forEach(function (b) { b.classList.toggle('is-active', b === btn); });
            fireInputEvents(amtEl);
            window.vtuUpdatePricePreview();
        });
    });

    // Recent numbers / My Number chips
    document.querySelectorAll('[data-vtu-fill-target]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var tid = btn.getAttribute('data-vtu-fill-target');
            var val = btn.getAttribute('data-vtu-fill-val') || '';
            var bulk = btn.getAttribute('data-vtu-fill-bulk') === '1';
            var inp = document.getElementById(tid);
            if (!inp || !val) return;
            unlockAutofillGuard(inp);
            if (bulk) {
                var existing = String(inp.value || '').split(/[\s,]+/).filter(Boolean);
                if (existing.indexOf(val) === -1) existing.push(val);
                inp.value = existing.join(', ');
            } else {
                inp.value = val;
            }
            window.__bcForceImmediateLimitCheck = true;
            fireInputEvents(inp);
            window.vtuUpdatePricePreview();
        });
    });

    // Automated whitespace removal & normalization for VTU numbers/IDs/amounts
    function normalizeVtuSingleText(el, raw) {
        var s = String(raw || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF]+/g, '');
        if (el.id === 'phone-number' && el.tagName === 'INPUT') {
            s = s.replace(/[().-]+/g, '');
            if (/^\+?234[0-9]{10,11}$/.test(s)) {
                s = '0' + s.replace(/^\+?234/, '');
            } else {
                s = s.replace(/^\+/, '');
            }
            if (/^[0-9]+$/.test(s) && s.length > 11) {
                s = s.slice(0, 11);
            }
        } else if (el.id === 'recipientPhone') {
            s = s.replace(/[+()-]+/g, '');
        }
        return s;
    }

    function normalizeVtuBulkText(raw) {
        var parts = String(raw || '').split(/([\r\n,;]+)/);
        for (var i = 0; i < parts.length; i++) {
            if (i % 2 === 1) continue; // separator
            var tok = parts[i].replace(/[\s\u00A0\u200B-\u200D\uFEFF().-]+/g, '');
            if (/^\+?234[0-9]{10,11}$/.test(tok)) {
                tok = '0' + tok.replace(/^\+?234/, '');
            } else {
                tok = tok.replace(/^\+/, '');
            }
            parts[i] = tok;
        }
        return parts.join('');
    }

    function sanitizeVtuFieldElement(el, forceImmediate) {
        if (!el) return;
        var isBulkTextarea = el.tagName === 'TEXTAREA' && (el.id === 'phone-number' || el.id === 'phone-numbers');
        var prev = String(el.value || '');
        var next = isBulkTextarea ? normalizeVtuBulkText(prev) : normalizeVtuSingleText(el, prev);
        if (next !== prev) {
            var start = null;
            try { start = el.selectionStart; } catch (e) {}
            var beforeCursor = (start !== null && start >= 0) ? prev.slice(0, start) : '';
            el.value = next;
            if (start !== null && el.setSelectionRange && document.activeElement === el) {
                var cleanBefore = isBulkTextarea ? normalizeVtuBulkText(beforeCursor) : normalizeVtuSingleText(el, beforeCursor);
                var pos = Math.min(next.length, cleanBefore.length);
                try { el.setSelectionRange(pos, pos); } catch (e) {}
            }
        }
        if (forceImmediate) {
            window.__bcForceImmediateLimitCheck = true;
        }
    }

    var vtuCleanTargets = [];
    ['phone-number', 'iuc-number', 'meter-number', 'customer-id', 'recipientPhone', 'phone-numbers'].forEach(function (fid) {
        var fEl = document.getElementById(fid);
        if (fEl) vtuCleanTargets.push(fEl);
    });
    var amtCleanEl = document.getElementById('product-amount');
    if (amtCleanEl && amtCleanEl.tagName === 'INPUT') {
        vtuCleanTargets.push(amtCleanEl);
    }

    vtuCleanTargets.forEach(function (el) {
        var isBulkTextarea = el.tagName === 'TEXTAREA';
        el.addEventListener('paste', function (e) {
            unlockAutofillGuard(el);
            var cd = e.clipboardData || window.clipboardData;
            if (cd && typeof cd.getData === 'function') {
                var pasted = cd.getData('text');
                if (typeof pasted === 'string') {
                    e.preventDefault();
                    var cur = String(el.value || '');
                    var sPos = cur.length;
                    var ePos = cur.length;
                    try {
                        if (typeof el.selectionStart === 'number') sPos = el.selectionStart;
                        if (typeof el.selectionEnd === 'number') ePos = el.selectionEnd;
                    } catch (err) {}
                    var combined = cur.slice(0, sPos) + pasted + cur.slice(ePos);
                    el.value = isBulkTextarea ? normalizeVtuBulkText(combined) : normalizeVtuSingleText(el, combined);
                    window.__bcForceImmediateLimitCheck = true;
                    fireInputEvents(el);
                    window.vtuUpdatePricePreview();
                    return;
                }
            }
            setTimeout(function () {
                sanitizeVtuFieldElement(el, true);
                fireInputEvents(el);
                window.vtuUpdatePricePreview();
            }, 0);
        });

        el.addEventListener('input', function () {
            if (!isBulkTextarea) {
                sanitizeVtuFieldElement(el, false);
            }
        });
        el.addEventListener('change', function () {
            sanitizeVtuFieldElement(el, true);
        });
        el.addEventListener('blur', function () {
            var before = el.value;
            sanitizeVtuFieldElement(el, true);
            if (el.value !== before) {
                fireInputEvents(el);
                window.vtuUpdatePricePreview();
            }
        });
    });

    // Confirm-step immediate limit verification (Cable / Electric / Betting Step 2)
    window.__bcConfirmStepLimitBlocked = false;
    window.__bcShellLimitBlocked = false;

    function shellGetTargetAndType(vtuForm) {
        if (!vtuForm) return null;
        var pEl = vtuForm.querySelector('#phone-number');
        var iucEl = vtuForm.querySelector('#iuc-number');
        var mtrEl = vtuForm.querySelector('#meter-number');
        var betEl = vtuForm.querySelector('#customer-id');
        var path = (window.location && window.location.pathname || '').toLowerCase();

        if (pEl && pEl.tagName === 'TEXTAREA') {
            var bType = path.indexOf('bulkdata') !== -1 ? 'data' : 'airtime';
            var rawLines = String(pEl.value || '').split(/[\r\n,;]+/).map(function (x) {
                return String(x || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF().-]+/g, '');
            }).filter(function (x) { return x.length === 11 && /^[0-9]+$/.test(x); });
            var uniq = Array.from(new Set(rawLines));
            if (uniq.length > 0) return { bulk: true, ids: uniq, type: bType, inputEl: pEl };
            return null;
        }
        if (pEl) {
            var sVal = String(pEl.value || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF().-]+/g, '');
            var dTypeEl = vtuForm.querySelector('#internet-data-type');
            var sType = (dTypeEl && dTypeEl.value) ? String(dTypeEl.value).toLowerCase() : (path.indexOf('data') !== -1 ? 'data' : 'airtime');
            if (/^[0-9]{11}$/.test(sVal)) return { bulk: false, id: sVal, type: sType, inputEl: pEl };
            return null;
        }
        if (iucEl) {
            var cVal = String(iucEl.value || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF]+/g, '');
            if (/^[0-9]{8,}$/.test(cVal)) return { bulk: false, id: cVal, type: 'cable', inputEl: iucEl };
            return null;
        }
        if (mtrEl) {
            var mVal = String(mtrEl.value || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF]+/g, '');
            if (/^[0-9]{8,}$/.test(mVal)) return { bulk: false, id: mVal, type: 'electric', inputEl: mtrEl };
            return null;
        }
        if (betEl) {
            var bVal = String(betEl.value || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF]+/g, '');
            if (/^[0-9]{8,}$/.test(bVal)) return { bulk: false, id: bVal, type: 'betting', inputEl: betEl };
            return null;
        }
        return null;
    }

    function shellLockBuyButton(vtuForm, targetEl, msg) {
        window.__bcShellLimitBlocked = true;
        if (targetEl) {
            targetEl.classList.add('is-invalid');
            targetEl.classList.remove('is-valid');
        }
        var btn = (vtuForm ? vtuForm.querySelector('#proceedBtn') : null) || document.getElementById('proceedBtn');
        if (btn) {
            btn.disabled = true;
            btn.setAttribute('aria-disabled', 'true');
            btn.style.pointerEvents = 'none';
            btn.style.display = 'none';
            btn.classList.add('btn-secondary');
            btn.classList.remove('btn-success', 'btn-primary');
        }
        var statusSpan = document.getElementById('product-status-span');
        if (statusSpan) {
            var safeMsg = String(msg || 'ABUSE LIMIT: Daily purchase limit reached.').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            statusSpan.innerHTML = '<div class="alert alert-danger py-2 px-3 mb-0 mt-2 fw-bold"><i class="bi bi-shield-exclamation me-1"></i>' + safeMsg + '</div>';
        }
    }

    function shellIsBtnLocked(btn) {
        if (!btn) return false;
        if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') return true;
        if (btn.style && (btn.style.display === 'none' || btn.style.pointerEvents === 'none')) return true;
        if (btn.offsetParent === null) return true;
        return false;
    }

    function shellCheckLimitPromise(info, vtuForm) {
        window.__bcIdLimitCache = window.__bcIdLimitCache || new Map();
        var cacheKey = info.bulk
            ? (info.type + ':bulk:' + info.ids.slice().sort().join(','))
            : (info.type + ':' + info.id);
        var cached = window.__bcIdLimitCache.get(cacheKey);
        if (cached && (Date.now() - cached.ts) < 15000) {
            var blocked = info.bulk ? !cached.all_ok : !!cached.limit_reached;
            if (blocked) shellLockBuyButton(vtuForm, info.inputEl, cached.message);
            else window.__bcShellLimitBlocked = false;
            return Promise.resolve(!blocked);
        }
        var payload = info.bulk ? { ids: info.ids, type: info.type } : { id: info.id, type: info.type };
        return fetch('/web/ajax-check-id-limit.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(payload)
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data && data.status === 'success') {
                if (info.bulk && data.bulk) {
                    var failed = Array.isArray(data.results) ? data.results.filter(function (x) { return x.limit_reached; }).map(function (x) { return x.id; }) : [];
                    var bMsg = failed.length ? ('LIMIT REACHED for: ' + failed.join(', ') + '.') : '';
                    window.__bcIdLimitCache.set(cacheKey, { all_ok: !!data.all_ok, message: bMsg, ts: Date.now() });
                    if (!data.all_ok) {
                        shellLockBuyButton(vtuForm, info.inputEl, bMsg);
                        return false;
                    }
                } else if (!info.bulk) {
                    window.__bcIdLimitCache.set(cacheKey, { limit_reached: !!data.limit_reached, message: data.message || '', ts: Date.now() });
                    if (data.limit_reached) {
                        shellLockBuyButton(vtuForm, info.inputEl, data.message);
                        return false;
                    }
                }
            }
            window.__bcShellLimitBlocked = false;
            return true;
        })
        .catch(function () {
            return true;
        });
    }

    document.querySelectorAll('[data-vtu-confirm-limit-id]').forEach(function (confirmBtn) {
        var cid = String(confirmBtn.getAttribute('data-vtu-confirm-limit-id') || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF]+/g, '');
        var ctype = String(confirmBtn.getAttribute('data-vtu-confirm-limit-type') || '').toLowerCase();
        var statusSpan = document.getElementById('product-status-span');
        if (!cid || !ctype || !/^[0-9]{5,}$/.test(cid)) return;

        var origHtml = confirmBtn.innerHTML;
        var origCls = confirmBtn.className;
        function lockConfirm(msg, isChecking) {
            window.__bcConfirmStepLimitBlocked = true;
            confirmBtn.disabled = true;
            confirmBtn.setAttribute('aria-disabled', 'true');
            confirmBtn.style.pointerEvents = 'none';
            if (!isChecking) {
                confirmBtn.style.display = 'none';
                confirmBtn.classList.remove('btn-primary', 'btn-success');
                confirmBtn.classList.add('btn-secondary');
                confirmBtn.textContent = 'LIMIT REACHED';
                if (statusSpan) {
                    var safeMsg = String(msg || ('ABUSE LIMIT: Limit reached for ' + cid + '.')).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                    statusSpan.innerHTML = '<div class="alert alert-danger py-2 px-3 mb-0 mt-2 fw-bold"><i class="bi bi-shield-exclamation me-1"></i>' + safeMsg + '</div>';
                }
            } else if (statusSpan) {
                statusSpan.innerHTML = '<span class="text-info small">Verifying limits...</span>';
            }
        }
        function unlockConfirm() {
            window.__bcConfirmStepLimitBlocked = false;
            confirmBtn.disabled = false;
            confirmBtn.removeAttribute('aria-disabled');
            confirmBtn.style.display = '';
            confirmBtn.style.pointerEvents = 'auto';
            confirmBtn.className = origCls;
            confirmBtn.innerHTML = origHtml;
            if (statusSpan) statusSpan.innerHTML = '';
        }

        window.__bcIdLimitCache = window.__bcIdLimitCache || new Map();
        var cached = window.__bcIdLimitCache.get(ctype + ':' + cid);
        if (cached && (Date.now() - cached.ts) < 15000) {
            if (cached.limit_reached) lockConfirm(cached.message, false);
            return;
        }

        lockConfirm('', true);
        fetch('/web/ajax-check-id-limit.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ id: cid, type: ctype })
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data && data.status === 'success') {
                window.__bcIdLimitCache.set(ctype + ':' + cid, { limit_reached: !!data.limit_reached, message: data.message || '', ts: Date.now() });
                if (data.limit_reached) {
                    lockConfirm(data.message, false);
                    return;
                }
            }
            unlockConfirm();
        })
        .catch(function () {
            unlockConfirm();
        });
    });

    // Block Enter-key & form submit whenever Buy button is disabled/hidden/locked or limit is hit/unverified
    document.querySelectorAll('.pk-bill form').forEach(function (vtuForm) {
        var allowVerifiedSubmit = false;

        vtuForm.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            var tgt = e.target;
            if (tgt && (tgt.tagName === 'TEXTAREA' || (tgt.tagName === 'BUTTON' && tgt.hasAttribute('formnovalidate')))) return;
            var buyBtn = vtuForm.querySelector('#proceedBtn') || vtuForm.querySelector('[data-vtu-confirm-limit-id]') || vtuForm.querySelector('button[type="submit"]:not([formnovalidate])');
            var limitBlocked = (typeof window.bcIsVtuLimitBlocked === 'function' && window.bcIsVtuLimitBlocked()) || !!window.__bcConfirmStepLimitBlocked || !!window.__bcShellLimitBlocked;
            if (limitBlocked || shellIsBtnLocked(buyBtn)) {
                e.preventDefault();
                e.stopImmediatePropagation();
                return false;
            }
        });

        vtuForm.addEventListener('submit', function (e) {
            vtuCleanTargets.forEach(function (el) {
                if (el.form === vtuForm) sanitizeVtuFieldElement(el, false);
            });
            var submitter = e.submitter || document.activeElement;
            if (submitter && submitter.hasAttribute && submitter.hasAttribute('formnovalidate')) {
                return;
            }
            var buyBtn = vtuForm.querySelector('#proceedBtn') || vtuForm.querySelector('[data-vtu-confirm-limit-id]') || vtuForm.querySelector('button[type="submit"]:not([formnovalidate])');
            var limitBlocked = (typeof window.bcIsVtuLimitBlocked === 'function' && window.bcIsVtuLimitBlocked()) || !!window.__bcConfirmStepLimitBlocked || !!window.__bcShellLimitBlocked;
            if (limitBlocked || shellIsBtnLocked(buyBtn)) {
                e.preventDefault();
                e.stopImmediatePropagation();
                return false;
            }
            if (allowVerifiedSubmit) {
                allowVerifiedSubmit = false;
                return;
            }
            var info = shellGetTargetAndType(vtuForm);
            if (info) {
                window.__bcIdLimitCache = window.__bcIdLimitCache || new Map();
                var cacheKey = info.bulk
                    ? (info.type + ':bulk:' + info.ids.slice().sort().join(','))
                    : (info.type + ':' + info.id);
                var cached = window.__bcIdLimitCache.get(cacheKey);
                if (cached && (Date.now() - cached.ts) < 15000) {
                    var blocked = info.bulk ? !cached.all_ok : !!cached.limit_reached;
                    if (blocked) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        shellLockBuyButton(vtuForm, info.inputEl, cached.message);
                        return false;
                    }
                    return;
                }
                e.preventDefault();
                e.stopImmediatePropagation();
                shellCheckLimitPromise(info, vtuForm).then(function (ok) {
                    if (!ok || shellIsBtnLocked(buyBtn)) return;
                    allowVerifiedSubmit = true;
                    if (typeof vtuForm.requestSubmit === 'function' && buyBtn) {
                        vtuForm.requestSubmit(buyBtn);
                    } else if (buyBtn) {
                        buyBtn.click();
                    } else {
                        vtuForm.submit();
                    }
                });
                return false;
            }
        });
    });

    // Live price sync on input/select changes
    var pAmt = document.getElementById('product-amount');
    if (pAmt) {
        ['input', 'keyup', 'change'].forEach(function (ev) {
            pAmt.addEventListener(ev, window.vtuUpdatePricePreview);
        });
    }
    var pNum = document.getElementById('phone-number');
    if (pNum) {
        ['input', 'keyup', 'change'].forEach(function (ev) {
            pNum.addEventListener(ev, window.vtuUpdatePricePreview);
        });
    }
    var pType = document.getElementById('internet-data-type');
    if (pType) {
        pType.addEventListener('change', window.vtuUpdatePricePreview);
    }

    // PIN visibility toggle
    window.vtuTogglePinVisibility = function () {
        var pin = document.getElementById('transaction-pin');
        var ic = document.getElementById('vtuPinEyeIcon');
        var btn = document.getElementById('vtuPinEyeBtn');
        if (!pin) return;
        unlockAutofillGuard(pin);
        var isPw = pin.type === 'password';
        pin.type = isPw ? 'text' : 'password';
        if (ic) ic.className = isPw ? 'bi bi-eye-slash' : 'bi bi-eye';
        if (btn) btn.classList.toggle('is-active', isPw);
    };

    // Speed Complete (auto-submit on 4th PIN digit when form is ready)
    var speedToggle = document.getElementById('vtuSpeedCompleteToggle');
    if (speedToggle) {
        try {
            var savedSpeed = localStorage.getItem('vtu_speed_complete');
            if (savedSpeed === '0') speedToggle.checked = false;
            speedToggle.addEventListener('change', function () {
                try { localStorage.setItem('vtu_speed_complete', speedToggle.checked ? '1' : '0'); } catch (e) {}
            });
        } catch (e) {}
    }

    function maybeSpeedSubmit(pinEl) {
        if (!pinEl) return;
        var st = document.getElementById('vtuSpeedCompleteToggle');
        if (st && !st.checked) return;
        var digits = String(pinEl.value || '').replace(/[^0-9]/g, '');
        if (digits.length !== 4) return;
        var btnId = pinEl.getAttribute('data-vtu-speed-pin') || 'proceedBtn';
        var btn = document.getElementById(btnId) || (pinEl.form ? pinEl.form.querySelector('button[type="submit"]') : null);
        if (!btn) return;
        if (shellIsBtnLocked(btn)) return;
        if ((typeof window.bcIsVtuLimitBlocked === 'function' && window.bcIsVtuLimitBlocked()) || window.__bcConfirmStepLimitBlocked || window.__bcShellLimitBlocked) return;
        if (pinEl.form && typeof pinEl.form.checkValidity === 'function' && !pinEl.form.checkValidity()) return;
        var info = pinEl.form ? shellGetTargetAndType(pinEl.form) : null;
        if (info) {
            shellCheckLimitPromise(info, pinEl.form).then(function (ok) {
                if (!ok || shellIsBtnLocked(btn)) return;
                if ((typeof window.bcIsVtuLimitBlocked === 'function' && window.bcIsVtuLimitBlocked()) || window.__bcConfirmStepLimitBlocked || window.__bcShellLimitBlocked) return;
                btn.click();
            });
            return;
        }
        setTimeout(function () {
            if (shellIsBtnLocked(btn)) return;
            if ((typeof window.bcIsVtuLimitBlocked === 'function' && window.bcIsVtuLimitBlocked()) || window.__bcConfirmStepLimitBlocked || window.__bcShellLimitBlocked) return;
            btn.click();
        }, 90);
    }

    var pinInput = document.getElementById('transaction-pin');
    if (pinInput) {
        pinInput.addEventListener('input', function () {
            pinInput.value = String(pinInput.value || '').replace(/[^0-9]/g, '').slice(0, 4);
            maybeSpeedSubmit(pinInput);
        });
    }

    // Digitize Keypad controller
    var kpBox = document.getElementById('vtuKeypadBox');
    var kpLabel = document.getElementById('vtuKeypadLabel');
    window.vtuCloseKeypad = function () {
        if (!kpBox) return;
        kpBox.classList.remove('is-open');
        kpBox.setAttribute('aria-hidden', 'true');
        document.querySelectorAll('[data-vtu-kp-open]').forEach(function (b) { b.classList.remove('is-active'); });
        activeKpTarget = null;
    };

    document.querySelectorAll('[data-vtu-kp-open]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var targetId = btn.getAttribute('data-vtu-kp-open');
            var targetEl = document.getElementById(targetId);
            if (!targetEl || !kpBox) return;
            if (activeKpTarget === targetEl && kpBox.classList.contains('is-open')) {
                window.vtuCloseKeypad();
                return;
            }
            activeKpTarget = targetEl;
            unlockAutofillGuard(targetEl);
            document.querySelectorAll('[data-vtu-kp-open]').forEach(function (b) { b.classList.toggle('is-active', b === btn); });
            if (kpLabel) {
                var lbl = targetEl.closest('.mb-3, .mb-4') ? targetEl.closest('.mb-3, .mb-4').querySelector('label') : null;
                kpLabel.innerHTML = '<i class="bi bi-grid-3x3-gap-fill me-1"></i>Digitize Keypad · ' + (lbl ? lbl.textContent.trim() : targetId);
            }
            var anchor = targetEl.closest('.mb-3, .mb-4') || targetEl.parentElement;
            if (anchor && anchor.parentNode) {
                anchor.parentNode.insertBefore(kpBox, anchor.nextSibling);
            }
            kpBox.classList.add('is-open');
            kpBox.setAttribute('aria-hidden', 'false');
        });
    });

    if (kpBox) {
        kpBox.addEventListener('click', function (e) {
            var keyBtn = e.target.closest ? e.target.closest('[data-vtu-kp-key], [data-vtu-kp-fn]') : null;
            if (!keyBtn || !activeKpTarget) return;
            unlockAutofillGuard(activeKpTarget);
            var digit = keyBtn.getAttribute('data-vtu-kp-key');
            var fn = keyBtn.getAttribute('data-vtu-kp-fn');
            if (digit !== null) {
                var maxLen = parseInt(activeKpTarget.getAttribute('maxlength') || '0', 10);
                if (activeKpTarget.id === 'phone-number' && activeKpTarget.tagName === 'INPUT') {
                    maxLen = 11;
                }
                var cur = String(activeKpTarget.value || '');
                if (!maxLen || cur.length < maxLen) {
                    activeKpTarget.value = cur + digit;
                }
            } else if (fn === 'back') {
                activeKpTarget.value = String(activeKpTarget.value || '').slice(0, -1);
            } else if (fn === 'clear') {
                activeKpTarget.value = '';
            } else if (fn === 'done') {
                window.vtuCloseKeypad();
                return;
            }
            fireInputEvents(activeKpTarget);
            window.vtuUpdatePricePreview();
            if (activeKpTarget.id === 'transaction-pin') maybeSpeedSubmit(activeKpTarget);
        });
    }

    // Close tooltip when clicking outside
    document.addEventListener('click', function (e) {
        document.querySelectorAll('.vtu-tip-wrap.is-open').forEach(function (w) {
            if (!w.contains(e.target)) w.classList.remove('is-open');
        });
    });

    setTimeout(window.vtuUpdatePricePreview, 40);
})();
</script>
        <?php
    }
}
