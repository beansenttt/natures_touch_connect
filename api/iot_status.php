<?php declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';

sendSecurityHeaders();
checkRateLimit('api_iot_status', 120, 60);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

try {
    $db = Database::getInstance();
    $latest = getLatestEnvironmentReading($db);

    // Public-safe payload ONLY (never exposes staff, RFID UIDs, or device IP)
    echo json_encode([
        'ok' => true,
        'has_reading' => $latest['has_reading'],
        'online' => $latest['online'],
        'temperature_c' => $latest['temperature_c'],
        'humidity_pct' => $latest['humidity_pct'],
        'recorded_at' => $latest['recorded_at'],
        'age_sec' => $latest['age_sec'],
        'comfort' => $latest['comfort']
    ]);
} catch (Throwable $e) {
    error_log('iot_status API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'has_reading' => false, 'online' => false]);
}
