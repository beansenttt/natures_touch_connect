-- Nature's Touch Connect - Safe Non-Destructive Database Bootstrap
-- Preserves existing data and never drops the cafe database.
-- For incremental upgrades on an existing database, run: php schema/migrate.php

CREATE DATABASE IF NOT EXISTS natures_touch_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE natures_touch_db;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(100) PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    role ENUM('admin','cashier') NOT NULL DEFAULT 'cashier',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_login DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL,
    sort_order INT DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS menu_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    description TEXT,
    price DECIMAL(10,2) NOT NULL,
    is_available TINYINT(1) NOT NULL DEFAULT 1,
    is_deleted TINYINT(1) NOT NULL DEFAULT 0,
    is_featured TINYINT(1) NOT NULL DEFAULT 0,
    track_stock TINYINT(1) NOT NULL DEFAULT 0,
    stock_qty INT NOT NULL DEFAULT 0,
    low_stock_threshold INT NOT NULL DEFAULT 5,
    auto_disable_on_zero TINYINT(1) NOT NULL DEFAULT 1,
    image_url VARCHAR(255) DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_menu_items_category_id (category_id),
    INDEX idx_menu_items_is_deleted (is_deleted),
    INDEX idx_menu_items_is_available (is_available),
    INDEX idx_menu_items_is_featured (is_featured),
    INDEX idx_menu_items_track_stock (track_stock, stock_qty),
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS menu_item_variants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    menu_item_id INT NOT NULL,
    size_label VARCHAR(40) NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_menu_item_size (menu_item_id, size_label),
    INDEX idx_miv_menu_item (menu_item_id),
    FOREIGN KEY (menu_item_id) REFERENCES menu_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_ref VARCHAR(20) UNIQUE NOT NULL,
    idempotency_key VARCHAR(64) NULL DEFAULT NULL,
    cashier_id INT NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    tax DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    discount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    discount_type ENUM('none','senior','pwd','promo','custom') NOT NULL DEFAULT 'none',
    discount_id_ref VARCHAR(64) NULL DEFAULT NULL,
    total DECIMAL(10,2) NOT NULL,
    payment_method ENUM('cash','gcash') NOT NULL,
    payment_reference VARCHAR(64) NULL DEFAULT NULL,
    amount_tendered DECIMAL(10,2) NOT NULL,
    change_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    status ENUM('completed','voided','refunded') NOT NULL DEFAULT 'completed',
    order_type ENUM('dine_in','take_out') NOT NULL DEFAULT 'dine_in',
    table_number VARCHAR(20) NULL DEFAULT NULL,
    order_notes VARCHAR(255) NULL DEFAULT NULL,
    void_reason VARCHAR(255) NULL DEFAULT NULL,
    voided_by INT NULL DEFAULT NULL,
    voided_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_orders_idempotency_key (idempotency_key),
    INDEX idx_orders_order_ref (order_ref),
    INDEX idx_orders_cashier_id (cashier_id),
    INDEX idx_orders_created_at (created_at),
    INDEX idx_orders_status (status, created_at),
    FOREIGN KEY (cashier_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    menu_item_id INT NOT NULL,
    variant_id INT NULL DEFAULT NULL,
    size_label VARCHAR(40) NULL DEFAULT NULL,
    item_name VARCHAR(100) NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    quantity INT NOT NULL,
    line_total DECIMAL(10,2) NOT NULL,
    item_notes VARCHAR(160) NULL DEFAULT NULL,
    INDEX idx_order_items_order_id (order_id),
    INDEX idx_order_items_variant_id (variant_id),
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    FOREIGN KEY (menu_item_id) REFERENCES menu_items(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_movements (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    menu_item_id INT NOT NULL,
    order_id INT NULL DEFAULT NULL,
    user_id INT NULL DEFAULT NULL,
    movement_type ENUM('restock','sale','void_restore','spoilage','adjustment') NOT NULL,
    qty_change INT NOT NULL,
    before_qty INT NOT NULL DEFAULT 0,
    after_qty INT NOT NULL DEFAULT 0,
    reason VARCHAR(160) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sm_item_created (menu_item_id, created_at),
    INDEX idx_sm_order_id (order_id),
    INDEX idx_sm_type (movement_type),
    INDEX idx_sm_created_at (created_at),
    FOREIGN KEY (menu_item_id) REFERENCES menu_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gallery_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(100) NOT NULL,
    description VARCHAR(255) DEFAULT '',
    image_url VARCHAR(255) DEFAULT NULL,
    icon_class VARCHAR(50) DEFAULT 'bi-image',
    badge_text VARCHAR(50) DEFAULT 'Cafe Life',
    sort_order INT DEFAULT 0,
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL DEFAULT NULL,
    username VARCHAR(60) NOT NULL DEFAULT 'system',
    full_name VARCHAR(120) NOT NULL DEFAULT 'System',
    user_role VARCHAR(30) NOT NULL DEFAULT 'system',
    module VARCHAR(40) NOT NULL DEFAULT 'SYSTEM',
    action VARCHAR(60) NOT NULL,
    severity VARCHAR(20) NOT NULL DEFAULT 'INFO',
    target_ref VARCHAR(120) NULL DEFAULT NULL,
    description TEXT NOT NULL,
    metadata_json LONGTEXT NULL DEFAULT NULL,
    ip_address VARCHAR(45) NOT NULL DEFAULT '127.0.0.1',
    user_agent VARCHAR(255) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_created_at (created_at),
    INDEX idx_audit_module (module),
    INDEX idx_audit_action (action),
    INDEX idx_audit_severity (severity),
    INDEX idx_audit_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS iot_devices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_key VARCHAR(64) UNIQUE NOT NULL,
    label VARCHAR(100) NOT NULL DEFAULT 'Main Cafe ESP32',
    location VARCHAR(100) NOT NULL DEFAULT 'Garden Counter & Greenhouse',
    firmware_version VARCHAR(32) NULL DEFAULT NULL,
    last_ip VARCHAR(45) NULL DEFAULT NULL,
    last_seen_at DATETIME NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_rfid_cards (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNIQUE NOT NULL,
    rfid_uid VARCHAR(32) UNIQUE NOT NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_rfid_user_id (user_id),
    INDEX idx_rfid_uid (rfid_uid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS iot_environment_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    device_key VARCHAR(64) NOT NULL DEFAULT 'cafe-main-esp32',
    temperature_c DECIMAL(5,2) NOT NULL,
    humidity_pct DECIMAL(5,2) NOT NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_iot_env_recorded_at (recorded_at),
    INDEX idx_iot_env_device (device_key, recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_attendance_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL DEFAULT NULL,
    rfid_uid VARCHAR(32) NOT NULL,
    staff_name VARCHAR(100) NOT NULL DEFAULT 'Unknown Card',
    action ENUM('TIME_IN','TIME_OUT','UNKNOWN') NOT NULL,
    device_key VARCHAR(64) NOT NULL DEFAULT 'cafe-main-esp32',
    tapped_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_att_tapped_at (tapped_at),
    INDEX idx_att_user_tapped (user_id, tapped_at),
    INDEX idx_att_uid_tapped (rfid_uid, tapped_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed initial staff accounts only if missing (non-destructive).
-- IMPORTANT: Change passwords immediately after first setup in production.
INSERT IGNORE INTO users (username, password_hash, full_name, role) VALUES
('admin', '$2y$10$0TNI4K6yoN4MT8hYVUgniuDnXnkGTHqcYFOS0fCrIym6QoZ.gMCnG', 'System Administrator', 'admin'),
('cashier1', '$2y$10$dcqtPLSrKl87JofBPJdviOAC7BJyzURjsQr2ii5wt91DtB4WS14Pq', 'Maria Santos', 'cashier');

INSERT IGNORE INTO iot_devices (device_key, label, location) VALUES
('cafe-main-esp32', 'Main Cafe ESP32 Unit', 'Garden Counter & Greenhouse');

INSERT IGNORE INTO staff_rfid_cards (user_id, rfid_uid)
SELECT id, '33 50 70 21' FROM users WHERE username = 'admin' LIMIT 1;
INSERT IGNORE INTO staff_rfid_cards (user_id, rfid_uid)
SELECT id, 'FA 2B 33 02' FROM users WHERE username = 'cashier1' LIMIT 1;

-- ============================================================================
-- Seed Official Menu Categories (idempotent, non-destructive)
-- ============================================================================
INSERT IGNORE INTO categories (id, name, sort_order) VALUES
(1, 'Garden Rice Meals', 1),
(2, 'Snack Bites & Barkada Treats', 2),
(3, 'Artisan Croffles & Croissants', 3),
(4, 'Iced & Hot Coffee Drinks', 4),
(5, 'Milk Tea & Frappes', 5),
(6, 'Fruit Teas, Juices & Refreshers', 6);

-- ============================================================================
-- Seed Official Menu Items (only inserts items not already present by name)
-- ============================================================================
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Chicken Fillet on Stick with Sauce', 'Crispy golden chicken fillet on skewers with savory glaze, served with steamed rice topped with crushed nori and refreshing Blue Lemonade.', 99.00, 1, 0, '/assets/images/uploads/item_chicken_fillet_stick.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Chicken Fillet on Stick with Sauce');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Ebi Tempura Meal', 'Crispy golden ebi tempura prawns served with dipping sauce, steamed rice, mixed vegetables, and refreshing Blue Lemonade.', 99.00, 1, 0, '/assets/images/uploads/item_ebi_tempura.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Ebi Tempura Meal');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Chicken Poppers with Teriyaki Sauce', 'Bite-sized crispy chicken poppers drizzled with savory teriyaki sauce, served with rice, mixed vegetables, and Pink Lemonade.', 99.00, 1, 0, '/assets/images/uploads/item_chicken_poppers.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Chicken Poppers with Teriyaki Sauce');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Chicken Onion Rings Meal', '6 pieces of crispy golden chicken onion rings, served with rice, mixed vegetables, and Lemonade Mix.', 99.00, 1, 0, '/assets/images/uploads/item_chicken_onion_rings.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Chicken Onion Rings Meal');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Breast Chicken Fillet with Rice', 'Juicy, tender breaded chicken breast fillet topped with savory sauce, served with rice, mixed vegetables, and Lemonade.', 120.00, 1, 0, '/assets/images/uploads/item_breast_chicken_fillet.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Breast Chicken Fillet with Rice');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Chicken Mozzarella Meal', 'Crispy chicken fillet blanketed with melted mozzarella cheese and savory sauce, served with rice, mixed vegetables, and Pink Lemonade.', 120.00, 1, 0, '/assets/images/uploads/item_chicken_mozzarella.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Chicken Mozzarella Meal');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Hungarian Sausage Meal', 'Juicy and savory grilled Hungarian sausage with rich spices, served with rice, mixed vegetables, and ketchup.', 120.00, 1, 0, '/assets/images/uploads/item_hungarian_sausage.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Hungarian Sausage Meal');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Pork Tonkatsu Meal', 'Thick-cut golden panko-crusted pork cutlet drizzled with tonkatsu sauce, served with hot rice, mixed vegetables, and Lemonade.', 129.00, 1, 0, '/assets/images/uploads/item_pork_tonkatsu.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Pork Tonkatsu Meal');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 1, 'Buffalo Wings with Rice & Egg', 'Zesty, savory glazed buffalo wings served with hot steamed rice, sunny fried egg, and fresh cucumber slices.', 79.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Buffalo Wings with Rice & Egg');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Nachos na Pang-Barkada', 'Crispy tortilla chips loaded with savory minced beef, rich cheese sauce, garlic mayo drizzle, and diced vegetables. Perfect for sharing!', 180.00, 1, 0, '/assets/images/uploads/item_nachos_barkada.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Nachos na Pang-Barkada');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Mozzarella Sticks (6 pcs)', 'Six pieces of golden breaded mozzarella sticks with a gooey, savory cheese pull, served with tangy marinara dip.', 79.00, 1, 0, '/assets/images/uploads/item_mozzarella_sticks.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Mozzarella Sticks (6 pcs)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Potato Wedges', 'Seasoned thick-cut potato wedges, crispy on the outside and fluffy on the inside, served with rich ketchup dip.', 75.00, 1, 0, '/assets/images/uploads/item_potato_wedges.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Potato Wedges');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Churros with Chocolate Dip (3 pcs)', 'Three warm, golden fried churros coated in cinnamon sugar, served with rich melted chocolate dipping sauce.', 55.00, 1, 0, '/assets/images/uploads/item_churros.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Churros with Chocolate Dip (3 pcs)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Flying Saucer with Yogurt Drink', 'Crispy-toasted sealed burger bun with juicy patty and melted cheese, paired with a creamy strawberry yogurt drink.', 85.00, 1, 0, '/assets/images/uploads/item_flying_saucer_yogurt.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Flying Saucer with Yogurt Drink');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Flying Saucer Classic Burger', 'Iconic toasted sealed round burger bun filled with juicy savory patty and melted cheese.', 30.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Flying Saucer Classic Burger');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Flavored French Fries (Large)', 'Crispy potato fries tossed in your choice of Barbeque, Chili Barbeque, Cheese, or Sour Cream & Onion.', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Flavored French Fries (Large)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Flavored French Fries (Medium)', 'Crispy potato fries tossed in savory flavor seasoning.', 45.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Flavored French Fries (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Special Empanada (3 pcs)', 'Flaky golden crust empanadas with choice of Chicken, Cheesy Beef, Cheesy Tuna, Ube Cheese, or Monggo.', 100.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Special Empanada (3 pcs)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Golden Buchi (3 pcs)', 'Sweet sesame-crusted fried glutinous rice balls filled with Ube Cheese or Sweet Monggo.', 50.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Golden Buchi (3 pcs)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 2, 'Fluffy Pancakes (3 pcs)', 'Three stacked golden pancakes served warm with creamy butter and maple syrup.', 50.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Fluffy Pancakes (3 pcs)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Matcha Almonds Croffle', 'Crispy croissant waffle crowned with whipped cream, premium matcha green tea glaze, and sliced roasted almonds.', 120.00, 1, 0, '/assets/images/uploads/item_croffles_selection.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Matcha Almonds Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Biscoff Delight Croffle', 'Golden croffle topped with Lotus Biscoff cookie spread, whipped cream, caramel drizzle, and a crunchy Biscoff biscuit.', 120.00, 1, 0, '/assets/images/uploads/item_croffles_selection.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Biscoff Delight Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Nutty Oreo Dream Croffle', 'Crispy croffle loaded with crushed Oreo cookies, dark chocolate drizzle, and fluffy cream.', 120.00, 1, 0, '/assets/images/uploads/item_croffles_selection.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Nutty Oreo Dream Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'S''mores Croffle', 'Toasted marshmallows, rich melted chocolate drizzle, and graham cracker crumbs on a buttery croffle.', 120.00, 1, 0, '/assets/images/uploads/item_croffles_selection.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'S''mores Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Almond Nutella Bliss Croffle', 'Rich Nutella chocolate spread with toasted sliced almonds over a crispy hot croffle.', 120.00, 1, 0, '/assets/images/uploads/item_croffles_selection.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Almond Nutella Bliss Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Plain Biscoff Croffle', 'Warm croffle drizzled with rich Lotus Biscoff spread and cookie crumb crunch.', 120.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Plain Biscoff Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Plain Nutella Croffle', 'Freshly pressed croffle generously topped with classic hazelnut Nutella spread.', 120.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Plain Nutella Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Plain Matcha Croffle', 'Crisp waffle-pressed croissant with smooth Japanese matcha drizzle.', 120.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Plain Matcha Croffle');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Plain French Croissant', 'Flaky, buttery freshly baked French croissant.', 45.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Plain French Croissant');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Mini Specialty Croissant', 'Flaky mini croissant with choice of Blueberry, Chocolate, Matcha, or Biscoff cream.', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Mini Specialty Croissant');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 3, 'Regular Specialty Croissant', 'Large artisanal croissant loaded with gourmet cream and dessert toppings.', 150.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Regular Specialty Croissant');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Iced Spanish Latte (Medium)', 'Smooth espresso blend with sweet condensed milk and fresh dairy over ice. (Regular ₱55 / Large ₱75)', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Iced Spanish Latte (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Iced Caramel Macchiato (Medium)', 'Freshly brewed espresso marked with vanilla milk and rich caramel drizzle over ice. (Regular ₱55 / Large ₱75)', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Iced Caramel Macchiato (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Iced Mocha (Medium)', 'Bold espresso blended with rich chocolate and chilled milk. (Regular ₱55 / Large ₱75)', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Iced Mocha (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Iced Dark Chocolate (Medium)', 'Intense decadent dark cocoa with chilled milk and ice. (Regular ₱55 / Large ₱75)', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Iced Dark Chocolate (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Iced French Vanilla (Medium)', 'Fragrant French vanilla syrup combined with espresso and milk. (Regular ₱55 / Large ₱75)', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Iced French Vanilla (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Iced Espresso (Medium)', 'Double shot of bold espresso poured over ice. (Regular ₱55 / Large ₱75)', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Iced Espresso (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Hot Matcha Latte', 'Frothy ceremonial grade matcha green tea whisked with velvety steamed milk.', 65.00, 1, 0, '/assets/images/uploads/item_hot_matcha_latte.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Hot Matcha Latte');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Hot Brewed Batangas Barako', 'Authentic native Batangas Barako coffee, freshly brewed and piping hot with bold aroma.', 75.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Hot Brewed Batangas Barako');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Hot Cappuccino', 'Rich espresso balanced with equal parts steamed milk and luxurious milk foam with latte art.', 75.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Hot Cappuccino');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 4, 'Hot Cafe Latte', 'Smooth espresso gently combined with silky steamed milk.', 75.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Hot Cafe Latte');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'B1T1 Milk Tea & Fruit Tea Promo', 'Buy 1 Take 1 special! Choose any two regular Milk Teas or Fruit Teas for only ₱85!', 85.00, 1, 0, '/assets/images/uploads/promo_b1t1_drinks.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'B1T1 Milk Tea & Fruit Tea Promo');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'B1T1 Ice Frappe Promo', 'Buy 1 Take 1 special! Choose any two regular Frappe drinks for only ₱145!', 145.00, 1, 0, '/assets/images/uploads/promo_b1t1_drinks.jpg'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'B1T1 Ice Frappe Promo');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Classic Pearl Milk Tea (Medium)', 'Signature black tea blend with chewy brown sugar boba pearls and creamy milk. (Regular ₱45 / Large ₱65)', 55.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Classic Pearl Milk Tea (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Winter Melon Milk Tea (Medium)', 'Traditional roasted brown sugar winter melon flavor with fresh milk and pearls. (Regular ₱45 / Large ₱65)', 55.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Winter Melon Milk Tea (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Matcha Green Tea Milk Tea (Medium)', 'Earthy green tea matcha infused with sweet creamy milk and pearls. (Regular ₱45 / Large ₱65)', 55.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Matcha Green Tea Milk Tea (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Okinawa Roasted Milk Tea (Medium)', 'Roasted brown sugar caramel flavor with rich black tea. (Regular ₱45 / Large ₱65)', 55.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Okinawa Roasted Milk Tea (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Taro Cream Milk Tea (Medium)', 'Sweet nutty purple taro blended with velvety milk and pearls. (Regular ₱45 / Large ₱65)', 55.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Taro Cream Milk Tea (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Cookies & Cream Frappe (Medium)', 'Blended ice frappe loaded with Oreo cookies, vanilla, whipped cream, and chocolate drizzle. (Regular ₱75 / Large ₱95)', 85.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Cookies & Cream Frappe (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Dark Chocolate Decadence Frappe (Medium)', 'Thick blended ice chocolate frappe crowned with whipped cream and cocoa drizzle. (Regular ₱75 / Large ₱95)', 85.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Dark Chocolate Decadence Frappe (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 5, 'Red Velvet Cheesecake Frappe (Medium)', 'Dessert in a cup with red velvet cocoa, cream cheese swirl, and whipped cream. (Regular ₱75 / Large ₱95)', 85.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Red Velvet Cheesecake Frappe (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 6, 'Signature Blue Lemonade', 'Refreshing citrus lemonade with vibrant botanical blue curaçao infusion.', 45.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Signature Blue Lemonade');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 6, 'Pink Lemonade Refresher', 'Crisp, tangy sweet lemonade with a hint of cranberry and fresh citrus slices.', 45.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Pink Lemonade Refresher');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 6, 'Fruit Juice Drink (Medium)', 'Chilled fresh fruit refresher in Kiwi, Strawberry, Blueberry, Grapes, Passionfruit, Honey Dew, or Orange. (Regular ₱29 / Large ₱49 / B1T1 ₱55)', 39.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Fruit Juice Drink (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 6, 'Fruit Tea with Popping Boba (Medium)', 'Refreshing jasmine green tea infused with real fruit flavors and boba. (Regular ₱45 / Large ₱65 / B1T1 ₱85)', 55.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Fruit Tea with Popping Boba (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 6, 'Creamy Yogurt Drink (Medium)', 'Probiotic creamy yogurt drink with swirls of real fruit purees. (Regular ₱55 / Large ₱75 / B1T1 ₱105)', 65.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Creamy Yogurt Drink (Medium)');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 6, 'Bundaberg Australian Brewed Drink', 'Imported glass-bottled Australian beverage in Guava, Traditional Lemonade, or Pink Grapefruit.', 95.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Bundaberg Australian Brewed Drink');
INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
SELECT 6, 'Canned Softdrinks (330ml)', 'Ice-cold Coca-Cola, Sprite, or Royal in can.', 40.00, 1, 0, NULL
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM menu_items WHERE name = 'Canned Softdrinks (330ml)');

