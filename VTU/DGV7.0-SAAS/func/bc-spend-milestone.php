<?php
/**
 * func/bc-spend-milestone.php
 *
 * Spend Milestone Loyalty Engine ("Spend ₦50K, Get 50K Coins!").
 *
 * - Strictly excludes all historical purchases made before `spend_milestone_started_at`
 *   so enabling or resetting the campaign always starts fresh at ₦0.
 * - Counts only verified completed sales (`bc_sql_successful_sale`) that have not been refunded.
 * - Uses `sas_spend_milestone_awards` unique constraint `(vendor_id, username, cycle_started_at, milestone_index)`
 *   so awards are strictly idempotent and race-safe.
 */

if (!function_exists('bc_loyalty_ensure_spend_milestone_schema')) {
    function bc_loyalty_ensure_spend_milestone_schema($connection_server): void
    {
        static $done = false;
        if ($done || !($connection_server instanceof mysqli)) return;
        $done = true;

        @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_spend_milestone_awards (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            vendor_id INT UNSIGNED NOT NULL,
            username VARCHAR(225) NOT NULL,
            cycle_started_at VARCHAR(32) NOT NULL,
            milestone_index INT UNSIGNED NOT NULL,
            spend_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
            coins_awarded INT UNSIGNED NOT NULL DEFAULT 0,
            reference VARCHAR(120) NOT NULL DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_milestone_cycle (vendor_id, username, cycle_started_at, milestone_index),
            INDEX idx_vendor_user (vendor_id, username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
}

if (!function_exists('bc_loyalty_get_spend_milestone_settings')) {
    function bc_loyalty_get_spend_milestone_settings($connection_server, int $vendor_id): array
    {
        $defaults = [
            'enabled'      => true,
            'target_amount'=> 50000.0,
            'reward_coins' => 50000,
            'repeatable'   => true,
            'started_at'   => date('Y-m-d H:i:s'),
        ];
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return $defaults;

        bc_loyalty_ensure_spend_milestone_schema($connection_server);

        // Initialize fresh baseline timestamp using MySQL's own NOW() on first access
        // so old historical transactions before deployment/activation never count.
        @mysqli_query($connection_server, "INSERT IGNORE INTO sas_settings (vendor_id, setting_name, setting_value) VALUES
            ('$vendor_id', 'spend_milestone_enabled', '1'),
            ('$vendor_id', 'spend_milestone_target_amount', '50000'),
            ('$vendor_id', 'spend_milestone_reward_coins', '50000'),
            ('$vendor_id', 'spend_milestone_repeatable', '1'),
            ('$vendor_id', 'spend_milestone_started_at', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'))");

        $map = [];
        $q = @mysqli_query($connection_server, "SELECT setting_name, setting_value FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name IN (
            'spend_milestone_enabled','spend_milestone_target_amount','spend_milestone_reward_coins','spend_milestone_repeatable','spend_milestone_started_at'
        )");
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $map[$r['setting_name']] = (string)$r['setting_value'];
            }
        }

        $target = isset($map['spend_milestone_target_amount']) ? (float)$map['spend_milestone_target_amount'] : 50000.0;
        if (!is_finite($target) || $target <= 0) $target = 50000.0;

        $reward = isset($map['spend_milestone_reward_coins']) ? (int)$map['spend_milestone_reward_coins'] : 50000;
        if ($reward < 0) $reward = 0;

        $started = trim($map['spend_milestone_started_at'] ?? '');
        if ($started === '' || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $started)) {
            @mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value)
                VALUES ('$vendor_id', 'spend_milestone_started_at', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'))
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $q2 = @mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name='spend_milestone_started_at' LIMIT 1");
            $r2 = $q2 ? mysqli_fetch_assoc($q2) : null;
            $started = $r2['setting_value'] ?? date('Y-m-d H:i:s');
        }

        return [
            'enabled'       => (($map['spend_milestone_enabled'] ?? '1') === '1'),
            'target_amount' => $target,
            'reward_coins'  => $reward,
            'repeatable'    => (($map['spend_milestone_repeatable'] ?? '1') === '1'),
            'started_at'    => $started,
        ];
    }
}

if (!function_exists('bc_loyalty_reset_spend_milestone')) {
    function bc_loyalty_reset_spend_milestone($connection_server, int $vendor_id): string
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return date('Y-m-d H:i:s');
        bc_loyalty_ensure_spend_milestone_schema($connection_server);
        @mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value)
            VALUES ('$vendor_id', 'spend_milestone_started_at', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'))
            ON DUPLICATE KEY UPDATE setting_value = DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')");
        $q = @mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name='spend_milestone_started_at' LIMIT 1");
        $r = $q ? mysqli_fetch_assoc($q) : null;
        return (string)($r['setting_value'] ?? date('Y-m-d H:i:s'));
    }
}

if (!function_exists('bc_loyalty_sale_sql_condition')) {
    function bc_loyalty_sale_sql_condition(string $alias = 't'): string
    {
        $p = $alias === '' ? '' : rtrim($alias, '.') . '.';
        $base = function_exists('bc_sql_successful_sale')
            ? bc_sql_successful_sale($alias)
            : "{$p}status=1 AND {$p}balance_after < {$p}balance_before AND {$p}type_alternative NOT LIKE '%refund%' AND {$p}product_unique_id NOT LIKE '%refund%' AND {$p}type_alternative NOT LIKE '%reversal%' AND {$p}type_alternative NOT LIKE '%credit%' AND {$p}type_alternative NOT LIKE '%received%' AND {$p}type_alternative NOT LIKE '%commission%' AND {$p}product_unique_id NOT IN ('wallet_funding','manual_funding','wallet_credit') AND {$p}product_unique_id NOT LIKE '%transfer%'";
        return "($base)
            AND LOWER(COALESCE({$p}type_alternative,'')) NOT LIKE '%withdrawal%'
            AND LOWER(COALESCE({$p}type_alternative,'')) NOT LIKE '%bank transfer%'
            AND LOWER(COALESCE({$p}type_alternative,'')) NOT LIKE '%payout%'
            AND LOWER(COALESCE({$p}type_alternative,'')) NOT LIKE '%shared fund%'
            AND LOWER(COALESCE({$p}type_alternative,'')) NOT LIKE '%share fund%'
            AND LOWER(COALESCE({$p}product_unique_id,'')) NOT LIKE '%withdrawal%'
            AND LOWER(COALESCE({$p}product_unique_id,'')) NOT LIKE '%payout%'
            AND LOWER(COALESCE({$p}product_unique_id,'')) NOT LIKE '%share_fund%'";
    }
}

if (!function_exists('bc_loyalty_refund_not_exists_sql')) {
    function bc_loyalty_refund_not_exists_sql(string $tx_alias = 't', string $ref_alias = 'r'): string
    {
        return "NOT EXISTS (
            SELECT 1 FROM sas_transactions $ref_alias
            WHERE $ref_alias.vendor_id = $tx_alias.vendor_id
              AND LOWER($ref_alias.username) = LOWER($tx_alias.username)
              AND (
                  LOWER(COALESCE($ref_alias.type_alternative,'')) LIKE '%refund%'
                  OR LOWER(COALESCE($ref_alias.type_alternative,'')) LIKE '%reversal%'
                  OR LOWER(COALESCE($ref_alias.type_alternative,'')) LIKE '%withdrawal rejection%'
                  OR LOWER(COALESCE($ref_alias.product_unique_id,'')) LIKE '%refund%'
              )
              AND (
                  $ref_alias.description LIKE CONCAT('%', $tx_alias.reference, '%')
                  OR $ref_alias.api_reference = $tx_alias.reference
                  OR $ref_alias.reference = CONCAT($tx_alias.reference, '-RF')
              )
        )";
    }
}

