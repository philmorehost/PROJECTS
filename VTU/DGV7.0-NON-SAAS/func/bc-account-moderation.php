<?php
/**
 * bc-account-moderation.php — Unified Account Deletion, Permanent Deletion,
 * Email/Website Domain Blocking, and IP Pool (CIDR Subnet) Blocking.
 *
 * Scopes:
 *  - vendor_id > 0 : Vendor admin (bc-admin) actions scoped strictly to that vendor's users.
 *  - vendor_id = 0 : Super admin (bc-spadmin) platform-wide blocks taking effect on BOTH
 *                    vendors (bc-admin) and users (sas_users across all vendors).
 *
 * Byte-identical across DGV7.0-SAAS and DGV7.0-NON-SAAS.
 */

if (!function_exists('bc_mod_esc')) {
    function bc_mod_esc($db, string $val): string
    {
        if ($db && function_exists('mysqli_real_escape_string')) {
            return mysqli_real_escape_string($db, $val);
        }
        return addslashes($val);
    }
}

if (!function_exists('bc_mod_table_exists')) {
    function bc_mod_table_exists($db, string $table): bool
    {
        if (!$db) {
            return false;
        }
        $esc = bc_mod_esc($db, $table);
        $q = @mysqli_query($db, "SHOW TABLES LIKE '$esc'");
        return ($q && mysqli_num_rows($q) > 0);
    }
}

if (!function_exists('bc_mod_column_exists')) {
    function bc_mod_column_exists($db, string $table, string $column): bool
    {
        if (!$db) {
            return false;
        }
        $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $c = bc_mod_esc($db, $column);
        $q = @mysqli_query($db, "SHOW COLUMNS FROM `$t` LIKE '$c'");
        return ($q && mysqli_num_rows($q) > 0);
    }
}

if (!function_exists('bc_mod_ensure_schema')) {
    function bc_mod_ensure_schema($db): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }
        if (!$db) {
            return false;
        }
        if ($db instanceof mysqli && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['bc_mod_schema_ready_v1'])) {
            $ready = true;
            return true;
        }

        $ddls = array(
            "CREATE TABLE IF NOT EXISTS sas_blocked_domains (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                vendor_id INT UNSIGNED NOT NULL DEFAULT 0,
                domain VARCHAR(253) NOT NULL,
                scope VARCHAR(24) NOT NULL DEFAULT 'all',
                reason VARCHAR(300) NOT NULL DEFAULT '',
                blocked_by VARCHAR(191) NOT NULL DEFAULT '',
                target_ref VARCHAR(191) NOT NULL DEFAULT '',
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NULL,
                UNIQUE KEY uniq_mod_dom (vendor_id, domain),
                INDEX idx_mod_dom_active (domain, is_active)
            )",
            "CREATE TABLE IF NOT EXISTS sas_blocked_ip_pools (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                vendor_id INT UNSIGNED NOT NULL DEFAULT 0,
                cidr VARCHAR(64) NOT NULL,
                sample_ip VARCHAR(64) NOT NULL DEFAULT '',
                target_role VARCHAR(24) NOT NULL DEFAULT 'all',
                target_ref VARCHAR(191) NOT NULL DEFAULT '',
                reason VARCHAR(300) NOT NULL DEFAULT '',
                blocked_by VARCHAR(191) NOT NULL DEFAULT '',
                block_until DATETIME NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NULL,
                UNIQUE KEY uniq_mod_cidr (vendor_id, cidr),
                INDEX idx_mod_cidr_active (vendor_id, is_active, block_until)
            )",
        );

        foreach ($ddls as $sql) {
            if (!@mysqli_query($db, $sql)) {
                return false;
            }
        }

        foreach (array('sas_users', 'sas_vendors') as $acct_tbl) {
            if (bc_mod_table_exists($db, $acct_tbl)) {
                if (!bc_mod_column_exists($db, $acct_tbl, 'reg_ip')) {
                    @mysqli_query($db, "ALTER TABLE `$acct_tbl` ADD COLUMN reg_ip VARCHAR(64) DEFAULT NULL");
                }
                if (!bc_mod_column_exists($db, $acct_tbl, 'last_login_ip')) {
                    @mysqli_query($db, "ALTER TABLE `$acct_tbl` ADD COLUMN last_login_ip VARCHAR(64) DEFAULT NULL");
                }
            }
        }

        $ready = true;
        if ($db instanceof mysqli && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['bc_mod_schema_ready_v1'] = true;
        }
        return true;
    }
}

if (!function_exists('bc_mod_client_ip')) {
    function bc_mod_client_ip(): string
    {
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }
}

if (!function_exists('bc_mod_record_account_ip')) {
    function bc_mod_record_account_ip($db, string $table, int $id, string $ip, bool $isRegistration = false): void
    {
        if (!$db || $id <= 0 || !in_array($table, array('sas_users', 'sas_vendors'), true)) {
            return;
        }
        $ip = trim($ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return;
        }
        if (!bc_mod_ensure_schema($db)) {
            return;
        }
        $esc_ip = bc_mod_esc($db, $ip);
        if ($isRegistration) {
            @mysqli_query($db, "UPDATE `$table` SET reg_ip = COALESCE(NULLIF(reg_ip, ''), '$esc_ip'), last_login_ip = '$esc_ip' WHERE id = $id LIMIT 1");
        } else {
            @mysqli_query($db, "UPDATE `$table` SET last_login_ip = '$esc_ip' WHERE id = $id LIMIT 1");
        }
    }
}

