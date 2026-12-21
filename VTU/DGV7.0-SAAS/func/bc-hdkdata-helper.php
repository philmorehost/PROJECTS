<?php
require_once __DIR__ . '/bc-vtu-runtime.php';
require_once __DIR__ . '/bc-gateway.php';

if (!function_exists('bc_hdk_is_provider_url')) {
    function bc_hdk_is_provider_url($url)
    {
        $u = strtolower(trim((string)$url));
        return ($u !== '' && (strpos($u, 'hdkdata') !== false || strpos($u, 'rpidatang') !== false));
    }
}

if (!function_exists('bc_hdk_normalize_token')) {
    function bc_hdk_normalize_token($api_key)
    {
        $clean = trim((string)$api_key);
        $clean = preg_replace('/^(?:authorization\s*:\s*)?token(?:\s*:|\s+|$)/i', '', $clean);
        return trim((string)$clean, " \t\n\r\0\x0B\"'");
    }
}

if (!function_exists('bc_hdk_provider_label')) {
    function bc_hdk_provider_label($url)
    {
        $u = strtolower((string)$url);
        if (strpos($u, 'rpidatang') !== false) {
            return 'RPIDATANG';
        }
        if (strpos($u, 'hdkdata') !== false) {
            return 'HDKDATA';
        }
        return strtoupper(preg_replace('#^https?://#i', '', trim((string)$url)));
    }
}

if (!function_exists('bc_hdk_provider_family')) {
    function bc_hdk_provider_family($url)
    {
        $u = strtolower(trim((string)$url));
        if ($u === '') {
            return '';
        }
        if (strpos($u, 'rpidatang') !== false) {
            return 'rpidatang';
        }
        if (strpos($u, 'hdkdata') !== false) {
            return 'hdkdata';
        }
        return '';
    }
}

if (!function_exists('bc_hdk_get_active_apis')) {
    /**
     * Return activated HDKDATA / rPiDATANG API rows for a vendor.
     * An API provider is considered activated only when status = 1 and a non-empty API key is configured.
     */
    function bc_hdk_get_active_apis($connection_server, $vendor_id, $api_id = 0)
    {
        $vid = (int)$vendor_id;
        $aid = (int)$api_id;
        if (!($connection_server instanceof mysqli) || $vid <= 0) {
            return array();
        }
        $sql = "SELECT id, api_type, api_base_url, api_key FROM sas_apis WHERE vendor_id='$vid' AND status=1 AND (LOWER(api_base_url) LIKE '%hdkdata%' OR LOWER(api_base_url) LIKE '%rpidatang%') AND TRIM(COALESCE(api_key, '')) <> ''";
        if ($aid > 0) {
            $sql .= " AND id='$aid' LIMIT 1";
        } else {
            $sql .= " ORDER BY id ASC";
        }
        $res = @mysqli_query($connection_server, $sql);
        if (!$res) {
            return array();
        }
        $active = array();
        while ($row = mysqli_fetch_assoc($res)) {
            if (!bc_hdk_is_provider_url($row['api_base_url'] ?? '')) {
                continue;
            }
            if (bc_hdk_normalize_token($row['api_key'] ?? '') === '') {
                continue;
            }
            $active[] = $row;
        }
        return $active;
    }
}

if (!function_exists('bc_hdk_get_family_api_ids')) {
    /**
     * Return all sas_apis IDs for a vendor that belong to the same provider family (hdkdata or rpidatang).
     */
    function bc_hdk_get_family_api_ids($connection_server, $vendor_id, $base_url)
    {
        $vid = (int)$vendor_id;
        $family = bc_hdk_provider_family($base_url);
        if (!($connection_server instanceof mysqli) || $vid <= 0 || $family === '') {
            return array();
        }
        $like = mysqli_real_escape_string($connection_server, '%' . $family . '%');
        $res = @mysqli_query($connection_server, "SELECT id, api_base_url FROM sas_apis WHERE vendor_id='$vid' AND LOWER(api_base_url) LIKE '$like'");
        if (!$res) {
            return array();
        }
        $ids = array();
        while ($row = mysqli_fetch_assoc($res)) {
            if (bc_hdk_provider_family($row['api_base_url'] ?? '') === $family) {
                $ids[] = (int)$row['id'];
            }
        }
        return $ids;
    }
}

