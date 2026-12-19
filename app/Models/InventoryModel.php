<?php
declare(strict_types=1);

/**
 * Nature's Touch Connect — Inventory, Stock Movements & Enhanced Schema Helper.
 * Provides idempotent runtime schema bootstrap, atomic stock adjustments,
 * low-stock alerting queries, and stock restoration on order voids/refunds.
 */

function ensureEnhancedSchema(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) {
        return;
    }

    // Fast check: if stock_movements, inventory_ingredients, orders.status, menu_items.is_featured, and order_items.item_notes exist
    try {
        $chk = $pdo->query("
            SELECT
                (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_movements') AS has_sm,
                (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventory_ingredients') AS has_ing,
                (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ingredient_movements') AS has_ing_mv,
                (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'status') AS has_ost,
                (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'menu_items' AND COLUMN_NAME = 'is_featured') AS has_feat,
                (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_items' AND COLUMN_NAME = 'item_notes') AS has_notes
        ")->fetch(PDO::FETCH_ASSOC);

        if (
            $chk
            && (int)$chk['has_sm'] === 1
            && (int)$chk['has_ing'] === 1
            && (int)$chk['has_ing_mv'] === 1
            && (int)$chk['has_ost'] === 1
            && (int)$chk['has_feat'] === 1
            && (int)$chk['has_notes'] === 1
        ) {
            $ensured = true;
            return;
        }
    } catch (\Throwable $e) {
        // Proceed to run migration callables
    }

    foreach (['005_inventory_pos_enhancements.php', '006_ingredient_inventory.php'] as $mf) {
        $migrationFile = (defined('NT_ROOT') ? NT_ROOT : dirname(__DIR__, 2)) . '/schema/migrations/' . $mf;
        if (file_exists($migrationFile)) {
            $migration = require $migrationFile;
            if (is_callable($migration)) {
                $migration($pdo);
            }
        }
    }
    $ensured = true;
}

/**
 * Returns summary metrics and list of low/out-of-stock tracked items for Admin Dashboard & Inventory.
 */
function getInventorySummary(PDO $pdo): array {
    ensureEnhancedSchema($pdo);

    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_items,
            SUM(CASE WHEN track_stock = 1 THEN 1 ELSE 0 END) AS tracked_count,
            SUM(CASE WHEN track_stock = 1 AND stock_qty <= 0 THEN 1 ELSE 0 END) AS out_of_stock_count,
            SUM(CASE WHEN track_stock = 1 AND stock_qty > 0 AND stock_qty <= low_stock_threshold THEN 1 ELSE 0 END) AS low_stock_count,
            COALESCE(SUM(CASE WHEN track_stock = 1 THEN stock_qty ELSE 0 END), 0) AS total_units
        FROM menu_items
        WHERE is_deleted = 0
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $lowItems = $pdo->query("
        SELECT m.id, m.name, m.stock_qty, m.low_stock_threshold, m.is_available, m.image_url, c.name AS category_name
        FROM menu_items m
        JOIN categories c ON m.category_id = c.id
        WHERE m.is_deleted = 0
          AND m.track_stock = 1
          AND m.stock_qty <= m.low_stock_threshold
        ORDER BY m.stock_qty ASC, m.name ASC
        LIMIT 25
    ")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'total_items'        => (int)($stats['total_items'] ?? 0),
        'tracked_count'      => (int)($stats['tracked_count'] ?? 0),
        'out_of_stock_count' => (int)($stats['out_of_stock_count'] ?? 0),
        'low_stock_count'    => (int)($stats['low_stock_count'] ?? 0),
        'alert_count'        => (int)($stats['out_of_stock_count'] ?? 0) + (int)($stats['low_stock_count'] ?? 0),
        'total_units'        => (int)($stats['total_units'] ?? 0),
        'low_items'          => $lowItems,
    ];
}

/**
 * Atomically adjusts stock for a menu item and writes an immutable stock_movements record.
 * Caller may wrap in a transaction; if not already in a transaction, this method manages one.
 *
 * @return array{before_qty:int, after_qty:int, item_name:string, is_available:int}
 */
function adjustMenuItemStock(
    PDO $pdo,
    int $menuItemId,
    int $delta,
    string $movementType,
    ?int $userId = null,
    ?int $orderId = null,
    ?string $reason = null,
    bool $autoEnableOnRestock = true
): array {
    ensureEnhancedSchema($pdo);

    $allowedTypes = ['restock', 'sale', 'void_restore', 'spoilage', 'adjustment'];
    if (!in_array($movementType, $allowedTypes, true)) {
        throw new InvalidArgumentException("Invalid stock movement type: {$movementType}");
    }

    $manageTx = !$pdo->inTransaction();
    if ($manageTx) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("
            SELECT id, name, track_stock, stock_qty, low_stock_threshold, auto_disable_on_zero, is_available
            FROM menu_items
            WHERE id = ? AND is_deleted = 0
            FOR UPDATE
        ");
        $stmt->execute([$menuItemId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$item) {
            throw new RuntimeException("Menu item #{$menuItemId} not found.");
        }

        $beforeQty = (int)$item['stock_qty'];
        $afterQty = $beforeQty + $delta;

        if ($afterQty < 0) {
            throw new RuntimeException(
                sprintf("Insufficient stock for '%s' (available: %d, requested change: %d).", $item['name'], $beforeQty, $delta)
            );
        }

        $newAvailable = (int)$item['is_available'];
        if ($afterQty === 0 && (int)$item['auto_disable_on_zero'] === 1 && (int)$item['track_stock'] === 1) {
            $newAvailable = 0;
        } elseif ($afterQty > 0 && $beforeQty === 0 && $autoEnableOnRestock && in_array($movementType, ['restock', 'void_restore', 'adjustment'], true)) {
            $newAvailable = 1;
        }

        $upd = $pdo->prepare("UPDATE menu_items SET stock_qty = ?, is_available = ? WHERE id = ?");
        $upd->execute([$afterQty, $newAvailable, $menuItemId]);

        $ins = $pdo->prepare("
            INSERT INTO stock_movements (menu_item_id, order_id, user_id, movement_type, qty_change, before_qty, after_qty, reason)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $menuItemId,
            $orderId,
            $userId,
            $movementType,
            $delta,
            $beforeQty,
            $afterQty,
            $reason !== null ? mb_substr(trim($reason), 0, 160) : null,
        ]);

        if ($manageTx) {
            $pdo->commit();
        }

        return [
            'before_qty'   => $beforeQty,
            'after_qty'    => $afterQty,
            'item_name'    => (string)$item['name'],
            'is_available' => $newAvailable,
        ];
    } catch (\Throwable $e) {
        if ($manageTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Idempotently restores tracked stock when an order is voided or refunded.
 * Guarantees each order_id can only restore stock once.
 */
function restoreOrderStockOnce(PDO $pdo, int $orderId, ?int $adminUserId, string $reason = 'Order voided/refunded'): int {
    ensureEnhancedSchema($pdo);

    $checkStmt = $pdo->prepare("
        SELECT COUNT(*) FROM stock_movements
        WHERE order_id = ? AND movement_type = 'void_restore'
    ");
    $checkStmt->execute([$orderId]);
    if ((int)$checkStmt->fetchColumn() > 0) {
        return 0; // Already restored
    }

    // Only restore items that actually had a 'sale' stock movement for this order
    $soldStmt = $pdo->prepare("
        SELECT menu_item_id, ABS(SUM(qty_change)) AS sold_qty
        FROM stock_movements
        WHERE order_id = ? AND movement_type = 'sale'
        GROUP BY menu_item_id
    ");
    $soldStmt->execute([$orderId]);
    $soldRows = $soldStmt->fetchAll(PDO::FETCH_ASSOC);

    $restoredCount = 0;
    foreach ($soldRows as $row) {
        $qty = (int)$row['sold_qty'];
        if ($qty > 0) {
            adjustMenuItemStock(
                $pdo,
                (int)$row['menu_item_id'],
                $qty,
                'void_restore',
                $adminUserId,
                $orderId,
                $reason,
                true
            );
            $restoredCount += $qty;
        }
    }

    return $restoredCount;
}

/**
 * Returns cafe-wide ingredient & supplies KPIs, per-section breakdown, and low/out-of-stock alerts.
 */
function getIngredientInventorySummary(PDO $pdo): array {
    ensureEnhancedSchema($pdo);

    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_skus,
            COUNT(DISTINCT section) AS section_count,
            SUM(CASE WHEN stock_qty <= 0 THEN 1 ELSE 0 END) AS out_of_stock_count,
            SUM(CASE WHEN stock_qty > 0 AND stock_qty <= low_stock_threshold THEN 1 ELSE 0 END) AS low_stock_count,
            COALESCE(SUM(stock_qty), 0) AS total_units
        FROM inventory_ingredients
        WHERE is_active = 1
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $sections = $pdo->query("
        SELECT
            section,
            COUNT(*) AS sku_count,
            COALESCE(SUM(stock_qty), 0) AS total_units,
            SUM(CASE WHEN stock_qty > 0 AND stock_qty <= low_stock_threshold THEN 1 ELSE 0 END) AS low_count,
            SUM(CASE WHEN stock_qty <= 0 THEN 1 ELSE 0 END) AS out_count,
            MIN(sort_order) AS min_order
        FROM inventory_ingredients
        WHERE is_active = 1
        GROUP BY section
        ORDER BY min_order ASC, section ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $lowItems = $pdo->query("
        SELECT id, section, category, name, stock_qty, unit, low_stock_threshold, remarks
        FROM inventory_ingredients
        WHERE is_active = 1
          AND stock_qty <= low_stock_threshold
        ORDER BY stock_qty ASC, sort_order ASC, name ASC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'total_skus'         => (int)($stats['total_skus'] ?? 0),
        'section_count'      => (int)($stats['section_count'] ?? 0),
        'out_of_stock_count' => (int)($stats['out_of_stock_count'] ?? 0),
        'low_stock_count'    => (int)($stats['low_stock_count'] ?? 0),
        'alert_count'        => (int)($stats['out_of_stock_count'] ?? 0) + (int)($stats['low_stock_count'] ?? 0),
        'total_units'        => (int)($stats['total_units'] ?? 0),
        'sections'           => $sections,
        'low_items'          => $lowItems,
    ];
}

/**
 * Atomically adjusts stock for an ingredient/supply item and writes an immutable movement log.
 *
 * @return array{before_qty:int, after_qty:int, name:string, unit:string, section:string}
 */
function adjustIngredientStock(
    PDO $pdo,
    int $ingredientId,
    int $delta,
    string $movementType,
    ?int $userId = null,
    string $shift = 'ANY',
    ?string $remarks = null
): array {
    ensureEnhancedSchema($pdo);

    $allowedTypes = ['stock_in', 'stock_out', 'spoilage', 'adjustment'];
    if (!in_array($movementType, $allowedTypes, true)) {
        throw new InvalidArgumentException("Invalid ingredient movement type: {$movementType}");
    }
    $shift = strtoupper(trim($shift));
    if (!in_array($shift, ['AM', 'PM', 'ANY'], true)) {
        $shift = 'ANY';
    }

    $manageTx = !$pdo->inTransaction();
    if ($manageTx) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("
            SELECT id, section, name, stock_qty, unit
            FROM inventory_ingredients
            WHERE id = ? AND is_active = 1
            FOR UPDATE
        ");
        $stmt->execute([$ingredientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException("Ingredient #{$ingredientId} not found.");
        }

        $beforeQty = (int)$row['stock_qty'];
        $afterQty = $beforeQty + $delta;
        if ($afterQty < 0) {
            throw new RuntimeException(
                sprintf("Insufficient stock for '%s' (available: %d %s, requested change: %d).", $row['name'], $beforeQty, $row['unit'], $delta)
            );
        }

        $pdo->prepare("UPDATE inventory_ingredients SET stock_qty = ? WHERE id = ?")->execute([$afterQty, $ingredientId]);

        $pdo->prepare("
            INSERT INTO ingredient_movements (ingredient_id, user_id, movement_type, qty_change, before_qty, after_qty, shift, remarks)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $ingredientId,
            $userId,
            $movementType,
            $delta,
            $beforeQty,
            $afterQty,
            $shift,
            $remarks !== null ? mb_substr(trim($remarks), 0, 160) : null,
        ]);

        if ($manageTx) {
            $pdo->commit();
        }

        return [
            'before_qty' => $beforeQty,
            'after_qty'  => $afterQty,
            'name'       => (string)$row['name'],
            'unit'       => (string)$row['unit'],
            'section'    => (string)$row['section'],
        ];
    } catch (\Throwable $e) {
        if ($manageTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