if (!function_exists('bc_mod_normalize_domain')) {
    function bc_mod_normalize_domain(string $input): string
    {
        $raw = strtolower(trim($input));
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, '@') !== false) {
            $parts = explode('@', $raw);
            $raw = trim((string)end($parts));
        }
        $raw = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $raw);
        $raw = explode('/', $raw, 2)[0];
        $raw = explode('?', $raw, 2)[0];
        $raw = explode('#', $raw, 2)[0];
        $raw = explode(':', $raw, 2)[0];
        $raw = preg_replace('/^www\./i', '', $raw);
        $raw = trim($raw, ". \t\n\r\0\x0B");
        if ($raw === '' || strlen($raw) > 253) {
            return '';
        }
        if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/', $raw)) {
            return '';
        }
        return $raw;
    }
}

if (!function_exists('bc_mod_extract_email_domain')) {
    function bc_mod_extract_email_domain(string $email): string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return '';
        }
        return bc_mod_normalize_domain(substr($email, $at + 1));
    }
}

if (!function_exists('bc_mod_public_email_domains')) {
    function bc_mod_public_email_domains(): array
    {
        return array(
            'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'yahoo.ca',
            'ymail.com', 'rocketmail.com', 'outlook.com', 'hotmail.com', 'live.com',
            'msn.com', 'icloud.com', 'me.com', 'mac.com', 'protonmail.com', 'proton.me',
            'pm.me', 'aol.com', 'mail.com', 'gmx.com', 'gmx.net', 'yandex.com',
            'yandex.ru', 'zoho.com', 'tutanota.com', 'tuta.io', 'fastmail.com',
        );
    }
}

if (!function_exists('bc_mod_is_public_email_domain')) {
    function bc_mod_is_public_email_domain(string $domain): bool
    {
        $norm = bc_mod_normalize_domain($domain);
        if ($norm === '') {
            return false;
        }
        return in_array($norm, bc_mod_public_email_domains(), true);
    }
}

