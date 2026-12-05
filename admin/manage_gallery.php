<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$limiter = RateLimiter::getInstance();
if ($limiter->isRateLimited('admin_gallery', 100, 60)) {
    http_response_code(429);
    header('Retry-After: 60');
    die('Too many requests. Please wait before retrying.');
}
$limiter->hit('admin_gallery', 100, 60);

$db = Database::getInstance();
$basePath = getBasePath();

$successMsg = '';
$errorMsg = '';

function processGalleryImageUpload(array $file): ?string {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        return null;
    }

    $fileInfo = @getimagesize($file['tmp_name']);
    if ($fileInfo === false) {
        return null;
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext === 'jpeg') $ext = 'jpg';

    if (!in_array($fileInfo['mime'], $allowedMimes, true) || !in_array($ext, $allowedExts, true)) {
        return null;
    }

    $targetDir = __DIR__ . '/../assets/images/uploads/';
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0755, true);
    }

    $newFileName = 'gallery_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destPath = $targetDir . $newFileName;

    if (move_uploaded_file($file['tmp_name'], $destPath)) {
        return '/assets/images/uploads/' . $newFileName;
    }

    return null;
}

/**
 * Checks whether an image is referenced in menu_items or other gallery items.
 * Protects default items and shared assets from disk unlinking.
 */
