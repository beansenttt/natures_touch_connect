<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();
$basePath = getBasePath();

$successMsg = '';
$errorMsg = '';

// Handle Actions (Add, Edit, Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
        $errorMsg = "Invalid CSRF token.";
    } else {
        $action = $_POST['action'] ?? '';
        
        if ($action === 'add' || $action === 'edit') {
            $name = trim($_POST['name'] ?? '');
            $categoryId = (int)($_POST['category_id'] ?? 0);
            $price = (float)($_POST['price'] ?? 0);
            $description = trim($_POST['description'] ?? '');
            $imageUrl = trim($_POST['existing_image_url'] ?? '');
            
            // Handle Direct Photo Upload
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
                        $stmt = $db->prepare("INSERT INTO menu_items (category_id, name, description, price, image_url) VALUES (?, ?, ?, ?, ?)");
                        if ($stmt->execute([$categoryId, $name, $description, $price, $imageUrl])) {
                            $newItemId = (int)$db->lastInsertId();
                            logAuditEvent(
                                'MENU',
                                'MENU_ITEM_CREATE',
                                sprintf("Added new menu item '%s' (₱%s).", $name, number_format($price, 2)),
                                'SUCCESS',
                                "Item #{$newItemId}",
                                ['item_id' => $newItemId, 'name' => $name, 'category_id' => $categoryId, 'price' => $price]
                            );
                            $successMsg = "Menu item added successfully.";
                        } else {
                            $errorMsg = "Failed to add menu item.";
                        }
                    } elseif ($action === 'edit') {
                        $id = (int)($_POST['item_id'] ?? 0);
                        if ($id > 0) {
                            $stmt = $db->prepare("UPDATE menu_items SET category_id = ?, name = ?, description = ?, price = ?, image_url = ? WHERE id = ?");
                            if ($stmt->execute([$categoryId, $name, $description, $price, $imageUrl, $id])) {
                                logAuditEvent(
                                    'MENU',
                                    'MENU_ITEM_UPDATE',
                                    sprintf("Updated menu item #%d ('%s', ₱%s).", $id, $name, number_format($price, 2)),
                                    'INFO',
                                    "Item #{$id}",
                                    ['item_id' => $id, 'name' => $name, 'category_id' => $categoryId, 'price' => $price]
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
        }
    }
}

// Fetch Categories
$categories = $db->query("SELECT * FROM categories ORDER BY sort_order, name")->fetchAll(PDO::FETCH_ASSOC);

// Fetch All Menu Items (Exclude deleted)
$stmt = $db->query("
    SELECT m.*, c.name as category_name 
    FROM menu_items m 
    JOIN categories c ON m.category_id = c.id 
    WHERE m.is_deleted = 0 
    ORDER BY c.sort_order, m.name
");
$menuItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Menu Management";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <div class="admin-page-header d-flex flex-column flex-md-row justify-content-between align-items-md-center">
        <div>
            <h2 class="mb-1">Menu Catalog</h2>
            <p class="text-nt-muted small mb-0">Create, edit, upload dish photography, and toggle live availability across POS &amp; website.</p>
        </div>
        <div class="mt-3 mt-md-0">
            <button type="button" class="btn btn-garden shadow-xs" data-bs-toggle="modal" data-bs-target="#addItemModal">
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
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- Menu Table -->
    <div class="card card-garden mobile-card-wrapper admin-anim-2">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-garden table-hover align-middle mb-0" id="menuTable">
                    <thead>
                        <tr>
                            <th class="ps-3" style="width: 44px;">#</th>
                            <th style="width: 64px;">Photo</th>
                            <th>Name &amp; Description</th>
                            <th>Category</th>
                            <th class="text-nowrap">Price</th>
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
                        ?>
                        <tr class="menu-row" data-name="<?= strtolower(sanitize($item['name'])) ?>" data-category="<?= sanitize($item['category_name']) ?>" data-status="<?= $item['is_available'] ? 'available' : 'unavailable' ?>">
                            <td class="menu-td-num ps-3 fw-semibold text-nt-muted font-monospace"><?= $count++ ?></td>
                            <td class="menu-td-photo">
                                <?php if (!empty($item['image_url'])): ?>
                                    <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="<?= sanitize($item['name']) ?>" class="menu-item-thumb" loading="lazy">
                                <?php else: ?>
                                    <div class="menu-item-placeholder"><i class="bi <?= $fallbackIcon ?>"></i></div>
                                <?php endif; ?>
                            </td>
                            <td class="menu-td-name">
                                <div class="fw-bold text-nt-dark"><?= sanitize($item['name']) ?></div>
                                <?php if (!empty($item['description'])): ?>
                                    <small class="text-nt-muted d-block text-truncate" style="max-width: 220px;"><?= sanitize($item['description']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td class="menu-td-cat">
                                <span class="badge nt-badge-sage rounded-pill"><?= sanitize($item['category_name']) ?></span>
                            </td>
                            <td class="menu-td-price fw-bold text-nt-primary font-monospace tabular-nums text-nowrap">₱<?= number_format((float)$item['price'], 2) ?></td>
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
                            <td class="menu-td-actions pe-3 text-end">
                                <button type="button" class="btn btn-sm btn-outline-garden-dark me-1"
                                        onclick="editItem(this)"
                                        data-id="<?= $item['id'] ?>"
                                        data-name="<?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-category="<?= $item['category_id'] ?>"
                                        data-price="<?= $item['price'] ?>"
                                        data-description="<?= htmlspecialchars((string)($item['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        data-image="<?= htmlspecialchars((string)($item['image_url'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                        title="Edit Item" aria-label="Edit <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteItem(<?= $item['id'] ?>)" title="Delete Item" aria-label="Delete <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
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
     MODALS: ADD & EDIT MENU ITEM WITH STYLED PHOTO UPLOAD PANEL
     ========================================================================= -->

<!-- Add Item Modal -->
<div class="modal fade" id="addItemModal" tabindex="-1" aria-labelledby="addItemModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="addItemModalLabel">
                    <i class="bi bi-plus-circle me-2 text-nt-gold"></i>Add Menu Item
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfInputField() ?>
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
                    <!-- Styled Photo Upload Panel -->
                    <div class="mb-2">
                        <label for="addImageFile" class="form-label">
                            <i class="bi bi-image me-1 text-nt-primary"></i>Upload Product Photo
                        </label>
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
                <h5 class="modal-title fw-bold" id="editItemModalLabel">
                    <i class="bi bi-pencil-square me-2 text-nt-gold"></i>Edit Menu Item
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfInputField() ?>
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
                    <!-- Styled Photo Upload Panel for Edit -->
                    <div class="mb-2">
                        <label for="editImageFile" class="form-label">
                            <i class="bi bi-image me-1 text-nt-primary"></i>Product Photo
                        </label>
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

<!-- Hidden Delete Form -->
<form id="deleteForm" method="POST" action="" style="display: none;">
    <?= csrfInputField() ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="item_id" id="deleteItemId">
</form>

<script>
    // Live Image Preview Functions
    function previewAddImage(input) {
        const box = document.getElementById('addPreviewBox');
        const img = document.getElementById('addPreviewImg');
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) {
                img.src = e.target.result;
                box.style.display = 'block';
            };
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
            Swal.fire({
                icon: 'success',
                title: 'Success',
                text: '<?= addslashes($successMsg) ?>',
                timer: 2000,
                showConfirmButton: false
            });
        });
    <?php endif; ?>

    <?php if ($errorMsg): ?>
        document.addEventListener('DOMContentLoaded', function() {
            Swal.fire({
                icon: 'error',
                title: 'Error',
                text: '<?= addslashes($errorMsg) ?>'
            });
        });
    <?php endif; ?>

    // Edit Item Modal Pre-fill
    function editItem(button) {
        document.getElementById('editItemId').value = button.getAttribute('data-id');
        document.getElementById('editName').value = button.getAttribute('data-name');
        document.getElementById('editCategory').value = button.getAttribute('data-category');
        document.getElementById('editPrice').value = button.getAttribute('data-price');
        document.getElementById('editDescription').value = button.getAttribute('data-description');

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

        var editModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('editItemModal'));
        editModal.show();
    }

    // Delete Item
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

    // Toggle Availability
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

                const Toast = Swal.mixin({
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 1500,
                    timerProgressBar: true
                });
                Toast.fire({
                    icon: 'success',
                    title: 'Availability updated'
                });
            } else {
                checkbox.checked = originalState;
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: data.message || 'Failed to update status.'
                });
            }
        } catch (error) {
            checkbox.checked = originalState;
            Swal.fire({
                icon: 'error',
                title: 'Network Error',
                text: 'Could not connect to the server.'
            });
        }
    }

    // Client-side table filtering & pagination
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

                const matchesSearch = name.includes(searchTerm);
                const matchesCategory = selectedCategory === '' || category === selectedCategory;
                const matchesStatus = selectedStatus === '' || status === selectedStatus;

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
            const pageRows = filteredRows.slice(start, end);

            pageRows.forEach(row => row.style.display = '');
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
