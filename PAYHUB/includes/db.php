<?php
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}

class Database {
    private static $pdo = null;
    private static $schemaChecked = false;

    public static function connect() {
        if (self::$pdo === null) {
            if (!file_exists(__DIR__ . '/config.php')) {
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    $base = defined('BASE_URL') ? BASE_URL : '/';
                    header('Location: ' . $base . 'install/index.php');
                    exit;
                }
                throw new RuntimeException('PayHub database is not configured yet.');
            }
            require_once __DIR__ . '/config.php';

            $port = defined('DB_PORT') && DB_PORT !== '' ? (int)DB_PORT : 3306;
            // Use TCP (127.0.0.1) not socket — localhost tries /var/lib/mysql/mysql.sock which fails on this host
            $host = defined('DB_HOST') && DB_HOST !== '' ? DB_HOST : '127.0.0.1';
            $buildDsn = static function(string $h) use ($port): string {
                // When host is an IP, PDO uses TCP; when 'localhost' PDO may still try socket — we keep that fallback path
                return 'mysql:host=' . $h . ';port=' . $port . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            };
            $attemptHosts = [$host];
            if (strtolower($host) === 'localhost') $attemptHosts[] = '127.0.0.1';
            if (strtolower($host) === '127.0.0.1') $attemptHosts[] = 'localhost';
            $lastErr = null;
            foreach ($attemptHosts as $tryHost) {
                try {
                    $dsn = $buildDsn($tryHost);
                    $opts = [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => true,
                    ];
                    if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
                        $opts[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
                    }
                    self::$pdo = new PDO($dsn, DB_USER, DB_PASS, $opts);
                    if ($tryHost !== $host) error_log('[PayHub DB] Connected via fallback host ' . $tryHost . ' (primary ' . $host . ' failed: ' . $lastErr . ')');
                    break;
                } catch (PDOException $e) {
                    $lastErr = $e->getMessage();
                    error_log('[PayHub DB] Connection failed (' . $tryHost . ':' . $port . '): ' . $lastErr);
                    if (stripos($lastErr, 'mysql.sock') !== false) continue; // socket path wrong → try TCP
                    if (stripos($lastErr, '2002') !== false || stripos($lastErr, 'HY000') !== false) {
                        // transient — try next host
                        continue;
                    }
                    break;
                }
            }
            if (self::$pdo === null) {
                error_log('[PayHub DB] All hosts failed. Last: ' . $lastErr . ' — Hint: on cPanel set DB_HOST=127.0.0.1 (not localhost), verify DB_NAME/DB_USER exists and DB user has remote/host privileges, and that mysql is listening on 127.0.0.1:3306 (not socket-only). Do NOT put DB credentials in code comments.');
                if (PHP_SAPI !== 'cli' && !headers_sent()) http_response_code(503);
                // Show operator fix, not raw PDO message (which may leak host)
                die('Database unavailable — operator: check DB_HOST=127.0.0.1 (not localhost), DB name/user, and that MySQL is running on 127.0.0.1:3306.');
            }
        }

        if (!self::$schemaChecked && self::$pdo instanceof PDO && !self::$pdo->inTransaction()) {
            self::$schemaChecked = true;
            self::autoHealSchema(self::$pdo);
        }

        return self::$pdo;
    }

    private static function autoHealSchema(PDO $pdo): void {
        try {
            $needsHeal = false;
            try {
                $chk = $pdo->query('SELECT COUNT(*) FROM schema_migrations_applied');
                $appliedCount = $chk ? (int)$chk->fetchColumn() : 0;
                if ($chk) {
                    $chk->closeCursor();
                }
                if ($appliedCount < 7) {
                    $needsHeal = true;
                }
            } catch (Throwable $probeErr) {
                $needsHeal = true;
            }

            if ($needsHeal) {
                $helper = __DIR__ . '/../install/schema-autoheal.php';
                if (is_file($helper)) {
                    require_once $helper;
                    if (function_exists('payhub_install_apply_migrations')) {
                        $healOpts = [
                            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                            PDO::ATTR_EMULATE_PREPARES => true,
                        ];
                        if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
                            $healOpts[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
                        }
                        $h = defined('DB_HOST') && DB_HOST !== '' ? DB_HOST : '127.0.0.1'; $prt = defined('DB_PORT') && DB_PORT !== '' ? (int)DB_PORT : 3306; $autoPdo = new PDO('mysql:host=' . $h . ';port=' . $prt . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, $healOpts);
                        payhub_install_apply_migrations($autoPdo);
                        $autoPdo = null;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[PayHub] Runtime schema auto-heal failed: ' . $e->getMessage());
        }
    }
}
