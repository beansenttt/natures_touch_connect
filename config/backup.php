<?php
declare(strict_types=1);

/**
 * Nature's Touch Connect — Pure-PHP PDO Database Backup & Recovery Engine.
 * Works across XAMPP Windows and Linux shared hosting without needing mysqldump.
 * Stores snapshots inside a strictly .htaccess-protected backups/ directory.
 */

function getBackupStorageDir(): string {
    $dir = __DIR__ . '/../backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\nOptions -Indexes\n");
    }
    $indexHtml = $dir . '/index.html';
    if (!file_exists($indexHtml)) {
        @file_put_contents($indexHtml, '');
    }
    return $dir;
}

/**
 * Returns live database statistics: database name, tables with row counts, total rows, total MB.
 */
function getDatabaseHealthStats(PDO $pdo): array {
    $dbName = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();
    $stmt = $pdo->prepare("
        SELECT
            TABLE_NAME AS name,
            ENGINE AS engine,
            TABLE_ROWS AS est_rows,
            ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024, 1) AS size_kb,
            UPDATE_TIME AS updated_at
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = ?
          AND TABLE_TYPE = 'BASE TABLE'
        ORDER BY TABLE_NAME ASC
    ");
    $stmt->execute([$dbName]);
    $tables = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalRows = 0;
    $totalKb = 0.0;
    foreach ($tables as &$t) {
        // Exact row count for accuracy on small/medium cafe tables
        $safeTbl = '`' . str_replace('`', '``', (string)$t['name']) . '`';
        try {
            $t['exact_rows'] = (int)$pdo->query("SELECT COUNT(*) FROM {$safeTbl}")->fetchColumn();
        } catch (\Throwable $e) {
            $t['exact_rows'] = (int)$t['est_rows'];
        }
        $totalRows += $t['exact_rows'];
        $totalKb += (float)$t['size_kb'];
    }
    unset($t);

    return [
        'database'   => $dbName,
        'tables'     => $tables,
        'table_count'=> count($tables),
        'total_rows' => $totalRows,
        'total_kb'   => round($totalKb, 1),
        'total_mb'   => round($totalKb / 1024, 2),
    ];
}

/**
 * Generates a complete, valid SQL dump string for all (or selected) tables in the current DB.
 *
 * @param array<int, string>|null $selectedTables Optional whitelist of table names.
 * @return array{sql:string, table_count:int, row_count:int, tables:array<int,string>}
 */
function generateSqlBackup(PDO $pdo, ?array $selectedTables = null): array {
    $dbName = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();
    $allTables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN, 0);

    if (is_array($selectedTables) && !empty($selectedTables)) {
        $tables = array_values(array_intersect($allTables, $selectedTables));
    } else {
        $tables = $allTables;
    }

    $lines = [];
    $lines[] = "-- ============================================================================";
    $lines[] = "-- Nature's Touch Connect — Full Database Backup";
    $lines[] = "-- Database: {$dbName}";
    $lines[] = "-- Generated: " . date('Y-m-d H:i:s') . " (Asia/Manila)";
    $lines[] = "-- Tables: " . count($tables);
    $lines[] = "-- ============================================================================";
    $lines[] = "";
    $lines[] = "SET NAMES utf8mb4;";
    $lines[] = "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';";
    $lines[] = "SET FOREIGN_KEY_CHECKS = 0;";
    $lines[] = "";

    $totalRows = 0;

    foreach ($tables as $table) {
        $safeTable = '`' . str_replace('`', '``', (string)$table) . '`';
        $createRow = $pdo->query("SHOW CREATE TABLE {$safeTable}")->fetch(PDO::FETCH_NUM);
        if (!$createRow || empty($createRow[1])) {
            continue;
        }

        $lines[] = "-- ----------------------------------------------------------------------------";
        $lines[] = "-- Table structure for {$safeTable}";
        $lines[] = "-- ----------------------------------------------------------------------------";
        $lines[] = "DROP TABLE IF EXISTS {$safeTable};";
        $lines[] = $createRow[1] . ";";
        $lines[] = "";

        $dataStmt = $pdo->query("SELECT * FROM {$safeTable}");
        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            continue;
        }

        $cols = array_keys($rows[0]);
        $colList = implode(', ', array_map(static fn($c) => '`' . str_replace('`', '``', (string)$c) . '`', $cols));
        $lines[] = "-- Dumping data for {$safeTable} (" . count($rows) . " rows)";

        $batchSize = 100;
        $chunks = array_chunk($rows, $batchSize);
        foreach ($chunks as $chunk) {
            $valueGroups = [];
            foreach ($chunk as $row) {
                $vals = [];
                foreach ($cols as $c) {
                    $v = $row[$c];
                    if ($v === null) {
                        $vals[] = 'NULL';
                    } elseif (is_int($v) || is_float($v)) {
                        $vals[] = (string)$v;
                    } else {
                        $vals[] = $pdo->quote((string)$v);
                    }
                }
                $valueGroups[] = '(' . implode(', ', $vals) . ')';
                $totalRows++;
            }
            $lines[] = "INSERT INTO {$safeTable} ({$colList}) VALUES\n" . implode(",\n", $valueGroups) . ";";
        }
        $lines[] = "";
    }

    $lines[] = "SET FOREIGN_KEY_CHECKS = 1;";
    $lines[] = "-- End of Nature's Touch Connect Backup";
    $lines[] = "";

    return [
        'sql'         => implode("\n", $lines),
        'table_count' => count($tables),
        'row_count'   => $totalRows,
        'tables'      => $tables,
    ];
}

