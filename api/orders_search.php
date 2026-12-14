<?php declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/inventory.php';

sendSecurityHeaders();
checkRateLimit('api_orders_search', 120, 60);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

requireApiAuth('admin');

try {
    $pdo = Database::getInstance();
    ensureEnhancedSchema($pdo);

    $q = trim((string)($_GET['q'] ?? ''));
    $paymentMethod = strtolower(trim((string)($_GET['payment_method'] ?? '')));
    $statusFilter = strtolower(trim((string)($_GET['status'] ?? '')));
    $startDate = trim((string)($_GET['start_date'] ?? ''));
    $endDate = trim((string)($_GET['end_date'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = max(1, min(200, (int)($_GET['per_page'] ?? 50)));

    $where = [];
    $params = [];

    if ($paymentMethod !== '' && in_array($paymentMethod, ['cash', 'gcash'], true)) {
        $where[] = 'o.payment_method = ?';
        $params[] = $paymentMethod;
    }

    if ($statusFilter !== '' && in_array($statusFilter, ['completed', 'voided', 'refunded'], true)) {
        $where[] = 'o.status = ?';
        $params[] = $statusFilter;
    }

    if ($startDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) === 1) {
        $where[] = 'DATE(o.created_at) >= ?';
        $params[] = $startDate;
    }

    if ($endDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) === 1) {
        $where[] = 'DATE(o.created_at) <= ?';
        $params[] = $endDate;
    }

    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(
            o.order_ref LIKE ?
            OR COALESCE(u.full_name, '') LIKE ?
            OR COALESCE(u.username, '') LIKE ?
            OR EXISTS (
                SELECT 1 FROM order_items oi
                WHERE oi.order_id = o.id
                  AND (oi.item_name LIKE ? OR COALESCE(oi.size_label, '') LIKE ?)
            )
        )";
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    // Total matching count & valid revenue across FULL order history
    $countSql = "
        SELECT COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN o.status = 'completed' THEN o.total ELSE 0 END), 0) AS rev
        FROM orders o
        LEFT JOIN users u ON o.cashier_id = u.id
        {$whereSql}
    ";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $agg = $countStmt->fetch(PDO::FETCH_ASSOC) ?: ['cnt' => 0, 'rev' => 0];
    $totalCount = (int)$agg['cnt'];
    $totalRevenue = round((float)$agg['rev'], 2);
    $totalPages = max(1, (int)ceil($totalCount / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $listSql = "
        SELECT o.id, o.order_ref, o.cashier_id, o.subtotal, o.tax, o.discount,
               o.discount_type, o.discount_id_ref, o.total,
               o.payment_method, o.payment_reference, o.amount_tendered, o.change_amount,
               o.status, o.order_type, o.table_number, o.order_notes, o.void_reason, o.created_at,
               COALESCE(u.full_name, 'Staff Cashier') AS cashier_name,
               COALESCE(u.username, 'cashier') AS cashier_username
        FROM orders o
        LEFT JOIN users u ON o.cashier_id = u.id
        {$whereSql}
        ORDER BY o.created_at DESC, o.id DESC
        LIMIT {$perPage} OFFSET {$offset}
    ";
    $listStmt = $pdo->prepare($listSql);
    $listStmt->execute($params);
    $rows = $stmtRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    $itemsByOrder = [];
    if (!empty($rows)) {
        $orderIds = array_map(static fn($r) => (int)$r['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $oiStmt = $pdo->prepare("
            SELECT order_id, menu_item_id, variant_id, size_label, item_name, unit_price, quantity, line_total, item_notes
            FROM order_items
            WHERE order_id IN ({$placeholders})
            ORDER BY id ASC
        ");
        $oiStmt->execute($orderIds);
        foreach ($oiStmt->fetchAll(PDO::FETCH_ASSOC) as $oi) {
            $oid = (int)$oi['order_id'];
            $itemsByOrder[$oid][] = [
                'menu_item_id' => (int)$oi['menu_item_id'],
                'variant_id' => $oi['variant_id'] !== null ? (int)$oi['variant_id'] : null,
                'size_label' => $oi['size_label'] !== null ? (string)$oi['size_label'] : null,
                'item_name' => (string)$oi['item_name'],
                'unit_price' => (float)$oi['unit_price'],
                'quantity' => (int)$oi['quantity'],
                'line_total' => (float)$oi['line_total'],
                'item_notes' => $oi['item_notes'] !== null ? (string)$oi['item_notes'] : null,
            ];
        }
    }

    $orders = array_map(static function (array $o) use ($itemsByOrder): array {
        $oid = (int)$o['id'];
        return [
            'id' => $oid,
            'order_ref' => (string)$o['order_ref'],
            'cashier_id' => (int)$o['cashier_id'],
            'cashier_name' => (string)$o['cashier_name'],
            'cashier_username' => (string)$o['cashier_username'],
            'subtotal' => (float)$o['subtotal'],
            'tax' => (float)$o['tax'],
            'discount' => (float)$o['discount'],
            'discount_type' => (string)($o['discount_type'] ?? 'none'),
            'discount_id_ref' => $o['discount_id_ref'] !== null ? (string)$o['discount_id_ref'] : null,
            'total' => (float)$o['total'],
            'payment_method' => strtolower((string)$o['payment_method']),
            'payment_reference' => $o['payment_reference'] !== null ? (string)$o['payment_reference'] : null,
            'amount_tendered' => (float)$o['amount_tendered'],
            'change_amount' => (float)$o['change_amount'],
            'status' => (string)($o['status'] ?? 'completed'),
            'order_type' => (string)($o['order_type'] ?? 'dine_in'),
            'table_number' => $o['table_number'] !== null ? (string)$o['table_number'] : null,
            'order_notes' => $o['order_notes'] !== null ? (string)$o['order_notes'] : null,
            'void_reason' => $o['void_reason'] !== null ? (string)$o['void_reason'] : null,
            'created_at' => (string)$o['created_at'],
            'items' => $itemsByOrder[$oid] ?? [],
        ];
    }, $rows);

    echo json_encode([
        'success' => true,
        'total_count' => $totalCount,
        'total_revenue' => $totalRevenue,
        'page' => $page,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
        'orders' => $orders,
    ], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    error_log('orders_search API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to search order history.']);
}