if (!function_exists('bc_mod_block_domain')) {
    function bc_mod_block_domain(
        $db,
        int $vendor_id,
        string $domainInput,
        string $scope = 'all',
        string $reason = '',
        string $actor = '',
        string $targetRef = '',
        bool $allowPublic = false
    ): array {
        if (!$db || !bc_mod_ensure_schema($db)) {
            return array('ok' => false, 'message' => 'Moderation database is unavailable.');
        }
        $domain = bc_mod_normalize_domain($domainInput);
        if ($domain === '') {
            return array('ok' => false, 'message' => 'Invalid domain name: ' . $domainInput);
        }
        if (!in_array($scope, array('all', 'user', 'vendor'), true)) {
            $scope = 'all';
        }
        if ($vendor_id === 0) {
            $currentHost = bc_mod_normalize_domain((string)($_SERVER['HTTP_HOST'] ?? ''));
            if ($currentHost !== '' && ($domain === $currentHost || substr($currentHost, -strlen('.' . $domain)) === '.' . $domain)) {
                return array('ok' => false, 'message' => 'Cannot block the active platform host domain (' . $domain . ').');
            }
        }
        if (!$allowPublic && bc_mod_is_public_email_domain($domain)) {
            return array(
                'ok' => false,
                'skipped_public' => true,
                'domain' => $domain,
                'message' => '@' . $domain . ' is a shared public email provider. Confirm public-provider blocking to block all signups from it.',
            );
        }

        $now = date('Y-m-d H:i:s');
        $dEsc = bc_mod_esc($db, $domain);
        $sEsc = bc_mod_esc($db, $scope);
        $rEsc = bc_mod_esc($db, substr(trim($reason), 0, 290));
        $aEsc = bc_mod_esc($db, substr(trim($actor), 0, 180));
        $tEsc = bc_mod_esc($db, substr(trim($targetRef), 0, 180));

        $sql = "INSERT INTO sas_blocked_domains (vendor_id, domain, scope, reason, blocked_by, target_ref, is_active, created_at, updated_at)
                VALUES ($vendor_id, '$dEsc', '$sEsc', '$rEsc', '$aEsc', '$tEsc', 1, '$now', '$now')
                ON DUPLICATE KEY UPDATE scope = VALUES(scope), reason = VALUES(reason), blocked_by = VALUES(blocked_by), target_ref = VALUES(target_ref), is_active = 1, updated_at = VALUES(updated_at)";
        if (!@mysqli_query($db, $sql)) {
            return array('ok' => false, 'message' => 'Failed to save blocked domain: ' . mysqli_error($db));
        }

        // Terminate live web sessions & app tokens for matching accounts when blocked
        if ($vendor_id === 0) {
            if (bc_mod_table_exists($db, 'sas_web_sessions')) {
                @mysqli_query($db, "UPDATE sas_web_sessions s
                    LEFT JOIN sas_users u ON s.role = 'user' AND s.actor_id = u.id
                    LEFT JOIN sas_vendors v ON s.role = 'vendor' AND s.actor_id = v.id
                    SET s.ended_at = NOW(), s.end_reason = 'domain_blocked'
                    WHERE s.ended_at IS NULL AND (
                        LOWER(COALESCE(u.email, '')) LIKE '%@$dEsc' OR LOWER(COALESCE(u.email, '')) LIKE '%.$dEsc'
                        OR LOWER(COALESCE(v.email, '')) LIKE '%@$dEsc' OR LOWER(COALESCE(v.email, '')) LIKE '%.$dEsc'
                        OR LOWER(COALESCE(v.website_url, '')) LIKE '%$dEsc%'
                    )");
            }
        } else {
            if (bc_mod_table_exists($db, 'sas_web_sessions')) {
                @mysqli_query($db, "UPDATE sas_web_sessions s
                    JOIN sas_users u ON s.role = 'user' AND s.vendor_id = $vendor_id AND s.actor_id = u.id
                    SET s.ended_at = NOW(), s.end_reason = 'domain_blocked'
                    WHERE s.ended_at IS NULL AND (LOWER(u.email) LIKE '%@$dEsc' OR LOWER(u.email) LIKE '%.$dEsc')");
            }
            if (bc_mod_table_exists($db, 'sas_app_tokens')) {
                @mysqli_query($db, "UPDATE sas_app_tokens t
                    JOIN sas_users u ON t.vendor_id = u.vendor_id AND t.user_id = u.id
                    SET t.revoked_at = NOW(), t.revoke_reason = 'domain_blocked'
                    WHERE t.vendor_id = $vendor_id AND t.revoked_at IS NULL AND (LOWER(u.email) LIKE '%@$dEsc' OR LOWER(u.email) LIKE '%.$dEsc')");
            }
        }

        return array('ok' => true, 'domain' => $domain, 'message' => 'Domain ' . $domain . ' blocked.');
    }
}

if (!function_exists('bc_mod_block_domains_list')) {
    function bc_mod_block_domains_list(
        $db,
        int $vendor_id,
        string $rawDomains,
        string $scope = 'all',
        string $reason = '',
        string $actor = '',
        string $targetRef = '',
        bool $allowPublic = true
    ): array {
        $items = preg_split('/[\s,;]+/', trim($rawDomains), -1, PREG_SPLIT_NO_EMPTY);
        $blocked = array();
        $errors = array();
        $skipped = array();
        foreach ($items as $item) {
            $res = bc_mod_block_domain($db, $vendor_id, $item, $scope, $reason, $actor, $targetRef, $allowPublic);
            if (!empty($res['ok'])) {
                $blocked[] = $res['domain'];
            } elseif (!empty($res['skipped_public'])) {
                $skipped[] = $res['domain'];
            } else {
                $errors[] = $res['message'] ?? $item;
            }
        }
        return array('blocked' => $blocked, 'skipped_public' => $skipped, 'errors' => $errors);
    }
}

if (!function_exists('bc_mod_unblock_domain')) {
    function bc_mod_unblock_domain($db, int $vendor_id, int $id = 0, string $domain = ''): bool
    {
        if (!$db || !bc_mod_ensure_schema($db)) {
            return false;
        }
        if ($id > 0) {
            @mysqli_query($db, "DELETE FROM sas_blocked_domains WHERE id = $id AND vendor_id = $vendor_id");
            return mysqli_affected_rows($db) > 0;
        }
        $norm = bc_mod_normalize_domain($domain);
        if ($norm === '') {
            return false;
        }
        $dEsc = bc_mod_esc($db, $norm);
        @mysqli_query($db, "DELETE FROM sas_blocked_domains WHERE domain = '$dEsc' AND vendor_id = $vendor_id");
        return mysqli_affected_rows($db) > 0;
    }
}

if (!function_exists('bc_mod_is_domain_blocked')) {
    function bc_mod_is_domain_blocked($db, string $domainOrEmail, int $vendor_id = 0, string $role = 'user'): ?array
    {
        if (!$db) {
            return null;
        }
        $dom = bc_mod_normalize_domain($domainOrEmail);
        if ($dom === '' || !bc_mod_table_exists($db, 'sas_blocked_domains')) {
            return null;
        }
        $vidScope = ($vendor_id > 0) ? "vendor_id IN (0, $vendor_id)" : "vendor_id = 0";
        $roleEsc = in_array($role, array('user', 'vendor'), true) ? $role : 'user';
        $q = @mysqli_query($db, "SELECT id, vendor_id, domain, scope, reason FROM sas_blocked_domains WHERE $vidScope AND is_active = 1 AND (scope = 'all' OR scope = '$roleEsc')");
        if (!$q) {
            return null;
        }
        while ($row = mysqli_fetch_assoc($q)) {
            $bDom = strtolower(trim((string)($row['domain'] ?? '')));
            if ($bDom === '') {
                continue;
            }
            if ($dom === $bDom || (strlen($dom) > strlen($bDom) + 1 && substr($dom, -strlen('.' . $bDom)) === '.' . $bDom)) {
                return $row;
            }
        }
        return null;
    }
}

if (!function_exists('bc_mod_list_blocked_domains')) {
    function bc_mod_list_blocked_domains($db, int $vendor_id, bool $includeGlobal = false): array
    {
        if (!$db || !bc_mod_ensure_schema($db)) {
            return array();
        }
        $where = ($vendor_id === 0)
            ? ($includeGlobal ? "1=1" : "vendor_id = 0")
            : ($includeGlobal ? "vendor_id IN (0, $vendor_id)" : "vendor_id = $vendor_id");
        $q = @mysqli_query($db, "SELECT * FROM sas_blocked_domains WHERE $where AND is_active = 1 ORDER BY created_at DESC, id DESC");
        $rows = array();
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $rows[] = $r;
            }
        }
        return $rows;
    }
}

if (!function_exists('bc_mod_ip_to_pool_cidr')) {
    function bc_mod_ip_to_pool_cidr(string $ip, int $v4Prefix = 24, int $v6Prefix = 64): string
    {
        $ip = trim($ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return '';
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return '';
        }
        $len = strlen($packed);
        $prefix = ($len === 4) ? max(0, min(32, $v4Prefix)) : max(0, min(128, $v6Prefix));
        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;
        $mask = str_repeat("\xff", $fullBytes);
        if ($remBits > 0) {
            $mask .= chr((0xff << (8 - $remBits)) & 0xff);
        }
        $mask = str_pad($mask, $len, "\x00");
        $net = @inet_ntop($packed & $mask);
        if ($net === false) {
            return '';
        }
        return $net . '/' . $prefix;
    }
}

if (!function_exists('bc_mod_normalize_cidr')) {
    function bc_mod_normalize_cidr(string $input, bool $bareIpAsPool = true): string
    {
        $raw = trim($input);
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, '/') === false) {
            if (!filter_var($raw, FILTER_VALIDATE_IP)) {
                return '';
            }
            if ($bareIpAsPool) {
                return bc_mod_ip_to_pool_cidr($raw);
            }
            $packed = @inet_pton($raw);
            return ($packed !== false && strlen($packed) === 4) ? ($raw . '/32') : ($raw . '/128');
        }
        $parts = explode('/', $raw, 2);
        $ip = trim($parts[0]);
        $bitsRaw = trim($parts[1]);
        if (!filter_var($ip, FILTER_VALIDATE_IP) || !ctype_digit($bitsRaw)) {
            return '';
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return '';
        }
        $len = strlen($packed);
        $minBits = ($len === 4) ? 16 : 32;
        $maxBits = ($len === 4) ? 32 : 128;
        $bits = (int)$bitsRaw;
        if ($bits < $minBits || $bits > $maxBits) {
            return '';
        }
        return bc_mod_ip_to_pool_cidr($ip, $bits, $bits);
    }
}

