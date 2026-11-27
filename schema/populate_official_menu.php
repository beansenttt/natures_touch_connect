<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

try {
    $pdo = Database::getInstance();
    $pdo->beginTransaction();

    echo "--- Updating Categories ---\n";
    $categories = [
        ['id' => 1, 'name' => 'Garden Rice Meals', 'sort_order' => 1],
        ['id' => 2, 'name' => 'Snack Bites & Barkada Treats', 'sort_order' => 2],
        ['id' => 3, 'name' => 'Artisan Croffles & Croissants', 'sort_order' => 3],
        ['id' => 4, 'name' => 'Iced & Hot Coffee Drinks', 'sort_order' => 4],
        ['id' => 5, 'name' => 'Milk Tea & Frappes', 'sort_order' => 5],
        ['id' => 6, 'name' => 'Fruit Teas, Juices & Refreshers', 'sort_order' => 6],
    ];

    $catStmt = $pdo->prepare("
        INSERT INTO categories (id, name, sort_order) 
        VALUES (:id, :name, :sort_order)
        ON DUPLICATE KEY UPDATE name = VALUES(name), sort_order = VALUES(sort_order)
    ");

    foreach ($categories as $cat) {
        $catStmt->execute($cat);
    }
    echo "Categories successfully synchronized!\n";

    echo "--- Updating Menu Items ---\n";
    // List of official items with exact prices from Nature's Touch official menu boards & posters
    $officialItems = [
        // Category 1: Garden Rice Meals
        [
            'cat_id' => 1,
            'name' => 'Chicken Fillet on Stick with Sauce',
            'desc' => 'Crispy golden chicken fillet on skewers with savory glaze, served with steamed rice topped with crushed nori and refreshing Blue Lemonade.',
            'price' => 99.00,
            'img' => '/assets/images/uploads/item_chicken_fillet_stick.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Ebi Tempura Meal',
            'desc' => 'Crispy golden ebi tempura prawns served with dipping sauce, steamed rice, mixed vegetables, and refreshing Blue Lemonade.',
            'price' => 99.00,
            'img' => '/assets/images/uploads/item_ebi_tempura.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Chicken Poppers with Teriyaki Sauce',
            'desc' => 'Bite-sized crispy chicken poppers drizzled with savory teriyaki sauce, served with rice, mixed vegetables, and Pink Lemonade.',
            'price' => 99.00,
            'img' => '/assets/images/uploads/item_chicken_poppers.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Chicken Onion Rings Meal',
            'desc' => '6 pieces of crispy golden chicken onion rings, served with rice, mixed vegetables, and Lemonade Mix.',
            'price' => 99.00,
            'img' => '/assets/images/uploads/item_chicken_onion_rings.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Breast Chicken Fillet with Rice',
            'desc' => 'Juicy, tender breaded chicken breast fillet topped with savory sauce, served with rice, mixed vegetables, and Lemonade.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_breast_chicken_fillet.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Chicken Mozzarella Meal',
            'desc' => 'Crispy chicken fillet blanketed with melted mozzarella cheese and savory sauce, served with rice, mixed vegetables, and Pink Lemonade.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_chicken_mozzarella.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Hungarian Sausage Meal',
            'desc' => 'Juicy and savory grilled Hungarian sausage with rich spices, served with rice, mixed vegetables, and ketchup.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_hungarian_sausage.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Pork Tonkatsu Meal',
            'desc' => 'Thick-cut golden panko-crusted pork cutlet drizzled with tonkatsu sauce, served with hot rice, mixed vegetables, and Lemonade.',
            'price' => 129.00,
            'img' => '/assets/images/uploads/item_pork_tonkatsu.jpg'
        ],
        [
            'cat_id' => 1,
            'name' => 'Buffalo Wings with Rice & Egg',
            'desc' => 'Zesty, savory glazed buffalo wings served with hot steamed rice, sunny fried egg, and fresh cucumber slices.',
            'price' => 79.00,
            'img' => null
        ],

        // Category 2: Snack Bites & Barkada Treats
        [
            'cat_id' => 2,
            'name' => 'Nachos na Pang-Barkada',
            'desc' => 'Crispy tortilla chips loaded with savory minced beef, rich cheese sauce, garlic mayo drizzle, and diced vegetables. Perfect for sharing!',
            'price' => 180.00,
            'img' => '/assets/images/uploads/item_nachos_barkada.jpg'
        ],
        [
            'cat_id' => 2,
            'name' => 'Mozzarella Sticks (6 pcs)',
            'desc' => 'Six pieces of golden breaded mozzarella sticks with a gooey, savory cheese pull, served with tangy marinara dip.',
            'price' => 79.00,
            'img' => '/assets/images/uploads/item_mozzarella_sticks.jpg'
        ],
        [
            'cat_id' => 2,
            'name' => 'Potato Wedges',
            'desc' => 'Seasoned thick-cut potato wedges, crispy on the outside and fluffy on the inside, served with rich ketchup dip.',
            'price' => 75.00,
            'img' => '/assets/images/uploads/item_potato_wedges.jpg'
        ],
        [
            'cat_id' => 2,
            'name' => 'Churros with Chocolate Dip (3 pcs)',
            'desc' => 'Three warm, golden fried churros coated in cinnamon sugar, served with rich melted chocolate dipping sauce.',
            'price' => 55.00,
            'img' => '/assets/images/uploads/item_churros.jpg'
        ],
        [
            'cat_id' => 2,
            'name' => 'Flying Saucer with Yogurt Drink',
            'desc' => 'Crispy-toasted sealed burger bun with juicy patty and melted cheese, paired with a creamy strawberry yogurt drink.',
            'price' => 85.00,
            'img' => '/assets/images/uploads/item_flying_saucer_yogurt.jpg'
        ],
        [
            'cat_id' => 2,
            'name' => 'Flying Saucer Classic Burger',
            'desc' => 'Iconic toasted sealed round burger bun filled with juicy savory patty and melted cheese.',
            'price' => 30.00,
            'img' => null
        ],
        [
            'cat_id' => 2,
            'name' => 'Flavored French Fries (Large)',
            'desc' => 'Crispy potato fries tossed in your choice of Barbeque, Chili Barbeque, Cheese, or Sour Cream & Onion.',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 2,
            'name' => 'Flavored French Fries (Medium)',
            'desc' => 'Crispy potato fries tossed in savory flavor seasoning.',
            'price' => 45.00,
            'img' => null
        ],
        [
            'cat_id' => 2,
            'name' => 'Special Empanada (3 pcs)',
            'desc' => 'Flaky golden crust empanadas with choice of Chicken, Cheesy Beef, Cheesy Tuna, Ube Cheese, or Monggo.',
            'price' => 100.00,
            'img' => null
        ],
        [
            'cat_id' => 2,
            'name' => 'Golden Buchi (3 pcs)',
            'desc' => 'Sweet sesame-crusted fried glutinous rice balls filled with Ube Cheese or Sweet Monggo.',
            'price' => 50.00,
            'img' => null
        ],
        [
            'cat_id' => 2,
            'name' => 'Fluffy Pancakes (3 pcs)',
            'desc' => 'Three stacked golden pancakes served warm with creamy butter and maple syrup.',
            'price' => 50.00,
            'img' => null
        ],

        // Category 3: Artisan Croffles & Croissants
        [
            'cat_id' => 3,
            'name' => 'Matcha Almonds Croffle',
            'desc' => 'Crispy croissant waffle crowned with whipped cream, premium matcha green tea glaze, and sliced roasted almonds.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_croffles_selection.jpg'
        ],
        [
            'cat_id' => 3,
            'name' => 'Biscoff Delight Croffle',
            'desc' => 'Golden croffle topped with Lotus Biscoff cookie spread, whipped cream, caramel drizzle, and a crunchy Biscoff biscuit.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_croffles_selection.jpg'
        ],
        [
            'cat_id' => 3,
            'name' => 'Nutty Oreo Dream Croffle',
            'desc' => 'Crispy croffle loaded with crushed Oreo cookies, dark chocolate drizzle, and fluffy cream.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_croffles_selection.jpg'
        ],
        [
            'cat_id' => 3,
            'name' => "S'mores Croffle",
            'desc' => 'Toasted marshmallows, rich melted chocolate drizzle, and graham cracker crumbs on a buttery croffle.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_croffles_selection.jpg'
        ],
        [
            'cat_id' => 3,
            'name' => 'Almond Nutella Bliss Croffle',
            'desc' => 'Rich Nutella chocolate spread with toasted sliced almonds over a crispy hot croffle.',
            'price' => 120.00,
            'img' => '/assets/images/uploads/item_croffles_selection.jpg'
        ],
        [
            'cat_id' => 3,
            'name' => 'Plain Biscoff Croffle',
            'desc' => 'Warm croffle drizzled with rich Lotus Biscoff spread and cookie crumb crunch.',
            'price' => 120.00,
            'img' => null
        ],
        [
            'cat_id' => 3,
            'name' => 'Plain Nutella Croffle',
            'desc' => 'Freshly pressed croffle generously topped with classic hazelnut Nutella spread.',
            'price' => 120.00,
            'img' => null
        ],
        [
            'cat_id' => 3,
            'name' => 'Plain Matcha Croffle',
            'desc' => 'Crisp waffle-pressed croissant with smooth Japanese matcha drizzle.',
            'price' => 120.00,
            'img' => null
        ],
        [
            'cat_id' => 3,
            'name' => 'Plain French Croissant',
            'desc' => 'Flaky, buttery freshly baked French croissant.',
            'price' => 45.00,
            'img' => null
        ],
        [
            'cat_id' => 3,
            'name' => 'Mini Specialty Croissant',
            'desc' => 'Flaky mini croissant with choice of Blueberry, Chocolate, Matcha, or Biscoff cream.',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 3,
            'name' => 'Regular Specialty Croissant',
            'desc' => 'Large artisanal croissant loaded with gourmet cream and dessert toppings.',
            'price' => 150.00,
            'img' => null
        ],

        // Category 4: Iced & Hot Coffee Drinks
        [
            'cat_id' => 4,
            'name' => 'Iced Spanish Latte (Medium)',
            'desc' => 'Smooth espresso blend with sweet condensed milk and fresh dairy over ice. (Regular ₱55 / Large ₱75)',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Iced Caramel Macchiato (Medium)',
            'desc' => 'Freshly brewed espresso marked with vanilla milk and rich caramel drizzle over ice. (Regular ₱55 / Large ₱75)',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Iced Mocha (Medium)',
            'desc' => 'Bold espresso blended with rich chocolate and chilled milk. (Regular ₱55 / Large ₱75)',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Iced Dark Chocolate (Medium)',
            'desc' => 'Intense decadent dark cocoa with chilled milk and ice. (Regular ₱55 / Large ₱75)',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Iced French Vanilla (Medium)',
            'desc' => 'Fragrant French vanilla syrup combined with espresso and milk. (Regular ₱55 / Large ₱75)',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Iced Espresso (Medium)',
            'desc' => 'Double shot of bold espresso poured over ice. (Regular ₱55 / Large ₱75)',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Hot Matcha Latte',
            'desc' => 'Frothy ceremonial grade matcha green tea whisked with velvety steamed milk.',
            'price' => 65.00,
            'img' => '/assets/images/uploads/item_hot_matcha_latte.jpg'
        ],
        [
            'cat_id' => 4,
            'name' => 'Hot Brewed Batangas Barako',
            'desc' => 'Authentic native Batangas Barako coffee, freshly brewed and piping hot with bold aroma.',
            'price' => 75.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Hot Cappuccino',
            'desc' => 'Rich espresso balanced with equal parts steamed milk and luxurious milk foam with latte art.',
            'price' => 75.00,
            'img' => null
        ],
        [
            'cat_id' => 4,
            'name' => 'Hot Cafe Latte',
            'desc' => 'Smooth espresso gently combined with silky steamed milk.',
            'price' => 75.00,
            'img' => null
        ],

        // Category 5: Milk Tea & Frappes
        [
            'cat_id' => 5,
            'name' => 'B1T1 Milk Tea & Fruit Tea Promo',
            'desc' => 'Buy 1 Take 1 special! Choose any two regular Milk Teas or Fruit Teas for only ₱85!',
            'price' => 85.00,
            'img' => '/assets/images/uploads/promo_b1t1_drinks.jpg'
        ],
        [
            'cat_id' => 5,
            'name' => 'B1T1 Ice Frappe Promo',
            'desc' => 'Buy 1 Take 1 special! Choose any two regular Frappe drinks for only ₱145!',
            'price' => 145.00,
            'img' => '/assets/images/uploads/promo_b1t1_drinks.jpg'
        ],
        [
            'cat_id' => 5,
            'name' => 'Classic Pearl Milk Tea (Medium)',
            'desc' => 'Signature black tea blend with chewy brown sugar boba pearls and creamy milk. (Regular ₱45 / Large ₱65)',
            'price' => 55.00,
            'img' => null
        ],
        [
            'cat_id' => 5,
            'name' => 'Winter Melon Milk Tea (Medium)',
            'desc' => 'Traditional roasted brown sugar winter melon flavor with fresh milk and pearls. (Regular ₱45 / Large ₱65)',
            'price' => 55.00,
            'img' => null
        ],
        [
            'cat_id' => 5,
            'name' => 'Matcha Green Tea Milk Tea (Medium)',
            'desc' => 'Earthy green tea matcha infused with sweet creamy milk and pearls. (Regular ₱45 / Large ₱65)',
            'price' => 55.00,
            'img' => null
        ],
        [
            'cat_id' => 5,
            'name' => 'Okinawa Roasted Milk Tea (Medium)',
            'desc' => 'Roasted brown sugar caramel flavor with rich black tea. (Regular ₱45 / Large ₱65)',
            'price' => 55.00,
            'img' => null
        ],
        [
            'cat_id' => 5,
            'name' => 'Taro Cream Milk Tea (Medium)',
            'desc' => 'Sweet nutty purple taro blended with velvety milk and pearls. (Regular ₱45 / Large ₱65)',
            'price' => 55.00,
            'img' => null
        ],
        [
            'cat_id' => 5,
            'name' => 'Cookies & Cream Frappe (Medium)',
            'desc' => 'Blended ice frappe loaded with Oreo cookies, vanilla, whipped cream, and chocolate drizzle. (Regular ₱75 / Large ₱95)',
            'price' => 85.00,
            'img' => null
        ],
        [
            'cat_id' => 5,
            'name' => 'Dark Chocolate Decadence Frappe (Medium)',
            'desc' => 'Thick blended ice chocolate frappe crowned with whipped cream and cocoa drizzle. (Regular ₱75 / Large ₱95)',
            'price' => 85.00,
            'img' => null
        ],
        [
            'cat_id' => 5,
            'name' => 'Red Velvet Cheesecake Frappe (Medium)',
            'desc' => 'Dessert in a cup with red velvet cocoa, cream cheese swirl, and whipped cream. (Regular ₱75 / Large ₱95)',
            'price' => 85.00,
            'img' => null
        ],

        // Category 6: Fruit Teas, Juices & Refreshers
        [
            'cat_id' => 6,
            'name' => 'Signature Blue Lemonade',
            'desc' => 'Refreshing citrus lemonade with vibrant botanical blue curaçao infusion.',
            'price' => 45.00,
            'img' => null
        ],
        [
            'cat_id' => 6,
            'name' => 'Pink Lemonade Refresher',
            'desc' => 'Crisp, tangy sweet lemonade with a hint of cranberry and fresh citrus slices.',
            'price' => 45.00,
            'img' => null
        ],
        [
            'cat_id' => 6,
            'name' => 'Fruit Juice Drink (Medium)',
            'desc' => 'Chilled fresh fruit refresher in Kiwi, Strawberry, Blueberry, Grapes, Passionfruit, Honey Dew, or Orange. (Regular ₱29 / Large ₱49 / B1T1 ₱55)',
            'price' => 39.00,
            'img' => null
        ],
        [
            'cat_id' => 6,
            'name' => 'Fruit Tea with Popping Boba (Medium)',
            'desc' => 'Refreshing jasmine green tea infused with real fruit flavors and boba. (Regular ₱45 / Large ₱65 / B1T1 ₱85)',
            'price' => 55.00,
            'img' => null
        ],
        [
            'cat_id' => 6,
            'name' => 'Creamy Yogurt Drink (Medium)',
            'desc' => 'Probiotic creamy yogurt drink with swirls of real fruit purees. (Regular ₱55 / Large ₱75 / B1T1 ₱105)',
            'price' => 65.00,
            'img' => null
        ],
        [
            'cat_id' => 6,
            'name' => 'Bundaberg Australian Brewed Drink',
            'desc' => 'Imported glass-bottled Australian beverage in Guava, Traditional Lemonade, or Pink Grapefruit.',
            'price' => 95.00,
            'img' => null
        ],
        [
            'cat_id' => 6,
            'name' => 'Canned Softdrinks (330ml)',
            'desc' => 'Ice-cold Coca-Cola, Sprite, or Royal in can.',
            'price' => 40.00,
            'img' => null
        ]
    ];

    // Check which items exist by name
    $checkStmt = $pdo->prepare("SELECT id, name FROM menu_items WHERE name = ?");
    $insertStmt = $pdo->prepare("
        INSERT INTO menu_items (category_id, name, description, price, is_available, is_deleted, image_url)
        VALUES (:category_id, :name, :description, :price, 1, 0, :image_url)
    ");
    $updateStmt = $pdo->prepare("
        UPDATE menu_items 
        SET category_id = :category_id, description = :description, price = :price, image_url = COALESCE(:image_url, image_url), is_available = 1, is_deleted = 0
        WHERE id = :id
    ");

    $inserted = 0;
    $updated = 0;

    foreach ($officialItems as $it) {
        $checkStmt->execute([$it['name']]);
        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $updateStmt->execute([
                'id' => $existing['id'],
                'category_id' => $it['cat_id'],
                'description' => $it['desc'],
                'price' => $it['price'],
                'image_url' => $it['img']
            ]);
            $updated++;
        } else {
            $insertStmt->execute([
                'category_id' => $it['cat_id'],
                'name' => $it['name'],
                'description' => $it['desc'],
                'price' => $it['price'],
                'image_url' => $it['img']
            ]);
            $inserted++;
        }
    }
    echo "Menu Items: Updated $updated, Inserted $inserted new items!\n";

    echo "--- Updating Gallery Showcase ---\n";
    $galleryData = [
        [
            'title' => 'Chicken Fillet on Stick',
            'desc' => 'Crispy golden skewers topped with savory glaze, nori rice, and Blue Lemonade (₱99 only).',
            'image' => '/assets/images/uploads/item_chicken_fillet_stick.jpg',
            'badge' => 'Special Plate',
            'icon' => 'bi-fire',
            'order' => 1
        ],
        [
            'title' => 'Artisan Croffles Collection',
            'desc' => 'Crispy outside, soft inside. Available in Matcha Almonds, Biscoff Delight, Nutella, and S\'mores (₱120).',
            'image' => '/assets/images/uploads/item_croffles_selection.jpg',
            'badge' => 'Dessert Favorite',
            'icon' => 'bi-cake2',
            'order' => 2
        ],
        [
            'title' => 'Free Hatid-Sundo Shuttle',
            'desc' => 'Free E-Trike pickup from the main highway directly to Nature\'s Touch Garden from 6:00 PM to 10:00 PM!',
            'image' => '/assets/images/uploads/service_free_shuttle.jpg',
            'badge' => 'Free Shuttle',
            'icon' => 'bi-car-front-fill',
            'order' => 3
        ],
        [
            'title' => 'Free Delivery in Bilaran',
            'desc' => 'Craving garden food at home? Free delivery within Bilaran, Nasugbu! Call 0926 668 3360.',
            'image' => '/assets/images/uploads/service_free_delivery.jpg',
            'badge' => 'Free Delivery',
            'icon' => 'bi-truck',
            'order' => 4
        ],
        [
            'title' => 'Loaded Nachos na Pang-Barkada',
            'desc' => 'Loaded with savory beef, rich cheese sauce, and fresh toppings. Perfect for sharing (₱180)!',
            'image' => '/assets/images/uploads/item_nachos_barkada.jpg',
            'badge' => 'Barkada Treats',
            'icon' => 'bi-people-fill',
            'order' => 5
        ],
        [
            'title' => 'Now Open at 10:00 AM Daily',
            'desc' => 'Tambay, mag-Milktea, magkape, at kumain. Open daily from 10:00 AM to 10:00 PM in Nasugbu, Batangas.',
            'image' => '/assets/images/uploads/announcement_opening_hours.jpg',
            'badge' => 'Store Hours',
            'icon' => 'bi-clock-fill',
            'order' => 6
        ]
    ];

    $galStmt = $pdo->prepare("
        INSERT INTO gallery_items (id, title, description, image_url, icon_class, badge_text, sort_order, is_active)
        VALUES (:id, :title, :desc, :image, :icon, :badge, :order, 1)
        ON DUPLICATE KEY UPDATE 
            title = VALUES(title), 
            description = VALUES(description), 
            image_url = VALUES(image_url), 
            icon_class = VALUES(icon_class), 
            badge_text = VALUES(badge_text), 
            sort_order = VALUES(sort_order),
            is_active = 1
    ");

    $slot = 1;
    foreach ($galleryData as $g) {
        $galStmt->execute([
            'id' => $slot,
            'title' => $g['title'],
            'desc' => $g['desc'],
            'image' => $g['image'],
            'icon' => $g['icon'],
            'badge' => $g['badge'],
            'order' => $slot
        ]);
        $slot++;
    }
    echo "Gallery Showcase items successfully updated!\n";

    $pdo->commit();
    echo "\nAll official Facebook menu items and showcase data successfully saved!\n";
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "Error updating menu: " . $e->getMessage() . "\n";
}
