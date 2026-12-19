<?php declare(strict_types=1);

/**
 * MVC Controller: Public Storefront (Home Landing Page & Live Customer Menu)
 */
class PublicController
{
    public function home(): void
    {
        require_once NT_APP_DIR . '/Models/IoTModel.php';
        require_once NT_APP_DIR . '/Models/InventoryModel.php';

        sendSecurityHeaders();
        initSession();
        $db = Database::getInstance();
        ensureEnhancedSchema($db);

        // Fetch live Garden Climate reading from ESP32 IoT telemetry
        $iotClimate = getLatestEnvironmentReading($db);

        // Get featured menu items (explicitly starred items first, graceful fallback to catalog order)
        $stmt = $db->query("
            SELECT m.*, c.name as category_name 
            FROM menu_items m 
            JOIN categories c ON m.category_id = c.id 
            WHERE m.is_available = 1 AND m.is_deleted = 0 
            ORDER BY m.is_featured DESC, c.sort_order ASC, m.id ASC 
            LIMIT 6
        ");
        $featuredItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch active gallery items
        $galleryStmt = $db->query("SELECT * FROM gallery_items WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
        $galleryItems = $galleryStmt->fetchAll(PDO::FETCH_ASSOC);

        $pageTitle = 'Nature\'s Touch Garden Food & Cafe';
        View::render('public/home', get_defined_vars());
    }

    public function menu(): void
    {
        sendSecurityHeaders();
        initSession();
        $db = Database::getInstance();

        // Fetch categories
        $catStmt = $db->query("SELECT * FROM categories ORDER BY sort_order, name");
        $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch all non-deleted menu items
        $menuStmt = $db->query("
            SELECT m.*, c.name as category_name 
            FROM menu_items m 
            JOIN categories c ON m.category_id = c.id 
            WHERE m.is_deleted = 0 
            ORDER BY c.sort_order, m.name
        ");
        $menuItems = $menuStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch confirmed drink size variants grouped by menu_item_id
        $variantsByItem = [];
        try {
            $vStmt = $db->query("
                SELECT id, menu_item_id, size_label, price, is_default, sort_order
                FROM menu_item_variants
                WHERE is_active = 1
                ORDER BY sort_order ASC, id ASC
            ");
            foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $variantsByItem[(int)$v['menu_item_id']][] = $v;
            }
        } catch (\Throwable $e) {
            $variantsByItem = [];
        }

        $pageTitle = 'Our Menu - Nature\'s Touch';
        View::render('public/menu', get_defined_vars());
    }
}
