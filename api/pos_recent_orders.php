<?php declare(strict_types=1);

/**
 * Route Entrypoint: POS Recent Orders API
 * Delegates cleanly to MVC Controller PosController::recentOrdersApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PosController())->recentOrdersApi();
