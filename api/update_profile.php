<?php declare(strict_types=1);

/**
 * Route Entrypoint: Staff Profile & Password Update API
 * Delegates cleanly to MVC Controller AdminStaffController::updateProfileApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminStaffController())->updateProfileApi();
