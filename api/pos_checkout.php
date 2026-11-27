<?php declare(strict_types=1);

header('Content-Type: application/json');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();

checkRateLimit('api_pos_checkout', 60, 60);

initSession();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
if (!isUserActive($userId)) {
    session_unset();
    session_destroy();
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Account deactivated.']);
    exit;
}

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['admin', 'cashier'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

$rawInput = (string)file_get_contents('php://input');
// Strip optional UTF-8 BOM from clients or proxies
$rawInput = preg_replace('/^\xEF\xBB\xBF/', '', $rawInput);
$input = json_decode(trim($rawInput), true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON']);
    exit;
}

$token = $input['csrf_token'] ?? '';
if (!validateCsrfToken($token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}

$items = $input['items'] ?? [];
$payment_method = strtolower(trim((string)($input['payment_method'] ?? '')));
$amount_tendered = isset($input['amount_tendered']) ? (float)$input['amount_tendered'] : 0.0;

if (!is_array($items) || count($items) === 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Cart is empty', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}
if (!in_array($payment_method, ['cash', 'gcash'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid payment method', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}
if ($amount_tendered < 0 || $amount_tendered > 999999.99) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid amount tendered', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}

foreach ($items as $item) {
    if (!isset($item['id']) || !isset($item['quantity'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid item data', 'new_csrf_token' => generateCsrfToken()]);
        exit;
    }
}

try {
    $pdo = Database::getInstance();
    $pdo->beginTransaction();

    $subtotal = 0.0;
    $orderItems = [];

    $stmt = $pdo->prepare("SELECT id, name, price, is_available, is_deleted FROM menu_items WHERE id = ?");

    foreach ($items as $item) {
        $id = (int)$item['id'];
        $qty = (int)$item['quantity'];

        if ($id <= 0 || $qty <= 0 || $qty > 999) {
            throw new Exception("Invalid item data.");
        }

        $stmt->execute([$id]);
        $dbItem = $stmt->fetch();

        if (!$dbItem) {
            throw new Exception("Item ID $id not found.");
        }
        if ($dbItem['is_deleted'] == 1 || $dbItem['is_available'] == 0) {
            throw new Exception("Item '{$dbItem['name']}' is currently unavailable.");
        }

        $price = (float)$dbItem['price'];
        $line_total = $price * $qty;
        $subtotal += $line_total;

        $orderItems[] = [
            'menu_item_id' => $id,
            'item_name' => $dbItem['name'],
            'unit_price' => $price,
            'quantity' => $qty,
            'line_total' => $line_total
        ];
    }

    $tax = 0.0;
    $discount = 0.0;
    $total = round($subtotal + $tax - $discount, 2);

    if ($payment_method === 'cash' && round($amount_tendered, 2) < $total) {
        throw new Exception("Amount tendered is insufficient.");
    }

    if ($payment_method === 'gcash') {
        $amount_tendered = $total;
    }

    $change = round($amount_tendered - $total, 2);
    if ($change < 0) $change = 0;

    $datePrefix = date('Ymd');
    $uniqueSuffix = strtoupper(bin2hex(random_bytes(4)));
    $order_ref = "NT-{$datePrefix}-{$uniqueSuffix}";
    $cashier_id = (int)($_SESSION['user_id'] ?? 0);
    if ($cashier_id <= 0) {
        throw new Exception("Session expired. Please log in again to complete orders.");
    }
    $cashier_name = $_SESSION['full_name'] ?? 'Unknown';

    $insertOrderStmt = $pdo->prepare("
        INSERT INTO orders (order_ref, cashier_id, subtotal, tax, discount, total, payment_method, amount_tendered, change_amount, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    $insertOrderStmt->execute([
        $order_ref, $cashier_id, round($subtotal, 2), $tax, $discount, $total, $payment_method, $amount_tendered, $change
    ]);

    $order_id = $pdo->lastInsertId();

    $insertItemStmt = $pdo->prepare("
        INSERT INTO order_items (order_id, menu_item_id, item_name, unit_price, quantity, line_total)
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    foreach ($orderItems as $oItem) {
        $insertItemStmt->execute([
            $order_id,
            $oItem['menu_item_id'],
            $oItem['item_name'],
            $oItem['unit_price'],
            $oItem['quantity'],
            $oItem['line_total']
        ]);
    }

    $pdo->commit();

    logAuditEvent(
        'POS',
        'POS_CHECKOUT',
        sprintf("Completed POS Order %s (%d item%s) — Total: ₱%s via %s.", $order_ref, count($orderItems), count($orderItems) === 1 ? '' : 's', number_format($total, 2), strtoupper($payment_method)),
        'SUCCESS',
        $order_ref,
        [
            'order_id' => (int)$order_id,
            'order_ref' => $order_ref,
            'subtotal' => round($subtotal, 2),
            'total' => $total,
            'payment_method' => $payment_method,
            'amount_tendered' => $amount_tendered,
            'change_amount' => $change,
            'items_count' => count($orderItems)
        ]
    );

    $new_csrf_token = generateCsrfToken();

    $orderData = [
        'order_ref' => $order_ref,
        'cashier_name' => $cashier_name,
        'subtotal' => $subtotal,
        'tax' => $tax,
        'discount' => $discount,
        'total' => $total,
        'payment_method' => $payment_method,
        'amount_tendered' => $amount_tendered,
        'change_amount' => $change,
        'created_at' => date('Y-m-d H:i:s'),
        'items' => $orderItems
    ];

    echo json_encode([
        'success' => true,
        'order' => $orderData,
        'new_csrf_token' => $new_csrf_token
    ]);

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('POS checkout error: ' . $e->getMessage());
    $isDbError = ($e instanceof \PDOException);
    $clientMessage = $isDbError 
        ? 'A database error occurred while processing the order. Please try again.' 
        : $e->getMessage();
    http_response_code($isDbError ? 500 : 400);
    echo json_encode([
        'success' => false,
        'message' => $clientMessage,
        'new_csrf_token' => generateCsrfToken()
    ]);
}
