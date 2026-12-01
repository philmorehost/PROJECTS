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
    function payhub_device_fingerprint(): string {
        static $cached = null;
        if ($cached !== null && (!defined('PAYHUB_FIREWALL_FORCE_ENABLE') || !PAYHUB_FIREWALL_FORCE_ENABLE)) {
            return $cached;
        }
        if (PHP_SAPI === 'cli' && (!defined('PAYHUB_FIREWALL_FORCE_ENABLE') || !PAYHUB_FIREWALL_FORCE_ENABLE)) {
            $cached = 'cli_local';
            return $cached;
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

        // Combine with client system traits (when browser cookie is cleared/rotated) so headless or incognito retries still cluster
        $clientHw = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_COOKIE['__ph_hw'] ?? ($_POST['_device_fp'] ?? ($_SERVER['HTTP_X_PAYHUB_DEVICE'] ?? '')))));
        $passiveSig = implode('|', [
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 180),
            substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 64),
            substr((string)($_SERVER['HTTP_SEC_CH_UA'] ?? ''), 0, 120),
            substr((string)($_SERVER['HTTP_SEC_CH_UA_PLATFORM'] ?? ''), 0, 40),
        ]);

        if ($clientHw !== '' && strlen($clientHw) >= 16) {
            $computed = 'dev_' . substr(hash('sha256', $clientHw . '|' . $passiveSig), 0, 32);
        } elseif ($validToken !== '') {
            $computed = 'dev_' . substr(hash('sha256', $validToken), 0, 32);
        } else {
            $computed = 'dev_' . substr(hash('sha256', $passiveSig), 0, 32);
        }
        $cached = $computed;
        return $computed;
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

            // 1. Illegal / Critical exploit (weight >= 100) -> Instant permanent IP + Device block
            if ($weight >= 100) {
                $blockReason = $isIllegal ? ('[ILLEGAL] ' . $reason) : $reason;
                payhub_create_security_block('ip', $ip, $blockReason, $weight, null, [$ip], $device);
                payhub_create_security_block('device', $device, $blockReason . ' (Device Fingerprint)', $weight, null, [$ip], $device);
            } else {
                // 2. Single-IP cumulative risk score >= 100 in 30 minutes -> Auto-block IP
                $ipStmt = $db->prepare("SELECT COALESCE(SUM(risk_weight), 0) FROM security_device_sightings WHERE ip_address = ? AND created_at >= ?");
                $ipStmt->execute([$ip, $windowStart]);
                $ipScore = (int)$ipStmt->fetchColumn();
                if ($ipScore >= 100) {
                    payhub_create_security_block('ip', $ip, "Automated IP block: {$reason} (score {$ipScore})", $ipScore, 86400, [$ip], $device);
                }
            }

            // 3. Computer System Multi-IP Evasion Detection:
            //    Same computer device seen failing/attacking across 2+ distinct IPs within 30 minutes ->
            //    Block the Computer System AND block the non-whitelisted IP Pool(s) it is rotating through!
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
     * Checks whether the current request's IP, CIDR pool, or computer device is actively blocked.
     * Active Trusted IP Whitelist rules take precedence unless revoked by an illegal action.
     *
     * @return array|null Returns matching block row if blocked, or null if clean/whitelisted.
     */
    function payhub_check_active_block(?string $ip = null, ?string $device = null): ?array {
        if (!payhub_firewall_runtime_enabled()) {
            return null;
        }
        $ip = $ip ?? (function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        if (in_array($ip, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
            return null;
        }

        // Trusted IP Whitelist check: whitelisted IPs remain allowed until/unless revoked by an illegal action
        if (payhub_is_ip_whitelisted($ip) !== null) {
            return null;
        }

        $device = $device ?? payhub_device_fingerprint();
        payhub_ensure_firewall_tables();

        try {
            $db = Database::connect();
            $now = date('Y-m-d H:i:s');

            // Fast exact match on IP or Device
            $stmt = $db->prepare("SELECT * FROM security_blocks WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > ?) AND ((block_type = 'ip' AND target_value = ?) OR (block_type = 'device' AND target_value = ?)) LIMIT 1");
            $stmt->execute([$now, $ip, $device]);
            $direct = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($direct) {
                return $direct;
            }

            // Check active CIDR IP-Pool blocks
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
     * Enforces the automated firewall at request start (exempting Paystack's signed webhook receiver).
     * Runs illegal HTTP exploit inspection FIRST so even a previously whitelisted IP is immediately
     * revoked and blocked if it launches an illegal attack.
     */
    function payhub_enforce_firewall(): void {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script === 'webhook-paystack.php') {
            return;
        }

        $illegalAttack = payhub_detect_illegal_http_attack();
        if ($illegalAttack !== null) {
            if (function_exists('log_security_event')) {
                log_security_event($illegalAttack['event'], $illegalAttack['reason'], 'critical');
            } else {
                payhub_record_threat_signal($illegalAttack['event'], $illegalAttack['reason'], 250);
            }
        }

        $block = payhub_check_active_block();
        if (!$block) {
            return;
        }

        try {
            $db = Database::connect();
            $db->prepare("UPDATE security_blocks SET hit_count = hit_count + 1 WHERE id = ?")->execute([(int)$block['id']]);
        } catch (\Throwable $e) {}

        $isApi = (strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false)
            || (stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false);

        http_response_code(403);
        if ($isApi) {
            header('Content-Type: application/json');
            echo json_encode([
                'status' => false,
                'code' => 'FIREWALL_BLOCKED',
                'message' => 'Access blocked by PayHub Automated Security Firewall (Block #' . (int)$block['id'] . '). Contact administrator.',
            ]);
            exit;
        }

        $blockId = (int)$block['id'];
        $blockType = htmlspecialchars(strtoupper((string)$block['block_type']), ENT_QUOTES, 'UTF-8');
        echo "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><meta name='viewport' content='width=device-width,initial-scale=1'><title>Access Blocked - Security Firewall</title><style>body{margin:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:#0f172a;color:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px}.card{max-width:500px;background:#1e293b;border:1px solid #334155;border-radius:24px;padding:36px;text-align:center;box-shadow:0 25px 50px -12px rgba(0,0,0,.5)}.badge{display:inline-block;padding:6px 14px;border-radius:999px;background:rgba(244,63,94,.15);color:#fb7185;font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;margin-bottom:16px}h1{margin:0 0 12px;font-size:24px}p{color:#94a3b8;font-size:14px;line-height:1.6;margin:0 0 20px}.ref{background:#0f172a;border:1px solid #334155;border-radius:12px;padding:12px;font-family:monospace;font-size:12px;color:#cbd5e1}</style></head><body><div class='card'><div class='badge'>Automated Security Firewall</div><h1>Access Restricted</h1><p>This network, IP pool, or computer system has been automatically blocked due to suspicious security activity.</p><div class='ref'>Firewall Reference: FW-{$blockId} ({$blockType})</div></div></body></html>";
        exit;
    }
}