if (!function_exists('bc_hdk_same_domain_redirect_allowed')) {
    function bc_hdk_same_domain_redirect_allowed($current_url, $redirect_url)
    {
        $cur = @parse_url((string)$current_url);
        $nxt = @parse_url((string)$redirect_url);
        if (!is_array($cur) || !is_array($nxt)) {
            return false;
        }
        $scheme = strtolower((string)($nxt['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return false;
        }
        $cur_host = preg_replace('/^www\./i', '', strtolower((string)($cur['host'] ?? '')));
        $nxt_host = preg_replace('/^www\./i', '', strtolower((string)($nxt['host'] ?? '')));
        return ($cur_host !== '' && $cur_host === $nxt_host);
    }
}

if (!function_exists('bc_hdk_http_request')) {
    /**
     * Execute an HTTPS request to HDKDATA / rPiDATANG, safely following only same-domain
     * www./non-www. HTTPS redirects (since bc_vtu_curl_exec disables CURLOPT_FOLLOWLOCATION).
     */
    function bc_hdk_http_request($base_url, $path, $api_key, $method = 'GET', $json_body = null, $timeout = 30)
    {
        $token = bc_hdk_normalize_token($api_key);
        $url = bc_vtu_provider_url($base_url, $path);
        if ($token === '') {
            return array(
                'raw'       => '',
                'json'      => array(),
                'http_code' => 0,
                'errno'     => 0,
                'error'     => 'Missing provider API key',
                'url'       => $url,
            );
        }
        $method = strtoupper((string)$method);
        $body_str = null;
        if ($json_body !== null) {
            $body_str = is_string($json_body) ? $json_body : json_encode($json_body);
        }

        $headers = array(
            "Authorization: Token " . $token,
            "Accept: application/json",
        );
        if ($method === 'POST' || $body_str !== null) {
            $headers[] = "Content-Type: application/json";
        }

        $hops = 0;
        $max_hops = 2;
        $raw = '';
        $http_code = 0;
        $errno = 0;
        $error = '';

        while (true) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, (int)$timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, (string)$body_str);
            } else {
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            }

            $effective_timeout = max(5, min(60, (int)$timeout));
            $raw = bc_vtu_curl_exec($ch, false, $effective_timeout !== 30 ? $effective_timeout : null);
            $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $redirect_url = defined('CURLINFO_REDIRECT_URL') ? (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '';

            if ($errno === 0 && in_array($http_code, array(301, 302, 303, 307, 308), true) && $redirect_url !== '' && $hops < $max_hops && bc_hdk_same_domain_redirect_allowed($url, $redirect_url)) {
                $url = $redirect_url;
                $hops++;
                continue;
            }
            break;
        }

        $json = function_exists('bc_gateway_json_decode') ? bc_gateway_json_decode($raw) : json_decode((string)$raw, true);
        if (!is_array($json)) {
            $json = array();
        }

        return array(
            'raw'       => $raw,
            'json'      => $json,
            'http_code' => $http_code,
            'errno'     => $errno,
            'error'     => $error,
            'url'       => $url,
        );
    }
}

if (!function_exists('bc_hdk_network_id')) {
    function bc_hdk_network_id($network)
    {
        $n = strtolower(trim((string)$network));
        $map = array(
            'mtn'     => 1,
            'glo'     => 2,
            '9mobile' => 3,
            'etisalat'=> 3,
            'airtel'  => 4,
        );
        return $map[$n] ?? 0;
    }
}

if (!function_exists('bc_hdk_normalize_network_key')) {
    function bc_hdk_normalize_network_key($raw_network)
    {
        $n = strtolower(trim((string)$raw_network));
        if ($n === '1' || strpos($n, 'mtn') !== false) return 'mtn';
        if ($n === '2' || strpos($n, 'glo') !== false) return 'glo';
        if ($n === '3' || strpos($n, '9mobile') !== false || strpos($n, 'etisalat') !== false) return '9mobile';
        if ($n === '4' || strpos($n, 'airtel') !== false) return 'airtel';
        return '';
    }
}