if (!function_exists('bc_mod_ip_in_cidr')) {
    function bc_mod_ip_in_cidr(string $ip, string $cidr): bool
    {
        $ip = trim($ip);
        $cidr = trim($cidr);
        if ($ip === '' || $cidr === '') {
            return false;
        }
        if (strpos($cidr, '/') === false) {
            return @inet_pton($ip) !== false && @inet_pton($ip) === @inet_pton($cidr);
        }
        $parts = explode('/', $cidr, 2);
        $subnet = trim($parts[0]);
        $bitsRaw = trim($parts[1]);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $len = strlen($ipBin);
        $bits = (int)$bitsRaw;
        $maxBits = $len * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;
        $mask = str_repeat("\xff", $fullBytes);
        if ($remBits > 0) {
            $mask .= chr((0xff << (8 - $remBits)) & 0xff);
        }
        $mask = str_pad($mask, $len, "\x00");
        return ($ipBin & $mask) === ($subBin & $mask);
    }
}

if (!function_exists('bc_mod_is_protected_cidr')) {
    function bc_mod_is_protected_cidr(string $cidr, string $selfIp = ''): bool
    {
        $norm = bc_mod_normalize_cidr($cidr);
        if ($norm === '') {
            return true;
        }
        if (bc_mod_ip_in_cidr('127.0.0.1', $norm) || bc_mod_ip_in_cidr('::1', $norm)) {
            return true;
        }
        if ($selfIp !== '' && filter_var($selfIp, FILTER_VALIDATE_IP) && bc_mod_ip_in_cidr($selfIp, $norm)) {
            return true;
        }
        return false;
    }
}

if (!function_exists('bc_mod_collect_user_ips')) {
    function bc_mod_collect_user_ips($db, int $vendor_id, array $userRow): array
    {
        $ips = array();
        $addIp = function ($val) use (&$ips) {
            $ip = trim((string)$val);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) && !in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        };

        $addIp($userRow['reg_ip'] ?? '');
        $addIp($userRow['last_login_ip'] ?? '');

        $uid = (int)($userRow['id'] ?? 0);
        $uname = trim((string)($userRow['username'] ?? ''));

        if ($db && $vendor_id > 0 && $uname !== '' && bc_mod_table_exists($db, 'sas_login_attempts')) {
            $uEsc = bc_mod_esc($db, $uname);
            $q = @mysqli_query($db, "SELECT DISTINCT ip_address FROM sas_login_attempts WHERE vendor_id = $vendor_id AND username = '$uEsc' ORDER BY id DESC LIMIT 20");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) {
                    $addIp($r['ip_address'] ?? '');
                }
            }
        }

        if ($db && $vendor_id > 0 && $uid > 0 && bc_mod_table_exists($db, 'sas_web_sessions')) {
            $q = @mysqli_query($db, "SELECT DISTINCT ip_address FROM sas_web_sessions WHERE role = 'user' AND vendor_id = $vendor_id AND actor_id = $uid ORDER BY id DESC LIMIT 20");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) {
                    $addIp($r['ip_address'] ?? '');
                }
            }
        }

        $pools = array();
        foreach ($ips as $ip) {
            $cidr = bc_mod_ip_to_pool_cidr($ip);
            if ($cidr !== '' && !in_array($cidr, $pools, true)) {
                $pools[] = $cidr;
            }
        }

        return array('ips' => $ips, 'pools' => $pools);
    }
}

if (!function_exists('bc_mod_collect_vendor_ips')) {
    function bc_mod_collect_vendor_ips($db, array $vendorRow): array
    {
        $ips = array();
        $addIp = function ($val) use (&$ips) {
            $ip = trim((string)$val);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) && !in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        };

        $addIp($vendorRow['reg_ip'] ?? '');
        $addIp($vendorRow['last_login_ip'] ?? '');

        $vid = (int)($vendorRow['id'] ?? 0);
        $email = trim((string)($vendorRow['email'] ?? ''));

        if ($db && $vid > 0 && $email !== '' && bc_mod_table_exists($db, 'sas_login_attempts')) {
            $eEsc = bc_mod_esc($db, $email);
            $q = @mysqli_query($db, "SELECT DISTINCT ip_address FROM sas_login_attempts WHERE vendor_id = $vid AND username = '$eEsc' ORDER BY id DESC LIMIT 20");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) {
                    $addIp($r['ip_address'] ?? '');
                }
            }
        }

        if ($db && $vid > 0 && bc_mod_table_exists($db, 'sas_web_sessions')) {
            $q = @mysqli_query($db, "SELECT DISTINCT ip_address FROM sas_web_sessions WHERE role = 'vendor' AND vendor_id = $vid AND actor_id = $vid ORDER BY id DESC LIMIT 20");
            if ($q) {
                while ($r = mysqli_fetch_assoc($q)) {
                    $addIp($r['ip_address'] ?? '');
                }
            }
        }

        $pools = array();
        foreach ($ips as $ip) {
            $cidr = bc_mod_ip_to_pool_cidr($ip);
            if ($cidr !== '' && !in_array($cidr, $pools, true)) {
                $pools[] = $cidr;
            }
        }

        return array('ips' => $ips, 'pools' => $pools);
    }
}

