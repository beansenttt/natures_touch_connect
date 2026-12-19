<?php declare(strict_types=1);

/**
 * Route Entrypoint: Live POS Menu Catalog API
 * Delegates cleanly to MVC Controller PosController::menuDataApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PosController())->menuDataApi();
