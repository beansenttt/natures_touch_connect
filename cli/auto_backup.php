<?php
declare(strict_types=1);

/**
 * Nature's Touch Connect — Automated Database Backup CLI Runner
 *
 * Designed for Namecheap cPanel Cron Jobs or Windows Task Scheduler:
 *   0 23 * * * /usr/local/bin/php /home/natusilr/public_html/cli/auto_backup.php
 *
 * Pass --force to trigger immediately regardless of schedule interval.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("403 Forbidden: CLI execution only.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/backup.php';

$force = in_array('--force', $argv ?? [], true);

try {
    $pdo = Database::getInstance();
    $result = runAutomatedBackup($pdo, $force, 'cron');

    if ($result['ran'] && !empty($result['snapshot'])) {
        $s = $result['snapshot'];
        echo sprintf(
            "[AUTO-BACKUP] OK: Saved %s (%d tables, %d rows, %s bytes). Pruned %d old auto snapshot(s).\n",
            $s['filename'],
            $s['table_count'],
            $s['row_count'],
            number_format((int)$s['size_bytes']),
            count($result['pruned'])
        );
        exit(0);
    }

    echo sprintf("[AUTO-BACKUP] SKIPPED (%s).\n", $result['reason']);
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "[AUTO-BACKUP] ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
