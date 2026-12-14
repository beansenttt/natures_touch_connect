<?php
declare(strict_types=1);

/**
 * Migration 005: Inventory & Stock Tracking + POS Enhancements + Menu Featured Flag.
 * Completely idempotent and non-destructive — preserves all existing rows.
 */
return static function (PDO $pdo): void {
    $hasColumn = static function (PDO $pdo, string $table, string $column): bool {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ");
        $stmt->execute([$table, $column]);
        return ((int)$stmt->fetchColumn()) > 0;
    };

    $hasIndex = static function (PDO $pdo, string $table, string $indexName): bool {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND INDEX_NAME = ?
        ");
        $stmt->execute([$table, $indexName]);
        return ((int)$stmt->fetchColumn()) > 0;
    };

    // 1. menu_items enhancements: featured flag + per-item inventory tracking
    if (!$hasColumn($pdo, 'menu_items', 'is_featured')) {
        $pdo->exec("ALTER TABLE `menu_items` ADD COLUMN `is_featured` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_deleted`");
    }
    if (!$hasColumn($pdo, 'menu_items', 'track_stock')) {
        $pdo->exec("ALTER TABLE `menu_items` ADD COLUMN `track_stock` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_featured`");
    }
    if (!$hasColumn($pdo, 'menu_items', 'stock_qty')) {
        $pdo->exec("ALTER TABLE `menu_items` ADD COLUMN `stock_qty` INT NOT NULL DEFAULT 0 AFTER `track_stock`");
    }
    if (!$hasColumn($pdo, 'menu_items', 'low_stock_threshold')) {
        $pdo->exec("ALTER TABLE `menu_items` ADD COLUMN `low_stock_threshold` INT NOT NULL DEFAULT 5 AFTER `stock_qty`");
    }
    if (!$hasColumn($pdo, 'menu_items', 'auto_disable_on_zero')) {
        $pdo->exec("ALTER TABLE `menu_items` ADD COLUMN `auto_disable_on_zero` TINYINT(1) NOT NULL DEFAULT 1 AFTER `low_stock_threshold`");
    }
    if (!$hasIndex($pdo, 'menu_items', 'idx_menu_items_is_featured')) {
        $pdo->exec("ALTER TABLE `menu_items` ADD INDEX `idx_menu_items_is_featured` (`is_featured`)");
    }
    if (!$hasIndex($pdo, 'menu_items', 'idx_menu_items_track_stock')) {
        $pdo->exec("ALTER TABLE `menu_items` ADD INDEX `idx_menu_items_track_stock` (`track_stock`, `stock_qty`)");
    }

    // 2. stock_movements audit log table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `stock_movements` (
            `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
            `menu_item_id` INT NOT NULL,
            `order_id` INT NULL DEFAULT NULL,
            `user_id` INT NULL DEFAULT NULL,
            `movement_type` ENUM('restock','sale','void_restore','spoilage','adjustment') NOT NULL,
            `qty_change` INT NOT NULL,
            `before_qty` INT NOT NULL DEFAULT 0,
            `after_qty` INT NOT NULL DEFAULT 0,
            `reason` VARCHAR(160) NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_sm_item_created` (`menu_item_id`, `created_at`),
            INDEX `idx_sm_order_id` (`order_id`),
            INDEX `idx_sm_type` (`movement_type`),
            INDEX `idx_sm_created_at` (`created_at`),
            CONSTRAINT `fk_sm_menu_item` FOREIGN KEY (`menu_item_id`) REFERENCES `menu_items`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 3. orders enhancements: status/void, order_type/table, discounts, GCash ref
    if (!$hasColumn($pdo, 'orders', 'status')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `status` ENUM('completed','voided','refunded') NOT NULL DEFAULT 'completed' AFTER `change_amount`");
    }
    if (!$hasColumn($pdo, 'orders', 'order_type')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `order_type` ENUM('dine_in','take_out') NOT NULL DEFAULT 'dine_in' AFTER `status`");
    }
    if (!$hasColumn($pdo, 'orders', 'table_number')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `table_number` VARCHAR(20) NULL DEFAULT NULL AFTER `order_type`");
    }
    if (!$hasColumn($pdo, 'orders', 'order_notes')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `order_notes` VARCHAR(255) NULL DEFAULT NULL AFTER `table_number`");
    }
    if (!$hasColumn($pdo, 'orders', 'discount_type')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `discount_type` ENUM('none','senior','pwd','promo','custom') NOT NULL DEFAULT 'none' AFTER `discount`");
    }
    if (!$hasColumn($pdo, 'orders', 'discount_id_ref')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `discount_id_ref` VARCHAR(64) NULL DEFAULT NULL AFTER `discount_type`");
    }
    if (!$hasColumn($pdo, 'orders', 'payment_reference')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `payment_reference` VARCHAR(64) NULL DEFAULT NULL AFTER `payment_method`");
    }
    if (!$hasColumn($pdo, 'orders', 'void_reason')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `void_reason` VARCHAR(255) NULL DEFAULT NULL AFTER `order_notes`");
    }
    if (!$hasColumn($pdo, 'orders', 'voided_by')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `voided_by` INT NULL DEFAULT NULL AFTER `void_reason`");
    }
    if (!$hasColumn($pdo, 'orders', 'voided_at')) {
        $pdo->exec("ALTER TABLE `orders` ADD COLUMN `voided_at` DATETIME NULL DEFAULT NULL AFTER `voided_by`");
    }
    if (!$hasIndex($pdo, 'orders', 'idx_orders_status')) {
        $pdo->exec("ALTER TABLE `orders` ADD INDEX `idx_orders_status` (`status`, `created_at`)");
    }

    // 4. order_items enhancements: per-item modifiers/notes
    if (!$hasColumn($pdo, 'order_items', 'item_notes')) {
        $pdo->exec("ALTER TABLE `order_items` ADD COLUMN `item_notes` VARCHAR(160) NULL DEFAULT NULL AFTER `line_total`");
    }
};
