<?php declare(strict_types=1);

/**
 * Route Entrypoint: Public Garden Climate Status API
 * Delegates cleanly to MVC Controller IoTController::statusApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new IoTController())->statusApi();
