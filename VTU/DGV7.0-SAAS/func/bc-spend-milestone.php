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

if (!function_exists('bc_loyalty_query_qualifying_spend')) {
    function bc_loyalty_query_qualifying_spend($connection_server, int $vendor_id, string $username, string $started_at): float
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || trim($username) === '') return 0.0;
        $u_esc = mysqli_real_escape_string($connection_server, strtolower(trim($username)));
        $dt_esc = mysqli_real_escape_string($connection_server, $started_at);

        $sale_sql = function_exists('bc_sql_successful_sale')
            ? bc_sql_successful_sale('t')
            : "t.status=1 AND t.balance_after < t.balance_before AND t.type_alternative NOT LIKE '%refund%' AND t.product_unique_id NOT LIKE '%refund%' AND t.type_alternative NOT LIKE '%credit%' AND t.type_alternative NOT LIKE '%received%' AND t.type_alternative NOT LIKE '%commission%' AND t.product_unique_id NOT IN ('wallet_funding','manual_funding','wallet_credit') AND t.product_unique_id NOT LIKE '%transfer%'";

        $sql = "SELECT COALESCE(SUM(t.discounted_amount), 0) AS total_spend
                FROM sas_transactions t
                WHERE t.vendor_id = '$vendor_id'
                  AND LOWER(t.username) = '$u_esc'
                  AND t.date >= '$dt_esc'
                  AND $sale_sql
                  AND NOT EXISTS (
                      SELECT 1 FROM sas_transactions r
                      WHERE r.vendor_id = t.vendor_id
                        AND LOWER(r.username) = LOWER(t.username)
                        AND r.type_alternative LIKE '%refund%'
                        AND r.description LIKE CONCAT('%', t.reference, '%')
                  )";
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
