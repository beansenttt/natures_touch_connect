<?php declare(strict_types=1);

/**
 * MVC Controller: Menu Catalog, Categories, Drink Size Variants & Availability Toggle
 */
class AdminMenuController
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

        $successMsg = '';
        $errorMsg = '';

        // ============================================================================
        // POST HANDLERS (Items, Featured Toggle, Categories CRUD, Size Variants CRUD)
        // ============================================================================
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!isset($_POST['csrf_token']) || !validateCsrfToken((string)$_POST['csrf_token'])) {
                $errorMsg = "Invalid CSRF token.";
            } else {
                $action = trim((string)($_POST['action'] ?? ''));

                try {
                    if ($action === 'add' || $action === 'edit') {
                        $name = trim((string)($_POST['name'] ?? ''));
                        $categoryId = (int)($_POST['category_id'] ?? 0);
                        $price = (float)($_POST['price'] ?? 0);
                        $description = trim((string)($_POST['description'] ?? ''));
                        $imageUrl = trim((string)($_POST['existing_image_url'] ?? ''));
                        $isFeatured = isset($_POST['is_featured']) && $_POST['is_featured'] === '1' ? 1 : 0;

                        if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
                            $ext = validateFileUpload($_FILES['image_file'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], ['jpg', 'jpeg', 'png', 'webp', 'gif']);
                            if ($ext !== null) {
                                $targetDir = NT_ROOT . '/assets/images/uploads/';
                                if (!is_dir($targetDir)) {
                                    mkdir($targetDir, 0755, true);
                                }
                                $newFileName = 'item_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                                $destPath = $targetDir . $newFileName;
                                if (move_uploaded_file($_FILES['image_file']['tmp_name'], $destPath)) {
                                    $imageUrl = '/assets/images/uploads/' . $newFileName;
                                } else {
                                    $errorMsg = "Failed to save uploaded image file.";
                                }
                            } else {
                                $errorMsg = "Please upload a valid image file (JPG, PNG, WebP, GIF) under 5MB.";
                            }
                        }

                        $imageUrl = $imageUrl !== '' ? $imageUrl : null;

                        if ($errorMsg === '') {
                            if ($name === '' || $categoryId <= 0 || $price <= 0) {
                                $errorMsg = "Name, valid category, and price greater than 0 are required.";
                            } else {
                                if ($action === 'add') {
                                    $stmt = $db->prepare("INSERT INTO menu_items (category_id, name, description, price, is_featured, image_url) VALUES (?, ?, ?, ?, ?, ?)");
                                    if ($stmt->execute([$categoryId, $name, $description, $price, $isFeatured, $imageUrl])) {
                                        $newItemId = (int)$db->lastInsertId();
                                        logAuditEvent(
                                            'MENU',
                                            'MENU_ITEM_CREATE',
                                            sprintf("Added new menu item '%s' (₱%s).", $name, number_format($price, 2)),
                                            'SUCCESS',
                                            "Item #{$newItemId}",
                                            ['item_id' => $newItemId, 'name' => $name, 'category_id' => $categoryId, 'price' => $price, 'is_featured' => $isFeatured]
                                        );
                                        $successMsg = "Menu item added successfully.";
                                    } else {
                                        $errorMsg = "Failed to add menu item.";
                                    }
                                } else {
                                    $id = (int)($_POST['item_id'] ?? 0);
                                    if ($id > 0) {
                                        $stmt = $db->prepare("UPDATE menu_items SET category_id = ?, name = ?, description = ?, price = ?, is_featured = ?, image_url = ? WHERE id = ?");
                                        if ($stmt->execute([$categoryId, $name, $description, $price, $isFeatured, $imageUrl, $id])) {
                                            logAuditEvent(
                                                'MENU',
                                                'MENU_ITEM_UPDATE',
                                                sprintf("Updated menu item #%d ('%s', ₱%s).", $id, $name, number_format($price, 2)),
                                                'INFO',
                                                "Item #{$id}",
                                                ['item_id' => $id, 'name' => $name, 'category_id' => $categoryId, 'price' => $price, 'is_featured' => $isFeatured]
                                            );
                                            $successMsg = "Menu item updated successfully.";
                                        } else {
                                            $errorMsg = "Failed to update menu item.";
                                        }
                                    } else {
                                        $errorMsg = "Invalid item ID.";
                                    }
                                }
                            }
                        }
                    } elseif ($action === 'delete') {
                        $id = (int)($_POST['item_id'] ?? 0);
                        if ($id > 0) {
                            $stmt = $db->prepare("UPDATE menu_items SET is_deleted = 1 WHERE id = ?");
                            if ($stmt->execute([$id])) {
                                logAuditEvent(
                                    'MENU',
                                    'MENU_ITEM_DELETE',
                                    sprintf("Deleted/archived menu item #%d.", $id),
                                    'WARNING',
                                    "Item #{$id}",
                                    ['item_id' => $id]
                                );
                                $successMsg = "Menu item deleted successfully.";
                            } else {
                                $errorMsg = "Failed to delete menu item.";
                            }
                        } else {
                            $errorMsg = "Invalid item ID.";
                        }
                    } elseif ($action === 'toggle_featured') {
                        $id = (int)($_POST['item_id'] ?? 0);
                        if ($id > 0) {
                            $db->prepare("UPDATE menu_items SET is_featured = NOT is_featured WHERE id = ? AND is_deleted = 0")->execute([$id]);
                            $row = $db->prepare("SELECT name, is_featured FROM menu_items WHERE id = ?");
                            $row->execute([$id]);
                            $info = $row->fetch(PDO::FETCH_ASSOC);
                            if ($info) {
                                $st = (int)$info['is_featured'] === 1 ? 'Featured on Homepage' : 'Removed from Homepage Featured';
                                logAuditEvent('MENU', 'MENU_ITEM_FEATURED', sprintf("Item '%s' (#%d): %s.", $info['name'], $id, $st), 'INFO', "Item #{$id}");
                                $successMsg = sprintf("'%s' %s.", $info['name'], (int)$info['is_featured'] === 1 ? 'pinned to Homepage Featured' : 'removed from Homepage Featured');
                            }
                        }
                    } elseif ($action === 'cat_add') {
                        $catName = trim((string)($_POST['cat_name'] ?? ''));
                        $catOrder = (int)($_POST['cat_sort_order'] ?? 0);
                        if ($catName === '' || mb_strlen($catName) > 50) {
                            $errorMsg = "Category name is required (max 50 characters).";
                        } else {
                            $stmt = $db->prepare("INSERT INTO categories (name, sort_order) VALUES (?, ?)");
                            $stmt->execute([$catName, $catOrder]);
                            $cid = (int)$db->lastInsertId();
                            logAuditEvent('MENU', 'CATEGORY_CREATE', sprintf("Created category '%s' (sort order %d).", $catName, $catOrder), 'SUCCESS', "Category #{$cid}");
                            $successMsg = "Category '{$catName}' created.";
                        }
                    } elseif ($action === 'cat_edit') {
                        $cid = (int)($_POST['cat_id'] ?? 0);
                        $catName = trim((string)($_POST['cat_name'] ?? ''));
                        $catOrder = (int)($_POST['cat_sort_order'] ?? 0);
                        if ($cid <= 0 || $catName === '' || mb_strlen($catName) > 50) {
                            $errorMsg = "Valid category ID and name are required.";
                        } else {
                            $stmt = $db->prepare("UPDATE categories SET name = ?, sort_order = ? WHERE id = ?");
                            $stmt->execute([$catName, $catOrder, $cid]);
                            logAuditEvent('MENU', 'CATEGORY_UPDATE', sprintf("Updated category #%d to '%s' (sort order %d).", $cid, $catName, $catOrder), 'INFO', "Category #{$cid}");
                            $successMsg = "Category updated.";
                        }
                    } elseif ($action === 'cat_delete') {
                        $cid = (int)($_POST['cat_id'] ?? 0);
                        if ($cid <= 0) {
                            $errorMsg = "Invalid category ID.";
                        } else {
                            $cntStmt = $db->prepare("SELECT COUNT(*) FROM menu_items WHERE category_id = ? AND is_deleted = 0");
                            $cntStmt->execute([$cid]);
                            if ((int)$cntStmt->fetchColumn() > 0) {
                                $errorMsg = "Cannot delete a category that still has active menu items. Move or remove those items first.";
                            } else {
                                $allCntStmt = $db->prepare("SELECT COUNT(*) FROM menu_items WHERE category_id = ?");
                                $allCntStmt->execute([$cid]);
                                if ((int)$allCntStmt->fetchColumn() > 0) {
                                    $errorMsg = "This category is linked to archived historical menu items and cannot be permanently removed.";
                                } else {
                                    $db->prepare("DELETE FROM categories WHERE id = ?")->execute([$cid]);
                                    logAuditEvent('MENU', 'CATEGORY_DELETE', sprintf("Deleted empty category #%d.", $cid), 'WARNING', "Category #{$cid}");
                                    $successMsg = "Category deleted.";
                                }
                            }
                        }
                    } elseif ($action === 'variant_add') {
                        $itemId = (int)($_POST['item_id'] ?? 0);
                        $sizeLabel = trim((string)($_POST['size_label'] ?? ''));
                        $varPrice = (float)($_POST['variant_price'] ?? 0);
                        $varOrder = (int)($_POST['variant_sort_order'] ?? 0);
                        $isDef = isset($_POST['is_default']) && $_POST['is_default'] === '1' ? 1 : 0;

                        if ($itemId <= 0 || $sizeLabel === '' || mb_strlen($sizeLabel) > 40 || $varPrice <= 0) {
                            $errorMsg = "Size label (max 40 chars) and valid price (> 0) are required.";
                        } else {
                            $db->beginTransaction();
                            if ($isDef === 1) {
                                $db->prepare("UPDATE menu_item_variants SET is_default = 0 WHERE menu_item_id = ?")->execute([$itemId]);
                            }
                            $stmt = $db->prepare("
                                INSERT INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
                                VALUES (?, ?, ?, ?, ?, 1)
                                ON DUPLICATE KEY UPDATE price = VALUES(price), is_default = VALUES(is_default), sort_order = VALUES(sort_order), is_active = 1
                            ");
                            $stmt->execute([$itemId, $sizeLabel, $varPrice, $isDef, $varOrder]);
                            $db->commit();

                            logAuditEvent('MENU', 'VARIANT_SAVE', sprintf("Saved size variant '%s' (₱%s) for item #%d.", $sizeLabel, number_format($varPrice, 2), $itemId), 'SUCCESS', "Item #{$itemId}");
                            $successMsg = "Size variant '{$sizeLabel}' saved.";
                        }
                    } elseif ($action === 'variant_update') {
                        $varId = (int)($_POST['variant_id'] ?? 0);
                        $itemId = (int)($_POST['item_id'] ?? 0);
                        $sizeLabel = trim((string)($_POST['size_label'] ?? ''));
                        $varPrice = (float)($_POST['variant_price'] ?? 0);
                        $varOrder = (int)($_POST['variant_sort_order'] ?? 0);
                        $isDef = isset($_POST['is_default']) && $_POST['is_default'] === '1' ? 1 : 0;

                        if ($varId <= 0 || $itemId <= 0 || $sizeLabel === '' || $varPrice <= 0) {
                            $errorMsg = "Valid variant label and price are required.";
                        } else {
                            $db->beginTransaction();
                            if ($isDef === 1) {
                                $db->prepare("UPDATE menu_item_variants SET is_default = 0 WHERE menu_item_id = ?")->execute([$itemId]);
                            }
                            $db->prepare("UPDATE menu_item_variants SET size_label = ?, price = ?, sort_order = ?, is_default = ? WHERE id = ? AND menu_item_id = ?")
                                ->execute([$sizeLabel, $varPrice, $varOrder, $isDef, $varId, $itemId]);
                            $db->commit();

                            logAuditEvent('MENU', 'VARIANT_UPDATE', sprintf("Updated size variant #%d ('%s' — ₱%s) on item #%d.", $varId, $sizeLabel, number_format($varPrice, 2), $itemId), 'INFO', "Item #{$itemId}");
                            $successMsg = "Size variant updated.";
                        }
                    } elseif ($action === 'variant_delete') {
                        $varId = (int)($_POST['variant_id'] ?? 0);
                        if ($varId > 0) {
                            $db->prepare("DELETE FROM menu_item_variants WHERE id = ?")->execute([$varId]);
                            logAuditEvent('MENU', 'VARIANT_DELETE', sprintf("Removed size variant #%d.", $varId), 'WARNING', "Variant #{$varId}");
                            $successMsg = "Size variant removed.";
                        }
                    }
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $errorMsg = "Action failed: " . $e->getMessage();
                }
            }
        }

        // Fetch Categories (with item counts)
        $categories = $db->query("
            SELECT c.*, (SELECT COUNT(*) FROM menu_items m WHERE m.category_id = c.id AND m.is_deleted = 0) AS item_count
            FROM categories c
            ORDER BY c.sort_order ASC, c.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Fetch All Menu Items (Exclude deleted)
        $menuItems = $db->query("
            SELECT m.*, c.name AS category_name
            FROM menu_items m
            JOIN categories c ON m.category_id = c.id
            WHERE m.is_deleted = 0
            ORDER BY c.sort_order ASC, m.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Load Variants Grouped by Menu Item
        $variantsByItem = [];
        try {
            $vRows = $db->query("SELECT * FROM menu_item_variants WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($vRows as $vr) {
                $variantsByItem[(int)$vr['menu_item_id']][] = [
                    'id' => (int)$vr['id'],
                    'size_label' => (string)$vr['size_label'],
                    'price' => (float)$vr['price'],
                    'is_default' => (int)$vr['is_default'],
                    'sort_order' => (int)$vr['sort_order'],
                ];
            }
        } catch (\Throwable $e) {}

        $featuredCount = count(array_filter($menuItems, static fn($m) => (int)($m['is_featured'] ?? 0) === 1));
        $csrfField = csrfInputField();

        $pageTitle = "Menu Management";
        View::render('admin/manage_menu', get_defined_vars());
    }

    public function toggleItemApi(): void
    {
        header('Content-Type: application/json');

        sendSecurityHeaders();

        checkRateLimit('api_toggle_item', 30, 60);

        initSession();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
            exit;
        }

        $liveUser = requireApiAuth('admin');
        $userId = (int)$liveUser['id'];

        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!validateCsrfToken($csrfToken)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        $itemId = isset($_POST['item_id']) ? (int)$_POST['item_id'] : 0;

        if ($itemId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid item ID.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        try {
            $db = Database::getInstance();

            $stmt = $db->prepare("UPDATE menu_items SET is_available = NOT is_available WHERE id = ? AND is_deleted = 0");
            $stmt->execute([$itemId]);

            if ($stmt->rowCount() > 0) {
                $stmt = $db->prepare("SELECT name, is_available FROM menu_items WHERE id = ?");
                $stmt->execute([$itemId]);
                $itemRow = $stmt->fetch(PDO::FETCH_ASSOC);
                $newVal = (int)($itemRow['is_available'] ?? 0);
                $itemName = (string)($itemRow['name'] ?? "Item #{$itemId}");

                logAuditEvent(
                    'MENU',
                    'MENU_ITEM_TOGGLE',
                    sprintf("Toggled menu item '%s' (#%d) availability to %s.", $itemName, $itemId, $newVal === 1 ? 'Available' : 'Unavailable (Sold Out)'),
                    $newVal === 1 ? 'INFO' : 'WARNING',
                    "Item #{$itemId}",
                    ['item_id' => $itemId, 'item_name' => $itemName, 'is_available' => $newVal]
                );

                $newCsrf = generateCsrfToken();

                echo json_encode([
                    'success' => true,
                    'is_available' => $newVal,
                    'new_csrf_token' => $newCsrf
                ]);
            } else {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Item not found or already deleted.', 'new_csrf_token' => generateCsrfToken()]);
            }
        } catch (\Throwable $e) {
            error_log('toggle_item API error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Database error occurred.', 'new_csrf_token' => generateCsrfToken()]);
        }
    }
}
