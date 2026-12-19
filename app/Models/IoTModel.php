<?php
declare(strict_types=1);

/**
 * Nature's Touch Connect — IoT Integration Helper
 * Handles ESP32 device authentication, RFID UID normalization,
 * non-destructive table bootstrap (zero ALTER TABLE on existing tables),
 * and live climate/attendance queries.
 */

const NT_DEFAULT_IOT_KEY = 'nt_iot_dev_key_change_in_production';
const NT_IOT_ONLINE_THRESHOLD_SEC = 300; // 5 minutes
const NT_RFID_TAP_COOLDOWN_SEC = 10;     // 10s server-side double-tap protection

function getIotEnvVar(string $key, string $default = ''): string {
    $val = getenv($key);
    if ($val !== false && trim((string)$val) !== '') {
        return trim((string)$val);
    }
    if (isset($_ENV[$key]) && trim((string)$_ENV[$key]) !== '') {
        return trim((string)$_ENV[$key]);
    }
    if (isset($_SERVER[$key]) && trim((string)$_SERVER[$key]) !== '') {
        return trim((string)$_SERVER[$key]);
    }
    return $default;
}

function getIotApiKey(): string {
    $envFile = getIotEnvVar('APP_ENV_FILE', '') ?: ((defined('NT_ROOT') ? NT_ROOT : dirname(__DIR__, 2)) . '/.env');
    if (file_exists($envFile) && is_readable($envFile)) {
        $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if ($k === 'IOT_API_KEY' && $v !== '' && getenv($k) === false) {
                    putenv("{$k}={$v}");
                    $_ENV[$k] = $v;
                }
            }
        }
    }
    return getIotEnvVar('IOT_API_KEY', NT_DEFAULT_IOT_KEY);
}

/**
 * Authenticates an ESP32 / IoT HTTP request using X-IOT-KEY or Bearer token.
 * Exits with HTTP 401 JSON if invalid.
 */
function requireIotDeviceAuth(): void {
    $provided = '';
    if (!empty($_SERVER['HTTP_X_IOT_KEY'])) {
        $provided = trim((string)$_SERVER['HTTP_X_IOT_KEY']);
    } elseif (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = trim((string)$_SERVER['HTTP_AUTHORIZATION']);
        if (stripos($auth, 'Bearer ') === 0) {
            $provided = trim(substr($auth, 7));
        }
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strtolower((string)$k) === 'x-iot-key') {
                    $provided = trim((string)$v);
                    break;
                }
            }
        }
    }

    $expected = getIotApiKey();
    if ($provided === '' || !hash_equals($expected, $provided)) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'success' => false,
            'message' => 'Unauthorized IoT device key.'
        ]);
        exit;
    }
}

/**
 * Normalizes an RFID UID into uppercase space-separated hex bytes (e.g. "33 50 70 21").
 * Returns null if the input is empty or not a valid 4..10-byte hex UID.
 */
function normalizeRfidUid(?string $raw): ?string {
    if ($raw === null) {
        return null;
    }
    $clean = strtoupper(trim($raw));
    if ($clean === '') {
        return null;
    }
    $hexOnly = preg_replace('/[^0-9A-F]/', '', $clean) ?? '';
    $len = strlen($hexOnly);
    if ($len < 8 || $len > 20 || ($len % 2) !== 0) {
        return null;
    }
    return implode(' ', str_split($hexOnly, 2));
}

/**
 * Safely ensures all IoT tables exist using pure CREATE TABLE IF NOT EXISTS.
 * Never runs ALTER TABLE on existing tables (prevents MariaDB 10.4 instant-ALTER issues).
 */
