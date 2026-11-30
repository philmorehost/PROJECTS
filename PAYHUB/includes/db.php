<?php
require_once __DIR__ . '/config.php';

class Database {
    private static $pdo = null;
    private static $schemaChecked = false;

    public static function connect() {
        if (self::$pdo === null) {
            try {
                $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
                self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                ]);
            } catch (PDOException $e) {
                error_log('[PayHub DB] Connection failed: ' . $e->getMessage());
                http_response_code(503);
                die("Service temporarily unavailable.");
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
            $appliedCount = 0;
            $check = $pdo->query("SHOW TABLES LIKE 'schema_migrations'");
            if ($check && $check->fetchColumn()) {
                $cntStmt = $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE filename LIKE '20261118_%'");
                $appliedCount = (int)$cntStmt->fetchColumn();
            }
            if ($appliedCount < 7) {
                $helper = __DIR__ . '/../install/schema-autoheal.php';
                if (is_file($helper)) {
                    require_once $helper;
                    $autoPdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => true,
                    ]);
                    payhub_install_apply_migrations($autoPdo);
                }
            }
        } catch (Throwable $e) {
            error_log('[PayHub] Runtime schema auto-heal failed: ' . $e->getMessage());
        }
    }
}
?>