if (!function_exists('bc_hdk_extract_days')) {
    function bc_hdk_extract_days($text)
    {
        $s = strtolower(trim((string)$text));
        if ($s === '') return 30;
        if (preg_match('/(\d+)\s*(?:days?|dy)/i', $s, $m)) {
            return (int)$m[1];
        }
        if (preg_match('/(\d+)\s*(?:weeks?|wks?)/i', $s, $m)) {
            return (int)$m[1] * 7;
        }
        if (preg_match('/(\d+)\s*(?:months?|mnths?|mos?)/i', $s, $m)) {
            return (int)$m[1] * 30;
        }
        if (preg_match('/(\d+)\s*(?:years?|yrs?)/i', $s, $m)) {
            return (int)$m[1] * 365;
        }
        if (preg_match('/\b(monthly|1\s*month)\b/i', $s)) return 30;
        if (preg_match('/\b(weekly|1\s*week)\b/i', $s)) return 7;
        if (preg_match('/\b(daily|1\s*day)\b/i', $s)) return 1;
        return 30;
    }
}

if (!function_exists('bc_hdk_classify_plan_type')) {
    /**
     * Classify provider plan_type (SME, CG, CORPORATE GIFTING, GIFTING, DATA SHARE, DIRECT, AWOOF, etc.)
     * onto DGV7 service buckets: sme | cg | shared | dd.
     */
    function bc_hdk_classify_plan_type($plan_type, $plan_name = '')
    {
        $pt = strtoupper(trim((string)$plan_type));
        $pn = strtoupper(trim((string)$plan_name));
        $hay = trim($pt . ' ' . $pn);

        if (strpos($pt, 'CORPORATE') !== false || strpos($pt, 'CG') !== false || strpos($pn, 'CORPORATE') !== false || preg_match('/\bCG\b/', $hay)) {
            return 'cg';
        }
        if (strpos($pt, 'SHARE') !== false || strpos($pt, 'DATASHARE') !== false || strpos($pn, 'DATA SHARE') !== false || strpos($pn, 'DATASHARE') !== false) {
            return 'shared';
        }
        if (strpos($pt, 'SME') !== false || preg_match('/\bSME\b/', $pn)) {
            return 'sme';
        }
        if (strpos($pt, 'GIFTING') !== false || strpos($pt, 'DIRECT') !== false || strpos($pt, 'AWOOF') !== false || strpos($pt, 'REGULAR') !== false || strpos($pt, 'COUPON') !== false) {
            return 'dd';
        }
        return 'dd';
    }
}

if (!function_exists('bc_hdk_collect_plan_rows')) {
    function bc_hdk_collect_plan_rows($node, $hint_network = '', &$out = array(), $depth = 0)
    {
        if (!is_array($node) || $depth > 6) {
            return;
        }
        $has_id = isset($node['id']) || isset($node['dataplan_id']) || isset($node['plan_id']);
        $has_price = isset($node['plan_amount']) || isset($node['price']) || isset($node['amount']);
        $has_plan_label = isset($node['plan']) || isset($node['plan_name']) || isset($node['name']) || isset($node['size']);
        if ($has_id && ($has_price || $has_plan_label)) {
            $node['_hint_network'] = $hint_network;
            $out[] = $node;
            return;
        }

        foreach ($node as $key => $val) {
            if (!is_array($val)) {
                continue;
            }
            $next_hint = $hint_network;
            if (is_string($key)) {
                $nk = bc_hdk_normalize_network_key($key);
                if ($nk !== '') {
                    $next_hint = $nk;
                }
            }
            bc_hdk_collect_plan_rows($val, $next_hint, $out, $depth + 1);
        }
    }
}

