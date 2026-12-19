<?php declare(strict_types=1);

/**
 * MVC Controller: Cafe Ingredients Inventory & Stocks Management (113 SKUs / 14 Sections)
 */
class AdminInventoryController
{
    public function index(): void
    {
        require_once NT_APP_DIR . '/Models/InventoryModel.php';

        sendSecurityHeaders();
        initSession();
        requireAuth('admin');

        $db = Database::getInstance();
        $basePath = getBasePath();
        ensureEnhancedSchema($db);

        // ============================================================================
        // CSV EXPORTS (Ingredient Checklist CSV & Movement Audit Log CSV)
        // ============================================================================
        $exportType = trim((string)($_GET['export'] ?? ''));

        if ($exportType === 'inventory_csv') {
            checkRateLimit('admin_csv_export', 20, 60);
            logAuditEvent(
                'INVENTORY',
                'INGREDIENT_INVENTORY_EXPORT_CSV',
                sprintf("Administrator @%s exported Cafe Ingredient Inventory Checklist to CSV.", $_SESSION['username'] ?? 'admin'),
                'INFO',
                'ingredient_inventory.csv'
            );

            $rows = $db->query("
                SELECT section, category, name, stock_qty, unit, low_stock_threshold, COALESCE(remarks, '') AS remarks, updated_at
                FROM inventory_ingredients
                WHERE is_active = 1
                ORDER BY sort_order ASC, id ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="natures_touch_ingredients_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Section', 'Category', 'Ingredient / Supply', 'In Stock', 'Unit', 'Low Threshold', 'Status', 'Remarks', 'Last Updated (PST)']);
            foreach ($rows as $r) {
                $q = (int)$r['stock_qty'];
                $t = (int)$r['low_stock_threshold'];
                $status = $q <= 0 ? 'OUT OF STOCK' : ($q <= $t ? 'LOW STOCK' : 'IN STOCK');
                fputcsv($out, [
                    csvSafeCell($r['section']), csvSafeCell($r['category']), csvSafeCell($r['name']),
                    $q, csvSafeCell($r['unit']), $t, $status, csvSafeCell($r['remarks']), csvSafeCell($r['updated_at'])
                ]);
            }
            fclose($out);
            exit;
        }

        if ($exportType === 'stock_csv') {
            checkRateLimit('admin_csv_export', 20, 60);
            logAuditEvent(
                'INVENTORY',
                'INGREDIENT_MOVEMENTS_EXPORT_CSV',
                sprintf("Administrator @%s exported Ingredient Stock Movements to CSV.", $_SESSION['username'] ?? 'admin'),
                'INFO',
                'ingredient_movements.csv'
            );

            $rows = $db->query("
                SELECT m.id, m.created_at, i.section, i.name AS ingredient_name, i.unit,
                       m.movement_type, m.shift, m.qty_change, m.before_qty, m.after_qty,
                       COALESCE(u.full_name, 'System') AS actor_name,
                       COALESCE(m.remarks, '') AS remarks
                FROM ingredient_movements m
                JOIN inventory_ingredients i ON i.id = m.ingredient_id
                LEFT JOIN users u ON u.id = m.user_id
                ORDER BY m.created_at DESC, m.id DESC
                LIMIT 5000
            ")->fetchAll(PDO::FETCH_ASSOC);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="natures_touch_ingredient_movements_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Movement ID', 'Timestamp (PST)', 'Section', 'Ingredient', 'Unit', 'Type', 'Shift', 'Change', 'Before', 'After', 'Recorded By', 'Remarks']);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r['id'], csvSafeCell($r['created_at']), csvSafeCell($r['section']), csvSafeCell($r['ingredient_name']),
                    csvSafeCell($r['unit']), csvSafeCell($r['movement_type']), csvSafeCell($r['shift']),
                    $r['qty_change'], $r['before_qty'], $r['after_qty'],
                    csvSafeCell($r['actor_name']), csvSafeCell($r['remarks'])
                ]);
            }
            fclose($out);
            exit;
        }

        $successMsg = '';
        $errorMsg = '';
        $adminUserId = (int)($_SESSION['user_id'] ?? 0);

