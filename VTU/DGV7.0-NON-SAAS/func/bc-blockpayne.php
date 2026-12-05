<?php
/**
 * BlockPayne Cryptocurrency Payment Gateway Integration for CryptoHub (SAAS & NON-SAAS).
 *
 * Supports:
 *  - Non-custodial rail (`checkout_mode: "direct"`)
 *  - Custodial rail (`checkout_mode: "nowpayments"`, USD-quoted BTC & USDT-TRC20)
 *  - Smart Hybrid (`auto`: uses custodial rail for supported coins when active, else direct)
 *  - BlockPayne Inline Checkout (`inline.js`) modal & embedded container modes
 *  - Signed HMAC-SHA256 webhook verification (`X-BlockPayne-Signature`) + server-to-server
 *    reconciliation (`GET /api/v1/invoices/{invoice_id}`) with atomic InnoDB idempotency.
 */

if (!defined('BC_BP_DEFAULT_BASE_URL')) {
    define('BC_BP_DEFAULT_BASE_URL', 'https://blockpayne.payhub.com.ng');
}

if (!function_exists('bc_bp_read_setting')) {
    function bc_bp_read_setting($vendorId, $name, $default = '') {
        if (function_exists('bc_crypto_a2p_read_setting')) {
            return bc_crypto_a2p_read_setting($vendorId, $name, $default);
        }
        $vid = (int)$vendorId;
        $key = (string)$name;
        $db = $GLOBALS['connection_server'] ?? null;
        if ($db instanceof mysqli) {
            $stmt = $db->prepare('SELECT setting_value FROM sas_settings WHERE vendor_id=? AND setting_name=? ORDER BY id DESC LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('is', $vid, $key);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row && isset($row['setting_value'])) {
                    return (string)$row['setting_value'];
                }
                return $default;
            }
        }
        return function_exists('getVendorOption') ? (string)getVendorOption($vid, $key, $default) : $default;
    }
}

if (!function_exists('bc_bp_write_setting')) {
    function bc_bp_write_setting($vendorId, $name, $value) {
        if (function_exists('bc_crypto_a2p_write_setting')) {
            return bc_crypto_a2p_write_setting($vendorId, $name, $value);
        }
        $vid = (int)$vendorId;
        $key = substr((string)$name, 0, 220);
        $val = substr((string)$value, 0, 225);
        $db = $GLOBALS['connection_server'] ?? null;
        if ($db instanceof mysqli) {
            $chk = $db->prepare('SELECT id FROM sas_settings WHERE vendor_id=? AND setting_name=? ORDER BY id DESC LIMIT 1');
            if (!$chk) return false;
            $chk->bind_param('is', $vid, $key);
            $chk->execute();
            $row = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($row) {
                $upd = $db->prepare('UPDATE sas_settings SET setting_value=? WHERE vendor_id=? AND setting_name=?');
                if (!$upd) return false;
                $upd->bind_param('sis', $val, $vid, $key);
                $ok = $upd->execute();
                $upd->close();
                return (bool)$ok;
            }
            $ins = $db->prepare('INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES (?,?,?)');
            if (!$ins) return false;
            $ins->bind_param('iss', $vid, $key, $val);
            $ok = $ins->execute();
            $ins->close();
            return (bool)$ok;
        }
        if (function_exists('setVendorOption')) {
            setVendorOption($vid, $key, $val);
            return true;
        }
        return false;
    }
}

if (!function_exists('bc_bp_read_super_admin_option')) {
    function bc_bp_read_super_admin_option($name, $default = '') {
        $key = (string)$name;
        $db = $GLOBALS['connection_server'] ?? null;
        if ($db instanceof mysqli) {
            $stmt = $db->prepare('SELECT option_value FROM sas_super_admin_options WHERE option_name=? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('s', $key);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row && isset($row['option_value'])) {
                    return (string)$row['option_value'];
                }
                return $default;
            }
        }
        return function_exists('getSuperAdminOption') ? (string)getSuperAdminOption($key, $default) : $default;
    }
}

if (!function_exists('bc_bp_write_super_admin_option')) {
    function bc_bp_write_super_admin_option($name, $value) {
        $key = substr((string)$name, 0, 220);
        $val = substr((string)$value, 0, 225);
        $db = $GLOBALS['connection_server'] ?? null;
        if ($db instanceof mysqli) {
            $chk = $db->prepare('SELECT option_name FROM sas_super_admin_options WHERE option_name=? LIMIT 1');
            if (!$chk) return false;
            $chk->bind_param('s', $key);
            $chk->execute();
            $row = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($row) {
                $upd = $db->prepare('UPDATE sas_super_admin_options SET option_value=? WHERE option_name=?');
                if (!$upd) return false;
                $upd->bind_param('ss', $val, $key);
                $ok = $upd->execute();
                $upd->close();
                return (bool)$ok;
            }
            $ins = $db->prepare('INSERT INTO sas_super_admin_options (option_name, option_value) VALUES (?,?)');
            if (!$ins) return false;
            $ins->bind_param('ss', $key, $val);
            $ok = $ins->execute();
            $ins->close();
            return (bool)$ok;
        }
        if (function_exists('setSuperAdminOption')) {
            setSuperAdminOption($key, $val);
            return true;
        }
        return false;
    }
}

if (!function_exists('bc_bp_normalize_base_url')) {
    function bc_bp_normalize_base_url($url) {
        $u = trim((string)$url);
        if ($u === '') {
            return BC_BP_DEFAULT_BASE_URL;
        }
        $u = rtrim($u, '/');
        if (!preg_match('#^https?://[a-zA-Z0-9.\-:]+(?:/.*)?$#i', $u)) {
            return BC_BP_DEFAULT_BASE_URL;
        }
        $scheme = strtolower((string)parse_url($u, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($u, PHP_URL_HOST));
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && !$isLocal) {
            $u = preg_replace('#^http://#i', 'https://', $u);
        }
        return $u;
    }
}

if (!function_exists('bc_bp_asset_map')) {
    function bc_bp_asset_map() {
        return [
            'BTC'        => 'BTC',
            'ETH'        => 'ETH',
            'LTC'        => 'LTC',
            'BCH'        => 'BCH',
            'USDT_TRC20' => 'USDT-TRC20',
            'USDT-TRC20' => 'USDT-TRC20',
            'USDT_ERC20' => 'USDT-ERC20',
            'USDT-ERC20' => 'USDT-ERC20',
        ];
    }
}

if (!function_exists('bc_bp_to_coin')) {
    function bc_bp_to_coin($vtuAsset) {
        $k = strtoupper(trim((string)$vtuAsset));
        $map = bc_bp_asset_map();
        return $map[$k] ?? '';
    }
}

if (!function_exists('bc_bp_rail_assets')) {
    function bc_bp_rail_assets($rail) {
        $r = strtolower(trim((string)$rail));
        if ($r === 'nowpayments') {
            return ['BTC', 'USDT_TRC20'];
        }
        return ['BTC', 'ETH', 'LTC', 'BCH', 'USDT_TRC20', 'USDT_ERC20'];
    }
}

if (!function_exists('bc_bp_supports_asset')) {
    function bc_bp_supports_asset(array $cfg, $vtuAsset) {
        if (empty($cfg['enabled']) || trim((string)($cfg['api_key'] ?? '')) === '') {
            return false;
        }
        $asset = strtoupper(trim((string)$vtuAsset));
        return in_array($asset, bc_bp_rail_assets($cfg['rail'] ?? 'direct'), true);
    }
}

