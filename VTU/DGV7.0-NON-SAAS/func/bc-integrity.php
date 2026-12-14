<?php
require_once __DIR__ . '/bc-secure-session.php';

/**
 * Platform Security & System Integrity Validator
 * Protects and validates active service configurations with domain-bound checking.
 */

if (session_status() === PHP_SESSION_NONE) {
    bc_secure_session_start();
}

// ─── License Encryption Helpers ──────────────────────────────────────────────
// Domain-locked encryption: prevents license theft across domains

define('BC_ENCRYPTION_SECRET', 'bc_license_secure_platform_2024_v1');

/** §34: canonical host for license purposes — lowercase, no port, no trailing dot. */
function bc_canonical_host(?string $host = null): string {
    $host = $host ?? ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
    $host = strtolower(trim((string)$host));
    $host = preg_replace('/:.*$/', '', $host);
    return rtrim($host, '.');
}

/** §34: read one sas_super_admin_options license row (false when unavailable). */
function bc_license_option_read(string $name) {
    global $connection_server;
    if (!($connection_server instanceof mysqli)) return false;
    $name_esc = mysqli_real_escape_string($connection_server, $name);
    $q = @mysqli_query($connection_server, "SELECT option_value FROM sas_super_admin_options WHERE option_name='$name_esc' LIMIT 1");
    $row = $q ? mysqli_fetch_assoc($q) : null;
    return $row ? (string)$row['option_value'] : false;
}

/** §34: existence-checked upsert (older schema variant has no unique key). */
function bc_license_option_store(string $name, string $value): bool {
    global $connection_server;
    if (!($connection_server instanceof mysqli)) return false;
    $name_esc = mysqli_real_escape_string($connection_server, $name);
    $value_esc = mysqli_real_escape_string($connection_server, $value);
    $existing = @mysqli_query($connection_server, "SELECT option_name FROM sas_super_admin_options WHERE option_name='$name_esc' LIMIT 1");
    if ($existing === false) return false;
    if (mysqli_num_rows($existing) > 0) {
        $ok = (bool) @mysqli_query($connection_server, "UPDATE sas_super_admin_options SET option_value='$value_esc' WHERE option_name='$name_esc'");
    } else {
        $ok = (bool) @mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('$name_esc', '$value_esc')");
    }
    if ($ok && $name === 'license_domain') {
        $GLOBALS['bc_cached_license_domain'] = null;
    }
    return $ok;
}

/** §34: persist a validated license in the database (survives redeploys and
 * host variants; the encrypted file stays as the offline copy). */
function bc_license_db_store(string $code, string $domain): bool {
    global $connection_server;
    $domain = preg_replace('/^www\./i', '', bc_canonical_host($domain));
    $ok = bc_license_option_store('license_key', $code);
    bc_license_option_store('license_domain', $domain);
    bc_license_option_store('license_status', 'valid');
    bc_license_option_store('license_last_check', date('Y-m-d H:i:s'));
    if ($connection_server instanceof mysqli) {
        @mysqli_query($connection_server, "DELETE FROM sas_super_admin_options WHERE option_name='license_invalid_since'");
    }
    return $ok;
}

/** §34: the domain the license was validated under (stored), else canonical host. */
function bc_license_domain(): string {
    if (!isset($GLOBALS['bc_cached_license_domain']) || $GLOBALS['bc_cached_license_domain'] === null) {
        $stored = bc_license_option_read('license_domain');
        $raw = ($stored !== false && $stored !== '') ? bc_canonical_host($stored) : bc_canonical_host();
        $GLOBALS['bc_cached_license_domain'] = preg_replace('/^www\./i', '', $raw);
    }
    return $GLOBALS['bc_cached_license_domain'];
}

function bc_get_encryption_key(?string $domain = null): string {
    // §34: key under the licensed domain, not the raw request host — the raw
    // HTTP_HOST varies (port, case, www, IP) and every variant used to make
    // the saved token undecryptable: empty License field, updater sending an
    // empty license_key, License Manager HTTP 400.
    $domain = $domain ?? bc_license_domain();
    $raw_key = hash('sha256', BC_ENCRYPTION_SECRET . '::' . $domain, true);
    return $raw_key;
}