/**
 * Saves a SQL backup snapshot to the protected backups/ folder.
 */
function saveServerBackupSnapshot(PDO $pdo, string $prefix = 'manual', ?array $selectedTables = null): array {
    $dir = getBackupStorageDir();
    $cleanPrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'manual';
    $filename = sprintf('nt_backup_%s_%s.sql', $cleanPrefix, date('Ymd_His'));
    $path = $dir . '/' . $filename;

    $dump = generateSqlBackup($pdo, $selectedTables);
    $written = file_put_contents($path, $dump['sql'], LOCK_EX);
    if ($written === false) {
        throw new RuntimeException("Failed to write backup file to server storage.");
    }

    return [
        'filename'    => $filename,
        'path'        => $path,
        'size_bytes'  => $written,
        'table_count' => $dump['table_count'],
        'row_count'   => $dump['row_count'],
        'created_at'  => date('Y-m-d H:i:s'),
    ];
}

/**
 * Lists saved backup files in backups/ newest first.
 */
function listServerBackups(): array {
    $dir = getBackupStorageDir();
    $files = glob($dir . '/*.sql') ?: [];
    $result = [];

    foreach ($files as $file) {
        $base = basename($file);
        if (!preg_match('/^[a-zA-Z0-9._-]+\.sql$/', $base)) {
            continue;
        }
        $size = (int)(@filesize($file) ?: 0);
        $mtime = (int)(@filemtime($file) ?: time());
        $type = 'Manual';
        if (str_contains($base, '_pre_restore_')) {
            $type = 'Pre-Restore Safety';
        } elseif (str_contains($base, '_auto_')) {
            $type = 'Automatic';
        }

        $result[] = [
            'filename'   => $base,
            'size_bytes' => $size,
            'size_label' => $size >= 1048576
                ? number_format($size / 1048576, 2) . ' MB'
                : number_format($size / 1024, 1) . ' KB',
            'type'       => $type,
            'modified'   => $mtime,
            'date_label' => date('M j, Y h:i:s A', $mtime),
        ];
    }

    usort($result, static fn($a, $b) => $b['modified'] <=> $a['modified']);
    return $result;
}

/**
 * Resolves a validated snapshot filename inside backups/ (blocks path traversal).
 */
function resolveSafeBackupPath(string $filename): ?string {
    $base = basename($filename);
    if ($base !== $filename || !preg_match('/^[a-zA-Z0-9._-]+\.sql$/', $base)) {
        return null;
    }
    $dir = realpath(getBackupStorageDir());
    if ($dir === false) {
        return null;
    }
    $candidate = realpath($dir . DIRECTORY_SEPARATOR . $base);
    if ($candidate === false || !str_starts_with($candidate, $dir . DIRECTORY_SEPARATOR) || !is_file($candidate)) {
        return null;
    }
    return $candidate;
}

/**
 * Splits a SQL script into individual executable statements while properly
 * honoring string literals, backslash escapes, and SQL comments.
 *
 * @return array<int, string>
 */
