<?php declare(strict_types=1);

/**
 * Route Entrypoint: Menu Item Availability Toggle API
 * Delegates cleanly to MVC Controller AdminMenuController::toggleItemApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminMenuController())->toggleItemApi();