if (!function_exists('bc_hdk_fetch_network_plans')) {
    /**
     * Fetch data plans and prices from HDKDATA / rPiDATANG live catalogue endpoints.
     * Probes /api/get/network/ first, then falls back to /api/user/ and /api/network/
     * when the primary endpoint returns a server/not-found error or empty catalogue.
     */
    function bc_hdk_fetch_network_plans($base_url, $api_key, $network = 'all', $service_type = 'all')
    {
        $endpoints = array('/api/get/network/', '/api/user/', '/api/network/');
        $raw_rows = array();
        $used_endpoint = '';
        $last_http_code = 0;
        $last_error = '';

        foreach ($endpoints as $ep) {
            $res = bc_hdk_http_request($base_url, $ep, $api_key, 'GET', null, 30);
            if ($res['errno'] !== 0) {
                $last_http_code = 0;
                $last_error = 'Unable to connect to provider: ' . ($res['error'] ?: 'transport error');
                continue;
            }
            $last_http_code = (int)($res['http_code'] ?? 0);
            if (in_array($last_http_code, array(401, 403), true)) {
                $msg = bc_hdk_extract_error_message($res['json'], 'HTTP ' . $last_http_code);
                return array('success' => false, 'http_code' => $last_http_code, 'endpoint' => $ep, 'error' => 'Provider returned ' . $msg, 'plans' => array());
            }
            if ($last_http_code < 200 || $last_http_code >= 300 || empty($res['json'])) {
                $msg = bc_hdk_extract_error_message($res['json'], 'HTTP ' . $last_http_code);
                $last_error = 'Provider returned ' . $msg;
                continue;
            }
            $candidate_rows = array();
            bc_hdk_collect_plan_rows($res['json'], '', $candidate_rows);
            if (!empty($candidate_rows)) {
                $raw_rows = $candidate_rows;
                $used_endpoint = $ep;
                break;
            }
            $last_error = 'Provider returned an empty plan catalogue on ' . $ep;
        }

        if ($used_endpoint === '') {
            return array(
                'success'   => false,
                'http_code' => $last_http_code,
                'endpoint'  => '',
                'error'     => $last_error !== '' ? $last_error : 'Unable to retrieve plans from provider',
                'plans'     => array(),
            );
        }

        $req_net = strtolower(trim((string)$network));
        $req_type = strtolower(trim((string)$service_type));
        // Strip '-data' suffix if caller passed 'sme-data', 'cg-data', etc.
        $req_type = preg_replace('/-data$/', '', $req_type);

        $plans = array();
        $seen = array();
        foreach ($raw_rows as $row) {
            $id = trim((string)($row['dataplan_id'] ?? $row['plan_id'] ?? $row['id'] ?? ''));
            if ($id === '') continue;

            $net_key = bc_hdk_normalize_network_key($row['plan_network'] ?? $row['network_name'] ?? $row['network'] ?? $row['_hint_network'] ?? '');
            if ($net_key === '') continue;
            if ($req_net !== '' && $req_net !== 'all' && $net_key !== $req_net) continue;

            $plan_type = trim((string)($row['plan_type'] ?? $row['type'] ?? ''));
            $plan_label = trim((string)($row['plan'] ?? $row['plan_name'] ?? $row['name'] ?? $row['size'] ?? ''));
            $validity_str = trim((string)($row['month_validate'] ?? $row['validity'] ?? ''));
            $price = (float)preg_replace('/[^0-9.]/', '', (string)($row['plan_amount'] ?? $row['price'] ?? $row['amount'] ?? 0));

            if ($plan_label === '' || $price <= 0) continue;

            $bucket = bc_hdk_classify_plan_type($plan_type, $plan_label);
            if ($req_type !== '' && $req_type !== 'all' && $bucket !== $req_type) continue;

            if (isset($seen[$net_key . ':' . $id])) continue;
            $seen[$net_key . ':' . $id] = true;

            $days = bc_hdk_extract_days($validity_str !== '' ? $validity_str : $plan_label);
            $display_name = strtoupper($net_key) . ' ' . $plan_label;
            if ($plan_type !== '' && stripos($display_name, $plan_type) === false) {
                $display_name .= ' (' . $plan_type . ')';
            }
            if ($validity_str !== '' && stripos($display_name, $validity_str) === false) {
                $display_name .= ' - ' . $validity_str;
            }

            $plans[] = array(
                'name'       => $display_name,
                'code'       => $id,
                'price'      => $price,
                'days'       => $days,
                'network'    => $net_key,
                'plan_type'  => $plan_type,
                'bucket'     => $bucket,
                'size_label' => $plan_label,
            );
        }

        return array('success' => true, 'http_code' => 200, 'endpoint' => $used_endpoint, 'error' => '', 'plans' => $plans);
    }
}