if (!function_exists('bc_mod_block_ip_pool')) {
    function bc_mod_block_ip_pool(
        $db,
        int $vendor_id,
        string $ipOrCidr,
        string $targetRole = 'all',
        string $reason = '',
        string $actor = '',
        string $targetRef = '',
        string $selfIp = ''
    ): array {
        if (!$db || !bc_mod_ensure_schema($db)) {
            return array('ok' => false, 'message' => 'Moderation database is unavailable.');
        }
        $raw = trim($ipOrCidr);
        $cidr = bc_mod_normalize_cidr($raw, true);
        if ($cidr === '') {
            return array('ok' => false, 'message' => 'Invalid IP or CIDR pool: ' . $ipOrCidr);
        }
        if (bc_mod_is_protected_cidr($cidr, $selfIp)) {
            return array('ok' => false, 'message' => 'Protected or self IP pool (' . $cidr . ') cannot be blocked.');
        }
        if (!in_array($targetRole, array('all', 'user', 'vendor'), true)) {
            $targetRole = 'all';
        }

        $sampleIp = filter_var($raw, FILTER_VALIDATE_IP) ? $raw : explode('/', $cidr, 2)[0];
        $now = date('Y-m-d H:i:s');
        $cEsc = bc_mod_esc($db, $cidr);
        $sEsc = bc_mod_esc($db, $sampleIp);
        $trEsc = bc_mod_esc($db, $targetRole);
        $tRefEsc = bc_mod_esc($db, substr(trim($targetRef), 0, 180));
        $rEsc = bc_mod_esc($db, substr(trim($reason), 0, 290));
        $aEsc = bc_mod_esc($db, substr(trim($actor), 0, 180));

        $sql = "INSERT INTO sas_blocked_ip_pools (vendor_id, cidr, sample_ip, target_role, target_ref, reason, blocked_by, block_until, is_active, created_at, updated_at)
                VALUES ($vendor_id, '$cEsc', '$sEsc', '$trEsc', '$tRefEsc', '$rEsc', '$aEsc', NULL, 1, '$now', '$now')
                ON DUPLICATE KEY UPDATE sample_ip = VALUES(sample_ip), target_role = VALUES(target_role), target_ref = VALUES(target_ref), reason = VALUES(reason), blocked_by = VALUES(blocked_by), block_until = NULL, is_active = 1, updated_at = VALUES(updated_at)";
        if (!@mysqli_query($db, $sql)) {
            return array('ok' => false, 'message' => 'Failed to save IP pool block: ' . mysqli_error($db));
        }

        // Immediately terminate active web sessions matching this CIDR pool
        if (bc_mod_table_exists($db, 'sas_web_sessions')) {
            $sessScope = ($vendor_id > 0) ? "vendor_id = $vendor_id AND role = 'user'" : "role IN ('user', 'vendor')";
            $qSess = @mysqli_query($db, "SELECT id, ip_address FROM sas_web_sessions WHERE ended_at IS NULL AND $sessScope AND ip_address <> ''");
            if ($qSess) {
                $killIds = array();
                while ($sRow = mysqli_fetch_assoc($qSess)) {
                    $sip = trim((string)($sRow['ip_address'] ?? ''));
                    if ($sip !== '' && ($selfIp === '' || $sip !== $selfIp) && bc_mod_ip_in_cidr($sip, $cidr)) {
                        $killIds[] = (int)$sRow['id'];
                    }
                }
                if (!empty($killIds)) {
                    @mysqli_query($db, "UPDATE sas_web_sessions SET ended_at = NOW(), end_reason = 'ip_pool_blocked' WHERE id IN (" . implode(',', $killIds) . ")");
                }
            }
        }

        return array('ok' => true, 'cidr' => $cidr, 'message' => 'IP pool ' . $cidr . ' blocked.');
    }
}

if (!function_exists('bc_mod_block_ip_pools_list')) {
    function bc_mod_block_ip_pools_list(
        $db,
        int $vendor_id,
        array $inputs,
        string $targetRole = 'all',
        string $reason = '',
        string $actor = '',
        string $targetRef = '',
        string $selfIp = ''
    ): array {
        $blocked = array();
        $errors = array();
        foreach ($inputs as $raw) {
            $raw = trim((string)$raw);
            if ($raw === '') {
                continue;
            }
            $res = bc_mod_block_ip_pool($db, $vendor_id, $raw, $targetRole, $reason, $actor, $targetRef, $selfIp);
            if (!empty($res['ok'])) {
                if (!in_array($res['cidr'], $blocked, true)) {
                    $blocked[] = $res['cidr'];
                }
            } else {
                $errors[] = $res['message'] ?? $raw;
            }
        }
        return array('blocked' => $blocked, 'errors' => $errors);
    }
}

if (!function_exists('bc_mod_unblock_ip_pool')) {
    function bc_mod_unblock_ip_pool($db, int $vendor_id, int $id = 0, string $cidr = ''): bool
    {
        if (!$db || !bc_mod_ensure_schema($db)) {
            return false;
        }
        if ($id > 0) {
            @mysqli_query($db, "DELETE FROM sas_blocked_ip_pools WHERE id = $id AND vendor_id = $vendor_id");
            return mysqli_affected_rows($db) > 0;
        }
        $norm = bc_mod_normalize_cidr($cidr, false);
        if ($norm === '') {
            $norm = bc_mod_normalize_cidr($cidr, true);
        }
        if ($norm === '') {
            return false;
        }
        $cEsc = bc_mod_esc($db, $norm);
        @mysqli_query($db, "DELETE FROM sas_blocked_ip_pools WHERE cidr = '$cEsc' AND vendor_id = $vendor_id");
        return mysqli_affected_rows($db) > 0;
    }
}