if (!function_exists('bc_loyalty_query_qualifying_spend')) {
    function bc_loyalty_query_qualifying_spend($connection_server, int $vendor_id, string $username, string $started_at): float
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || trim($username) === '') return 0.0;
        $u_esc = mysqli_real_escape_string($connection_server, strtolower(trim($username)));
        $dt_esc = mysqli_real_escape_string($connection_server, $started_at);

        $sale_sql = bc_loyalty_sale_sql_condition('t');
        $no_refund_sql = bc_loyalty_refund_not_exists_sql('t', 'r');

        $sql = "SELECT COALESCE(SUM(t.discounted_amount), 0) AS total_spend
                FROM sas_transactions t
                WHERE t.vendor_id = '$vendor_id'
                  AND LOWER(t.username) = '$u_esc'
                  AND t.date >= '$dt_esc'
                  AND $sale_sql
                  AND $no_refund_sql";
        $q = @mysqli_query($connection_server, $sql);
        if ($q && ($row = mysqli_fetch_assoc($q))) {
            return max(0.0, (float)$row['total_spend']);
        }
        return 0.0;
    }
}

if (!function_exists('bc_loyalty_evaluate_spend_milestone')) {
    function bc_loyalty_evaluate_spend_milestone($connection_server, int $vendor_id, string $username, string $trigger_ref = ''): int
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return 0;
        $username = strtolower(trim($username));
        if ($username === '') return 0;

        if (function_exists('isServiceEnabled') && !isServiceEnabled('vtu_coins', $vendor_id)) {
            return 0;
        }

        $cfg = bc_loyalty_get_spend_milestone_settings($connection_server, $vendor_id);
        if (!$cfg['enabled'] || $cfg['target_amount'] <= 0 || $cfg['reward_coins'] <= 0) {
            return 0;
        }

        $total_spend = bc_loyalty_query_qualifying_spend($connection_server, $vendor_id, $username, $cfg['started_at']);
        if ($total_spend < $cfg['target_amount']) {
            return 0;
        }

        $eligible = (int)floor(($total_spend + 0.0001) / $cfg['target_amount']);
        if (!$cfg['repeatable']) {
            $eligible = min(1, $eligible);
        }
        if ($eligible <= 0) return 0;

        $u_esc = mysqli_real_escape_string($connection_server, $username);
        $dt_esc = mysqli_real_escape_string($connection_server, $cfg['started_at']);
        $q_max = @mysqli_query($connection_server, "SELECT COALESCE(MAX(milestone_index), 0) AS max_idx FROM sas_spend_milestone_awards WHERE vendor_id='$vendor_id' AND username='$u_esc' AND cycle_started_at='$dt_esc'");
        $already = ($q_max && ($rm = mysqli_fetch_assoc($q_max))) ? (int)$rm['max_idx'] : 0;

        if ($eligible <= $already) {
            return 0;
        }

        $total_newly_awarded = 0;
        $reward = (int)$cfg['reward_coins'];
        $ref_esc = mysqli_real_escape_string($connection_server, mb_substr($trigger_ref, 0, 120));

        for ($idx = $already + 1; $idx <= $eligible; $idx++) {
            $milestone_spend = number_format($idx * $cfg['target_amount'], 2, '.', '');
            $ok = @mysqli_query($connection_server, "INSERT IGNORE INTO sas_spend_milestone_awards
                (vendor_id, username, cycle_started_at, milestone_index, spend_amount, coins_awarded, reference)
                VALUES ('$vendor_id', '$u_esc', '$dt_esc', '$idx', '$milestone_spend', '$reward', '$ref_esc')");
            if ($ok && mysqli_affected_rows($connection_server) === 1) {
                $stmt_pt = mysqli_prepare($connection_server, "INSERT INTO sas_points_log (vendor_id, username, point_amount, log_type) VALUES (?, ?, ?, 'SPEND_MILESTONE_BONUS')");
                if ($stmt_pt) {
                    mysqli_stmt_bind_param($stmt_pt, "isi", $vendor_id, $username, $reward);
                    mysqli_stmt_execute($stmt_pt);
                    mysqli_stmt_close($stmt_pt);
                }
                $total_newly_awarded += $reward;
            }
        }

        if ($total_newly_awarded > 0) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $fmt_coins = number_format($total_newly_awarded);
                $fmt_target = number_format($cfg['target_amount']);
                $_SESSION['bonus_message'] = "🎉 Milestone Unlocked! You spent ₦{$fmt_target} and earned {$fmt_coins} VTU Coins!";
            }
            if (function_exists('bc_maybe_send_coin_guide_email')) {
                bc_maybe_send_coin_guide_email($vendor_id, $username);
            }
        }

        return $total_newly_awarded;
    }
}

