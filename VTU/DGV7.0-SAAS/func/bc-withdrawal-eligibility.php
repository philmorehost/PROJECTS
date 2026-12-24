<?php
/**
 * func/bc-withdrawal-eligibility.php
 *
 * Admin-configurable withdrawal eligibility thresholds:
 *   - Minimum cumulative qualifying transaction volume (default ₦50,000.00)
 *   - Minimum number of separate completed qualifying transactions (default 50)
 *
 * Both thresholds must be satisfied before a user is eligible to withdraw.
 * Wallet deposits/funding, refunds, commissions, admin credits, prior bank
 * withdrawals, and peer-to-peer wallet transfers are excluded.
 */

if (!function_exists('bc_withdrawal_eligibility_defaults')) {
    function bc_withdrawal_eligibility_defaults(): array
    {
        return [
            'min_tx_amount' => 50000.0,
            'min_tx_count'  => 50,
        ];
    }
}

if (!function_exists('bc_withdrawal_get_eligibility_settings')) {
    function bc_withdrawal_get_eligibility_settings($connection_server, int $vendor_id): array
    {
        $defaults = bc_withdrawal_eligibility_defaults();
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) {
            return $defaults;
        }

        $map = [];
        $q = @mysqli_query(
            $connection_server,
            "SELECT setting_name, setting_value FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name IN ('withdrawal_min_tx_amount', 'withdrawal_min_tx_count')"
        );
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $map[(string)$r['setting_name']] = (string)$r['setting_value'];
            }
        }

        $min_amount = $defaults['min_tx_amount'];
        if (array_key_exists('withdrawal_min_tx_amount', $map) && $map['withdrawal_min_tx_amount'] !== '' && is_numeric($map['withdrawal_min_tx_amount'])) {
            $parsed_amount = (float)$map['withdrawal_min_tx_amount'];
            if (is_finite($parsed_amount) && $parsed_amount >= 0) {
                $min_amount = round($parsed_amount, 2);
            }
        }

        $min_count = $defaults['min_tx_count'];
        if (array_key_exists('withdrawal_min_tx_count', $map) && $map['withdrawal_min_tx_count'] !== '' && is_numeric($map['withdrawal_min_tx_count'])) {
            $parsed_count = (int)$map['withdrawal_min_tx_count'];
            if ($parsed_count >= 0) {
                $min_count = $parsed_count;
            }
        }

        return [
            'min_tx_amount' => $min_amount,
            'min_tx_count'  => $min_count,
        ];
    }
}

if (!function_exists('bc_withdrawal_save_eligibility_settings')) {
    function bc_withdrawal_save_eligibility_settings($connection_server, int $vendor_id, $raw_min_tx_amount, $raw_min_tx_count): array
    {
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0) {
            return ['ok' => false, 'message' => 'Invalid database connection or vendor ID.'];
        }

        $amt_str = str_replace(',', '', trim((string)$raw_min_tx_amount));
        $cnt_str = str_replace(',', '', trim((string)$raw_min_tx_count));

        if ($amt_str === '' || !is_numeric($amt_str) || !is_finite((float)$amt_str) || (float)$amt_str < 0) {
            return ['ok' => false, 'message' => 'Minimum cumulative transaction volume must be a non-negative number (0 or greater).'];
        }
        if ($cnt_str === '' || !preg_match('/^\d+$/', $cnt_str)) {
            return ['ok' => false, 'message' => 'Minimum completed transaction count must be a non-negative whole number (0 or greater).'];
        }

        $min_amount = round((float)$amt_str, 2);
        $min_count = (int)$cnt_str;

        $pairs = [
            'withdrawal_min_tx_amount' => number_format($min_amount, 2, '.', ''),
            'withdrawal_min_tx_count'  => (string)$min_count,
        ];

        foreach ($pairs as $name => $val) {
            $name_esc = mysqli_real_escape_string($connection_server, $name);
            $val_esc  = mysqli_real_escape_string($connection_server, $val);
            $chk = @mysqli_query($connection_server, "SELECT id FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name='$name_esc' LIMIT 1");
            if ($chk && mysqli_num_rows($chk) > 0) {
                $ok = (bool)@mysqli_query($connection_server, "UPDATE sas_settings SET setting_value='$val_esc' WHERE vendor_id='$vendor_id' AND setting_name='$name_esc'");
            } else {
                $ok = (bool)@mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES ('$vendor_id', '$name_esc', '$val_esc')");
            }
            if (!$ok) {
                return ['ok' => false, 'message' => 'Failed to save withdrawal eligibility settings.'];
            }
        }

        return [
            'ok'            => true,
            'message'       => 'Withdrawal eligibility thresholds updated successfully.',
            'min_tx_amount' => $min_amount,
            'min_tx_count'  => $min_count,
        ];
    }
}