-- ============================================================================
-- Seed Confirmed Drink Size Variants (Regular / Medium / Large / B1T1)
-- ============================================================================
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 55.00, 0, 1, 1 FROM menu_items WHERE name = 'Iced Spanish Latte (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 65.00, 1, 2, 1 FROM menu_items WHERE name = 'Iced Spanish Latte (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 75.00, 0, 3, 1 FROM menu_items WHERE name = 'Iced Spanish Latte (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 105.00, 0, 4, 1 FROM menu_items WHERE name = 'Iced Spanish Latte (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 55.00, 0, 1, 1 FROM menu_items WHERE name = 'Iced Caramel Macchiato (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 65.00, 1, 2, 1 FROM menu_items WHERE name = 'Iced Caramel Macchiato (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 75.00, 0, 3, 1 FROM menu_items WHERE name = 'Iced Caramel Macchiato (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 105.00, 0, 4, 1 FROM menu_items WHERE name = 'Iced Caramel Macchiato (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 55.00, 0, 1, 1 FROM menu_items WHERE name = 'Iced Mocha (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 65.00, 1, 2, 1 FROM menu_items WHERE name = 'Iced Mocha (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 75.00, 0, 3, 1 FROM menu_items WHERE name = 'Iced Mocha (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 105.00, 0, 4, 1 FROM menu_items WHERE name = 'Iced Mocha (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 55.00, 0, 1, 1 FROM menu_items WHERE name = 'Iced Dark Chocolate (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 65.00, 1, 2, 1 FROM menu_items WHERE name = 'Iced Dark Chocolate (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 75.00, 0, 3, 1 FROM menu_items WHERE name = 'Iced Dark Chocolate (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 105.00, 0, 4, 1 FROM menu_items WHERE name = 'Iced Dark Chocolate (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 55.00, 0, 1, 1 FROM menu_items WHERE name = 'Iced French Vanilla (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 65.00, 1, 2, 1 FROM menu_items WHERE name = 'Iced French Vanilla (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 75.00, 0, 3, 1 FROM menu_items WHERE name = 'Iced French Vanilla (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 105.00, 0, 4, 1 FROM menu_items WHERE name = 'Iced French Vanilla (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 55.00, 0, 1, 1 FROM menu_items WHERE name = 'Iced Espresso (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 65.00, 1, 2, 1 FROM menu_items WHERE name = 'Iced Espresso (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 75.00, 0, 3, 1 FROM menu_items WHERE name = 'Iced Espresso (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 105.00, 0, 4, 1 FROM menu_items WHERE name = 'Iced Espresso (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 45.00, 0, 1, 1 FROM menu_items WHERE name = 'Classic Pearl Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 55.00, 1, 2, 1 FROM menu_items WHERE name = 'Classic Pearl Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 65.00, 0, 3, 1 FROM menu_items WHERE name = 'Classic Pearl Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 85.00, 0, 4, 1 FROM menu_items WHERE name = 'Classic Pearl Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 45.00, 0, 1, 1 FROM menu_items WHERE name = 'Winter Melon Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 55.00, 1, 2, 1 FROM menu_items WHERE name = 'Winter Melon Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 65.00, 0, 3, 1 FROM menu_items WHERE name = 'Winter Melon Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 85.00, 0, 4, 1 FROM menu_items WHERE name = 'Winter Melon Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 45.00, 0, 1, 1 FROM menu_items WHERE name = 'Matcha Green Tea Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 55.00, 1, 2, 1 FROM menu_items WHERE name = 'Matcha Green Tea Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 65.00, 0, 3, 1 FROM menu_items WHERE name = 'Matcha Green Tea Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 85.00, 0, 4, 1 FROM menu_items WHERE name = 'Matcha Green Tea Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 45.00, 0, 1, 1 FROM menu_items WHERE name = 'Okinawa Roasted Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 55.00, 1, 2, 1 FROM menu_items WHERE name = 'Okinawa Roasted Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 65.00, 0, 3, 1 FROM menu_items WHERE name = 'Okinawa Roasted Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 85.00, 0, 4, 1 FROM menu_items WHERE name = 'Okinawa Roasted Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 45.00, 0, 1, 1 FROM menu_items WHERE name = 'Taro Cream Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 55.00, 1, 2, 1 FROM menu_items WHERE name = 'Taro Cream Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 65.00, 0, 3, 1 FROM menu_items WHERE name = 'Taro Cream Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 85.00, 0, 4, 1 FROM menu_items WHERE name = 'Taro Cream Milk Tea (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 75.00, 0, 1, 1 FROM menu_items WHERE name = 'Cookies & Cream Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 85.00, 1, 2, 1 FROM menu_items WHERE name = 'Cookies & Cream Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 95.00, 0, 3, 1 FROM menu_items WHERE name = 'Cookies & Cream Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 145.00, 0, 4, 1 FROM menu_items WHERE name = 'Cookies & Cream Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 75.00, 0, 1, 1 FROM menu_items WHERE name = 'Dark Chocolate Decadence Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 85.00, 1, 2, 1 FROM menu_items WHERE name = 'Dark Chocolate Decadence Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 95.00, 0, 3, 1 FROM menu_items WHERE name = 'Dark Chocolate Decadence Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 145.00, 0, 4, 1 FROM menu_items WHERE name = 'Dark Chocolate Decadence Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 75.00, 0, 1, 1 FROM menu_items WHERE name = 'Red Velvet Cheesecake Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 85.00, 1, 2, 1 FROM menu_items WHERE name = 'Red Velvet Cheesecake Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 95.00, 0, 3, 1 FROM menu_items WHERE name = 'Red Velvet Cheesecake Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 145.00, 0, 4, 1 FROM menu_items WHERE name = 'Red Velvet Cheesecake Frappe (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 29.00, 0, 1, 1 FROM menu_items WHERE name = 'Fruit Juice Drink (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 39.00, 1, 2, 1 FROM menu_items WHERE name = 'Fruit Juice Drink (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 49.00, 0, 3, 1 FROM menu_items WHERE name = 'Fruit Juice Drink (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 55.00, 0, 4, 1 FROM menu_items WHERE name = 'Fruit Juice Drink (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 45.00, 0, 1, 1 FROM menu_items WHERE name = 'Fruit Tea with Popping Boba (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 55.00, 1, 2, 1 FROM menu_items WHERE name = 'Fruit Tea with Popping Boba (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 65.00, 0, 3, 1 FROM menu_items WHERE name = 'Fruit Tea with Popping Boba (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 85.00, 0, 4, 1 FROM menu_items WHERE name = 'Fruit Tea with Popping Boba (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Regular', 55.00, 0, 1, 1 FROM menu_items WHERE name = 'Creamy Yogurt Drink (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Medium', 65.00, 1, 2, 1 FROM menu_items WHERE name = 'Creamy Yogurt Drink (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'Large', 75.00, 0, 3, 1 FROM menu_items WHERE name = 'Creamy Yogurt Drink (Medium)' AND is_deleted = 0 LIMIT 1;
INSERT IGNORE INTO menu_item_variants (menu_item_id, size_label, price, is_default, sort_order, is_active)
SELECT id, 'B1T1', 105.00, 0, 4, 1 FROM menu_items WHERE name = 'Creamy Yogurt Drink (Medium)' AND is_deleted = 0 LIMIT 1;

-- ============================================================================
-- Seed Gallery Showcase Items (idempotent, non-destructive)
-- ============================================================================
INSERT IGNORE INTO gallery_items (id, title, description, image_url, icon_class, badge_text, sort_order, is_active) VALUES
(1, 'Chicken Fillet on Stick', 'Crispy golden skewers topped with savory glaze, nori rice, and Blue Lemonade (₱99 only).', '/assets/images/uploads/item_chicken_fillet_stick.jpg', 'bi-fire', 'Special Plate', 1, 1),
(2, 'Artisan Croffles Collection', 'Crispy outside, soft inside. Available in Matcha Almonds, Biscoff Delight, Nutella, and S''mores (₱120).', '/assets/images/uploads/item_croffles_selection.jpg', 'bi-cake2', 'Dessert Favorite', 2, 1),
(3, 'Free Hatid-Sundo Shuttle', 'Free E-Trike pickup from the main highway directly to Nature''s Touch Garden from 6:00 PM to 10:00 PM!', '/assets/images/uploads/service_free_shuttle.jpg', 'bi-car-front-fill', 'Free Shuttle', 3, 1),
(4, 'Free Delivery in Bilaran', 'Craving garden food at home? Free delivery within Bilaran, Nasugbu! Call 0926 668 3360.', '/assets/images/uploads/service_free_delivery.jpg', 'bi-truck', 'Free Delivery', 4, 1),
(5, 'Loaded Nachos na Pang-Barkada', 'Loaded with savory beef, rich cheese sauce, and fresh toppings. Perfect for sharing (₱180)!', '/assets/images/uploads/item_nachos_barkada.jpg', 'bi-people-fill', 'Barkada Treats', 5, 1),
(6, 'Now Open at 10:00 AM Daily', 'Tambay, mag-Milktea, magkape, at kumain. Open daily from 10:00 AM to 10:00 PM in Nasugbu, Batangas.', '/assets/images/uploads/announcement_opening_hours.jpg', 'bi-clock-fill', 'Store Hours', 6, 1);

-- Mark baseline migrations as applied for fresh bootstrap imports
INSERT IGNORE INTO schema_migrations (version) VALUES
('001_baseline_tables'),
('002_order_idempotency'),
('003_drink_size_variants'),
('004_iot_integration');
