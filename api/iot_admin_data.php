<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin IoT Dashboard JSON API
 * Delegates cleanly to MVC Controller IoTController::adminDataApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new IoTController())->adminDataApi();
