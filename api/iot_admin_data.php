<?php declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';

sendSecurityHeaders();
checkRateLimit('api_iot_admin_data', 120, 60);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

requireApiAuth('admin');

$range = strtolower(trim((string)($_GET['range'] ?? '24h')));
if (!in_array($range, ['1h', '24h', '7d'], true)) {
    $range = '24h';
}
$dateFilter = trim((string)($_GET['date'] ?? ''));
if ($dateFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter) !== 1) {
    $dateFilter = '';
}

try {
    $db = Database::getInstance();
    ensureIotTables($db);

    $latest = getLatestEnvironmentReading($db);
    $shift  = getLiveClockedInSummary($db);

    // Fetch environment series for requested window
    $intervalSql = match ($range) {
        '1h'  => 'INTERVAL 1 HOUR',
        '7d'  => 'INTERVAL 7 DAY',
        default => 'INTERVAL 24 HOUR',
    };

    $envStmt = $db->query("
        SELECT `temperature_c`, `humidity_pct`, `recorded_at`
        FROM `iot_environment_logs`
        WHERE `recorded_at` >= DATE_SUB(NOW(), {$intervalSql})
        ORDER BY `recorded_at` ASC, `id` ASC
        LIMIT 1200
    ");
    $rawRows = $envStmt->fetchAll(PDO::FETCH_ASSOC);

    // Downsample cleanly if dense (> 90 points) so Chart.js stays buttery smooth
    $totalRaw = count($rawRows);
    $maxPoints = 90;
    $step = $totalRaw > $maxPoints ? (int)ceil($totalRaw / $maxPoints) : 1;

    $labels = [];
    $temps  = [];
    $hums   = [];
    $sumT = 0.0; $sumH = 0.0;
    $minT = null; $maxT = null;
    $minH = null; $maxH = null;

    foreach ($rawRows as $idx => $r) {
        $t = round((float)$r['temperature_c'], 1);
        $h = round((float)$r['humidity_pct'], 1);
        $sumT += $t;
        $sumH += $h;
        $minT = $minT === null ? $t : min($minT, $t);
        $maxT = $maxT === null ? $t : max($maxT, $t);
        $minH = $minH === null ? $h : min($minH, $h);
        $maxH = $maxH === null ? $h : max($maxH, $h);

        if ($idx % $step === 0 || $idx === $totalRaw - 1) {
            $ts = strtotime((string)$r['recorded_at']) ?: time();
            $labels[] = $range === '7d' ? date('M d H:i', $ts) : date('h:i A', $ts);
            $temps[] = $t;
            $hums[]  = $h;
        }
    }

    $stats = [
        'count'    => $totalRaw,
        'temp_min' => $minT,
        'temp_avg' => $totalRaw > 0 ? round($sumT / $totalRaw, 1) : null,
        'temp_max' => $maxT,
        'hum_min'  => $minH,
        'hum_avg'  => $totalRaw > 0 ? round($sumH / $totalRaw, 1) : null,
        'hum_max'  => $maxH,
    ];

    // Attendance logs (filtered by date if provided, else last 100 entries)
    if ($dateFilter !== '') {
        $attStmt = $db->prepare("
            SELECT l.id, l.user_id, l.rfid_uid, l.staff_name, l.action, l.device_key, l.tapped_at,
                   u.username, u.role
            FROM `staff_attendance_logs` l
            LEFT JOIN `users` u ON u.id = l.user_id
            WHERE DATE(l.tapped_at) = ?
            ORDER BY l.tapped_at DESC, l.id DESC
            LIMIT 200
        ");
        $attStmt->execute([$dateFilter]);
    } else {
        $attStmt = $db->query("
            SELECT l.id, l.user_id, l.rfid_uid, l.staff_name, l.action, l.device_key, l.tapped_at,
                   u.username, u.role
            FROM `staff_attendance_logs` l
            LEFT JOIN `users` u ON u.id = l.user_id
            ORDER BY l.tapped_at DESC, l.id DESC
            LIMIT 100
        ");
    }
    $attLogs = $attStmt->fetchAll(PDO::FETCH_ASSOC);

    // Distinct recent unknown RFID cards that are NOT currently bound to any staff account
    $unkStmt = $db->query("
        SELECT l.rfid_uid, MAX(l.tapped_at) AS last_seen, COUNT(*) AS tap_count
        FROM `staff_attendance_logs` l
        LEFT JOIN `staff_rfid_cards` c ON c.rfid_uid = l.rfid_uid
        WHERE l.action = 'UNKNOWN' AND c.id IS NULL
        GROUP BY l.rfid_uid
        ORDER BY last_seen DESC
        LIMIT 8
    ");
    $unknownCards = $unkStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'ok' => true,
        'range' => $range,
        'latest' => $latest,
        'series' => [
            'labels' => $labels,
            'temperatures' => $temps,
            'humidities' => $hums,
        ],
        'stats' => $stats,
        'attendance' => [
            'summary' => $shift,
            'logs' => $attLogs,
            'unknown_cards' => $unknownCards,
        ],
        'server_time' => date('Y-m-d H:i:s')
    ]);
} catch (Throwable $e) {
    error_log('iot_admin_data API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Failed to load IoT telemetry data.']);
}