if (!function_exists('bc_loyalty_get_user_spend_progress')) {
    function bc_loyalty_get_user_spend_progress($connection_server, int $vendor_id, string $username): array
    {
        $cfg = bc_loyalty_get_spend_milestone_settings($connection_server, $vendor_id);
        $username = strtolower(trim($username));

        $total_spend = bc_loyalty_query_qualifying_spend($connection_server, $vendor_id, $username, $cfg['started_at']);

        $u_esc = mysqli_real_escape_string($connection_server, $username);
        $dt_esc = mysqli_real_escape_string($connection_server, $cfg['started_at']);
        $q_aw = @mysqli_query($connection_server, "SELECT COUNT(*) AS cnt, COALESCE(SUM(coins_awarded), 0) AS coins_sum FROM sas_spend_milestone_awards WHERE vendor_id='$vendor_id' AND username='$u_esc' AND cycle_started_at='$dt_esc'");
        $aw = ($q_aw && ($ra = mysqli_fetch_assoc($q_aw))) ? $ra : ['cnt' => 0, 'coins_sum' => 0];

        $target = max(1.0, (float)$cfg['target_amount']);
        $milestones_done = (int)($aw['cnt'] ?? 0);
        if ($cfg['repeatable']) {
            $cycle_spend = $total_spend - ($milestones_done * $target);
            if ($cycle_spend < 0) $cycle_spend = 0.0;
            if ($cycle_spend > $target) $cycle_spend = fmod($total_spend, $target);
        } else {
            $cycle_spend = min($total_spend, $target);
        }
        $remaining = max(0.0, $target - $cycle_spend);
        $pct = ($milestones_done >= 1 && !$cfg['repeatable'])
            ? 100
            : (int)min(100, round(($cycle_spend / $target) * 100));

        return [
            'enabled'            => $cfg['enabled'],
            'target_amount'      => $cfg['target_amount'],
            'reward_coins'       => $cfg['reward_coins'],
            'repeatable'         => $cfg['repeatable'],
            'started_at'         => $cfg['started_at'],
            'total_spend'        => round($total_spend, 2),
            'current_cycle_spend'=> round($cycle_spend, 2),
            'remaining_amount'   => round($remaining, 2),
            'percent'            => $pct,
            'milestones_awarded' => $milestones_done,
            'coins_awarded'      => (int)($aw['coins_sum'] ?? 0),
        ];
    }
}

