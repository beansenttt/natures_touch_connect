<?php declare(strict_types=1);

/**
 * Route Entrypoint: POS Checkout API
 * Delegates cleanly to MVC Controller PosController::checkoutApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PosController())->checkoutApi();
