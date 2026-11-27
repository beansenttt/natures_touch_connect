<?php declare(strict_types=1);

header('Content-Type: application/json');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();

checkRateLimit('api_menu_data', 100, 60);

try {
    $pdo = Database::getInstance();

    $category = isset($_GET['category']) ? (int)$_GET['category'] : 0;
    $available_only = isset($_GET['available_only']) ? (int)$_GET['available_only'] : 1;

    if ($category > 0) {
        $category = min($category, 100);
    }
    $available_only = ($available_only === 1) ? 1 : 0;

    $sql = "SELECT mi.id, mi.category_id, mi.name, mi.description, mi.price, mi.is_available, mi.is_deleted, mi.image_url, mi.created_at, mi.updated_at, c.name as category_name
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

    $safeItems = array_map(function($item) {
        return [
            'id' => (int)$item['id'],
            'category_id' => (int)$item['category_id'],
            'name' => (string)$item['name'],
            'description' => (string)($item['description'] ?? ''),
            'price' => (float)$item['price'],
            'is_available' => (int)$item['is_available'],
            'is_deleted' => (int)$item['is_deleted'],
            'image_url' => $item['image_url'] ? (string)$item['image_url'] : null,
            'category_name' => (string)$item['category_name'],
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