function isGalleryImageInUse(PDO $db, string $imgUrl, int $excludeGalleryId = 0): bool {
    if (empty($imgUrl)) {
        return false;
    }
    $filename = basename($imgUrl);
    // Protect default uploaded item assets
    if (str_starts_with($filename, 'item_')) {
        return true;
    }
    // Check menu_items
    $menuStmt = $db->prepare("SELECT COUNT(*) FROM menu_items WHERE image_url = ? OR image_url = ? OR image_url LIKE ?");
    $menuStmt->execute([$imgUrl, ltrim($imgUrl, '/'), '%' . $filename]);
    if ((int)$menuStmt->fetchColumn() > 0) {
        return true;
    }
    // Check other gallery_items
    $galStmt = $db->prepare("SELECT COUNT(*) FROM gallery_items WHERE (image_url = ? OR image_url = ? OR image_url LIKE ?) AND id != ?");
    $galStmt->execute([$imgUrl, ltrim($imgUrl, '/'), '%' . $filename, $excludeGalleryId]);
    if ((int)$galStmt->fetchColumn() > 0) {
        return true;
    }
    return false;
}

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
        $errorMsg = "Invalid security token. Please try again.";
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add') {
            $title = trim($_POST['title'] ?? '');
            $badge = trim($_POST['badge_text'] ?? 'Cafe Life');
            $description = trim($_POST['description'] ?? '');
            $sortOrder = (int)($_POST['sort_order'] ?? 0);

            if ($title === '') {
                $errorMsg = "Title is required.";
            } else {
                $imageUrl = null;
                if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
                    $uploaded = processGalleryImageUpload($_FILES['image_file']);
                    if ($uploaded) {
                        $imageUrl = $uploaded;
                    } else {
                        $errorMsg = "Invalid image file. Please upload JPG, PNG, or WebP under 5MB.";
                    }
                }

                if (!$errorMsg) {
                    $stmt = $db->prepare("INSERT INTO gallery_items (title, badge_text, description, image_url, sort_order) VALUES (?, ?, ?, ?, ?)");
                    if ($stmt->execute([$title, $badge, $description, $imageUrl, $sortOrder])) {
                        $newGalId = (int)$db->lastInsertId();
                        logAuditEvent(
                            'GALLERY',
                            'GALLERY_CREATE',
                            sprintf("Added gallery snapshot '%s' [%s].", $title, $badge),
                            'SUCCESS',
                            "Gallery #{$newGalId}",
                            ['gallery_id' => $newGalId, 'title' => $title, 'badge' => $badge]
                        );
                        $successMsg = "New snapshot added to gallery successfully.";
                    } else {
                        $errorMsg = "Failed to add gallery snapshot.";
                    }
                }
            }
        } elseif ($action === 'edit') {
            $id = (int)($_POST['item_id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $badge = trim($_POST['badge_text'] ?? 'Cafe Life');
            $description = trim($_POST['description'] ?? '');
            $sortOrder = (int)($_POST['sort_order'] ?? 0);
            $existingImageUrl = trim($_POST['existing_image_url'] ?? '');

            if ($id <= 0 || $title === '') {
                $errorMsg = "Invalid item details or title is required.";
            } else {
                $imageUrl = $existingImageUrl;
                if (isset($_FILES['image_file']) && $_FILES['image_file']['error'] === UPLOAD_ERR_OK) {
                    $uploaded = processGalleryImageUpload($_FILES['image_file']);
                    if ($uploaded) {
                        $imageUrl = $uploaded;
                    } else {
                        $errorMsg = "Invalid image file. Please upload JPG, PNG, or WebP under 5MB.";
                    }
                }

                if (!$errorMsg) {
                    $stmt = $db->prepare("UPDATE gallery_items SET title = ?, badge_text = ?, description = ?, image_url = ?, sort_order = ? WHERE id = ?");
                    if ($stmt->execute([$title, $badge, $description, $imageUrl, $sortOrder, $id])) {
                        logAuditEvent(
                            'GALLERY',
                            'GALLERY_UPDATE',
                            sprintf("Updated gallery snapshot #%d ('%s').", $id, $title),
                            'INFO',
                            "Gallery #{$id}",
                            ['gallery_id' => $id, 'title' => $title, 'badge' => $badge]
                        );
                        $successMsg = "Gallery snapshot updated successfully.";
                    } else {
                        $errorMsg = "Failed to update gallery snapshot.";
                    }
                }
            }
        } elseif ($action === 'replace_photo') {
            $id = (int)($_POST['item_id'] ?? 0);
            if ($id <= 0) {
                $errorMsg = "Invalid gallery item ID.";
            } elseif (!isset($_FILES['image_file']) || $_FILES['image_file']['error'] !== UPLOAD_ERR_OK) {
                $errorMsg = "Please choose a valid photo to upload.";
            } else {
                $uploaded = processGalleryImageUpload($_FILES['image_file']);
                if ($uploaded) {
                    $imgStmt = $db->prepare("SELECT image_url FROM gallery_items WHERE id = ?");
                    $imgStmt->execute([$id]);
                    $oldImg = $imgStmt->fetchColumn();

                    $stmt = $db->prepare("UPDATE gallery_items SET image_url = ? WHERE id = ?");
                    if ($stmt->execute([$uploaded, $id])) {
                        if (!empty($oldImg) && str_starts_with($oldImg, '/assets/images/uploads/')) {
                            if (!isGalleryImageInUse($db, $oldImg, $id)) {
                                $fullOldPath = __DIR__ . '/..' . $oldImg;
                                if (file_exists($fullOldPath) && is_file($fullOldPath)) {
                                    @unlink($fullOldPath);
                                }
                            }
                        }
                        logAuditEvent(
                            'GALLERY',
                            'GALLERY_PHOTO_REPLACE',
                            sprintf("Replaced photo for gallery snapshot #%d.", $id),
                            'INFO',
                            "Gallery #{$id}",
                            ['gallery_id' => $id, 'new_image_url' => $uploaded]
                        );
                        $successMsg = "Photo replaced successfully!";
                    } else {
                        $errorMsg = "Database error updating photo.";
                    }
                } else {
                    $errorMsg = "Failed to upload photo. Ensure file is JPG, PNG, or WebP under 5MB.";
                }
            }
        } elseif ($action === 'delete') {
            $id = (int)($_POST['item_id'] ?? 0);
            if ($id > 0) {
                $imgStmt = $db->prepare("SELECT image_url FROM gallery_items WHERE id = ?");
                $imgStmt->execute([$id]);
                $oldImg = $imgStmt->fetchColumn();

                $stmt = $db->prepare("DELETE FROM gallery_items WHERE id = ?");
                if ($stmt->execute([$id])) {
                    if (!empty($oldImg) && str_starts_with($oldImg, '/assets/images/uploads/')) {
                        if (!isGalleryImageInUse($db, $oldImg, $id)) {
                            $fullOldPath = __DIR__ . '/..' . $oldImg;
                            if (file_exists($fullOldPath) && is_file($fullOldPath)) {
                                @unlink($fullOldPath);
                            }
                        }
                    }
                    logAuditEvent(
                        'GALLERY',
                        'GALLERY_DELETE',
                        sprintf("Deleted gallery snapshot #%d.", $id),
                        'WARNING',
                        "Gallery #{$id}",
                        ['gallery_id' => $id]
                    );
                    $successMsg = "Gallery item removed successfully.";
                } else {
                    $errorMsg = "Failed to delete gallery item.";
                }
            }
        }
    }
}

