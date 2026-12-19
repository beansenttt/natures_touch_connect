<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin Audit & Receipt Logs
 * Delegates cleanly to MVC Controller AdminAuditController::index()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new AdminAuditController())->index();
