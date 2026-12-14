<?php declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';

sendSecurityHeaders();
checkRateLimit('api_iot_environment', 120, 60);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Method not allowed']);
    exit;
}

requireIotDeviceAuth();

$rawBody = file_get_contents('php://input');
$payload = is_string($rawBody) && trim($rawBody) !== '' ? json_decode($rawBody, true) : null;
if (!is_array($payload)) {
    $payload = $_POST;
}

$tempRaw = $payload['temperature'] ?? $payload['temperature_c'] ?? null;
$humRaw  = $payload['humidity'] ?? $payload['humidity_pct'] ?? null;
$deviceKey = trim((string)($payload['device_key'] ?? 'cafe-main-esp32'));
$firmware  = isset($payload['firmware']) ? trim((string)$payload['firmware']) : null;

if (!is_numeric($tempRaw) || !is_numeric($humRaw)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Valid numeric temperature and humidity are required.']);
    exit;
}

$tempC = round((float)$tempRaw, 2);
$humPct = round((float)$humRaw, 2);

if (!is_finite($tempC) || !is_finite($humPct) || $tempC < -10.0 || $tempC > 60.0 || $humPct < 0.0 || $humPct > 100.0) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Sensor reading out of valid DHT22 physical bounds.']);
    exit;
}

try {
    $db = Database::getInstance();
    ensureIotTables($db);

    $safeKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', $deviceKey) ?: 'cafe-main-esp32';
    $safeKey = substr($safeKey, 0, 64);

    upsertIotDeviceHeartbeat($db, $safeKey, $firmware, getClientIp());

    $stmt = $db->prepare("
        INSERT INTO `iot_environment_logs` (`device_key`, `temperature_c`, `humidity_pct`, `recorded_at`)
        VALUES (?, ?, ?, NOW())
    ");
    $stmt->execute([$safeKey, $tempC, $humPct]);

    $shift = getLiveClockedInSummary($db);

    echo json_encode([
        'ok' => true,
        'success' => true,
        'id' => (int)$db->lastInsertId(),
        'temperature_c' => $tempC,
        'humidity_pct' => $humPct,
        'in_count' => $shift['in_count'],
        'total_staff' => $shift['enrolled_count'],
        'server_time' => date('Y-m-d H:i:s')
    ]);
} catch (Throwable $e) {
    error_log('iot_environment API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Server error recording telemetry.']);
}
