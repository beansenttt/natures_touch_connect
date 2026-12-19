<?php declare(strict_types=1);

/**
 * MVC Controller: Point-of-Sale Terminal & Order Processing APIs
 * Handles terminal view, atomic checkout, admin-approved void/refund,
 * recent orders, order history search, live menu JSON, and PWA CSRF refresh.
 */
class PosController
{
    public function terminal(): void
    {
        sendSecurityHeaders();
        initSession();
        requireAuth(['admin', 'cashier']);

        $pdo = Database::getInstance();
        $stmt = $pdo->query("SELECT id, name FROM categories ORDER BY sort_order, name");
        $categories = $stmt->fetchAll();

        $csrf_token = generateCsrfToken();
        $pageTitle = 'POS Terminal - Nature\'s Touch';
        $extraHead = '<meta name="csrf-token" content="' . sanitize($csrf_token) . '">';
        View::render('pos/terminal', get_defined_vars());
    }

    private static function buildExistingOrderReceipt(PDO $pdo, array $orderRow): array {
        $oiStmt = $pdo->prepare("
            SELECT menu_item_id, variant_id, size_label, item_name, unit_price, quantity, line_total, item_notes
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
                'item_notes' => $row['item_notes'] !== null ? (string)$row['item_notes'] : null,
            ];
        }

