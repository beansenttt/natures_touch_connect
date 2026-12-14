<?php declare(strict_types=1);

/**
 * Nature's Touch Connect — Void / Refund Order API (Admin-Approved).
 * Allows admins directly, or cashiers with valid Admin username/password OR Admin RFID UID,
 * to void or refund a completed order, automatically restoring tracked stock once and logging to audit_logs.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/inventory.php';
require_once __DIR__ . '/../config/iot.php';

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