if (!function_exists('bc_hdk_resolve_plan_id')) {
    /**
     * Resolve DGV7 $quantity (either a legacy size key like '1gb', a numeric fetched plan ID like '328',
     * or a size string matched dynamically against GET /api/get/network/) into a numeric provider plan ID.
     */
    function bc_hdk_resolve_plan_id($product_name, $quantity, $legacy_plan_map = array(), $base_url = '', $api_key = '', $service_type = 'all')
    {
        $qty = strtolower(trim((string)$quantity));
        if ($qty === '') {
            return 0;
        }
        if (isset($legacy_plan_map[$qty]) && trim((string)$legacy_plan_map[$qty]) !== '') {
            return (int)$legacy_plan_map[$qty];
        }
        if (ctype_digit($qty) && (int)$qty > 0) {
            return (int)$qty;
        }
        if ($base_url !== '' && $api_key !== '') {
            $fetched = bc_hdk_fetch_network_plans($base_url, $api_key, $product_name, $service_type);
            if (!empty($fetched['plans'])) {
                $norm_qty = preg_replace('/[^a-z0-9.]/', '', $qty);
                foreach ($fetched['plans'] as $p) {
                    $norm_size = preg_replace('/[^a-z0-9.]/', '', strtolower((string)($p['size_label'] ?? '')));
                    if ($norm_size !== '' && $norm_size === $norm_qty) {
                        return (int)$p['code'];
                    }
                }
            }
        }
        return 0;
    }
}

if (!function_exists('bc_hdk_list_transactions')) {
    /**
     * Fetch data transaction history via GET /api/data/.
     */
    function bc_hdk_list_transactions($base_url, $api_key, $timeout = 45)
    {
        $res = bc_hdk_http_request($base_url, '/api/data/', $api_key, 'GET', null, (int)$timeout);
        if ($res['errno'] !== 0) {
            return array('success' => false, 'error' => 'Transport error: ' . ($res['error'] ?: 'unable to reach provider'), 'http_code' => $res['http_code'], 'errno' => (int)$res['errno'], 'items' => array());
        }
        if ($res['http_code'] < 200 || $res['http_code'] >= 300) {
            return array('success' => false, 'error' => bc_hdk_extract_error_message($res['json'], 'HTTP ' . $res['http_code']), 'http_code' => $res['http_code'], 'errno' => 0, 'items' => array());
        }
        $json = $res['json'];
        $items = array();
        if (isset($json['results']) && is_array($json['results'])) {
            $items = $json['results'];
        } elseif (isset($json['data']) && is_array($json['data'])) {
            $items = $json['data'];
        } elseif (isset($json[0]) && is_array($json[0])) {
            $items = $json;
        }
        return array('success' => true, 'error' => '', 'http_code' => $res['http_code'], 'errno' => 0, 'items' => $items);
    }
}

if (!function_exists('bc_hdk_normalize_phone11')) {
    function bc_hdk_normalize_phone11($phone)
    {
        $digits = preg_replace('/\D+/', '', (string)$phone);
        if (strlen($digits) === 13 && substr($digits, 0, 3) === '234') {
            return '0' . substr($digits, 3);
        }
        if (strlen($digits) === 10) {
            return '0' . $digits;
        }
        return $digits;
    }
}

