<?php
declare(strict_types=1);

// Ensure Philippine Standard Time
date_default_timezone_set('Asia/Manila');

class Database {
    private static ?PDO $instance = null;

    private function __construct() {
    }

    /**
     * Helper to read environment variables from getenv, $_ENV, or $_SERVER
     */
    private static function getEnvVar(string $key, string $default = ''): string {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return (string)$val;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string)$_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return (string)$_SERVER[$key];
        }
        return $default;
    }

    public static function resetInstance(): void {
        self::$instance = null;
    }

    public static function getInstance(): PDO {
        if (self::$instance === null) {
            // Load app configuration from APP_ENV_FILE (e.g. isolated test config) or project .env
            $customEnvFile = self::getEnvVar('APP_ENV_FILE', '');
            $envFile = $customEnvFile !== '' ? $customEnvFile : ((defined('NT_ROOT') ? NT_ROOT : dirname(__DIR__, 2)) . '/.env');
            if (file_exists($envFile) && is_readable($envFile)) {
                $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if ($line === '' || str_starts_with($line, '#')) {
                            continue;
                        }
                        if (str_contains($line, '=')) {
                            [$k, $v] = explode('=', $line, 2);
                            $k = trim($k);
                            $v = trim($v, " \t\n\r\0\x0B\"'");
                            if (!empty($k) && getenv($k) === false) {
                                putenv("{$k}={$v}");
                                $_ENV[$k] = $v;
                            }
                        }
                    }
                }
            }

            $host = self::getEnvVar('DB_HOST', 'localhost');
            $port = self::getEnvVar('DB_PORT', '3306');
            $dbname = self::getEnvVar('DB_NAME', 'natures_touch_db');
            $user = self::getEnvVar('DB_USER', 'root');
            $password = self::getEnvVar('DB_PASSWORD', '');
            $socket = self::getEnvVar('DB_SOCKET', '');
            $charset = 'utf8mb4';

            if (!empty($socket)) {
                $dsn = "mysql:unix_socket={$socket};dbname={$dbname};charset={$charset}";
            } elseif (!empty($port) && $port !== '3306') {
                $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";
            } else {
                $dsn = "mysql:host={$host};dbname={$dbname};charset={$charset}";
            }

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset} COLLATE utf8mb4_unicode_ci",
            ];

            try {
                self::$instance = new PDO($dsn, $user, $password, $options);
                self::$instance->exec("SET time_zone = '+08:00'");
            } catch (PDOException $e) {
                error_log('Database connection failed: ' . $e->getMessage());
                http_response_code(503);
                die('Service temporarily unavailable. Unable to connect to database.');
            }
        }
        return self::$instance;
    }
}