if (!function_exists('bc_loyalty_admin_get_summary')) {
    function bc_loyalty_admin_get_summary($connection_server, int $vendor_id): array
    {
        $cfg = bc_loyalty_get_spend_milestone_settings($connection_server, $vendor_id);
        $summary = [
            'cfg'                       => $cfg,
            'total_campaign_spend'      => 0.0,
            'total_all_time_spend'      => 0.0,
            'active_spenders'           => 0,
            'total_coins_earned'        => 0,
            'spend_bonus_coins'         => 0,
            'daily_bonus_coins'         => 0,
            'referral_bonus_coins'      => 0,
            'coins_converted'           => 0,
            'coins_pending_conversion'  => 0,
            'milestones_unlocked_cycle' => 0,
            'milestone_coins_cycle'     => 0,
        ];
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return $summary;

        $dt_esc = mysqli_real_escape_string($connection_server, $cfg['started_at']);
        $sale_sql = bc_loyalty_sale_sql_condition('t');
        $no_refund_sql = bc_loyalty_refund_not_exists_sql('t', 'r');

        $q_camp = @mysqli_query($connection_server, "SELECT COALESCE(SUM(t.discounted_amount), 0) AS s, COUNT(DISTINCT LOWER(t.username)) AS u
            FROM sas_transactions t
            WHERE t.vendor_id='$vendor_id' AND t.date >= '$dt_esc' AND $sale_sql
              AND $no_refund_sql");
        if ($q_camp && ($rc = mysqli_fetch_assoc($q_camp))) {
            $summary['total_campaign_spend'] = max(0.0, (float)($rc['s'] ?? 0));
            $summary['active_spenders'] = (int)($rc['u'] ?? 0);
        }

        $q_all = @mysqli_query($connection_server, "SELECT COALESCE(SUM(t.discounted_amount), 0) AS s
            FROM sas_transactions t
            WHERE t.vendor_id='$vendor_id' AND $sale_sql
              AND $no_refund_sql");
        if ($q_all && ($ra = mysqli_fetch_assoc($q_all))) {
            $summary['total_all_time_spend'] = max(0.0, (float)($ra['s'] ?? 0));
        }

        $q_pts = @mysqli_query($connection_server, "SELECT
                COALESCE(SUM(CASE WHEN point_amount > 0 THEN point_amount ELSE 0 END), 0) AS earned_all,
                COALESCE(SUM(CASE WHEN log_type = 'SPEND_MILESTONE_BONUS' THEN point_amount ELSE 0 END), 0) AS spend_coins,
                COALESCE(SUM(CASE WHEN log_type = 'DAILY_PURCHASE_BONUS' THEN point_amount ELSE 0 END), 0) AS daily_coins,
                COALESCE(SUM(CASE WHEN log_type IN ('REFERRAL_BONUS','REFERRAL_UNLOCK','REFERRAL_REVERSAL') THEN point_amount ELSE 0 END), 0) AS ref_coins
            FROM sas_points_log WHERE vendor_id='$vendor_id'");
        if ($q_pts && ($rp = mysqli_fetch_assoc($q_pts))) {
            $summary['total_coins_earned']   = max(0, (int)($rp['earned_all'] ?? 0));
            $summary['spend_bonus_coins']    = max(0, (int)($rp['spend_coins'] ?? 0));
            $summary['daily_bonus_coins']    = max(0, (int)($rp['daily_coins'] ?? 0));
            $summary['referral_bonus_coins'] = max(0, (int)($rp['ref_coins'] ?? 0));
        }

        $q_conv = @mysqli_query($connection_server, "SELECT
                COALESCE(SUM(CASE WHEN status='approved' THEN points ELSE 0 END), 0) AS approved_pts,
                COALESCE(SUM(CASE WHEN status='pending' THEN points ELSE 0 END), 0) AS pending_pts
            FROM sas_conversions WHERE vendor_id='$vendor_id'");
        if ($q_conv && ($rv = mysqli_fetch_assoc($q_conv))) {
            $summary['coins_converted']          = max(0, (int)($rv['approved_pts'] ?? 0));
            $summary['coins_pending_conversion'] = max(0, (int)($rv['pending_pts'] ?? 0));
        }

        $q_ms = @mysqli_query($connection_server, "SELECT COUNT(*) AS unlocks, COALESCE(SUM(coins_awarded), 0) AS coins
            FROM sas_spend_milestone_awards WHERE vendor_id='$vendor_id' AND cycle_started_at='$dt_esc'");
        if ($q_ms && ($rm = mysqli_fetch_assoc($q_ms))) {
            $summary['milestones_unlocked_cycle'] = (int)($rm['unlocks'] ?? 0);
            $summary['milestone_coins_cycle']     = (int)($rm['coins'] ?? 0);
        }

        return $summary;
    }
}

if (!function_exists('bc_loyalty_admin_list_users')) {
    function bc_loyalty_admin_list_users($connection_server, int $vendor_id, string $search = '', string $sort = 'campaign_spend', int $page = 1, int $per_page = 25): array
    {
        $cfg = bc_loyalty_get_spend_milestone_settings($connection_server, $vendor_id);
        $out = ['cfg' => $cfg, 'rows' => [], 'total' => 0, 'page' => max(1, $page), 'per_page' => max(1, $per_page), 'pages' => 1];
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) return $out;

        $dt_esc = mysqli_real_escape_string($connection_server, $cfg['started_at']);
        $sale_sql = bc_loyalty_sale_sql_condition('t');
        $no_refund_sql = bc_loyalty_refund_not_exists_sql('t', 'r');

        $camp_by_user = [];
        $q_camp = @mysqli_query($connection_server, "SELECT LOWER(t.username) AS uname, COALESCE(SUM(t.discounted_amount), 0) AS spend, COUNT(*) AS tx_cnt, MAX(t.date) AS last_tx
            FROM sas_transactions t
            WHERE t.vendor_id='$vendor_id' AND t.date >= '$dt_esc' AND $sale_sql
              AND $no_refund_sql
            GROUP BY LOWER(t.username)");
        if ($q_camp) {
            while ($r = mysqli_fetch_assoc($q_camp)) {
                $camp_by_user[$r['uname']] = [
                    'spend'   => max(0.0, (float)$r['spend']),
                    'tx_cnt'  => (int)$r['tx_cnt'],
                    'last_tx' => (string)($r['last_tx'] ?? ''),
                ];
            }
        }

        $coins_by_user = [];
        $q_pts = @mysqli_query($connection_server, "SELECT LOWER(username) AS uname,
                COALESCE(SUM(point_amount), 0) AS net_raw,
                COALESCE(SUM(CASE WHEN point_amount > 0 THEN point_amount ELSE 0 END), 0) AS earned_total,
                COALESCE(SUM(CASE WHEN log_type='SPEND_MILESTONE_BONUS' THEN point_amount ELSE 0 END), 0) AS spend_coins,
                COALESCE(SUM(CASE WHEN log_type='DAILY_PURCHASE_BONUS' THEN point_amount ELSE 0 END), 0) AS daily_coins,
                COALESCE(SUM(CASE WHEN log_type IN ('REFERRAL_BONUS','REFERRAL_UNLOCK','REFERRAL_REVERSAL') THEN point_amount ELSE 0 END), 0) AS ref_coins
            FROM sas_points_log WHERE vendor_id='$vendor_id' GROUP BY LOWER(username)");
        if ($q_pts) {
            while ($r = mysqli_fetch_assoc($q_pts)) {
                $coins_by_user[$r['uname']] = [
                    'net_raw'      => (int)$r['net_raw'],
                    'earned_total' => max(0, (int)$r['earned_total']),
                    'spend_coins'  => max(0, (int)$r['spend_coins']),
                    'daily_coins'  => max(0, (int)$r['daily_coins']),
                    'ref_coins'    => max(0, (int)$r['ref_coins']),
                ];
            }
        }

        $awards_by_user = [];
        $q_aw = @mysqli_query($connection_server, "SELECT LOWER(username) AS uname, COUNT(*) AS cnt, COALESCE(SUM(coins_awarded), 0) AS coins_sum
            FROM sas_spend_milestone_awards WHERE vendor_id='$vendor_id' AND cycle_started_at='$dt_esc' GROUP BY LOWER(username)");
        if ($q_aw) {
            while ($r = mysqli_fetch_assoc($q_aw)) {
                $awards_by_user[$r['uname']] = ['cnt' => (int)$r['cnt'], 'coins_sum' => (int)$r['coins_sum']];
            }
        }

        $conv_by_user = [];
        $q_conv = @mysqli_query($connection_server, "SELECT LOWER(username) AS uname,
                COALESCE(SUM(CASE WHEN status='pending' THEN points ELSE 0 END), 0) AS pending_pts,
                COALESCE(SUM(CASE WHEN status='approved' THEN points ELSE 0 END), 0) AS approved_pts
            FROM sas_conversions WHERE vendor_id='$vendor_id' GROUP BY LOWER(username)");
        if ($q_conv) {
            while ($r = mysqli_fetch_assoc($q_conv)) {
                $conv_by_user[$r['uname']] = ['pending' => (int)$r['pending_pts'], 'approved' => (int)$r['approved_pts']];
            }
        }

        $where = "vendor_id='$vendor_id'";
        $search_trim = trim($search);
        if ($search_trim !== '') {
            $s_esc = mysqli_real_escape_string($connection_server, $search_trim);
            $where .= " AND (username LIKE '%$s_esc%' OR email LIKE '%$s_esc%' OR firstname LIKE '%$s_esc%' OR lastname LIKE '%$s_esc%' OR phone_number LIKE '%$s_esc%')";
        }

        $users = [];
        $q_u = @mysqli_query($connection_server, "SELECT id, username, firstname, lastname, email, balance, status FROM sas_users WHERE $where");
        $target = max(1.0, (float)$cfg['target_amount']);
        if ($q_u) {
            while ($u = mysqli_fetch_assoc($q_u)) {
                $ukey = strtolower(trim((string)$u['username']));
                $camp = $camp_by_user[$ukey] ?? ['spend' => 0.0, 'tx_cnt' => 0, 'last_tx' => ''];
                $cinfo = $coins_by_user[$ukey] ?? ['net_raw' => 0, 'earned_total' => 0, 'spend_coins' => 0, 'daily_coins' => 0, 'ref_coins' => 0];
                $aw = $awards_by_user[$ukey] ?? ['cnt' => 0, 'coins_sum' => 0];
                $cv = $conv_by_user[$ukey] ?? ['pending' => 0, 'approved' => 0];

                $total_spend = $camp['spend'];
                $milestones_done = $aw['cnt'];
                if ($cfg['repeatable']) {
                    $cycle_spend = $total_spend - ($milestones_done * $target);
                    if ($cycle_spend < 0) $cycle_spend = 0.0;
                    if ($cycle_spend > $target) $cycle_spend = fmod($total_spend, $target);
                } else {
                    $cycle_spend = min($total_spend, $target);
                }
                $pct = ($milestones_done >= 1 && !$cfg['repeatable']) ? 100 : (int)min(100, round(($cycle_spend / $target) * 100));

                $users[] = [
                    'id'                      => (int)$u['id'],
                    'username'                => (string)$u['username'],
                    'fullname'                => trim((string)$u['firstname'] . ' ' . (string)$u['lastname']),
                    'email'                   => (string)$u['email'],
                    'balance'                 => (float)$u['balance'],
                    'status'                  => (int)$u['status'],
                    'campaign_spend'          => round($total_spend, 2),
                    'campaign_tx_count'       => $camp['tx_cnt'],
                    'last_tx_date'            => $camp['last_tx'],
                    'current_cycle_spend'     => round($cycle_spend, 2),
                    'remaining_amount'        => round(max(0.0, $target - $cycle_spend), 2),
                    'percent'                 => $pct,
                    'milestones_awarded'      => $milestones_done,
                    'milestone_coins_cycle'   => $aw['coins_sum'],
                    'total_coins_earned'      => $cinfo['earned_total'],
                    'spend_coins_earned'      => $cinfo['spend_coins'],
                    'daily_coins_earned'      => $cinfo['daily_coins'],
                    'referral_coins_earned'   => $cinfo['ref_coins'],
                    'pending_coins'           => $cv['pending'],
                    'approved_coins'          => $cv['approved'],
                    'net_raw_coins'           => max(0, $cinfo['net_raw'] - $cv['pending']),
                ];
            }
        }

        usort($users, function ($a, $b) use ($sort) {
            switch ($sort) {
                case 'coins_earned':
                    $cmp = $b['total_coins_earned'] <=> $a['total_coins_earned'];
                    return $cmp !== 0 ? $cmp : ($b['campaign_spend'] <=> $a['campaign_spend']);
                case 'net_coins':
                    $cmp = $b['net_raw_coins'] <=> $a['net_raw_coins'];
                    return $cmp !== 0 ? $cmp : ($b['total_coins_earned'] <=> $a['total_coins_earned']);
                case 'milestones':
                    $cmp = $b['milestones_awarded'] <=> $a['milestones_awarded'];
                    return $cmp !== 0 ? $cmp : ($b['campaign_spend'] <=> $a['campaign_spend']);
                case 'username':
                    return strcasecmp($a['username'], $b['username']);
                case 'campaign_spend':
                default:
                    $cmp = $b['campaign_spend'] <=> $a['campaign_spend'];
                    if ($cmp !== 0) return $cmp;
                    $cmp2 = $b['total_coins_earned'] <=> $a['total_coins_earned'];
                    return $cmp2 !== 0 ? $cmp2 : strcasecmp($a['username'], $b['username']);
            }
        });

        $total = count($users);
        $per_page = max(1, $per_page);
        $pages = max(1, (int)ceil($total / $per_page));
        $page = max(1, min($pages, $page));
        $slice = array_slice($users, ($page - 1) * $per_page, $per_page);

        if (file_exists(__DIR__ . '/bc-referral-coins.php')) {
            require_once __DIR__ . '/bc-referral-coins.php';
        }
        foreach ($slice as &$row) {
            $row['all_time_spend'] = bc_loyalty_query_qualifying_spend($connection_server, $vendor_id, $row['username'], '1970-01-01 00:00:00');
            $legacy_hold = 0;
            if (function_exists('bc_referral_legacy_hold')) {
                try {
                    bc_reward_schema();
                    $legacy_hold = (int)bc_referral_legacy_hold($vendor_id, $row['username']);
                } catch (Throwable $e) {
                    $legacy_hold = 0;
                }
            }
            $row['available_coins'] = max(0, $row['net_raw_coins'] - $legacy_hold);
        }
        unset($row);

        $out['rows'] = $slice;
        $out['total'] = $total;
        $out['page'] = $page;
        $out['pages'] = $pages;
        return $out;
    }
}

if (!function_exists('bc_loyalty_admin_get_user_flow')) {
    function bc_loyalty_admin_get_user_flow($connection_server, int $vendor_id, string $username, int $tx_limit = 100, int $coin_limit = 100): ?array
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || trim($username) === '') return null;
        $u_esc = mysqli_real_escape_string($connection_server, strtolower(trim($username)));
        $q_u = @mysqli_query($connection_server, "SELECT id, username, firstname, lastname, email, phone_number, balance, reg_date, status FROM sas_users WHERE vendor_id='$vendor_id' AND LOWER(username)='$u_esc' LIMIT 1");
        $user = ($q_u) ? mysqli_fetch_assoc($q_u) : null;
        if (!$user) return null;

        $exact_username = (string)$user['username'];
        $progress = bc_loyalty_get_user_spend_progress($connection_server, $vendor_id, $exact_username);
        $all_time_spend = bc_loyalty_query_qualifying_spend($connection_server, $vendor_id, $exact_username, '1970-01-01 00:00:00');

        $dt_esc = mysqli_real_escape_string($connection_server, $progress['started_at']);
        $sale_sql = bc_loyalty_sale_sql_condition('t');
        $no_refund_sql = bc_loyalty_refund_not_exists_sql('t', 'r');

        // Chronological qualifying spend flow since campaign start so running totals & milestone crossings are exact
        $flow_asc = [];
        $q_tx = @mysqli_query($connection_server, "SELECT t.reference, t.product_unique_id, t.type_alternative, t.amount, t.discounted_amount, t.balance_before, t.balance_after, t.description, t.mode, t.date
            FROM sas_transactions t
            WHERE t.vendor_id='$vendor_id' AND LOWER(t.username)='$u_esc' AND t.date >= '$dt_esc' AND $sale_sql
              AND $no_refund_sql
            ORDER BY t.date ASC");
        $running = 0.0;
        $target = max(1.0, (float)$progress['target_amount']);
        $prev_tier = 0;
        if ($q_tx) {
            while ($tx = mysqli_fetch_assoc($q_tx)) {
                $amt = (float)$tx['discounted_amount'];
                $running += $amt;
                $new_tier = (int)floor(($running + 0.0001) / $target);
                if (!$progress['repeatable']) $new_tier = min(1, $new_tier);
                $unlocked_now = ($new_tier > $prev_tier) ? ($new_tier - $prev_tier) : 0;
                $prev_tier = $new_tier;
                $tx['running_spend'] = round($running, 2);
                $tx['milestones_unlocked_here'] = $unlocked_now;
                $flow_asc[] = $tx;
            }
        }
        $spend_transactions = array_slice(array_reverse($flow_asc), 0, max(1, $tx_limit));

        // Points breakdown
        $q_pts_sum = @mysqli_query($connection_server, "SELECT
                COALESCE(SUM(point_amount), 0) AS net_raw,
                COALESCE(SUM(CASE WHEN point_amount > 0 THEN point_amount ELSE 0 END), 0) AS total_earned,
                COALESCE(SUM(CASE WHEN log_type='SPEND_MILESTONE_BONUS' THEN point_amount ELSE 0 END), 0) AS spend_bonus_coins,
                COALESCE(SUM(CASE WHEN log_type='DAILY_PURCHASE_BONUS' THEN point_amount ELSE 0 END), 0) AS daily_bonus_coins,
                COALESCE(SUM(CASE WHEN log_type IN ('REFERRAL_BONUS','REFERRAL_UNLOCK','REFERRAL_REVERSAL') THEN point_amount ELSE 0 END), 0) AS referral_coins
            FROM sas_points_log WHERE vendor_id='$vendor_id' AND LOWER(username)='$u_esc'");
        $ps = ($q_pts_sum && ($rp = mysqli_fetch_assoc($q_pts_sum))) ? $rp : [];

        $q_conv_sum = @mysqli_query($connection_server, "SELECT
                COALESCE(SUM(CASE WHEN status='pending' THEN points ELSE 0 END), 0) AS pending_pts,
                COALESCE(SUM(CASE WHEN status='approved' THEN points ELSE 0 END), 0) AS converted_pts
            FROM sas_conversions WHERE vendor_id='$vendor_id' AND LOWER(username)='$u_esc'");
        $cs = ($q_conv_sum && ($rc = mysqli_fetch_assoc($q_conv_sum))) ? $rc : [];

        $legacy_hold = 0;
        if (file_exists(__DIR__ . '/bc-referral-coins.php')) {
            require_once __DIR__ . '/bc-referral-coins.php';
            if (function_exists('bc_referral_legacy_hold')) {
                try {
                    bc_reward_schema();
                    $legacy_hold = (int)bc_referral_legacy_hold($vendor_id, $exact_username);
                } catch (Throwable $e) {
                    $legacy_hold = 0;
                }
            }
        }
        $pending_pts = max(0, (int)($cs['pending_pts'] ?? 0));
        $available_coins = max(0, (int)($ps['net_raw'] ?? 0) - $pending_pts - $legacy_hold);

        $points_log = [];
        $q_plog = @mysqli_query($connection_server, "SELECT id, point_amount, log_type, date FROM sas_points_log WHERE vendor_id='$vendor_id' AND LOWER(username)='$u_esc' ORDER BY date DESC, id DESC LIMIT " . max(1, (int)$coin_limit));
        if ($q_plog) {
            while ($r = mysqli_fetch_assoc($q_plog)) $points_log[] = $r;
        }

        $milestone_awards = [];
        $q_maw = @mysqli_query($connection_server, "SELECT id, cycle_started_at, milestone_index, spend_amount, coins_awarded, reference, created_at FROM sas_spend_milestone_awards WHERE vendor_id='$vendor_id' AND LOWER(username)='$u_esc' ORDER BY id DESC LIMIT 100");
        if ($q_maw) {
            while ($r = mysqli_fetch_assoc($q_maw)) $milestone_awards[] = $r;
        }

        $conversions = [];
        $q_cv = @mysqli_query($connection_server, "SELECT id, points, amount, status, request_date, completion_date FROM sas_conversions WHERE vendor_id='$vendor_id' AND LOWER(username)='$u_esc' ORDER BY request_date DESC LIMIT 50");
        if ($q_cv) {
            while ($r = mysqli_fetch_assoc($q_cv)) $conversions[] = $r;
        }

        return [
            'user'               => $user,
            'progress'           => $progress,
            'all_time_spend'     => round($all_time_spend, 2),
            'total_qualifying_tx'=> count($flow_asc),
            'coin_breakdown'     => [
                'available_coins'   => $available_coins,
                'total_earned'      => max(0, (int)($ps['total_earned'] ?? 0)),
                'spend_bonus_coins' => max(0, (int)($ps['spend_bonus_coins'] ?? 0)),
                'daily_bonus_coins' => max(0, (int)($ps['daily_bonus_coins'] ?? 0)),
                'referral_coins'    => max(0, (int)($ps['referral_coins'] ?? 0)),
                'pending_coins'     => $pending_pts,
                'converted_coins'   => max(0, (int)($cs['converted_pts'] ?? 0)),
            ],
            'spend_transactions' => $spend_transactions,
            'milestone_awards'   => $milestone_awards,
            'points_log'         => $points_log,
            'conversions'        => $conversions,
        ];
    }
}
