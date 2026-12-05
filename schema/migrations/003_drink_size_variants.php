<?php
declare(strict_types=1);

/**
 * Migration 003: Create menu_item_variants table, add variant_id & size_label
 * to order_items, and populate confirmed drink sizes and official menu prices.
 */
return static function (PDO $pdo): void {
    $dbName = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS menu_item_variants (
            id INT AUTO_INCREMENT PRIMARY KEY,
            menu_item_id INT NOT NULL,
            size_label VARCHAR(40) NOT NULL,
            price DECIMAL(10,2) NOT NULL,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_menu_item_size (menu_item_id, size_label),
            INDEX idx_miv_menu_item (menu_item_id),
            CONSTRAINT fk_miv_menu_item FOREIGN KEY (menu_item_id) REFERENCES menu_items(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $colCheck = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'order_items' AND COLUMN_NAME = ?
    ");

    $colCheck->execute([$dbName, 'variant_id']);
    if ((int)$colCheck->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE order_items ADD COLUMN variant_id INT NULL DEFAULT NULL AFTER menu_item_id");
    }

    $colCheck->execute([$dbName, 'size_label']);
    if ((int)$colCheck->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE order_items ADD COLUMN size_label VARCHAR(40) NULL DEFAULT NULL AFTER variant_id");
    }

    // Confirmed official drink size matrices verified against Nature's Touch menu boards:
    // - Iced Coffee Drinks: Regular 55, Medium 65, Large 75, B1T1 105
    // - Milk Tea: Regular 45, Medium 55, Large 65, B1T1 85
    // - Frappe: Regular 75, Medium 85, Large 95, B1T1 145
    // - Fruit Juice Drink: Regular 29, Medium 39, Large 49, B1T1 55
    // - Fruit Tea with Popping Boba: Regular 45, Medium 55, Large 65, B1T1 85
    // - Creamy Yogurt Drink: Regular 55, Medium 65, Large 75, B1T1 105
    $sizedCatalog = [
        'Iced Spanish Latte (Medium)' => [
            ['Regular', 55.00, 0, 1],
            ['Medium', 65.00, 1, 2],
            ['Large', 75.00, 0, 3],
            ['B1T1', 105.00, 0, 4],
        ],
        'Iced Caramel Macchiato (Medium)' => [
            ['Regular', 55.00, 0, 1],
            ['Medium', 65.00, 1, 2],
            ['Large', 75.00, 0, 3],
            ['B1T1', 105.00, 0, 4],
        ],
        'Iced Mocha (Medium)' => [
            ['Regular', 55.00, 0, 1],
            ['Medium', 65.00, 1, 2],
            ['Large', 75.00, 0, 3],
            ['B1T1', 105.00, 0, 4],
        ],
        'Iced Dark Chocolate (Medium)' => [
            ['Regular', 55.00, 0, 1],
            ['Medium', 65.00, 1, 2],
            ['Large', 75.00, 0, 3],
            ['B1T1', 105.00, 0, 4],
        ],
        'Iced French Vanilla (Medium)' => [
            ['Regular', 55.00, 0, 1],
            ['Medium', 65.00, 1, 2],
            ['Large', 75.00, 0, 3],
            ['B1T1', 105.00, 0, 4],
        ],
        'Iced Espresso (Medium)' => [
            ['Regular', 55.00, 0, 1],
            ['Medium', 65.00, 1, 2],
            ['Large', 75.00, 0, 3],
            ['B1T1', 105.00, 0, 4],
        ],
        'Classic Pearl Milk Tea (Medium)' => [
            ['Regular', 45.00, 0, 1],
            ['Medium', 55.00, 1, 2],
            ['Large', 65.00, 0, 3],
            ['B1T1', 85.00, 0, 4],
        ],
        'Winter Melon Milk Tea (Medium)' => [
            ['Regular', 45.00, 0, 1],
            ['Medium', 55.00, 1, 2],
            ['Large', 65.00, 0, 3],
            ['B1T1', 85.00, 0, 4],
        ],
        'Matcha Green Tea Milk Tea (Medium)' => [
            ['Regular', 45.00, 0, 1],
            ['Medium', 55.00, 1, 2],
            ['Large', 65.00, 0, 3],
            ['B1T1', 85.00, 0, 4],
        ],
        'Okinawa Roasted Milk Tea (Medium)' => [
            ['Regular', 45.00, 0, 1],
            ['Medium', 55.00, 1, 2],
            ['Large', 65.00, 0, 3],
            ['B1T1', 85.00, 0, 4],
        ],
        'Taro Cream Milk Tea (Medium)' => [
            ['Regular', 45.00, 0, 1],
            ['Medium', 55.00, 1, 2],
            ['Large', 65.00, 0, 3],
            ['B1T1', 85.00, 0, 4],
        ],
        'Cookies & Cream Frappe (Medium)' => [
            ['Regular', 75.00, 0, 1],
            ['Medium', 85.00, 1, 2],
            ['Large', 95.00, 0, 3],
            ['B1T1', 145.00, 0, 4],
        ],
        'Dark Chocolate Decadence Frappe (Medium)' => [
            ['Regular', 75.00, 0, 1],
            ['Medium', 85.00, 1, 2],
            ['Large', 95.00, 0, 3],
            ['B1T1', 145.00, 0, 4],
        ],
        'Red Velvet Cheesecake Frappe (Medium)' => [
            ['Regular', 75.00, 0, 1],
            ['Medium', 85.00, 1, 2],
            ['Large', 95.00, 0, 3],
            ['B1T1', 145.00, 0, 4],
        ],
        'Fruit Juice Drink (Medium)' => [
            ['Regular', 29.00, 0, 1],
            ['Medium', 39.00, 1, 2],
            ['Large', 49.00, 0, 3],
            ['B1T1', 55.00, 0, 4],
        ],
        'Fruit Tea with Popping Boba (Medium)' => [
            ['Regular', 45.00, 0, 1],
            ['Medium', 55.00, 1, 2],
            ['Large', 65.00, 0, 3],
            ['B1T1', 85.00, 0, 4],
        ],
        'Creamy Yogurt Drink (Medium)' => [
            ['Regular', 55.00, 0, 1],
            ['Medium', 65.00, 1, 2],
            ['Large', 75.00, 0, 3],
            ['B1T1', 105.00, 0, 4],
        ],
    ];

    $findItem = $pdo->prepare("SELECT id FROM menu_items WHERE name = ? AND is_deleted = 0 LIMIT 1");
    $upsertVariant = $pdo->prepare("
        INSERT INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
        VALUES (?, ?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE
            price = VALUES(price),
            is_default = VALUES(is_default),
            sort_order = VALUES(sort_order),
            is_active = 1
    ");

    foreach ($sizedCatalog as $itemName => $variants) {
        $findItem->execute([$itemName]);
        $itemId = $findItem->fetchColumn();
        if ($itemId !== false) {
            foreach ($variants as [$label, $price, $isDefault, $sortOrder]) {
                $upsertVariant->execute([(int)$itemId, $label, $price, $isDefault, $sortOrder]);
            }
        }
    }
};
