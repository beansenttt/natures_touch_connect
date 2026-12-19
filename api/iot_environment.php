<?php declare(strict_types=1);

/**
 * Route Entrypoint: ESP32 DHT22 Telemetry Ingestion API
 * Delegates cleanly to MVC Controller IoTController::environmentApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new IoTController())->environmentApi();