        return [
            'id' => (int)$orderRow['id'],
            'order_ref' => (string)$orderRow['order_ref'],
            'idempotency_key' => $orderRow['idempotency_key'] !== null ? (string)$orderRow['idempotency_key'] : null,
            'cashier_name' => (string)($orderRow['cashier_name'] ?? 'Staff Cashier'),
            'subtotal' => (float)$orderRow['subtotal'],
            'tax' => (float)$orderRow['tax'],
            'discount' => (float)$orderRow['discount'],
            'discount_type' => (string)($orderRow['discount_type'] ?? 'none'),
            'discount_id_ref' => $orderRow['discount_id_ref'] !== null ? (string)$orderRow['discount_id_ref'] : null,
            'total' => (float)$orderRow['total'],
            'payment_method' => (string)$orderRow['payment_method'],
            'payment_reference' => $orderRow['payment_reference'] !== null ? (string)$orderRow['payment_reference'] : null,
            'amount_tendered' => (float)$orderRow['amount_tendered'],
            'change_amount' => (float)$orderRow['change_amount'],
            'status' => (string)($orderRow['status'] ?? 'completed'),
            'order_type' => (string)($orderRow['order_type'] ?? 'dine_in'),
            'table_number' => $orderRow['table_number'] !== null ? (string)$orderRow['table_number'] : null,
            'order_notes' => $orderRow['order_notes'] !== null ? (string)$orderRow['order_notes'] : null,
            'created_at' => (string)$orderRow['created_at'],
            'items' => $items,
        ];
    }

    private static function findOrderByIdempotencyKey(PDO $pdo, string $key): ?array {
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

    public function checkoutApi(): void
    {
        header('Content-Type: application/json');
        require_once NT_APP_DIR . '/Models/InventoryModel.php';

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




        $token = (string)($input['csrf_token'] ?? '');
        $csrfValid = validateCsrfToken($token);

        if (!$csrfValid) {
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
                    ensureEnhancedSchema($pdo);
                    $existingOrder = self::findOrderByIdempotencyKey($pdo, $idempotencyKey);
                    if ($existingOrder !== null && ((int)$existingOrder['cashier_id'] === $userId || $userRole === 'admin')) {
                        echo json_encode([
                            'success' => true,
                            'idempotent_replay' => true,
                            'order' => self::buildExistingOrderReceipt($pdo, $existingOrder),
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

        // Standard idempotency check
        if ($idempotencyKey !== '') {
            try {
                $pdo = Database::getInstance();
                ensureEnhancedSchema($pdo);
                $existingOrder = self::findOrderByIdempotencyKey($pdo, $idempotencyKey);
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
                        'order' => self::buildExistingOrderReceipt($pdo, $existingOrder),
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

        // Enhanced optional fields (safe defaults preserve 100% backward compatibility)
        $orderType = strtolower(trim((string)($input['order_type'] ?? 'dine_in')));
        if (!in_array($orderType, ['dine_in', 'take_out'], true)) {
            $orderType = 'dine_in';
        }
        $tableNumber = trim((string)($input['table_number'] ?? ''));
        $tableNumber = $tableNumber !== '' ? mb_substr($tableNumber, 0, 20) : null;

        $orderNotes = trim((string)($input['order_notes'] ?? ''));
        $orderNotes = $orderNotes !== '' ? mb_substr($orderNotes, 0, 255) : null;

        $paymentReference = trim((string)($input['payment_reference'] ?? ''));
        $paymentReference = ($payment_method === 'gcash' && $paymentReference !== '')
            ? mb_substr(preg_replace('/[^a-zA-Z0-9\-\s#]/', '', $paymentReference) ?? '', 0, 64)
            : null;
        if ($paymentReference === '') {
            $paymentReference = null;
        }

        $discountType = strtolower(trim((string)($input['discount_type'] ?? 'none')));
        if (!in_array($discountType, ['none', 'senior', 'pwd', 'promo', 'custom'], true)) {
            $discountType = 'none';
        }
        $discountMode = strtolower(trim((string)($input['discount_mode'] ?? 'amount')));
        if (!in_array($discountMode, ['amount', 'percent'], true)) {
            $discountMode = 'amount';
        }
        $discountValue = isset($input['discount_value']) ? (float)$input['discount_value'] : 0.0;
        if ($discountValue < 0 || !is_finite($discountValue)) {
            $discountValue = 0.0;
        }
        $discountIdRef = trim((string)($input['discount_id_ref'] ?? ''));
        $discountIdRef = ($discountType !== 'none' && $discountIdRef !== '') ? mb_substr($discountIdRef, 0, 64) : null;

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
            ensureEnhancedSchema($pdo);
            $pdo->beginTransaction();

            $subtotal = 0.0;
            $orderItems = [];
            $trackedDeductions = []; // menu_item_id => ['qty' => int, 'name' => string, 'stock_qty' => int]

            $stmt = $pdo->prepare("
                SELECT id, name, price, is_available, is_deleted, track_stock, stock_qty
                FROM menu_items
                WHERE id = ?
                FOR UPDATE
            ");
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
                $dbItem = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$dbItem) {
                    throw new Exception("Item ID $id not found.");
                }
                if ((int)$dbItem['is_deleted'] === 1 || (int)$dbItem['is_available'] === 0) {
                    throw new Exception("Item '{$dbItem['name']}' is currently unavailable.");
                }

                // Accumulate stock requirements if item has stock tracking enabled
                if ((int)($dbItem['track_stock'] ?? 0) === 1) {
                    if (!isset($trackedDeductions[$id])) {
                        $trackedDeductions[$id] = [
                            'qty' => 0,
                            'name' => (string)$dbItem['name'],
                            'stock_qty' => (int)$dbItem['stock_qty'],
                        ];
                    }
                    $trackedDeductions[$id]['qty'] += $qty;
                    if ($trackedDeductions[$id]['qty'] > $trackedDeductions[$id]['stock_qty']) {
                        throw new Exception(
                            sprintf("Insufficient stock for '%s' (only %d remaining).", $dbItem['name'], (int)$dbItem['stock_qty'])
                        );
                    }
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

                $itemNotes = trim((string)($item['notes'] ?? $item['item_notes'] ?? ''));
                $itemNotes = $itemNotes !== '' ? mb_substr($itemNotes, 0, 160) : null;

                $line_total = round($price * $qty, 2);
                $subtotal = round($subtotal + $line_total, 2);

                $orderItems[] = [
                    'menu_item_id' => $id,
                    'variant_id' => $variantId,
                    'size_label' => $sizeLabel,
                    'item_name' => $displayName,
                    'unit_price' => $price,
                    'quantity' => $qty,
                    'line_total' => $line_total,
                    'item_notes' => $itemNotes,
                ];
            }

            $tax = 0.0;
            $discount = 0.0;
            if ($discountType === 'senior' || $discountType === 'pwd') {
                $discount = round($subtotal * 0.20, 2);
            } elseif ($discountType === 'promo') {
                $discount = round($subtotal * 0.10, 2);
            } elseif ($discountType === 'custom') {
                if ($discountMode === 'percent') {
                    $pct = min(100.0, max(0.0, $discountValue));
                    $discount = round($subtotal * ($pct / 100.0), 2);
                } else {
                    $discount = round(min($subtotal, max(0.0, $discountValue)), 2);
                }
            }
            if ($discount <= 0.0) {
                $discount = 0.0;
                if ($discountType === 'custom') {
                    $discountType = 'none';
                    $discountIdRef = null;
                }
            }

            $total = round(max(0.0, $subtotal + $tax - $discount), 2);

            if ($payment_method === 'cash' && round($amount_tendered, 2) < $total) {
                throw new Exception("Amount tendered is insufficient.");
            }

            if ($payment_method === 'gcash') {
                $amount_tendered = $total;
            }

            $change = round($amount_tendered - $total, 2);
            if ($change < 0) $change = 0.0;

            $datePrefix = date('Ymd');
            $uniqueSuffix = strtoupper(bin2hex(random_bytes(4)));
            $order_ref = "NT-{$datePrefix}-{$uniqueSuffix}";
            $cashier_id = $userId;

            $insertOrderStmt = $pdo->prepare("
                INSERT INTO orders (
                    order_ref, idempotency_key, cashier_id, subtotal, tax,
                    discount, discount_type, discount_id_ref, total,
                    payment_method, payment_reference, amount_tendered, change_amount,
                    status, order_type, table_number, order_notes, created_at
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', ?, ?, ?, NOW())
            ");

            $insertOrderStmt->execute([
                $order_ref,
                $idempotencyKey !== '' ? $idempotencyKey : null,
                $cashier_id,
                round($subtotal, 2),
                $tax,
                $discount,
                $discountType,
                $discountIdRef,
                $total,
                $payment_method,
                $paymentReference,
                $amount_tendered,
                $change,
                $orderType,
                $tableNumber,
                $orderNotes,
            ]);

            $order_id = (int)$pdo->lastInsertId();

            $insertItemStmt = $pdo->prepare("
                INSERT INTO order_items (order_id, menu_item_id, variant_id, size_label, item_name, unit_price, quantity, line_total, item_notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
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
                    $oItem['line_total'],
                    $oItem['item_notes'],
                ]);
            }

            // Deduct tracked inventory atomically inside the same transaction
            foreach ($trackedDeductions as $menuItemId => $deductInfo) {
                adjustMenuItemStock(
                    $pdo,
                    (int)$menuItemId,
                    -(int)$deductInfo['qty'],
                    'sale',
                    $cashier_id,
                    $order_id,
                    "POS Sale {$order_ref}",
                    false
                );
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
                sprintf(
                    "Completed POS Order %s (%d item%s, %s%s) — Total: ₱%s via %s%s.",
                    $order_ref,
                    count($orderItems),
                    count($orderItems) === 1 ? '' : 's',
                    $orderType === 'take_out' ? 'Take-Out' : 'Dine-In',
                    $tableNumber ? " Table {$tableNumber}" : '',
                    number_format($total, 2),
                    strtoupper($payment_method),
                    $discount > 0 ? " (Discount: ₱" . number_format($discount, 2) . " [{$discountType}])" : ''
                ),
                'SUCCESS',
                $order_ref,
                [
                    'order_id' => $order_id,
                    'order_ref' => $order_ref,
                    'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                    'subtotal' => round($subtotal, 2),
                    'discount' => $discount,
                    'discount_type' => $discountType,
                    'discount_id_ref' => $discountIdRef,
                    'total' => $total,
                    'payment_method' => $payment_method,
                    'payment_reference' => $paymentReference,
                    'order_type' => $orderType,
                    'table_number' => $tableNumber,
                    'amount_tendered' => $amount_tendered,
                    'change_amount' => $change,
                    'items_count' => count($orderItems)
                ]
            );

            $new_csrf_token = generateCsrfToken();

            $orderData = [
                'id' => $order_id,
                'order_ref' => $order_ref,
                'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                'cashier_name' => $cashierName,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount' => $discount,
                'discount_type' => $discountType,
                'discount_id_ref' => $discountIdRef,
                'total' => $total,
                'payment_method' => $payment_method,
                'payment_reference' => $paymentReference,
                'amount_tendered' => $amount_tendered,
                'change_amount' => $change,
                'status' => 'completed',
                'order_type' => $orderType,
                'table_number' => $tableNumber,
                'order_notes' => $orderNotes,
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

            if ($e instanceof \PDOException && $idempotencyKey !== '' && ($e->getCode() === '23000' || str_contains($e->getMessage(), 'uq_orders_idempotency_key'))) {
                try {
                    $existingOrder = self::findOrderByIdempotencyKey($pdo, $idempotencyKey);
                    if ($existingOrder !== null && ((int)$existingOrder['cashier_id'] === $userId || $userRole === 'admin')) {
                        echo json_encode([
                            'success' => true,
                            'idempotent_replay' => true,
                            'order' => self::buildExistingOrderReceipt($pdo, $existingOrder),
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
    }

    public function voidOrderApi(): void
    {
        /**
         * Nature's Touch Connect — Void / Refund Order API (Admin-Approved).
         * Allows admins directly, or cashiers with valid Admin username/password OR Admin RFID UID,
         * to void or refund a completed order, automatically restoring tracked stock once and logging to audit_logs.
         */
        header('Content-Type: application/json; charset=utf-8');
        require_once NT_APP_DIR . '/Models/InventoryModel.php';
        require_once NT_APP_DIR . '/Models/IoTModel.php';

        sendSecurityHeaders();
        checkRateLimit('api_order_void', 30, 60);
        initSession();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
            exit;
        }

        $liveUser = requireApiAuth(['admin', 'cashier']);

        $raw = (string)file_get_contents('php://input');
        $input = json_decode(trim($raw), true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $csrfToken = (string)($input['csrf_token'] ?? '');
        if (!validateCsrfToken($csrfToken)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Invalid CSRF token.',
                'new_csrf_token' => generateCsrfToken(),
            ]);
            exit;
        }

        $orderId = isset($input['order_id']) ? (int)$input['order_id'] : 0;
        $orderRef = trim((string)($input['order_ref'] ?? ''));
        $voidType = strtolower(trim((string)($input['void_type'] ?? 'voided')));
        $reason = trim((string)($input['reason'] ?? ''));

        if (!in_array($voidType, ['voided', 'refunded'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid action type (must be voided or refunded).', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please provide a clear reason (at least 3 characters).', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        if ($orderId <= 0 && $orderRef === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Missing order identifier.', 'new_csrf_token' => generateCsrfToken()]);
            exit;
        }

        try {
            $pdo = Database::getInstance();
            ensureEnhancedSchema($pdo);

            // Determine approving Administrator
            $approverId = (int)$liveUser['id'];
            $approverName = (string)$liveUser['full_name'];
            $approvalMethod = 'Admin Session';

            if ($liveUser['role'] !== 'admin') {
                $limiter = RateLimiter::getInstance();
                if ($limiter->isRateLimited('void_admin_approval_fail', 5, 900)) {
                    $retryAfter = $limiter->getRetryAfter('void_admin_approval_fail', 5, 900);
                    http_response_code(429);
                    header('Retry-After: ' . max(1, $retryAfter));
                    echo json_encode([
                        'success' => false,
                        'message' => 'Too many failed administrator approval attempts. Please wait 15 minutes and try again.',
                        'new_csrf_token' => generateCsrfToken(),
                    ]);
                    exit;
                }

                $adminUser = trim((string)($input['admin_username'] ?? ''));
                $adminPass = (string)($input['admin_password'] ?? '');
                $adminRfid = trim((string)($input['admin_rfid_uid'] ?? ''));

                $verifiedAdmin = null;
                if ($adminRfid !== '') {
                    $normUid = normalizeRfidUid($adminRfid);
                    if ($normUid !== null) {
                        $rStmt = $pdo->prepare("
                            SELECT u.id, u.username, u.full_name, u.role
                            FROM staff_rfid_cards c
                            JOIN users u ON u.id = c.user_id
                            WHERE c.rfid_uid = ? AND u.role = 'admin' AND u.is_active = 1
                            LIMIT 1
                        ");
                        $rStmt->execute([$normUid]);
                        $verifiedAdmin = $rStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                        $approvalMethod = 'Admin RFID Card';
                    }
                } elseif ($adminUser !== '' && $adminPass !== '') {
                    $uStmt = $pdo->prepare("
                        SELECT id, username, full_name, password_hash, role
                        FROM users
                        WHERE LOWER(username) = LOWER(?) AND role = 'admin' AND is_active = 1
                        LIMIT 1
                    ");
                    $uStmt->execute([$adminUser]);
                    $cand = $uStmt->fetch(PDO::FETCH_ASSOC);
                    if ($cand && password_verify($adminPass, (string)$cand['password_hash'])) {
                        $verifiedAdmin = $cand;
                        $approvalMethod = 'Admin Credentials';
                    }
                }

                if (!$verifiedAdmin) {
                    $limiter->hit('void_admin_approval_fail', 5, 900);
                    logAuditEvent(
                        'SECURITY',
                        'VOID_APPROVAL_FAILED',
                        sprintf("Failed administrator approval attempt for order void/refund by cashier @%s.", $liveUser['username']),
                        'WARNING',
                        $orderRef !== '' ? $orderRef : "Order #{$orderId}"
                    );
                    http_response_code(403);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Administrator approval required. Invalid admin credentials or RFID card.',
                        'new_csrf_token' => generateCsrfToken(),
                    ]);
                    exit;
                }
                $limiter->reset('void_admin_approval_fail');
                $approverId = (int)$verifiedAdmin['id'];
                $approverName = (string)$verifiedAdmin['full_name'];
            }

            $pdo->beginTransaction();

            if ($orderId > 0) {
                $oStmt = $pdo->prepare("SELECT * FROM orders WHERE id = ? LIMIT 1 FOR UPDATE");
                $oStmt->execute([$orderId]);
            } else {
                $oStmt = $pdo->prepare("SELECT * FROM orders WHERE order_ref = ? LIMIT 1 FOR UPDATE");
                $oStmt->execute([$orderRef]);
            }
            $order = $oStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Order not found.', 'new_csrf_token' => generateCsrfToken()]);
                exit;
            }

            if (($order['status'] ?? 'completed') !== 'completed') {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => sprintf("Order %s is already marked as %s.", $order['order_ref'], $order['status']),
                    'new_csrf_token' => generateCsrfToken(),
                ]);
                exit;
            }

            $upd = $pdo->prepare("
                UPDATE orders
                SET status = ?, void_reason = ?, voided_by = ?, voided_at = NOW()
                WHERE id = ?
            ");
            $upd->execute([$voidType, $reason, $approverId, (int)$order['id']]);

            // Idempotently restore any tracked stock deducted for this order
            $restoredUnits = restoreOrderStockOnce(
                $pdo,
                (int)$order['id'],
                $approverId,
                sprintf("Order %s %s: %s", $order['order_ref'], $voidType, $reason)
            );

            $pdo->commit();

            logAuditEvent(
                'POS',
                $voidType === 'refunded' ? 'POS_ORDER_REFUND' : 'POS_ORDER_VOID',
                sprintf(
                    "Order %s (₱%s) marked as %s by %s (%s). Stock restored: %d unit(s). Reason: %s",
                    $order['order_ref'],
                    number_format((float)$order['total'], 2),
                    strtoupper($voidType),
                    $approverName,
                    $approvalMethod,
                    $restoredUnits,
                    $reason
                ),
                'WARNING',
                (string)$order['order_ref'],
                [
                    'order_id' => (int)$order['id'],
                    'order_ref' => (string)$order['order_ref'],
                    'total' => (float)$order['total'],
                    'void_type' => $voidType,
                    'reason' => $reason,
                    'approved_by_id' => $approverId,
                    'approved_by_name' => $approverName,
                    'approval_method' => $approvalMethod,
                    'restored_units' => $restoredUnits,
                ]
            );

            echo json_encode([
                'success' => true,
                'order_id' => (int)$order['id'],
                'order_ref' => (string)$order['order_ref'],
                'status' => $voidType,
                'restored_units' => $restoredUnits,
                'approved_by' => $approverName,
                'new_csrf_token' => generateCsrfToken(),
            ]);
        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('order_void API error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => 'Failed to process void/refund request.',
                'new_csrf_token' => generateCsrfToken(),
            ]);
        }
    }

    public function recentOrdersApi(): void
    {
        /**
         * Nature's Touch Connect — Recent POS Orders API (for POS Receipt Reprint & Void Lookup).
         * Accessible to authenticated cashiers (own orders from last 7 days) and admins (all recent orders).
         */
        header('Content-Type: application/json; charset=utf-8');
        require_once NT_APP_DIR . '/Models/InventoryModel.php';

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
    }

    public function ordersSearchApi(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once NT_APP_DIR . '/Models/InventoryModel.php';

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
    }

    public function menuDataApi(): void
    {
        header('Content-Type: application/json');
        require_once NT_APP_DIR . '/Models/InventoryModel.php';

        sendSecurityHeaders();

        checkRateLimit('api_menu_data', 100, 60);

        try {
            $pdo = Database::getInstance();
            ensureEnhancedSchema($pdo);

            $category = isset($_GET['category']) ? (int)$_GET['category'] : 0;
            $available_only = isset($_GET['available_only']) ? (int)$_GET['available_only'] : 1;

            if ($category > 0) {
                $category = min($category, 100);
            }
            $available_only = ($available_only === 1) ? 1 : 0;

            $sql = "SELECT mi.id, mi.category_id, mi.name, mi.description, mi.price, mi.is_available, mi.is_deleted,
                           mi.is_featured, mi.track_stock, mi.stock_qty, mi.low_stock_threshold,
                           mi.image_url, mi.created_at, mi.updated_at, c.name as category_name
                    FROM menu_items mi
                    JOIN categories c ON mi.category_id = c.id
                    WHERE mi.is_deleted = 0";

            $params = [];

            if ($available_only === 1) {
                $sql .= " AND mi.is_available = 1";
            }

            if ($category > 0) {
                $sql .= " AND mi.category_id = ?";
                $params[] = $category;
            }

            $sql .= " ORDER BY c.sort_order ASC, mi.name ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $items = $stmt->fetchAll();

            // Load active size variants grouped by menu_item_id
            $variantsByItem = [];
            try {
                $vStmt = $pdo->query("
                    SELECT id, menu_item_id, size_label, price, is_default, sort_order
                    FROM menu_item_variants
                    WHERE is_active = 1
                    ORDER BY sort_order ASC, id ASC
                ");
                foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
                    $mid = (int)$v['menu_item_id'];
                    $variantsByItem[$mid][] = [
                        'id' => (int)$v['id'],
                        'size_label' => (string)$v['size_label'],
                        'price' => (float)$v['price'],
                        'is_default' => (int)$v['is_default'],
                        'sort_order' => (int)$v['sort_order'],
                    ];
                }
            } catch (\Throwable $ve) {
                // Table may not exist before migrations run; degrade gracefully
                $variantsByItem = [];
            }

            $safeItems = array_map(function($item) use ($variantsByItem) {
                $itemId = (int)$item['id'];
                $variants = $variantsByItem[$itemId] ?? [];
                $rawName = (string)$item['name'];
                $baseName = !empty($variants)
                    ? trim((string)preg_replace('/\s*\((Regular|Medium|Large|B1T1)\)\s*$/i', '', $rawName))
                    : $rawName;

                return [
                    'id' => $itemId,
                    'category_id' => (int)$item['category_id'],
                    'name' => $rawName,
                    'base_name' => $baseName,
                    'description' => (string)($item['description'] ?? ''),
                    'price' => (float)$item['price'],
                    'is_available' => (int)$item['is_available'],
                    'is_deleted' => (int)$item['is_deleted'],
                    'is_featured' => (int)($item['is_featured'] ?? 0),
                    'track_stock' => (int)($item['track_stock'] ?? 0),
                    'stock_qty' => (int)($item['stock_qty'] ?? 0),
                    'low_stock_threshold' => (int)($item['low_stock_threshold'] ?? 5),
                    'image_url' => $item['image_url'] ? (string)$item['image_url'] : null,
                    'category_name' => (string)$item['category_name'],
                    'variants' => $variants,
                    'created_at' => (string)($item['created_at'] ?? ''),
                    'updated_at' => (string)($item['updated_at'] ?? '')
                ];
            }, $items);

            echo json_encode($safeItems);

        } catch (Exception $e) {
            error_log('menu_data API error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Database error occurred']);
        }
    }

    public function csrfRefreshApi(): void
    {
        /**
         * Lightweight authenticated endpoint for the Offline-Capable POS PWA.
         * Used as an online heartbeat and to refresh CSRF tokens before syncing
         * queued offline orders (both from the POS tab and Service Worker Background Sync).
         */


        sendSecurityHeaders();
        initSession();

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        requireApiAuth(['admin', 'cashier']);
        checkRateLimit('pos_csrf_refresh', 90, 60);

        echo json_encode([
            'success'     => true,
            'csrf_token'  => generateCsrfToken(),
            'cashier_id'  => (int)($_SESSION['user_id'] ?? 0),
            'role'        => (string)($_SESSION['role'] ?? 'cashier'),
            'server_time' => date('c'),
        ]);
    }
}
