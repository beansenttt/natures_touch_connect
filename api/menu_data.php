<?php declare(strict_types=1);

header('Content-Type: application/json');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/inventory.php';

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