if (!function_exists('bc_bp_get_config')) {
    function bc_bp_get_config($vendorId) {
        $vid = (int)$vendorId;
        $db = $GLOBALS['connection_server'] ?? null;

        $row = null;
        $source = 'none';
        if ($db instanceof mysqli && $vid > 0) {
            $st = $db->prepare("SELECT * FROM sas_payment_gateways WHERE vendor_id=? AND gateway_name='blockpayne' LIMIT 1");
            if ($st) {
                $st->bind_param('i', $vid);
                $st->execute();
                $r = $st->get_result()->fetch_assoc();
                $st->close();
                if ($r) {
                    $row = $r;
                    $source = 'vendor';
                }
            }
            if (!$row || trim((string)($row['secret_key'] ?? '')) === '') {
                $st2 = $db->prepare("SELECT * FROM sas_super_admin_payment_gateways WHERE gateway_name='blockpayne' AND status=1 LIMIT 1");
                if ($st2) {
                    $st2->execute();
                    $r2 = $st2->get_result()->fetch_assoc();
                    $st2->close();
                    if ($r2 && trim((string)($r2['secret_key'] ?? '')) !== '' && (!$row || (int)($row['status'] ?? 2) === 1)) {
                        $row = $r2;
                        $source = 'super_admin';
                    }
                }
            }
        }

        $apiKey = trim((string)($row['secret_key'] ?? ''));
        $webhookSecret = trim((string)($row['webhook_secret'] ?? ''));
        if ($webhookSecret === '' && $source === 'super_admin') {
            $webhookSecret = trim(bc_bp_read_super_admin_option('bp_webhook_secret', ''));
        }
        $baseUrl = bc_bp_normalize_base_url((string)($row['public_key'] ?? ''));
        $rail = strtolower(trim((string)($row['encrypt_key'] ?? 'direct')));
        if (!in_array($rail, ['direct', 'nowpayments', 'auto'], true)) {
            $rail = 'direct';
        }
        $statusEnabled = $row ? ((int)($row['status'] ?? 2) === 1) : false;

        $defDisplay = ($source === 'super_admin') ? bc_bp_read_super_admin_option('bp_display_mode', 'modal') : 'modal';
        $defFiat = ($source === 'super_admin') ? bc_bp_read_super_admin_option('bp_fiat_currency', 'USD') : 'USD';
        $defAutoCredit = ($source === 'super_admin') ? bc_bp_read_super_admin_option('bp_auto_credit_sell', '1') : '1';

        $displayMode = strtolower(trim(bc_bp_read_setting($vid, 'bp_display_mode', $defDisplay)));
        if (!in_array($displayMode, ['modal', 'inline'], true)) {
            $displayMode = 'modal';
        }
        $fiatCurrency = strtoupper(trim(bc_bp_read_setting($vid, 'bp_fiat_currency', $defFiat)));
        if (!in_array($fiatCurrency, ['USD', 'NGN'], true)) {
            $fiatCurrency = 'USD';
        }
        if ($rail === 'nowpayments') {
            $fiatCurrency = 'USD';
        }
        $autoCreditSell = bc_bp_read_setting($vid, 'bp_auto_credit_sell', $defAutoCredit) !== '0';

        return [
            'vendor_id'        => $vid,
            'source'           => $source,
            'enabled'          => ($statusEnabled && $apiKey !== ''),
            'status_flag'      => $statusEnabled,
            'api_key'          => $apiKey,
            'has_api_key'      => ($apiKey !== ''),
            'webhook_secret'   => $webhookSecret,
            'has_webhook_secret' => ($webhookSecret !== ''),
            'base_url'         => $baseUrl,
            'inline_script_url'=> $baseUrl . '/inline.js',
            'rail'             => $rail,
            'display_mode'     => $displayMode,
            'fiat_currency'    => $fiatCurrency,
            'auto_credit_sell' => $autoCreditSell,
            'supported_assets' => bc_bp_rail_assets($rail),
        ];
    }
}

if (!function_exists('bc_bp_get_super_admin_config')) {
    function bc_bp_get_super_admin_config() {
        $db = $GLOBALS['connection_server'] ?? null;
        $row = null;
        if ($db instanceof mysqli) {
            $st = $db->prepare("SELECT * FROM sas_super_admin_payment_gateways WHERE gateway_name='blockpayne' LIMIT 1");
            if ($st) {
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
            }
        }
        $apiKey = trim((string)($row['secret_key'] ?? ''));
        $webhookSecret = trim(bc_bp_read_super_admin_option('bp_webhook_secret', ''));
        $baseUrl = bc_bp_normalize_base_url((string)($row['public_key'] ?? ''));
        $rail = strtolower(trim((string)($row['encrypt_key'] ?? 'direct')));
        if (!in_array($rail, ['direct', 'nowpayments', 'auto'], true)) {
            $rail = 'direct';
        }
        $statusEnabled = $row ? ((int)($row['status'] ?? 2) === 1) : false;
        $displayMode = strtolower(trim(bc_bp_read_super_admin_option('bp_display_mode', 'modal')));
        if (!in_array($displayMode, ['modal', 'inline'], true)) {
            $displayMode = 'modal';
        }
        $fiatCurrency = strtoupper(trim(bc_bp_read_super_admin_option('bp_fiat_currency', 'USD')));
        if (!in_array($fiatCurrency, ['USD', 'NGN'], true)) {
            $fiatCurrency = 'USD';
        }
        if ($rail === 'nowpayments') {
            $fiatCurrency = 'USD';
        }
        $autoCreditSell = bc_bp_read_super_admin_option('bp_auto_credit_sell', '1') !== '0';

        return [
            'vendor_id'          => 0,
            'source'             => 'super_admin',
            'enabled'            => ($statusEnabled && $apiKey !== ''),
            'status_flag'        => $statusEnabled,
            'api_key'            => $apiKey,
            'has_api_key'        => ($apiKey !== ''),
            'webhook_secret'     => $webhookSecret,
            'has_webhook_secret' => ($webhookSecret !== ''),
            'base_url'           => $baseUrl,
            'inline_script_url'  => $baseUrl . '/inline.js',
            'rail'               => $rail,
            'display_mode'       => $displayMode,
            'fiat_currency'      => $fiatCurrency,
            'auto_credit_sell'   => $autoCreditSell,
            'supported_assets'   => bc_bp_rail_assets($rail),
        ];
    }
}

if (!function_exists('bc_bp_save_super_admin_config')) {
    function bc_bp_save_super_admin_config(mysqli $db, array $input) {
        $cur = null;
        $chk = $db->prepare("SELECT * FROM sas_super_admin_payment_gateways WHERE gateway_name='blockpayne' LIMIT 1");
        if ($chk) {
            $chk->execute();
            $cur = $chk->get_result()->fetch_assoc();
            $chk->close();
        }
        $apiKeyIn = trim((string)($input['sp_bp_api_key'] ?? ''));
        $whSecretIn = trim((string)($input['sp_bp_webhook_secret'] ?? ''));
        $apiKey = $apiKeyIn !== '' ? $apiKeyIn : trim((string)($cur['secret_key'] ?? ''));
        $whSecret = $whSecretIn !== '' ? $whSecretIn : trim(bc_bp_read_super_admin_option('bp_webhook_secret', ''));

        $baseUrl = bc_bp_normalize_base_url((string)($input['sp_bp_base_url'] ?? ($cur['public_key'] ?? BC_BP_DEFAULT_BASE_URL)));
        $rail = strtolower(trim((string)($input['sp_bp_rail'] ?? ($cur['encrypt_key'] ?? 'direct'))));
        if (!in_array($rail, ['direct', 'nowpayments', 'auto'], true)) {
            $rail = 'direct';
        }
        $wantEnabled = !empty($input['sp_bp_enabled']);
        if ($wantEnabled && $apiKey === '') {
            return ['ok' => false, 'message' => 'Enter a Platform BlockPayne Merchant API Key (bp_live_...) before enabling.'];
        }
        $statusInt = $wantEnabled ? 1 : 2;
        $gwName = 'blockpayne';
        $pct = '0';

        if ($cur) {
            $upd = $db->prepare("UPDATE sas_super_admin_payment_gateways SET public_key=?, secret_key=?, encrypt_key=?, status=? WHERE gateway_name='blockpayne'");
            if (!$upd) {
                return ['ok' => false, 'message' => 'Failed to prepare super-admin BlockPayne update.'];
            }
            $upd->bind_param('sssi', $baseUrl, $apiKey, $rail, $statusInt);
            $ok = $upd->execute();
            $upd->close();
        } else {
            $ins = $db->prepare('INSERT INTO sas_super_admin_payment_gateways (gateway_name, public_key, secret_key, encrypt_key, percentage, status) VALUES (?,?,?,?,?,?)');
            if (!$ins) {
                return ['ok' => false, 'message' => 'Failed to prepare super-admin BlockPayne insert.'];
            }
            $ins->bind_param('sssssi', $gwName, $baseUrl, $apiKey, $rail, $pct, $statusInt);
            $ok = $ins->execute();
            $ins->close();
        }

        if (!$ok) {
            return ['ok' => false, 'message' => 'Database error while saving Platform BlockPayne settings.'];
        }

        $displayMode = strtolower(trim((string)($input['sp_bp_display_mode'] ?? 'modal')));
        if (!in_array($displayMode, ['modal', 'inline'], true)) {
            $displayMode = 'modal';
        }
        $fiatCur = strtoupper(trim((string)($input['sp_bp_fiat_currency'] ?? 'USD')));
        if (!in_array($fiatCur, ['USD', 'NGN'], true)) {
            $fiatCur = 'USD';
        }
        if ($rail === 'nowpayments') {
            $fiatCur = 'USD';
        }

        if ($whSecret !== '') {
            bc_bp_write_super_admin_option('bp_webhook_secret', $whSecret);
        }
        bc_bp_write_super_admin_option('bp_display_mode', $displayMode);
        bc_bp_write_super_admin_option('bp_fiat_currency', $fiatCur);
        bc_bp_write_super_admin_option('bp_auto_credit_sell', !empty($input['sp_bp_auto_credit_sell']) ? '1' : '0');
        if (isset($_SESSION['super_admin_options_cache'])) unset($_SESSION['super_admin_options_cache']);

        return [
            'ok' => true,
            'message' => $wantEnabled
                ? 'Platform BlockPayne fallback saved & enabled (' . strtoupper($rail) . ' rail, ' . strtoupper($displayMode) . ' checkout).'
                : 'Platform BlockPayne fallback settings saved (currently disabled).',
        ];
    }
}

