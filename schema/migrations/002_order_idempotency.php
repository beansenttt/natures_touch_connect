<?php
declare(strict_types=1);

/**
 * Migration 002: Add idempotency_key to orders (with UNIQUE index) and
 * created_at index for full-history receipt search.
 */
return static function (PDO $pdo): void {
    $dbName = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();

    $colStmt = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'idempotency_key'
    ");
    $colStmt->execute([$dbName]);
    if ((int)$colStmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN idempotency_key VARCHAR(64) NULL DEFAULT NULL AFTER order_ref");
    }

    $idxStmt = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'orders' AND INDEX_NAME = 'uq_orders_idempotency_key'
    ");
    $idxStmt->execute([$dbName]);
    if ((int)$idxStmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE orders ADD UNIQUE KEY uq_orders_idempotency_key (idempotency_key)");
    }

    $createdIdxStmt = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_orders_created_at'
    ");
    $createdIdxStmt->execute([$dbName]);
    if ((int)$createdIdxStmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE orders ADD INDEX idx_orders_created_at (created_at)");
    }
};