if (!function_exists('bc_mod_is_ip_pool_blocked')) {
    function bc_mod_is_ip_pool_blocked($db, string $ip, int $vendor_id = 0, string $role = 'all'): ?array
    {
        $ip = trim($ip);
        if (!$db || $ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        if (!bc_mod_table_exists($db, 'sas_blocked_ip_pools')) {
            return null;
        }
        $vidScope = ($vendor_id > 0) ? "vendor_id IN (0, $vendor_id)" : "vendor_id = 0";
        $q = @mysqli_query($db, "SELECT id, vendor_id, cidr, target_role, reason, block_until FROM sas_blocked_ip_pools WHERE $vidScope AND is_active = 1 AND (block_until IS NULL OR block_until > NOW())");
        if (!$q) {
            return null;
        }
        while ($row = mysqli_fetch_assoc($q)) {
            $cidr = trim((string)($row['cidr'] ?? ''));
            if ($cidr === '') {
                continue;
            }
            // Platform-wide blocks (vendor_id=0) created by bc-spadmin apply to BOTH bc-admin and users.
            if (bc_mod_ip_in_cidr($ip, $cidr)) {
                return $row;
            }
        }
        return null;
    }
}

if (!function_exists('bc_mod_list_blocked_ip_pools')) {
    function bc_mod_list_blocked_ip_pools($db, int $vendor_id, bool $includeGlobal = false): array
    {
        if (!$db || !bc_mod_ensure_schema($db)) {
            return array();
        }
        $where = ($vendor_id === 0)
            ? ($includeGlobal ? "1=1" : "vendor_id = 0")
            : ($includeGlobal ? "vendor_id IN (0, $vendor_id)" : "vendor_id = $vendor_id");
        $q = @mysqli_query($db, "SELECT * FROM sas_blocked_ip_pools WHERE $where AND is_active = 1 AND (block_until IS NULL OR block_until > NOW()) ORDER BY created_at DESC, id DESC");
        $rows = array();
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $rows[] = $r;
            }
        }
        return $rows;
    }
}

if (!function_exists('bc_mod_soft_delete_user')) {
    function bc_mod_soft_delete_user($db, int $vendor_id, int $user_id): array
    {
        if (!$db || $vendor_id <= 0 || $user_id <= 0) {
            return array('ok' => false, 'message' => 'Invalid user target.');
        }
        $q = @mysqli_query($db, "SELECT * FROM sas_users WHERE vendor_id = $vendor_id AND id = $user_id LIMIT 1");
        $row = ($q && mysqli_num_rows($q) === 1) ? mysqli_fetch_assoc($q) : null;
        if (!$row) {
            return array('ok' => false, 'message' => 'User not found.');
        }
        $ok = @mysqli_query($db, "UPDATE sas_users SET status = 3, api_status = 2 WHERE vendor_id = $vendor_id AND id = $user_id LIMIT 1");
        if (!$ok) {
            return array('ok' => false, 'message' => mysqli_error($db) ?: 'Could not delete user.');
        }
        if (bc_mod_table_exists($db, 'sas_app_tokens')) {
            @mysqli_query($db, "UPDATE sas_app_tokens SET revoked_at = NOW(), revoke_reason = 'user_deleted' WHERE vendor_id = $vendor_id AND user_id = $user_id AND revoked_at IS NULL");
        }
        if (bc_mod_table_exists($db, 'sas_web_sessions')) {
            @mysqli_query($db, "UPDATE sas_web_sessions SET ended_at = NOW(), end_reason = 'user_deleted' WHERE role = 'user' AND vendor_id = $vendor_id AND actor_id = $user_id AND ended_at IS NULL");
        }
        return array('ok' => true, 'user' => $row);
    }
}

if (!function_exists('bc_mod_permanently_delete_user')) {
    function bc_mod_permanently_delete_user($db, int $vendor_id, int $user_id, bool $requireArchived = false): array
    {
        if (!$db || $vendor_id <= 0 || $user_id <= 0) {
            return array('ok' => false, 'message' => 'Invalid user target.');
        }
        $q = @mysqli_query($db, "SELECT * FROM sas_users WHERE vendor_id = $vendor_id AND id = $user_id LIMIT 1");
        $row = ($q && mysqli_num_rows($q) === 1) ? mysqli_fetch_assoc($q) : null;
        if (!$row) {
            return array('ok' => false, 'message' => 'User not found.');
        }
        if ($requireArchived && (int)$row['status'] !== 3) {
            return array('ok' => false, 'message' => 'User must be in Deleted status before permanent deletion.');
        }

        $uname = bc_mod_esc($db, (string)($row['username'] ?? ''));

        if (bc_mod_table_exists($db, 'sas_app_tokens')) {
            @mysqli_query($db, "DELETE FROM sas_app_tokens WHERE vendor_id = $vendor_id AND user_id = $user_id");
        }
        if (bc_mod_table_exists($db, 'sas_web_sessions')) {
            @mysqli_query($db, "DELETE FROM sas_web_sessions WHERE role = 'user' AND vendor_id = $vendor_id AND actor_id = $user_id");
        }
        if (bc_mod_table_exists($db, 'sas_account_deletion_requests')) {
            @mysqli_query($db, "DELETE FROM sas_account_deletion_requests WHERE vendor_id = $vendor_id AND user_id = $user_id");
        }
        if ($uname !== '') {
            foreach (array('sas_blocked_accounts', 'sas_user_banks', 'sas_user_payment_checkouts', 'sas_user_crypto_wallets', 'sas_dashboard_cache', 'sas_submitted_payments') as $tbl) {
                if (bc_mod_table_exists($db, $tbl) && bc_mod_column_exists($db, $tbl, 'username') && bc_mod_column_exists($db, $tbl, 'vendor_id')) {
                    @mysqli_query($db, "DELETE FROM `$tbl` WHERE vendor_id = $vendor_id AND username = '$uname'");
                }
            }
        }

        $del = @mysqli_query($db, "DELETE FROM sas_users WHERE vendor_id = $vendor_id AND id = $user_id LIMIT 1");
        if (!$del || mysqli_affected_rows($db) <= 0) {
            return array('ok' => false, 'message' => mysqli_error($db) ?: 'Could not permanently delete user.');
        }
        return array('ok' => true, 'user' => $row);
    }
}