if (!function_exists('bc_bp_save_config')) {
    function bc_bp_save_config(mysqli $db, $vendorId, array $input) {
        $vid = (int)$vendorId;
        if ($vid < 1) {
            return ['ok' => false, 'message' => 'Invalid vendor account.'];
        }

        $cur = null;
        $chk = $db->prepare("SELECT * FROM sas_payment_gateways WHERE vendor_id=? AND gateway_name='blockpayne' LIMIT 1");
        if ($chk) {
            $chk->bind_param('i', $vid);
            $chk->execute();
            $cur = $chk->get_result()->fetch_assoc();
            $chk->close();
        }

        $apiKeyIn = trim((string)($input['bp_api_key'] ?? ''));
        $whSecretIn = trim((string)($input['bp_webhook_secret'] ?? ''));
        $apiKey = $apiKeyIn !== '' ? $apiKeyIn : trim((string)($cur['secret_key'] ?? ''));
        $whSecret = $whSecretIn !== '' ? $whSecretIn : trim((string)($cur['webhook_secret'] ?? ''));

        $baseUrl = bc_bp_normalize_base_url((string)($input['bp_base_url'] ?? ($cur['public_key'] ?? BC_BP_DEFAULT_BASE_URL)));
        $rail = strtolower(trim((string)($input['bp_rail'] ?? ($cur['encrypt_key'] ?? 'direct'))));
        if (!in_array($rail, ['direct', 'nowpayments', 'auto'], true)) {
            $rail = 'direct';
        }
        $wantEnabled = !empty($input['bp_enabled']);
        if ($wantEnabled && $apiKey === '') {
            return ['ok' => false, 'message' => 'Enter your BlockPayne Merchant API Key (bp_live_...) before enabling BlockPayne.'];
        }
        $statusInt = $wantEnabled ? 1 : 2;
        $gwName = 'blockpayne';
        $pct = '0';

        if ($cur) {
            $upd = $db->prepare("UPDATE sas_payment_gateways SET public_key=?, secret_key=?, encrypt_key=?, webhook_secret=?, status=? WHERE vendor_id=? AND gateway_name='blockpayne'");
            if (!$upd) {
                return ['ok' => false, 'message' => 'Failed to prepare gateway update.'];
            }
            $upd->bind_param('ssssii', $baseUrl, $apiKey, $rail, $whSecret, $statusInt, $vid);
            $ok = $upd->execute();
            $upd->close();
        } else {
            $ins = $db->prepare('INSERT INTO sas_payment_gateways (vendor_id, gateway_name, public_key, secret_key, encrypt_key, webhook_secret, percentage, status) VALUES (?,?,?,?,?,?,?,?)');
            if (!$ins) {
                return ['ok' => false, 'message' => 'Failed to prepare gateway insert.'];
            }
            $ins->bind_param('issssssi', $vid, $gwName, $baseUrl, $apiKey, $rail, $whSecret, $pct, $statusInt);
            $ok = $ins->execute();
            $ins->close();
        }

        if (!$ok) {
            return ['ok' => false, 'message' => 'Database error while saving BlockPayne configuration.'];
        }

        $displayMode = strtolower(trim((string)($input['bp_display_mode'] ?? 'modal')));
        if (!in_array($displayMode, ['modal', 'inline'], true)) {
            $displayMode = 'modal';
        }
        $fiatCur = strtoupper(trim((string)($input['bp_fiat_currency'] ?? 'USD')));
        if (!in_array($fiatCur, ['USD', 'NGN'], true)) {
            $fiatCur = 'USD';
        }
        if ($rail === 'nowpayments') {
            $fiatCur = 'USD';
        }

        bc_bp_write_setting($vid, 'bp_display_mode', $displayMode);
        bc_bp_write_setting($vid, 'bp_fiat_currency', $fiatCur);
        bc_bp_write_setting($vid, 'bp_auto_credit_sell', !empty($input['bp_auto_credit_sell']) ? '1' : '0');

        return [
            'ok' => true,
            'message' => $wantEnabled
                ? 'BlockPayne gateway saved & enabled (' . strtoupper($rail) . ' rail, ' . strtoupper($displayMode) . ' checkout).'
                : 'BlockPayne settings saved (currently disabled).',
        ];
    }
}

if (!function_exists('bc_bp_http_request')) {
    function bc_bp_http_request(array $cfg, $method, $path, $payload = null, array $extraHeaders = []) {
        if (isset($GLOBALS['__bc_bp_mock_http']) && is_callable($GLOBALS['__bc_bp_mock_http'])) {
            return call_user_func($GLOBALS['__bc_bp_mock_http'], $cfg, $method, $path, $payload, $extraHeaders);
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'http_code' => 0, 'error' => 'cURL extension is not enabled on this server.'];
        }
        $apiKey = trim((string)($cfg['api_key'] ?? ''));
        $baseUrl = bc_bp_normalize_base_url((string)($cfg['base_url'] ?? BC_BP_DEFAULT_BASE_URL));
        $url = $baseUrl . '/' . ltrim((string)$path, '/');

        $headers = [
            'Accept: application/json',
            'User-Agent: DGV7-CryptoHub-BlockPayne/1.0',
        ];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
            $headers[] = 'X-API-Key: ' . $apiKey;
        }
        foreach ($extraHeaders as $h) {
            $headers[] = $h;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http_code' => 0, 'error' => 'Could not initialize HTTP client.'];
        }
        $upperMethod = strtoupper((string)$method);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $upperMethod,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 22,
        ];
        if ($payload !== null && $upperMethod !== 'GET') {
            $json = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = $json;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $raw === '') {
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'transport_error' => true,
                'error' => $curlErr !== '' ? ('Network error contacting BlockPayne: ' . $curlErr) : 'Empty response from BlockPayne.',
            ];
        }
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'error' => 'Unexpected non-JSON response from BlockPayne (HTTP ' . $httpCode . ').',
                'raw' => substr((string)$raw, 0, 300),
            ];
        }
        $decoded['http_code'] = $httpCode;
        return $decoded;
    }
}

if (!function_exists('bc_bp_fetch_rates')) {
    function bc_bp_fetch_rates($vendorId) {
        $cfg = is_array($vendorId) ? $vendorId : bc_bp_get_config($vendorId);
        if (empty($cfg['api_key']) && empty($GLOBALS['__bc_bp_mock_http'])) {
            return ['ok' => false, 'rates' => []];
        }
        $res = bc_bp_http_request($cfg, 'GET', '/api/v1/rates');
        if (empty($res['ok']) || !is_array($res['rates'] ?? null)) {
            return ['ok' => false, 'rates' => [], 'error' => (string)($res['error'] ?? 'Rates unavailable')];
        }
        $out = [];
        foreach ($res['rates'] as $coin => $usdVal) {
            $val = (float)$usdVal;
            if ($val <= 0) continue;
            $c = strtoupper(trim((string)$coin));
            if ($c === 'USDT-TRC20') $out['USDT_TRC20'] = $val;
            elseif ($c === 'USDT-ERC20') $out['USDT_ERC20'] = $val;
            else $out[$c] = $val;
        }
        return ['ok' => !empty($out), 'rates' => $out];
    }
}