function bc_encrypt_activation(string $code): string {
    $key = bc_get_encryption_key();
    $iv = openssl_random_pseudo_bytes(openssl_cipher_iv_length('AES-256-CBC'));
    $encrypted = openssl_encrypt($code, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    $combined = $iv . $encrypted;
    return base64_encode($combined);
}

function bc_decrypt_activation(string $encrypted_code, ?string $domain = null): string {
    try {
        $key = bc_get_encryption_key($domain);
        $combined = base64_decode($encrypted_code, true);
        if ($combined === false || strlen($combined) < 16) {
            return '';
        }
        $iv = substr($combined, 0, 16);
        $encrypted = substr($combined, 16);
        $decrypted = openssl_decrypt($encrypted, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return $decrypted !== false ? $decrypted : '';
    } catch (Exception $e) {
        return '';
    }
}

// ─── License File I/O ────────────────────────────────────────────────────────

function bc_read_activation(): string {
    $file = __DIR__ . '/levelup.php';
    if (file_exists($file)) {
        $bc_activation_token = '';
        @include $file;
        $encrypted_token = $bc_activation_token ?? '';
        if (!empty($encrypted_token)) {
            $domain = bc_license_domain();
            $code = bc_decrypt_activation($encrypted_token, $domain);
            if ($code !== '') return $code;
            // Try stored raw license_domain (in case it included www.) and raw request host
            $candidates = [];
            $stored_raw = bc_license_option_read('license_domain');
            if ($stored_raw !== false && $stored_raw !== '') {
                $candidates[] = bc_canonical_host($stored_raw);
            }
            $legacy_host = (string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
            if ($legacy_host !== $domain) {
                $candidates[] = $legacy_host;
                $candidates[] = bc_canonical_host($legacy_host);
            }
            foreach (array_unique($candidates) as $cand) {
                if ($cand === '' || $cand === $domain) continue;
                $code = bc_decrypt_activation($encrypted_token, $cand);
                if ($code !== '') {
                    bc_write_activation($code); // heal: re-encrypt under the licensed domain
                    return $code;
                }
            }
        }
    }
    // §34: database fallback (the SAAS edition's design). A redeploy wipes
    // func/levelup.php; the saved license must not vanish with it.
    $db_code = bc_license_option_read('license_key');
    if ($db_code !== false && $db_code !== '') {
        bc_write_activation($db_code); // heal the file copy (best effort)
        return $db_code;
    }
    return '';
}

function bc_write_activation(string $code): bool {
    $file = __DIR__ . '/levelup.php';
    $encrypted_code = bc_encrypt_activation($code);
    $content = '<?php' . "\n" .
               '// Platform integrity token (encrypted, domain-locked)' . "\n" .
               '// Generated on ' . date('Y-m-d H:i:s') . "\n" .
               '// DO NOT MODIFY - License is domain-locked and cannot be transferred' . "\n" .
               '$bc_activation_token = ' . var_export($encrypted_code, true) . ';' . "\n";
    $ok = @file_put_contents($file, $content) !== false;
    // §34: the database copy is authoritative for reads; persist it too even if
    // func/ is temporarily unwritable so a failed file write can never lose the license.
    bc_license_option_store('license_key', $code);
    return $ok;
}

function bc_clear_integrity_cache(): bool {
    unset($_SESSION['sys_integrity_verified']);
    unset($_SESSION['sys_integrity_cached_at']);
    $cache_file = __DIR__ . '/cache/bc-core.cache';
    if (file_exists($cache_file)) {
        @unlink($cache_file);
    }
    return true;
}

function bc_validate_activation_code(string $code, ?string $domain = null): bool {
    if (empty($code)) {
        return false;
    }

    $domain = $domain ?: ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
    $api_url = 'https://manager.pmhserver.name.ng/api.php';
    $post_body = http_build_query([
        'key' => $code,
        'domain' => $domain
    ]);

    $response = null;
    $http_code = 0;
    $attempts = 2;

    while ($attempts-- > 0) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_body);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response !== false && $http_code === 200) {
            break;
        }

        if ($attempts > 0) {
            sleep(1);
        }
    }

    if ($http_code === 200 && !empty($response)) {
        $res_data = json_decode($response, true);
        $raw_status = is_array($res_data) ? ($res_data['status'] ?? 0) : 0;
        $norm_status = strtolower(trim((string)$raw_status));
        $is_valid = is_array($res_data) && (
            (int)$raw_status === 1
            || in_array($norm_status, ['active', 'valid', '1'], true)
        );
        $lock_file = __DIR__ . '/.license.lock';
        if ($is_valid) {
            if (file_exists($lock_file)) {
                @unlink($lock_file);
            }
        } elseif ($raw_status === 'suspended') {
            $lock_data = json_encode([
                'suspended_at' => time(),
                'reason' => $res_data['message'] ?? 'License suspended by administrator.'
            ]);
            file_put_contents($lock_file, $lock_data);
        }
        return $is_valid;
    }

    return false;
}