if (!function_exists('bc_mod_soft_delete_vendor')) {
    function bc_mod_soft_delete_vendor($db, int $vendor_id): array
    {
        if (!$db || $vendor_id <= 0) {
            return array('ok' => false, 'message' => 'Invalid vendor target.');
        }
        $q = @mysqli_query($db, "SELECT * FROM sas_vendors WHERE id = $vendor_id LIMIT 1");
        $row = ($q && mysqli_num_rows($q) === 1) ? mysqli_fetch_assoc($q) : null;
        if (!$row) {
            return array('ok' => false, 'message' => 'Vendor not found.');
        }
        $ok = @mysqli_query($db, "UPDATE sas_vendors SET status = 3 WHERE id = $vendor_id LIMIT 1");
        if (!$ok) {
            return array('ok' => false, 'message' => mysqli_error($db) ?: 'Could not delete vendor.');
        }
        if (bc_mod_table_exists($db, 'sas_web_sessions')) {
            @mysqli_query($db, "UPDATE sas_web_sessions SET ended_at = NOW(), end_reason = 'vendor_deleted' WHERE vendor_id = $vendor_id AND ended_at IS NULL");
        }
        if (bc_mod_table_exists($db, 'sas_app_tokens')) {
            @mysqli_query($db, "UPDATE sas_app_tokens SET revoked_at = NOW(), revoke_reason = 'vendor_deleted' WHERE vendor_id = $vendor_id AND revoked_at IS NULL");
        }
        return array('ok' => true, 'vendor' => $row);
    }
}

if (!function_exists('bc_mod_permanently_delete_vendor')) {
    function bc_mod_permanently_delete_vendor($db, int $vendor_id, bool $requireArchived = false): array
    {
        if (!$db || $vendor_id <= 0) {
            return array('ok' => false, 'message' => 'Invalid vendor target.');
        }
        $q = @mysqli_query($db, "SELECT * FROM sas_vendors WHERE id = $vendor_id LIMIT 1");
        $row = ($q && mysqli_num_rows($q) === 1) ? mysqli_fetch_assoc($q) : null;
        if (!$row) {
            return array('ok' => false, 'message' => 'Vendor not found.');
        }
        if ($requireArchived && (int)$row['status'] !== 3) {
            return array('ok' => false, 'message' => 'Vendor must be in Deleted status before permanent deletion.');
        }

        if (bc_mod_table_exists($db, 'sas_web_sessions')) {
            @mysqli_query($db, "DELETE FROM sas_web_sessions WHERE vendor_id = $vendor_id");
        }
        if (bc_mod_table_exists($db, 'sas_app_tokens')) {
            @mysqli_query($db, "DELETE FROM sas_app_tokens WHERE vendor_id = $vendor_id");
        }

        $vendorScopedTables = array(
            'sas_users', 'sas_user_banks', 'sas_user_payment_checkouts', 'sas_user_crypto_wallets',
            'sas_user_minimum_funding', 'sas_user_upgrade_price', 'sas_account_deletion_requests',
            'sas_transactions', 'sas_vendor_transactions', 'sas_vendor_banks', 'sas_vendor_paid_bills',
            'sas_vendor_domain_requests', 'sas_vendor_status_messages', 'sas_site_details',
            'sas_products', 'sas_apis', 'sas_payment_gateways', 'sas_bank_transfer_gateways',
            'sas_bank_transfer_history', 'sas_admin_payments', 'sas_admin_payment_orders',
            'sas_submitted_payments', 'sas_fund_transfer_requests', 'sas_super_admin_submitted_payments',
            'sas_vendor_payment_checkouts', 'sas_bruteforce_settings', 'sas_login_attempts',
            'sas_blocked_ips', 'sas_blocked_accounts', 'sas_ip_whitelist', 'sas_country_security',
            'sas_unblock_requests', 'sas_id_blocking_system', 'sas_daily_purchase_tracker',
            'sas_daily_purchase_limit', 'sas_validated_user_purchase_id_list', 'sas_service_abuse_events',
            'sas_dashboard_cache', 'sas_recaptcha_setting', 'sas_referral_percents',
            'sas_blocked_domains', 'sas_blocked_ip_pools', 'sas_antimalware_scans',
            'sas_antimalware_findings', 'sas_blocked_devices', 'sas_device_threat_events',
            'sas_antimalware_settings', 'sas_ai_transactions', 'sas_databundle_cards',
            'sas_airtime_status', 'sas_betting_status', 'sas_cable_status', 'sas_electric_status',
            'sas_exam_status', 'sas_sme_data_status', 'sas_cg_data_status', 'sas_dd_data_status',
            'sas_shared_data_status', 'sas_datacard_status', 'sas_rechargecard_status', 'sas_bulk_sms_status'
        );

        foreach ($vendorScopedTables as $tbl) {
            if (bc_mod_table_exists($db, $tbl) && bc_mod_column_exists($db, $tbl, 'vendor_id')) {
                @mysqli_query($db, "DELETE FROM `$tbl` WHERE vendor_id = $vendor_id");
            }
        }

        $del = @mysqli_query($db, "DELETE FROM sas_vendors WHERE id = $vendor_id LIMIT 1");
        if (!$del || mysqli_affected_rows($db) <= 0) {
            return array('ok' => false, 'message' => mysqli_error($db) ?: 'Could not permanently delete vendor.');
        }
        return array('ok' => true, 'vendor' => $row);
    }
}

