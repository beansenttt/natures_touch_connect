<?php declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';

sendSecurityHeaders();
checkRateLimit('api_iot_attendance', 120, 60);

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

$uidRaw    = (string)($payload['uid'] ?? $payload['rfid_uid'] ?? '');
$deviceKey = trim((string)($payload['device_key'] ?? 'cafe-main-esp32'));
$firmware  = isset($payload['firmware']) ? trim((string)$payload['firmware']) : null;

$uid = normalizeRfidUid($uidRaw);
if ($uid === null) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Invalid RFID UID format.']);
    exit;
}

try {
    $db = Database::getInstance();
    ensureIotTables($db);

    $safeKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', $deviceKey) ?: 'cafe-main-esp32';
    $safeKey = substr($safeKey, 0, 64);

    upsertIotDeviceHeartbeat($db, $safeKey, $firmware, getClientIp());

    // Look up staff member bound to this RFID card via staff_rfid_cards
    $uStmt = $db->prepare("
        SELECT u.`id`, u.`username`, u.`full_name`, u.`role`, u.`is_active`
        FROM `staff_rfid_cards` c
        INNER JOIN `users` u ON u.`id` = c.`user_id`
        WHERE c.`rfid_uid` = ?
        LIMIT 1
    ");
    $uStmt->execute([$uid]);
    $staff = $uStmt->fetch(PDO::FETCH_ASSOC);

    if (!$staff || (int)$staff['is_active'] !== 1) {
        $reason = $staff ? 'Account Inactive' : 'Unknown Card!';

        // Dedupe rapid repeated scans of the same unknown card within cooldown window
        $recentUnkStmt = $db->prepare("
            SELECT COUNT(*) FROM `staff_attendance_logs`
            WHERE `rfid_uid` = ? AND `action` = 'UNKNOWN'
              AND `tapped_at` >= DATE_SUB(NOW(), INTERVAL ? SECOND)
        ");
        $recentUnkStmt->execute([$uid, NT_RFID_TAP_COOLDOWN_SEC]);

        if ((int)$recentUnkStmt->fetchColumn() === 0) {
            $insUnk = $db->prepare("
                INSERT INTO `staff_attendance_logs` (`user_id`, `rfid_uid`, `staff_name`, `action`, `device_key`, `tapped_at`)
                VALUES (?, ?, ?, 'UNKNOWN', ?, NOW())
            ");
            $insUnk->execute([
                $staff ? (int)$staff['id'] : null,
                $uid,
                $staff ? ($staff['full_name'] . ' (Inactive)') : 'Unknown Card',
                $safeKey
            ]);

            logAuditEvent(
                'IOT',
                'RFID_UNKNOWN_CARD',
                sprintf("Unrecognized or inactive RFID tap [%s] on device %s.", $uid, $safeKey),
                'WARNING',
                "RFID {$uid}",
                ['rfid_uid' => $uid, 'device_key' => $safeKey],
                ['user_id' => null, 'username' => $safeKey, 'full_name' => 'ESP32 RFID Terminal', 'role' => 'iot']
            );
        }

        $shift = getLiveClockedInSummary($db);
        echo json_encode([
            'ok' => true,
            'success' => true,
            'status' => 'UNKNOWN',
            'uid' => $uid,
            'name' => $reason,
            'lcd_line1' => substr($reason, 0, 16),
            'lcd_line2' => substr($uid, 0, 16),
            'in_count' => $shift['in_count'],
            'total_staff' => $shift['enrolled_count'],
            'server_time' => date('Y-m-d H:i:s')
        ]);
        exit;
    }

    $userId = (int)$staff['id'];
    $fullName = (string)$staff['full_name'];
    $lcdName = substr($fullName, 0, 16);

    // Server-side double-tap cooldown check
    $lastTapStmt = $db->prepare("
        SELECT `id`, `action`, `tapped_at`, TIMESTAMPDIFF(SECOND, `tapped_at`, NOW()) AS age_sec
        FROM `staff_attendance_logs`
        WHERE `user_id` = ? AND `action` IN ('TIME_IN', 'TIME_OUT')
        ORDER BY `id` DESC
        LIMIT 1
    ");
    $lastTapStmt->execute([$userId]);
    $lastTap = $lastTapStmt->fetch(PDO::FETCH_ASSOC);

    if ($lastTap && (int)$lastTap['age_sec'] < NT_RFID_TAP_COOLDOWN_SEC) {
        $shift = getLiveClockedInSummary($db);
        echo json_encode([
            'ok' => true,
            'success' => true,
            'status' => 'COOLDOWN',
            'uid' => $uid,
            'name' => $fullName,
            'lcd_line1' => 'Already Logged!',
            'lcd_line2' => $lcdName,
            'in_count' => $shift['in_count'],
            'total_staff' => $shift['enrolled_count'],
            'server_time' => date('Y-m-d H:i:s')
        ]);
        exit;
    }

    // Determine next action based on today's latest attendance entry
    $todayStmt = $db->prepare("
        SELECT `action` FROM `staff_attendance_logs`
        WHERE `user_id` = ? AND `action` IN ('TIME_IN', 'TIME_OUT') AND DATE(`tapped_at`) = CURDATE()
        ORDER BY `id` DESC
        LIMIT 1
    ");
    $todayStmt->execute([$userId]);
    $lastTodayAction = $todayStmt->fetchColumn();
    $nextAction = ($lastTodayAction === 'TIME_IN') ? 'TIME_OUT' : 'TIME_IN';

    $insStmt = $db->prepare("
        INSERT INTO `staff_attendance_logs` (`user_id`, `rfid_uid`, `staff_name`, `action`, `device_key`, `tapped_at`)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");
    $insStmt->execute([$userId, $uid, $fullName, $nextAction, $safeKey]);

    logAuditEvent(
        'IOT',
        $nextAction === 'TIME_IN' ? 'RFID_TIME_IN' : 'RFID_TIME_OUT',
        sprintf("Staff %s (@%s) recorded %s via RFID card [%s].", $fullName, $staff['username'], str_replace('_', ' ', $nextAction), $uid),
        'SUCCESS',
        "User @{$staff['username']}",
        ['user_id' => $userId, 'rfid_uid' => $uid, 'action' => $nextAction, 'device_key' => $safeKey],
        ['user_id' => $userId, 'username' => (string)$staff['username'], 'full_name' => $fullName, 'role' => (string)$staff['role']]
    );

    $shift = getLiveClockedInSummary($db);

    echo json_encode([
        'ok' => true,
        'success' => true,
        'status' => $nextAction,
        'uid' => $uid,
        'name' => $fullName,
        'lcd_line1' => $nextAction === 'TIME_IN' ? 'Welcome! TIME IN' : 'TIME OUT - Bye!',
        'lcd_line2' => $lcdName,
        'in_count' => $shift['in_count'],
        'total_staff' => $shift['enrolled_count'],
        'server_time' => date('Y-m-d H:i:s')
    ]);
} catch (Throwable $e) {
    error_log('iot_attendance API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Server error processing attendance tap.']);
}