if (!function_exists('bc_bp_fetch_provider_status')) {
    function bc_bp_fetch_provider_status(array $cfg) {
        return bc_bp_http_request($cfg, 'GET', '/api/v1/provider');
    }
}

if (!function_exists('bc_bp_activate_provider')) {
    function bc_bp_activate_provider(array $cfg) {
        return bc_bp_http_request($cfg, 'POST', '/api/v1/provider/activate', []);
    }
}

if (!function_exists('bc_bp_fetch_balance')) {
    function bc_bp_fetch_balance(array $cfg) {
        return bc_bp_http_request($cfg, 'GET', '/api/v1/balance');
    }
}

if (!function_exists('bc_bp_report_payout')) {
    function bc_bp_report_payout(array $cfg, array $params) {
        if (empty($cfg['enabled'])) {
            return ['ok' => false, 'skipped' => true];
        }
        $coin = bc_bp_to_coin((string)($params['asset'] ?? ''));
        $dest = trim((string)($params['destination_address'] ?? ''));
        if ($coin === '' || $dest === '' || strpos($dest, 'INTERNAL_WALLET') === 0) {
            return ['ok' => false, 'skipped' => true];
        }
        $body = [
            'amount'      => (float)($params['amount'] ?? 0),
            'currency'    => $coin,
            'address'     => $dest,
            'tx_hash'     => trim((string)($params['tx_hash'] ?? '')),
            'description' => substr(trim((string)($params['description'] ?? 'CryptoHub A2P Payout')), 0, 180),
        ];
        return bc_bp_http_request($cfg, 'POST', '/api/v1/payouts', $body);
    }
}

if (!function_exists('bc_bp_is_public_https_url')) {
    function bc_bp_is_public_https_url($url) {
        $u = trim((string)$url);
        if ($u === '' || stripos($u, 'https://') !== 0) return false;
        $host = strtolower((string)parse_url($u, PHP_URL_HOST));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) return false;
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        return true;
    }
}

if (!function_exists('bc_bp_create_invoice')) {
    function bc_bp_create_invoice(array $cfg, array $params) {
        if (empty($cfg['enabled'])) {
            return ['ok' => false, 'error' => 'BlockPayne gateway is not enabled.'];
        }
        $vtuAsset = strtoupper(trim((string)($params['asset'] ?? '')));
        $bpCoin = bc_bp_to_coin($vtuAsset);
        if ($bpCoin === '') {
            return ['ok' => false, 'error' => 'Selected cryptocurrency (' . $vtuAsset . ') is not supported by BlockPayne.'];
        }

        $configuredRail = strtolower(trim((string)($cfg['rail'] ?? 'direct')));
        $requestedRail = strtolower(trim((string)($params['checkout_mode'] ?? $configuredRail)));
        if (!in_array($requestedRail, ['direct', 'nowpayments', 'auto'], true)) {
            $requestedRail = 'direct';
        }

        $nowPaymentsEligibleCoin = in_array($bpCoin, ['BTC', 'USDT-TRC20'], true);
        $tryNowPaymentsFirst = ($requestedRail === 'nowpayments') || ($requestedRail === 'auto' && $nowPaymentsEligibleCoin);
        $allowDirectFallback = ($requestedRail === 'auto');

        if ($requestedRail === 'nowpayments' && !$nowPaymentsEligibleCoin) {
            return ['ok' => false, 'error' => 'Custodial rail (NOWPayments) supports BTC and USDT-TRC20 only. Switch to Direct rail or pick BTC / USDT (TRC-20).'];
        }

        $fiatAmount = round((float)($params['fiat_amount'] ?? 0), 2);
        $fiatCurrency = strtoupper(trim((string)($params['fiat_currency'] ?? 'USD')));
        $usdFallbackAmount = round((float)($params['usd_amount'] ?? $fiatAmount), 2);
        if ($fiatAmount <= 0) {
            return ['ok' => false, 'error' => 'Invalid invoice fiat amount.'];
        }

        $orderId = trim((string)($params['order_id'] ?? ''));
        $idempotencyKey = trim((string)($params['idempotency_key'] ?? $orderId));
        if ($idempotencyKey === '') {
            $idempotencyKey = 'bp_' . bin2hex(random_bytes(8));
        }

        $callbackUrl = trim((string)($params['callback_url'] ?? ''));
        $redirectUrl = trim((string)($params['redirect_url'] ?? ''));

        $buildPayload = function ($railMode) use ($params, $bpCoin, $fiatAmount, $fiatCurrency, $usdFallbackAmount, $orderId, $idempotencyKey, $callbackUrl, $redirectUrl) {
            $isCustodial = ($railMode === 'nowpayments');
            $useFiatCur = $isCustodial ? 'USD' : (in_array($fiatCurrency, ['USD', 'NGN'], true) ? $fiatCurrency : 'USD');
            $useFiatAmt = ($useFiatCur === 'USD' && $fiatCurrency !== 'USD' && $usdFallbackAmount > 0) ? $usdFallbackAmount : $fiatAmount;
            $body = [
                'checkout_mode'   => $railMode,
                'fiat_amount'     => $useFiatAmt,
                'fiat_currency'   => $useFiatCur,
                'currency'        => $bpCoin,
                'order_id'        => $orderId,
                'title'           => substr(trim((string)($params['title'] ?? 'CryptoHub Checkout')), 0, 120),
                'buyer_email'     => trim((string)($params['buyer_email'] ?? '')),
                'idempotency_key' => $idempotencyKey,
                'metadata'        => is_array($params['metadata'] ?? null) ? $params['metadata'] : [],
            ];
            if ($callbackUrl !== '' && bc_bp_is_public_https_url($callbackUrl)) {
                $body['callback_url'] = $callbackUrl;
            }
            if ($redirectUrl !== '' && preg_match('#^https?://#i', $redirectUrl)) {
                $body['redirect_url'] = $redirectUrl;
            }
            return $body;
        };

        $attemptRail = $tryNowPaymentsFirst ? 'nowpayments' : 'direct';
        $payload = $buildPayload($attemptRail);
        $res = bc_bp_http_request($cfg, 'POST', '/api/v1/invoices', $payload, ['Idempotency-Key: ' . $idempotencyKey]);

        if (empty($res['ok']) && $attemptRail === 'nowpayments' && $allowDirectFallback) {
            $errCode = (string)($res['code'] ?? '');
            $fallbackCodes = ['pilot_not_approved', 'provider_not_connected', 'provider_unavailable', 'asset_not_allowed', 'asset_not_supported'];
            if (in_array($errCode, $fallbackCodes, true)) {
                $attemptRail = 'direct';
                $payload = $buildPayload('direct');
                $res = bc_bp_http_request($cfg, 'POST', '/api/v1/invoices', $payload, ['Idempotency-Key: ' . $idempotencyKey]);
            }
        }

        if (empty($res['ok']) || empty($res['invoice_id'])) {
            return [
                'ok'    => false,
                'code'  => (string)($res['code'] ?? 'invoice_create_failed'),
                'error' => (string)($res['error'] ?? 'BlockPayne refused invoice creation.'),
            ];
        }

        $invObj = is_array($res['invoice'] ?? null) ? $res['invoice'] : [];
        $baseUrl = bc_bp_normalize_base_url((string)($cfg['base_url'] ?? BC_BP_DEFAULT_BASE_URL));
        $invoiceId = (string)$res['invoice_id'];

        return [
            'ok'                  => true,
            'invoice_id'          => $invoiceId,
            'rail'                => (string)($res['rail'] ?? $invObj['rail'] ?? $attemptRail),
            'checkout_url'        => (string)($res['checkout_url'] ?? $invObj['checkout_url'] ?? ($baseUrl . '/pay/' . rawurlencode($invoiceId))),
            'inline_checkout_url' => (string)($res['inline_checkout_url'] ?? ($baseUrl . '/pay/' . rawurlencode($invoiceId) . '?inline=1')),
            'inline_script_url'   => (string)($res['inline_script_url'] ?? ($baseUrl . '/inline.js')),
            'deposit_address'     => (string)($res['deposit_address'] ?? $invObj['deposit_address'] ?? ''),
            'crypto_amount'       => (string)($res['crypto_amount'] ?? $invObj['crypto_amount'] ?? ''),
            'fiat_amount'         => (string)($payload['fiat_amount']),
            'fiat_currency'       => (string)($payload['fiat_currency']),
            'currency'            => $bpCoin,
            'payment_uri'         => (string)($res['payment_uri'] ?? $invObj['payment_uri'] ?? ''),
            'expires_at'          => (string)($res['expires_at'] ?? $invObj['expires_at'] ?? ''),
            'payment_id'          => (string)($res['payment_id'] ?? ''),
            'network'             => (string)($res['network'] ?? $invObj['network'] ?? ''),
            'raw'                 => $res,
        ];
    }
}

