<?php declare(strict_types=1);

/**
 * Route Entrypoint: Staff Secure Logout
 * Delegates cleanly to MVC Controller AuthController::logout()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AuthController())->logout();