        // ============================================================================
        // POST HANDLERS (Ingredient Stock In/Out, Add/Edit/Delete, Bulk Restock)
        // ============================================================================
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!isset($_POST['csrf_token']) || !validateCsrfToken((string)$_POST['csrf_token'])) {
                $errorMsg = "Invalid security token. Please refresh and try again.";
            } else {
                $action = trim((string)($_POST['action'] ?? ''));

                try {
                    if ($action === 'ing_stock_in') {
                        $ingId = (int)($_POST['ingredient_id'] ?? 0);
                        $qty = (int)($_POST['qty'] ?? 0);
                        $shift = trim((string)($_POST['shift'] ?? 'AM'));
                        $remarks = trim((string)($_POST['remarks'] ?? 'Delivery / Restock'));
                        if ($ingId <= 0 || $qty <= 0 || $qty > 10000) {
                            throw new RuntimeException("Enter a valid restock quantity between 1 and 10,000.");
                        }
                        $res = adjustIngredientStock($db, $ingId, $qty, 'stock_in', $adminUserId, $shift, $remarks ?: 'Stock In');
                        logAuditEvent(
                            'INVENTORY',
                            'INGREDIENT_STOCK_IN',
                            sprintf("Stocked in '%s' (+%d %s: %d → %d, %s shift). Remarks: %s", $res['name'], $qty, $res['unit'], $res['before_qty'], $res['after_qty'], $shift, $remarks ?: 'Stock In'),
                            'SUCCESS',
                            "Ingredient #{$ingId}",
                            ['ingredient_id' => $ingId, 'delta' => $qty, 'before' => $res['before_qty'], 'after' => $res['after_qty'], 'shift' => $shift]
                        );
                        $successMsg = sprintf("Added +%d %s to %s. Current stock: %d %s.", $qty, $res['unit'], $res['name'], $res['after_qty'], $res['unit']);
                    } elseif ($action === 'ing_stock_out') {
                        $ingId = (int)($_POST['ingredient_id'] ?? 0);
                        $qty = (int)($_POST['qty'] ?? 0);
                        $moveType = trim((string)($_POST['movement_type'] ?? 'stock_out'));
                        $shift = trim((string)($_POST['shift'] ?? 'AM'));
                        $remarks = trim((string)($_POST['remarks'] ?? ''));
                        if ($ingId <= 0 || $qty <= 0 || $qty > 10000) {
                            throw new RuntimeException("Enter a valid quantity between 1 and 10,000.");
                        }
                        if (!in_array($moveType, ['stock_out', 'spoilage', 'adjustment'], true)) {
                            throw new RuntimeException("Invalid movement type.");
                        }
                        if ($moveType === 'spoilage' && $remarks === '') {
                            throw new RuntimeException("Please provide a reason for spoilage or waste.");
                        }
                        $res = adjustIngredientStock($db, $ingId, -$qty, $moveType, $adminUserId, $shift, $remarks ?: 'Shift usage');
                        logAuditEvent(
                            'INVENTORY',
                            $moveType === 'spoilage' ? 'INGREDIENT_SPOILAGE' : 'INGREDIENT_STOCK_OUT',
                            sprintf("Recorded %s for '%s' (-%d %s: %d → %d, %s shift). Remarks: %s", $moveType, $res['name'], $qty, $res['unit'], $res['before_qty'], $res['after_qty'], $shift, $remarks ?: 'Shift usage'),
                            $moveType === 'spoilage' ? 'WARNING' : 'INFO',
                            "Ingredient #{$ingId}",
                            ['ingredient_id' => $ingId, 'type' => $moveType, 'delta' => -$qty, 'before' => $res['before_qty'], 'after' => $res['after_qty'], 'shift' => $shift]
                        );
                        $successMsg = sprintf("Deducted -%d %s from %s. Remaining: %d %s.", $qty, $res['unit'], $res['name'], $res['after_qty'], $res['unit']);
                    } elseif ($action === 'ing_add') {
                        $section = strtoupper(trim((string)($_POST['section'] ?? '')));
                        $customSection = strtoupper(trim((string)($_POST['custom_section'] ?? '')));
                        if ($section === '__CUSTOM__' && $customSection !== '') {
                            $section = $customSection;
                        }
                        $category = trim((string)($_POST['category'] ?? ''));
                        $name = trim((string)($_POST['name'] ?? ''));
                        $qty = max(0, min(100000, (int)($_POST['stock_qty'] ?? 0)));
                        $unit = trim((string)($_POST['unit'] ?? 'pcs')) ?: 'pcs';
                        $threshold = max(0, min(1000, (int)($_POST['low_stock_threshold'] ?? 2)));
                        $remarks = trim((string)($_POST['remarks'] ?? ''));

                        if ($section === '' || $name === '') {
                            throw new RuntimeException("Section and ingredient name are required.");
                        }
                        if ($category === '') {
                            $category = ucwords(strtolower($section));
                        }

                        $maxOrder = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM inventory_ingredients")->fetchColumn();
                        $stmt = $db->prepare("
                            INSERT INTO inventory_ingredients (section, category, name, stock_qty, unit, low_stock_threshold, remarks, sort_order, is_active)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
                        ");
                        $stmt->execute([
                            mb_substr($section, 0, 64),
                            mb_substr($category, 0, 64),
                            mb_substr($name, 0, 120),
                            $qty,
                            mb_substr($unit, 0, 30),
                            $threshold,
                            $remarks !== '' ? mb_substr($remarks, 0, 160) : null,
                            $maxOrder + 1
                        ]);
                        $newId = (int)$db->lastInsertId();
                        if ($qty > 0) {
                            $db->prepare("
                                INSERT INTO ingredient_movements (ingredient_id, user_id, movement_type, qty_change, before_qty, after_qty, shift, remarks)
                                VALUES (?, ?, 'stock_in', ?, 0, ?, 'ANY', 'Initial stock entry')
                            ")->execute([$newId, $adminUserId, $qty, $qty]);
                        }

                        logAuditEvent('INVENTORY', 'INGREDIENT_CREATE', sprintf("Added ingredient '%s' (%d %s) under %s.", $name, $qty, $unit, $section), 'SUCCESS', "Ingredient #{$newId}");
                        $successMsg = "Added '{$name}' to {$section}.";
                    } elseif ($action === 'ing_edit') {
                        $ingId = (int)($_POST['ingredient_id'] ?? 0);
                        $section = strtoupper(trim((string)($_POST['section'] ?? '')));
                        $category = trim((string)($_POST['category'] ?? ''));
                        $name = trim((string)($_POST['name'] ?? ''));
                        $newQty = max(0, min(100000, (int)($_POST['stock_qty'] ?? 0)));
                        $unit = trim((string)($_POST['unit'] ?? 'pcs')) ?: 'pcs';
                        $threshold = max(0, min(1000, (int)($_POST['low_stock_threshold'] ?? 2)));
                        $remarks = trim((string)($_POST['remarks'] ?? ''));

                        if ($ingId <= 0 || $section === '' || $name === '') {
                            throw new RuntimeException("Valid ingredient details are required.");
                        }

                        $db->beginTransaction();
                        $curStmt = $db->prepare("SELECT stock_qty, name FROM inventory_ingredients WHERE id = ? AND is_active = 1 FOR UPDATE");
                        $curStmt->execute([$ingId]);
                        $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
                        if (!$cur) {
                            throw new RuntimeException("Ingredient not found.");
                        }
                        $oldQty = (int)$cur['stock_qty'];

                        $db->prepare("
                            UPDATE inventory_ingredients
                            SET section = ?, category = ?, name = ?, unit = ?, low_stock_threshold = ?, remarks = ?
                            WHERE id = ?
                        ")->execute([
                            mb_substr($section, 0, 64),
                            mb_substr($category ?: ucwords(strtolower($section)), 0, 64),
                            mb_substr($name, 0, 120),
                            mb_substr($unit, 0, 30),
                            $threshold,
                            $remarks !== '' ? mb_substr($remarks, 0, 160) : null,
                            $ingId
                        ]);

                        if ($newQty !== $oldQty) {
                            adjustIngredientStock($db, $ingId, $newQty - $oldQty, 'adjustment', $adminUserId, 'ANY', 'Manual count update via Edit');
                        }
                        $db->commit();

                        logAuditEvent('INVENTORY', 'INGREDIENT_UPDATE', sprintf("Updated ingredient #%d ('%s': %d %s, alert ≤ %d).", $ingId, $name, $newQty, $unit, $threshold), 'INFO', "Ingredient #{$ingId}");
                        $successMsg = "Updated '{$name}'.";
                    } elseif ($action === 'ing_delete') {
                        $ingId = (int)($_POST['ingredient_id'] ?? 0);
                        if ($ingId <= 0) {
                            throw new RuntimeException("Invalid ingredient ID.");
                        }
                        $db->prepare("UPDATE inventory_ingredients SET is_active = 0 WHERE id = ?")->execute([$ingId]);
                        logAuditEvent('INVENTORY', 'INGREDIENT_ARCHIVE', sprintf("Archived ingredient #%d.", $ingId), 'WARNING', "Ingredient #{$ingId}");
                        $successMsg = "Ingredient removed from active checklist.";
                    } elseif ($action === 'bulk_restock_low') {
                        $targetQty = max(3, min(500, (int)($_POST['target_qty'] ?? 10)));
                        $shift = trim((string)($_POST['shift'] ?? 'AM'));
                        $remarks = trim((string)($_POST['remarks'] ?? 'Bulk low-stock replenishment'));

                        $lowRows = $db->query("
                            SELECT id, name, stock_qty, low_stock_threshold
                            FROM inventory_ingredients
                            WHERE is_active = 1 AND stock_qty <= low_stock_threshold
                        ")->fetchAll(PDO::FETCH_ASSOC);

                        if (empty($lowRows)) {
                            $successMsg = "All ingredients are already above their low-stock thresholds.";
                        } else {
                            $db->beginTransaction();
                            $restocked = 0;
                            foreach ($lowRows as $lr) {
                                $needed = max(1, $targetQty - (int)$lr['stock_qty']);
                                adjustIngredientStock($db, (int)$lr['id'], $needed, 'stock_in', $adminUserId, $shift, $remarks);
                                $restocked++;
                            }
                            $db->commit();
                            logAuditEvent('INVENTORY', 'INGREDIENT_BULK_RESTOCK', sprintf("Bulk restocked %d low/out-of-stock ingredients up to %d units (%s shift).", $restocked, $targetQty, $shift), 'SUCCESS', "{$restocked} ingredients");
                            $successMsg = sprintf("Replenished %d low-stock ingredient%s up to %d units.", $restocked, $restocked === 1 ? '' : 's', $targetQty);
                        }
                    } elseif ($action === 'update_settings') {
                        // Backward-compatible POS menu-item stock setting handler
                        $itemId = (int)($_POST['item_id'] ?? 0);
                        $trackStock = isset($_POST['track_stock']) && $_POST['track_stock'] === '1' ? 1 : 0;
                        $threshold = max(0, min(1000, (int)($_POST['low_stock_threshold'] ?? 5)));
                        $autoDisable = isset($_POST['auto_disable_on_zero']) && $_POST['auto_disable_on_zero'] === '1' ? 1 : 0;
                        $setStockQty = isset($_POST['set_stock_qty']) && $_POST['set_stock_qty'] !== '' ? max(0, min(100000, (int)$_POST['set_stock_qty'])) : null;
                        if ($itemId > 0) {
                            $db->beginTransaction();
                            $curStmt = $db->prepare("SELECT id, name, stock_qty FROM menu_items WHERE id = ? AND is_deleted = 0 FOR UPDATE");
                            $curStmt->execute([$itemId]);
                            $curItem = $curStmt->fetch(PDO::FETCH_ASSOC);
                            if ($curItem) {
                                $db->prepare("UPDATE menu_items SET track_stock = ?, low_stock_threshold = ?, auto_disable_on_zero = ? WHERE id = ?")
                                    ->execute([$trackStock, $threshold, $autoDisable, $itemId]);
                                if ($trackStock === 1 && $setStockQty !== null && $setStockQty !== (int)$curItem['stock_qty']) {
                                    adjustMenuItemStock($db, $itemId, $setStockQty - (int)$curItem['stock_qty'], 'adjustment', $adminUserId, null, 'Stock settings update', true);
                                }
                            }
                            $db->commit();
                            $successMsg = "Saved item stock settings.";
                        }
                    }
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $errorMsg = $e->getMessage();
                }
            }
        }

        // ============================================================================
        // FETCH INGREDIENT INVENTORY DATA
        // ============================================================================
        $summary = getIngredientInventorySummary($db);

        $ingredients = $db->query("
            SELECT id, section, category, name, stock_qty, unit, low_stock_threshold, remarks, sort_order, updated_at
            FROM inventory_ingredients
            WHERE is_active = 1
            ORDER BY sort_order ASC, id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $movements = $db->query("
            SELECT m.*, i.name AS ingredient_name, i.section, i.unit,
                   COALESCE(u.full_name, 'System') AS actor_name
            FROM ingredient_movements m
            JOIN inventory_ingredients i ON i.id = m.ingredient_id
            LEFT JOIN users u ON u.id = m.user_id
            ORDER BY m.created_at DESC, m.id DESC
            LIMIT 250
        ")->fetchAll(PDO::FETCH_ASSOC);

        $sectionNames = array_map(static fn($s) => (string)$s['section'], $summary['sections']);
        $csrfField = csrfInputField();

        $pageTitle = "Inventory & Stocks - Nature's Touch";
        View::render('admin/manage_inventory', get_defined_vars());
    }
}