if (!function_exists('bc_bp_get_invoice')) {
    function bc_bp_get_invoice(array $cfg, $invoiceId) {
        $id = trim((string)$invoiceId);
        if ($id === '' || empty($cfg['api_key'])) {
            return ['ok' => false, 'error' => 'Missing BlockPayne invoice ID or API key.'];
        }
        $res = bc_bp_http_request($cfg, 'GET', '/api/v1/invoices/' . rawurlencode($id));
        if (empty($res['ok']) || !is_array($res['invoice'] ?? null)) {
            return [
                'ok' => false,
                'transport_error' => !empty($res['transport_error']),
                'error' => (string)($res['error'] ?? 'Could not fetch invoice status from BlockPayne.'),
            ];
        }
        return ['ok' => true, 'invoice' => $res['invoice']];
    }
}

if (!function_exists('bc_bp_verify_webhook_signature')) {
    function bc_bp_verify_webhook_signature($rawBody, $sigHeader, $webhookSecret) {
        $secret = trim((string)$webhookSecret);
        $sig = strtolower(trim((string)$sigHeader));
        if (strpos($sig, 'sha256=') === 0) {
            $sig = substr($sig, 7);
        }
        if ($secret === '' || $sig === '' || !preg_match('/\A[a-f0-9]{64}\z/', $sig)) {
            return false;
        }
        $expected = hash_hmac('sha256', (string)$rawBody, $secret);
        return hash_equals($expected, $sig);
    }
}

if (!function_exists('bc_bp_start_sell_checkout')) {
    function bc_bp_start_sell_checkout(mysqli $db, $vendorId, array $user, array $input, $callbackUrl = '', $redirectUrl = '') {
        $vid = (int)$vendorId;
        $userId = (int)($user['id'] ?? 0);
        $username = (string)($user['username'] ?? '');
        $asset = strtoupper(trim((string)($input['asset'] ?? '')));
        $cryptoAmount = round((float)($input['amount'] ?? 0), 8);

        if ($vid < 1 || $userId < 1 || $username === '' || !is_finite($cryptoAmount) || $cryptoAmount <= 0) {
            return ['ok' => false, 'message' => 'Enter a valid positive crypto amount to sell.'];
        }
        $bpCfg = bc_bp_get_config($vid);
        if (!bc_bp_supports_asset($bpCfg, $asset)) {
            return ['ok' => false, 'message' => 'BlockPayne checkout is not enabled for ' . $asset . '.'];
        }

        $bundle = bc_crypto_a2p_all_quotes($vid);
        $a2pCfg = $bundle['config'];
        $rates = $bundle['rates'];
        $q = $bundle['quotes'][$asset] ?? null;
        if (!$q || !$q['sell_enabled']) {
            return ['ok' => false, 'message' => 'This cryptocurrency is currently unavailable for Sell orders.'];
        }

        $rateNgn = (float)$q['sell_rate_ngn'];
        $ngnPayout = round($cryptoAmount * $rateNgn, 2);
        if ($ngnPayout < (float)$a2pCfg['min_trade_ngn'] || $ngnPayout > (float)$a2pCfg['max_trade_ngn']) {
            return ['ok' => false, 'message' => 'Sell value must be between ₦' . number_format((float)$a2pCfg['min_trade_ngn'], 2) . ' and ₦' . number_format((float)$a2pCfg['max_trade_ngn'], 2) . '.'];
        }

        $usdPrice = (float)($q['usd_price'] ?? 0);
        $usdAmount = ($usdPrice > 0) ? round($cryptoAmount * $usdPrice, 2) : round($ngnPayout / max(1.0, (float)($rates['usd_ngn'] ?? 1600)), 2);
        if ($usdAmount < 0.50 && $bpCfg['fiat_currency'] === 'USD') {
            return ['ok' => false, 'message' => 'Minimum USD equivalent for automated BlockPayne checkout is $0.50.'];
        }

        $ref = 'P2ABP_' . date('ymdHis') . '_' . bin2hex(random_bytes(3));
        $inv = bc_bp_create_invoice($bpCfg, [
            'asset'           => $asset,
            'fiat_amount'     => ($bpCfg['fiat_currency'] === 'NGN') ? $ngnPayout : $usdAmount,
            'fiat_currency'   => $bpCfg['fiat_currency'],
            'usd_amount'      => $usdAmount,
            'order_id'        => $ref,
            'idempotency_key' => $ref,
            'title'           => 'Sell ' . rtrim(rtrim(sprintf('%.8f', $cryptoAmount), '0'), '.') . ' ' . $q['symbol'] . ' -> ₦' . number_format($ngnPayout, 2),
            'buyer_email'     => (string)($user['email'] ?? ''),
            'callback_url'    => $callbackUrl,
            'redirect_url'    => $redirectUrl !== '' ? $redirectUrl : '',
            'metadata'        => [
                'vtu_reference' => $ref,
                'vtu_vendor_id' => $vid,
                'vtu_username'  => $username,
                'vtu_type'      => 'p2a_sell',
                'vtu_asset'     => $asset,
                'ngn_payout'    => $ngnPayout,
            ],
        ]);

        if (empty($inv['ok'])) {
            return ['ok' => false, 'message' => (string)($inv['error'] ?? 'Could not create BlockPayne checkout invoice.')];
        }

        $bpInvoiceId = (string)$inv['invoice_id'];
        $checkoutUrl = (string)$inv['checkout_url'];
        $depAddr = (string)($inv['deposit_address'] ?? '');
        $senderNote = substr(trim(strip_tags((string)($input['sender_note'] ?? ''))), 0, 180);

        $meta = json_encode([
            'desk_model'       => 'P2A',
            'side'             => 'sell',
            'sell_source'      => 'blockpayne',
            'gateway'          => 'blockpayne',
            'bp_invoice_id'    => $bpInvoiceId,
            'bp_rail'          => (string)$inv['rail'],
            'bp_status'        => 'pending',
            'bp_checkout_url'  => $checkoutUrl,
            'bp_crypto_amount' => (string)$inv['crypto_amount'],
            'bp_fiat_amount'   => (string)$inv['fiat_amount'],
            'bp_fiat_currency' => (string)$inv['fiat_currency'],
            'bp_payment_id'    => (string)($inv['payment_id'] ?? ''),
            'bp_settled'       => false,
            'asset'            => $asset,
            'symbol'           => $q['symbol'],
            'network'          => $q['network_label'],
            'crypto_amount'    => $cryptoAmount,
            'usd_amount'       => $usdAmount,
            'ngn_amount'       => $ngnPayout,
            'base_ngn_rate'    => $q['base_ngn'],
            'applied_rate_ngn' => $rateNgn,
            'markdown_pct'     => $q['sell_markdown_pct'],
            'rate_source'      => $rates['source'],
            'deposit_address'  => $depAddr,
            'sender_note'      => $senderNote,
        ], JSON_UNESCAPED_SLASHES);

        $typeCrypto = 'p2a_sell';
        $emptyStr = '';
        $stStr = '2';
        $cIns = $db->prepare('INSERT INTO sas_crypto_transactions (vendor_id, username, reference, type, currency_code, amount, status, plisio_tx_id, blockchain_txid, invoice_url, address, view_key, metadata) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        if (!$cIns) {
            return ['ok' => false, 'message' => 'Database error recording BlockPayne checkout.'];
        }
        $cIns->bind_param('issssdsssssss', $vid, $username, $ref, $typeCrypto, $asset, $cryptoAmount, $stStr, $bpInvoiceId, $emptyStr, $checkoutUrl, $depAddr, $emptyStr, $meta);
        $ok = $cIns->execute();
        $cIns->close();
        if (!$ok) {
            return ['ok' => false, 'message' => 'Could not log BlockPayne checkout order.'];
        }

        return [
            'ok'                  => true,
            'reference'           => $ref,
            'invoice_id'          => $bpInvoiceId,
            'rail'                => (string)$inv['rail'],
            'display_mode'        => $bpCfg['display_mode'],
            'base_url'            => $bpCfg['base_url'],
            'inline_script_url'   => $bpCfg['inline_script_url'],
            'inline_checkout_url' => (string)$inv['inline_checkout_url'],
            'checkout_url'        => $checkoutUrl,
            'deposit_address'     => $depAddr,
            'crypto_amount'       => (string)$inv['crypto_amount'],
            'ordered_crypto_amount' => $cryptoAmount,
            'ngn_amount'          => $ngnPayout,
            'usd_amount'          => $usdAmount,
            'symbol'              => $q['symbol'],
            'network_label'       => $q['network_label'],
            'message'             => 'BlockPayne checkout created (' . $ref . '). Complete payment in the checkout window for automatic ₦' . number_format($ngnPayout, 2) . ' settlement.',
        ];
    }
}

