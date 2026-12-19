<?php declare(strict_types=1);

/**
 * Route Entrypoint: PWA Offline Sync CSRF Refresh API
 * Delegates cleanly to MVC Controller PosController::csrfRefreshApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new PosController())->csrfRefreshApi();