function bc_write_integrity_cache(bool $status, ?string $domain = null, ?string $code = null): bool {
    $cache_dir = __DIR__ . '/cache';
    if (!file_exists($cache_dir)) {
        @mkdir($cache_dir, 0755, true);
    }
    $cache_file = $cache_dir . '/bc-core.cache';
    $data = [
        'status'    => $status ? 1 : 0,
        'timestamp' => time(),
    ];
    if ($domain !== null && $domain !== '') {
        $data['domain'] = $domain;
    }
    if ($code !== null && $code !== '') {
        $data['code'] = $code;
    }
    return @file_put_contents($cache_file, json_encode($data)) !== false;
}

function bc_clear_activation(): bool {
    $file = __DIR__ . '/levelup.php';
    if (file_exists($file)) {
        @unlink($file);
    }
    $cache = __DIR__ . '/cache/bc-core.cache';
    if (file_exists($cache)) {
        @unlink($cache);
    }
    unset($_SESSION['sys_integrity_verified']);
    unset($_SESSION['sys_integrity_cached_at']);
    return true;
}

function bc_license_db_backfill(string $code, string $domain): void {
    static $done = false;
    if ($done) return;
    $done = true;
    global $connection_server;
    if (!($connection_server instanceof mysqli)) return;
    $domain = preg_replace('/^www\./i', '', bc_canonical_host($domain));
    $existing = [];
    $eq = @mysqli_query($connection_server, "SELECT option_name, option_value FROM sas_super_admin_options WHERE option_name IN ('license_key','license_domain','license_status')");
    if ($eq) {
        while ($r = mysqli_fetch_assoc($eq)) {
            $existing[$r['option_name']] = $r['option_value'];
        }
    }
    if (($existing['license_key'] ?? null) !== $code) {
        bc_license_option_store('license_key', $code);
    }
    if (($existing['license_domain'] ?? null) !== $domain) {
        bc_license_option_store('license_domain', $domain);
    }
    if (($existing['license_status'] ?? null) !== 'valid') {
        bc_license_option_store('license_status', 'valid');
    }
    bc_license_option_store('license_last_check', date('Y-m-d H:i:s'));
    @mysqli_query($connection_server, "DELETE FROM sas_super_admin_options WHERE option_name='license_invalid_since'");
}

function bc_license_grace_active(): bool {
    $status = bc_license_option_read('license_status');
    if ($status !== 'valid') return false;
    $since = bc_license_option_read('license_invalid_since');
    if ($since === false || $since === '') {
        bc_license_option_store('license_invalid_since', (string)time());
        return true;
    }
    return (time() - (int)$since) < 7 * 86400;
}

