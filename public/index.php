<?php declare(strict_types=1);

/**
 * Route Entrypoint: Public Storefront Home
 * Delegates cleanly to MVC Controller PublicController::home()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PublicController())->home();