// Fetch all gallery items
$stmt = $db->query("SELECT * FROM gallery_items ORDER BY sort_order ASC, id ASC");
$galleryItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Manage Gallery - Nature's Touch";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Page Header Banner -->
    <div class="admin-page-header admin-anim-1 d-flex flex-column flex-md-row justify-content-between align-items-md-center">
        <div>
            <h2 class="mb-1">Gallery &amp; Showcase</h2>
            <p class="text-nt-muted small mb-0">
                <span class="admin-live-dot" aria-hidden="true"></span><?= count($galleryItems) ?> curated snapshot<?= count($galleryItems) === 1 ? '' : 's' ?> &bull; Live in &ldquo;Life at Nature's Touch&rdquo;
            </p>
        </div>
        <div class="mt-3 mt-md-0 d-grid d-sm-flex gap-2">
            <a href="<?= sanitize($basePath) ?>/public/index.php#gallerySection" target="_blank" rel="noopener noreferrer" class="btn btn-outline-garden-dark btn-sm shadow-xs d-inline-flex align-items-center justify-content-center gap-1">
                <i class="bi bi-box-arrow-up-right"></i><span>View Live Gallery</span>
            </a>
            <button type="button" class="btn btn-garden btn-sm shadow-xs d-inline-flex align-items-center justify-content-center gap-1" data-bs-toggle="modal" data-bs-target="#addGalleryModal">
                <i class="bi bi-plus-circle"></i><span>Add New Snapshot</span>
            </button>
        </div>
    </div>

    <!-- Gallery Management Grid -->
    <div class="row g-3">
        <?php $gIdx = 0; foreach ($galleryItems as $item): $gIdx++; $animStep = min($gIdx, 6); ?>
            <div class="col-xl-4 col-md-6 admin-anim-<?= $animStep ?>">
                <div class="card card-garden gallery-admin-card h-100">
                    <!-- 16:10 Photo Header Area -->
                    <div class="gallery-admin-media">
                        <?php if (!empty($item['image_url'])): ?>
                            <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="<?= sanitize($item['title']) ?>" loading="lazy" decoding="async">
                            <span class="gallery-glass-badge position-absolute bottom-0 start-0 m-2">
                                <i class="bi bi-check-circle-fill me-1 text-nt-gold"></i>Photo Active
                            </span>
                        <?php else: ?>
                            <div class="w-100 h-100 d-flex flex-column align-items-center justify-content-center text-white"
                                 style="background: linear-gradient(135deg, #0F291E 0%, #1B4332 100%);">
                                <i class="bi <?= sanitize($item['icon_class'] ?: 'bi-image') ?> fs-1 text-nt-gold mb-2"></i>
                                <span class="badge nt-badge-gold rounded-pill">No Photo Yet</span>
                            </div>
                        <?php endif; ?>

                        <span class="gallery-glass-badge position-absolute bottom-0 end-0 m-2 font-monospace">
                            Slot #<?= (int)$item['sort_order'] ?>
                        </span>
                    </div>

                    <!-- Card Body Info -->
                    <div class="card-body p-3 d-flex flex-column justify-content-between">
                        <div>
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <h5 class="font-heading fw-bold text-nt-dark mb-0 fs-6"><?= sanitize($item['title']) ?></h5>
                                <span class="badge nt-badge-sage rounded-pill text-nowrap">
                                    <?= sanitize($item['badge_text']) ?>
                                </span>
                            </div>
                            <p class="text-nt-muted small mb-3 text-truncate-2" style="min-height: 2.8em;">
                                <?= sanitize($item['description'] ?: 'No description added yet.') ?>
                            </p>
                        </div>

                        <!-- Card Action Buttons -->
                        <div class="d-flex gap-2 pt-2 border-top" style="border-color: var(--nt-border-subtle) !important;">
                            <button type="button" class="btn btn-garden btn-sm flex-grow-1"
                                    data-id="<?= (int)$item['id'] ?>"
                                    data-title="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-image="<?= sanitize($item['image_url'] ? $basePath . $item['image_url'] : '') ?>"
                                    onclick="handleReplacePhoto(this)">
                                <i class="bi bi-camera-fill me-1"></i><?= !empty($item['image_url']) ? 'Replace Photo' : 'Upload Photo' ?>
                            </button>
                            <button type="button" class="btn btn-outline-garden-dark btn-sm"
                                    data-item="<?= htmlspecialchars(json_encode($item), ENT_QUOTES, 'UTF-8') ?>"
                                    onclick="handleOpenEdit(this)" title="Edit Details" aria-label="Edit details">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <button type="button" class="btn btn-outline-danger btn-sm"
                                    data-id="<?= (int)$item['id'] ?>"
                                    data-title="<?= htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8') ?>"
                                    onclick="handleConfirmDelete(this)" title="Delete Item" aria-label="Delete item">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- =========================================================================
     MODAL: QUICK REPLACE / UPLOAD PHOTO
     ========================================================================= -->
