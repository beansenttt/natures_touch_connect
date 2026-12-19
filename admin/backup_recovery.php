<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin Backup & Recovery Center
 * Delegates cleanly to MVC Controller AdminBackupController::index()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminBackupController())->index();
