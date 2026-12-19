<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/inventory.php';
require_once __DIR__ . '/../config/backup.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();
$basePath = getBasePath();
ensureEnhancedSchema($db);
getBackupStorageDir(); // Ensure protected backups/ dir + .htaccess exist

$successMsg = '';
$errorMsg = '';
$adminId = (int)($_SESSION['user_id'] ?? 0);
$adminUsername = (string)($_SESSION['username'] ?? 'admin');

// Helper: verify currently signed-in admin's password before destructive restore
$verifyCurrentAdminPassword = static function (PDO $pdo, int $userId, string $password): bool {
    if ($password === '') {
        return false;
    }
    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? AND role = 'admin' AND is_active = 1 LIMIT 1");
    $stmt->execute([$userId]);
    $hash = $stmt->fetchColumn();
    return is_string($hash) && password_verify($password, $hash);
};

// ============================================================================
// GET HANDLER: DOWNLOAD SAVED SERVER SNAPSHOT
// ============================================================================
if (isset($_GET['download']) && trim((string)$_GET['download']) !== '') {
    checkRateLimit('admin_backup_download', 20, 60);
    $reqFile = trim((string)$_GET['download']);
    $safePath = resolveSafeBackupPath($reqFile);
    if ($safePath === null) {
        $errorMsg = "Requested backup snapshot was not found.";
    } else {
        logAuditEvent(
            'BACKUP',
            'BACKUP_DOWNLOAD',
            sprintf("Administrator @%s downloaded server snapshot '%s'.", $adminUsername, basename($safePath)),
            'INFO',
            basename($safePath)
        );
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($safePath) . '"');
        header('Content-Length: ' . filesize($safePath));
        readfile($safePath);
        exit;
    }
}