if (!function_exists('bc_withdrawal_sale_sql_condition')) {
    function bc_withdrawal_sale_sql_condition(string $alias = 't'): string
    {
        $p = $alias === '' ? '' : rtrim($alias, '.') . '.';
        $base_sale = function_exists('bc_sql_successful_sale')
            ? bc_sql_successful_sale($alias)
            : "{$p}status=1
                AND {$p}balance_after < {$p}balance_before
                AND {$p}type_alternative NOT LIKE '%refund%'
                AND {$p}product_unique_id NOT LIKE '%refund%'
                AND {$p}type_alternative NOT LIKE '%credit%'
                AND {$p}type_alternative NOT LIKE '%received%'
                AND {$p}type_alternative NOT LIKE '%commission%'
                AND {$p}product_unique_id NOT IN ('wallet_funding','manual_funding','wallet_credit')
                AND {$p}product_unique_id NOT LIKE '%transfer%'";

        return "($base_sale)
            AND LOWER(COALESCE({$p}type_alternative, '')) NOT LIKE '%bank transfer%'
            AND LOWER(COALESCE({$p}type_alternative, '')) NOT LIKE '%withdrawal%'
            AND LOWER(COALESCE({$p}type_alternative, '')) NOT LIKE '%shared fund%'
            AND LOWER(COALESCE({$p}type_alternative, '')) NOT LIKE '%share fund%'
            AND NOT EXISTS (
                SELECT 1 FROM sas_transactions r
                WHERE r.vendor_id = {$p}vendor_id
                  AND LOWER(r.username) = LOWER({$p}username)
                  AND (r.type_alternative LIKE '%refund%' OR LOWER(COALESCE(r.type_alternative, '')) LIKE '%withdrawal rejection%')
                  AND r.description LIKE CONCAT('%', {$p}reference, '%')
            )";
    }
}

if (!function_exists('bc_withdrawal_query_user_tx_stats')) {
    function bc_withdrawal_query_user_tx_stats($connection_server, int $vendor_id, string $username): array
    {
        $empty = ['tx_count' => 0, 'tx_amount' => 0.0];
        $username = strtolower(trim($username));
        if (!($connection_server instanceof mysqli) || $vendor_id <= 0 || $username === '') {
            return $empty;
        }

        $u_esc = mysqli_real_escape_string($connection_server, $username);
        $sale_sql = bc_withdrawal_sale_sql_condition('t');

        $sql = "SELECT COUNT(*) AS tx_count, COALESCE(SUM(t.discounted_amount), 0) AS tx_amount
                FROM sas_transactions t
                WHERE t.vendor_id = '$vendor_id'
                  AND LOWER(t.username) = '$u_esc'
                  AND $sale_sql";

        $q = @mysqli_query($connection_server, $sql);
        if ($q && ($row = mysqli_fetch_assoc($q))) {
            return [
                'tx_count'  => max(0, (int)($row['tx_count'] ?? 0)),
                'tx_amount' => round(max(0.0, (float)($row['tx_amount'] ?? 0)), 2),
            ];
        }
        return $empty;
    }
}

