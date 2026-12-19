<?php declare(strict_types=1);

/**
 * Route Entrypoint: Staff Login Portal
 * Delegates cleanly to MVC Controller AuthController::login()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AuthController())->login();
