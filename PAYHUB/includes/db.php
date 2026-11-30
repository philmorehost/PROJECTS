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

            try {
                $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
                $opts = [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => true,
                ];
                if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
                    $opts[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
                }
                self::$pdo = new PDO($dsn, DB_USER, DB_PASS, $opts);
            } catch (PDOException $e) {
                error_log('[PayHub DB] Connection failed: ' . $e->getMessage());
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    http_response_code(503);
                }
                die('Service temporarily unavailable.');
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
                        $autoPdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, $healOpts);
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
