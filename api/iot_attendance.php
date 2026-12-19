<?php declare(strict_types=1);

/**
 * Route Entrypoint: ESP32 RC522 RFID Attendance API
 * Delegates cleanly to MVC Controller IoTController::attendanceApi()
 */
require_once __DIR__ . '/../app/bootstrap.php';
(new IoTController())->attendanceApi();
