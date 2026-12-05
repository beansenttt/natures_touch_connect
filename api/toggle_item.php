<?php declare(strict_types=1);

header('Content-Type: application/json');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();

checkRateLimit('api_toggle_item', 30, 60);

initSession();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$liveUser = requireApiAuth('admin');
$userId = (int)$liveUser['id'];

$csrfToken = $_POST['csrf_token'] ?? '';
if (!validateCsrfToken($csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}

$itemId = isset($_POST['item_id']) ? (int)$_POST['item_id'] : 0;

if ($itemId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid item ID.', 'new_csrf_token' => generateCsrfToken()]);
    exit;
}

try {
    $db = Database::getInstance();

    $stmt = $db->prepare("UPDATE menu_items SET is_available = NOT is_available WHERE id = ? AND is_deleted = 0");
    $stmt->execute([$itemId]);

    if ($stmt->rowCount() > 0) {
        $stmt = $db->prepare("SELECT name, is_available FROM menu_items WHERE id = ?");
        $stmt->execute([$itemId]);
        $itemRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $newVal = (int)($itemRow['is_available'] ?? 0);
        $itemName = (string)($itemRow['name'] ?? "Item #{$itemId}");

        logAuditEvent(
            'MENU',
            'MENU_ITEM_TOGGLE',
            sprintf("Toggled menu item '%s' (#%d) availability to %s.", $itemName, $itemId, $newVal === 1 ? 'Available' : 'Unavailable (Sold Out)'),
            $newVal === 1 ? 'INFO' : 'WARNING',
            "Item #{$itemId}",
            ['item_id' => $itemId, 'item_name' => $itemName, 'is_available' => $newVal]
        );

        $newCsrf = generateCsrfToken();

        echo json_encode([
            'success' => true,
            'is_available' => $newVal,
            'new_csrf_token' => $newCsrf
        ]);
    } else {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Item not found or already deleted.', 'new_csrf_token' => generateCsrfToken()]);
    }
} catch (\Throwable $e) {
    error_log('toggle_item API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error occurred.', 'new_csrf_token' => generateCsrfToken()]);
}