if (!function_exists('bc_hdk_query_transaction')) {
    /**
     * Query an individual transaction via GET /api/data/{id}, falling back to GET /api/data/
     * list lookup if {id} is empty or returned no clear verdict.
     */
    function bc_hdk_query_transaction($base_url, $api_key, $api_reference = '', $phone_no = '', $local_date = '')
    {
        $api_ref = trim((string)$api_reference);
        if ($api_ref !== '') {
            $single = bc_hdk_http_request($base_url, '/api/data/' . rawurlencode($api_ref), $api_key, 'GET', null, 30);
            $single_http = (int)($single['http_code'] ?? 0);
            $single_errno = (int)($single['errno'] ?? 0);
            // Transport failures, timeouts, 401/403 auth errors, and 5xx outages are NOT order
            // verdicts and must not fall back to a second heavy GET /api/data/ request.
            if ($single_errno !== 0 || in_array($single_http, array(401, 403), true) || $single_http >= 500) {
                return array(
                    'verdict'       => null,
                    'json'          => is_array($single['json'] ?? null) ? $single['json'] : array(),
                    'raw'           => (string)($single['raw'] ?? ''),
                    'api_reference' => $api_ref,
                    'status_text'   => '',
                    'http_code'     => $single_http,
                    'errno'         => $single_errno,
                );
            }
            $verdict = bc_hdk_provider_verdict($single['json']);
            if ($verdict !== null) {
                return array(
                    'verdict'       => $verdict,
                    'json'          => $single['json'],
                    'raw'           => $single['raw'],
                    'api_reference' => (string)($single['json']['id'] ?? $api_ref),
                    'status_text'   => (string)($single['json']['Status'] ?? bc_hdk_extract_error_message($single['json'], $verdict)),
                    'http_code'     => $single['http_code'],
                    'errno'         => $single['errno'],
                );
            }
        }

        // Fallback: query GET /api/data/ transaction feed
        $list = bc_hdk_list_transactions($base_url, $api_key);
        if (!empty($list['success']) && !empty($list['items'])) {
            if ($api_ref !== '') {
                foreach ($list['items'] as $row) {
                    if (!is_array($row)) continue;
                    $rid = trim((string)($row['id'] ?? ''));
                    $rident = trim((string)($row['ident'] ?? ''));
                    if ($rid === $api_ref || ($rident !== '' && $rident === $api_ref)) {
                        $v = bc_hdk_provider_verdict($row);
                        if ($v !== null) {
                            return array(
                                'verdict'       => $v,
                                'json'          => $row,
                                'raw'           => json_encode($row),
                                'api_reference' => $rid !== '' ? $rid : $api_ref,
                                'status_text'   => (string)($row['Status'] ?? bc_hdk_extract_error_message($row, $v)),
                                'http_code'     => $list['http_code'],
                                'errno'         => 0,
                            );
                        }
                    }
                }
            } elseif ($phone_no !== '' && $local_date !== '') {
                $target_phone = bc_hdk_normalize_phone11($phone_no);
                $target_ts = strtotime($local_date);
                $matches = array();
                if ($target_phone !== '' && $target_ts !== false) {
                    foreach ($list['items'] as $row) {
                        if (!is_array($row)) continue;
                        $row_phone = bc_hdk_normalize_phone11($row['mobile_number'] ?? '');
                        if ($row_phone !== $target_phone) continue;
                        $row_ts = strtotime((string)($row['create_date'] ?? $row['date'] ?? ''));
                        if ($row_ts !== false && abs($row_ts - $target_ts) <= 600) {
                            $matches[] = $row;
                        }
                    }
                }
                if (count($matches) === 1) {
                    $row = $matches[0];
                    $v = bc_hdk_provider_verdict($row);
                    if ($v !== null) {
                        return array(
                            'verdict'       => $v,
                            'json'          => $row,
                            'raw'           => json_encode($row),
                            'api_reference' => (string)($row['id'] ?? ''),
                            'status_text'   => (string)($row['Status'] ?? bc_hdk_extract_error_message($row, $v)),
                            'http_code'     => $list['http_code'],
                            'errno'         => 0,
                        );
                    }
                }
            }
        }

        return array(
            'verdict'       => null,
            'json'          => array(),
            'raw'           => '',
            'api_reference' => $api_ref,
            'status_text'   => '',
            'http_code'     => (int)($list['http_code'] ?? 0),
            'errno'         => (int)($list['errno'] ?? 0),
        );
    }
}
