<?php declare(strict_types=1);

/**
 * Nature's Touch Connect — Recent POS Orders API (for POS Receipt Reprint & Void Lookup).
 * Accessible to authenticated cashiers (own orders from last 7 days) and admins (all recent orders).
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/inventory.php';

sendSecurityHeaders();
checkRateLimit('api_pos_recent_orders', 120, 60);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$liveUser = requireApiAuth(['admin', 'cashier']);

try {
    $pdo = Database::getInstance();
    ensureEnhancedSchema($pdo);

    $q = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(60, (int)($_GET['limit'] ?? 30)));

    $where = [];
    $params = [];

    if ($liveUser['role'] !== 'admin') {
        $where[] = 'o.cashier_id = ?';
        $params[] = (int)$liveUser['id'];
        $where[] = 'o.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
    }

    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = '(o.order_ref LIKE ? OR COALESCE(o.table_number, "") LIKE ? OR COALESCE(o.payment_reference, "") LIKE ?)';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    $stmt = $pdo->prepare("
        SELECT o.id, o.order_ref, o.cashier_id, o.subtotal, o.tax, o.discount,
               o.discount_type, o.discount_id_ref, o.total,
               o.payment_method, o.payment_reference, o.amount_tendered, o.change_amount,
               o.status, o.order_type, o.table_number, o.order_notes, o.void_reason, o.created_at,
               COALESCE(u.full_name, 'Staff Cashier') AS cashier_name
        FROM orders o
        LEFT JOIN users u ON u.id = o.cashier_id
        {$whereSql}
        ORDER BY o.created_at DESC, o.id DESC
        LIMIT {$limit}
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $itemsByOrder = [];
    if (!empty($rows)) {
        $ids = array_map(static fn($r) => (int)$r['id'], $rows);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $oiStmt = $pdo->prepare("
            SELECT order_id, menu_item_id, variant_id, size_label, item_name, unit_price, quantity, line_total, item_notes
            FROM order_items
            WHERE order_id IN ({$ph})
            ORDER BY id ASC
        ");
        $oiStmt->execute($ids);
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
            'cashier_name' => (string)$o['cashier_name'],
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

    echo json_encode(['success' => true, 'orders' => $orders], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    error_log('pos_recent_orders API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to load recent orders.']);
}
