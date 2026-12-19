<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin Analytics Dashboard
 * Delegates cleanly to MVC Controller AdminDashboardController::index()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminDashboardController())->index();