function splitSqlStatements(string $sql): array {
    // Strip UTF-8 BOM if present
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
    $len = strlen($sql);
    $statements = [];
    $buffer = '';

    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
            }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-' && ($i + 2 >= $len || $sql[$i + 2] === ' ' || $sql[$i + 2] === "\t" || $sql[$i + 2] === "\r" || $sql[$i + 2] === "\n")) {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '#') {
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                // Keep MySQL conditional executable comments /*! ... */
                if ($i + 2 < $len && $sql[$i + 2] === '!') {
                    $buffer .= $ch;
                    continue;
                }
                $inBlockComment = true;
                $i++;
                continue;
            }
        }

        if ($ch === '\\' && ($inSingle || $inDouble) && $i + 1 < $len) {
            $buffer .= $ch . $next;
            $i++;
            continue;
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            if ($inSingle && $next === "'") {
                $buffer .= "''";
                $i++;
                continue;
            }
            $inSingle = !$inSingle;
            $buffer .= $ch;
            continue;
        }
        if ($ch === '"' && !$inSingle && !$inBacktick) {
            $inDouble = !$inDouble;
            $buffer .= $ch;
            continue;
        }
        if ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
            $buffer .= $ch;
            continue;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

/**
 * IoT tables that hold live ESP32 telemetry and RFID staff attendance data.
 * Protected when "Preserve Live IoT Data" is enabled during database recovery.
 */
const NT_IOT_PROTECTED_TABLES = [
    'iot_devices',
    'iot_environment_logs',
    'staff_rfid_cards',
    'staff_attendance_logs',
];

/**
 * Checks whether a SQL statement targets any of the protected IoT tables.
 */
function statementTargetsProtectedIotTable(string $stmt): bool {
    foreach (NT_IOT_PROTECTED_TABLES as $tbl) {
        if (preg_match('/\b(?:DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|TRUNCATE(?:\s+TABLE)?|DELETE\s+FROM|UPDATE|ALTER\s+TABLE)\s+`?' . preg_quote($tbl, '/') . '`?\b/i', $stmt) === 1) {
            return true;
        }
    }
    return false;
}

/**
 * Restores a SQL dump safely into the active database.
 * Always saves an automatic pre-restore safety snapshot first!
 * Blocks dangerous database-level / file-level commands (DROP DATABASE, INTO OUTFILE, LOAD DATA).
 * When $preserveIotData is true, skips all statements affecting live IoT telemetry & RFID tables.
 *
 * @return array{executed:int, skipped_iot:int, safety_snapshot:string}
 */
function restoreSqlBackup(PDO $pdo, string $sqlContent, bool $preserveIotData = true): array {
    if (str_contains($sqlContent, "\0")) {
        throw new RuntimeException("Invalid SQL file: binary content detected.");
    }
    if (!mb_check_encoding($sqlContent, 'UTF-8')) {
        throw new RuntimeException("Invalid SQL file: must be valid UTF-8 text.");
    }

    $statements = splitSqlStatements($sqlContent);
    if (empty($statements)) {
        throw new RuntimeException("The backup file contains no valid SQL statements.");
    }

    // Security screen: block dangerous host/file/privilege-escalation SQL commands
    foreach ($statements as $stmt) {
        $upper = strtoupper(ltrim($stmt));
        if (
            preg_match('/^\s*(GRANT\s+|REVOKE\s+|CREATE\s+USER|ALTER\s+USER|DROP\s+USER|LOAD\s+DATA|LOAD_FILE|DROP\s+DATABASE|CREATE\s+DEFINER|CREATE\s+TRIGGER|CREATE\s+EVENT|CREATE\s+PROCEDURE|CREATE\s+FUNCTION|SET\s+GLOBAL|SELECT\s+.*\s+INTO\s+(OUTFILE|DUMPFILE))/is', $upper) === 1
        ) {
            throw new RuntimeException("Blocked unsafe SQL command in backup file.");
        }
    }

    // 1. Always create an automatic pre-restore safety snapshot first
    $safety = saveServerBackupSnapshot($pdo, 'pre_restore');

    $executed = 0;
    $skippedIot = 0;
    try {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        foreach ($statements as $stmt) {
            // Skip CREATE DATABASE / USE lines so restore always targets the active configured DB (cPanel safe!)
            if (preg_match('/^\s*(CREATE\s+DATABASE|USE\s+)/i', $stmt) === 1) {
                continue;
            }
            if ($preserveIotData && statementTargetsProtectedIotTable($stmt)) {
                $skippedIot++;
                continue;
            }
            $pdo->exec($stmt);
            $executed++;
        }
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    } catch (\Throwable $e) {
        try {
            $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        } catch (\Throwable $ignore) {}
        throw new RuntimeException(
            "Restore failed at statement #{$executed}: " . $e->getMessage() . " (Your pre-restore safety backup was saved as {$safety['filename']}.)"
        );
    }

    return [
        'executed'        => $executed,
        'skipped_iot'     => $skippedIot,
        'safety_snapshot' => $safety['filename'],
    ];
}