if (!function_exists('bc_bp_start_deposit_checkout')) {
    function bc_bp_start_deposit_checkout(mysqli $db, $vendorId, array $user, array $input, $callbackUrl = '', $redirectUrl = '') {
        $vid = (int)$vendorId;
        $userId = (int)($user['id'] ?? 0);
        $username = (string)($user['username'] ?? '');
        $asset = strtoupper(trim((string)($input['asset'] ?? '')));
        $cryptoAmount = round((float)($input['amount'] ?? 0), 8);

        if ($vid < 1 || $userId < 1 || $username === '' || !is_finite($cryptoAmount) || $cryptoAmount <= 0) {
            return ['ok' => false, 'message' => 'Enter a valid positive crypto deposit amount.'];
        }
        $bpCfg = bc_bp_get_config($vid);
        if (!bc_bp_supports_asset($bpCfg, $asset)) {
            return ['ok' => false, 'message' => 'BlockPayne deposit checkout is not enabled for ' . $asset . '.'];
        }

        $bundle = bc_crypto_a2p_all_quotes($vid);
        $a2pCfg = $bundle['config'];
        $rates = $bundle['rates'];
        $q = $bundle['quotes'][$asset] ?? null;
        if (!$q || !$q['enabled']) {
            return ['ok' => false, 'message' => 'This cryptocurrency is currently unavailable.'];
        }

        $baseNgn = (float)$q['base_ngn'];
        $ngnEst = round($cryptoAmount * $baseNgn, 2);
        if ($ngnEst < (float)$a2pCfg['min_trade_ngn'] || $ngnEst > (float)$a2pCfg['max_trade_ngn']) {
            return ['ok' => false, 'message' => 'Deposit value must be between ₦' . number_format((float)$a2pCfg['min_trade_ngn'], 2) . ' and ₦' . number_format((float)$a2pCfg['max_trade_ngn'], 2) . '.'];
        }

        $usdPrice = (float)($q['usd_price'] ?? 0);
        $usdAmount = ($usdPrice > 0) ? round($cryptoAmount * $usdPrice, 2) : round($ngnEst / max(1.0, (float)($rates['usd_ngn'] ?? 1600)), 2);
        if ($usdAmount < 0.50 && $bpCfg['fiat_currency'] === 'USD') {
            return ['ok' => false, 'message' => 'Minimum USD equivalent for automated BlockPayne checkout is $0.50.'];
        }

        $ref = 'DEPBP_' . date('ymdHis') . '_' . bin2hex(random_bytes(3));
        $inv = bc_bp_create_invoice($bpCfg, [
            'asset'           => $asset,
            'fiat_amount'     => ($bpCfg['fiat_currency'] === 'NGN') ? $ngnEst : $usdAmount,
            'fiat_currency'   => $bpCfg['fiat_currency'],
            'usd_amount'      => $usdAmount,
            'order_id'        => $ref,
            'idempotency_key' => $ref,
            'title'           => 'Deposit ' . rtrim(rtrim(sprintf('%.8f', $cryptoAmount), '0'), '.') . ' ' . $q['symbol'] . ' to CryptoHub Wallet',
            'buyer_email'     => (string)($user['email'] ?? ''),
            'callback_url'    => $callbackUrl,
            'redirect_url'    => $redirectUrl !== '' ? $redirectUrl : '',
            'metadata'        => [
                'vtu_reference' => $ref,
                'vtu_vendor_id' => $vid,
                'vtu_username'  => $username,
                'vtu_type'      => 'deposit',
                'vtu_asset'     => $asset,
            ],
        ]);

        if (empty($inv['ok'])) {
            return ['ok' => false, 'message' => (string)($inv['error'] ?? 'Could not create BlockPayne deposit invoice.')];
        }

        $bpInvoiceId = (string)$inv['invoice_id'];
        $checkoutUrl = (string)$inv['checkout_url'];
        $depAddr = (string)($inv['deposit_address'] ?? '');

        $meta = json_encode([
            'desk_model'       => 'BP_DEPOSIT',
            'side'             => 'deposit',
            'deposit_target'   => 'crypto_wallet',
            'gateway'          => 'blockpayne',
            'bp_invoice_id'    => $bpInvoiceId,
            'bp_rail'          => (string)$inv['rail'],
            'bp_status'        => 'pending',
            'bp_checkout_url'  => $checkoutUrl,
            'bp_crypto_amount' => (string)$inv['crypto_amount'],
            'bp_fiat_amount'   => (string)$inv['fiat_amount'],
            'bp_fiat_currency' => (string)$inv['fiat_currency'],
            'bp_payment_id'    => (string)($inv['payment_id'] ?? ''),
            'bp_settled'       => false,
            'asset'            => $asset,
            'symbol'           => $q['symbol'],
            'network'          => $q['network_label'],
            'crypto_amount'    => $cryptoAmount,
            'usd_amount'       => $usdAmount,
            'ngn_amount'       => $ngnEst,
            'deposit_address'  => $depAddr,
        ], JSON_UNESCAPED_SLASHES);

        $typeCrypto = 'deposit';
        $emptyStr = '';
        $stStr = '2';
        $cIns = $db->prepare('INSERT INTO sas_crypto_transactions (vendor_id, username, reference, type, currency_code, amount, status, plisio_tx_id, blockchain_txid, invoice_url, address, view_key, metadata) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        if (!$cIns) {
            return ['ok' => false, 'message' => 'Database error recording BlockPayne deposit.'];
        }
        $cIns->bind_param('issssdsssssss', $vid, $username, $ref, $typeCrypto, $asset, $cryptoAmount, $stStr, $bpInvoiceId, $emptyStr, $checkoutUrl, $depAddr, $emptyStr, $meta);
        $ok = $cIns->execute();
        $cIns->close();
        if (!$ok) {
            return ['ok' => false, 'message' => 'Could not log BlockPayne deposit order.'];
        }

        return [
            'ok'                  => true,
            'reference'           => $ref,
            'invoice_id'          => $bpInvoiceId,
            'rail'                => (string)$inv['rail'],
            'display_mode'        => $bpCfg['display_mode'],
            'base_url'            => $bpCfg['base_url'],
            'inline_script_url'   => $bpCfg['inline_script_url'],
            'inline_checkout_url' => (string)$inv['inline_checkout_url'],
            'checkout_url'        => $checkoutUrl,
            'deposit_address'     => $depAddr,
            'crypto_amount'       => (string)$inv['crypto_amount'],
            'ordered_crypto_amount' => $cryptoAmount,
            'ngn_amount'          => $ngnEst,
            'usd_amount'          => $usdAmount,
            'symbol'              => $q['symbol'],
            'network_label'       => $q['network_label'],
            'message'             => 'BlockPayne deposit checkout created (' . $ref . '). Send crypto in the checkout window to credit your ' . $q['symbol'] . ' wallet.',
        ];
    }
}

