<?php
/**
 * Unified admin pricing, discount, and product-availability email notification helpers.
 * Safe across both DGV7.0-SAAS and DGV7.0-NON-SAAS: never throws or aborts an admin save.
 */

if (!function_exists('bc_pricing_notify_load_deps')) {
    function bc_pricing_notify_load_deps(): void
    {
        if (!function_exists('bc_resolve_campaign_recipients') || !function_exists('bc_enqueue_mail_campaign')) {
            @include_once __DIR__ . '/bc-mail-queue.php';
        }
        if (!function_exists('bc_pricing_change_email')) {
            @include_once __DIR__ . '/email-design.php';
        }
    }
}

if (!function_exists('bc_pricing_notify_service_meta')) {
    function bc_pricing_notify_service_meta(string $key): array
    {
        $k = strtolower(trim($key));
        $map = [
            'airtime' => ['label' => 'Airtime', 'web_path' => '/web/Airtime.php'],
            'intl_airtime' => ['label' => 'Global Airtime', 'web_path' => '/web/GlobalAirtime.php'],
            'global-airtime' => ['label' => 'Global Airtime', 'web_path' => '/web/GlobalAirtime.php'],
            'shared-data' => ['label' => 'Shared Data', 'web_path' => '/web/Data.php'],
            'shared_data' => ['label' => 'Shared Data', 'web_path' => '/web/Data.php'],
            'sme-data' => ['label' => 'SME Data', 'web_path' => '/web/Data.php'],
            'sme_data' => ['label' => 'SME Data', 'web_path' => '/web/Data.php'],
            'cg-data' => ['label' => 'Corporate Data', 'web_path' => '/web/Data.php'],
            'cg_data' => ['label' => 'Corporate Data', 'web_path' => '/web/Data.php'],
            'corporate-data' => ['label' => 'Corporate Data', 'web_path' => '/web/Data.php'],
            'dd-data' => ['label' => 'Direct Data', 'web_path' => '/web/Data.php'],
            'dd_data' => ['label' => 'Direct Data', 'web_path' => '/web/Data.php'],
            'direct-data' => ['label' => 'Direct Data', 'web_path' => '/web/Data.php'],
            'data' => ['label' => 'Data Bundles', 'web_path' => '/web/Data.php'],
            'cable' => ['label' => 'Cable TV', 'web_path' => '/web/Cable.php'],
            'electric' => ['label' => 'Electricity', 'web_path' => '/web/Electric.php'],
            'exam' => ['label' => 'Exam Pins', 'web_path' => '/web/Exam.php'],
            'betting' => ['label' => 'Betting', 'web_path' => '/web/Betting.php'],
            'bulk-sms' => ['label' => 'Bulk SMS', 'web_path' => '/web/BulkSMS.php'],
            'bulk_sms' => ['label' => 'Bulk SMS', 'web_path' => '/web/BulkSMS.php'],
            'datacard' => ['label' => 'Print Data Card', 'web_path' => '/web/DataBundleCard.php'],
            'data_card' => ['label' => 'Print Data Card', 'web_path' => '/web/DataBundleCard.php'],
            'rechargecard' => ['label' => 'Print Airtime Card', 'web_path' => '/web/DataBundleCard.php'],
            'recharge_card' => ['label' => 'Print Airtime Card', 'web_path' => '/web/DataBundleCard.php'],
            'print_data' => ['label' => 'Print Data Card', 'web_path' => '/web/PrintHub.php'],
            'print_airtime' => ['label' => 'Print Airtime Card', 'web_path' => '/web/PrintHub.php'],
            'print_cable' => ['label' => 'Print Cable Card', 'web_path' => '/web/PrintHub.php'],
            'print_electric' => ['label' => 'Print Electric Token', 'web_path' => '/web/PrintHub.php'],
            'print_exam' => ['label' => 'Print Exam Pin', 'web_path' => '/web/PrintHub.php'],
            'print_betting' => ['label' => 'Print Betting Card', 'web_path' => '/web/PrintHub.php'],
            'nin_card' => ['label' => 'NIN Slip Verification', 'web_path' => '/web/NINCard.php'],
            'nin-card' => ['label' => 'NIN Slip Verification', 'web_path' => '/web/NINCard.php'],
            'bvn_verify' => ['label' => 'BVN Verification', 'web_path' => '/web/BVNVerification.php'],
            'bvn-verify' => ['label' => 'BVN Verification', 'web_path' => '/web/BVNVerification.php'],
            'gift_card' => ['label' => 'Gift Card', 'web_path' => '/web/GiftCard.php'],
            'gift-card' => ['label' => 'Gift Card', 'web_path' => '/web/GiftCard.php'],
            'virtual_card' => ['label' => 'Virtual Card', 'web_path' => '/web/VirtualCard.php'],
            'virtual-card' => ['label' => 'Virtual Card', 'web_path' => '/web/VirtualCard.php'],
            'esim' => ['label' => 'Travel eSIM', 'web_path' => '/web/ESIM.php'],
            'travel_esim' => ['label' => 'Travel eSIM', 'web_path' => '/web/ESIM.php'],
            'crypto_hub' => ['label' => 'Crypto Hub', 'web_path' => '/web/CryptoHub.php'],
            'crypto' => ['label' => 'Crypto Hub', 'web_path' => '/web/CryptoHub.php'],
        ];
        if (isset($map[$k])) {
            return $map[$k];
        }
        $clean = ucwords(str_replace(['_', '-'], ' ', $k));
        return ['label' => $clean !== '' ? $clean : 'Service', 'web_path' => '/web/Dashboard.php'];
    }
}

