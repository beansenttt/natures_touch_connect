<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin Menu Management
 * Delegates cleanly to MVC Controller AdminMenuController::index()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminMenuController())->index();
