<?php declare(strict_types=1);

/**
 * MVC Controller: Cafe Gallery Photo Management
 */
class AdminGalleryController
{
    private function processGalleryImageUpload(array $file): ?string {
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

        $targetDir = NT_ROOT . '/assets/images/uploads/';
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

    private function isGalleryImageInUse(PDO $db, string $imgUrl, int $excludeGalleryId = 0): bool {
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

    public function index(): void
    {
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



        /**
         * Checks whether an image is referenced in menu_items or other gallery items.
         * Protects default items and shared assets from disk unlinking.
         */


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
                            $uploaded = $this->processGalleryImageUpload($_FILES['image_file']);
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
                            $uploaded = $this->processGalleryImageUpload($_FILES['image_file']);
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
                        $uploaded = $this->processGalleryImageUpload($_FILES['image_file']);
                        if ($uploaded) {
                            $imgStmt = $db->prepare("SELECT image_url FROM gallery_items WHERE id = ?");
                            $imgStmt->execute([$id]);
                            $oldImg = $imgStmt->fetchColumn();

                            $stmt = $db->prepare("UPDATE gallery_items SET image_url = ? WHERE id = ?");
                            if ($stmt->execute([$uploaded, $id])) {
                                if (!empty($oldImg) && str_starts_with($oldImg, '/assets/images/uploads/')) {
                                    if (!$this->isGalleryImageInUse($db, $oldImg, $id)) {
                                        $fullOldPath = NT_ROOT . $oldImg;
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
                                if (!$this->isGalleryImageInUse($db, $oldImg, $id)) {
                                    $fullOldPath = NT_ROOT . $oldImg;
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
        View::render('admin/manage_gallery', get_defined_vars());
    }
}
