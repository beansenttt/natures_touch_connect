<?php
declare(strict_types=1);

/**
 * Safe Idempotent Database Migration Runner for Nature's Touch Connect.
 * CLI-only. Applies numbered migrations in schema/migrations/ without dropping data.
 *
 * Usage:
 *   php schema/migrate.php
 *   php schema/migrate.php --env-file=/path/to/test.env
 *   DB_NAME=natures_touch_test_db php schema/migrate.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: migrations can only be executed from CLI.\n");
}

foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--env-file=')) {
        $envFile = substr($arg, strlen('--env-file='));
        putenv("APP_ENV_FILE={$envFile}");
        $_ENV['APP_ENV_FILE'] = $envFile;
    }
}

require_once __DIR__ . '/../config/database.php';

try {
    $pdo = Database::getInstance();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(100) PRIMARY KEY,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $appliedStmt = $pdo->query("SELECT version FROM schema_migrations");
    $applied = array_flip($appliedStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

    $migrationFiles = glob(__DIR__ . '/migrations/*.php') ?: [];
    sort($migrationFiles, SORT_STRING);

    $newlyApplied = 0;
    $recordStmt = $pdo->prepare("INSERT IGNORE INTO schema_migrations (version) VALUES (?)");

    foreach ($migrationFiles as $file) {
        $version = basename($file, '.php');
        if (isset($applied[$version])) {
            echo "[SKIP] {$version} (already applied)\n";
            continue;
        }

        echo "[APPLY] {$version}...\n";
        $migration = require $file;
        if (!is_callable($migration)) {
            throw new RuntimeException("Migration {$version} did not return a callable.");
        }

        $migration($pdo);
        $recordStmt->execute([$version]);
        $newlyApplied++;
        echo "[OK] {$version}\n";
    }

    echo "Migrations complete ({$newlyApplied} applied).\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[ERROR] Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