<div class="modal fade" id="replacePhotoModal" tabindex="-1" aria-labelledby="replacePhotoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="replacePhotoModalLabel">
                    <i class="bi bi-camera-fill me-2 text-nt-gold"></i>Upload / Replace Photo
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfInputField() ?>
                <input type="hidden" name="action" value="replace_photo">
                <input type="hidden" name="item_id" id="replaceItemId">

                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label class="form-label fw-bold text-nt-dark" id="replaceItemTitleDisplay"></label>
                        <p class="text-nt-muted small mb-0">Choose an image from your device to publish on the live customer website.</p>
                    </div>

                    <!-- Current Photo Preview if any -->
                    <div id="replaceCurrentPreviewWrap" class="mb-3 text-center p-3 bg-white rounded-3 border" style="display: none;">
                        <span class="d-block small text-nt-muted mb-2">Current Active Photo</span>
                        <img id="replaceCurrentPreviewImg" src="" alt="Current" class="rounded-3 shadow-xs" style="max-height: 130px; max-width: 100%; object-fit: cover;">
                    </div>

                    <!-- File input drop panel -->
                    <div class="mb-3">
                        <label for="replaceFile" class="form-label">Select New Image File *</label>
                        <div class="nt-upload-panel">
                            <input type="file" class="form-control form-control-sm" id="replaceFile" name="image_file"
                                   accept="image/jpeg,image/png,image/webp,image/gif" required onchange="previewReplaceImage(this)">
                            <div class="form-text small mt-1">Supported: JPG, PNG, WebP (Max size: 5MB).</div>
                        </div>
                    </div>

                    <!-- New Selected Image Preview -->
                    <div id="replaceNewPreviewWrap" class="text-center p-3 bg-white rounded-3 border border-success" style="display: none;">
                        <span class="d-block small fw-bold text-nt-primary mb-2">
                            <i class="bi bi-check-circle me-1"></i>New Image Preview (Ready to Save)
                        </span>
                        <img id="replaceNewPreviewImg" src="" alt="Preview" class="rounded-3 shadow-xs" style="max-height: 160px; max-width: 100%; object-fit: cover;">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm">
                        <i class="bi bi-cloud-arrow-up-fill me-1"></i>Save &amp; Publish Photo
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL: ADD NEW SNAPSHOT
     ========================================================================= -->