if (!function_exists('bc_bp_sync_and_settle_transaction')) {
    /**
     * Reconcile a BlockPayne transaction server-to-server (`GET /api/v1/invoices/{id}`)
     * and atomically credit NGN (for `p2a_sell`) or CryptoHub wallet (for `deposit`) once confirmed.
     */
    function bc_bp_sync_and_settle_transaction(mysqli $db, $vendorId, $refOrInvoiceId, array $webhookContext = []) {
        $vid = (int)$vendorId;
        $key = trim((string)$refOrInvoiceId);
        if ($vid < 1 || $key === '') {
            return ['ok' => false, 'settled' => false, 'status' => '2', 'message' => 'Missing transaction reference.'];
        }

        $q = $db->prepare('SELECT * FROM sas_crypto_transactions WHERE vendor_id=? AND (reference=? OR plisio_tx_id=?) LIMIT 1');
        if (!$q) {
            return ['ok' => false, 'settled' => false, 'status' => '2', 'message' => 'Database error.'];
        }
        $q->bind_param('iss', $vid, $key, $key);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();
        if (!$row) {
            return ['ok' => false, 'settled' => false, 'status' => '3', 'message' => 'Transaction not found.'];
        }

        $meta = json_decode((string)($row['metadata'] ?? ''), true);
        if (!is_array($meta)) $meta = [];

        if ((string)$row['status'] === '1' || !empty($meta['bp_settled'])) {
            return [
                'ok'        => true,
                'settled'   => true,
                'already'   => true,
                'status'    => '1',
                'bp_status' => 'confirmed',
                'reference' => (string)$row['reference'],
                'message'   => 'Payment already confirmed and settled.',
            ];
        }

        if ((string)$row['status'] === '0') {
            return ['ok' => false, 'settled' => false, 'status' => '0', 'bp_status' => 'cancelled', 'message' => 'Order was cancelled.'];
        }

        $bpInvoiceId = trim((string)($meta['bp_invoice_id'] ?? $row['plisio_tx_id'] ?? ''));
        if ($bpInvoiceId === '') {
            return ['ok' => false, 'settled' => false, 'status' => (string)$row['status'], 'message' => 'Not a BlockPayne invoice.'];
        }

        $bpCfg = bc_bp_get_config($vid);
        $apiFetch = bc_bp_get_invoice($bpCfg, $bpInvoiceId);
        $bpInv = null;
        if (!empty($apiFetch['ok']) && is_array($apiFetch['invoice'] ?? null)) {
            $bpInv = $apiFetch['invoice'];
        } elseif (!empty($apiFetch['transport_error'])
            && !empty($webhookContext['sig_verified'])
            && ($webhookContext['event'] ?? '') === 'invoice.confirmed'
            && is_array($webhookContext['payload'] ?? null)) {
            $bpInv = $webhookContext['payload'];
        } else {
            return [
                'ok'        => false,
                'settled'   => false,
                'status'    => (string)$row['status'],
                'bp_status' => (string)($meta['bp_status'] ?? 'pending'),
                'message'   => (string)($apiFetch['error'] ?? 'Could not verify BlockPayne invoice status.'),
            ];
        }

        $bpStatus = strtolower(trim((string)($bpInv['status'] ?? 'pending')));
        $manualReview = !empty($bpInv['manual_review']);
        $txHash = trim((string)($bpInv['tx_hash'] ?? ''));
        $receivedCrypto = (float)($bpInv['received_amount'] ?? 0);
        $bpOrderId = trim((string)($bpInv['order_id'] ?? ''));
        if ($bpOrderId !== '' && $bpOrderId !== (string)$row['reference']) {
            return ['ok' => false, 'settled' => false, 'status' => (string)$row['status'], 'message' => 'Order reference mismatch.'];
        }

        if ($bpStatus === 'expired') {
            $meta['bp_status'] = 'expired';
            $metaJson = json_encode($meta, JSON_UNESCAPED_SLASHES);
            $upd = $db->prepare("UPDATE sas_crypto_transactions SET status='3', metadata=? WHERE id=? AND vendor_id=? AND status='2'");
            if ($upd) {
                $upd->bind_param('sii', $metaJson, $row['id'], $vid);
                $upd->execute();
                $upd->close();
            }
            return [
                'ok'        => true,
                'settled'   => false,
                'status'    => '3',
                'bp_status' => 'expired',
                'reference' => (string)$row['reference'],
                'message'   => 'BlockPayne invoice expired without payment.',
            ];
        }

        if ($bpStatus === 'detected' || ($bpStatus === 'confirmed' && $manualReview)) {
            $meta['bp_status'] = $manualReview && $bpStatus === 'confirmed' ? 'manual_review' : 'detected';
            if ($txHash !== '') $meta['bp_tx_hash'] = $txHash;
            $metaJson = json_encode($meta, JSON_UNESCAPED_SLASHES);
            $upd = $db->prepare("UPDATE sas_crypto_transactions SET blockchain_txid=COALESCE(NULLIF(?, ''), blockchain_txid), metadata=? WHERE id=? AND vendor_id=? AND status='2'");
            if ($upd) {
                $upd->bind_param('ssii', $txHash, $metaJson, $row['id'], $vid);
                $upd->execute();
                $upd->close();
            }
            return [
                'ok'        => true,
                'settled'   => false,
                'status'    => '2',
                'bp_status' => $meta['bp_status'],
                'tx_hash'   => $txHash,
                'reference' => (string)$row['reference'],
                'message'   => $manualReview
                    ? 'Payment received and flagged for BlockPayne review. Will settle once cleared.'
                    : 'Payment detected on blockchain! Waiting for confirmation...',
            ];
        }

        if ($bpStatus !== 'confirmed') {
            return [
                'ok'        => true,
                'settled'   => false,
                'status'    => (string)$row['status'],
                'bp_status' => $bpStatus,
                'reference' => (string)$row['reference'],
                'message'   => 'Awaiting cryptocurrency payment...',
            ];
        }

        // Confirmed & cleared — perform atomic idempotent settlement!
        $db->begin_transaction();
        try {
            $lock = $db->prepare('SELECT * FROM sas_crypto_transactions WHERE id=? AND vendor_id=? LIMIT 1 FOR UPDATE');
            $lock->bind_param('ii', $row['id'], $vid);
            $lock->execute();
            $locked = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$locked) {
                $db->rollback();
                return ['ok' => false, 'settled' => false, 'status' => '3', 'message' => 'Transaction missing.'];
            }

            $lMeta = json_decode((string)($locked['metadata'] ?? ''), true);
            if (!is_array($lMeta)) $lMeta = [];
            if ((string)$locked['status'] === '1' || !empty($lMeta['bp_settled'])) {
                $db->commit();
                return [
                    'ok'        => true,
                    'settled'   => true,
                    'already'   => true,
                    'status'    => '1',
                    'bp_status' => 'confirmed',
                    'reference' => (string)$locked['reference'],
                    'message'   => 'Payment already confirmed and settled.',
                ];
            }
            if ((string)$locked['status'] === '0') {
                $db->rollback();
                return ['ok' => false, 'settled' => false, 'status' => '0', 'message' => 'Order was cancelled.'];
            }

            $username = (string)$locked['username'];
            $asset = (string)$locked['currency_code'];
            $ref = (string)$locked['reference'];
            $txType = (string)$locked['type'];
            $orderedCrypto = (float)$locked['amount'];

            $lMeta['bp_status'] = 'confirmed';
            $lMeta['bp_settled'] = true;
            $lMeta['bp_confirmed_at'] = (string)($bpInv['confirmed_at'] ?? gmdate('Y-m-d H:i:s') . ' UTC');
            $lMeta['bp_received_amount'] = $receivedCrypto > 0 ? $receivedCrypto : (float)($bpInv['crypto_amount'] ?? $orderedCrypto);
            $lMeta['bp_rail'] = (string)($bpInv['rail'] ?? $lMeta['bp_rail'] ?? 'direct');
            if ($txHash !== '') {
                $lMeta['bp_tx_hash'] = $txHash;
            }

            $creditNgn = 0.0;
            $creditCrypto = 0.0;

            if ($txType === 'p2a_sell') {
                $creditNgn = round((float)($lMeta['ngn_amount'] ?? 0), 2);
                if ($creditNgn > 0) {
                    $uq = $db->prepare('SELECT id, balance FROM sas_users WHERE vendor_id=? AND username=? LIMIT 1 FOR UPDATE');
                    $uq->bind_param('is', $vid, $username);
                    $uq->execute();
                    $uRow = $uq->get_result()->fetch_assoc();
                    $uq->close();
                    if (!$uRow) {
                        $db->rollback();
                        return ['ok' => false, 'settled' => false, 'status' => '2', 'message' => 'User account not found for settlement.'];
                    }
                    $balBefore = (float)$uRow['balance'];
                    $balAfter = round($balBefore + $creditNgn, 2);
                    $cr = $db->prepare('UPDATE sas_users SET balance = balance + ? WHERE id=? AND vendor_id=?');
                    $cr->bind_param('dii', $creditNgn, $uRow['id'], $vid);
                    $cr->execute();
                    $cr->close();

                    $prod = $asset;
                    $altType = 'Crypto Sell (P2A - BlockPayne)';
                    $desc = "BlockPayne P2A Sell settlement: " . rtrim(rtrim(sprintf('%.8f', $orderedCrypto), '0'), '.') . " $asset -> ₦" . number_format($creditNgn, 2);
                    $mode = 'web';
                    $stOk = 1;
                    $host = function_exists('bc_safe_host_sql') ? bc_safe_host_sql($db) : '';
                    $txIns = $db->prepare('INSERT INTO sas_transactions (vendor_id, product_unique_id, type_alternative, reference, username, amount, discounted_amount, balance_before, balance_after, description, mode, api_website, status, date) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())');
                    $txIns->bind_param('issssddddsssi', $vid, $prod, $altType, $ref, $username, $creditNgn, $creditNgn, $balBefore, $balAfter, $desc, $mode, $host, $stOk);
                    $txIns->execute();
                    $txIns->close();
                }
            } elseif ($txType === 'deposit') {
                $creditCrypto = $receivedCrypto > 0 ? round($receivedCrypto, 8) : round($orderedCrypto, 8);
                if ($creditCrypto > 0) {
                    $insW = $db->prepare('INSERT IGNORE INTO sas_user_crypto_wallets (vendor_id, username, currency_code) VALUES (?,?,?)');
                    $insW->bind_param('iss', $vid, $username, $asset);
                    $insW->execute();
                    $insW->close();

                    $sqlAmt = sprintf('%.18F', $creditCrypto);
                    $cw = $db->prepare("UPDATE sas_user_crypto_wallets SET balance = balance + $sqlAmt, ledger_balance = ledger_balance + $sqlAmt WHERE vendor_id=? AND username=? AND currency_code=?");
                    $cw->bind_param('iss', $vid, $username, $asset);
                    $cw->execute();
                    $cw->close();
                }
            } else {
                $db->rollback();
                return ['ok' => false, 'settled' => false, 'status' => (string)$locked['status'], 'message' => 'Unsupported transaction type for BlockPayne settlement.'];
            }

            $metaJson = json_encode($lMeta, JSON_UNESCAPED_SLASHES);
            $upd = $db->prepare("UPDATE sas_crypto_transactions SET status='1', blockchain_txid=COALESCE(NULLIF(?, ''), blockchain_txid), metadata=? WHERE id=? AND vendor_id=?");
            $upd->bind_param('ssii', $txHash, $metaJson, $locked['id'], $vid);
            $upd->execute();
            $upd->close();

            $db->commit();

            $msg = ($txType === 'p2a_sell')
                ? ('Payment confirmed! ₦' . number_format($creditNgn, 2) . ' has been credited to your Naira wallet.')
                : ('Deposit confirmed! ' . rtrim(rtrim(sprintf('%.8f', $creditCrypto), '0'), '.') . ' ' . ($lMeta['symbol'] ?? $asset) . ' credited to your CryptoHub wallet.');

            return [
                'ok'            => true,
                'settled'       => true,
                'already'       => false,
                'status'        => '1',
                'bp_status'     => 'confirmed',
                'tx_type'       => $txType,
                'reference'     => $ref,
                'tx_hash'       => $txHash,
                'ngn_credited'  => $creditNgn,
                'crypto_credited' => $creditCrypto,
                'message'       => $msg,
            ];
        } catch (Throwable $e) {
            $db->rollback();
            return ['ok' => false, 'settled' => false, 'status' => '2', 'message' => 'Settlement error; balances unchanged.'];
        }
    }
}