if (!function_exists('bc_pricing_notify_dispatch')) {
    function bc_pricing_notify_dispatch($connection_server, int $vendor_id, array $email_spec): int
    {
        if (!$connection_server || $vendor_id <= 0) {
            return 0;
        }
        try {
            bc_pricing_notify_load_deps();
            if (!function_exists('bc_resolve_campaign_recipients')
                || !function_exists('bc_enqueue_mail_campaign')
                || !function_exists('bc_pricing_change_email')) {
                return 0;
            }
            $recipients = bc_resolve_campaign_recipients($connection_server, $vendor_id, 'active', 0);
            if (!is_array($recipients) || empty($recipients)) {
                return 0;
            }
            foreach ($recipients as &$rcp) {
                $fn = trim((string)($rcp['firstname'] ?? ''));
                if ($fn === '') {
                    $un = trim((string)($rcp['username'] ?? ''));
                    $rcp['firstname'] = $un !== '' ? $un : 'Customer';
                }
            }
            unset($rcp);

            $brand_name = '';
            $website_url = '';
            $vq = @mysqli_query($connection_server, "SELECT company_name, website_url FROM sas_vendors WHERE id='$vendor_id' LIMIT 1");
            if ($vq && ($vr = mysqli_fetch_assoc($vq))) {
                $website_url = trim((string)($vr['website_url'] ?? ''));
                $brand_name = trim((string)($vr['company_name'] ?? ''));
            }
            $sq = @mysqli_query($connection_server, "SELECT site_title FROM sas_site_details WHERE vendor_id='$vendor_id' LIMIT 1");
            if ($sq && ($sr = mysqli_fetch_assoc($sq))) {
                $st_title = trim((string)($sr['site_title'] ?? ''));
                if ($st_title !== '') {
                    $brand_name = $st_title;
                }
            }
            if ($brand_name === '' && $website_url !== '') {
                $brand_name = preg_replace('#^https?://#i', '', $website_url);
            }
            if ($brand_name !== '' && empty($email_spec['site_name'])) {
                $email_spec['site_name'] = $brand_name;
            }

            $email_content = bc_pricing_change_email($email_spec);
            if (empty($email_content['subject']) || empty($email_content['body'])) {
                return 0;
            }
            $campaign_id = bc_enqueue_mail_campaign(
                $connection_server,
                $vendor_id,
                $email_content['subject'],
                $email_content['body'],
                $recipients,
                'pricing-change',
                $brand_name !== '' ? $brand_name : null,
                $website_url
            );
            if ($campaign_id > 0 && function_exists('bc_schedule_mail_queue_drain')) {
                bc_schedule_mail_queue_drain($connection_server, (int)$campaign_id, 50);
            }
            return ($campaign_id > 0) ? count($recipients) : 0;
        } catch (\Throwable $e) {
            error_log('[DGV-PRICING-NOTIFY] ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('bc_pricing_notify_status')) {
    function bc_pricing_notify_status($connection_server, int $vendor_id, string $service_key, string $item_label, bool $is_enabled, string $note = ''): int
    {
        $meta = bc_pricing_notify_service_meta($service_key);
        $target = trim($item_label) !== '' ? trim($item_label) : $meta['label'];
        return bc_pricing_notify_dispatch($connection_server, $vendor_id, [
            'service' => $meta['label'],
            'item' => $target,
            'action' => $is_enabled ? 'enabled' : 'disabled',
            'web_path' => $meta['web_path'],
            'note' => $note,
        ]);
    }
}

if (!function_exists('bc_pricing_notify_deleted')) {
    function bc_pricing_notify_deleted($connection_server, int $vendor_id, string $service_key, string $item_label, string $note = ''): int
    {
        $meta = bc_pricing_notify_service_meta($service_key);
        $target = trim($item_label) !== '' ? trim($item_label) : $meta['label'];
        return bc_pricing_notify_dispatch($connection_server, $vendor_id, [
            'service' => $meta['label'],
            'item' => $target,
            'action' => 'deleted',
            'web_path' => $meta['web_path'],
            'note' => $note,
        ]);
    }
}

if (!function_exists('bc_pricing_notify_changes')) {
    function bc_pricing_notify_changes($connection_server, int $vendor_id, string $service_key, array $changes, string $summary_item = '', string $note = ''): int
    {
        if (empty($changes)) {
            return 0;
        }
        $meta = bc_pricing_notify_service_meta($service_key);
        $target = trim($summary_item) !== '' ? trim($summary_item) : $meta['label'];
        return bc_pricing_notify_dispatch($connection_server, $vendor_id, [
            'service' => $meta['label'],
            'item' => $target,
            'action' => 'price',
            'changes' => $changes,
            'web_path' => $meta['web_path'],
            'note' => $note,
        ]);
    }
}

if (!function_exists('bc_pricing_fmt_ngn')) {
    function bc_pricing_fmt_ngn($val): string
    {
        return 'NGN ' . number_format((float)$val, 2, '.', ',');
    }
}

if (!function_exists('bc_pricing_fmt_pct')) {
    function bc_pricing_fmt_pct($val): string
    {
        $s = rtrim(rtrim(number_format((float)$val, 2, '.', ''), '0'), '.');
        return ($s === '' || $s === '-0' ? '0' : $s) . '%';
    }
}

if (!function_exists('bc_pricing_snapshot_params')) {
    /**
     * Captures Personal (sas_smart_parameter_values) & Business (sas_api_parameter_values) rows
     * before an admin update so we only notify users about actual price/discount changes.
     */
    function bc_pricing_snapshot_params($connection_server, int $vendor_id, array $api_ids, array $product_ids, string $mode = 'plan_price'): array
    {
        if (!$connection_server || $vendor_id <= 0 || empty($api_ids) || empty($product_ids)) {
            return [];
        }
        $api_clean = array_values(array_unique(array_filter(array_map('intval', $api_ids), fn($v) => $v > 0)));
        $prod_clean = array_values(array_unique(array_filter(array_map('intval', $product_ids), fn($v) => $v > 0)));
        if (empty($api_clean) || empty($prod_clean)) {
            return [];
        }
        $api_in = implode(',', $api_clean);
        $prod_in = implode(',', $prod_clean);

        $prod_names = [];
        $pq = @mysqli_query($connection_server, "SELECT id, product_name FROM sas_products WHERE vendor_id='$vendor_id' AND id IN ($prod_in)");
        if ($pq) {
            while ($pr = mysqli_fetch_assoc($pq)) {
                $prod_names[(int)$pr['id']] = strtoupper(trim((string)$pr['product_name']));
            }
        }

        $tiers = [
            'Personal' => 'sas_smart_parameter_values',
            'Business' => 'sas_api_parameter_values',
        ];
        $snap = [];
        foreach ($tiers as $tier_label => $tbl) {
            $q = @mysqli_query($connection_server, "SELECT api_id, product_id, val_1, val_2, val_3, val_4, status FROM $tbl WHERE vendor_id='$vendor_id' AND api_id IN ($api_in) AND product_id IN ($prod_in)");
            if (!$q) {
                continue;
            }
            while ($r = mysqli_fetch_assoc($q)) {
                $aid = (int)$r['api_id'];
                $pid = (int)$r['product_id'];
                $v1 = trim((string)($r['val_1'] ?? ''));
                $base_key = $aid . '|' . $pid . ($mode === 'discount_pct' ? '' : '|' . $v1);
                $key = $tier_label . '|' . $base_key;
                $pname = $prod_names[$pid] ?? ('Product #' . $pid);
                if ($mode === 'discount_pct') {
                    $item_label = $pname;
                    $label = $pname . ' (' . $tier_label . ')';
                    $num = (float)$v1;
                } else {
                    $v3 = trim((string)($r['val_3'] ?? ''));
                    $v4 = trim((string)($r['val_4'] ?? ''));
                    $desc = $v4 !== '' ? $v4 : $v1;
                    if ($mode === 'unit_price' && strtolower($v1) === 'standard_sms') {
                        $desc = 'Per SMS';
                    }
                    $item_label = trim($pname . ' ' . $desc . ($v3 !== '' && is_numeric($v3) ? ' (' . $v3 . ' Days)' : ''));
                    $label = $item_label . ' (' . $tier_label . ')';
                    $num = (float)($r['val_2'] ?? 0);
                }
                $snap[$key] = [
                    'tier' => $tier_label,
                    'base_key' => $base_key,
                    'item_label' => $item_label,
                    'label' => $label,
                    'value' => round($num, 4),
                    'status' => (int)($r['status'] ?? 1),
                ];
            }
        }
        return $snap;
    }
}

if (!function_exists('bc_pricing_diff_and_notify')) {
    function bc_pricing_diff_and_notify(
        $connection_server,
        int $vendor_id,
        string $service_key,
        array $before_snap,
        array $api_ids,
        array $product_ids,
        string $mode = 'plan_price',
        array $extra_changes = []
    ): int {
        $after_snap = bc_pricing_snapshot_params($connection_server, $vendor_id, $api_ids, $product_ids, $mode);
        $changes = [];
        $seen_changes = [];
        $append_change = static function (array $ch) use (&$changes, &$seen_changes): void {
            $dedup_key = (string)($ch['label'] ?? '') . '|' . (string)($ch['old'] ?? '') . '|' . (string)($ch['new'] ?? '');
            if (isset($seen_changes[$dedup_key])) {
                return;
            }
            $seen_changes[$dedup_key] = true;
            $changes[] = $ch;
        };
        foreach ($extra_changes as $ech) {
            if (is_array($ech)) {
                $append_change($ech);
            }
        }

        $enabled_items = [];
        $disabled_items = [];

        foreach ($after_snap as $key => $now) {
            if (isset($before_snap[$key])) {
                $prev = $before_snap[$key];
                if (abs($now['value'] - $prev['value']) >= 0.005) {
                    if ($mode === 'discount_pct') {
                        $append_change([
                            'label' => $now['label'],
                            'old' => bc_pricing_fmt_pct($prev['value']),
                            'new' => bc_pricing_fmt_pct($now['value']),
                            'favorable' => ($now['value'] > $prev['value']),
                        ]);
                    } else {
                        $append_change([
                            'label' => $now['label'],
                            'old' => bc_pricing_fmt_ngn($prev['value']),
                            'new' => bc_pricing_fmt_ngn($now['value']),
                            'favorable' => ($now['value'] < $prev['value']),
                        ]);
                    }
                }
                if ((int)($prev['status'] ?? 1) !== (int)($now['status'] ?? 1)) {
                    $bkey = (string)($now['base_key'] ?? $key);
                    $ilabel = trim((string)($now['item_label'] ?? $now['label']));
                    if ((int)$now['status'] === 1) {
                        if (!isset($enabled_items[$bkey])) {
                            $enabled_items[$bkey] = $ilabel;
                        }
                    } else {
                        if (!isset($disabled_items[$bkey])) {
                            $disabled_items[$bkey] = $ilabel;
                        }
                    }
                }
            } elseif ((int)($now['status'] ?? 1) === 1) {
                // Newly added/installed active plan
                $append_change([
                    'label' => $now['label'],
                    'old' => 'New Plan',
                    'new' => ($mode === 'discount_pct') ? bc_pricing_fmt_pct($now['value']) : bc_pricing_fmt_ngn($now['value']),
                    'favorable' => true,
                ]);
            }
        }

        $notified = 0;
        if (!empty($changes)) {
            $notified += bc_pricing_notify_changes($connection_server, $vendor_id, $service_key, $changes);
        }
        $meta = bc_pricing_notify_service_meta($service_key);
        if (!empty($enabled_items)) {
            $vals = array_values(array_unique(array_values($enabled_items)));
            $lbl = count($vals) === 1 ? ($meta['label'] . ' — ' . $vals[0]) : ($meta['label'] . ' (' . count($vals) . ' plan(s))');
            $notified += bc_pricing_notify_status($connection_server, $vendor_id, $service_key, $lbl, true);
        }
        if (!empty($disabled_items)) {
            $vals = array_values(array_unique(array_values($disabled_items)));
            $lbl = count($vals) === 1 ? ($meta['label'] . ' — ' . $vals[0]) : ($meta['label'] . ' (' . count($vals) . ' plan(s))');
            $notified += bc_pricing_notify_status($connection_server, $vendor_id, $service_key, $lbl, false);
        }
        return $notified;
    }
}

if (!function_exists('bc_pricing_notify_api_status_change')) {
    function bc_pricing_notify_api_status_change($connection_server, int $vendor_id, string $service_key, string $api_base_url, int $prev_status, int $new_status): int
    {
        if ($prev_status === $new_status) {
            return 0;
        }
        $meta = bc_pricing_notify_service_meta($service_key);
        $host = strtoupper(trim($api_base_url));
        $item_lbl = $host !== '' ? ($meta['label'] . ' (' . $host . ')') : $meta['label'];
        return bc_pricing_notify_status($connection_server, $vendor_id, $service_key, $item_lbl, ($new_status === 1));
    }
}
