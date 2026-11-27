<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
$db = Database::getInstance();

// Fetch categories
$catStmt = $db->query("SELECT * FROM categories ORDER BY sort_order, name");
$categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch all available menu items
$menuStmt = $db->query("
    SELECT m.*, c.name as category_name 
    FROM menu_items m 
    JOIN categories c ON m.category_id = c.id 
    WHERE m.is_deleted = 0 
    ORDER BY c.sort_order, m.name
");
$menuItems = $menuStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Our Menu - Nature\'s Touch';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<style>
.menu-banner {
    background: linear-gradient(rgba(27, 56, 23, 0.8), rgba(45, 90, 39, 0.8)), url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100" opacity="0.1"><circle cx="50" cy="50" r="40" fill="white"/></svg>');
    color: white;
    padding: 60px 0;
    text-align: center;
    margin-bottom: 40px;
}
.menu-banner h1 {
    font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    font-weight: 700;
    font-size: 3rem;
}
.filter-btn {
    border-radius: 20px;
    padding: 8px 20px;
    margin: 0 5px 10px;
    border: 1px solid var(--nt-secondary);
    background-color: transparent;
    color: var(--nt-slate);
    transition: all 0.3s;
}
.filter-btn.active, .filter-btn:hover {
    background-color: var(--nt-primary);
    color: white;
    border-color: var(--nt-primary);
}
.search-container {
    max-width: 400px;
    margin: 0 auto 30px;
}
.menu-card {
    background: var(--nt-white);
    border-radius: 12px;
    box-shadow: 0 4px 6px rgba(0,0,0,0.05);
    overflow: hidden;
    height: 100%;
    border: 1px solid var(--nt-border);
    transition: transform 0.3s ease;
}
.menu-card:hover {
    transform: translateY(-5px);
}
.menu-card-img {
    height: 180px;
    background: linear-gradient(135deg, #87A96B 0%, #2D5A27 100%);
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 2.5rem;
}
</style>

<div class="menu-banner">
    <div class="container">
        <i class="bi bi-flower2" style="font-size: 2.5rem;"></i>
        <h1>Our Garden Menu</h1>
        <p class="lead mb-2">Freshly prepared with nature's finest ingredients &bull; Open Daily 10:00 AM &ndash; 10:00 PM</p>
        <div class="d-inline-flex flex-wrap align-items-center justify-content-center gap-2 bg-white bg-opacity-25 px-3 py-1 rounded-pill small mt-2">
            <span class="text-white"><i class="bi bi-bicycle me-1 text-warning"></i> Free Hatid-Sundo Shuttle (6 PM&ndash;10 PM)</span>
            <span class="text-white-50">&bull;</span>
            <span class="text-white"><i class="bi bi-truck me-1 text-warning"></i> Free Delivery (Bilaran): <a href="tel:09266683360" class="text-white fw-bold text-decoration-none">0926 668 3360</a></span>
        </div>
    </div>
</div>

<div class="container mb-5">
    <!-- Filter Bar -->
    <div class="row mb-4">
        <div class="col-12 mb-3">
            <div class="menu-filter-scroll-wrap">
                <div class="menu-filter-container">
                    <button class="filter-btn active" data-category="all">All</button>
                    <?php foreach ($categories as $cat): ?>
                        <button class="filter-btn" data-category="<?= sanitize($cat['name']) ?>"><?= sanitize($cat['name']) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="col-12">
            <div class="search-container position-relative">
                <i class="bi bi-search position-absolute" style="top: 10px; left: 15px; color: var(--nt-secondary);"></i>
                <input type="text" id="searchInput" class="form-control" style="padding-left: 40px; border-radius: 20px; border-color: var(--nt-secondary);" placeholder="Search menu items...">
            </div>
        </div>
    </div>

    <!-- Menu Grid -->
    <div class="row g-4" id="menuContainer">
        <?php if (empty($menuItems)): ?>
            <div class="col-12 text-center text-muted py-5">
                <i class="bi bi-inbox fs-1"></i>
                <p>No menu items available at the moment.</p>
            </div>
        <?php else: ?>
            <?php foreach ($menuItems as $item): ?>
                <div class="col-lg-3 col-md-4 col-sm-6 menu-item-wrapper" data-category="<?= sanitize($item['category_name']) ?>" data-name="<?= sanitize(strtolower($item['name'])) ?>">
                    <div class="menu-card d-flex flex-column h-100 shadow-sm border-0">
                        <?php if (!empty($item['image_url'])): ?>
                            <div class="menu-card-img-wrap" style="height: 180px; overflow: hidden; border-top-left-radius: 12px; border-top-right-radius: 12px;">
                                <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="<?= sanitize($item['name']) ?>" style="width: 100%; height: 100%; object-fit: cover;">
                            </div>
                        <?php else: ?>
                            <div class="menu-card-img">
                                <i class="bi bi-cup-hot"></i>
                            </div>
                        <?php endif; ?>
                        <div class="p-3 flex-grow-1 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <span class="badge" style="background-color: var(--nt-secondary);"><?= sanitize($item['category_name']) ?></span>
                                <?php if ($item['is_available']): ?>
                                    <span class="badge bg-success badge-available">Available</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary badge-unavailable">Unavailable</span>
                                <?php endif; ?>
                            </div>
                            <h5 class="mb-1" style="color: var(--nt-slate);"><?= sanitize($item['name']) ?></h5>
                            <p class="text-muted small mb-3 flex-grow-1"><?= sanitize((string)$item['description']) ?></p>
                            <h5 class="mb-0 mt-auto" style="color: var(--nt-primary); font-weight: bold;">&#8369;<?= number_format((float)$item['price'], 2) ?></h5>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div id="noResults" class="col-12 text-center py-5" style="display: none;">
                <i class="bi bi-search fs-1 text-muted d-block mb-3"></i>
                <h4 class="text-muted fw-bold">No matching items found</h4>
                <p class="text-muted">We couldn't find any dishes or drinks matching your filter criteria.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php ob_start(); ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const filterBtns = document.querySelectorAll('.filter-btn');
    const searchInput = document.getElementById('searchInput');
    const menuItems = document.querySelectorAll('.menu-item-wrapper');
    
    let currentCategory = 'all';
    let currentSearch = '';

    function filterMenu() {
        let visibleCount = 0;
        menuItems.forEach(item => {
            const itemCat = item.getAttribute('data-category');
            const itemName = item.getAttribute('data-name');
            
            const matchCategory = (currentCategory === 'all' || itemCat === currentCategory);
            const matchSearch = (currentSearch === '' || itemName.includes(currentSearch));
            
            if (matchCategory && matchSearch) {
                item.style.display = '';
                // slight fade in effect
                item.style.opacity = '1';
                visibleCount++;
            } else {
                item.style.display = 'none';
                item.style.opacity = '0';
            }
        });

        const noResults = document.getElementById('noResults');
        if (noResults) {
            noResults.style.display = (visibleCount === 0 && menuItems.length > 0) ? 'block' : 'none';
        }
    }

    filterBtns.forEach(btn => {
        btn.addEventListener('click', function() {
            filterBtns.forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            currentCategory = this.getAttribute('data-category');
            filterMenu();
        });
    });

    searchInput.addEventListener('input', function() {
        currentSearch = this.value.toLowerCase().trim();
        filterMenu();
    });
});
</script>
<?php 
$extraScripts = ob_get_clean();
require_once __DIR__ . '/../includes/footer.php'; 
?>
