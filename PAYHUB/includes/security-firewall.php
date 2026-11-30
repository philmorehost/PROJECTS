<?php
/**
 * PayHub Automated Threat Firewall:
 *  - Blocks malicious single IPs
 *  - Identifies computer systems across IP rotations via signed persistent device token + passive/client fingerprint
 *  - Automatically escalates to blocking BOTH the computer device AND the rotating IP pool (/24 IPv4 or /64 IPv6 CIDR)
 *  - Supports Admin Security Monitor inspection and step-up-gated IP / CIDR / Device / User unblocking
 */

require_once __DIR__ . '/crypto-vault.php';

if (!function_exists('payhub_compute_subnet_pool')) {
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
     * Generates and persists an HMAC-signed computer device identifier + passive/client hardware fingerprint hash.
     */
    function payhub_device_fingerprint(): string {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        if (PHP_SAPI === 'cli') {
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

        if ($validToken === '' && !headers_sent()) {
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
            $cached = 'dev_' . substr(hash('sha256', $clientHw . '|' . $passiveSig), 0, 32);
        } elseif ($validToken !== '') {
            $cached = 'dev_' . substr(hash('sha256', $validToken), 0, 32);
        } else {
            $cached = 'dev_' . substr(hash('sha256', $passiveSig), 0, 32);
        }
        return $cached;
    }

    function payhub_ensure_firewall_tables(): void {
        static $ready = false;
        if ($ready || !function_exists('isInstalled') || !isInstalled()) {
            return;
        }
        try {
            $db = Database::connect();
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
            }
            $ready = true;
        } catch (\Throwable $e) {
            error_log('[PayHub firewall] Schema init warning: ' . $e->getMessage());
        }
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
                $upd = $db->prepare("UPDATE security_blocks SET hit_count = hit_count + 1, threat_score = GREATEST(threat_score, ?), reason = ?, sample_ips = ?, expires_at = ?, updated_at = ? WHERE id = ?");
                $upd->execute([$threatScore, substr($reason, 0, 250), json_encode($mergedIps), $newExpires, $now, (int)$existing['id']]);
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
     * Records a suspicious security event and automatically triggers:
     *  1. Immediate IP + Computer Device block on critical exploits (e.g. malware/virus upload, RCE probe)
     *  2. Automated IP block on repeated failures from a single IP
     *  3. Automated Computer Device + CIDR IP-Pool block when a system rotates across multiple IPs or a subnet attacks in parallel
     *  4. Automated User suspension/block when an authenticated session repeatedly fails PIN/2FA step-up
     */
    function payhub_record_threat_signal(string $eventType, string $reason, int $weight = 20, ?int $userId = null): void {
        if (PHP_SAPI === 'cli' || !function_exists('isInstalled') || !isInstalled()) {
            return;
        }
        $ip = function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (in_array($ip, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
            return;
        }

        payhub_ensure_firewall_tables();
        $device = payhub_device_fingerprint();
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

            // 1. Critical attack (weight >= 100, e.g., virus/malware upload or installer takeover attempt) -> Instant IP + Device block
            if ($weight >= 100) {
                payhub_create_security_block('ip', $ip, $reason, $weight, null, [$ip], $device);
                payhub_create_security_block('device', $device, $reason . ' (Device Fingerprint)', $weight, null, [$ip], $device);
            }

            // 2. Single-IP cumulative risk score >= 100 in 30 minutes -> Auto-block IP
            $ipStmt = $db->prepare("SELECT COALESCE(SUM(risk_weight), 0) FROM security_device_sightings WHERE ip_address = ? AND created_at >= ?");
            $ipStmt->execute([$ip, $windowStart]);
            $ipScore = (int)$ipStmt->fetchColumn();
            if ($ipScore >= 100) {
                payhub_create_security_block('ip', $ip, "Automated IP block: {$reason} (score {$ipScore})", $ipScore, 86400, [$ip], $device);
            }

            // 3. Computer System Multi-IP Evasion Detection:
            //    Same computer device seen failing/attacking across 2+ distinct IPs within 30 minutes ->
            //    Block the Computer System AND block the IP Pool(s) it is rotating through!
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
                    payhub_create_security_block('ip', $rotIp, $rotReason, max(120, $devScore), null, $distinctDevIps, $device);
                }
                foreach ($distinctDevPools as $rotPool) {
                    payhub_create_security_block('cidr', $rotPool, 'IP Pool blocked due to multi-IP attack rotation (' . $rotPool . ')', max(130, $devScore), null, $distinctDevIps, $device);
                }
            }

            // 4. Subnet / Proxy-Pool Coordinated Attack Detection (even if cookies/headers are randomized):
            //    3+ distinct attacking IPs in the same /24 (IPv4) or /64 (IPv6) pool within 30 minutes -> Block entire CIDR pool!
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
     * Checks whether the current request's IP, CIDR pool, or computer device is actively blocked.
     *
     * @return array|null Returns matching block row if blocked, or null if clean.
     */
    function payhub_check_active_block(?string $ip = null, ?string $device = null): ?array {
        if (PHP_SAPI === 'cli' || !function_exists('isInstalled') || !isInstalled()) {
            return null;
        }
        $ip = $ip ?? (function_exists('getClientIp') ? getClientIp() : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        if (in_array($ip, ['127.0.0.1', '::1', '0.0.0.0'], true)) {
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
     */
    function payhub_enforce_firewall(): void {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script === 'webhook-paystack.php') {
            return;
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
