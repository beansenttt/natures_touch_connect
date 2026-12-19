<?php declare(strict_types=1);

/**
 * MVC Controller: ESP32 Garden Climate Telemetry & Contactless RFID Attendance
 */
class IoTController
{
    public function monitorPage(): void
    {
        require_once NT_APP_DIR . '/Models/IoTModel.php';

        sendSecurityHeaders();
        initSession();
        requireAuth('admin');

        $db = Database::getInstance();
        $basePath = getBasePath();
        ensureIotTables($db);

        // ============================================================================
        // CSV EXPORT HANDLERS (Environment Telemetry & RFID Staff Attendance)
        // ============================================================================
        $exportType = trim((string)($_GET['export'] ?? ''));
        if ($exportType === 'env_csv') {
            logAuditEvent(
                'IOT',
                'IOT_ENV_EXPORT_CSV',
                sprintf("Administrator @%s exported IoT Environment Telemetry to CSV.", $_SESSION['username'] ?? 'admin'),
                'INFO',
                'iot_environment_logs.csv'
            );

            $stmt = $db->query("
                SELECT id, device_key, temperature_c, humidity_pct, recorded_at
                FROM `iot_environment_logs`
                ORDER BY `recorded_at` DESC, `id` DESC
                LIMIT 5000
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="natures_touch_climate_logs_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Log ID', 'Device Key', 'Temperature (C)', 'Humidity (%)', 'Recorded At (PST)']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['id'], $r['device_key'], $r['temperature_c'], $r['humidity_pct'], $r['recorded_at']]);
            }
            fclose($out);
            exit;
        }

        if ($exportType === 'att_csv') {
            logAuditEvent(
                'IOT',
                'IOT_ATTENDANCE_EXPORT_CSV',
                sprintf("Administrator @%s exported RFID Staff Attendance Logs to CSV.", $_SESSION['username'] ?? 'admin'),
                'INFO',
                'staff_attendance_logs.csv'
            );

            $stmt = $db->query("
                SELECT l.id, l.tapped_at, l.staff_name, COALESCE(u.username, '') AS username,
                       COALESCE(u.role, '') AS role, l.rfid_uid, l.action, l.device_key
                FROM `staff_attendance_logs` l
                LEFT JOIN `users` u ON u.id = l.user_id
                ORDER BY l.tapped_at DESC, l.id DESC
                LIMIT 5000
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="natures_touch_attendance_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Log ID', 'Timestamp (PST)', 'Staff Name', 'Username', 'Role', 'RFID UID', 'Action', 'Device']);
            foreach ($rows as $r) {
                fputcsv($out, [$r['id'], $r['tapped_at'], $r['staff_name'], $r['username'], $r['role'], $r['rfid_uid'], $r['action'], $r['device_key']]);
            }
            fclose($out);
            exit;
        }

        $latest = getLatestEnvironmentReading($db);
        $shift  = getLiveClockedInSummary($db);

        $pageTitle = "IoT & Attendance - Nature's Touch";
        View::render('admin/iot_monitor', get_defined_vars());
    }

    public function statusApi(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once NT_APP_DIR . '/Models/IoTModel.php';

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
    }

    public function environmentApi(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once NT_APP_DIR . '/Models/IoTModel.php';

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
    }

    public function attendanceApi(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once NT_APP_DIR . '/Models/IoTModel.php';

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
    }

    public function adminDataApi(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once NT_APP_DIR . '/Models/IoTModel.php';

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
    }
}