// ============================================================================
// POST HANDLERS (Create Snapshot, Direct Download, Restore Snapshot, Upload Restore, Delete)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !validateCsrfToken((string)$_POST['csrf_token'])) {
        $errorMsg = "Invalid CSRF token. Please refresh the page and try again.";
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        $limiter = RateLimiter::getInstance();

        try {
            if ($action === 'create_snapshot') {
                checkRateLimit('admin_backup_create', 15, 60);
                $selectedTables = isset($_POST['tables']) && is_array($_POST['tables']) ? array_map('strval', $_POST['tables']) : null;
                $snap = saveServerBackupSnapshot($db, 'manual', $selectedTables);

                logAuditEvent(
                    'BACKUP',
                    'BACKUP_SNAPSHOT_CREATE',
                    sprintf("Administrator @%s created server backup '%s' (%d tables, %d rows).", $adminUsername, $snap['filename'], $snap['table_count'], $snap['row_count']),
                    'SUCCESS',
                    $snap['filename'],
                    $snap
                );
                $successMsg = sprintf("Saved backup snapshot '%s' (%d tables, %d rows).", $snap['filename'], $snap['table_count'], $snap['row_count']);
            } elseif ($action === 'download_live_sql') {
                checkRateLimit('admin_backup_download', 20, 60);
                $selectedTables = isset($_POST['tables']) && is_array($_POST['tables']) ? array_map('strval', $_POST['tables']) : null;
                $dump = generateSqlBackup($db, $selectedTables);
                $fname = 'natures_touch_backup_' . date('Ymd_His') . '.sql';

                logAuditEvent(
                    'BACKUP',
                    'BACKUP_DIRECT_DOWNLOAD',
                    sprintf("Administrator @%s generated and downloaded live SQL backup '%s' (%d tables, %d rows).", $adminUsername, $fname, $dump['table_count'], $dump['row_count']),
                    'INFO',
                    $fname
                );

                header('Content-Type: application/sql; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $fname . '"');
                header('Content-Length: ' . strlen($dump['sql']));
                echo $dump['sql'];
                exit;
            } elseif ($action === 'restore_snapshot') {
                if ($limiter->isRateLimited('backup_restore_auth_fail', 5, 900)) {
                    throw new RuntimeException("Too many failed password verification attempts. Restore is locked for 15 minutes.");
                }
                $filename = trim((string)($_POST['filename'] ?? ''));
                $adminPassword = (string)($_POST['admin_password'] ?? '');
                $preserveIot = !isset($_POST['preserve_iot']) || $_POST['preserve_iot'] === '1';

                if (!$verifyCurrentAdminPassword($db, $adminId, $adminPassword)) {
                    $limiter->hit('backup_restore_auth_fail', 5, 900);
                    logAuditEvent('SECURITY', 'BACKUP_RESTORE_AUTH_FAILED', sprintf("Failed admin password check during snapshot restore by @%s.", $adminUsername), 'DANGER', $filename);
                    throw new RuntimeException("Administrator password verification failed. Restore aborted.");
                }
                $limiter->reset('backup_restore_auth_fail');

                $safePath = resolveSafeBackupPath($filename);
                if ($safePath === null) {
                    throw new RuntimeException("Selected snapshot file does not exist.");
                }

                $sql = file_get_contents($safePath);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException("Snapshot file is empty or unreadable.");
                }

                $result = restoreSqlBackup($db, $sql, $preserveIot);
                ensureEnhancedSchema($db);

                logAuditEvent(
                    'BACKUP',
                    'BACKUP_RESTORE_SNAPSHOT',
                    sprintf("Administrator @%s restored database from snapshot '%s' (%d statements; %d IoT statements skipped). Safety snapshot: %s.", $adminUsername, basename($safePath), $result['executed'], $result['skipped_iot'], $result['safety_snapshot']),
                    'WARNING',
                    basename($safePath),
                    $result
                );
                $successMsg = sprintf(
                    "Database restored from '%s' (%d statements executed%s). Safety backup saved as '%s'.",
                    basename($safePath),
                    $result['executed'],
                    $preserveIot ? '; live IoT tables preserved' : '',
                    $result['safety_snapshot']
                );
            } elseif ($action === 'restore_upload') {
                if ($limiter->isRateLimited('backup_restore_auth_fail', 5, 900)) {
                    throw new RuntimeException("Too many failed password verification attempts. Restore is locked for 15 minutes.");
                }
                $adminPassword = (string)($_POST['admin_password'] ?? '');
                $preserveIot = !isset($_POST['preserve_iot']) || $_POST['preserve_iot'] === '1';

                if (!$verifyCurrentAdminPassword($db, $adminId, $adminPassword)) {
                    $limiter->hit('backup_restore_auth_fail', 5, 900);
                    logAuditEvent('SECURITY', 'BACKUP_RESTORE_AUTH_FAILED', sprintf("Failed admin password check during uploaded SQL restore by @%s.", $adminUsername), 'DANGER', 'upload');
                    throw new RuntimeException("Administrator password verification failed. Restore aborted.");
                }
                $limiter->reset('backup_restore_auth_fail');

                if (!isset($_FILES['sql_file']) || $_FILES['sql_file']['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$_FILES['sql_file']['tmp_name'])) {
                    throw new RuntimeException("Please select a valid .sql backup file to upload.");
                }
                $origName = (string)($_FILES['sql_file']['name'] ?? '');
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                if ($ext !== 'sql') {
                    throw new RuntimeException("Only .sql backup files are supported.");
                }
                $size = (int)($_FILES['sql_file']['size'] ?? 0);
                if ($size <= 0 || $size > 25 * 1024 * 1024) {
                    throw new RuntimeException("Backup file must be between 1 byte and 25 MB.");
                }

                $sql = file_get_contents((string)$_FILES['sql_file']['tmp_name']);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException("Uploaded SQL file is empty.");
                }

                $result = restoreSqlBackup($db, $sql, $preserveIot);
                ensureEnhancedSchema($db);

                logAuditEvent(
                    'BACKUP',
                    'BACKUP_RESTORE_UPLOAD',
                    sprintf("Administrator @%s restored database from uploaded file '%s' (%d statements; %d IoT statements skipped). Safety snapshot: %s.", $adminUsername, basename($origName), $result['executed'], $result['skipped_iot'], $result['safety_snapshot']),
                    'WARNING',
                    basename($origName),
                    $result
                );
                $successMsg = sprintf(
                    "Database restored from uploaded file '%s' (%d statements%s). Safety backup saved as '%s'.",
                    basename($origName),
                    $result['executed'],
                    $preserveIot ? '; live IoT tables preserved' : '',
                    $result['safety_snapshot']
                );
            } elseif ($action === 'delete_snapshot') {
                $filename = trim((string)($_POST['filename'] ?? ''));
                $safePath = resolveSafeBackupPath($filename);
                if ($safePath === null) {
                    throw new RuntimeException("Backup file not found.");
                }
                if (!@unlink($safePath)) {
                    throw new RuntimeException("Unable to delete snapshot file.");
                }
                logAuditEvent(
                    'BACKUP',
                    'BACKUP_SNAPSHOT_DELETE',
                    sprintf("Administrator @%s deleted server backup snapshot '%s'.", $adminUsername, basename($safePath)),
                    'WARNING',
                    basename($safePath)
                );
                $successMsg = "Deleted backup snapshot '" . basename($safePath) . "'.";
            } elseif ($action === 'save_auto_backup') {
                $enabled = isset($_POST['auto_enabled']) && $_POST['auto_enabled'] === '1';
                $frequency = trim((string)($_POST['auto_frequency'] ?? 'daily'));
                $retention = (int)($_POST['auto_retention'] ?? 7);
                $includeIot = isset($_POST['auto_include_iot']) && $_POST['auto_include_iot'] === '1';

                $savedCfg = saveAutoBackupConfig([
                    'enabled'         => $enabled,
                    'frequency'       => $frequency,
                    'retention_count' => $retention,
                    'include_iot'     => $includeIot,
                ]);
                logAuditEvent(
                    'BACKUP',
                    'AUTO_BACKUP_CONFIG_UPDATE',
                    sprintf(
                        "Administrator @%s %s automated backups (%s, retain last %d, IoT: %s).",
                        $adminUsername,
                        $savedCfg['enabled'] ? 'enabled' : 'paused',
                        NT_AUTO_BACKUP_FREQUENCIES[$savedCfg['frequency']]['label'] ?? $savedCfg['frequency'],
                        $savedCfg['retention_count'],
                        $savedCfg['include_iot'] ? 'included' : 'excluded'
                    ),
                    'INFO',
                    'auto_backup_config.json',
                    $savedCfg
                );
                $successMsg = $savedCfg['enabled']
                    ? sprintf("Automated backups enabled (%s, keeping last %d snapshots).", NT_AUTO_BACKUP_FREQUENCIES[$savedCfg['frequency']]['label'], $savedCfg['retention_count'])
                    : "Automated backups paused.";
            } elseif ($action === 'run_auto_backup_now') {
                checkRateLimit('admin_backup_create', 15, 60);
                $res = runAutomatedBackup($db, true, 'manual_test');
                if ($res['ran'] && !empty($res['snapshot'])) {
                    $snap = $res['snapshot'];
                    $prunedCnt = count($res['pruned']);
                    $successMsg = sprintf(
                        "Automated backup '%s' saved (%d tables, %d rows%s).",
                        $snap['filename'],
                        $snap['table_count'],
                        $snap['row_count'],
                        $prunedCnt > 0 ? "; pruned {$prunedCnt} older auto snapshot(s)" : ''
                    );
                } else {
                    $errorMsg = "Automated backup could not run right now (" . ($res['reason'] ?? 'busy') . ").";
                }
            }
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
        }
    }
}

