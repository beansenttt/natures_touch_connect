<?php
declare(strict_types=1);

/**
 * Migration 006: Dedicated Cafe Ingredients & Supplies Inventory.
 * Creates `inventory_ingredients` and `ingredient_movements` tables and
 * idempotently seeds all 113 official Nature's Touch Cafe checklist items
 * across 14 sections (only if the table is empty — never overwrites live counts).
 */
return static function (PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `inventory_ingredients` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `section` VARCHAR(64) NOT NULL,
            `category` VARCHAR(64) NOT NULL,
            `name` VARCHAR(120) NOT NULL,
            `stock_qty` INT NOT NULL DEFAULT 0,
            `unit` VARCHAR(30) NOT NULL DEFAULT 'pcs',
            `low_stock_threshold` INT NOT NULL DEFAULT 2,
            `remarks` VARCHAR(160) NULL DEFAULT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_inv_ing_section_name` (`section`, `name`),
            INDEX `idx_inv_ing_section` (`section`, `sort_order`),
            INDEX `idx_inv_ing_stock` (`is_active`, `stock_qty`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `ingredient_movements` (
            `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
            `ingredient_id` INT NOT NULL,
            `user_id` INT NULL DEFAULT NULL,
            `movement_type` ENUM('stock_in','stock_out','spoilage','adjustment') NOT NULL,
            `qty_change` INT NOT NULL,
            `before_qty` INT NOT NULL DEFAULT 0,
            `after_qty` INT NOT NULL DEFAULT 0,
            `shift` ENUM('AM','PM','ANY') NOT NULL DEFAULT 'ANY',
            `remarks` VARCHAR(160) NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_ing_mv_item_created` (`ingredient_id`, `created_at`),
            INDEX `idx_ing_mv_type` (`movement_type`),
            INDEX `idx_ing_mv_created` (`created_at`),
            CONSTRAINT `fk_ing_mv_ingredient` FOREIGN KEY (`ingredient_id`) REFERENCES `inventory_ingredients`(`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Seed official 113-item checklist ONLY when the table is empty
    $count = (int)$pdo->query("SELECT COUNT(*) FROM `inventory_ingredients`")->fetchColumn();
    if ($count > 0) {
        return;
    }

    // [section, category, name, stock_qty, unit, low_stock_threshold, remarks]
    $seed = [
        // 1. MILKTEA / FRAPPE POWDER (17)
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Matcha', 6, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Hazelnut', 4, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Taro', 3, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Taro Purple', 4, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Red Velvet', 3, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Cheesecake', 9, 'packs', 2, '7+1+1'],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Chocolate', 8, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Dark Choco', 3, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Avocado', 4, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Cookies & Cream', 2, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Winter Melon', 3, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Okinawa', 5, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Black Forest', 1, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Vanilla Ice Cream', 2, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Mango Powder', 2, 'packs', 2, null],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Strawberry Powder', 0, 'packs', 2, 'Needs recount / out'],
        ['MILKTEA / FRAPPE POWDER', 'Milk Tea/Frappe', 'Frappe Base', 18, 'packs', 2, null],

        // 2. COFFEE POWDER / SYRUP (10)
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Espresso', 10, 'packs', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Nescafe', 4, 'packs', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Coffee Macchiato', 3, 'packs', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Caramel Macchiato', 2, 'packs', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Caramel Syrup', 5, 'bottles', 2, '2+3'],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Chocolate Syrup', 4, 'bottles', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Hazelnut Syrup', 4, 'bottles', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Biscoff Syrup', 1, 'bottles', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Mint / Matcha Syrup', 1, 'bottles', 2, null],
        ['COFFEE POWDER / SYRUP', 'Coffee', 'Matcha Syrup (Matchup)', 5, 'bottles', 2, null],

        // 3. HOT / COLD POWDER & TEA (5)
        ['HOT / COLD POWDER & TEA', 'Hot/Cold Powder', 'Kitkat', 4, 'packs', 2, null],
        ['HOT / COLD POWDER & TEA', 'Hot/Cold Powder', 'Matcha', 2, 'packs', 2, null],
        ['HOT / COLD POWDER & TEA', 'Tea', 'Black Tea', 5, 'packs', 2, null],
        ['HOT / COLD POWDER & TEA', 'Refreshers', 'Cucumber', 1, 'packs', 2, null],
        ['HOT / COLD POWDER & TEA', 'Refreshers', 'Pink Lemonade', 1, 'packs', 2, null],

        // 4. TOPPINGS & SINKERS (6)
        ['TOPPINGS & SINKERS', 'Frappe/Specialty Drinks', 'Boba', 1, 'packs', 2, null],
        ['TOPPINGS & SINKERS', 'Frappe/Specialty Drinks', 'Tapioca', 2, 'packs', 2, null],
        ['TOPPINGS & SINKERS', 'Frappe/Specialty Drinks', 'Nata', 2, 'packs', 2, null],
        ['TOPPINGS & SINKERS', 'Frappe/Specialty Drinks', 'Fruit Jelly', 3, 'packs', 2, null],
        ['TOPPINGS & SINKERS', 'Frappe/Specialty Drinks', 'Coffee Jelly', 2, 'packs', 2, null],
        ['TOPPINGS & SINKERS', 'Frappe/Specialty Drinks', 'Speculoos', 1, 'packs', 2, null],

        // 5. FRUIT JUICE SYRUP & JAMS (14)
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Honeydew Melon', 1, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Kiwi Syrup', 2, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Strawberry Syrup (p.4)', 3, 'bottles', 2, '2+1'],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Strawberry Syrup (p.5)', 1, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Blueberry Syrup', 4, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Grapes Syrup', 4, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Orange Syrup', 2, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Yogurt Syrup', 3, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Honey Peach', 1, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Mango', 1, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Fruit Juice/Fruit Tea', 'Winter Melon', 1, 'bottles', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Jam', 'Soya Jam', 0, 'jars', 2, 'Needs recount / out'],
        ['FRUIT JUICE SYRUP & JAMS', 'Jam', 'Blueberry Jam', 2, 'jars', 2, null],
        ['FRUIT JUICE SYRUP & JAMS', 'Jam', 'Strawberry Jam', 1, 'jars', 2, null],

        // 6. DAIRY & MILK BASES (4)
        ['DAIRY & MILK BASES', 'Dairy', 'Fresh Milk', 55, 'cartons', 5, null],
        ['DAIRY & MILK BASES', 'Dairy', 'Whipping Cream', 12, 'cartons', 3, null],
        ['DAIRY & MILK BASES', 'Dairy', 'Condensed Milk', 12, 'cans', 3, null],
        ['DAIRY & MILK BASES', 'Dairy', 'Evaporada', 10, 'cans', 3, null],

        // 7. EMPANADA (5)
        ['EMPANADA', 'Empanada', 'Chicken', 4, 'packs', 2, null],
        ['EMPANADA', 'Empanada', 'Cheesy Tuna', 4, 'packs', 2, null],
        ['EMPANADA', 'Empanada', 'Spicy Beef', 2, 'packs', 2, null],
        ['EMPANADA', 'Empanada', 'Spicy Tuna', 2, 'packs', 2, null],
        ['EMPANADA', 'Empanada', 'Empanada (No Tag)', 6, 'packs', 2, null],

        // 8. BUCHI (1)
        ['BUCHI', 'Buchi', 'Buchi Mongo', 4, 'packs', 2, null],

        // 9. COLD FOOD / FREEZER (16)
        ['COLD FOOD / FREEZER', 'Cold Food', 'Tonkatsu', 15, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Mozza Stick', 16, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Poppers', 15, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Chicken Mozza', 10, 'packs', 2, 'Freezer'],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Ebi Tempura', 8, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Veggies', 4, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Crinkles', 8, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Orig Fries', 5, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Potato Wedges', 1, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Hungarian', 6, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Chicken Fillet with Cheese', 5, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Longganisa', 9, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Siomai', 2, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Lumpia', 5, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Breast Chicken', 6, 'packs', 2, null],
        ['COLD FOOD / FREEZER', 'Cold Food', 'Onion', 1, 'packs', 2, null],

        // 10. BREAD, PASTRIES & SNACKS (5)
        ['BREAD, PASTRIES & SNACKS', 'Bread/Pastry', 'Tinapay', 11, 'packs', 2, null],
        ['BREAD, PASTRIES & SNACKS', 'Bread/Pastry', 'Croffles', 5, 'packs', 2, null],
        ['BREAD, PASTRIES & SNACKS', 'Bread/Pastry', 'Churros', 12, 'packs', 2, null],
        ['BREAD, PASTRIES & SNACKS', 'Bread/Pastry', 'Pancake', 6, 'packs', 2, null],
        ['BREAD, PASTRIES & SNACKS', 'Snacks', 'Nachos', 40, 'packs', 5, 'packs'],

        // 11. NOODLES (6)
        ['NOODLES', 'Noodles', 'Buldak Carbo', 6, 'packs', 2, null],
        ['NOODLES', 'Noodles', 'Red Buldak', 1, 'packs', 2, null],
        ['NOODLES', 'Noodles', 'Cheese Buldak', 1, 'packs', 2, null],
        ['NOODLES', 'Noodles', 'Buldak Cup Cheese', 14, 'cups', 2, null],
        ['NOODLES', 'Noodles', 'Cup Noodles Yellow', 2, 'cups', 2, null],
        ['NOODLES', 'Noodles', 'Cup Noodles Red', 1, 'cups', 2, null],

        // 12. CHEESE, SAUCES, SPREADS & SEASONINGS (10)
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Cheese', 'Slice Cheese', 4, 'packs', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Cheese', 'Jersey Cheese', 9, 'packs', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Sauce', 'Cheese Sauce', 4, 'packs', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Sauce', 'Mayo', 5, 'packs', 2, '2 big, 3 small'],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Sauce', 'Ketchup', 8, 'bottles', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Spread', 'Hazelnut Spread', 2, 'jars', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Seasoning', 'Sour Cream', 5, 'packs', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Seasoning', 'Chili BBQ', 2, 'packs', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Seasoning', 'BBQ', 2, 'packs', 2, null],
        ['CHEESE, SAUCES, SPREADS & SEASONINGS', 'Other', 'Delico', 9, 'packs', 2, '5+4'],

        // 13. BOTTLED & CANNED DRINKS (9)
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Sprite', 15, 'pcs', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Royal', 15, 'pcs', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Coke Mismo', 8, 'pcs', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Coke Can', 17, 'cans', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Cherry Coke', 9, 'cans', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Water', 6, 'bottles', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Bundaberg Lemonade', 10, 'bottles', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Guava', 9, 'bottles', 3, null],
        ['BOTTLED & CANNED DRINKS', 'Drinks', 'Ginger Beer', 10, 'bottles', 3, null],

        // 14. CUPS & PACKAGING (5)
        ['CUPS & PACKAGING', 'Packaging', 'Small Cup', 6, 'pack', 2, 'pack'],
        ['CUPS & PACKAGING', 'Packaging', 'M Cup', 9, 'pack', 2, 'pack'],
        ['CUPS & PACKAGING', 'Packaging', 'L Cup', 22, 'packs', 3, 'packs'],
        ['CUPS & PACKAGING', 'Packaging', 'Wax Paper', 3, 'packs', 2, null],
        ['CUPS & PACKAGING', 'Packaging', 'Take Out Box', 3, 'packs', 2, null],
    ];

    $ins = $pdo->prepare("
        INSERT IGNORE INTO `inventory_ingredients`
        (`section`, `category`, `name`, `stock_qty`, `unit`, `low_stock_threshold`, `remarks`, `sort_order`, `is_active`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
    ");

    $order = 1;
    foreach ($seed as $row) {
        $ins->execute([
            $row[0], $row[1], $row[2], $row[3], $row[4], $row[5], $row[6], $order++
        ]);
    }
};
