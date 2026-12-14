<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/inventory.php';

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
                        $targetDir = __DIR__ . '/../assets/images/uploads/';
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
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <div class="admin-page-header d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                <h2 class="mb-0">Menu Catalog</h2>
                <span class="badge nt-badge-gold rounded-pill px-2 py-1" style="font-size: 0.72rem;">
                    <i class="bi bi-star-fill me-1"></i><?= $featuredCount ?> Featured on Home
                </span>
            </div>
            <p class="text-nt-muted small mb-0">Manage products, categories, size variants, homepage featured picks, and live POS availability.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-outline-garden-dark btn-sm text-nowrap" data-bs-toggle="modal" data-bs-target="#manageCategoriesModal">
                <i class="bi bi-tags me-1"></i> Categories (<?= count($categories) ?>)
            </button>
            <button type="button" class="btn btn-garden btn-sm shadow-xs text-nowrap" data-bs-toggle="modal" data-bs-target="#addItemModal">
                <i class="bi bi-plus-circle me-1"></i> Add New Product
            </button>
        </div>
    </div>

    <!-- Search and Filter Bar -->
    <div class="card card-garden mb-4 admin-anim-1">
        <div class="card-body p-3">
            <div class="row g-2 align-items-center">
                <div class="col-12 col-md-5">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" id="searchInput" class="form-control" placeholder="Search items by name...">
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <select id="categoryFilter" class="form-select form-select-sm" aria-label="Filter by category">
                        <option value="">All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= sanitize($cat['name']) ?>"><?= sanitize($cat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3">
                    <select id="statusFilter" class="form-select form-select-sm" aria-label="Filter by status">
                        <option value="">All Statuses</option>
                        <option value="available">Available</option>
                        <option value="unavailable">Unavailable</option>
                        <option value="featured">Featured on Homepage</option>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- Menu Table -->
    <div class="card card-garden mobile-card-wrapper admin-anim-2">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-garden table-hover align-middle mb-0 table-sm" id="menuTable">
                    <thead>
                        <tr>
                            <th class="ps-3 d-none d-xxl-table-cell" style="width: 40px;">#</th>
                            <th class="ps-3 ps-xxl-2" style="width: 56px;">Photo</th>
                            <th>Name &amp; Description</th>
                            <th>Category</th>
                            <th class="text-nowrap">Price / Sizes</th>
                            <th>Status</th>
                            <th class="pe-3 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="menuTableBody">
                        <?php $count = 1; foreach ($menuItems as $item):
                            $catLow = strtolower((string)$item['category_name']);
                            $fallbackIcon = match(true) {
                                str_contains($catLow, 'rice') || str_contains($catLow, 'meal') => 'bi-fire',
                                str_contains($catLow, 'snack') || str_contains($catLow, 'barkada') => 'bi-basket2-fill',
                                str_contains($catLow, 'croffle') || str_contains($catLow, 'croissant') => 'bi-cake2-fill',
                                str_contains($catLow, 'milk tea') || str_contains($catLow, 'frappe') || str_contains($catLow, 'fruit') || str_contains($catLow, 'juice') => 'bi-cup-straw',
                                default => 'bi-cup-hot-fill'
                            };
                            $itemVars = $variantsByItem[(int)$item['id']] ?? [];
                            $isFeat = (int)($item['is_featured'] ?? 0) === 1;
                        ?>
                        <tr class="menu-row"
                            data-name="<?= strtolower(sanitize($item['name'])) ?>"
                            data-category="<?= sanitize($item['category_name']) ?>"
                            data-status="<?= $item['is_available'] ? 'available' : 'unavailable' ?>"
                            data-featured="<?= $isFeat ? '1' : '0' ?>">
                            <td class="menu-td-num ps-3 fw-semibold text-nt-muted font-monospace d-none d-xxl-table-cell"><?= $count++ ?></td>
                            <td class="menu-td-photo ps-3 ps-xxl-2">
                                <?php if (!empty($item['image_url'])): ?>
                                    <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="<?= sanitize($item['name']) ?>" class="menu-item-thumb" loading="lazy">
                                <?php else: ?>
                                    <div class="menu-item-placeholder"><i class="bi <?= $fallbackIcon ?>"></i></div>
                                <?php endif; ?>
                            </td>
                            <td class="menu-td-name">
                                <div class="d-flex align-items-center gap-1 flex-wrap">
                                    <span class="fw-bold text-nt-dark small"><?= sanitize($item['name']) ?></span>
                                    <?php if ($isFeat): ?>
                                        <span class="badge nt-badge-gold rounded-pill" style="font-size: 0.62rem;"><i class="bi bi-star-fill me-1"></i>Featured</span>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($item['description'])): ?>
                                    <small class="text-nt-muted d-block text-truncate" style="max-width: 175px;"><?= sanitize($item['description']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td class="menu-td-cat">
                                <span class="badge nt-badge-sage rounded-pill"><?= sanitize($item['category_name']) ?></span>
                            </td>
                            <td class="menu-td-price text-nowrap">
                                <div class="fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format((float)$item['price'], 2) ?></div>
                                <button type="button" class="btn btn-xs btn-outline-garden-dark mt-1"
                                        onclick="openVariantsModal(<?= (int)$item['id'] ?>, <?= htmlspecialchars(json_encode($item['name']), ENT_QUOTES, 'UTF-8') ?>)">
                                    <i class="bi bi-cup-straw me-1"></i><?= count($itemVars) > 0 ? count($itemVars) . ' Sizes' : '+ Sizes' ?>
                                </button>
                            </td>
                            <td class="menu-td-status">
                                <div class="form-check form-switch m-0 d-flex align-items-center gap-2">
                                    <input class="form-check-input status-toggle" type="checkbox" role="switch"
                                           id="toggle_<?= $item['id'] ?>"
                                           <?= $item['is_available'] ? 'checked' : '' ?>
                                           onchange="toggleAvailability(<?= $item['id'] ?>, this)">
                                    <label class="form-check-label small" for="toggle_<?= $item['id'] ?>">
                                        <span class="badge <?= $item['is_available'] ? 'badge-available' : 'badge-unavailable' ?>" id="badge_<?= $item['id'] ?>">
                                            <?= $item['is_available'] ? 'Available' : 'Unavailable' ?>
                                        </span>
                                    </label>
                                </div>
                            </td>
                            <td class="menu-td-actions pe-3 text-end text-nowrap">
                                <button type="button" class="btn btn-xs nt-featured-star-btn me-1 <?= $isFeat ? 'is-featured' : '' ?>"
                                        onclick="toggleFeaturedItem(<?= (int)$item['id'] ?>)"
                                        title="<?= $isFeat ? 'Remove from Homepage Featured' : 'Feature on Homepage' ?>"
                                        aria-label="Toggle featured for <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="bi <?= $isFeat ? 'bi-star-fill' : 'bi-star' ?>"></i>
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-garden-dark me-1"
                                        onclick="editItem(this)"
                                        data-id="<?= $item['id'] ?>"
                                        data-name="<?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-category="<?= $item['category_id'] ?>"
                                        data-price="<?= $item['price'] ?>"
                                        data-featured="<?= $isFeat ? '1' : '0' ?>"
                                        data-description="<?= htmlspecialchars((string)($item['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-image="<?= htmlspecialchars((string)($item['image_url'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        title="Edit Item" aria-label="Edit <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button type="button" class="btn btn-xs btn-outline-danger" onclick="deleteItem(<?= $item['id'] ?>)" title="Delete Item" aria-label="Delete <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <tr id="noMenuItemsRow" style="display: none;">
                            <td colspan="7" class="text-center py-5 text-nt-muted">
                                <i class="bi bi-search fs-3 d-block mb-2 text-nt-secondary"></i>
                                <strong class="text-nt-dark">No matching menu items found.</strong>
                                <div class="small mt-1">Try adjusting your search query, category, or status filter.</div>
                            </td>
                        </tr>
                        <?php if (empty($menuItems)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-5 text-nt-muted">No menu items found.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination Controls -->
            <div class="d-flex justify-content-between align-items-center p-3 border-top bg-warm-surface" id="paginationControls" style="display: none !important;">
                <button type="button" class="btn btn-sm btn-outline-garden-dark" id="btnPrevPage" onclick="changePage(-1)"><i class="bi bi-chevron-left me-1"></i>Previous</button>
                <span id="pageInfo" class="text-nt-muted small fw-semibold tabular-nums">Page 1</span>
                <button type="button" class="btn btn-sm btn-outline-garden-dark" id="btnNextPage" onclick="changePage(1)">Next<i class="bi bi-chevron-right ms-1"></i></button>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODALS: ADD/EDIT MENU ITEM, CATEGORIES MANAGER, SIZE VARIANTS MANAGER
     ========================================================================= -->

<!-- Add Item Modal -->
<div class="modal fade" id="addItemModal" tabindex="-1" aria-labelledby="addItemModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="addItemModalLabel"><i class="bi bi-plus-circle me-2 text-nt-gold"></i>Add Menu Item</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" enctype="multipart/form-data">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="add">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label for="addName" class="form-label">Item Name *</label>
                        <input type="text" class="form-control" id="addName" name="name" placeholder="e.g. Batangas Barako Brew" required maxlength="100">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-sm-6">
                            <label for="addCategory" class="form-label">Category *</label>
                            <select class="form-select" id="addCategory" name="category_id" required>
                                <option value="">Select Category</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= $cat['id'] ?>"><?= sanitize($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label for="addPrice" class="form-label">Price (₱) *</label>
                            <div class="input-group">
                                <span class="input-group-text">₱</span>
                                <input type="number" class="form-control font-monospace" id="addPrice" name="price" step="0.01" min="0.01" placeholder="0.00" required>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="addDescription" class="form-label">Description</label>
                        <textarea class="form-control" id="addDescription" name="description" rows="2" placeholder="Brief description of flavors, ingredients..."></textarea>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="addFeatured" name="is_featured" value="1">
                        <label class="form-check-label small fw-semibold" for="addFeatured"><i class="bi bi-star-fill text-nt-gold me-1"></i>Feature on Public Homepage</label>
                    </div>
                    <div class="mb-2">
                        <label for="addImageFile" class="form-label"><i class="bi bi-image me-1 text-nt-primary"></i>Upload Product Photo</label>
                        <div class="nt-upload-panel">
                            <input type="file" class="form-control form-control-sm" id="addImageFile" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif" onchange="previewAddImage(this)">
                            <div class="form-text small mt-1">Supported: JPG, PNG, WebP, GIF (max 5MB).</div>
                            <div id="addPreviewBox" class="mt-3 text-center" style="display: none;">
                                <img src="" id="addPreviewImg" alt="Preview" class="rounded-3 border shadow-xs" style="max-height: 130px; max-width: 100%; object-fit: cover;">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm"><i class="bi bi-check-lg me-1"></i>Save Item</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Item Modal -->
<div class="modal fade" id="editItemModal" tabindex="-1" aria-labelledby="editItemModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="editItemModalLabel"><i class="bi bi-pencil-square me-2 text-nt-gold"></i>Edit Menu Item</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" enctype="multipart/form-data">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="item_id" id="editItemId">
                <input type="hidden" name="existing_image_url" id="editExistingImageUrl">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label for="editName" class="form-label">Item Name *</label>
                        <input type="text" class="form-control" id="editName" name="name" required maxlength="100">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-sm-6">
                            <label for="editCategory" class="form-label">Category *</label>
                            <select class="form-select" id="editCategory" name="category_id" required>
                                <option value="">Select Category</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= $cat['id'] ?>"><?= sanitize($cat['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label for="editPrice" class="form-label">Price (₱) *</label>
                            <div class="input-group">
                                <span class="input-group-text">₱</span>
                                <input type="number" class="form-control font-monospace" id="editPrice" name="price" step="0.01" min="0.01" required>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="editDescription" class="form-label">Description</label>
                        <textarea class="form-control" id="editDescription" name="description" rows="2"></textarea>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="editFeatured" name="is_featured" value="1">
                        <label class="form-check-label small fw-semibold" for="editFeatured"><i class="bi bi-star-fill text-nt-gold me-1"></i>Feature on Public Homepage</label>
                    </div>
                    <div class="mb-2">
                        <label for="editImageFile" class="form-label"><i class="bi bi-image me-1 text-nt-primary"></i>Product Photo</label>
                        <div class="nt-upload-panel">
                            <input type="file" class="form-control form-control-sm" id="editImageFile" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif" onchange="previewEditImage(this)">
                            <div class="form-text small mt-1">Upload a new photo to replace, or leave blank to keep current photo.</div>
                            <div id="editPreviewBox" class="mt-3 text-center" style="display: none;">
                                <img src="" id="editPreviewImg" alt="Current Photo" class="rounded-3 border shadow-xs" style="max-height: 130px; max-width: 100%; object-fit: cover;">
                                <div class="small text-nt-muted mt-1" id="editPreviewNote">Current Photo</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm"><i class="bi bi-check-lg me-1"></i>Update Item</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Category CRUD & Sort Order Modal -->
<div class="modal fade" id="manageCategoriesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header nt-modal-header-sage">
                <h5 class="modal-title fw-bold"><i class="bi bi-tags me-2"></i>Manage Categories &amp; Display Order</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-warm-surface">
                <!-- Add Category Form -->
                <form method="POST" action="" class="card card-garden mb-3">
                    <?= $csrfField ?>
                    <input type="hidden" name="action" value="cat_add">
                    <div class="card-body p-3">
                        <div class="small fw-bold text-nt-dark mb-2">Add New Category</div>
                        <div class="row g-2 align-items-center">
                            <div class="col-sm-7">
                                <input type="text" class="form-control form-control-sm" name="cat_name" placeholder="Category name (e.g. Seasonal Specials)" required maxlength="50">
                            </div>
                            <div class="col-sm-3">
                                <input type="number" class="form-control form-control-sm font-monospace" name="cat_sort_order" value="<?= count($categories) + 1 ?>" min="0" max="999" title="Display Order">
                            </div>
                            <div class="col-sm-2">
                                <button type="submit" class="btn btn-garden btn-sm w-100"><i class="bi bi-plus-lg"></i> Add</button>
                            </div>
                        </div>
                    </div>
                </form>

                <!-- Existing Categories List -->
                <div class="table-responsive rounded-3 border bg-white">
                    <table class="table table-garden table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3" style="width: 85px;">Order</th>
                                <th>Category Name</th>
                                <th class="text-center">Items</th>
                                <th class="pe-3 text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($categories as $cat): ?>
                            <tr>
                                <td class="ps-3">
                                    <form method="POST" action="" class="d-flex gap-1 align-items-center" id="catForm_<?= (int)$cat['id'] ?>">
                                        <?= $csrfField ?>
                                        <input type="hidden" name="action" value="cat_edit">
                                        <input type="hidden" name="cat_id" value="<?= (int)$cat['id'] ?>">
                                        <input type="number" class="form-control form-control-sm font-monospace" name="cat_sort_order" value="<?= (int)$cat['sort_order'] ?>" min="0" max="999" style="width: 66px;">
                                </td>
                                <td>
                                        <input type="text" class="form-control form-control-sm" name="cat_name" value="<?= sanitize($cat['name']) ?>" required maxlength="50">
                                </td>
                                <td class="text-center">
                                    <span class="badge nt-badge-sage rounded-pill font-monospace"><?= (int)$cat['item_count'] ?></span>
                                </td>
                                <td class="pe-3 text-end text-nowrap">
                                        <button type="submit" class="btn btn-xs btn-garden me-1" title="Save Category"><i class="bi bi-check-lg"></i> Save</button>
                                    </form>
                                    <?php if ((int)$cat['item_count'] === 0): ?>
                                        <form method="POST" action="" class="d-inline" onsubmit="return confirm('Delete empty category?');">
                                            <?= $csrfField ?>
                                            <input type="hidden" name="action" value="cat_delete">
                                            <input type="hidden" name="cat_id" value="<?= (int)$cat['id'] ?>">
                                            <button type="submit" class="btn btn-xs btn-outline-danger" title="Delete Empty Category"><i class="bi bi-trash"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Size Variants Manager Modal -->
<div class="modal fade" id="manageVariantsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header nt-modal-header-wood">
                <div>
                    <h5 class="modal-title fw-bold mb-0"><i class="bi bi-cup-straw me-2 text-nt-gold"></i>Size / Price Variants</h5>
                    <small class="text-white-50" id="varModalItemName"></small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-warm-surface">
                <!-- Add Variant Form -->
                <form method="POST" action="" class="card card-garden mb-3">
                    <?= $csrfField ?>
                    <input type="hidden" name="action" value="variant_add">
                    <input type="hidden" name="item_id" id="varAddItemId">
                    <div class="card-body p-3">
                        <div class="small fw-bold text-nt-dark mb-2">Add New Size Option</div>
                        <div class="row g-2 align-items-center">
                            <div class="col-sm-4">
                                <input type="text" class="form-control form-control-sm" name="size_label" placeholder="e.g. Medium 16oz, Large 22oz" required maxlength="40">
                            </div>
                            <div class="col-sm-3">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text">₱</span>
                                    <input type="number" class="form-control font-monospace" name="variant_price" step="0.01" min="0.01" placeholder="Price" required>
                                </div>
                            </div>
                            <div class="col-sm-2">
                                <input type="number" class="form-control form-control-sm font-monospace" name="variant_sort_order" value="1" min="0" max="99" title="Sort order">
                            </div>
                            <div class="col-sm-3 d-flex align-items-center justify-content-between gap-2">
                                <div class="form-check m-0">
                                    <input class="form-check-input" type="checkbox" name="is_default" value="1" id="varAddDefault">
                                    <label class="form-check-label small" for="varAddDefault">Default</label>
                                </div>
                                <button type="submit" class="btn btn-garden btn-sm text-nowrap"><i class="bi bi-plus-lg"></i> Add</button>
                            </div>
                        </div>
                    </div>
                </form>

                <!-- Existing Variants List -->
                <div class="table-responsive rounded-3 border bg-white">
                    <table class="table table-garden table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Size Label</th>
                                <th style="width: 120px;">Price (₱)</th>
                                <th style="width: 75px;">Order</th>
                                <th class="text-center">Default</th>
                                <th class="pe-3 text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="variantsTableBody">
                            <tr><td colspan="5" class="text-center py-4 text-nt-muted small">No size variants yet.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Hidden Action Forms -->
<form id="deleteForm" method="POST" action="" style="display: none;">
    <?= $csrfField ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="item_id" id="deleteItemId">
</form>

<form id="featuredForm" method="POST" action="" style="display: none;">
    <?= $csrfField ?>
    <input type="hidden" name="action" value="toggle_featured">
    <input type="hidden" name="item_id" id="featuredItemId">
</form>

<script>
    const VARIANTS_BY_ITEM = <?= safeJsonForHtml($variantsByItem) ?>;

    function previewAddImage(input) {
        const box = document.getElementById('addPreviewBox');
        const img = document.getElementById('addPreviewImg');
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) { img.src = e.target.result; box.style.display = 'block'; };
            reader.readAsDataURL(input.files[0]);
        } else {
            box.style.display = 'none';
        }
    }

    function previewEditImage(input) {
        const box = document.getElementById('editPreviewBox');
        const img = document.getElementById('editPreviewImg');
        const note = document.getElementById('editPreviewNote');
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) {
                img.src = e.target.result;
                box.style.display = 'block';
                note.textContent = 'New Selected Photo (will be saved)';
            };
            reader.readAsDataURL(input.files[0]);
        }
    }

    <?php if ($successMsg): ?>
        document.addEventListener('DOMContentLoaded', function() {
            Swal.fire({ icon: 'success', title: 'Success', text: <?= safeJsonForHtml($successMsg) ?>, timer: 2000, showConfirmButton: false });
        });
    <?php endif; ?>

    <?php if ($errorMsg): ?>
        document.addEventListener('DOMContentLoaded', function() {
            Swal.fire({ icon: 'error', title: 'Error', text: <?= safeJsonForHtml($errorMsg) ?> });
        });
    <?php endif; ?>

    function editItem(button) {
        document.getElementById('editItemId').value = button.getAttribute('data-id');
        document.getElementById('editName').value = button.getAttribute('data-name');
        document.getElementById('editCategory').value = button.getAttribute('data-category');
        document.getElementById('editPrice').value = button.getAttribute('data-price');
        document.getElementById('editDescription').value = button.getAttribute('data-description');
        document.getElementById('editFeatured').checked = button.getAttribute('data-featured') === '1';

        const existingImg = button.getAttribute('data-image') || '';
        document.getElementById('editExistingImageUrl').value = existingImg;
        document.getElementById('editImageFile').value = '';

        const previewBox = document.getElementById('editPreviewBox');
        const previewImg = document.getElementById('editPreviewImg');
        const previewNote = document.getElementById('editPreviewNote');

        if (existingImg) {
            previewImg.src = '<?= sanitize($basePath) ?>' + existingImg;
            previewNote.textContent = 'Current Photo';
            previewBox.style.display = 'block';
        } else {
            previewBox.style.display = 'none';
        }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('editItemModal')).show();
    }

    function toggleFeaturedItem(id) {
        document.getElementById('featuredItemId').value = id;
        document.getElementById('featuredForm').submit();
    }

    function openVariantsModal(itemId, itemName) {
        document.getElementById('varModalItemName').textContent = itemName;
        document.getElementById('varAddItemId').value = itemId;
        const tbody = document.getElementById('variantsTableBody');
        const vars = VARIANTS_BY_ITEM[String(itemId)] || [];
        const csrfVal = currentCsrfToken;

        if (!vars.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-nt-muted small">No size variants yet. Add one above (e.g., Medium 16oz, Large 22oz).</td></tr>';
        } else {
            tbody.innerHTML = vars.map(v => {
                const safeLbl = String(v.size_label).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
                return `
                    <tr>
                        <td class="ps-3">
                            <form method="POST" action="" id="varEdit_${v.id}">
                                <input type="hidden" name="csrf_token" value="${csrfVal}">
                                <input type="hidden" name="action" value="variant_update">
                                <input type="hidden" name="variant_id" value="${v.id}">
                                <input type="hidden" name="item_id" value="${itemId}">
                                <input type="text" class="form-control form-control-sm" name="size_label" value="${safeLbl}" required maxlength="40">
                        </td>
                        <td><input type="number" class="form-control form-control-sm font-monospace" name="variant_price" value="${Number(v.price).toFixed(2)}" step="0.01" min="0.01" required></td>
                        <td><input type="number" class="form-control form-control-sm font-monospace" name="variant_sort_order" value="${v.sort_order}" min="0" max="99"></td>
                        <td class="text-center"><input type="checkbox" class="form-check-input" name="is_default" value="1" ${v.is_default == 1 ? 'checked' : ''}></td>
                        <td class="pe-3 text-end text-nowrap">
                                <button type="submit" class="btn btn-xs btn-garden me-1"><i class="bi bi-check-lg"></i> Save</button>
                            </form>
                            <form method="POST" action="" class="d-inline" onsubmit="return confirm('Remove this size option?');">
                                <input type="hidden" name="csrf_token" value="${csrfVal}">
                                <input type="hidden" name="action" value="variant_delete">
                                <input type="hidden" name="variant_id" value="${v.id}">
                                <button type="submit" class="btn btn-xs btn-outline-danger"><i class="bi bi-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                `;
            }).join('');
        }
        bootstrap.Modal.getOrCreateInstance(document.getElementById('manageVariantsModal')).show();
    }

    function deleteItem(id) {
        Swal.fire({
            title: 'Are you sure?',
            text: "This item will be removed from the catalog.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#B83232',
            cancelButtonColor: '#5A655C',
            confirmButtonText: 'Yes, delete it!'
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('deleteItemId').value = id;
                document.getElementById('deleteForm').submit();
            }
        });
    }

    let currentCsrfToken = document.querySelector('input[name="csrf_token"]').value;

    async function toggleAvailability(itemId, checkbox) {
        const originalState = !checkbox.checked;
        const badge = document.getElementById('badge_' + itemId);
        const tr = checkbox.closest('tr');

        try {
            const formData = new FormData();
            formData.append('item_id', itemId);
            formData.append('csrf_token', currentCsrfToken);

            const response = await fetch('<?= sanitize($basePath) ?>/api/toggle_item.php', {
                method: 'POST',
                body: formData
            });

            const data = await response.json();

            if (data.success) {
                if (data.new_csrf_token) {
                    currentCsrfToken = data.new_csrf_token;
                    document.querySelectorAll('input[name="csrf_token"]').forEach(input => {
                        input.value = currentCsrfToken;
                    });
                }

                checkbox.checked = data.is_available == 1;
                tr.setAttribute('data-status', data.is_available == 1 ? 'available' : 'unavailable');

                if (data.is_available == 1) {
                    badge.className = 'badge badge-available';
                    badge.textContent = 'Available';
                } else {
                    badge.className = 'badge badge-unavailable';
                    badge.textContent = 'Unavailable';
                }

                Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 1500, timerProgressBar: true })
                    .fire({ icon: 'success', title: 'Availability updated' });
            } else {
                checkbox.checked = originalState;
                Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'Failed to update status.' });
            }
        } catch (error) {
            checkbox.checked = originalState;
            Swal.fire({ icon: 'error', title: 'Network Error', text: 'Could not connect to the server.' });
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        const searchInput = document.getElementById('searchInput');
        const categoryFilter = document.getElementById('categoryFilter');
        const statusFilter = document.getElementById('statusFilter');
        const rows = Array.from(document.querySelectorAll('.menu-row'));
        const paginationControls = document.getElementById('paginationControls');
        const pageInfo = document.getElementById('pageInfo');
        const btnPrev = document.getElementById('btnPrevPage');
        const btnNext = document.getElementById('btnNextPage');

        let currentPage = 1;
        const itemsPerPage = 10;
        let filteredRows = [...rows];

        function filterAndPaginate() {
            const searchTerm = searchInput.value.toLowerCase().trim();
            const selectedCategory = categoryFilter.value;
            const selectedStatus = statusFilter.value;

            filteredRows = rows.filter(row => {
                const name = row.getAttribute('data-name');
                const category = row.getAttribute('data-category');
                const status = row.getAttribute('data-status');
                const featured = row.getAttribute('data-featured');

                const matchesSearch = name.includes(searchTerm);
                const matchesCategory = selectedCategory === '' || category === selectedCategory;
                let matchesStatus = true;
                if (selectedStatus === 'featured') {
                    matchesStatus = featured === '1';
                } else if (selectedStatus !== '') {
                    matchesStatus = status === selectedStatus;
                }
                return matchesSearch && matchesCategory && matchesStatus;
            });

            currentPage = 1;
            renderPagination();
        }

        function renderPagination() {
            rows.forEach(row => row.style.display = 'none');

            const noItemsRow = document.getElementById('noMenuItemsRow');
            if (noItemsRow) {
                noItemsRow.style.display = (filteredRows.length === 0 && rows.length > 0) ? '' : 'none';
            }

            const totalPages = Math.ceil(filteredRows.length / itemsPerPage) || 1;

            if (filteredRows.length > itemsPerPage) {
                paginationControls.style.removeProperty('display');
                pageInfo.textContent = `Page ${currentPage} of ${totalPages} (${filteredRows.length} items)`;
                btnPrev.disabled = currentPage === 1;
                btnNext.disabled = currentPage === totalPages;
            } else {
                paginationControls.style.setProperty('display', 'none', 'important');
            }

            const start = (currentPage - 1) * itemsPerPage;
            const end = start + itemsPerPage;
            filteredRows.slice(start, end).forEach(row => row.style.display = '');
        }

        window.changePage = function(delta) {
            const totalPages = Math.ceil(filteredRows.length / itemsPerPage) || 1;
            currentPage += delta;
            if (currentPage < 1) currentPage = 1;
            if (currentPage > totalPages) currentPage = totalPages;
            renderPagination();
        };

        searchInput.addEventListener('input', filterAndPaginate);
        categoryFilter.addEventListener('change', filterAndPaginate);
        statusFilter.addEventListener('change', filterAndPaginate);

        filterAndPaginate();
    });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