$health = getDatabaseHealthStats($db);
$snapshots = listServerBackups();
$latestSnapLabel = !empty($snapshots) ? $snapshots[0]['date_label'] : 'No snapshots yet';
$autoCfg = getAutoBackupConfig();
$autoFreqMeta = NT_AUTO_BACKUP_FREQUENCIES[$autoCfg['frequency']] ?? NT_AUTO_BACKUP_FREQUENCIES['daily'];
$autoNextDueTs = getAutoBackupNextDueTimestamp($autoCfg);
$autoNextDueLabel = !$autoCfg['enabled']
    ? 'Paused'
    : ($autoNextDueTs <= time() ? 'Due now (runs automatically)' : date('M j, Y h:i A', $autoNextDueTs));
$cliScriptAbs = realpath(__DIR__ . '/../cli/auto_backup.php') ?: (__DIR__ . '/../cli/auto_backup.php');
$cpanelCronCmd = $autoFreqMeta['cron'] . ' /usr/local/bin/php ' . (str_contains($cliScriptAbs, ':') ? '/home/natusilr/public_html/cli/auto_backup.php' : $cliScriptAbs);
$csrfField = csrfInputField();

$pageTitle = "Backup & Recovery - Nature's Touch";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Header Banner -->
    <div class="admin-page-header admin-anim-1 d-flex flex-column flex-xl-row justify-content-between align-items-xl-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                <h2 class="mb-0">Backup &amp; Recovery Center</h2>
                <span class="badge nt-badge-success rounded-pill px-2 py-1" style="font-size: 0.72rem;">
                    <i class="bi bi-shield-lock-fill me-1"></i>Protected Storage
                </span>
            </div>
            <p class="text-nt-muted small mb-0">Create, download, and restore complete SQL backups right inside the admin suite &mdash; no phpMyAdmin required.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <form method="POST" action="" class="d-inline">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="create_snapshot">
                <button type="submit" class="btn btn-garden btn-sm text-nowrap">
                    <i class="bi bi-cloud-arrow-up me-1"></i> Save Server Snapshot
                </button>
            </form>
            <form method="POST" action="" class="d-inline">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="download_live_sql">
                <button type="submit" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                    <i class="bi bi-download me-1 text-nt-primary"></i> Download Full SQL
                </button>
            </form>
        </div>
    </div>

    <!-- 4 Health KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3 admin-anim-1">
            <div class="kpi-card-interactive sales">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Database</div>
                        <div class="fw-bold text-nt-dark font-monospace text-truncate kpi-db-name" style="font-size: 0.92rem;" title="<?= sanitize($health['database']) ?>"><?= sanitize($health['database']) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-database-check"></i></div>
                </div>
                <div class="kpi-view-badge"><span>InnoDB &bull; utf8mb4</span><i class="bi bi-check-circle"></i></div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-2">
            <div class="kpi-card-interactive items">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Tables</div>
                        <div class="kpi-metric-value font-monospace tabular-nums"><?= $health['table_count'] ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-table"></i></div>
                </div>
                <div class="kpi-view-badge"><span>All core &amp; IoT tables</span><i class="bi bi-layers"></i></div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-3">
            <div class="kpi-card-interactive revenue">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Total Records</div>
                        <div class="kpi-metric-value font-monospace tabular-nums"><?= number_format($health['total_rows']) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-hdd-stack"></i></div>
                </div>
                <div class="kpi-view-badge"><span><?= number_format($health['total_kb'], 1) ?> KB (<?= number_format($health['total_mb'], 2) ?> MB)</span><i class="bi bi-bar-chart"></i></div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-4">
            <div class="kpi-card-interactive orders">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Snapshots</div>
                        <div class="kpi-metric-value font-monospace tabular-nums"><?= count($snapshots) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-archive"></i></div>
                </div>
                <div class="kpi-view-badge"><span class="text-truncate"><?= sanitize($latestSnapLabel) ?></span><i class="bi bi-clock"></i></div>
            </div>
        </div>
    </div>

    <!-- Automated Backup Schedule & Retention Center -->
    <div class="card card-garden mb-4 admin-anim-2">
        <div class="card-header py-3 px-4 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                    <i class="bi bi-clock-history me-2 text-nt-primary"></i>Automated Scheduled Backups
                </h5>
                <?php if ($autoCfg['enabled']): ?>
                    <span class="badge nt-badge-success rounded-pill"><i class="bi bi-check-circle-fill me-1"></i>Active &bull; <?= sanitize($autoFreqMeta['label']) ?></span>
                <?php else: ?>
                    <span class="badge bg-secondary-subtle text-secondary rounded-pill"><i class="bi bi-pause-circle me-1"></i>Paused</span>
                <?php endif; ?>
            </div>
            <form method="POST" action="" class="d-inline">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="run_auto_backup_now">
                <button type="submit" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                    <i class="bi bi-play-circle me-1 text-nt-primary"></i> Run Auto-Backup Now
                </button>
            </form>
        </div>
        <div class="card-body p-4">
            <div class="row g-4 align-items-start">
                <div class="col-12 col-lg-7">
                    <form method="POST" action="" id="autoBackupScheduleForm">
                        <?= $csrfField ?>
                        <input type="hidden" name="action" value="save_auto_backup">
                        <div class="row g-3 mb-3">
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input type="hidden" name="auto_enabled" value="0">
                                    <input class="form-check-input" type="checkbox" role="switch" id="autoEnabledSwitch" name="auto_enabled" value="1" <?= $autoCfg['enabled'] ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-semibold text-nt-dark small" for="autoEnabledSwitch">
                                        Enable Automated Database Backups (with automatic retention pruning)
                                    </label>
                                </div>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label for="autoFrequencySelect" class="form-label small fw-semibold">Backup Frequency</label>
                                <select class="form-select form-select-sm" id="autoFrequencySelect" name="auto_frequency">
                                    <?php foreach (NT_AUTO_BACKUP_FREQUENCIES as $fKey => $fInfo): ?>
                                        <option value="<?= sanitize($fKey) ?>" <?= $autoCfg['frequency'] === $fKey ? 'selected' : '' ?>><?= sanitize($fInfo['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label for="autoRetentionSelect" class="form-label small fw-semibold">Retention Policy</label>
                                <select class="form-select form-select-sm" id="autoRetentionSelect" name="auto_retention">
                                    <?php foreach ([3, 5, 7, 14, 30] as $rOpt): ?>
                                        <option value="<?= $rOpt ?>" <?= (int)$autoCfg['retention_count'] === $rOpt ? 'selected' : '' ?>>Keep last <?= $rOpt ?> automatic snapshots</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input type="hidden" name="auto_include_iot" value="0">
                                    <input class="form-check-input" type="checkbox" role="switch" id="autoIncludeIotSwitch" name="auto_include_iot" value="1" <?= $autoCfg['include_iot'] ? 'checked' : '' ?>>
                                    <label class="form-check-label small text-nt-muted" for="autoIncludeIotSwitch">
                                        Include live IoT telemetry &amp; RFID attendance tables in automated snapshots (recommended)
                                    </label>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <button type="submit" class="btn btn-garden btn-sm">
                                <i class="bi bi-save me-1"></i> Save Schedule
                            </button>
                            <span class="small text-nt-muted">Manual &amp; pre-restore safety backups are never pruned automatically.</span>
                        </div>
                    </form>
                </div>

                <div class="col-12 col-lg-5">
                    <div class="p-3 rounded-3 border bg-warm-surface">
                        <div class="small fw-bold text-nt-dark mb-2"><i class="bi bi-activity me-1 text-nt-primary"></i>Scheduler Health</div>
                        <div class="d-flex justify-content-between small py-1 border-bottom">
                            <span class="text-nt-muted">Last Auto Run</span>
                            <span class="font-monospace fw-semibold text-nt-dark"><?= $autoCfg['last_run_at'] ? sanitize(date('M j, Y h:i A', (int)$autoCfg['last_run_ts'])) : 'Never yet' ?></span>
                        </div>
                        <div class="d-flex justify-content-between small py-1 border-bottom">
                            <span class="text-nt-muted">Next Scheduled</span>
                            <span class="font-monospace fw-semibold text-nt-primary"><?= sanitize($autoNextDueLabel) ?></span>
                        </div>
                        <div class="d-flex justify-content-between small py-1 border-bottom">
                            <span class="text-nt-muted">Completed Auto Runs</span>
                            <span class="font-monospace fw-semibold"><?= number_format((int)$autoCfg['total_auto_runs']) ?><?= $autoCfg['last_trigger'] ? ' (' . sanitize((string)$autoCfg['last_trigger']) . ')' : '' ?></span>
                        </div>
                        <?php if (!empty($autoCfg['last_filename'])): ?>
                        <div class="d-flex justify-content-between small py-1 border-bottom gap-2">
                            <span class="text-nt-muted flex-shrink-0">Latest Auto File</span>
                            <span class="font-monospace text-truncate text-nt-dark" title="<?= sanitize((string)$autoCfg['last_filename']) ?>"><?= sanitize((string)$autoCfg['last_filename']) ?></span>
                        </div>
                        <?php endif; ?>
                        <div class="mt-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="small fw-semibold text-nt-dark"><i class="bi bi-terminal me-1 text-nt-wood"></i>cPanel Cron Job Command</span>
                                <button type="button" class="btn btn-xs btn-outline-garden-dark" onclick="copyCronCmd()">
                                    <i class="bi bi-clipboard me-1"></i>Copy
                                </button>
                            </div>
                            <div class="nt-cron-code" id="cpanelCronCmdBox"><?= sanitize($cpanelCronCmd) ?></div>
                            <div class="form-text small mb-0">Works automatically in-app during staff activity AND via Namecheap cPanel Cron Jobs for 24/7 unattended backups.</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Action Row: Custom Export + Upload & Restore -->
    <div class="row g-3 mb-4">
        <!-- Left: Selective / Full Backup Builder -->
        <div class="col-12 col-lg-6">
            <div class="card card-garden h-100">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-database-down me-2 text-nt-primary"></i>Create Custom / Full Backup
                    </h5>
                    <div class="d-flex gap-1">
                        <button type="button" class="btn btn-xs btn-outline-garden-dark" onclick="toggleAllBackupTables(true)">All</button>
                        <button type="button" class="btn btn-xs btn-outline-secondary" onclick="toggleAllBackupTables(false)">None</button>
                    </div>
                </div>
                <form method="POST" action="" id="customBackupForm">
                    <?= $csrfField ?>
                    <input type="hidden" name="action" id="customBackupAction" value="create_snapshot">
                    <div class="card-body p-4">
                        <p class="small text-nt-muted mb-3">Choose tables to include in your backup (all tables selected by default). Server snapshots are stored inside a web-blocked <code>backups/</code> vault.</p>
                        <div class="row g-2 mb-3" style="max-height: 240px; overflow-y: auto;">
                            <?php foreach ($health['tables'] as $tbl): ?>
                            <div class="col-12 col-xxl-6">
                                <label class="d-flex align-items-center justify-content-between p-2 rounded-3 border bg-warm-surface small" style="cursor: pointer;">
                                    <span class="d-flex align-items-center gap-2 min-w-0">
                                        <input type="checkbox" class="form-check-input m-0 flex-shrink-0 backup-table-cb" name="tables[]" value="<?= sanitize($tbl['name']) ?>" checked>
                                        <span class="font-monospace fw-semibold text-nt-dark" style="font-size: 0.78rem; word-break: break-all;"><?= sanitize($tbl['name']) ?></span>
                                    </span>
                                    <span class="badge nt-badge-sage rounded-pill font-monospace ms-2 flex-shrink-0"><?= number_format((int)$tbl['exact_rows']) ?></span>
                                </label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-garden btn-sm" onclick="document.getElementById('customBackupAction').value='create_snapshot';">
                                <i class="bi bi-cloud-check me-1"></i> Save Snapshot to Server
                            </button>
                            <button type="submit" class="btn btn-outline-garden-dark btn-sm" onclick="document.getElementById('customBackupAction').value='download_live_sql';">
                                <i class="bi bi-file-earmark-arrow-down me-1"></i> Download .SQL File
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Right: Upload & Restore SQL Backup -->
        <div class="col-12 col-lg-6">
            <div class="card card-garden h-100">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-arrow-counterclockwise me-2 text-nt-wood"></i>Restore from Uploaded .SQL File
                    </h5>
                    <span class="badge nt-badge-gold rounded-pill">Auto Safety Backup</span>
                </div>
                <form method="POST" action="" enctype="multipart/form-data" id="uploadRestoreForm">
                    <?= $csrfField ?>
                    <input type="hidden" name="action" value="restore_upload">
                    <div class="card-body p-4">
                        <div class="alert alert-warning py-2 px-3 small mb-3">
                            <i class="bi bi-shield-check me-1"></i><strong>Fail-Safe Guarantee:</strong> Before applying any restore, the system automatically saves a <code>pre_restore</code> safety snapshot on the server so you can always roll back.
                        </div>
                        <div class="mb-3">
                            <label for="restoreSqlFile" class="form-label small fw-semibold">Select Backup File (.sql, max 25 MB) *</label>
                            <input type="file" class="form-control form-control-sm" id="restoreSqlFile" name="sql_file" accept=".sql" required>
                        </div>
                        <div class="mb-3">
                            <label for="uploadAdminPass" class="form-label small fw-semibold">Confirm Administrator Password *</label>
                            <input type="password" class="form-control form-control-sm" id="uploadAdminPass" name="admin_password" placeholder="Enter your current admin password" required autocomplete="current-password">
                        </div>
                        <div class="form-check form-switch mb-2">
                            <input type="hidden" name="preserve_iot" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" id="uploadPreserveIot" name="preserve_iot" value="1" checked>
                            <label class="form-check-label small fw-semibold text-nt-primary" for="uploadPreserveIot">
                                <i class="bi bi-cpu me-1"></i>Preserve Live IoT Data (keep ESP32 climate &amp; RFID attendance tables untouched)
                            </label>
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="confirmUploadOverwrite" required>
                            <label class="form-check-label small text-nt-muted" for="confirmUploadOverwrite">
                                I understand this will overwrite selected tables with the uploaded backup.
                            </label>
                        </div>
                        <button type="submit" class="btn btn-danger btn-sm">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Verify &amp; Restore Database
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Saved Server Snapshots Vault -->
    <div class="card card-garden mb-4">
        <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center">
            <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                <i class="bi bi-safe2 me-2 text-nt-primary"></i>Server Backup Snapshots Vault
            </h5>
            <span class="small text-nt-muted font-monospace"><?= count($snapshots) ?> file<?= count($snapshots) === 1 ? '' : 's' ?></span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-garden table-hover align-middle mb-0" id="backupSnapshotsTable">
                    <thead>
                        <tr>
                            <th class="ps-4">Snapshot Filename</th>
                            <th>Type</th>
                            <th>Size</th>
                            <th>Created (PST)</th>
                            <th class="pe-4 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($snapshots)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-5 text-nt-muted">
                                    <i class="bi bi-archive fs-3 d-block mb-2 text-nt-secondary"></i>
                                    No server snapshots saved yet. Click <strong>Save Server Snapshot</strong> above to create your first recovery point.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($snapshots as $snap):
                                $tBadge = $snap['type'] === 'Pre-Restore Safety'
                                    ? 'nt-badge-gold'
                                    : ($snap['type'] === 'Automatic' ? 'nt-badge-success' : 'nt-badge-sage');
                            ?>
                            <tr class="snap-row">
                                <td class="snap-td-name ps-4 fw-semibold font-monospace text-nt-dark">
                                    <i class="bi bi-filetype-sql text-nt-primary me-1"></i><?= sanitize($snap['filename']) ?>
                                </td>
                                <td class="snap-td-type"><span class="badge rounded-pill <?= $tBadge ?>"><?= sanitize($snap['type']) ?></span></td>
                                <td class="snap-td-size font-monospace small text-nt-muted"><?= sanitize($snap['size_label']) ?></td>
                                <td class="snap-td-date font-monospace small text-nt-muted"><?= sanitize($snap['date_label']) ?></td>
                                <td class="snap-td-actions pe-4 text-end text-nowrap">
                                    <a href="?download=<?= urlencode($snap['filename']) ?>" class="btn btn-xs btn-outline-garden-dark me-1" title="Download SQL">
                                        <i class="bi bi-download me-1"></i>Download
                                    </a>
                                    <button type="button" class="btn btn-xs btn-garden me-1"
                                            onclick="openRestoreSnapshotModal(<?= htmlspecialchars(json_encode($snap['filename']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($snap['date_label']), ENT_QUOTES, 'UTF-8') ?>)">
                                        <i class="bi bi-arrow-counterclockwise me-1"></i>Restore
                                    </button>
                                    <button type="button" class="btn btn-xs btn-outline-danger"
                                            onclick="deleteSnapshot(<?= htmlspecialchars(json_encode($snap['filename']), ENT_QUOTES, 'UTF-8') ?>)" title="Delete Snapshot">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Live Table Inspector -->
    <div class="card card-garden">
        <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center">
            <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                <i class="bi bi-table me-2 text-nt-primary"></i>Live Database Tables Overview
            </h5>
            <span class="badge nt-badge-sage rounded-pill font-monospace"><?= $health['table_count'] ?> tables &bull; <?= number_format($health['total_rows']) ?> rows</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-garden table-sm align-middle mb-0" id="liveDbTablesTable">
                    <thead>
                        <tr>
                            <th class="ps-4">Table Name</th>
                            <th>Engine</th>
                            <th class="text-end">Exact Rows</th>
                            <th class="pe-4 text-end">Storage Size</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($health['tables'] as $tbl): ?>
                        <tr class="dbtbl-row">
                            <td class="dbtbl-td-name ps-4 font-monospace fw-semibold text-nt-dark"><?= sanitize($tbl['name']) ?></td>
                            <td class="dbtbl-td-engine small text-nt-muted"><?= sanitize((string)($tbl['engine'] ?? 'InnoDB')) ?></td>
                            <td class="dbtbl-td-rows text-end font-monospace tabular-nums fw-semibold"><?= number_format((int)$tbl['exact_rows']) ?> rows</td>
                            <td class="dbtbl-td-size pe-4 text-end font-monospace tabular-nums text-nt-muted small"><?= number_format((float)$tbl['size_kb'], 1) ?> KB</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: RESTORE SERVER SNAPSHOT -->
<div class="modal fade" id="restoreSnapshotModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background: var(--nt-danger); color: #fff;">
                <h6 class="modal-title fw-bold"><i class="bi bi-arrow-counterclockwise me-2"></i>Confirm Snapshot Restore</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="restore_snapshot">
                <input type="hidden" name="filename" id="restoreSnapFilename">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="alert alert-warning py-2 px-3 small mb-3">
                        Restoring <strong id="restoreSnapNameText" class="font-monospace"></strong> (<span id="restoreSnapDateText"></span>).<br>
                        A <strong>pre-restore safety snapshot</strong> will be automatically saved first.
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input type="hidden" name="preserve_iot" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="snapPreserveIot" name="preserve_iot" value="1" checked>
                        <label class="form-check-label small fw-semibold text-nt-primary" for="snapPreserveIot">
                            <i class="bi bi-cpu me-1"></i>Preserve Live IoT Data (skip climate &amp; RFID tables)
                        </label>
                    </div>
                    <div class="mb-3">
                        <label for="restoreSnapAdminPass" class="form-label small fw-semibold">Confirm Administrator Password *</label>
                        <input type="password" class="form-control form-control-sm" id="restoreSnapAdminPass" name="admin_password" placeholder="Enter your admin password" required autocomplete="current-password">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-check-lg me-1"></i>Restore Now</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Hidden Delete Snapshot Form -->
<form id="deleteSnapshotForm" method="POST" action="" style="display: none;">
    <?= $csrfField ?>
    <input type="hidden" name="action" value="delete_snapshot">
    <input type="hidden" name="filename" id="deleteSnapFilename">
</form>

<script>
    <?php if ($successMsg): ?>
    document.addEventListener('DOMContentLoaded', () => {
        Swal.fire({ icon: 'success', title: 'Success', text: <?= safeJsonForHtml($successMsg) ?>, timer: 3200, showConfirmButton: true, confirmButtonColor: '#1B4332' });
    });
    <?php endif; ?>
    <?php if ($errorMsg): ?>
    document.addEventListener('DOMContentLoaded', () => {
        Swal.fire({ icon: 'error', title: 'Backup / Restore Error', text: <?= safeJsonForHtml($errorMsg) ?> });
    });
    <?php endif; ?>

    function toggleAllBackupTables(checked) {
        document.querySelectorAll('.backup-table-cb').forEach(cb => { cb.checked = checked; });
    }

    function copyCronCmd() {
        const el = document.getElementById('cpanelCronCmdBox');
        if (!el) return;
        const txt = el.textContent.trim();
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(txt).then(() => {
                Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Cron command copied!', showConfirmButton: false, timer: 1800 });
            });
        }
    }

    function openRestoreSnapshotModal(filename, dateLabel) {
        document.getElementById('restoreSnapFilename').value = filename;
        document.getElementById('restoreSnapNameText').textContent = filename;
        document.getElementById('restoreSnapDateText').textContent = dateLabel;
        document.getElementById('restoreSnapAdminPass').value = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('restoreSnapshotModal')).show();
    }

    function deleteSnapshot(filename) {
        Swal.fire({
            title: 'Delete Backup Snapshot?',
            text: `Permanently remove ${filename} from server storage?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#B83232',
            cancelButtonColor: '#5A655C',
            confirmButtonText: 'Yes, delete it'
        }).then((res) => {
            if (res.isConfirmed) {
                document.getElementById('deleteSnapFilename').value = filename;
                document.getElementById('deleteSnapshotForm').submit();
            }
        });
    }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
