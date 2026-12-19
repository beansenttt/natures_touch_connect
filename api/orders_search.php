<?php declare(strict_types=1);

/**
 * Route Entrypoint: Orders History Search API
 * Delegates cleanly to MVC Controller PosController::ordersSearchApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PosController())->ordersSearchApi();
