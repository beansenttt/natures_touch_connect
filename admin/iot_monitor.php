<?php declare(strict_types=1);

/**
 * Route Entrypoint: Admin IoT & RFID Monitor
 * Delegates cleanly to MVC Controller IoTController::monitorPage()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new IoTController())->monitorPage();