<div class="modal fade" id="addGalleryModal" tabindex="-1" aria-labelledby="addGalleryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="addGalleryModalLabel">
                    <i class="bi bi-plus-circle me-2 text-nt-gold"></i>Add New Gallery Snapshot
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfInputField() ?>
                <input type="hidden" name="action" value="add">

                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label for="addTitle" class="form-label">Snapshot Title *</label>
                        <input type="text" class="form-control" id="addTitle" name="title" placeholder="e.g. Sunset Coffee Corner" required maxlength="100">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-sm-6">
                            <label for="addBadge" class="form-label">Badge Tag</label>
                            <input type="text" class="form-control" id="addBadge" name="badge_text" placeholder="e.g. Ambiance, Coffee, Food" value="Cafe Life" maxlength="50">
                        </div>
                        <div class="col-sm-6">
                            <label for="addSort" class="form-label">Order #</label>
                            <input type="number" class="form-control font-monospace" id="addSort" name="sort_order" value="<?= count($galleryItems) + 1 ?>" min="1">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="addDescription" class="form-label">Caption / Description</label>
                        <textarea class="form-control" id="addDescription" name="description" rows="2" placeholder="Brief caption describing this moment..."></textarea>
                    </div>
                    <div class="mb-2">
                        <label for="addImageFile" class="form-label">
                            <i class="bi bi-image me-1 text-nt-primary"></i>Upload Photo
                        </label>
                        <div class="nt-upload-panel">
                            <input type="file" class="form-control form-control-sm" id="addImageFile" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif" onchange="previewAddImage(this)">
                            <div class="form-text small mt-1">Upload an image file from your device (JPG, PNG, WebP up to 5MB).</div>
                            <div id="addPreviewWrap" class="mt-3 text-center" style="display: none;">
                                <img id="addPreviewImg" src="" alt="Preview" class="rounded-3 shadow-xs border" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm">
                        <i class="bi bi-check-lg me-1"></i>Save Snapshot
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL: EDIT SNAPSHOT DETAILS
     ========================================================================= -->
<div class="modal fade" id="editGalleryModal" tabindex="-1" aria-labelledby="editGalleryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="editGalleryModalLabel">
                    <i class="bi bi-pencil-square me-2 text-nt-gold"></i>Edit Snapshot Details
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
                        <label for="editTitle" class="form-label">Snapshot Title *</label>
                        <input type="text" class="form-control" id="editTitle" name="title" required maxlength="100">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-sm-6">
                            <label for="editBadge" class="form-label">Badge Tag</label>
                            <input type="text" class="form-control" id="editBadge" name="badge_text" maxlength="50">
                        </div>
                        <div class="col-sm-6">
                            <label for="editSort" class="form-label">Order #</label>
                            <input type="number" class="form-control font-monospace" id="editSort" name="sort_order" min="1">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="editDescription" class="form-label">Caption / Description</label>
                        <textarea class="form-control" id="editDescription" name="description" rows="2"></textarea>
                    </div>
                    <div class="mb-2">
                        <label for="editImageFile" class="form-label">
                            <i class="bi bi-image me-1 text-nt-primary"></i>Replace Photo (Optional)
                        </label>
                        <div class="nt-upload-panel">
                            <input type="file" class="form-control form-control-sm" id="editImageFile" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif" onchange="previewEditImage(this)">
                            <div class="form-text small mt-1">Leave empty to keep current photo.</div>
                            <div id="editPreviewWrap" class="mt-3 text-center" style="display: none;">
                                <img id="editPreviewImg" src="" alt="Preview" class="rounded-3 shadow-xs border" style="max-height: 140px; max-width: 100%; object-fit: cover;">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm">
                        <i class="bi bi-check-lg me-1"></i>Update Snapshot
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Hidden Delete Form -->
<form id="deleteGalleryForm" method="POST" action="" style="display: none;">
    <?= csrfInputField() ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="item_id" id="deleteItemId">
