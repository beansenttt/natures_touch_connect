<?php
require NT_APP_DIR . '/Views/layouts/header.php';
require NT_APP_DIR . '/Views/layouts/navbar.php';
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

<?php require NT_APP_DIR . '/Views/layouts/footer.php'; ?>