if (!function_exists('bc_mod_apply_account_blocks')) {
    function bc_mod_apply_account_blocks(
        $db,
        int $scopeVendorId,
        string $targetType,
        array $targetRow,
        array $opts,
        string $actor = '',
        string $selfIp = ''
    ): array {
        $notes = array();
        $warnings = array();
        $reason = trim((string)($opts['reason'] ?? ''));
        $targetRef = ($targetType === 'vendor')
            ? ('vendor#' . (int)($targetRow['id'] ?? 0) . ':' . (string)($targetRow['email'] ?? ''))
            : ('user#' . (int)($targetRow['id'] ?? 0) . ':' . (string)($targetRow['username'] ?? ''));
        $blockScope = ($scopeVendorId === 0) ? 'all' : 'user';

        if (!empty($opts['block_domain'])) {
            $allowPublic = !empty($opts['allow_public_domain']);
            $candidates = array();
            $emailDom = bc_mod_extract_email_domain((string)($targetRow['email'] ?? ''));
            if ($emailDom !== '') {
                $candidates[] = $emailDom;
            }
            if ($targetType === 'vendor') {
                $siteDom = bc_mod_normalize_domain((string)($targetRow['website_url'] ?? ''));
                if ($siteDom !== '' && !in_array($siteDom, $candidates, true)) {
                    $candidates[] = $siteDom;
                }
            }
            $blockedDomains = array();
            foreach ($candidates as $dom) {
                $res = bc_mod_block_domain($db, $scopeVendorId, $dom, $blockScope, $reason, $actor, $targetRef, $allowPublic);
                if (!empty($res['ok'])) {
                    $blockedDomains[] = $res['domain'];
                } elseif (!empty($res['skipped_public'])) {
                    $warnings[] = $res['message'];
                } else {
                    $warnings[] = $res['message'];
                }
            }
            $extraRaw = trim((string)($opts['extra_domains'] ?? ''));
            if ($extraRaw !== '') {
                $extraRes = bc_mod_block_domains_list($db, $scopeVendorId, $extraRaw, $blockScope, $reason, $actor, $targetRef, true);
                $blockedDomains = array_values(array_unique(array_merge($blockedDomains, $extraRes['blocked'])));
                foreach ($extraRes['errors'] as $err) {
                    $warnings[] = $err;
                }
            }
            if (!empty($blockedDomains)) {
                $notes[] = 'Blocked domain(s): ' . implode(', ', $blockedDomains);
            }
        }

        if (!empty($opts['block_ip_pool'])) {
            $collected = ($targetType === 'vendor')
                ? bc_mod_collect_vendor_ips($db, $targetRow)
                : bc_mod_collect_user_ips($db, (int)($targetRow['vendor_id'] ?? $scopeVendorId), $targetRow);
            $poolInputs = $collected['pools'];
            $extraCidrsRaw = trim((string)($opts['extra_cidrs'] ?? ''));
            if ($extraCidrsRaw !== '') {
                foreach (preg_split('/[\s,;]+/', $extraCidrsRaw, -1, PREG_SPLIT_NO_EMPTY) as $cItem) {
                    $poolInputs[] = $cItem;
                }
            }
            $ipRes = bc_mod_block_ip_pools_list($db, $scopeVendorId, $poolInputs, $blockScope, $reason, $actor, $targetRef, $selfIp);
            if (!empty($ipRes['blocked'])) {
                $notes[] = 'Blocked IP pool(s): ' . implode(', ', $ipRes['blocked']);
            }
            foreach ($ipRes['errors'] as $err) {
                $warnings[] = $err;
            }
            if (empty($poolInputs)) {
                $warnings[] = 'No recorded IP addresses were found for this account; supply an IP or CIDR manually if needed.';
            }
        }

        return array('notes' => $notes, 'warnings' => $warnings);
    }
}

if (!function_exists('bc_mod_render_blocked_403')) {
    function bc_mod_render_blocked_403(string $title, string $heading, string $message, string $ref = ''): void
    {
        if (!headers_sent()) {
            http_response_code(403);
        }
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $is_json = (strpos($uri, '/api/') !== false)
            || (strpos(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json') !== false)
            || (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest');
        if ($is_json) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(array(
                'status' => 'error',
                'code' => 'access_blocked',
                'message' => $message,
                'ref' => $ref,
            ));
            exit;
        }
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        $tEsc = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $hEsc = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
        $mEsc = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $rEsc = htmlspecialchars($ref, ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $tEsc . '</title>'
            . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0f172a;color:#e2e8f0;font-family:system-ui,-apple-system,sans-serif;padding:24px;}'
            . '.card{max-width:480px;background:#1e293b;border:1px solid #334155;border-radius:20px;padding:32px;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,.4);}'
            . '.badge{display:inline-block;padding:6px 14px;border-radius:999px;background:rgba(239,68,68,.16);color:#fca5a5;font-weight:700;font-size:12px;letter-spacing:.08em;text-transform:uppercase;margin-bottom:14px;}'
            . 'h1{margin:0 0 10px;font-size:22px;color:#fff;}p{margin:0 0 12px;font-size:14px;line-height:1.6;color:#94a3b8;}code{background:#0f172a;padding:3px 8px;border-radius:6px;color:#f8fafc;}</style></head>'
            . '<body><div class="card"><div class="badge">Access Restricted</div>'
            . '<h1>' . $hEsc . '</h1>'
            . '<p>' . $mEsc . '</p>'
            . ($rEsc !== '' ? '<p><strong>Reference:</strong> <code>' . $rEsc . '</code></p>' : '')
            . '</div></body></html>';
        exit;
    }
}