if (!function_exists('bc_withdrawal_evaluate_eligibility')) {
    function bc_withdrawal_evaluate_eligibility(float $tx_amount, int $tx_count, float $min_tx_amount, int $min_tx_count): array
    {
        $tx_amount = round(max(0.0, $tx_amount), 2);
        $tx_count = max(0, $tx_count);
        $min_tx_amount = round(max(0.0, $min_tx_amount), 2);
        $min_tx_count = max(0, $min_tx_count);

        $amount_met = ($min_tx_amount <= 0) || ($tx_amount + 0.00001 >= $min_tx_amount);
        $count_met  = ($min_tx_count <= 0) || ($tx_count >= $min_tx_count);
        $eligible   = ($amount_met && $count_met);

        $remaining_amount = round(max(0.0, $min_tx_amount - $tx_amount), 2);
        $remaining_count  = max(0, $min_tx_count - $tx_count);

        if ($min_tx_amount <= 0) {
            $amount_percent = 100;
        } elseif ($amount_met) {
            $amount_percent = 100;
        } else {
            $amount_percent = (int)min(99, max(0, floor(($tx_amount / $min_tx_amount) * 100)));
        }

        if ($min_tx_count <= 0) {
            $count_percent = 100;
        } elseif ($count_met) {
            $count_percent = 100;
        } else {
            $count_percent = (int)min(99, max(0, floor(($tx_count / $min_tx_count) * 100)));
        }

        if ($eligible) {
            $overall_percent = 100;
        } elseif ($min_tx_amount > 0 && $min_tx_count > 0) {
            $amt_ratio = min(1.0, $tx_amount / $min_tx_amount);
            $cnt_ratio = min(1.0, $tx_count / $min_tx_count);
            $overall_percent = (int)min(99, max(0, floor((($amt_ratio + $cnt_ratio) / 2.0) * 100)));
        } elseif ($min_tx_amount > 0) {
            $overall_percent = $amount_percent;
        } else {
            $overall_percent = $count_percent;
        }

        return [
            'eligible'         => $eligible,
            'amount_met'       => $amount_met,
            'count_met'        => $count_met,
            'tx_amount'        => $tx_amount,
            'tx_count'         => $tx_count,
            'min_tx_amount'    => $min_tx_amount,
            'min_tx_count'     => $min_tx_count,
            'remaining_amount' => $remaining_amount,
            'remaining_count'  => $remaining_count,
            'amount_percent'   => $amount_percent,
            'count_percent'    => $count_percent,
            'overall_percent'  => $overall_percent,
        ];
    }
}

if (!function_exists('bc_withdrawal_get_user_eligibility')) {
    function bc_withdrawal_get_user_eligibility($connection_server, int $vendor_id, string $username): array
    {
        $cfg = bc_withdrawal_get_eligibility_settings($connection_server, $vendor_id);
        $stats = bc_withdrawal_query_user_tx_stats($connection_server, $vendor_id, $username);
        return bc_withdrawal_evaluate_eligibility(
            (float)$stats['tx_amount'],
            (int)$stats['tx_count'],
            (float)$cfg['min_tx_amount'],
            (int)$cfg['min_tx_count']
        );
    }
}

if (!function_exists('bc_withdrawal_ineligible_message')) {
    function bc_withdrawal_ineligible_message(array $elig): string
    {
        $min_amt = number_format((float)($elig['min_tx_amount'] ?? 50000), 2);
        $cur_amt = number_format((float)($elig['tx_amount'] ?? 0), 2);
        $min_cnt = number_format((int)($elig['min_tx_count'] ?? 50));
        $cur_cnt = number_format((int)($elig['tx_count'] ?? 0));

        $parts = [];
        if (empty($elig['amount_met'])) {
            $parts[] = "at least ₦{$min_amt} in completed transactions (current: ₦{$cur_amt})";
        }
        if (empty($elig['count_met'])) {
            $parts[] = "at least {$min_cnt} separate completed transactions (current: {$cur_cnt})";
        }
        if (empty($parts)) {
            return "You are eligible for withdrawals.";
        }
        return "Withdrawal not unlocked yet. You must complete " . implode(" and ", $parts) . ".";
    }
}
