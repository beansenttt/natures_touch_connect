<?php declare(strict_types=1);

/**
 * Route Entrypoint: Public Live Customer Menu
 * Delegates cleanly to MVC Controller PublicController::menu()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PublicController())->menu();
