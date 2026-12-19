<?php
require_once __DIR__ . '/bc-email-assets.php';
/**
 * bc_extractEmailBodyContent()
 * Reduces a full HTML document (e.g. a GrapesJS export) to just the content inside
 * <body>…</body>. Email clients should receive an HTML *fragment*, not a full
 * <!DOCTYPE html><html><head><style>…</style></head><body>…</body></html> document —
 * sending the complete document is what makes some mail clients render the raw HTML
 * source instead of a formatted email.
 */
function bc_extractEmailBodyContent($html)
{
    if (!is_string($html)) return '';
    if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $m)) {
        return trim($m[1]);
    }
    $html = preg_replace('/<!DOCTYPE[^>]*>/i', '', $html);
    $html = preg_replace('/<html[^>]*>/i', '', $html);
    $html = preg_replace('/<\/html>/i', '', $html);
    $html = preg_replace('/<head[^>]*>.*?<\/head>/is', '', $html);
    $html = preg_replace('/<body[^>]*>/i', '', $html);
    $html = preg_replace('/<\/body>/i', '', $html);
    return trim($html);
}

/**
 * §46 — shade a #rrggbb colour darker/lighter for email gradients.
 * $factor < 1 darkens, > 1 lightens.
 */
function bc_email_shade($hex, $factor) {
    $hex = preg_match('/^#[0-9a-fA-F]{6}$/', (string)$hex) ? (string)$hex : '#287bff';
    $r = hexdec(substr($hex, 1, 2)); $g = hexdec(substr($hex, 3, 2)); $b = hexdec(substr($hex, 5, 2));
    if ($factor < 1) { $r = (int)($r * $factor); $g = (int)($g * $factor); $b = (int)($b * $factor); }
    else { $r = (int)($r + (255 - $r) * ($factor - 1)); $g = (int)($g + (255 - $g) * ($factor - 1)); $b = (int)($b + (255 - $b) * ($factor - 1)); }
    return sprintf('#%02x%02x%02x', max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
}

/**
 * §46 — who is this email from? Resolves the website (vendor) for the current
 * request context and returns name / brand colour / support email / host.
 * The Site Name and colour the owner set in Account Settings win; the old
 * shell hard-coded a blue and the bare hostname everywhere.
 */
function bc_email_brand() {
    global $connection_server;
    $host = bc_email_asset_host($_SERVER['HTTP_HOST'] ?? '');
    $vendor_id = (int)($GLOBALS['get_logged_user_details']['vendor_id'] ?? $GLOBALS['get_logged_admin_details']['id'] ?? $GLOBALS['vendor_id'] ?? 0);
    if ($vendor_id <= 0 && $connection_server instanceof mysqli && function_exists('resolveVendorID')) {
        $vendor_id = (int)resolveVendorID();
    }
    if ($vendor_id <= 0 && $connection_server instanceof mysqli && $host !== '') {
        $host_e = mysqli_real_escape_string($connection_server, $host);
        $vq = mysqli_query($connection_server, "SELECT id FROM sas_vendors WHERE website_url='$host_e' LIMIT 1");
        if ($vq && ($vr = mysqli_fetch_assoc($vq))) $vendor_id = (int)$vr['id'];
    }
    $site_name = '';
    $color = '';
    $support = '';
    $apk = '';
    $android_app_url = '';
    if ($connection_server instanceof mysqli && $vendor_id > 0) {
        $sq = @mysqli_query($connection_server, "SELECT site_title, primary_color, apk_download_url FROM sas_site_details WHERE vendor_id='$vendor_id' LIMIT 1");
        if ($sq === false) {
            $sq = @mysqli_query($connection_server, "SELECT site_title, apk_download_url FROM sas_site_details WHERE vendor_id='$vendor_id' LIMIT 1");
        }
        if ($sq && ($sr = mysqli_fetch_assoc($sq))) {
            $site_name = trim((string)($sr['site_title'] ?? ''));
            $color = (string)($sr['primary_color'] ?? '');
            $apk = trim((string)($sr['apk_download_url'] ?? ''));
        }
        $aq = @mysqli_query($connection_server, "SELECT android_app_url FROM sas_site_details WHERE vendor_id='$vendor_id' LIMIT 1");
        if ($aq && ($ar = mysqli_fetch_assoc($aq))) {
            $android_app_url = trim((string)($ar['android_app_url'] ?? ''));
        }
        $tq = @mysqli_query($connection_server, "SELECT primary_color FROM sas_vendor_style_templates WHERE vendor_id='$vendor_id' LIMIT 1");
        if ($tq && ($tr = mysqli_fetch_assoc($tq)) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)($tr['primary_color'] ?? ''))) {
            $color = (string)$tr['primary_color'];
        } elseif (!preg_match('/^#[0-9a-fA-F]{6}$/', $color) && !empty($GLOBALS['vendor_primary_color']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$GLOBALS['vendor_primary_color'])) {
            $color = (string)$GLOBALS['vendor_primary_color'];
        }
        $vq2 = mysqli_query($connection_server, "SELECT email, website_url FROM sas_vendors WHERE id='$vendor_id' LIMIT 1");
        if ($vq2 && ($vr2 = mysqli_fetch_assoc($vq2))) {
            $support = (string)$vr2['email'];
            $vendor_host = bc_email_asset_host($vr2['website_url'] ?? '');
            if ($vendor_host !== '') $host = $vendor_host;
        }
    }
    $resolved_apk = '';
    foreach (array($apk, $android_app_url) as $candidate_app_url) {
        if ($candidate_app_url === '') continue;
        $safe_app_url = bc_email_asset_url($candidate_app_url, $host);
        if ($safe_app_url !== '' && stripos($safe_app_url, 'cid:') !== 0) {
            $resolved_apk = $safe_app_url;
            break;
        }
    }
    if ($site_name === '' && $connection_server instanceof mysqli) {
        $pq = mysqli_query($connection_server, "SELECT site_title FROM sas_super_admin_site_details LIMIT 1");
        if ($pq && ($pr = mysqli_fetch_assoc($pq))) $site_name = trim((string)($pr['site_title'] ?? ''));
    }
    if ($site_name === '') $site_name = $host !== '' ? $host : 'Our Platform';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#287bff';
    if ($support === '' || !filter_var($support, FILTER_VALIDATE_EMAIL)) $support = 'support@' . ($host !== '' ? $host : 'example.com');
    $logo_key = str_replace(array(':', '.'), '-', $host);
    $logo_path = __DIR__ . '/../uploaded-image/' . $logo_key . '_logo.png';
    $logo_mime = $host !== '' ? bc_email_logo_mime($logo_path) : '';
    $has_logo = $logo_mime !== '';
    $app_icon_path = __DIR__ . '/../asset/google-play-download.png';
    $app_icon_mime = $host !== '' ? bc_email_logo_mime($app_icon_path) : '';
    $has_app_icon = $app_icon_mime !== '';
    $brand = array(
        'vendor_id' => $vendor_id,
        'site_name' => $site_name,
        'color' => $color,
        'dark' => bc_email_shade($color, 0.72),
        'support_email' => $support,
        'host' => $host,
        'apk_url' => $resolved_apk,
        'logo_url' => $has_logo ? 'https://' . $host . '/uploaded-image/' . $logo_key . '_logo.png?v=' . (int)filemtime($logo_path) : '',
        'logo_path' => $has_logo ? $logo_path : '',
        'logo_mime' => $logo_mime,
        'app_icon_url' => $has_app_icon ? 'https://' . $host . '/asset/google-play-download.png?v=' . (int)filemtime($app_icon_path) : '',
        'app_icon_path' => $has_app_icon ? $app_icon_path : '',
        'app_icon_mime' => $app_icon_mime,
    );
    return $brand;
}

