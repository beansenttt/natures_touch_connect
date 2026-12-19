<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin Staff & RFID Management
 * Delegates cleanly to MVC Controller AdminStaffController::index()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminStaffController())->index();
