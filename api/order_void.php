<?php declare(strict_types=1);

/**
 * Route Entrypoint: POS Admin-Approved Void/Refund API
 * Delegates cleanly to MVC Controller PosController::voidOrderApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PosController())->voidOrderApi();
