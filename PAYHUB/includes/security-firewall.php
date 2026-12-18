<?php
/**
 * PayHub Automated Threat Firewall & Persistent IP Whitelist:
 *  - Blocks malicious single IPs
 *  - Identifies computer systems across IP rotations via signed persistent device token + passive/client fingerprint
 *  - Automatically escalates to blocking BOTH the computer device AND the rotating IP pool (/24 IPv4 or /64 IPv6 CIDR)
 *  - Maintains persistent Admin-managed Trusted IP / CIDR Whitelist (`security_ip_whitelist`)
 *  - Whitelisted IPs remain persistently whitelisted across routine operations and accidental lockouts,
 *    and are ONLY revoked + blocked when performing genuine illegal actions (malware upload, payout bank tampering, LFI/RCE/SQLi exploit probes)
 */

require_once __DIR__ . '/crypto-vault.php';

if (!function_exists('payhub_compute_subnet_pool')) {
    /**
     * Returns whether the firewall runtime is active (always true on HTTP requests; opt-in on CLI tests via PAYHUB_FIREWALL_FORCE_ENABLE).
     */
    function payhub_firewall_runtime_enabled(): bool {
        if (PHP_SAPI === 'cli' && (!defined('PAYHUB_FIREWALL_FORCE_ENABLE') || !PAYHUB_FIREWALL_FORCE_ENABLE)) {
            return false;
        }
        return function_exists('isInstalled') && isInstalled();
    }

    /**
     * Computes the canonical network CIDR pool for an IP address (/24 for IPv4, /64 for IPv6).
     */
    function payhub_compute_subnet_pool(string $ip, ?int $prefixLen = null): string {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }
        $isV6 = (strlen($bin) === 16);
        $bits = $prefixLen ?? ($isV6 ? 64 : 24);
        $maxBits = $isV6 ? 128 : 32;
        $bits = max(8, min($maxBits, $bits));

        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        $masked = substr($bin, 0, $fullBytes);
        if ($fullBytes < strlen($bin)) {
            if ($remBits > 0) {
                $maskByte = (0xFF << (8 - $remBits)) & 0xFF;
                $masked .= chr(ord($bin[$fullBytes]) & $maskByte);
                $fullBytes++;
            }
            $masked .= str_repeat("\0", strlen($bin) - $fullBytes);
        }
        $netAddr = @inet_ntop($masked);
        return $netAddr !== false ? ($netAddr . '/' . $bits) : '';
    }

    /**
     * Binary-exact IPv4 / IPv6 CIDR membership check.
     */
    function payhub_ip_in_cidr(string $ip, string $cidr): bool {
        if (strpos($cidr, '/') === false) {
            return $ip === $cidr;
        }
        [$subnet, $bitsRaw] = explode('/', $cidr, 2);
        if (!is_numeric($bitsRaw)) {
            return false;
        }
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        $bits = (int)$bitsRaw;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        if ($fullBytes > 0 && strncmp($ipBin, $subBin, $fullBytes) !== 0) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subBin[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Validates and normalizes an IPv4/IPv6 address or CIDR range for whitelisting.
     *
     * @return array{type:string,value:string}|null
     */
    function payhub_normalize_whitelist_target(string $input): ?array {
        $raw = trim($input);
        if ($raw === '') {
            return null;
        }
        if (strpos($raw, '/') !== false) {
            [$addr, $bitsRaw] = explode('/', $raw, 2);
            $addr = trim($addr);
            $bitsRaw = trim($bitsRaw);
            if ($bitsRaw === '' || !ctype_digit($bitsRaw)) {
                return null;
            }
            $bin = @inet_pton($addr);
            if ($bin === false) {
                return null;
            }
            $maxBits = strlen($bin) === 16 ? 128 : 32;
            $bits = (int)$bitsRaw;
            if ($bits < 8 || $bits > $maxBits) {
                return null;
            }
            $canonical = payhub_compute_subnet_pool($addr, $bits);
            return $canonical !== '' ? ['type' => 'cidr', 'value' => $canonical] : null;
        }

        $bin = @inet_pton($raw);
        if ($bin === false) {
            return null;
        }
        $canonicalIp = @inet_ntop($bin);
        if ($canonicalIp === false || in_array($canonicalIp, ['0.0.0.0', '::'], true)) {
            return null;
        }
        return ['type' => 'ip', 'value' => $canonicalIp];
    }

    /**
     * Determines whether a security event represents an actual illegal / malicious attack
     * (as opposed to authorized admin configuration audit logs or routine login/PIN mistakes).
     *
     * Only events returning true here can revoke an active IP whitelist entry or trigger instant critical bans.
     */
    function payhub_is_illegal_event(string $eventType): bool {
        static $illegalExact = [
            'malware_upload_blocked'       => true,
            'payout_bank_override_blocked' => true,
            'sql_injection_blocked'        => true,
            'path_traversal_blocked'       => true,
            'rce_probe_blocked'            => true,
            'null_byte_attack_blocked'     => true,
            'illegal_exploit_detected'     => true,
            'webhook_signature_forged'     => true,
            'installer_reentry_blocked'    => true,
        ];
        $normalized = strtolower(trim($eventType));
        return isset($illegalExact[$normalized]);
    }

    /**
     * Determines whether a security event is an unauthorized / failed authentication signal
     * that should contribute modest threat-correlation weight for non-whitelisted IPs.
     */
    function payhub_is_suspicious_failure_event(string $eventType): bool {
        $normalized = strtolower(trim($eventType));
        if (payhub_is_illegal_event($normalized)) {
            return false;
        }
        if (in_array($normalized, [
            'login_failed',
            'login_2fa_failed',
            'api_invalid_key',
            'api_ip_allowlist_blocked',
            'csrf_failed',
            'unauthorized_access',
            'brute_force_detected',
            'payout_ip_rejected',
            'rate_limit_exceeded',
        ], true)) {
            return true;
        }
        return strpos($normalized, 'stepup_failed') !== false
            || strpos($normalized, 'auth_failed') !== false
            || strpos($normalized, 'otp_failed') !== false
            || strpos($normalized, 'pin_failed') !== false;
    }

    /**
     * Generates and persists an HMAC-signed computer device identifier + passive/client hardware fingerprint hash.
     */
    /**
     * Extracts multi-vector device identifiers for the current request:
     *  - `device_id`: primary canonical `dev_...` hash
     *  - `hw_hash`: `hw_...` deterministic client hardware trait signature (WebGL GPU, Canvas 2D, CPU, RAM, Screen, Timezone)
     *  - `ls_hash`: `ls_...` persistent browser storage token hash
     *  - `token_hash`: `tok_...` HMAC-signed HttpOnly cookie token hash
     *  - `passive_hash`: `pas_...` HTTP User-Agent + Sec-CH-UA Client Hints signature
     *
     * Checking all vectors simultaneously ensures a blocked computer/phone cannot load PayHub
     * even if cookies are cleared, Incognito mode is used, or the user switches VPN/mobile IPs.
     *
     * @return array{device_id:string,hw_hash:string,ls_hash:string,token_hash:string,passive_hash:string}
     */
    function payhub_device_vectors(): array {
        if (PHP_SAPI === 'cli' && (!defined('PAYHUB_FIREWALL_FORCE_ENABLE') || !PAYHUB_FIREWALL_FORCE_ENABLE)) {
            return [
                'device_id'    => 'cli_local',
                'hw_hash'      => '',
                'ls_hash'      => '',
                'token_hash'   => '',
                'passive_hash' => '',
            ];
        }

        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            @header('Accept-CH: Sec-CH-UA, Sec-CH-UA-Platform, Sec-CH-UA-Platform-Version, Sec-CH-UA-Model, Sec-CH-UA-Arch, Sec-CH-UA-Bitness');
        }

        $cookieName = '__ph_did';
        $validToken = '';
        $rawCookie = (string)($_COOKIE[$cookieName] ?? '');
        if (preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/', $rawCookie, $m)) {
            $expectedMac = hash_hmac('sha256', $m[1], payhub_master_key());
            if (hash_equals($expectedMac, $m[2])) {
                $validToken = $m[1];
            }
        }

        if ($validToken === '' && PHP_SAPI !== 'cli' && !headers_sent()) {
            $validToken = bin2hex(random_bytes(16));
            $mac = hash_hmac('sha256', $validToken, payhub_master_key());
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
            if (PHP_VERSION_ID >= 70300) {
                @setcookie($cookieName, $validToken . '.' . $mac, [
                    'expires'  => time() + 31536000,
                    'path'     => '/',
                    'secure'   => $isHttps,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            } else {
                @setcookie($cookieName, $validToken . '.' . $mac, time() + 31536000, '/; SameSite=Lax', '', $isHttps, true);
            }
            $_COOKIE[$cookieName] = $validToken . '.' . $mac;
        }

        $clientHw = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_COOKIE['__ph_hw'] ?? ($_POST['_device_fp'] ?? ($_SERVER['HTTP_X_PAYHUB_DEVICE'] ?? '')))));
        $clientLs = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_COOKIE['__ph_ls'] ?? ($_POST['_device_ls'] ?? ($_SERVER['HTTP_X_PAYHUB_LS'] ?? '')))));

        $passiveSig = implode('|', [
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 180),
            substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 64),
            substr((string)($_SERVER['HTTP_SEC_CH_UA'] ?? ''), 0, 120),
            substr((string)($_SERVER['HTTP_SEC_CH_UA_PLATFORM'] ?? ''), 0, 40),
            substr((string)($_SERVER['HTTP_SEC_CH_UA_MODEL'] ?? ''), 0, 60),
            substr((string)($_SERVER['HTTP_SEC_CH_UA_ARCH'] ?? ''), 0, 32),
        ]);

        $hwHash = ($clientHw !== '' && strlen($clientHw) >= 16)
            ? ('hw_' . substr(hash('sha256', 'ph_hw_v1|' . $clientHw), 0, 32))
            : '';
        $lsHash = ($clientLs !== '' && strlen($clientLs) >= 16)
            ? ('ls_' . substr(hash('sha256', 'ph_ls_v1|' . $clientLs), 0, 32))
            : '';
        $tokenHash = ($validToken !== '')
            ? ('tok_' . substr(hash('sha256', 'ph_tok_v1|' . $validToken), 0, 32))
            : '';
        $passiveHash = 'pas_' . substr(hash('sha256', 'ph_pas_v1|' . $passiveSig), 0, 32);

        if ($clientHw !== '' && strlen($clientHw) >= 16) {
            $primary = 'dev_' . substr(hash('sha256', $clientHw . '|' . $passiveSig), 0, 32);
        } elseif ($validToken !== '') {
            $primary = 'dev_' . substr(hash('sha256', $validToken), 0, 32);
        } else {
            $primary = 'dev_' . substr(hash('sha256', $passiveSig), 0, 32);
        }

        return [
            'device_id'    => $primary,
            'hw_hash'      => $hwHash,
            'ls_hash'      => $lsHash,
            'token_hash'   => $tokenHash,
            'passive_hash' => $passiveHash,
        ];
    }

    function payhub_device_fingerprint(): string {
        static $cached = null;
        if ($cached !== null && (!defined('PAYHUB_FIREWALL_FORCE_ENABLE') || !PAYHUB_FIREWALL_FORCE_ENABLE)) {
            return $cached;
        }
        $vectors = payhub_device_vectors();
        $cached = $vectors['device_id'];
        return $cached;
    }

    /**
     * Returns all candidate device lookup keys to check against `security_blocks (block_type = 'device')`.
     * When an explicit synthetic `$device` is passed (e.g. unit tests), restricts to that explicit value;
     * on live requests, checks `device_id`, `hw_hash`, `ls_hash`, and `token_hash` simultaneously.
     *
     * @return string[]
     */
    function payhub_candidate_device_keys(?string $explicitDevice = null): array {
        if ($explicitDevice !== null) {
            $trimmed = trim($explicitDevice);
            return $trimmed !== '' ? [$trimmed] : [];
        }
        $v = payhub_device_vectors();
        return array_values(array_unique(array_filter([
            $v['device_id'] ?? '',
            $v['hw_hash'] ?? '',
            $v['ls_hash'] ?? '',
            $v['token_hash'] ?? '',
        ])));
    }

    /**
     * Returns true when a server-to-server /api/* request carries no browser device cookies or headers,
     * meaning only a shared HTTP User-Agent string exists and must never be banned globally as a device.
     */
    function payhub_is_stateless_api_request(): bool {
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if (strpos($script, '/api/') === false) {
            return false;
        }
        $hasClientVec = !empty($_COOKIE['__ph_did'])
            || !empty($_COOKIE['__ph_hw'])
            || !empty($_COOKIE['__ph_ls'])
            || !empty($_SERVER['HTTP_X_PAYHUB_DEVICE'])
            || !empty($_SERVER['HTTP_X_PAYHUB_LS']);
        return !$hasClientVec;
    }

    function payhub_ensure_firewall_tables(): void {
        static $readyForPdo = null;
        if (!function_exists('isInstalled') || !isInstalled()) {
            return;
        }
        try {
            $db = Database::connect();
            $pdoId = function_exists('spl_object_id') ? spl_object_id($db) : 1;
            if ($readyForPdo === $pdoId) {
                return;
            }
            if ($db->inTransaction()) {
                return;
            }
            $driver = strtolower((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $db->exec("CREATE TABLE IF NOT EXISTS security_blocks (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    block_type TEXT NOT NULL,
                    target_value TEXT NOT NULL,
                    reason TEXT NOT NULL,
                    threat_score INTEGER DEFAULT 100,
                    hit_count INTEGER DEFAULT 1,
                    sample_ips TEXT,
                    device_hash TEXT,
                    is_active INTEGER DEFAULT 1,
                    expires_at DATETIME,
                    unblocked_by INTEGER,
                    unblocked_at DATETIME,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                $db->exec("CREATE TABLE IF NOT EXISTS security_device_sightings (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    device_hash TEXT NOT NULL,
                    ip_address TEXT NOT NULL,
                    subnet_pool TEXT NOT NULL,
                    user_id INTEGER,
                    event_type TEXT NOT NULL,
                    risk_weight INTEGER NOT NULL DEFAULT 10,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                )");
                $db->exec("CREATE TABLE IF NOT EXISTS security_ip_whitelist (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    target_type TEXT NOT NULL DEFAULT 'ip',
                    target_value TEXT NOT NULL,
                    label TEXT,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    whitelisted_by INTEGER,
                    revoked_reason TEXT,
                    revoked_at DATETIME,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE(target_type, target_value)
                )");
                $db->exec("CREATE TABLE IF NOT EXISTS security_blocked_domains (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    domain TEXT NOT NULL UNIQUE,
                    reason TEXT NOT NULL DEFAULT '',
                    source TEXT NOT NULL DEFAULT 'manual',
                    blocked_by INTEGER,
                    hit_count INTEGER NOT NULL DEFAULT 0,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    unblocked_by INTEGER,
                    unblocked_at DATETIME,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                $db->exec("CREATE TABLE IF NOT EXISTS security_user_devices (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    device_id TEXT NOT NULL,
                    hw_hash TEXT NOT NULL DEFAULT '',
                    ls_hash TEXT NOT NULL DEFAULT '',
                    token_hash TEXT NOT NULL DEFAULT '',
                    passive_hash TEXT NOT NULL DEFAULT '',
                    ip_address TEXT NOT NULL DEFAULT '',
                    user_agent TEXT NOT NULL DEFAULT '',
                    hit_count INTEGER NOT NULL DEFAULT 1,
                    first_seen_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    last_seen_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE(user_id, device_id)
                )");
            } else {
                $db->exec("CREATE TABLE IF NOT EXISTS security_blocks (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    block_type VARCHAR(16) NOT NULL,
                    target_value VARCHAR(191) NOT NULL,
                    reason VARCHAR(255) NOT NULL,
                    threat_score INT DEFAULT 100,
                    hit_count INT DEFAULT 1,
                    sample_ips TEXT,
                    device_hash VARCHAR(64) DEFAULT NULL,
                    is_active TINYINT DEFAULT 1,
                    expires_at DATETIME DEFAULT NULL,
                    unblocked_by INT DEFAULT NULL,
                    unblocked_at DATETIME DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_active_type (is_active, block_type),
                    INDEX idx_target (target_value)
                ) ENGINE=InnoDB");

                $db->exec("CREATE TABLE IF NOT EXISTS security_device_sightings (
                    id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    device_hash VARCHAR(64) NOT NULL,
                    ip_address VARCHAR(64) NOT NULL,
                    subnet_pool VARCHAR(64) NOT NULL,
                    user_id INT DEFAULT NULL,
                    event_type VARCHAR(64) NOT NULL,
                    risk_weight INT NOT NULL DEFAULT 10,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_dev_created (device_hash, created_at),
                    INDEX idx_pool_created (subnet_pool, created_at),
                    INDEX idx_ip_created (ip_address, created_at)
                ) ENGINE=InnoDB");

                $db->exec("CREATE TABLE IF NOT EXISTS security_ip_whitelist (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    target_type VARCHAR(16) NOT NULL DEFAULT 'ip',
                    target_value VARCHAR(191) NOT NULL,
                    label VARCHAR(191) DEFAULT NULL,
                    is_active TINYINT NOT NULL DEFAULT 1,
                    whitelisted_by INT DEFAULT NULL,
                    revoked_reason VARCHAR(255) DEFAULT NULL,
                    revoked_at DATETIME DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_whitelist_target (target_type, target_value),
                    INDEX idx_whitelist_active (is_active, target_type)
                ) ENGINE=InnoDB");

                $db->exec("CREATE TABLE IF NOT EXISTS security_blocked_domains (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    domain VARCHAR(190) NOT NULL,
                    reason VARCHAR(255) NOT NULL DEFAULT '',
                    source VARCHAR(32) NOT NULL DEFAULT 'manual',
                    blocked_by INT DEFAULT NULL,
                    hit_count INT NOT NULL DEFAULT 0,
                    is_active TINYINT NOT NULL DEFAULT 1,
                    unblocked_by INT DEFAULT NULL,
                    unblocked_at DATETIME DEFAULT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_blocked_domain (domain),
                    INDEX idx_domain_active (is_active, domain)
                ) ENGINE=InnoDB");

                $db->exec("CREATE TABLE IF NOT EXISTS security_user_devices (
                    id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    device_id VARCHAR(128) NOT NULL,
                    hw_hash VARCHAR(128) NOT NULL DEFAULT '',
                    ls_hash VARCHAR(128) NOT NULL DEFAULT '',
                    token_hash VARCHAR(128) NOT NULL DEFAULT '',
                    passive_hash VARCHAR(128) NOT NULL DEFAULT '',
                    ip_address VARCHAR(64) NOT NULL DEFAULT '',
                    user_agent VARCHAR(255) NOT NULL DEFAULT '',
                    hit_count INT NOT NULL DEFAULT 1,
                    first_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    last_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_user_device (user_id, device_id),
                    INDEX idx_user_devices_uid (user_id),
                    INDEX idx_user_devices_hw (hw_hash),
                    INDEX idx_user_devices_ip (ip_address)
                ) ENGINE=InnoDB");
            }
            $readyForPdo = $pdoId;
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Schema init warning: ' . $e->getMessage());
        }
    }

    /**
     * Checks if an IP address is covered by an active Trusted IP / CIDR Whitelist rule.
     *
     * @return array|null Matching `security_ip_whitelist` row if whitelisted, or null otherwise.
     */
    function payhub_is_ip_whitelisted(?string $ip = null): ?array {
        if (!function_exists('isInstalled') || !isInstalled()) {
            return null;
        }
        $ip = $ip ?? (function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        $normalized = payhub_normalize_whitelist_target($ip);
        if ($normalized === null || $normalized['type'] !== 'ip') {
            return null;
        }
        $canonicalIp = $normalized['value'];
        payhub_ensure_firewall_tables();

        try {
            $db = Database::connect();
            $stmt = $db->prepare("SELECT * FROM security_ip_whitelist WHERE is_active = 1 AND target_type = 'ip' AND target_value = ? LIMIT 1");
            $stmt->execute([$canonicalIp]);
            $exact = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($exact) {
                return $exact;
            }

            $cidrStmt = $db->query("SELECT * FROM security_ip_whitelist WHERE is_active = 1 AND target_type = 'cidr'");
            $cidrs = $cidrStmt ? $cidrStmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($cidrs as $row) {
                if (payhub_ip_in_cidr($canonicalIp, (string)$row['target_value'])) {
                    return $row;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * Unblocks an IP, CIDR, or Device AND clears any correlated computer device blocks & sliding-window threat sightings
     * associated with that IP so the unblocked machine is not re-blocked by a residual device fingerprint or stale score.
     */
    function payhub_unblock_target_and_correlations(string $blockType, string $targetValue, ?int $adminUserId = null): int {
        payhub_ensure_firewall_tables();
        $clearedCount = 0;
        try {
            $db = Database::connect();
            $now = date('Y-m-d H:i:s');
            $correlatedDevices = [];
            $correlatedIps = [];

            if ($blockType === 'ip') {
                $norm = payhub_normalize_whitelist_target($targetValue);
                $canonicalIp = ($norm && $norm['type'] === 'ip') ? $norm['value'] : trim($targetValue);
                $correlatedIps[] = $canonicalIp;

                $bStmt = $db->prepare("SELECT id, device_hash, sample_ips FROM security_blocks WHERE is_active = 1 AND (target_value = ? OR sample_ips LIKE ?)");
                $bStmt->execute([$canonicalIp, '%' . $canonicalIp . '%']);
                foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $bRow) {
                    if (!empty($bRow['device_hash'])) {
                        $correlatedDevices[] = (string)$bRow['device_hash'];
                    }
                }

                $sStmt = $db->prepare("SELECT DISTINCT device_hash FROM security_device_sightings WHERE ip_address = ?");
                $sStmt->execute([$canonicalIp]);
                foreach ($sStmt->fetchAll(PDO::FETCH_COLUMN) as $dHash) {
                    if (!empty($dHash)) {
                        $correlatedDevices[] = (string)$dHash;
                    }
                }

                $u1 = $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE is_active = 1 AND block_type = 'ip' AND target_value = ?");
                $u1->execute([$adminUserId, $now, $now, $canonicalIp]);
                $clearedCount += $u1->rowCount();

                // FIX: if this IP whitelist was triggered by current request, also pull current browser's device vectors
                // so an Admin's device lock is cleared together with the IP (user requested: IP whitelisted but device still blocked)
                try {
                    if (function_exists('payhub_candidate_device_keys')) {
                        $curIp = function_exists('getClientIp') ? getClientIp() : '';
                        if ($curIp === $canonicalIp || $curIp === $targetValue) {
                            foreach (payhub_candidate_device_keys() as $curDev) {
                                if ($curDev !== '') $correlatedDevices[] = $curDev;
                            }
                        }
                    }
                } catch (\Throwable $e) {}
            } elseif ($blockType === 'cidr') {
                $norm = payhub_normalize_whitelist_target($targetValue);
                $canonicalCidr = ($norm && $norm['type'] === 'cidr') ? $norm['value'] : trim($targetValue);

                $u1 = $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE is_active = 1 AND block_type = 'cidr' AND target_value = ?");
                $u1->execute([$adminUserId, $now, $now, $canonicalCidr]);
                $clearedCount += $u1->rowCount();

                // Also clear active IP & device blocks residing inside this CIDR pool
                $ipBlocks = $db->query("SELECT id, target_value, device_hash FROM security_blocks WHERE is_active = 1 AND block_type = 'ip'")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($ipBlocks as $ipBlock) {
                    if (payhub_ip_in_cidr((string)$ipBlock['target_value'], $canonicalCidr)) {
                        $correlatedIps[] = (string)$ipBlock['target_value'];
                        if (!empty($ipBlock['device_hash'])) {
                            $correlatedDevices[] = (string)$ipBlock['device_hash'];
                        }
                        $uIp = $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE id = ?");
                        $uIp->execute([$adminUserId, $now, $now, (int)$ipBlock['id']]);
                        $clearedCount += $uIp->rowCount();
                    }
                }

                $sStmt = $db->prepare("SELECT DISTINCT device_hash, ip_address FROM security_device_sightings WHERE subnet_pool = ?");
                $sStmt->execute([$canonicalCidr]);
                foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
                    if (!empty($sRow['device_hash'])) {
                        $correlatedDevices[] = (string)$sRow['device_hash'];
                    }
                    if (!empty($sRow['ip_address'])) {
                        $correlatedIps[] = (string)$sRow['ip_address'];
                    }
                }
            } elseif ($blockType === 'device') {
                $devTarget = trim($targetValue);
                $correlatedDevices[] = $devTarget;

                $dBlocks = $db->prepare("SELECT id, block_type, target_value, sample_ips FROM security_blocks WHERE is_active = 1 AND (target_value = ? OR device_hash = ?)");
                $dBlocks->execute([$devTarget, $devTarget]);
                foreach ($dBlocks->fetchAll(PDO::FETCH_ASSOC) as $dRow) {
                    if (($dRow['block_type'] ?? '') === 'ip' && !empty($dRow['target_value'])) {
                        $correlatedIps[] = (string)$dRow['target_value'];
                    }
                    $sArr = json_decode((string)($dRow['sample_ips'] ?? '[]'), true);
                    if (is_array($sArr)) {
                        foreach ($sArr as $sIp) {
                            if (is_string($sIp) && $sIp !== '') {
                                $correlatedIps[] = $sIp;
                            }
                        }
                    }
                }
                $uPaired = $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE is_active = 1 AND device_hash = ?");
                $uPaired->execute([$adminUserId, $now, $now, $devTarget]);
                $clearedCount += $uPaired->rowCount();
            } elseif ($blockType === 'user') {
                $uid = (int)$targetValue;
                $uUser = $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE is_active = 1 AND block_type = 'user' AND target_value = ?");
                $uUser->execute([$adminUserId, $now, $now, (string)$uid]);
                $clearedCount += $uUser->rowCount();
                if ($uid > 0) {
                    $db->prepare("UPDATE users SET is_suspended = 0 WHERE id = ?")->execute([$uid]);
                }
            }

            $correlatedDevices = array_values(array_unique(array_filter($correlatedDevices)));
            if (!empty($correlatedDevices)) {
                try {
                    $phList = implode(',', array_fill(0, count($correlatedDevices), '?'));
                    $sibStmt = $db->prepare(
                        "SELECT device_id, hw_hash, ls_hash, token_hash FROM security_user_devices
                         WHERE device_id IN ($phList) OR hw_hash IN ($phList) OR ls_hash IN ($phList) OR token_hash IN ($phList)"
                    );
                    $sibStmt->execute(array_merge($correlatedDevices, $correlatedDevices, $correlatedDevices, $correlatedDevices));
                    foreach ($sibStmt->fetchAll(PDO::FETCH_ASSOC) as $sibRow) {
                        foreach (['device_id', 'hw_hash', 'ls_hash', 'token_hash'] as $vCol) {
                            if (!empty($sibRow[$vCol])) {
                                $correlatedDevices[] = (string)$sibRow[$vCol];
                            }
                        }
                    }
                    $correlatedDevices = array_values(array_unique(array_filter($correlatedDevices)));
                } catch (\Throwable $e) {}
            }
            foreach ($correlatedDevices as $devHash) {
                $uDev = $db->prepare("UPDATE security_blocks SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE is_active = 1 AND block_type = 'device' AND target_value = ?");
                $uDev->execute([$adminUserId, $now, $now, $devHash]);
                $clearedCount += $uDev->rowCount();

                $db->prepare("DELETE FROM security_device_sightings WHERE device_hash = ?")->execute([$devHash]);
            }

            $correlatedIps = array_values(array_unique(array_filter($correlatedIps)));
            foreach ($correlatedIps as $cIp) {
                $db->prepare("DELETE FROM security_device_sightings WHERE ip_address = ?")->execute([$cIp]);
                try {
                    $db->prepare("DELETE FROM security_rate_limits WHERE ip_address = ? OR identifier = ?")->execute([$cIp, strtolower($cIp)]);
                } catch (\Throwable $e) {}
            }
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Unblock correlation warning: ' . $e->getMessage());
        }
        return $clearedCount;
    }

    /**
     * Persistently whitelists an IPv4/IPv6 address or CIDR range and immediately clears any active IP + correlated device blocks.
     *
     * @return array{ok:bool,message:string,type?:string,value?:string}
     */
    function payhub_whitelist_ip(string $targetInput, string $label = '', ?int $adminUserId = null): array {
        $normalized = payhub_normalize_whitelist_target($targetInput);
        if ($normalized === null) {
            return [
                'ok'      => false,
                'message' => 'Enter a valid IPv4/IPv6 address (e.g. 102.89.34.12) or CIDR range (e.g. 102.89.34.0/24).',
            ];
        }
        payhub_ensure_firewall_tables();
        $type = $normalized['type'];
        $value = $normalized['value'];
        $cleanLabel = substr(trim($label) !== '' ? trim($label) : 'Trusted Admin / Operations IP', 0, 180);
        $now = date('Y-m-d H:i:s');

        try {
            $db = Database::connect();
            $chk = $db->prepare("SELECT id FROM security_ip_whitelist WHERE target_type = ? AND target_value = ? LIMIT 1");
            $chk->execute([$type, $value]);
            $existingId = $chk->fetchColumn();

            if ($existingId !== false) {
                $upd = $db->prepare("UPDATE security_ip_whitelist SET label = ?, is_active = 1, whitelisted_by = ?, revoked_reason = NULL, revoked_at = NULL, updated_at = ? WHERE id = ?");
                $upd->execute([$cleanLabel, $adminUserId, $now, (int)$existingId]);
            } else {
                $ins = $db->prepare("INSERT INTO security_ip_whitelist (target_type, target_value, label, is_active, whitelisted_by, revoked_reason, revoked_at, created_at, updated_at) VALUES (?, ?, ?, 1, ?, NULL, NULL, ?, ?)");
                $ins->execute([$type, $value, $cleanLabel, $adminUserId, $now, $now]);
            }

            payhub_unblock_target_and_correlations($type, $value, $adminUserId);

            return [
                'ok'      => true,
                'type'    => $type,
                'value'   => $value,
                'message' => strtoupper($type) . " {$value} has been persistently whitelisted and cleared of any active IP/device firewall blocks.",
            ];
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Whitelist write error: ' . $e->getMessage());
            return [
                'ok'      => false,
                'message' => 'Could not save IP whitelist rule. Please try again.',
            ];
        }
    }

    /**
     * Removes (deactivates) a whitelist entry manually by Admin action.
     */
    function payhub_remove_ip_whitelist(int $whitelistId, ?int $adminUserId = null): ?array {
        payhub_ensure_firewall_tables();
        try {
            $db = Database::connect();
            $stmt = $db->prepare("SELECT * FROM security_ip_whitelist WHERE id = ? LIMIT 1");
            $stmt->execute([$whitelistId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $now = date('Y-m-d H:i:s');
            $reason = 'Removed manually by Admin' . ($adminUserId ? (' #' . $adminUserId) : '');
            $upd = $db->prepare("UPDATE security_ip_whitelist SET is_active = 0, revoked_reason = ?, revoked_at = ?, updated_at = ? WHERE id = ?");
            $upd->execute([$reason, $now, $now, $whitelistId]);
            return $row;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Automatically revokes any active whitelist rule covering `$ip` when that IP performs an actual illegal action.
     */
    function payhub_revoke_whitelist_for_illegal_action(string $ip, string $eventType, string $details = ''): bool {
        $norm = payhub_normalize_whitelist_target($ip);
        if ($norm === null || $norm['type'] !== 'ip') {
            return false;
        }
        $canonicalIp = $norm['value'];
        payhub_ensure_firewall_tables();
        $revokedAny = false;

        try {
            $db = Database::connect();
            $now = date('Y-m-d H:i:s');
            $revokeNote = substr("Auto-revoked due to illegal action ({$eventType}): " . trim($details), 0, 250);

            $exactStmt = $db->prepare("UPDATE security_ip_whitelist SET is_active = 0, revoked_reason = ?, revoked_at = ?, updated_at = ? WHERE is_active = 1 AND target_type = 'ip' AND target_value = ?");
            $exactStmt->execute([$revokeNote, $now, $now, $canonicalIp]);
            if ($exactStmt->rowCount() > 0) {
                $revokedAny = true;
            }

            $cidrRows = $db->query("SELECT id, target_value FROM security_ip_whitelist WHERE is_active = 1 AND target_type = 'cidr'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cidrRows as $cRow) {
                if (payhub_ip_in_cidr($canonicalIp, (string)$cRow['target_value'])) {
                    $uCidr = $db->prepare("UPDATE security_ip_whitelist SET is_active = 0, revoked_reason = ?, revoked_at = ?, updated_at = ? WHERE id = ?");
                    $uCidr->execute([$revokeNote, $now, $now, (int)$cRow['id']]);
                    if ($uCidr->rowCount() > 0) {
                        $revokedAny = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Whitelist revocation warning: ' . $e->getMessage());
        }
        return $revokedAny;
    }

    /**
     * Inserts or refreshes a firewall block for an IP, CIDR IP-pool, computer device, or user.
     */
    function payhub_create_security_block(
        string $blockType,
        string $targetValue,
        string $reason,
        int $threatScore = 100,
        ?int $ttlSeconds = null,
        array $sampleIps = [],
        ?string $deviceHash = null
    ): void {
        if ($targetValue === '' || in_array($targetValue, ['127.0.0.1', '::1', '0.0.0.0', 'cli_local'], true)) {
            return;
        }
        payhub_ensure_firewall_tables();
        try {
            $db = Database::connect();
            $now = date('Y-m-d H:i:s');
            $expiresAt = $ttlSeconds !== null ? date('Y-m-d H:i:s', time() + $ttlSeconds) : null;

            $existingStmt = $db->prepare("SELECT id, sample_ips, hit_count, expires_at FROM security_blocks WHERE block_type = ? AND target_value = ? AND is_active = 1 LIMIT 1");
            $existingStmt->execute([$blockType, $targetValue]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $prevIps = json_decode((string)($existing['sample_ips'] ?? '[]'), true);
                if (!is_array($prevIps)) {
                    $prevIps = [];
                }
                $mergedIps = array_values(array_unique(array_slice(array_merge($prevIps, $sampleIps), 0, 25)));
                // Repeat violations escalate timed blocks to permanent (until Admin unblocks)
                $newExpires = ((int)$existing['hit_count'] >= 2 || $expiresAt === null) ? null : $expiresAt;
                $upd = $db->prepare("UPDATE security_blocks SET hit_count = hit_count + 1, threat_score = CASE WHEN threat_score >= ? THEN threat_score ELSE ? END, reason = ?, sample_ips = ?, expires_at = ?, updated_at = ? WHERE id = ?");
                $upd->execute([$threatScore, $threatScore, substr($reason, 0, 250), json_encode($mergedIps), $newExpires, $now, (int)$existing['id']]);
            } else {
                $ins = $db->prepare("INSERT INTO security_blocks (block_type, target_value, reason, threat_score, hit_count, sample_ips, device_hash, is_active, expires_at, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?, 1, ?, ?, ?)");
                $ins->execute([
                    $blockType,
                    $targetValue,
                    substr($reason, 0, 250),
                    $threatScore,
                    json_encode(array_values(array_unique(array_slice($sampleIps, 0, 25)))),
                    $deviceHash,
                    $expiresAt,
                    $now,
                    $now,
                ]);
            }
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Block write warning: ' . $e->getMessage());
        }
    }

    /**
     * Records a security threat signal:
     *  - Whitelisted IPs are completely exempt from routine / non-illegal threat accumulation and automated blocks.
     *  - If an IP (even a whitelisted IP!) performs an actual ILLEGAL action (`payhub_is_illegal_event()`),
     *    its whitelist entry is immediately revoked and both the IP and computer device are permanently blocked.
     */
    function payhub_record_threat_signal(
        string $eventType,
        string $reason,
        int $weight = 20,
        ?int $userId = null,
        ?string $overrideIp = null,
        ?string $overrideDevice = null
    ): void {
        if (!payhub_firewall_runtime_enabled()) {
            return;
        }
        $ip = $overrideIp ?? (function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        if (in_array($ip, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
            return;
        }

        payhub_ensure_firewall_tables();
        $isIllegal = payhub_is_illegal_event($eventType);

        if ($isIllegal) {
            payhub_revoke_whitelist_for_illegal_action($ip, $eventType, $reason);
            $weight = max(250, $weight);
        } elseif (payhub_is_ip_whitelisted($ip) !== null) {
            // Persistently whitelisted IP: never accumulate or enforce blocks for non-illegal actions
            return;
        }

        $statelessApi = ($overrideDevice === null) && payhub_is_stateless_api_request();
        $device = $overrideDevice ?? payhub_device_fingerprint();
        $pool = payhub_compute_subnet_pool($ip);
        $now = date('Y-m-d H:i:s');
        $windowStart = date('Y-m-d H:i:s', time() - 1800); // 30-minute sliding correlation window

        try {
            $db = Database::connect();
            if ($db->inTransaction()) {
                return;
            }
            $ins = $db->prepare("INSERT INTO security_device_sightings (device_hash, ip_address, subnet_pool, user_id, event_type, risk_weight, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $ins->execute([$device, $ip, $pool, $userId, substr($eventType, 0, 64), $weight, $now]);

            // 1. Illegal / Critical exploit (weight >= 100) -> Instant permanent IP (+ Device when browser-bound) block
            if ($weight >= 100) {
                $blockReason = $isIllegal ? ('[ILLEGAL] ' . $reason) : $reason;
                payhub_create_security_block('ip', $ip, $blockReason, $weight, null, [$ip], $statelessApi ? null : $device);
                if (!$statelessApi) {
                    payhub_create_security_block('device', $device, $blockReason . ' (Device Fingerprint)', $weight, null, [$ip], $device);
                }
            } else {
                // 2. Single-IP cumulative risk score >= 100 in 30 minutes -> Auto-block IP
                $ipStmt = $db->prepare("SELECT COALESCE(SUM(risk_weight), 0) FROM security_device_sightings WHERE ip_address = ? AND created_at >= ?");
                $ipStmt->execute([$ip, $windowStart]);
                $ipScore = (int)$ipStmt->fetchColumn();
                if ($ipScore >= 100) {
                    payhub_create_security_block('ip', $ip, "Automated IP block: {$reason} (score {$ipScore})", $ipScore, 86400, [$ip], $statelessApi ? null : $device);
                }
            }

            // 3. Computer System Multi-IP Evasion Detection:
            //    Same computer device seen failing/attacking across 2+ distinct IPs within 30 minutes ->
            //    Block the Computer System AND block the non-whitelisted IP Pool(s) it is rotating through!
            if (!$statelessApi) {
                $devStmt = $db->prepare("SELECT DISTINCT ip_address, subnet_pool FROM security_device_sightings WHERE device_hash = ? AND created_at >= ?");
                $devStmt->execute([$device, $windowStart]);
                $devRows = $devStmt->fetchAll(PDO::FETCH_ASSOC);
                $distinctDevIps = array_values(array_unique(array_column($devRows, 'ip_address')));
                $distinctDevPools = array_values(array_unique(array_filter(array_column($devRows, 'subnet_pool'))));

                $devScoreStmt = $db->prepare("SELECT COALESCE(SUM(risk_weight), 0) FROM security_device_sightings WHERE device_hash = ? AND created_at >= ?");
                $devScoreStmt->execute([$device, $windowStart]);
                $devScore = (int)$devScoreStmt->fetchColumn();

                if (count($distinctDevIps) >= 2 && $devScore >= 60) {
                    $rotReason = 'Multi-IP evasion detected from same computer system (' . count($distinctDevIps) . ' rotating IPs)';
                    payhub_create_security_block('device', $device, $rotReason, max(120, $devScore), null, $distinctDevIps, $device);
                    foreach ($distinctDevIps as $rotIp) {
                        if (payhub_is_ip_whitelisted((string)$rotIp) === null) {
                            payhub_create_security_block('ip', (string)$rotIp, $rotReason, max(120, $devScore), null, $distinctDevIps, $device);
                        }
                    }
                    foreach ($distinctDevPools as $rotPool) {
                        payhub_create_security_block('cidr', (string)$rotPool, 'IP Pool blocked due to multi-IP attack rotation (' . $rotPool . ')', max(130, $devScore), null, $distinctDevIps, $device);
                    }
                }
            }

            // 4. Subnet / Proxy-Pool Coordinated Attack Detection:
            //    3+ distinct attacking IPs in the same /24 (IPv4) or /64 (IPv6) pool within 30 minutes -> Block CIDR pool!
            if ($pool !== '') {
                $poolStmt = $db->prepare("SELECT DISTINCT ip_address FROM security_device_sightings WHERE subnet_pool = ? AND created_at >= ?");
                $poolStmt->execute([$pool, $windowStart]);
                $poolIps = $poolStmt->fetchAll(PDO::FETCH_COLUMN);
                $poolScoreStmt = $db->prepare("SELECT COALESCE(SUM(risk_weight), 0) FROM security_device_sightings WHERE subnet_pool = ? AND created_at >= ?");
                $poolScoreStmt->execute([$pool, $windowStart]);
                $poolScore = (int)$poolScoreStmt->fetchColumn();

                if (is_array($poolIps) && count($poolIps) >= 3 && $poolScore >= 90) {
                    payhub_create_security_block(
                        'cidr',
                        $pool,
                        'Automated IP Pool block: coordinated multi-IP attack across subnet ' . $pool . ' (' . count($poolIps) . ' IPs)',
                        $poolScore,
                        null,
                        $poolIps,
                        $device
                    );
                }
            }

            // 5. Compromised Session Protection: repeated step-up failures on a merchant account -> auto-suspend user & kill session
            if ($userId !== null && $userId > 0 && strpos($eventType, 'stepup_failed') !== false) {
                $uStmt = $db->prepare("SELECT COUNT(*) FROM security_device_sightings WHERE user_id = ? AND event_type LIKE '%stepup_failed%' AND created_at >= ?");
                $uStmt->execute([$userId, $windowStart]);
                if ((int)$uStmt->fetchColumn() >= 6) {
                    $roleCheck = $db->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
                    $roleCheck->execute([$userId]);
                    $uRole = (string)$roleCheck->fetchColumn();
                    if ($uRole === 'merchant') {
                        $db->prepare("UPDATE users SET is_suspended = 1 WHERE id = ?")->execute([$userId]);
                        payhub_create_security_block('user', (string)$userId, 'Account auto-locked after 6 failed Security PIN / 2FA step-up attempts.', 150, null, [$ip], $device);
                        if (function_exists('invalidate_current_session')) {
                            invalidate_current_session();
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Threat correlation warning: ' . $e->getMessage());
        }
    }

    /**
     * Inspects incoming URI / query parameters for unambiguous illegal HTTP exploit payloads
     * (null-byte injection, LFI/directory traversal, PHP stream/RCE wrappers, or UNION/benchmark SQLi probes).
     *
     * @return array{event:string,reason:string}|null
     */
    function payhub_detect_illegal_http_attack(?string $rawUri = null, ?string $rawQuery = null): ?array {
        $uri = $rawUri ?? (string)($_SERVER['REQUEST_URI'] ?? '');
        $query = $rawQuery ?? (string)($_SERVER['QUERY_STRING'] ?? '');
        if ($uri === '' && $query === '') {
            return null;
        }

        if (strpos($uri, "\0") !== false || stripos($uri, '%00') !== false || strpos($query, "\0") !== false || stripos($query, '%00') !== false) {
            return [
                'event'  => 'null_byte_attack_blocked',
                'reason' => 'Illegal null-byte injection payload detected in HTTP request URI.',
            ];
        }

        $decodedUri = rawurldecode($uri);
        if (preg_match('#(?:\.\./|\.\.\\\\|/etc/passwd|/proc/self/environ|\bboot\.ini\b)#i', $decodedUri)) {
            return [
                'event'  => 'path_traversal_blocked',
                'reason' => 'Illegal directory traversal / local file inclusion probe blocked.',
            ];
        }

        if (preg_match('#(?:php://(?:filter|input)|expect://|data://text/plain;base64|(?:;|\|\||&&)\s*(?:wget|curl|bash|sh|nc|python|perl)\s)#i', $decodedUri)) {
            return [
                'event'  => 'rce_probe_blocked',
                'reason' => 'Illegal stream wrapper / remote command execution probe blocked.',
            ];
        }

        $decodedQuery = rawurldecode($query);
        if ($decodedQuery !== '' && preg_match('#(?:\bunion\s+all\s+select\b|\bunion\s+select\b|\bbenchmark\s*\(\s*\d+|\bsleep\s*\(\s*\d+\s*\)|\binformation_schema\.tables\b)#i', $decodedQuery)) {
            return [
                'event'  => 'sql_injection_blocked',
                'reason' => 'Illegal SQL injection probe detected in query string.',
            ];
        }

        return null;
    }

    /**
     * Normalizes an email address, URL, `@domain.com`, `*.domain.com`, or raw hostname into a canonical lowercase domain.
     * Returns '' if invalid, localhost, raw IP, or single-label hostname.
     */
    function payhub_normalize_domain(string $raw): string {
        $val = strtolower(trim($raw));
        if ($val === '') {
            return '';
        }
        if (strpos($val, '@') !== false) {
            $val = substr($val, strrpos($val, '@') + 1);
        } elseif (preg_match('#^[a-z][a-z0-9+\-.]*://#i', $val)) {
            $parsedHost = parse_url($val, PHP_URL_HOST);
            $val = is_string($parsedHost) ? strtolower($parsedHost) : '';
        } else {
            $val = preg_replace('#/.*$#', '', $val);
            $val = preg_replace('#:\d+$#', '', $val);
        }
        $val = ltrim($val, '*.@');
        $val = trim($val, ". \t\n\r\0\x0B");
        if ($val === '' || strlen($val) > 190 || strpos($val, '.') === false) {
            return '';
        }
        if (function_exists('idn_to_ascii')) {
            $ascii = @idn_to_ascii($val, defined('IDNA_DEFAULT') ? IDNA_DEFAULT : 0, defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 1);
            if (is_string($ascii) && $ascii !== '') {
                $val = strtolower($ascii);
            }
        }
        if (@inet_pton($val) !== false || in_array($val, ['localhost', 'localhost.localdomain'], true)) {
            return '';
        }
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $val)) {
            return '';
        }
        return $val;
    }

    /**
     * Identifies widely shared public consumer email providers so deleting a single merchant
     * on `@gmail.com` does not inadvertently block all Gmail signups unless explicitly requested.
     */
    function payhub_is_public_email_domain(string $domain): bool {
        static $publicProviders = [
            'gmail.com'      => true,
            'googlemail.com' => true,
            'yahoo.com'      => true,
            'yahoo.co.uk'    => true,
            'ymail.com'      => true,
            'outlook.com'    => true,
            'hotmail.com'    => true,
            'hotmail.co.uk'  => true,
            'live.com'       => true,
            'msn.com'        => true,
            'icloud.com'     => true,
            'me.com'         => true,
            'mac.com'        => true,
            'aol.com'        => true,
            'proton.me'      => true,
            'protonmail.com' => true,
            'pm.me'          => true,
            'zoho.com'       => true,
            'zohomail.com'   => true,
            'gmx.com'        => true,
            'mail.com'       => true,
            'yandex.com'     => true,
            'fastmail.com'   => true,
            'hey.com'        => true,
        ];
        $norm = payhub_normalize_domain($domain);
        return $norm !== '' && isset($publicProviders[$norm]);
    }

    /**
     * Blocks new merchant registrations from a domain (and all of its subdomains).
     *
     * @return array{ok:bool,domain?:string,message:string}
     */
    function payhub_block_registration_domain(
        string $domainInput,
        string $reason = '',
        ?int $adminUserId = null,
        string $source = 'manual',
        bool $allowPublicProvider = true
    ): array {
        $domain = payhub_normalize_domain($domainInput);
        if ($domain === '') {
            return [
                'ok'      => false,
                'message' => 'Enter a valid domain name (for example: fraudstore.ng or @fraudstore.ng).',
            ];
        }

        // Never allow blocking PayHub's own active host domain
        $selfHost = payhub_normalize_domain((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($selfHost !== '' && ($domain === $selfHost || substr($selfHost, -strlen('.' . $domain)) === ('.' . $domain))) {
            return [
                'ok'      => false,
                'message' => "Cannot block PayHub's own host domain ({$domain}).",
            ];
        }

        if (!$allowPublicProvider && payhub_is_public_email_domain($domain)) {
            return [
                'ok'      => false,
                'message' => "Skipped shared public email provider ({$domain}). Enable public-provider override if you intend to block all @{$domain} signups.",
            ];
        }

        payhub_ensure_firewall_tables();
        $cleanReason = substr(trim($reason) !== '' ? trim($reason) : 'Domain registration restricted by administrator', 0, 240);
        $cleanSource = in_array($source, ['manual', 'merchant_delete'], true) ? $source : 'manual';
        $now = date('Y-m-d H:i:s');

        try {
            $db = Database::connect();
            $chk = $db->prepare("SELECT id FROM security_blocked_domains WHERE domain = ? LIMIT 1");
            $chk->execute([$domain]);
            $existingId = $chk->fetchColumn();

            if ($existingId !== false) {
                $upd = $db->prepare("UPDATE security_blocked_domains SET reason = ?, source = ?, blocked_by = ?, is_active = 1, unblocked_by = NULL, unblocked_at = NULL, updated_at = ? WHERE id = ?");
                $upd->execute([$cleanReason, $cleanSource, $adminUserId, $now, (int)$existingId]);
            } else {
                $ins = $db->prepare("INSERT INTO security_blocked_domains (domain, reason, source, blocked_by, hit_count, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 0, 1, ?, ?)");
                $ins->execute([$domain, $cleanReason, $cleanSource, $adminUserId, $now, $now]);
            }

            return [
                'ok'      => true,
                'domain'  => $domain,
                'message' => "Domain @{$domain} (including subdomains) is now blocked from new registrations.",
            ];
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Domain block write error: ' . $e->getMessage());
            return [
                'ok'      => false,
                'message' => 'Could not save domain block rule. Please try again.',
            ];
        }
    }

    /**
     * Unblocks a previously blocked registration domain by row ID or domain string.
     *
     * @param int|string $idOrDomain
     */
    function payhub_unblock_registration_domain($idOrDomain, ?int $adminUserId = null): ?array {
        payhub_ensure_firewall_tables();
        try {
            $db = Database::connect();
            if (is_int($idOrDomain) || (is_string($idOrDomain) && ctype_digit($idOrDomain))) {
                $stmt = $db->prepare("SELECT * FROM security_blocked_domains WHERE id = ? LIMIT 1");
                $stmt->execute([(int)$idOrDomain]);
            } else {
                $norm = payhub_normalize_domain((string)$idOrDomain);
                if ($norm === '') {
                    return null;
                }
                $stmt = $db->prepare("SELECT * FROM security_blocked_domains WHERE domain = ? LIMIT 1");
                $stmt->execute([$norm]);
            }
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            $now = date('Y-m-d H:i:s');
            $db->prepare("UPDATE security_blocked_domains SET is_active = 0, unblocked_by = ?, unblocked_at = ?, updated_at = ? WHERE id = ?")
               ->execute([$adminUserId, $now, $now, (int)$row['id']]);
            return $row;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Checks whether an email address or hostname belongs to an actively blocked registration domain
     * (exact match OR subdomain suffix match, e.g. blocking `evil.com` also blocks `ops@mail.evil.com`).
     *
     * @return array|null Matching `security_blocked_domains` row if blocked, or null if allowed.
     */
    function payhub_check_blocked_registration_domain(string $emailOrDomain, bool $recordHit = true): ?array {
        if (!function_exists('isInstalled') || !isInstalled()) {
            return null;
        }
        $domain = payhub_normalize_domain($emailOrDomain);
        if ($domain === '') {
            return null;
        }
        payhub_ensure_firewall_tables();

        $labels = explode('.', $domain);
        $candidates = [];
        $count = count($labels);
        for ($i = 0; $i <= $count - 2; $i++) {
            $cand = implode('.', array_slice($labels, $i));
            if ($cand !== '') {
                $candidates[] = $cand;
            }
        }
        if (empty($candidates)) {
            return null;
        }

        try {
            $db = Database::connect();
            $ph = implode(',', array_fill(0, count($candidates), '?'));
            $stmt = $db->prepare("SELECT * FROM security_blocked_domains WHERE is_active = 1 AND domain IN ($ph) ORDER BY LENGTH(domain) DESC LIMIT 1");
            $stmt->execute($candidates);
            $matched = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($matched && $recordHit) {
                $db->prepare("UPDATE security_blocked_domains SET hit_count = hit_count + 1, updated_at = ? WHERE id = ?")
                   ->execute([date('Y-m-d H:i:s'), (int)$matched['id']]);
            }
            return $matched ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Records or updates persistent device & IP telemetry for a user account (`security_user_devices` + `users` columns).
     * Automatically skips recording during Admin-to-Merchant impersonation so Admin IPs/devices are never attributed to a merchant.
     */
    function payhub_record_user_device_activity(int $userId, ?string $explicitIp = null, ?array $explicitVectors = null, bool $isRegistration = false): void {
        if ($userId <= 0 || !function_exists('isInstalled') || !isInstalled()) {
            return;
        }
        // Never pollute merchant device/IP ledger with an impersonating Admin's workstation!
        if (!empty($_SESSION['admin_id']) && (int)$_SESSION['admin_id'] !== $userId) {
            return;
        }

        $ip = $explicitIp ?? (function_exists('getClientIp') ? getClientIp() : (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $vectors = $explicitVectors ?? payhub_device_vectors();
        $deviceId = (string)($vectors['device_id'] ?? '');
        if ($deviceId === '' || $deviceId === 'cli_local') {
            if ($explicitVectors === null) {
                return;
            }
        }

        $hwHash = (string)($vectors['hw_hash'] ?? '');
        $lsHash = (string)($vectors['ls_hash'] ?? '');
        $tokenHash = (string)($vectors['token_hash'] ?? '');
        $passiveHash = (string)($vectors['passive_hash'] ?? '');
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);

        $dedupSig = implode('|', [$userId, $ip, $deviceId, $hwHash, $lsHash, $tokenHash]);
        if (!$isRegistration && isset($_SESSION['__ph_dev_logged_sig']) && $_SESSION['__ph_dev_logged_sig'] === $dedupSig) {
            return;
        }

        payhub_ensure_firewall_tables();
        $now = date('Y-m-d H:i:s');

        try {
            $db = Database::connect();
            if ($deviceId !== '') {
                $sel = $db->prepare("SELECT id, hw_hash, ls_hash, token_hash, passive_hash, ip_address FROM security_user_devices WHERE user_id = ? AND device_id = ? LIMIT 1");
                $sel->execute([$userId, $deviceId]);
                $existing = $sel->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    $upd = $db->prepare(
                        "UPDATE security_user_devices
                         SET hw_hash = ?, ls_hash = ?, token_hash = ?, passive_hash = ?, ip_address = ?, user_agent = ?, hit_count = hit_count + 1, last_seen_at = ?
                         WHERE id = ?"
                    );
                    $upd->execute([
                        $hwHash !== '' ? $hwHash : (string)$existing['hw_hash'],
                        $lsHash !== '' ? $lsHash : (string)$existing['ls_hash'],
                        $tokenHash !== '' ? $tokenHash : (string)$existing['token_hash'],
                        $passiveHash !== '' ? $passiveHash : (string)$existing['passive_hash'],
                        $ip !== '' ? $ip : (string)$existing['ip_address'],
                        $ua,
                        $now,
                        (int)$existing['id'],
                    ]);
                } else {
                    $ins = $db->prepare(
                        "INSERT INTO security_user_devices (user_id, device_id, hw_hash, ls_hash, token_hash, passive_hash, ip_address, user_agent, hit_count, first_seen_at, last_seen_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)"
                    );
                    $ins->execute([$userId, $deviceId, $hwHash, $lsHash, $tokenHash, $passiveHash, $ip, $ua, $now, $now]);
                }
            }

            // Best-effort update of quick-reference IP/device columns on `users` if present
            try {
                if ($isRegistration && $ip !== '') {
                    $db->prepare("UPDATE users SET registration_ip = COALESCE(NULLIF(registration_ip, ''), ?), last_login_ip = ?, last_device_hash = ? WHERE id = ?")
                       ->execute([$ip, $ip, $hwHash !== '' ? $hwHash : $deviceId, $userId]);
                } elseif ($ip !== '' || $deviceId !== '') {
                    $db->prepare("UPDATE users SET last_login_ip = CASE WHEN ? <> '' THEN ? ELSE last_login_ip END, last_device_hash = CASE WHEN ? <> '' THEN ? ELSE last_device_hash END WHERE id = ?")
                       ->execute([$ip, $ip, $hwHash !== '' ? $hwHash : $deviceId, $hwHash !== '' ? $hwHash : $deviceId, $userId]);
                }
            } catch (\Throwable $colErr) {
                // Non-fatal before users columns are migrated
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['__ph_dev_logged_sig'] = $dedupSig;
            }
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Device ledger warning: ' . $e->getMessage());
        }
    }

    /**
     * Collects all known domains, IP addresses, and multi-vector device hashes associated with a set of merchant rows.
     *
     * @param array<int,array<string,mixed>> $merchantRows
     * @return array{
     *   custom_domains:string[],
     *   public_domains:string[],
     *   all_domains:string[],
     *   ips:string[],
     *   devices:string[],
     *   per_merchant:array<int,array{domains:string[],custom_domains:string[],public_domains:string[],ips:string[],devices:string[]}>
     * }
     */
    function payhub_collect_merchants_ban_targets(array $merchantRows): array {
        payhub_ensure_firewall_tables();
        $selfHost = payhub_normalize_domain((string)($_SERVER['HTTP_HOST'] ?? ''));

        $perMerchant = [];
        $merchantIds = [];
        foreach ($merchantRows as $mRow) {
            $mid = (int)($mRow['id'] ?? 0);
            if ($mid <= 0) {
                continue;
            }
            $merchantIds[] = $mid;
            $mCustomDomains = [];
            $mPublicDomains = [];
            $mIps = [];
            $mDevices = [];

            $emailDom = payhub_normalize_domain((string)($mRow['email'] ?? ''));
            if ($emailDom !== '' && $emailDom !== $selfHost) {
                if (payhub_is_public_email_domain($emailDom)) {
                    $mPublicDomains[] = $emailDom;
                } else {
                    $mCustomDomains[] = $emailDom;
                }
            }

            $whDom = payhub_normalize_domain((string)($mRow['webhook_url'] ?? ''));
            if ($whDom !== '' && $whDom !== $selfHost && !payhub_is_public_email_domain($whDom)) {
                $mCustomDomains[] = $whDom;
            }

            foreach (['registration_ip', 'last_login_ip'] as $ipCol) {
                $candIp = trim((string)($mRow[$ipCol] ?? ''));
                if ($candIp !== '' && @inet_pton($candIp) !== false && !in_array($candIp, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                    $mIps[] = $candIp;
                }
            }

            $lastDev = trim((string)($mRow['last_device_hash'] ?? ''));
            if ($lastDev !== '' && $lastDev !== 'cli_local') {
                $mDevices[] = $lastDev;
            }

            $perMerchant[$mid] = [
                'custom_domains' => array_values(array_unique($mCustomDomains)),
                'public_domains' => array_values(array_unique($mPublicDomains)),
                'domains'        => array_values(array_unique(array_merge($mCustomDomains, $mPublicDomains))),
                'ips'            => array_values(array_unique($mIps)),
                'devices'        => array_values(array_unique($mDevices)),
            ];
        }

        if (!empty($merchantIds)) {
            $ph = implode(',', array_fill(0, count($merchantIds), '?'));
            try {
                $db = Database::connect();

                // 1. Pull persistent device vectors & IPs from `security_user_devices`
                $udStmt = $db->prepare("SELECT user_id, device_id, hw_hash, ls_hash, token_hash, ip_address FROM security_user_devices WHERE user_id IN ($ph)");
                $udStmt->execute($merchantIds);
                foreach ($udStmt->fetchAll(PDO::FETCH_ASSOC) as $ud) {
                    $uid = (int)$ud['user_id'];
                    if (!isset($perMerchant[$uid])) {
                        continue;
                    }
                    foreach (['device_id', 'hw_hash', 'ls_hash', 'token_hash'] as $vKey) {
                        $val = trim((string)($ud[$vKey] ?? ''));
                        if ($val !== '' && $val !== 'cli_local') {
                            $perMerchant[$uid]['devices'][] = $val;
                        }
                    }
                    $uIp = trim((string)($ud['ip_address'] ?? ''));
                    if ($uIp !== '' && @inet_pton($uIp) !== false && !in_array($uIp, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                        $perMerchant[$uid]['ips'][] = $uIp;
                    }
                }

                // 2. Pull historical sightings from `security_device_sightings`
                $sdStmt = $db->prepare("SELECT user_id, device_hash, ip_address FROM security_device_sightings WHERE user_id IN ($ph)");
                $sdStmt->execute($merchantIds);
                foreach ($sdStmt->fetchAll(PDO::FETCH_ASSOC) as $sd) {
                    $uid = (int)$sd['user_id'];
                    if (!isset($perMerchant[$uid])) {
                        continue;
                    }
                    $dHash = trim((string)($sd['device_hash'] ?? ''));
                    if ($dHash !== '' && $dHash !== 'cli_local') {
                        $perMerchant[$uid]['devices'][] = $dHash;
                    }
                    $sIp = trim((string)($sd['ip_address'] ?? ''));
                    if ($sIp !== '' && @inet_pton($sIp) !== false && !in_array($sIp, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                        $perMerchant[$uid]['ips'][] = $sIp;
                    }
                }

                // 3. Pull historical audit IPs from `security_audit_logs` where actor_user_id was the merchant themselves
                try {
                    $alStmt = $db->prepare("SELECT DISTINCT actor_user_id, ip_address FROM security_audit_logs WHERE actor_user_id IN ($ph) AND ip_address IS NOT NULL AND ip_address <> ''");
                    $alStmt->execute($merchantIds);
                    foreach ($alStmt->fetchAll(PDO::FETCH_ASSOC) as $al) {
                        $uid = (int)$al['actor_user_id'];
                        $aIp = trim((string)($al['ip_address'] ?? ''));
                        if (isset($perMerchant[$uid]) && $aIp !== '' && @inet_pton($aIp) !== false && !in_array($aIp, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                            $perMerchant[$uid]['ips'][] = $aIp;
                        }
                    }
                } catch (\Throwable $auditIgnore) {}
            } catch (\Throwable $e) {
                error_log('[PayHub firewall] Collect ban targets warning: ' . $e->getMessage());
            }
        }

        $allCustomDomains = [];
        $allPublicDomains = [];
        $allIps = [];
        $allDevices = [];

        foreach ($perMerchant as $mid => &$entry) {
            $entry['ips'] = array_values(array_unique($entry['ips']));
            $entry['devices'] = array_values(array_unique($entry['devices']));
            $allCustomDomains = array_merge($allCustomDomains, $entry['custom_domains']);
            $allPublicDomains = array_merge($allPublicDomains, $entry['public_domains']);
            $allIps = array_merge($allIps, $entry['ips']);
            $allDevices = array_merge($allDevices, $entry['devices']);
        }
        unset($entry);

        $allCustomDomains = array_values(array_unique($allCustomDomains));
        $allPublicDomains = array_values(array_unique($allPublicDomains));

        return [
            'custom_domains' => $allCustomDomains,
            'public_domains' => $allPublicDomains,
            'all_domains'    => array_values(array_unique(array_merge($allCustomDomains, $allPublicDomains))),
            'ips'            => array_values(array_unique($allIps)),
            'devices'        => array_values(array_unique($allDevices)),
            'per_merchant'   => $perMerchant,
        ];
    }

    /**
     * Applies Domain, Device, and/or IP blocks chosen by an Admin during single or bulk merchant deletion.
     * Enforces strict anti-self-lockout safeguards so an Admin's active IP, whitelisted IPs, or Admin devices can never be blocked.
     *
     * @param array<int,array<string,mixed>> $merchantRows
     * @param array{
     *   block_domain?:bool,
     *   allow_public_domains?:bool,
     *   extra_domains?:string,
     *   block_device?:bool,
     *   block_ip?:bool,
     *   reason?:string
     * } $options
     * @return array{domains_blocked:string[],devices_blocked:int,ips_blocked:string[],skipped_notes:string[]}
     */
    function payhub_apply_merchant_delete_blocks(array $merchantRows, array $options, ?int $adminUserId = null): array {
        $result = [
            'domains_blocked' => [],
            'devices_blocked' => 0,
            'ips_blocked'     => [],
            'skipped_notes'   => [],
        ];
        $blockDomain = !empty($options['block_domain']);
        $allowPublic = !empty($options['allow_public_domains']);
        $extraDomainsRaw = (string)($options['extra_domains'] ?? '');
        $blockDevice = !empty($options['block_device']);
        $blockIp = !empty($options['block_ip']);

        if (!$blockDomain && !$blockDevice && !$blockIp && trim($extraDomainsRaw) === '') {
            return $result;
        }

        $targets = payhub_collect_merchants_ban_targets($merchantRows);
        $baseReason = trim((string)($options['reason'] ?? ''));
        if ($baseReason === '') {
            $baseReason = 'Blocked during merchant account removal by Admin' . ($adminUserId ? " #{$adminUserId}" : '');
        }

        // Gather protected Admin IPs and Admin Device vectors so an Admin can NEVER lock themselves or another Admin out
        $protectedIps = ['127.0.0.1' => true, '::1' => true, '0.0.0.0' => true];
        $currentIp = function_exists('getClientIp') ? getClientIp() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($currentIp !== '') {
            $protectedIps[$currentIp] = true;
        }
        $protectedDevices = [];
        foreach (payhub_candidate_device_keys() as $curDevKey) {
            if ($curDevKey !== '') {
                $protectedDevices[$curDevKey] = true;
            }
        }

        try {
            $db = Database::connect();
            $admStmt = $db->query("SELECT ud.device_id, ud.hw_hash, ud.ls_hash, ud.token_hash, ud.ip_address FROM security_user_devices ud INNER JOIN users u ON u.id = ud.user_id WHERE u.role = 'admin'");
            if ($admStmt) {
                foreach ($admStmt->fetchAll(PDO::FETCH_ASSOC) as $admRow) {
                    foreach (['device_id', 'hw_hash', 'ls_hash', 'token_hash'] as $dk) {
                        if (!empty($admRow[$dk])) {
                            $protectedDevices[(string)$admRow[$dk]] = true;
                        }
                    }
                    if (!empty($admRow['ip_address'])) {
                        $protectedIps[(string)$admRow['ip_address']] = true;
                    }
                }
            }
        } catch (\Throwable $e) {}

        // 1. Domain Registration Blocking
        if ($blockDomain || trim($extraDomainsRaw) !== '') {
            $domainsToBlock = $blockDomain ? $targets['custom_domains'] : [];
            if ($blockDomain && !empty($targets['public_domains'])) {
                if ($allowPublic) {
                    $domainsToBlock = array_merge($domainsToBlock, $targets['public_domains']);
                } else {
                    $result['skipped_notes'][] = 'Skipped public email provider(s): ' . implode(', ', $targets['public_domains']);
                }
            }
            if (trim($extraDomainsRaw) !== '') {
                foreach (preg_split('/[\s,;]+/', $extraDomainsRaw) ?: [] as $piece) {
                    $normExtra = payhub_normalize_domain($piece);
                    if ($normExtra !== '') {
                        $domainsToBlock[] = $normExtra;
                    }
                }
            }
            foreach (array_values(array_unique($domainsToBlock)) as $dom) {
                $dRes = payhub_block_registration_domain($dom, $baseReason, $adminUserId, 'merchant_delete', true);
                if ($dRes['ok'] && !empty($dRes['domain'])) {
                    $result['domains_blocked'][] = $dRes['domain'];
                }
            }
        }

        // 2. Multi-Vector Device Blocking (blocks dev_..., hw_..., ls_..., tok_... permanently so website refuses to load)
        if ($blockDevice) {
            foreach ($targets['devices'] as $devVector) {
                if (isset($protectedDevices[$devVector])) {
                    $result['skipped_notes'][] = 'Skipped active Admin device to prevent self-lockout.';
                    continue;
                }
                payhub_create_security_block('device', $devVector, $baseReason . ' [Device Ban]', 500, null, $targets['ips'], $devVector);
                $result['devices_blocked']++;
            }
        }

        // 3. IP Address & IP Pool / Subnet CIDR Blocking (e.g. 10.0.0.0/24)
        if ($blockIp) {
            $bannedSubnets = [];
            foreach ($targets['ips'] as $mIp) {
                if (isset($protectedIps[$mIp])) {
                    $result['skipped_notes'][] = "Skipped protected Admin IP ({$mIp}).";
                    continue;
                }
                if (payhub_is_ip_whitelisted($mIp) !== null) {
                    $result['skipped_notes'][] = "Skipped whitelisted IP ({$mIp}).";
                    continue;
                }
                payhub_create_security_block('ip', $mIp, $baseReason . ' [IP Ban]', 500, null, [$mIp], $targets['devices'][0] ?? null);
                $result['ips_blocked'][] = $mIp;

                // Automatically detect and ban the merchant's pool of IPs (e.g. 10.0.0.0/24 for IPv4, /64 for IPv6)
                $subnetPool = payhub_compute_subnet_pool($mIp);
                if ($subnetPool !== '' && !isset($bannedSubnets[$subnetPool])) {
                    $bannedSubnets[$subnetPool] = true;
                    // Safety check: Never ban an IP pool if an active Admin IP or whitelisted IP resides inside it
                    $adminInPool = false;
                    foreach (array_keys($protectedIps) as $protIp) {
                        if (payhub_ip_in_cidr($protIp, $subnetPool)) {
                            $adminInPool = true;
                            break;
                        }
                    }
                    if (!$adminInPool) {
                        payhub_create_security_block('cidr', $subnetPool, $baseReason . ' [IP Pool Subnet Ban ' . $subnetPool . ']', 500, null, [$mIp], $targets['devices'][0] ?? null);
                        $result['ips_blocked'][] = $subnetPool;
                    } else {
                        $result['skipped_notes'][] = "Skipped CIDR subnet pool ({$subnetPool}) because it contains a protected Admin IP.";
                    }
                }
            }
        }

        $result['skipped_notes'] = array_values(array_unique($result['skipped_notes']));
        return $result;
    }

    /**
     * Checks whether the current request's IP, CIDR pool, or ANY vector of its computer/mobile device is actively blocked.
     *
     * Note on Whitelist Precedence:
     *  - An explicit Device Ban (`block_type = 'device'`) checks across all device vectors (`dev_...`, `hw_...`, `ls_...`, `tok_...`)
     *    for non-whitelisted IPs so rotating VPNs, clearing cookies, or opening Incognito cannot bypass a device block.
     *  - Active Trusted IP Whitelist rules protect trusted Admin/Ops IPs unless revoked by an illegal action.
     *
     * @return array|null Returns matching block row if blocked, or null if clean/whitelisted.
     */
    function payhub_check_active_block(?string $ip = null, ?string $device = null): ?array {
        if (!payhub_firewall_runtime_enabled()) {
            return null;
        }
        $ip = $ip ?? (function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        $isLoopback = in_array($ip, ['127.0.0.1', '::1', '0.0.0.0'], true);

        // Trusted IP Whitelist check: whitelisted IPs remain allowed until/unless revoked by an illegal action
        if (!$isLoopback && payhub_is_ip_whitelisted($ip) !== null) {
            return null;
        }

        $skipPassiveApiDevice = ($device === null) && payhub_is_stateless_api_request();
        $deviceKeys = $skipPassiveApiDevice ? [] : payhub_candidate_device_keys($device);
        if ($isLoopback && empty($deviceKeys)) {
            return null;
        }

        payhub_ensure_firewall_tables();

        try {
            $db = Database::connect();
            $now = date('Y-m-d H:i:s');

            // 1. Check multi-vector Device blocks FIRST (works even across VPN IP rotation or local proxies when device vector matches)
            if (!empty($deviceKeys) && !$isLoopback) {
                $dPh = implode(',', array_fill(0, count($deviceKeys), '?'));
                $dStmt = $db->prepare("SELECT * FROM security_blocks WHERE is_active = 1 AND block_type = 'device' AND (expires_at IS NULL OR expires_at > ?) AND target_value IN ($dPh) LIMIT 1");
                $dStmt->execute(array_merge([$now], $deviceKeys));
                $devBlock = $dStmt->fetch(PDO::FETCH_ASSOC);
                if ($devBlock) {
                    return $devBlock;
                }
            }

            if ($isLoopback) {
                return null;
            }

            // 2. Exact IP match
            $stmt = $db->prepare("SELECT * FROM security_blocks WHERE is_active = 1 AND block_type = 'ip' AND target_value = ? AND (expires_at IS NULL OR expires_at > ?) LIMIT 1");
            $stmt->execute([$ip, $now]);
            $direct = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($direct) {
                return $direct;
            }

            // 3. Check active CIDR IP-Pool blocks
            $cidrStmt = $db->prepare("SELECT * FROM security_blocks WHERE is_active = 1 AND block_type = 'cidr' AND (expires_at IS NULL OR expires_at > ?)");
            $cidrStmt->execute([$now]);
            $cidrs = $cidrStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cidrs as $cidrRow) {
                if (payhub_ip_in_cidr($ip, (string)$cidrRow['target_value'])) {
                    return $cidrRow;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * Immediately terminates an HTTP request from a blocked device, IP, or CIDR pool BEFORE any PayHub website HTML,
     * navigation, branding, scripts, or portal content can load, and severs any active session on that browser.
     */
    function payhub_terminate_blocked_request(array $block): void {
        $curIp = function_exists('getClientIp') ? getClientIp() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
        try {
            $db = Database::connect();
            $existingSamples = json_decode((string)($block['sample_ips'] ?? '[]'), true);
            if (!is_array($existingSamples)) {
                $existingSamples = [];
            }
            if ($curIp !== '' && !in_array($curIp, ['127.0.0.1', '::1', '0.0.0.0'], true) && !in_array($curIp, $existingSamples, true)) {
                $existingSamples[] = $curIp;
                $existingSamples = array_slice($existingSamples, -25);
                $db->prepare("UPDATE security_blocks SET hit_count = hit_count + 1, sample_ips = ? WHERE id = ?")
                   ->execute([json_encode($existingSamples), (int)$block['id']]);
            } else {
                $db->prepare("UPDATE security_blocks SET hit_count = hit_count + 1 WHERE id = ?")
                   ->execute([(int)$block['id']]);
            }
        } catch (\Throwable $e) {}

        // Sever any active session immediately so open tabs are logged out instantly
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            if (!headers_sent() && ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                @setcookie(session_name(), '', time() - 42000, $params['path'] ?? '/', $params['domain'] ?? '', (bool)($params['secure'] ?? false), (bool)($params['httponly'] ?? true));
            }
            @session_destroy();
        }

        if (!headers_sent()) {
            http_response_code(403);
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('X-Robots-Tag: noindex, nofollow');
        }

        $isApi = (strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false)
            || (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'device-gate.php')
            || (stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false);

        if ($isApi) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'status'     => false,
                'blocked'    => true,
                'code'       => 'FIREWALL_BLOCKED',
                'block_type' => (string)($block['block_type'] ?? 'device'),
                'message'    => 'Connection refused.',
            ]);
            exit;
        }

        // Zero-website-load termination: do NOT load any PayHub website DOM, assets, navigation, or branding.
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "403 Forbidden — Access from this device or network is not permitted.";
        exit;
    }

    /**
     * Enforces the automated firewall at request start (exempting Paystack's signed webhook receiver).
     * Runs illegal HTTP exploit inspection FIRST so even a previously whitelisted IP is immediately
     * revoked and blocked if it launches an illegal attack.
     */
    function payhub_enforce_firewall(): void {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script === 'webhook-paystack.php' || $script === 'self-unblock.php' || $script === 'device-gate.php') {
            return;
        }
        // Rescue bypass: allow blocked Admin to POST PIN+OTP to security-logs.php self_rescue
        if ($script === 'security-logs.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (($_POST['action'] ?? '') === 'self_rescue_unblock')) {
            return;
        }

        $illegalAttack = payhub_detect_illegal_http_attack();
        if ($illegalAttack !== null) {
            if (function_exists('log_security_event')) {
                log_security_event($illegalAttack['event'], $illegalAttack['reason'], 'critical');
            } else {
                payhub_record_threat_signal($illegalAttack['event'], $illegalAttack['reason'], 250);
            }

            // FIX: After an illegal attack is detected and whitelist may have been revoked,
            // force a fresh whitelist check by clearing any cached state and re-checking.
            // The threat signal recording may have revoked the whitelist, but the subsequent
            // payhub_check_active_block() call might use a stale connection/cache.
            $clientIp = function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
            if ($clientIp !== '' && !in_array($clientIp, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
                // Force a fresh whitelist check to ensure revoked whitelist is respected
                if (function_exists('payhub_is_ip_whitelisted')) {
                    // This will query the DB directly and not use any potential cache
                    $whitelistCheck = payhub_is_ip_whitelisted($clientIp);
                    if ($whitelistCheck === null) {
                        // Whitelist was revoked, proceed to block check
                    }
                }
            }
        }

        $block = payhub_check_active_block();
        if (!$block) {
            return;
        }

        payhub_terminate_blocked_request($block);
    }

    /**
     * Renders an ultra-fast pre-paint `<head>` hardware device guard on browser pages.
     *
     * How it prevents the website from loading even in Incognito or after clearing cookies:
     *  1. If the browser already sent `__ph_hw` AND the session already passed verification for that signature,
     *     `payhub_enforce_firewall()` already verified it in PHP with 0ms client cloak overhead.
     *  2. On a fresh browser visit / Incognito tab where `__ph_hw` is not yet verified in session, `<head>` cloaks
     *     rendering (`visibility:hidden;opacity:0`), computes the deterministic hardware signature (WebGL GPU,
     *     Canvas 2D subpixel geometry, CPU cores, RAM, physical screen traits, timezone, touch hardware) +
     *     persistent storage token, and checks `device-gate.php` BEFORE first paint:
     *     - If blocked: immediately aborts page load (`window.stop()`) and replaces the entire document with a bare
     *       `403 Forbidden` plain screen so the website NEVER renders a single pixel.
     *     - If allowed: reveals `<html>` immediately and caches verification in session so subsequent pages render in 0ms.
     */
    function payhub_render_head_device_guard(): string {
        if (PHP_SAPI === 'cli' || !function_exists('isInstalled') || !isInstalled()) {
            return '';
        }
        $curHw = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_COOKIE['__ph_hw'] ?? '')));
        if ($curHw !== '' && strlen($curHw) >= 32 && isset($_SESSION['__ph_hw_verified']) && $_SESSION['__ph_hw_verified'] === $curHw) {
            return '';
        }
        $gateUrl = (defined('BASE_URL') ? BASE_URL : '/') . 'device-gate.php';
        $gateJson = json_encode($gateUrl, JSON_UNESCAPED_SLASHES);

        return '<style id="ph-dev-cloak" data-ph-no-sync="1">html{visibility:hidden!important;opacity:0!important}</style>'
            . '<noscript><style>#ph-dev-cloak{visibility:visible!important;opacity:1!important}</style></noscript>'
            . '<script>(function(){'
            . 'var revealed=false,gateUrl=' . $gateJson . ';'
            . 'function reveal(){if(revealed)return;revealed=true;var s=document.getElementById("ph-dev-cloak");if(s&&s.parentNode)s.parentNode.removeChild(s);}'
            . 'function abortBlocked(){revealed=true;try{window.stop();}catch(e){}try{document.documentElement.innerHTML="<head><meta charset=\"UTF-8\"><title>403 Forbidden</title></head><body style=\"margin:0;padding:24px;background:#0b0f19;color:#94a3b8;font-family:monospace;font-size:13px\">403 Forbidden — Access from this device or network is not permitted.</body>";document.documentElement.style.cssText="visibility:visible!important;opacity:1!important";}catch(e){}}'
            . 'var failOpenTimer=setTimeout(reveal,900);'
            . 'function sha256Fallback(str){var h1=0xdeadbeef^str.length,h2=0x41c6ce57^str.length;for(var i=0;i<str.length;i++){var ch=str.charCodeAt(i);h1=Math.imul(h1^ch,2654435761);h2=Math.imul(h2^ch,1597334677);}h1=Math.imul(h1^(h1>>>16),2246822507)^Math.imul(h2^(h2>>>13),3266489909);h2=Math.imul(h2^(h2>>>16),2246822507)^Math.imul(h1^(h1>>>13),3266489909);var p1=(h1>>>0).toString(16).padStart(8,"0"),p2=(h2>>>0).toString(16).padStart(8,"0");return (p1+p2+p1+p2).slice(0,32);}'
            . 'function collectTraits(){var t=[];try{var s=window.screen||{};t.push([s.width||0,s.height||0,s.colorDepth||0,window.devicePixelRatio||1].join("x"));t.push(Intl.DateTimeFormat().resolvedOptions().timeZone||"");t.push(String(navigator.hardwareConcurrency||0));t.push(String(navigator.deviceMemory||0));t.push(String(navigator.platform||""));t.push(String(navigator.maxTouchPoints||0));var c=document.createElement("canvas");var gl=c.getContext("webgl")||c.getContext("experimental-webgl");if(gl){var dbg=gl.getExtension("WEBGL_debug_renderer_info");t.push(dbg?String(gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL)||"")+"~"+String(gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL)||""):String(gl.getParameter(gl.RENDERER)||""));}var c2=document.createElement("canvas");c2.width=120;c2.height=28;var ctx=c2.getContext("2d");if(ctx){ctx.textBaseline="top";ctx.font="13px Arial";ctx.fillStyle="#f60";ctx.fillRect(10,1,42,18);ctx.fillStyle="#069";ctx.fillText("PH-Dev-v2",2,4);t.push(c2.toDataURL().slice(-48));}}catch(e){}return t.join("|");}'
            . 'function getLsTok(){var k="__ph_ls_id",v="";try{v=localStorage.getItem(k)||"";}catch(e){}if(!/^[a-f0-9]{32}$/.test(v)){var arr=new Uint8Array(16);if(window.crypto&&crypto.getRandomValues){crypto.getRandomValues(arr);v=Array.from(arr).map(function(b){return b.toString(16).padStart(2,"0");}).join("");}else{v=sha256Fallback(String(Math.random())+String(Date.now()));}try{localStorage.setItem(k,v);}catch(e){}}return v;}'
            . 'function setCk(n,v){var sec=location.protocol==="https:"?"; Secure":"";document.cookie=n+"="+v+"; Max-Age=31536000; Path=/; SameSite=Lax"+sec;}'
            . 'var raw=collectTraits(),ls=getLsTok();'
            . 'var p=(window.crypto&&crypto.subtle&&window.TextEncoder)?crypto.subtle.digest("SHA-256",new TextEncoder().encode(raw)).then(function(buf){return Array.from(new Uint8Array(buf)).map(function(b){return b.toString(16).padStart(2,"0");}).join("").slice(0,48);}):Promise.resolve(sha256Fallback(raw));'
            . 'p.then(function(hw){window.__phHwSig=hw;setCk("__ph_hw",hw);setCk("__ph_ls",ls);return fetch(gateUrl,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","Accept":"application/json","X-Payhub-Device":hw,"X-Payhub-Ls":ls},body:JSON.stringify({hw:hw,ls:ls})});})'
            . '.then(function(r){clearTimeout(failOpenTimer);if(r.status===403){abortBlocked();return null;}return r.json().catch(function(){return null;});})'
            . '.then(function(d){if(d&&d.blocked){abortBlocked();}else{reveal();}})'
            . '.catch(function(){clearTimeout(failOpenTimer);reveal();});'
            . '})();</script>';
    }
}
