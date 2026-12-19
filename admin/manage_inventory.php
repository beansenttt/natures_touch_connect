<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin Inventory & Stocks
 * Delegates cleanly to MVC Controller AdminInventoryController::index()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminInventoryController())->index();