if (!function_exists('bc_bp_log_webhook')) {
    function bc_bp_log_webhook($message) {
        $dir = __DIR__ . '/../logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($dir . '/blockpayne_webhook.log', '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $message . "\n", FILE_APPEND);
    }
}

if (!function_exists('bc_bp_handle_webhook')) {
    function bc_bp_handle_webhook(mysqli $db, $rawBody, array $headers = []) {
        $normHeaders = [];
        foreach ($headers as $k => $v) {
            $normHeaders[strtolower((string)$k)] = is_array($v) ? (string)reset($v) : (string)$v;
        }
        $sigHeader = trim((string)($normHeaders['x-blockpayne-signature'] ?? ($normHeaders['http_x_blockpayne_signature'] ?? '')));
        $eventHeader = trim((string)($normHeaders['x-blockpayne-event'] ?? ($normHeaders['http_x_blockpayne_event'] ?? '')));

        $decoded = json_decode((string)$rawBody, true);
        if (!is_array($decoded)) {
            bc_bp_log_webhook('Rejected malformed JSON payload');
            return ['http_code' => 400, 'ok' => false, 'reason' => 'invalid_json', 'message' => 'Invalid JSON payload.'];
        }

        $event = $eventHeader !== '' ? $eventHeader : trim((string)($decoded['event'] ?? ''));
        $invoiceId = trim((string)($decoded['invoice_id'] ?? ''));
        $orderId = trim((string)($decoded['order_id'] ?? ''));

        if ($invoiceId === '' && $orderId === '') {
            bc_bp_log_webhook('Ignored payload missing invoice_id and order_id');
            return ['http_code' => 400, 'ok' => false, 'reason' => 'missing_identifiers', 'message' => 'Missing invoice_id/order_id.'];
        }

        $row = null;
        if ($orderId !== '' && $invoiceId !== '') {
            $st = $db->prepare('SELECT * FROM sas_crypto_transactions WHERE reference=? OR plisio_tx_id=? ORDER BY id DESC LIMIT 1');
            if ($st) {
                $st->bind_param('ss', $orderId, $invoiceId);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
            }
        } elseif ($orderId !== '') {
            $st = $db->prepare('SELECT * FROM sas_crypto_transactions WHERE reference=? ORDER BY id DESC LIMIT 1');
            if ($st) {
                $st->bind_param('s', $orderId);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
            }
        } else {
            $st = $db->prepare('SELECT * FROM sas_crypto_transactions WHERE plisio_tx_id=? ORDER BY id DESC LIMIT 1');
            if ($st) {
                $st->bind_param('s', $invoiceId);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
            }
        }

        if (!$row) {
            bc_bp_log_webhook("Unknown transaction order_id=$orderId invoice_id=$invoiceId");
            return ['http_code' => 200, 'ok' => false, 'reason' => 'transaction_not_found', 'message' => 'Transaction not found.'];
        }

        $vid = (int)$row['vendor_id'];
        $bpCfg = bc_bp_get_config($vid);
        $webhookSecret = trim((string)($bpCfg['webhook_secret'] ?? ''));
        $sigVerified = false;

        if ($webhookSecret !== '') {
            if (!bc_bp_verify_webhook_signature($rawBody, $sigHeader, $webhookSecret)) {
                bc_bp_log_webhook("Signature verification failed for ref={$row['reference']} vid=$vid");
                return ['http_code' => 401, 'ok' => false, 'reason' => 'invalid_signature', 'message' => 'Invalid BlockPayne webhook signature.'];
            }
            $sigVerified = true;
        }

        $sync = bc_bp_sync_and_settle_transaction($db, $vid, (string)$row['reference'], [
            'sig_verified' => $sigVerified,
            'event'        => $event,
            'payload'      => $decoded,
        ]);

        bc_bp_log_webhook("Processed event=$event ref={$row['reference']} invoice=$invoiceId settled=" . (!empty($sync['settled']) ? '1' : '0') . " status=" . ($sync['bp_status'] ?? 'unknown'));
        return [
            'http_code' => 200,
            'ok'        => !empty($sync['ok']),
            'settled'   => !empty($sync['settled']),
            'reason'    => (string)($sync['bp_status'] ?? 'processed'),
            'message'   => (string)($sync['message'] ?? 'Processed.'),
        ];
    }
}