/**
 * §46 — one-time-code email. Built so the code can be taken straight from
 * the inbox list: the subject starts with the code and the body's first
 * (hidden preheader) text repeats it, which is what mail apps surface as
 * the preview / one-tap "copy code" text. In the body the digits sit in
 * individual boxes that are easy to read and copy.
 * Returns array('subject' => ..., 'body' => ...).
 */
function bc_otp_email($code, $purpose, $firstname = '', $expiry = '10 minutes') {
    $code = preg_replace('/\D+/', '', (string)$code);
    $brand = bc_email_brand();
    $purpose_e = htmlspecialchars((string)$purpose, ENT_QUOTES, 'UTF-8');
    $boxes = '';
    foreach (str_split($code) as $digit) {
        $boxes .= '<td style="width:46px;height:56px;border:1.5px solid #cbd5e1;border-radius:10px;background-color:#f8fafc;text-align:center;vertical-align:middle;font-family:Arial,Helvetica,sans-serif;font-size:26px;font-weight:700;color:#0f172a;">' . $digit . '</td><td style="width:6px;"></td>';
    }
    $greeting = trim((string)$firstname) !== '' ? 'Hello ' . htmlspecialchars((string)$firstname, ENT_QUOTES, 'UTF-8') . ',' : 'Hello,';
    $body = '<span style="display:none!important;visibility:hidden;opacity:0;height:0;width:0;overflow:hidden;mso-hide:all;">'
        . $code . ' is your ' . $purpose_e . ' code. It expires in ' . htmlspecialchars((string)$expiry, ENT_QUOTES, 'UTF-8') . '.</span>'
        . '<p style="margin:0 0 14px 0;">' . $greeting . '</p>'
        . '<p style="margin:0 0 6px 0;">Use this code to complete your ' . $purpose_e . '. It expires in <strong>' . htmlspecialchars((string)$expiry, ENT_QUOTES, 'UTF-8') . '</strong> and can be used once.</p>'
        . '<table role="presentation" cellspacing="0" cellpadding="0" style="margin:22px auto;"><tr>' . $boxes . '</tr></table>'
        . '<p style="margin:0 0 14px 0;text-align:center;color:#64748b;font-size:13px;">Enter the code exactly as shown — no spaces needed.</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#fff7ed;border:1px solid #fed7aa;border-radius:10px;margin-top:18px;"><tr><td style="padding:12px 16px;color:#9a3412;font-size:13px;line-height:1.55;"><strong>Never share this code.</strong> ' . htmlspecialchars($brand['site_name'], ENT_QUOTES, 'UTF-8') . ' will never ask for it by phone, chat or email. If you did not request it, ignore this email and secure your account.</td></tr></table>';
    return array(
        'subject' => $code . ' is your ' . (string)$purpose . ' code',
        'body' => $body,
    );
}

