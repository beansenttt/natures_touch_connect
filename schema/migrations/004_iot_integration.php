<?php
declare(strict_types=1);

/**
 * Migration 004: IoT integration schema — creates dedicated iot_devices,
 * staff_rfid_cards, iot_environment_logs, and staff_attendance_logs tables.
 * Pure CREATE TABLE IF NOT EXISTS (never alters existing users table).
 */
return static function (PDO $pdo): void {
    // 1. IoT Devices registry
    $pdo->exec("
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

    // 2. Staff RFID Card Bindings (dedicated 1:1 mapping — avoids altering users)
    $pdo->exec("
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

    // 3. DHT22 Temperature & Humidity telemetry logs
    $pdo->exec("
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

    // 4. RFID Staff Attendance logs (including unknown card taps for 1-click onboarding)
    $pdo->exec("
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

    // Seed default ESP32 device entry
    $pdo->exec("
        INSERT IGNORE INTO `iot_devices` (`device_key`, `label`, `location`)
        VALUES ('cafe-main-esp32', 'Main Cafe ESP32 Unit', 'Garden Counter & Greenhouse')
    ");

    // Non-destructively assign the two starter RFID UIDs if neither user nor UID is bound yet
    $starterCards = [
        'admin' => '33 50 70 21',
        'cashier1' => 'FA 2B 33 02',
    ];
    $findUser = $pdo->prepare("SELECT `id` FROM `users` WHERE `username` = ? LIMIT 1");
    $insertCard = $pdo->prepare("INSERT IGNORE INTO `staff_rfid_cards` (`user_id`, `rfid_uid`) VALUES (?, ?)");
    foreach ($starterCards as $username => $uid) {
        $findUser->execute([$username]);
        $uidRow = $findUser->fetchColumn();
        if ($uidRow !== false) {
            $insertCard->execute([(int)$uidRow, $uid]);
        }
    }
};