</form>

<script>
function handleReplacePhoto(btn) {
    const id = btn.getAttribute('data-id');
    const title = btn.getAttribute('data-title');
    const image = btn.getAttribute('data-image');
    openReplacePhotoModal(id, title, image);
}

function handleOpenEdit(btn) {
    try {
        const item = JSON.parse(btn.getAttribute('data-item'));
        openEditModal(item);
    } catch (e) {
        console.error('Error parsing gallery item data:', e);
    }
}

function handleConfirmDelete(btn) {
    const id = btn.getAttribute('data-id');
    const title = btn.getAttribute('data-title');
    confirmDelete(id, title);
}

function openReplacePhotoModal(id, title, currentImg) {
    document.getElementById('replaceItemId').value = id;
    document.getElementById('replaceItemTitleDisplay').textContent = 'Snapshot: "' + title + '"';
    document.getElementById('replaceFile').value = '';
    document.getElementById('replaceNewPreviewWrap').style.display = 'none';

    const currWrap = document.getElementById('replaceCurrentPreviewWrap');
    const currImg = document.getElementById('replaceCurrentPreviewImg');
    if (currentImg) {
        currImg.src = currentImg;
        currWrap.style.display = 'block';
    } else {
        currWrap.style.display = 'none';
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('replacePhotoModal')).show();
}

function previewReplaceImage(input) {
    const wrap = document.getElementById('replaceNewPreviewWrap');
    const img = document.getElementById('replaceNewPreviewImg');
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = function(e) {
            img.src = e.target.result;
            wrap.style.display = 'block';
        };
        reader.readAsDataURL(input.files[0]);
    } else {
        wrap.style.display = 'none';
    }
}

function openEditModal(item) {
    document.getElementById('editItemId').value = item.id;
    document.getElementById('editExistingImageUrl').value = item.image_url || '';
    document.getElementById('editTitle').value = item.title;
    document.getElementById('editBadge').value = item.badge_text || 'Cafe Life';
    document.getElementById('editSort').value = item.sort_order || 1;
    document.getElementById('editDescription').value = item.description || '';
    document.getElementById('editImageFile').value = '';

    const wrap = document.getElementById('editPreviewWrap');
    const img = document.getElementById('editPreviewImg');
    if (item.image_url) {
        img.src = '<?= sanitize($basePath) ?>' + item.image_url;
        wrap.style.display = 'block';
    } else {
        wrap.style.display = 'none';
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('editGalleryModal')).show();
}

function previewAddImage(input) {
    const wrap = document.getElementById('addPreviewWrap');
    const img = document.getElementById('addPreviewImg');
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = function(e) {
            img.src = e.target.result;
            wrap.style.display = 'block';
        };
        reader.readAsDataURL(input.files[0]);
    } else {
        wrap.style.display = 'none';
    }
}

function previewEditImage(input) {
    const wrap = document.getElementById('editPreviewWrap');
    const img = document.getElementById('editPreviewImg');
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = function(e) {
            img.src = e.target.result;
            wrap.style.display = 'block';
        };
        reader.readAsDataURL(input.files[0]);
    }
}

function confirmDelete(id, title) {
    Swal.fire({
        title: 'Delete Snapshot?',
        text: 'Are you sure you want to remove "' + title + '" from the gallery?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#B83232',
        cancelButtonColor: '#5A655C',
        confirmButtonText: 'Yes, delete it'
    }).then((result) => {
        if (result.isConfirmed) {
            document.getElementById('deleteItemId').value = id;
            document.getElementById('deleteGalleryForm').submit();
        }
    });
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
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