function bc_wallet_notice_email($params) {
    $direction = strtolower(trim((string)($params['direction'] ?? 'credit'))) === 'debit' ? 'debit' : 'credit';
    $label = trim(strip_tags((string)($params['label'] ?? ($direction === 'credit' ? 'Wallet Credit' : 'Wallet Debit'))));
    if ($label === '') $label = $direction === 'credit' ? 'Wallet Credit' : 'Wallet Debit';
    $is_refund = ($direction === 'credit' && strcasecmp($label, 'Refund') === 0);
    $reference = trim(strip_tags((string)($params['reference'] ?? '')));
    $charged_num = (float)($params['charged'] ?? ($params['amount'] ?? 0));
    $before_num = isset($params['before']) && is_numeric($params['before']) ? (float)$params['before'] : null;
    $after_num = (float)($params['after'] ?? 0);
    $fmt_charged = 'NGN ' . number_format($charged_num, 2, '.', ',');
    $fmt_before = $before_num !== null ? 'NGN ' . number_format($before_num, 2, '.', ',') : '';
    $fmt_after = 'NGN ' . number_format($after_num, 2, '.', ',');
    $status_text = $is_refund ? 'Refund credited' : ($direction === 'debit' ? 'Debit recorded' : 'Credit recorded');
    $raw_desc = html_entity_decode(strip_tags((string)($params['description'] ?? '')), ENT_QUOTES, 'UTF-8');
    $clean_desc = trim((string)preg_replace('/\s+/', ' ', $raw_desc));
    $date_str = trim((string)($params['date'] ?? date('d M Y, h:i A')));
    $firstname = trim(strip_tags((string)($params['firstname'] ?? '')));
    $greeting = $firstname !== '' ? 'Hello ' . htmlspecialchars($firstname, ENT_QUOTES, 'UTF-8') . ',' : 'Hello,';

    $badge_label = $is_refund ? 'REFUND CREDITED' : ($direction === 'credit' ? 'WALLET CREDITED' : 'DEBIT RECORDED');
    $card_bg = '#f0fdf4';
    $card_border = '#bbf7d0';
    $accent_color = '#15803d';
    $pill_bg = '#dcfce7';
    $amount_color = $direction === 'debit' ? '#b91c1c' : '#15803d';

    $sign = $direction === 'credit' ? '+ ' : '- ';
    $summary_line = $is_refund
        ? 'A refund has been credited back to your wallet.'
        : ($direction === 'credit' ? 'Your wallet has been credited successfully.' : 'A debit transaction has been recorded on your wallet.');
    $subject_kind = $is_refund ? 'Refund Credited' : ($direction === 'credit' ? 'Credit Alert' : 'Debit Alert');
    $subject = 'Wallet Transaction: ' . $subject_kind . ' (' . $fmt_charged . ')';

    $rows = array();
    $rows[] = array('Transaction Type', $label);
    if ($reference !== '') $rows[] = array('Reference', $reference, true);
    $rows[] = array('Amount', $fmt_charged);
    if ($fmt_before !== '') $rows[] = array('Previous Balance', $fmt_before);
    $rows[] = array('New Balance', $fmt_after, false, true);
    $rows[] = array('Wallet Update', $status_text);
    $rows[] = array('Date & Time', $date_str);
    if ($clean_desc !== '') $rows[] = array('Description', $clean_desc);

    $rows_html = '';
    $row_count = count($rows);
    foreach ($rows as $idx => $r) {
        $border_css = ($idx < $row_count - 1) ? 'border-bottom:1px solid #eef2f7;' : '';
        $is_mono = !empty($r[2]);
        $is_bold_highlight = !empty($r[3]);
        $val_style = 'padding:11px 16px;' . $border_css . 'color:' . ($is_bold_highlight ? $accent_color : '#0f172a') . ';font-size:13.5px;font-weight:' . ($is_bold_highlight ? '700' : '600') . ';font-family:' . ($is_mono ? 'Consolas,Monaco,monospace' : 'Arial,Helvetica,sans-serif') . ';vertical-align:top;word-break:break-word;';
        $rows_html .= '<tr>'
            . '<td style="padding:11px 16px;' . $border_css . 'color:#64748b;font-size:13px;font-family:Arial,Helvetica,sans-serif;vertical-align:top;white-space:nowrap;">' . htmlspecialchars($r[0], ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td align="right" style="' . $val_style . '">' . htmlspecialchars((string)$r[1], ENT_QUOTES, 'UTF-8') . '</td>'
            . '</tr>';
    }

    $preheader = htmlspecialchars($badge_label . ': ' . $fmt_charged . ' | Balance: ' . $fmt_after . ($reference !== '' ? ' | Ref: ' . $reference : ''), ENT_QUOTES, 'UTF-8');
    $body = '<span style="display:none!important;visibility:hidden;opacity:0;height:0;width:0;overflow:hidden;mso-hide:all;">' . $preheader . '</span>'
        . '<p style="margin:0 0 10px 0;color:#0f172a;font-size:15px;font-weight:700;">' . $greeting . '</p>'
        . '<p style="margin:0 0 18px 0;color:#475569;font-size:14.5px;line-height:1.55;">' . htmlspecialchars($summary_line, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:' . $card_bg . ';border:1px solid ' . $card_border . ';border-radius:12px;margin:0 0 18px 0;">'
        . '<tr><td style="padding:18px 18px;text-align:center;">'
        . '<span style="display:inline-block;padding:4px 12px;background-color:' . $pill_bg . ';color:' . $accent_color . ';border-radius:999px;font-size:11px;font-weight:700;letter-spacing:1px;font-family:Arial,Helvetica,sans-serif;">' . $badge_label . '</span>'
        . '<div style="margin-top:10px;color:' . $amount_color . ';font-size:26px;font-weight:800;letter-spacing:-0.3px;font-family:Arial,Helvetica,sans-serif;">' . htmlspecialchars($sign . $fmt_charged, ENT_QUOTES, 'UTF-8') . '</div>'
        . '<div style="margin-top:6px;color:#475569;font-size:13px;font-family:Arial,Helvetica,sans-serif;">New Balance: <strong style="color:#0f172a;">' . htmlspecialchars($fmt_after, ENT_QUOTES, 'UTF-8') . '</strong></div>'
        . '</td></tr></table>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;margin:0 0 18px 0;">'
        . $rows_html
        . '</table>'
        . '<p style="margin:0;color:#64748b;font-size:12.5px;line-height:1.5;">This email confirms the wallet balance update only. Check your transaction history for the final delivery status of the requested service. If you did not authorize this wallet update, please contact our support team immediately.</p>';

    return array(
        'subject' => $subject,
        'body' => $body,
    );
}

/**
 * §46 — pricing, discount & service availability notification email.
 * Accepts either an associative $params array or the legacy positional args.
 */
function bc_pricing_change_email($product_name_or_params, $action = 'price', $old_price = null, $new_price = null, $data_size = null, $validity = null, $status_label = null) {
    $params = is_array($product_name_or_params) ? $product_name_or_params : array(
        'product_name' => (string)$product_name_or_params,
        'action' => (string)$action,
        'old_price' => $old_price,
        'new_price' => $new_price,
        'data_size' => $data_size,
        'validity' => $validity,
        'status_label' => $status_label,
    );

    $service_name = trim((string)($params['service'] ?? $params['product_name'] ?? 'Service'));
    if ($service_name === '') $service_name = 'Service';
    $item_name = trim((string)($params['item'] ?? ''));
    $data_size_s = trim((string)($params['data_size'] ?? ''));
    $validity_s = trim((string)($params['validity'] ?? ''));
    $legacy_suffix = trim($data_size_s . ($validity_s !== '' ? ' ' . $validity_s : ''));
    $display_target = $item_name !== ''
        ? $item_name
        : ($legacy_suffix !== '' ? $service_name . ' (' . $legacy_suffix . ')' : $service_name);

    $raw_action = strtolower(trim((string)($params['action'] ?? 'price')));
    $raw_status = strtolower(trim((string)($params['status_label'] ?? '')));
    if ($raw_action === 'status') {
        if (strpos($raw_status, 'disabl') !== false || strpos($raw_status, 'unavail') !== false || strpos($raw_status, 'off') !== false) {
            $kind = 'disabled';
        } elseif (strpos($raw_status, 'delet') !== false || strpos($raw_status, 'remov') !== false) {
            $kind = 'deleted';
        } else {
            $kind = 'enabled';
        }
    } elseif (in_array($raw_action, array('disabled', 'disable', 'enabled', 'enable', 'deleted', 'delete'), true)) {
        $kind = (strpos($raw_action, 'disabl') === 0) ? 'disabled' : ((strpos($raw_action, 'delet') === 0) ? 'deleted' : 'enabled');
    } else {
        $kind = 'price';
    }

    $greeting = 'Hello {firstname},';
    $target_e = htmlspecialchars($display_target, ENT_QUOTES, 'UTF-8');
    $service_e = htmlspecialchars($service_name, ENT_QUOTES, 'UTF-8');
    $custom_note = trim((string)($params['note'] ?? ''));

    if ($kind === 'disabled') {
        $badge_label = 'TEMPORARILY UNAVAILABLE';
        $card_bg = '#fef2f2';
        $card_border = '#fecaca';
        $accent_color = '#b91c1c';
        $pill_bg = '#fee2e2';
        $headline = $target_e . ' is Temporarily Disabled';
        $subject = 'Service Notice: ' . $display_target . ' Temporarily Unavailable';
        $summary_html = 'Please be informed that <strong>' . $target_e . '</strong> is currently unavailable and has been temporarily disabled by the administrator. It will be re-enabled again as soon as service is restored by our upstream provider. We apologize for any inconvenience.';
        $preheader_txt = $display_target . ' is temporarily disabled and will be restored once our upstream provider resumes service.';
    } elseif ($kind === 'enabled') {
        $badge_label = 'SERVICE AVAILABLE';
        $card_bg = '#f0fdf4';
        $card_border = '#bbf7d0';
        $accent_color = '#15803d';
        $pill_bg = '#dcfce7';
        $headline = $target_e . ' is Now Available';
        $subject = 'Service Restored: ' . $display_target . ' is Now Available';
        $summary_html = 'Good news! <strong>' . $target_e . '</strong> has been enabled by the administrator and is now available for immediate purchase on your dashboard and mobile app.';
        $preheader_txt = $display_target . ' is now enabled and available on your dashboard.';
    } elseif ($kind === 'deleted') {
        $badge_label = 'CATALOG UPDATE';
        $card_bg = '#fffbeb';
        $card_border = '#fde68a';
        $accent_color = '#b45309';
        $pill_bg = '#fef3c7';
        $headline = $target_e . ' Discontinued';
        $subject = 'Service Update: ' . $display_target . ' Removed';
        $summary_html = 'Please note that <strong>' . $target_e . '</strong> has been removed from our active catalog by the administrator. Please check your dashboard for available alternative packages.';
        $preheader_txt = $display_target . ' has been removed from our active service catalog.';
    } else {
        $badge_label = 'PRICING & DISCOUNTS UPDATED';
        $card_bg = '#eff6ff';
        $card_border = '#bfdbfe';
        $accent_color = '#1d4ed8';
        $pill_bg = '#dbeafe';
        $headline = $service_e . ' Pricing Update';
        $subject = 'Pricing & Discount Update: ' . $display_target;
        $summary_html = 'We have updated the pricing and discount rates for <strong>' . $target_e . '</strong>. Please review the updated details below before placing your next order.';
        $preheader_txt = 'Updated pricing and discount rates for ' . $display_target . '. Check the latest rates on your dashboard.';
    }

    $changes = is_array($params['changes'] ?? null) ? $params['changes'] : array();
    if (empty($changes) && ($params['old_price'] ?? null) !== null && ($params['new_price'] ?? null) !== null) {
        $changes[] = array(
            'label' => $display_target,
            'old' => (string)$params['old_price'],
            'new' => (string)$params['new_price'],
        );
    }

    $rows_html = '';
    if (!empty($changes)) {
        $max_rows = 15;
        $shown = array_slice($changes, 0, $max_rows);
        $extra_count = max(0, count($changes) - count($shown)) + max(0, (int)($params['extra_count'] ?? 0));
        $rows_html .= '<p style="margin:0 0 10px 0;color:#0f172a;font-size:12px;font-weight:800;letter-spacing:1px;text-transform:uppercase;font-family:Arial,Helvetica,sans-serif;">Updated Rates</p>';
        foreach ($shown as $ch) {
            if (!is_array($ch)) continue;
            $lbl = htmlspecialchars((string)($ch['label'] ?? $display_target), ENT_QUOTES, 'UTF-8');
            $old_v = htmlspecialchars((string)($ch['old'] ?? '-'), ENT_QUOTES, 'UTF-8');
            $new_v = htmlspecialchars((string)($ch['new'] ?? '-'), ENT_QUOTES, 'UTF-8');
            $is_favorable = !empty($ch['favorable']);
            $is_percent = (substr(rtrim((string)($ch['old'] ?? '')), -1) === '%') || (substr(rtrim((string)($ch['new'] ?? '')), -1) === '%');
            $direction_label = $is_favorable
                ? ($is_percent ? 'Higher discount' : 'Lower price')
                : ($is_percent ? 'Lower discount' : 'Higher price');
            $direction_bg = $is_favorable ? '#dcfce7' : '#fef3c7';
            $direction_fg = $is_favorable ? '#166534' : '#92400e';
            $new_color = $is_favorable ? '#15803d' : '#0f172a';
            $rows_html .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:100%;border-collapse:separate;background-color:#ffffff;border:1px solid #e2e8f0;border-radius:12px;margin:0 0 12px 0;">'
                . '<tr><td colspan="2" style="padding:14px 16px 10px 16px;border-bottom:1px solid #eef2f7;color:#0f172a;font-size:14px;font-weight:700;line-height:1.45;font-family:Arial,Helvetica,sans-serif;word-break:break-word;">' . $lbl . '<br/><span style="display:inline-block;margin-top:7px;padding:3px 9px;background-color:' . $direction_bg . ';color:' . $direction_fg . ';border-radius:999px;font-size:10.5px;font-weight:700;letter-spacing:0.4px;text-transform:uppercase;font-family:Arial,Helvetica,sans-serif;">' . $direction_label . '</span></td></tr>'
                . '<tr>'
                . '<td width="46%" style="padding:10px 16px;border-bottom:1px solid #eef2f7;color:#64748b;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;font-family:Arial,Helvetica,sans-serif;vertical-align:middle;">Previous rate</td>'
                . '<td align="right" style="padding:10px 16px;border-bottom:1px solid #eef2f7;color:#64748b;font-size:13px;font-weight:600;line-height:1.45;font-family:Arial,Helvetica,sans-serif;vertical-align:middle;word-break:break-word;">' . $old_v . '</td>'
                . '</tr><tr>'
                . '<td width="46%" style="padding:10px 16px;color:#0f172a;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;font-family:Arial,Helvetica,sans-serif;vertical-align:middle;">New rate</td>'
                . '<td align="right" style="padding:10px 16px;color:' . $new_color . ';font-size:15px;font-weight:800;line-height:1.45;font-family:Arial,Helvetica,sans-serif;vertical-align:middle;word-break:break-word;">' . $new_v . '</td>'
                . '</tr></table>';
        }
        if ($extra_count > 0) {
            $rows_html .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:100%;background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;margin:0 0 12px 0;"><tr><td style="padding:12px 16px;color:#475569;font-size:13px;line-height:1.5;font-family:Arial,Helvetica,sans-serif;text-align:center;">+ ' . (int)$extra_count . ' more item(s) updated. View the full live schedule on your dashboard.</td></tr></table>';
        }
    }

    $note_html = '';
    if ($custom_note !== '') {
        $note_html = '<p style="margin:0 0 16px 0;padding:10px 14px;background-color:#f8fafc;border-left:3px solid ' . $accent_color . ';color:#334155;font-size:13px;line-height:1.5;font-family:Arial,Helvetica,sans-serif;">' . htmlspecialchars($custom_note, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    $cta_html = '';
    $cta_url = trim((string)($params['cta_url'] ?? ''));
    if ($cta_url === '') {
        $brand_host = bc_email_brand()['host'] ?? '';
        if ($brand_host !== '') {
            $cta_path = trim((string)($params['web_path'] ?? '/web/Dashboard.php'));
            if ($cta_path === '' || $cta_path[0] !== '/') $cta_path = '/' . $cta_path;
            $cta_url = 'https://' . $brand_host . $cta_path;
        }
    }
    if ($cta_url !== '' && preg_match('/^https?:\/\//i', $cta_url)) {
        $cta_label = trim((string)($params['cta_label'] ?? ($kind === 'price' ? 'View Live Pricing' : 'Open Dashboard')));
        $cta_url_e = htmlspecialchars($cta_url, ENT_QUOTES, 'UTF-8');
        $cta_label_e = htmlspecialchars($cta_label, ENT_QUOTES, 'UTF-8');
        $cta_html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:100%;margin:0 0 18px 0;"><tr><td align="center" style="padding:0 12px;"><table role="presentation" cellspacing="0" cellpadding="0" border="0" style="max-width:100%;border-radius:999px;background-color:' . $accent_color . ';"><tr><td align="center"><a href="' . $cta_url_e . '" style="display:inline-block;padding:12px 22px;color:#ffffff;font-size:13.5px;font-weight:700;line-height:1.3;text-decoration:none;font-family:Arial,Helvetica,sans-serif;word-break:break-word;">' . $cta_label_e . '</a></td></tr></table></td></tr></table>';
    }

    $preheader = htmlspecialchars($preheader_txt, ENT_QUOTES, 'UTF-8');
    $body = '<span style="display:none!important;visibility:hidden;opacity:0;height:0;width:0;overflow:hidden;mso-hide:all;">' . $preheader . '</span>'
        . '<p style="margin:0 0 10px 0;color:#0f172a;font-size:15px;font-weight:700;">' . $greeting . '</p>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:' . $card_bg . ';border:1px solid ' . $card_border . ';border-radius:12px;margin:0 0 18px 0;">'
        . '<tr><td style="padding:18px 18px;text-align:center;">'
        . '<span style="display:inline-block;padding:4px 12px;background-color:' . $pill_bg . ';color:' . $accent_color . ';border-radius:999px;font-size:11px;font-weight:700;letter-spacing:1px;font-family:Arial,Helvetica,sans-serif;">' . $badge_label . '</span>'
        . '<div style="margin-top:10px;color:#0f172a;font-size:19px;font-weight:800;letter-spacing:-0.2px;font-family:Arial,Helvetica,sans-serif;">' . $headline . '</div>'
        . '</td></tr></table>'
        . '<p style="margin:0 0 18px 0;color:#475569;font-size:14.5px;line-height:1.6;font-family:Arial,Helvetica,sans-serif;">' . $summary_html . '</p>'
        . $rows_html
        . $note_html
        . $cta_html
        . '<p style="margin:0;color:#64748b;font-size:12.5px;line-height:1.5;">You are receiving this service notification because you have an active account with us. Log in to your dashboard or mobile app anytime for real-time rates and availability.</p>';

    return array('subject' => $subject, 'body' => $body);
}

function mailDesignTemplate($title, $message, $details_array, $show_app = true) {
    global $connection_server;

    // All outgoing messages use one shell, including saved full-document designs.
    if (strpos(ltrim((string)$message), '<!-- bc-email-shell:v2 -->') === 0) return bc_email_prepare_assets($message, bc_email_brand()['host']);
    if (preg_match('/<(?:html|body)\b/i', (string)$message)) {
        $message = bc_extractEmailBodyContent($message);
    }

    $brand = bc_email_brand();
    $message = bc_email_prepare_assets($message, $brand['host']);
    $mail_title = !empty(trim(strip_tags($title))) ? trim(strip_tags($title)) : 'Notification';
    $mail_message = str_replace("\n", "<br/>", trim($message));

    $website_url = $brand['host'];
    $primary_color = $brand['color'];
    $dark_color = $brand['dark'];
    $site_name_e = htmlspecialchars($brand['site_name'], ENT_QUOTES, 'UTF-8');
    $base_url = $website_url !== '' ? 'https://' . $website_url : '';

    // Inbox preview text: the first words of the message itself (OTP bodies
    // lead with their hidden code line, so codes surface without opening).
    $preheader = trim(preg_replace('/\s+/', ' ', strip_tags($mail_message)));
    $preheader = htmlspecialchars(substr($preheader, 0, 110), ENT_QUOTES, 'UTF-8');

    // Optional label => value details (transaction receipts pass these in).
    $details_html = '';
    if (is_array($details_array)) {
        $clean_rows = array();
        foreach ($details_array as $k => $v) {
            if (!is_string($k) || $v === null || $v === '') continue;
            $clean_rows[] = array($k, (string)$v);
        }
        $rows = '';
        $total_rows = count($clean_rows);
        foreach ($clean_rows as $idx => $pair) {
            $border_css = ($idx < $total_rows - 1) ? 'border-bottom:1px solid #eef2f7;' : '';
            $rows .= '<tr><td style="padding:10px 16px;' . $border_css . 'color:#64748b;font-size:13px;font-family:Arial,Helvetica,sans-serif;vertical-align:top;white-space:nowrap;">' . htmlspecialchars($pair[0], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td align="right" style="padding:10px 16px;' . $border_css . 'color:#0f172a;font-size:13.5px;font-weight:600;font-family:Arial,Helvetica,sans-serif;vertical-align:top;word-break:break-word;">' . htmlspecialchars($pair[1], ENT_QUOTES, 'UTF-8') . '</td></tr>';
        }
        if ($rows !== '') {
            $details_html = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;margin:20px 0;">' . $rows . '</table>';
        }
    }

    $services_html = '';
    if ($brand['vendor_id'] > 0 && $base_url !== '') {
        $services_list = [
            'data' => ['label' => 'Data Bundle', 'link' => '/web/Data.php'],
            'airtime' => ['label' => 'Airtime VTU', 'link' => '/web/Airtime.php'],
            'cable' => ['label' => 'Cable TV', 'link' => '/web/Cable.php'],
            'electric' => ['label' => 'Electricity', 'link' => '/web/Electric.php'],
            'betting' => ['label' => 'Betting Fund', 'link' => '/web/Betting.php'],
            'exam' => ['label' => 'Exam PIN', 'link' => '/web/Exam.php'],
            'bulk_sms' => ['label' => 'Bulk SMS', 'link' => '/web/BulkSMS.php'],
            'virtual_card' => ['label' => 'Virtual Card', 'link' => '/web/VirtualCard.php'],
            'gift_card' => ['label' => 'Gift Cards', 'link' => '/web/GiftCard.php'],
            'crypto_hub' => ['label' => 'Crypto Hub', 'link' => '/web/CryptoHub.php'],
            'data_card' => ['label' => 'Print Hub', 'link' => '/web/PrintHub.php'],
            'withdraw' => ['label' => 'Wallet to Bank', 'link' => '/web/SendFund.php'],
        ];
        $sc_q = mysqli_query($connection_server, "SELECT service_name, status FROM sas_service_control WHERE vendor_id='" . (int)$brand['vendor_id'] . "'");
        $sc_settings = [];
        if ($sc_q) {
            while ($sc_r = mysqli_fetch_assoc($sc_q)) $sc_settings[$sc_r['service_name']] = $sc_r['status'];
        }
        $chips = '';
        foreach ($services_list as $key => $data) {
            if (isset($sc_settings[$key]) && $sc_settings[$key] != 1) continue;
            $chips .= '<a href="' . $base_url . $data['link'] . '" style="display:inline-block;padding:7px 14px;background-color:#f1f5f9;border:1px solid #e2e8f0;border-radius:999px;text-decoration:none;color:' . $dark_color . ';font-size:12px;margin:4px;font-family:Arial,Helvetica,sans-serif;font-weight:700;">' . $data['label'] . '</a>';
        }
        if ($chips !== '') {
            $services_html = '<tr><td style="padding:20px 25px 18px 25px;border-top:1px solid #eef2f7;text-align:center;">'
                . '<p style="margin:0 0 10px 0;color:#94a3b8;font-size:11px;letter-spacing:1.8px;font-family:Arial,Helvetica,sans-serif;font-weight:700;">QUICK SERVICES</p>' . $chips . '</td></tr>';
        }
    }

    $app_section_html = '';
    if ($show_app && $base_url !== '') {
        $app_url = bc_email_asset_url($brand['apk_url'], $brand['host']);
        if ($app_url === '' || stripos($app_url, 'cid:') === 0) $app_url = $base_url . '/DownloadApp.php';
        $app_url_e = htmlspecialchars($app_url, ENT_QUOTES, 'UTF-8');
        $app_icon_html = '';
        if (!empty($brand['app_icon_url'])) {
            $app_icon_html = '<div style="margin-top:10px;"><a href="' . $app_url_e . '" target="_blank" rel="noopener" style="display:inline-block;text-decoration:none;">'
                . '<img src="' . htmlspecialchars($brand['app_icon_url'], ENT_QUOTES, 'UTF-8') . '" alt="Get it on Google Play" style="height:46px;width:auto;display:block;border:0;border-radius:8px;margin:0 auto;">'
                . '</a></div>';
        }
        $app_cta = '<div style="margin-top:10px;"><a href="' . $app_url_e . '" target="_blank" rel="noopener" style="display:inline-block;padding:9px 20px;background-color:' . $primary_color . ';color:#ffffff !important;text-decoration:none;border-radius:999px;font-family:Arial,Helvetica,sans-serif;font-weight:700;font-size:13px;">Download the app</a></div>';
        $app_section_html = '<tr><td style="padding:22px 25px;background-color:#f8fafc;text-align:center;border-top:1px solid #eef2f7;">'
            . '<p style="margin:0;font-size:11px;color:#64748b;font-weight:700;letter-spacing:1.8px;font-family:Arial,Helvetica,sans-serif;">GET THE ANDROID APP</p>'
            . $app_icon_html
            . $app_cta . '</td></tr>';
    }

    $logo_html = $brand['logo_url'] !== ''
        ? '<img src="' . htmlspecialchars($brand['logo_url'], ENT_QUOTES, 'UTF-8') . '" alt="' . $site_name_e . '" style="max-height:46px;width:auto;background-color:#ffffff;border-radius:12px;padding:6px 10px;">'
        : '<span style="display:inline-block;background-color:#ffffff;color:' . $dark_color . ';font-family:Arial,Helvetica,sans-serif;font-weight:800;font-size:20px;border-radius:12px;padding:8px 16px;">' . $site_name_e . '</span>';

    $html = '<!-- bc-email-shell:v2 --><div style="display:none!important;visibility:hidden;opacity:0;height:0;width:0;overflow:hidden;mso-hide:all;">' . $preheader . '</div>'
    . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;table-layout:fixed;background-color:#edf1f6;">'
    . '<tr><td align="center" style="padding:28px 12px 36px 12px;">'
    . '<table role="presentation" width="600" cellspacing="0" cellpadding="0" style="background-color:#ffffff;margin:0 auto;width:100%;max-width:600px;border-spacing:0;border-radius:16px;overflow:hidden;border:1px solid #e2e8f0;">'
    . '<tr><td align="center" style="background-color:' . $primary_color . ';padding:26px 25px 22px 25px;text-align:center;">'
    . $logo_html
    . '<div style="color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:19px;font-weight:800;margin-top:10px;letter-spacing:0.2px;">' . $site_name_e . '</div>'
    . '<div style="color:#f1f5f9;font-family:Arial,Helvetica,sans-serif;font-size:12.5px;margin-top:4px;">Fast payments, data, airtime &amp; bills — done in seconds.</div>'
    . '</td></tr>'
    . '<tr><td style="padding:28px 28px 20px 28px;line-height:1.6;font-family:Arial,Helvetica,sans-serif;">'
    . '<h1 style="margin:0 0 16px 0;color:#0f172a;font-size:20px;font-weight:800;line-height:1.3;font-family:Arial,Helvetica,sans-serif;">' . htmlspecialchars($mail_title, ENT_QUOTES, 'UTF-8') . '</h1>'
    . '<div style="color:#475569;font-size:14.5px;">' . $mail_message . '</div>'
    . $details_html
    . ($base_url !== '' ? '<div style="text-align:center;margin:24px 0 4px 0;"><a href="' . $base_url . '/web/Dashboard.php" style="display:inline-block;padding:12px 28px;background-color:' . $primary_color . ';color:#ffffff !important;text-decoration:none;border-radius:999px;font-weight:700;font-size:14px;font-family:Arial,Helvetica,sans-serif;">Open Dashboard</a></div>' : '')
    . '</td></tr>'
    . $services_html
    . $app_section_html
    . '<tr><td style="padding:22px 25px;background-color:#0f172a;text-align:center;">'
    . '<p style="margin:0 0 6px 0;font-size:13px;color:#e2e8f0;font-weight:700;font-family:Arial,Helvetica,sans-serif;">Need help?</p>'
    . '<a href="mailto:' . htmlspecialchars($brand['support_email'], ENT_QUOTES, 'UTF-8') . '" style="text-decoration:none;color:#7dd3fc;font-size:13.5px;font-weight:700;font-family:Arial,Helvetica,sans-serif;">' . htmlspecialchars($brand['support_email'], ENT_QUOTES, 'UTF-8') . '</a>'
    . '<p style="margin:14px 0 4px 0;color:#94a3b8;font-size:11.5px;font-family:Arial,Helvetica,sans-serif;">&copy; ' . date('Y') . ' ' . $site_name_e . '. All rights reserved.</p>'
    . '<p style="margin:0;color:#64748b;font-size:11.5px;font-family:Arial,Helvetica,sans-serif;">You received this email because you have an account with ' . $site_name_e . '. Please do not reply to automated messages.</p>'
    . '</td></tr>'
    . '</table></td></tr></table>';

    return $html;
}