function ensureIotTables(?PDO $db = null): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }
    try {
        if ($db === null) {
            require_once dirname(__DIR__) . '/Core/Database.php';
            $db = Database::getInstance();
        }
        if ($db->inTransaction()) {
            return;
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS `iot_devices` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `device_key` VARCHAR(64) UNIQUE NOT NULL,
                `label` VARCHAR(100) NOT NULL DEFAULT 'Main Cafe ESP32',
                `location` VARCHAR(100) NOT NULL DEFAULT 'Garden Counter & Greenhouse',
                `firmware_version` VARCHAR(32) NULL DEFAULT NULL,
                `last_ip` VARCHAR(45) NULL DEFAULT NULL,
                `last_seen_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `staff_rfid_cards` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT UNIQUE NOT NULL,
                `rfid_uid` VARCHAR(32) UNIQUE NOT NULL,
                `assigned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_rfid_user_id` (`user_id`),
                INDEX `idx_rfid_uid` (`rfid_uid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `iot_environment_logs` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `device_key` VARCHAR(64) NOT NULL DEFAULT 'cafe-main-esp32',
                `temperature_c` DECIMAL(5,2) NOT NULL,
                `humidity_pct` DECIMAL(5,2) NOT NULL,
                `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_iot_env_recorded_at` (`recorded_at`),
                INDEX `idx_iot_env_device` (`device_key`, `recorded_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `staff_attendance_logs` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NULL DEFAULT NULL,
                `rfid_uid` VARCHAR(32) NOT NULL,
                `staff_name` VARCHAR(100) NOT NULL DEFAULT 'Unknown Card',
                `action` ENUM('TIME_IN','TIME_OUT','UNKNOWN') NOT NULL,
                `device_key` VARCHAR(64) NOT NULL DEFAULT 'cafe-main-esp32',
                `tapped_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_att_tapped_at` (`tapped_at`),
                INDEX `idx_att_user_tapped` (`user_id`, `tapped_at`),
                INDEX `idx_att_uid_tapped` (`rfid_uid`, `tapped_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            INSERT IGNORE INTO `iot_devices` (`device_key`, `label`, `location`)
            VALUES ('cafe-main-esp32', 'Main Cafe ESP32 Unit', 'Garden Counter & Greenhouse')
        ");

        $ensured = true;
    } catch (Throwable $e) {
        error_log('ensureIotTables error: ' . $e->getMessage());
    }
}

/**
 * Updates device heartbeat metadata safely.
 */
function upsertIotDeviceHeartbeat(PDO $db, string $deviceKey, ?string $firmware = null, ?string $ip = null): void {
    $safeKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', $deviceKey) ?: 'cafe-main-esp32';
    $safeKey = substr($safeKey, 0, 64);
    $safeFw = $firmware !== null ? substr(trim($firmware), 0, 32) : null;
    $safeIp = $ip !== null ? substr(trim($ip), 0, 45) : null;

    $stmt = $db->prepare("
        INSERT INTO `iot_devices` (`device_key`, `label`, `firmware_version`, `last_ip`, `last_seen_at`)
        VALUES (?, 'Main Cafe ESP32 Unit', ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            `firmware_version` = COALESCE(VALUES(`firmware_version`), `firmware_version`),
            `last_ip` = COALESCE(VALUES(`last_ip`), `last_ip`),
            `last_seen_at` = NOW()
    ");
    $stmt->execute([$safeKey, $safeFw, $safeIp]);
}

/**
 * Returns botanical comfort label, badge style, and greenhouse alert flag.
 */
function getGardenComfortMeta(float $tempC, float $humPct): array {
    if ($tempC >= 33.0) {
        return [
            'label' => 'Warm Peak Heat',
            'tone' => 'terracotta',
            'icon' => 'bi-sun-fill',
            'alert' => true,
            'advice' => 'Greenhouse warm — consider extra ventilation or misting.'
        ];
    }
    if ($tempC <= 21.5) {
        return [
            'label' => 'Cool Mountain Air',
            'tone' => 'info',
            'icon' => 'bi-wind',
            'alert' => false,
            'advice' => 'Crisp Nasugbu highland breeze — ideal for hot coffee.'
        ];
    }
    if ($humPct >= 78.0) {
        return [
            'label' => 'Lush Tropical Humidity',
            'tone' => 'sage',
            'icon' => 'bi-droplet-half',
            'alert' => false,
            'advice' => 'High tropical moisture — thriving conditions for greenhouse plants.'
        ];
    }
    if ($tempC >= 29.0) {
        return [
            'label' => 'Warm Sunny Garden',
            'tone' => 'gold',
            'icon' => 'bi-brightness-high-fill',
            'alert' => false,
            'advice' => 'Warm sunny garden weather — great for iced drinks & frappes.'
        ];
    }
    return [
        'label' => 'Ideal Garden Breeze',
        'tone' => 'success',
        'icon' => 'bi-flower1',
        'alert' => false,
        'advice' => 'Comfortable outdoor & greenhouse conditions.'
    ];
}

/**
 * Fetches latest environment reading + online status (fault-tolerant fallback).
 */
function getLatestEnvironmentReading(PDO $db): array {
    $fallback = [
        'has_reading' => false,
        'online' => false,
        'temperature_c' => null,
        'humidity_pct' => null,
        'recorded_at' => null,
        'age_sec' => null,
        'comfort' => [
            'label' => 'Sensor Standby',
            'tone' => 'neutral',
            'icon' => 'bi-broadcast',
            'alert' => false,
            'advice' => 'Waiting for ESP32 DHT22 telemetry.'
        ],
        'device' => null
    ];

    try {
        ensureIotTables($db);

        $envStmt = $db->query("
            SELECT `id`, `device_key`, `temperature_c`, `humidity_pct`, `recorded_at`,
                   TIMESTAMPDIFF(SECOND, `recorded_at`, NOW()) AS age_sec
            FROM `iot_environment_logs`
            ORDER BY `recorded_at` DESC, `id` DESC
            LIMIT 1
        ");
        $row = $envStmt->fetch(PDO::FETCH_ASSOC);

        $devStmt = $db->query("
            SELECT `device_key`, `label`, `location`, `firmware_version`, `last_ip`, `last_seen_at`,
                   TIMESTAMPDIFF(SECOND, `last_seen_at`, NOW()) AS seen_age_sec
            FROM `iot_devices`
            ORDER BY `last_seen_at` DESC
            LIMIT 1
        ");
        $device = $devStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $seenAge = ($device && $device['seen_age_sec'] !== null) ? (int)$device['seen_age_sec'] : null;
        $readingAge = ($row && $row['age_sec'] !== null) ? (int)$row['age_sec'] : null;
        $effectiveAge = $seenAge !== null ? $seenAge : $readingAge;
        $isOnline = ($effectiveAge !== null && $effectiveAge <= NT_IOT_ONLINE_THRESHOLD_SEC);

        if (!$row) {
            $fallback['online'] = $isOnline;
            $fallback['age_sec'] = $effectiveAge;
            $fallback['device'] = $device;
            return $fallback;
        }

        $temp = round((float)$row['temperature_c'], 1);
        $hum = round((float)$row['humidity_pct'], 1);
        $comfort = getGardenComfortMeta($temp, $hum);

        return [
            'has_reading' => true,
            'online' => $isOnline,
            'temperature_c' => $temp,
            'humidity_pct' => $hum,
            'recorded_at' => (string)$row['recorded_at'],
            'age_sec' => $readingAge,
            'comfort' => $comfort,
            'device' => $device
        ];
    } catch (Throwable $e) {
        error_log('getLatestEnvironmentReading error: ' . $e->getMessage());
        return $fallback;
    }
}

/**
 * Returns currently clocked-in staff today & RFID-enrolled count (fault-tolerant).
 */
function getLiveClockedInSummary(PDO $db): array {
    try {
        ensureIotTables($db);

        $totalActiveStaff = (int)$db->query("SELECT COUNT(*) FROM `users` WHERE `is_active` = 1")->fetchColumn();
        $enrolledStaff = (int)$db->query("
            SELECT COUNT(*) FROM `staff_rfid_cards` c
            INNER JOIN `users` u ON u.id = c.user_id
            WHERE u.is_active = 1
        ")->fetchColumn();

        $stmt = $db->query("
            SELECT l.user_id, l.rfid_uid, l.action, l.tapped_at,
                   u.full_name, u.username, u.role
            FROM `staff_attendance_logs` l
            INNER JOIN (
                SELECT `user_id`, MAX(`id`) AS max_id
                FROM `staff_attendance_logs`
                WHERE `user_id` IS NOT NULL
                  AND `action` IN ('TIME_IN', 'TIME_OUT')
                  AND DATE(`tapped_at`) = CURDATE()
                GROUP BY `user_id`
            ) latest ON l.id = latest.max_id
            INNER JOIN `users` u ON u.id = l.user_id
            WHERE l.action = 'TIME_IN'
            ORDER BY l.tapped_at ASC
        ");
        $clockedIn = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'in_count' => count($clockedIn),
            'enrolled_count' => $enrolledStaff > 0 ? $enrolledStaff : $totalActiveStaff,
            'total_staff' => $totalActiveStaff,
            'on_duty' => $clockedIn
        ];
    } catch (Throwable $e) {
        error_log('getLiveClockedInSummary error: ' . $e->getMessage());
        return [
            'in_count' => 0,
            'enrolled_count' => 0,
            'total_staff' => 0,
            'on_duty' => []
        ];
    }
}
