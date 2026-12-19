<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin Gallery Management
 * Delegates cleanly to MVC Controller AdminGalleryController::index()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminGalleryController())->index();
