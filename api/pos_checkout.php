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

$liveUser = requireApiAuth(['admin', 'cashier']);
$userId = (int)$liveUser['id'];
$userRole = (string)$liveUser['role'];
$cashierName = (string)$liveUser['full_name'];

$rawInput = (string)file_get_contents('php://input');
// Strip optional UTF-8 BOM from clients or proxies
$rawInput = preg_replace('/^\xEF\xBB\xBF/', '', $rawInput);
$input = json_decode(trim($rawInput), true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON']);
    exit;
}

$idempotencyKeyRaw = (string)($input['idempotency_key'] ?? $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? '');
$idempotencyKey = trim($idempotencyKeyRaw);
if ($idempotencyKey !== '' && preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $idempotencyKey) !== 1) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Invalid idempotency key format.',
        'new_csrf_token' => generateCsrfToken()
    ]);
    exit;
}

/**
 * Fetches an existing order and its line items formatted for receipt rendering.
 */
function buildExistingOrderReceipt(PDO $pdo, array $orderRow): array {
    $oiStmt = $pdo->prepare("
        SELECT menu_item_id, variant_id, size_label, item_name, unit_price, quantity, line_total
        FROM order_items
        WHERE order_id = ?
        ORDER BY id ASC
    ");
    $oiStmt->execute([(int)$orderRow['id']]);
    $items = [];
    foreach ($oiStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $items[] = [
            'menu_item_id' => (int)$row['menu_item_id'],
            'variant_id' => $row['variant_id'] !== null ? (int)$row['variant_id'] : null,
            'size_label' => $row['size_label'] !== null ? (string)$row['size_label'] : null,
            'item_name' => (string)$row['item_name'],
            'unit_price' => (float)$row['unit_price'],
            'quantity' => (int)$row['quantity'],
            'line_total' => (float)$row['line_total'],
        ];
    }

    return [
        'order_ref' => (string)$orderRow['order_ref'],
        'idempotency_key' => $orderRow['idempotency_key'] !== null ? (string)$orderRow['idempotency_key'] : null,
        'cashier_name' => (string)($orderRow['cashier_name'] ?? 'Staff Cashier'),
        'subtotal' => (float)$orderRow['subtotal'],
        'tax' => (float)$orderRow['tax'],
        'discount' => (float)$orderRow['discount'],
        'total' => (float)$orderRow['total'],
        'payment_method' => (string)$orderRow['payment_method'],
        'amount_tendered' => (float)$orderRow['amount_tendered'],
        'change_amount' => (float)$orderRow['change_amount'],
        'created_at' => (string)$orderRow['created_at'],
        'items' => $items,
    ];
}

function findOrderByIdempotencyKey(PDO $pdo, string $key): ?array {
    $stmt = $pdo->prepare("
        SELECT o.*, COALESCE(u.full_name, 'Staff Cashier') AS cashier_name
        FROM orders o
        LEFT JOIN users u ON o.cashier_id = u.id
        WHERE o.idempotency_key = ?
        LIMIT 1
    ");
    $stmt->execute([$key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

$token = (string)($input['csrf_token'] ?? '');
$csrfValid = validateCsrfToken($token);

if (!$csrfValid) {
    // Lost-response replay recovery: if the first checkout committed and rotated CSRF
    // before the network dropped, the client retries with the same idempotency_key and
    // the pre-rotation CSRF token bound to this exact session and cashier.
    $replayMeta = $_SESSION['last_checkout_replay'] ?? null;
    if (
        $idempotencyKey !== ''
        && is_array($replayMeta)
        && ($replayMeta['key'] ?? '') === $idempotencyKey
        && (int)($replayMeta['cashier_id'] ?? 0) === $userId
        && (int)($replayMeta['expires'] ?? 0) >= time()
        && hash_equals((string)($replayMeta['csrf_hash'] ?? ''), hash('sha256', $token))
    ) {
        try {
            $pdo = Database::getInstance();
            $existingOrder = findOrderByIdempotencyKey($pdo, $idempotencyKey);
            if ($existingOrder !== null && ((int)$existingOrder['cashier_id'] === $userId || $userRole === 'admin')) {
                echo json_encode([
                    'success' => true,
                    'idempotent_replay' => true,
                    'order' => buildExistingOrderReceipt($pdo, $existingOrder),
                    'new_csrf_token' => generateCsrfToken(),
                ]);
                exit;
            }
        } catch (\Throwable $re) {
            error_log('POS idempotent replay lookup error: ' . $re->getMessage());
        }
    }

    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}

// Standard idempotency check (client has a valid/current CSRF token and retries with same key)
if ($idempotencyKey !== '') {
    try {
        $pdo = Database::getInstance();
        $existingOrder = findOrderByIdempotencyKey($pdo, $idempotencyKey);
        if ($existingOrder !== null) {
            if ((int)$existingOrder['cashier_id'] !== $userId && $userRole !== 'admin') {
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => 'Idempotency key already used by another transaction.',
                    'new_csrf_token' => generateCsrfToken(),
                ]);
                exit;
            }
            echo json_encode([
                'success' => true,
                'idempotent_replay' => true,
                'order' => buildExistingOrderReceipt($pdo, $existingOrder),
                'new_csrf_token' => generateCsrfToken(),
            ]);
            exit;
        }
    } catch (\Throwable $ie) {
        error_log('POS idempotency pre-check error: ' . $ie->getMessage());
    }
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
    if (!is_array($item) || !isset($item['id']) || !isset($item['quantity'])) {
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
    $variantByIdStmt = $pdo->prepare("
        SELECT id, size_label, price
        FROM menu_item_variants
        WHERE id = ? AND menu_item_id = ? AND is_active = 1
        LIMIT 1
    ");
    $variantByLabelStmt = $pdo->prepare("
        SELECT id, size_label, price
        FROM menu_item_variants
        WHERE menu_item_id = ? AND LOWER(size_label) = LOWER(?) AND is_active = 1
        LIMIT 1
    ");
    $defaultVariantStmt = $pdo->prepare("
        SELECT id, size_label, price
        FROM menu_item_variants
        WHERE menu_item_id = ? AND is_default = 1 AND is_active = 1
        LIMIT 1
    ");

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

        $variantId = null;
        $sizeLabel = null;
        $price = (float)$dbItem['price'];
        $displayName = (string)$dbItem['name'];

        $hasVariantId = isset($item['variant_id']) && $item['variant_id'] !== '' && $item['variant_id'] !== null;
        $requestedSize = trim((string)($item['size_label'] ?? $item['size'] ?? ''));

        if ($hasVariantId) {
            $reqVarId = (int)$item['variant_id'];
            $variantByIdStmt->execute([$reqVarId, $id]);
            $variantRow = $variantByIdStmt->fetch(PDO::FETCH_ASSOC);
            if (!$variantRow) {
                throw new Exception("Invalid size option selected for '{$dbItem['name']}'.");
            }
            $variantId = (int)$variantRow['id'];
            $sizeLabel = (string)$variantRow['size_label'];
            $price = (float)$variantRow['price'];
        } elseif ($requestedSize !== '') {
            $variantByLabelStmt->execute([$id, $requestedSize]);
            $variantRow = $variantByLabelStmt->fetch(PDO::FETCH_ASSOC);
            if (!$variantRow) {
                throw new Exception("Size '{$requestedSize}' is not available for '{$dbItem['name']}'.");
            }
            $variantId = (int)$variantRow['id'];
            $sizeLabel = (string)$variantRow['size_label'];
            $price = (float)$variantRow['price'];
        } else {
            // Backward compatibility: if item has variants and caller omitted size, use default variant
            $defaultVariantStmt->execute([$id]);
            $defaultRow = $defaultVariantStmt->fetch(PDO::FETCH_ASSOC);
            if ($defaultRow) {
                $variantId = (int)$defaultRow['id'];
                $sizeLabel = (string)$defaultRow['size_label'];
                $price = (float)$defaultRow['price'];
            }
        }

        if ($sizeLabel !== null) {
            $cleanBase = trim((string)preg_replace('/\s*\((Regular|Medium|Large|B1T1)\)\s*$/i', '', $displayName));
            $displayName = "{$cleanBase} ({$sizeLabel})";
        }

        $line_total = round($price * $qty, 2);
        $subtotal = round($subtotal + $line_total, 2);

        $orderItems[] = [
            'menu_item_id' => $id,
            'variant_id' => $variantId,
            'size_label' => $sizeLabel,
            'item_name' => $displayName,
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
    $cashier_id = $userId;

    $insertOrderStmt = $pdo->prepare("
        INSERT INTO orders (order_ref, idempotency_key, cashier_id, subtotal, tax, discount, total, payment_method, amount_tendered, change_amount, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    $insertOrderStmt->execute([
        $order_ref,
        $idempotencyKey !== '' ? $idempotencyKey : null,
        $cashier_id,
        round($subtotal, 2),
        $tax,
        $discount,
        $total,
        $payment_method,
        $amount_tendered,
        $change
    ]);

    $order_id = (int)$pdo->lastInsertId();

    $insertItemStmt = $pdo->prepare("
        INSERT INTO order_items (order_id, menu_item_id, variant_id, size_label, item_name, unit_price, quantity, line_total)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($orderItems as $oItem) {
        $insertItemStmt->execute([
            $order_id,
            $oItem['menu_item_id'],
            $oItem['variant_id'],
            $oItem['size_label'],
            $oItem['item_name'],
            $oItem['unit_price'],
            $oItem['quantity'],
            $oItem['line_total']
        ]);
    }

    $pdo->commit();

    if ($idempotencyKey !== '') {
        $_SESSION['last_checkout_replay'] = [
            'key' => $idempotencyKey,
            'csrf_hash' => hash('sha256', $token),
            'cashier_id' => $cashier_id,
            'expires' => time() + 600,
        ];
    }

    logAuditEvent(
        'POS',
        'POS_CHECKOUT',
        sprintf("Completed POS Order %s (%d item%s) — Total: ₱%s via %s.", $order_ref, count($orderItems), count($orderItems) === 1 ? '' : 's', number_format($total, 2), strtoupper($payment_method)),
        'SUCCESS',
        $order_ref,
        [
            'order_id' => $order_id,
            'order_ref' => $order_ref,
            'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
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
        'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
        'cashier_name' => $cashierName,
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
        'idempotent_replay' => false,
        'order' => $orderData,
        'new_csrf_token' => $new_csrf_token
    ]);

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Handle race condition: concurrent duplicate idempotency_key hit UNIQUE constraint
    if ($e instanceof \PDOException && $idempotencyKey !== '' && ($e->getCode() === '23000' || str_contains($e->getMessage(), 'uq_orders_idempotency_key'))) {
        try {
            $existingOrder = findOrderByIdempotencyKey($pdo, $idempotencyKey);
            if ($existingOrder !== null && ((int)$existingOrder['cashier_id'] === $userId || $userRole === 'admin')) {
                echo json_encode([
                    'success' => true,
                    'idempotent_replay' => true,
                    'order' => buildExistingOrderReceipt($pdo, $existingOrder),
                    'new_csrf_token' => generateCsrfToken()
                ]);
                exit;
            }
        } catch (\Throwable $raceErr) {
            error_log('POS idempotency race fallback error: ' . $raceErr->getMessage());
        }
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