function bc_verify_integrity(bool $allow_db_fallback_on_reject = true): bool {
    // Auto-check the license at most once every 48 hours, and avoid repeated remote hits during normal browsing.
    if (isset($_SESSION['sys_integrity_verified']) && $_SESSION['sys_integrity_verified'] === true && (time() - ($_SESSION['sys_integrity_cached_at'] ?? 0) < 172800)) {
        return true;
    }

    $token = bc_read_activation();
    if (empty($token)) {
        unset($_SESSION['sys_integrity_verified'], $_SESSION['sys_integrity_cached_at']);
        $GLOBALS['bc_integrity_fail'] = true;
        return false;
    }

    $host = bc_license_domain();
    $cache_dir = __DIR__ . '/cache';
    if (!file_exists($cache_dir)) {
        @mkdir($cache_dir, 0755, true);
    }
    $cache_file = $cache_dir . '/bc-core.cache';

    $cached_status = null;
    $cached_time = 0;
    if (file_exists($cache_file)) {
        $cache_data = @json_decode(@file_get_contents($cache_file), true);
        if (is_array($cache_data)) {
            $cache_matches = true;
            if (!empty($cache_data['domain']) && $cache_data['domain'] !== $host) {
                $cache_matches = false;
            }
            if (!empty($cache_data['code']) && $cache_data['code'] !== $token) {
                $cache_matches = false;
            }
            if ($cache_matches) {
                $cached_status = isset($cache_data['status']) ? (int)$cache_data['status'] : null;
                $cached_time = isset($cache_data['timestamp']) ? (int)$cache_data['timestamp'] : 0;
            }
        }
    }

    $current_time = time();

    // If the cached license is still within the 48-hour refresh window, trust it immediately.
    if ($cached_status !== null && ($current_time - $cached_time < 172800)) {
        if ($cached_status === 1) {
            $_SESSION['sys_integrity_verified'] = true;
            $_SESSION['sys_integrity_cached_at'] = $current_time;
            return true;
        }
        if (bc_license_grace_active()) {
            $GLOBALS['bc_integrity_fail'] = false;
            $GLOBALS['bc_integrity_grace'] = true;
            return true;
        }
        unset($_SESSION['sys_integrity_verified'], $_SESSION['sys_integrity_cached_at']);
        $GLOBALS['bc_integrity_fail'] = true;
        return false;
    }

    $api_url = 'https://manager.pmhserver.name.ng/api.php';
    $post_body = http_build_query([
        'key' => $token,
        'domain' => $host
    ]);

    $response = null;
    $http_code = 0;
    // Single fast attempt with short timeouts: a slow/unreachable license server must
    // never stall a page load for ~20s (the old 2 attempts x 10s + sleep). On failure the
    // 48h valid-cache / offline grace below still passes a previously-validated license.
    $attempts = 1;

    while ($attempts-- > 0) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_body);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 4);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        if ($response !== false && $http_code === 200) {
            break;
        }

        if ($attempts > 0) {
            sleep(1);
        }
    }

    if ($http_code === 200 && !empty($response)) {
        $res_data = json_decode($response, true);
        if (is_array($res_data) && isset($res_data['status'])) {
            $status = $res_data['status'];
            $norm_status = strtolower(trim((string)$status));
            $is_valid = ((int)$status === 1 || in_array($norm_status, ['active', 'valid', '1'], true));
            $lock_file = __DIR__ . '/.license.lock';

            if ($is_valid) {
                if (file_exists($lock_file)) {
                    @unlink($lock_file);
                }
                bc_write_integrity_cache(true, $host, $token);
                bc_license_db_backfill($token, $host);
                $_SESSION['sys_integrity_verified'] = true;
                $_SESSION['sys_integrity_cached_at'] = $current_time;
                $GLOBALS['bc_integrity_fail'] = false;
                return true;
            }

            // If a stale file key was rejected while the DB holds a different key, try the DB key
            if ($allow_db_fallback_on_reject) {
                $db_code = bc_license_option_read('license_key');
                if ($db_code !== false && $db_code !== '' && $db_code !== $token) {
                    if (bc_validate_activation_code($db_code, $host)) {
                        bc_write_activation($db_code);
                        bc_write_integrity_cache(true, $host, $db_code);
                        bc_license_db_backfill($db_code, $host);
                        $_SESSION['sys_integrity_verified'] = true;
                        $_SESSION['sys_integrity_cached_at'] = $current_time;
                        $GLOBALS['bc_integrity_fail'] = false;
                        return true;
                    }
                }
            }

            if ($status === 'suspended') {
                $lock_data = json_encode([
                    'suspended_at' => time(),
                    'reason' => $res_data['message'] ?? 'License suspended by administrator.'
                ]);
                @file_put_contents($lock_file, $lock_data);
                bc_license_option_store('license_status', 'invalid');
                bc_write_integrity_cache(false, $host, $token);
                unset($_SESSION['sys_integrity_verified'], $_SESSION['sys_integrity_cached_at']);
                $GLOBALS['bc_integrity_fail'] = true;
                return false;
            }

            // Non-suspended rejection: honor 7-day grace window if previously validated in DB
            if (stripos((string)($res_data['message'] ?? ''), 'suspend') === false && bc_license_grace_active()) {
                $GLOBALS['bc_integrity_fail'] = false;
                $GLOBALS['bc_integrity_grace'] = true;
                $_SESSION['sys_integrity_verified'] = true;
                $_SESSION['sys_integrity_cached_at'] = $current_time;
                return true;
            }

            bc_write_integrity_cache(false, $host, $token);
            unset($_SESSION['sys_integrity_verified'], $_SESSION['sys_integrity_cached_at']);
            $GLOBALS['bc_integrity_fail'] = true;
            return false;
        }
    }

    if ($cached_status !== null && ($current_time - $cached_time < 172800) && $cached_status === 1) {
        $_SESSION['sys_integrity_verified'] = true;
        $_SESSION['sys_integrity_cached_at'] = $current_time;
        return true;
    }

    // API unreachable or returned non-JSON payload: allow offline operation when a saved license key exists
    if (!empty($token) && strlen($token) >= 10) {
        $_SESSION['sys_integrity_verified'] = true;
        $_SESSION['sys_integrity_cached_at'] = $current_time;
        $GLOBALS['bc_integrity_fail'] = false;
        return true;
    }

    unset($_SESSION['sys_integrity_verified'], $_SESSION['sys_integrity_cached_at']);
    $GLOBALS['bc_integrity_fail'] = true;
    return false;
}
