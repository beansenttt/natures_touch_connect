<?php declare(strict_types=1);

/**
 * Lightweight authenticated background trigger for Automated Backups.
 * Runs silently when a scheduled backup is due and no external cPanel cron has fired yet.
 * Protected by RBAC (staff/admin), rate limiting, and non-blocking file locking.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/backup.php';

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
