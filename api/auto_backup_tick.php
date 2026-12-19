<?php declare(strict_types=1);

/**
 * Route Entrypoint: Opportunistic Automated Backup Tick API
 * Delegates cleanly to MVC Controller AdminBackupController::autoBackupTickApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminBackupController())->autoBackupTickApi();
