<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';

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
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Minimalist Page Header -->
    <div class="admin-page-header admin-anim-1 d-flex flex-column flex-xl-row justify-content-between align-items-xl-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <h2 class="mb-0">IoT &amp; Attendance</h2>
                <span class="badge <?= $latest['online'] ? 'nt-badge-success' : 'nt-badge-neutral' ?> rounded-pill px-2 py-1" id="iotHeaderStatusBadge" style="font-size: 0.68rem;">
                    <span class="admin-live-dot" id="iotHeaderStatusDot" aria-hidden="true" style="<?= $latest['online'] ? '' : 'background: var(--nt-muted); animation: none;' ?>"></span>
                    <span id="iotHeaderStatusText"><?= $latest['online'] ? 'ESP32 Online' : 'ESP32 Standby' ?></span>
                </span>
            </div>
            <p class="text-nt-muted small mb-0">Live greenhouse climate telemetry (DHT22) and contactless RFID staff attendance (RC522).</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= sanitize($basePath) ?>/admin/manage_staff.php" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-person-vcard me-1"></i> Bind RFID Cards
            </a>
            <a href="<?= sanitize($basePath) ?>/admin/iot_monitor.php?export=env_csv" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-thermometer-half me-1 text-nt-primary"></i> Climate CSV
            </a>
            <a href="<?= sanitize($basePath) ?>/admin/iot_monitor.php?export=att_csv" class="btn btn-garden btn-sm text-nowrap">
                <i class="bi bi-file-earmark-spreadsheet me-1"></i> Attendance CSV
            </a>
        </div>
    </div>

    <!-- 4 Live Telemetry KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3 admin-anim-1">
            <div class="kpi-card-interactive orders" onclick="switchIotTab('tab-iot-climate')" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Temperature</div>
                        <div class="kpi-metric-value" id="iotKpiTemp">
                            <?= $latest['has_reading'] ? number_format((float)$latest['temperature_c'], 1) . '&deg;C' : '--.-&deg;C' ?>
                        </div>
                        <small class="text-nt-muted font-monospace tabular-nums" id="iotKpiTempRange">Min/Max --</small>
                    </div>
                    <div class="kpi-medallion d-none d-sm-flex"><i class="bi bi-thermometer-half"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span id="iotKpiComfort"><?= sanitize((string)$latest['comfort']['label']) ?></span>
                    <i class="bi bi-graph-up"></i>
                </div>
            </div>
        </div>

        <div class="col-6 col-xl-3 admin-anim-2">
            <div class="kpi-card-interactive sales" onclick="switchIotTab('tab-iot-climate')" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Humidity</div>
                        <div class="kpi-metric-value" id="iotKpiHum">
                            <?= $latest['has_reading'] ? number_format((float)$latest['humidity_pct'], 1) . '%' : '--.-%' ?>
                        </div>
                        <small class="text-nt-muted font-monospace tabular-nums" id="iotKpiHumRange">Min/Max --</small>
                    </div>
                    <div class="kpi-medallion d-none d-sm-flex"><i class="bi bi-droplet-half"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>Greenhouse Moisture</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <div class="col-6 col-xl-3 admin-anim-3">
            <div class="kpi-card-interactive revenue" onclick="switchIotTab('tab-iot-attendance')" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Staff On Duty</div>
                        <div class="kpi-metric-value text-nt-primary" id="iotKpiShiftCount">
                            <?= (int)$shift['in_count'] ?>/<?= (int)$shift['enrolled_count'] ?>
                        </div>
                        <small class="text-nt-muted">Clocked in today</small>
                    </div>
                    <div class="kpi-medallion d-none d-sm-flex"><i class="bi bi-person-check-fill"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>Attendance Roster</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <div class="col-6 col-xl-3 admin-anim-4">
            <div class="kpi-card-interactive items" onclick="refreshIotDashboard(true)" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">ESP32 Unit</div>
                        <div class="kpi-metric-value fs-5 mt-1" id="iotKpiDeviceState">
                            <?= $latest['online'] ? 'Connected' : 'Standby' ?>
                        </div>
                        <small class="text-nt-muted font-monospace tabular-nums text-truncate d-block" id="iotKpiLastPing">
                            <?= !empty($latest['recorded_at']) ? date('h:i:s A', strtotime($latest['recorded_at'])) : 'No ping yet' ?>
                        </small>
                    </div>
                    <div class="kpi-medallion d-none d-sm-flex"><i class="bi bi-cpu-fill"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>Refresh Telemetry</span>
                    <i class="bi bi-arrow-clockwise"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Segmented Main Tabs -->
    <ul class="nav nav-pills mb-3 gap-2 admin-anim-5 audit-tabs-bar" id="iotMainTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-semibold d-flex align-items-center justify-content-center gap-2 px-3 py-2" id="tab-iot-climate" data-bs-toggle="pill" data-bs-target="#pane-iot-climate" type="button" role="tab">
                <i class="bi bi-graph-up-arrow"></i>
                <span class="d-none d-sm-inline">Garden Climate &amp; Graphs</span>
                <span class="d-inline d-sm-none">Climate Graphs</span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-semibold d-flex align-items-center justify-content-center gap-2 px-3 py-2" id="tab-iot-attendance" data-bs-toggle="pill" data-bs-target="#pane-iot-attendance" type="button" role="tab">
                <i class="bi bi-person-vcard-fill"></i>
                <span class="d-none d-sm-inline">RFID Staff Attendance</span>
                <span class="d-inline d-sm-none">Attendance</span>
                <span class="badge nt-badge-sage ms-1 font-monospace" id="iotTabShiftBadge"><?= (int)$shift['in_count'] ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content admin-anim-6">
        <!-- =================================================================
             TAB 1: GARDEN CLIMATE & CHARTS
             ================================================================= -->
        <div class="tab-pane fade show active" id="pane-iot-climate" role="tabpanel">
            <!-- Range Toolbar + Greenhouse Comfort Banner -->
            <div class="card card-garden mb-3">
                <div class="card-body p-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="badge nt-badge-<?= sanitize((string)$latest['comfort']['tone']) ?> rounded-pill px-3 py-2" id="iotComfortBadge">
                            <i class="bi <?= sanitize((string)$latest['comfort']['icon']) ?> me-1"></i>
                            <span id="iotComfortTitle"><?= sanitize((string)$latest['comfort']['label']) ?></span>
                        </span>
                        <span class="small text-nt-muted" id="iotComfortAdvice"><?= sanitize((string)$latest['comfort']['advice']) ?></span>
                    </div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Telemetry time range" id="iotRangeSelector">
                            <button type="button" class="btn btn-outline-garden-dark" data-range="1h">1H</button>
                            <button type="button" class="btn btn-garden active" data-range="24h">24H</button>
                            <button type="button" class="btn btn-outline-garden-dark" data-range="7d">7D</button>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-garden-dark" id="btnRefreshIotNow" title="Refresh now">
                            <i class="bi bi-arrow-clockwise"></i>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Side-by-Side Temperature & Humidity Charts -->
            <div class="row g-3 mb-3">
                <div class="col-12 col-lg-6">
                    <div class="card card-garden h-100">
                        <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center gap-2">
                            <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                                <i class="bi bi-thermometer-half me-2 text-nt-wood"></i>Temperature Trend (&deg;C)
                            </h5>
                            <span class="badge nt-badge-gold rounded-pill font-monospace" id="iotTempAvgBadge">Avg --</span>
                        </div>
                        <div class="card-body p-3 p-md-4">
                            <div style="height: 270px; position: relative;">
                                <canvas id="iotTempChart"></canvas>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-lg-6">
                    <div class="card card-garden h-100">
                        <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center gap-2">
                            <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                                <i class="bi bi-droplet-half me-2 text-nt-primary"></i>Humidity Trend (% RH)
                            </h5>
                            <span class="badge nt-badge-sage rounded-pill font-monospace" id="iotHumAvgBadge">Avg --</span>
                        </div>
                        <div class="card-body p-3 p-md-4">
                            <div style="height: 270px; position: relative;">
                                <canvas id="iotHumChart"></canvas>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Empty Telemetry Setup Tip (shown only when 0 readings exist in window) -->
            <div class="card card-garden" id="iotNoDataTip" style="display: none;">
                <div class="card-body p-4 text-center">
                    <div class="pos-empty-icon mb-2"><i class="bi bi-broadcast-pin"></i></div>
                    <h5 class="font-heading fw-bold text-nt-dark mb-1">Waiting for ESP32 Telemetry</h5>
                    <p class="text-nt-muted small mx-auto mb-0" style="max-width: 520px;">
                        No DHT22 readings recorded in this time window yet. Power on your ESP32 unit configured with your Wi-Fi and <code class="text-nt-primary">X-IOT-KEY</code> to stream live temperature &amp; humidity graphs here automatically.
                    </p>
                </div>
            </div>
        </div>

        <!-- =================================================================
             TAB 2: RFID STAFF ATTENDANCE
             ================================================================= -->
        <div class="tab-pane fade" id="pane-iot-attendance" role="tabpanel">
            <!-- Live On-Duty Roster + Unknown Card Onboarding -->
            <div class="row g-3 mb-3">
                <div class="col-12 col-lg-7">
                    <div class="card card-garden h-100">
                        <div class="card-header py-3 px-3 d-flex justify-content-between align-items-center">
                            <span class="small fw-bold text-nt-dark">
                                <i class="bi bi-people-fill me-1 text-nt-primary"></i>Currently On Shift (Today)
                            </span>
                            <span class="badge nt-badge-success rounded-pill font-monospace" id="iotOnDutyPill">
                                <?= (int)$shift['in_count'] ?> on duty
                            </span>
                        </div>
                        <div class="card-body p-3" id="iotOnDutyContainer">
                            <div class="text-nt-muted small">Loading live roster...</div>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-lg-5">
                    <div class="card card-garden h-100">
                        <div class="card-header py-3 px-3 d-flex justify-content-between align-items-center">
                            <span class="small fw-bold text-nt-dark">
                                <i class="bi bi-credit-card-2-front me-1 text-nt-gold"></i>Unassigned RFID Cards
                            </span>
                            <span class="badge nt-badge-neutral rounded-pill font-monospace" id="iotUnknownCountBadge">0</span>
                        </div>
                        <div class="card-body p-3" id="iotUnknownCardsContainer">
                            <div class="text-nt-muted small">Tap any unregistered card on the ESP32 to assign it to a staff account in 1 click.</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Attendance Filter Bar -->
            <div class="card card-garden mb-3">
                <div class="card-body p-3">
                    <div class="row g-2 align-items-center">
                        <div class="col-12 col-md-5">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" id="iotAttSearch" class="form-control" placeholder="Search staff name, username, or RFID UID...">
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <input type="date" id="iotAttDate" class="form-control form-control-sm" value="">
                        </div>
                        <div class="col-6 col-md-2">
                            <select id="iotAttActionFilter" class="form-select form-select-sm">
                                <option value="">All Actions</option>
                                <option value="TIME_IN">Time In</option>
                                <option value="TIME_OUT">Time Out</option>
                                <option value="UNKNOWN">Unknown Card</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-2">
                            <button type="button" id="iotAttResetBtn" class="btn btn-outline-garden-dark btn-sm w-100">
                                <i class="bi bi-arrow-counterclockwise me-1"></i>Reset
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Attendance Logs Table -->
            <div class="card card-garden mobile-card-wrapper">
                <div class="card-header py-3 px-3 d-flex justify-content-between align-items-center">
                    <span class="small fw-bold text-nt-dark">
                        <i class="bi bi-clock-history me-1 text-nt-primary"></i>RFID Attendance History
                    </span>
                    <span class="badge nt-badge-sage rounded-pill font-monospace" id="iotAttVisibleCounter">0 logs</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover align-middle mb-0" id="attendanceLogsTable">
                            <thead>
                                <tr>
                                    <th class="ps-3">Timestamp</th>
                                    <th>Staff Member</th>
                                    <th>RFID Card UID</th>
                                    <th>Action</th>
                                    <th class="pe-3 text-end">Device</th>
                                </tr>
                            </thead>
                            <tbody id="iotAttendanceTableBody">
                                <tr>
                                    <td colspan="5" class="text-center py-5 text-nt-muted">Loading attendance records...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
ob_start();
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
    window.IOT_ADMIN_CONFIG = {
        endpoint: <?= json_encode($basePath . '/api/iot_admin_data.php') ?>,
        manageStaffUrl: <?= json_encode($basePath . '/admin/manage_staff.php') ?>
    };
</script>
<?php
$iotJsFile = __DIR__ . '/../assets/js/iot_monitor.js';
$iotJsVer = file_exists($iotJsFile) ? (string)filemtime($iotJsFile) : (string)time();
?>
<script src="<?= sanitize($basePath) ?>/assets/js/iot_monitor.js?v=<?= $iotJsVer ?>"></script>
<?php
$extraScripts = ob_get_clean();
require_once __DIR__ . '/../includes/footer.php';
?>
