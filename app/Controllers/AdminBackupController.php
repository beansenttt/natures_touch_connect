<?php declare(strict_types=1);

/**
 * MVC Controller: Database Backup, Recovery & Automated Scheduled Backups
 */
class AdminBackupController
{
    public function index(): void
    {
        require_once NT_APP_DIR . '/Models/InventoryModel.php';
        require_once NT_APP_DIR . '/Models/BackupModel.php';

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
        $cliScriptAbs = realpath(NT_ROOT . '/cli/auto_backup.php') ?: (NT_ROOT . '/cli/auto_backup.php');
        $cpanelCronCmd = $autoFreqMeta['cron'] . ' /usr/local/bin/php ' . (str_contains($cliScriptAbs, ':') ? '/home/natusilr/public_html/cli/auto_backup.php' : $cliScriptAbs);
        $csrfField = csrfInputField();

        $pageTitle = "Backup & Recovery - Nature's Touch";
        View::render('admin/backup_recovery', get_defined_vars());
    }

    public function autoBackupTickApi(): void
    {
        /**
         * Lightweight authenticated background trigger for Automated Backups.
         * Runs silently when a scheduled backup is due and no external cPanel cron has fired yet.
         * Protected by RBAC (staff/admin), rate limiting, and non-blocking file locking.
         */

        require_once NT_APP_DIR . '/Models/BackupModel.php';

        sendSecurityHeaders();
        initSession();

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        requireApiAuth(['admin', 'cashier']);
        checkRateLimit('auto_backup_tick', 15, 60);

        try {
            $cfg = getAutoBackupConfig();
            if (!isAutoBackupDue($cfg)) {
                echo json_encode([
                    'success'     => true,
                    'ran'         => false,
                    'reason'      => empty($cfg['enabled']) ? 'disabled' : 'not_due',
                    'next_due_at' => !empty($cfg['enabled']) ? date('Y-m-d H:i:s', getAutoBackupNextDueTimestamp($cfg)) : null,
                ]);
                exit;
            }

            $pdo = Database::getInstance();
            $result = runAutomatedBackup($pdo, false, 'auto_web');

            echo json_encode([
                'success'      => true,
                'ran'          => $result['ran'],
                'reason'       => $result['reason'],
                'filename'     => $result['snapshot']['filename'] ?? null,
                'pruned_count' => count($result['pruned']),
                'next_due_at'  => !empty($result['config']['enabled']) ? date('Y-m-d H:i:s', getAutoBackupNextDueTimestamp($result['config'])) : null,
            ]);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'ran'     => false,
                'message' => 'Automated backup check failed.',
            ]);
        }
    }
}
