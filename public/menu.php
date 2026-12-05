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
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<section class="menu-banner">
    <div class="hero-fireflies" aria-hidden="true">
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
    </div>
    <div class="container position-relative" style="z-index: 2;">
        <div class="hero-motto hero-anim-1 mb-2"><i class="bi bi-flower2 me-1"></i> Sip Happy, Live Fresh</div>
        <h1 class="hero-anim-2 mb-2">Our Garden Menu</h1>
        <p class="lead menu-banner-sub hero-anim-3 mb-3" style="color: rgba(247, 244, 236, 0.88); font-size: 1.02rem;">
            Freshly prepared with nature's finest ingredients &bull; Open Daily 10:00&nbsp;AM &ndash; 10:00&nbsp;PM
        </p>
        <div class="menu-banner-perks hero-anim-4">
            <span><i class="bi bi-bicycle me-1 text-nt-gold"></i> Free Hatid-Sundo Shuttle (6&nbsp;PM&ndash;10&nbsp;PM)</span>
            <span class="opacity-50 d-none d-sm-inline">&bull;</span>
            <span><i class="bi bi-truck me-1 text-nt-gold"></i> Free Delivery (Bilaran): <a href="tel:09266683360" class="text-white fw-bold text-decoration-none tabular-nums">0926&nbsp;668&nbsp;3360</a></span>
        </div>
    </div>
</section>

<div class="container mb-5">
    <!-- Elevated Filter & Search Toolbar -->
    <div class="menu-toolbar-card hero-anim-3 mb-4">
        <div class="menu-filter-scroll-wrap">
            <div class="menu-filter-container" role="tablist" aria-label="Menu Categories">
                <button type="button" class="filter-btn active" data-category="all">All</button>
                <?php foreach ($categories as $cat): ?>
                    <button type="button" class="filter-btn" data-category="<?= sanitize($cat['name']) ?>"><?= sanitize($cat['name']) ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="d-flex flex-column flex-sm-row align-items-center justify-content-center gap-2 mt-3 pt-2 border-top" style="border-color: var(--nt-border-subtle) !important;">
            <div class="menu-search-wrap w-100 m-0">
                <i class="bi bi-search" aria-hidden="true"></i>
                <label for="searchInput" class="visually-hidden">Search menu items</label>
                <input type="text" id="searchInput" class="form-control" placeholder="Search coffee, meals, croffles...">
            </div>
            <span class="badge nt-badge-sage rounded-pill px-3 py-2 text-nowrap tabular-nums" id="menuVisibleCount">
                <?= count($menuItems) ?> item<?= count($menuItems) === 1 ? '' : 's' ?>
            </span>
        </div>
    </div>

    <!-- Menu Grid (Compact single-col rows on narrow phones, 2-col sm, 3-col tablet, 4-col desktop) -->
    <div class="row g-2 g-sm-3 g-md-4" id="menuContainer">
        <?php if (empty($menuItems)): ?>
            <div class="col-12 text-center text-nt-muted py-5">
                <div class="pos-empty-icon mb-3"><i class="bi bi-inbox"></i></div>
                <h4 class="font-heading text-nt-dark">No menu items available</h4>
                <p class="mb-0">Please check back shortly for our freshly prepared selections.</p>
            </div>
        <?php else: ?>
            <?php $itemIdx = 0; foreach ($menuItems as $item): $itemIdx++; ?>
                <?php
                $itemId = (int)$item['id'];
                $itemVariants = $variantsByItem[$itemId] ?? [];
                $hasVariants = !empty($itemVariants);
                $displayName = $hasVariants
                    ? trim((string)preg_replace('/\s*\((Regular|Medium|Large|B1T1)\)\s*$/i', '', (string)$item['name']))
                    : (string)$item['name'];
                $displayDesc = (string)($item['description'] ?? '');
                if ($hasVariants) {
                    $displayDesc = trim((string)preg_replace('/\s*\([^)]*Regular[^)]*\)\s*$/i', '', $displayDesc));
                }

                $priceLabel = '&#8369;' . number_format((float)$item['price'], 2);
                if ($hasVariants) {
                    $vPrices = array_map(static fn($v) => (float)$v['price'], $itemVariants);
                    $minP = min($vPrices);
                    $maxP = max($vPrices);
                    $priceLabel = $minP === $maxP
                        ? ('&#8369;' . number_format($minP, 2))
                        : ('&#8369;' . number_format($minP, 0) . ' &ndash; &#8369;' . number_format($maxP, 0));
                }

                $catLower = strtolower((string)$item['category_name']);
                $imgClass = match($catLower) {
                    'iced & hot coffee drinks', 'milk tea & frappes', 'fruit teas, juices & refreshers' => 'drink',
                    'garden rice meals', 'snack bites & barkada treats' => 'food',
                    'artisan croffles & croissants' => 'sweet',
                    default => 'special'
                };
                $icon = match($catLower) {
                    'iced & hot coffee drinks' => 'bi-cup-hot-fill',
                    'milk tea & frappes', 'fruit teas, juices & refreshers' => 'bi-cup-straw',
                    'garden rice meals' => 'bi-fire',
                    'snack bites & barkada treats' => 'bi-basket2-fill',
                    'artisan croffles & croissants' => 'bi-cake2-fill',
                    default => 'bi-stars'
                };
                $revealDelay = 'nt-delay-' . ((($itemIdx - 1) % 4) + 1);
                $searchHaystack = strtolower(trim($item['name'] . ' ' . $displayName . ' ' . $item['category_name'] . ' ' . $displayDesc));
                ?>
                <div class="col-12 col-sm-6 col-md-4 col-lg-3 menu-item-wrapper nt-reveal <?= $revealDelay ?>"
                     data-category="<?= sanitize((string)$item['category_name']) ?>"
                     data-name="<?= sanitize(strtolower((string)$item['name'])) ?>"
                     data-search="<?= sanitize($searchHaystack) ?>">
                    <article class="menu-card">
                        <?php if (!empty($item['image_url'])): ?>
                            <div class="menu-card-media">
                                <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="<?= sanitize($displayName) ?>" loading="lazy" decoding="async">
                                <span class="cat-badge"><?= sanitize((string)$item['category_name']) ?></span>
                            </div>
                        <?php else: ?>
                            <div class="menu-card-media <?= sanitize($imgClass) ?>">
                                <i class="bi <?= sanitize($icon) ?> menu-fallback-icon" aria-hidden="true"></i>
                                <span class="cat-badge"><?= sanitize((string)$item['category_name']) ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="menu-card-body">
                            <span class="menu-mobile-cat d-sm-none"><?= sanitize((string)$item['category_name']) ?></span>
                            <h4 class="menu-item-title"><?= sanitize($displayName) ?></h4>
                            <?php if ($displayDesc !== ''): ?>
                                <p class="text-truncate-2"><?= sanitize($displayDesc) ?></p>
                            <?php endif; ?>
                            <?php if ($hasVariants): ?>
                                <div class="menu-size-strip" aria-label="Available sizes and prices">
                                    <?php foreach ($itemVariants as $v): ?>
                                        <span class="menu-size-pill">
                                            <?= sanitize((string)$v['size_label']) ?> <strong>&#8369;<?= number_format((float)$v['price'], 0) ?></strong>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <div class="menu-price-row">
                                <span class="menu-price"><?= $priceLabel ?></span>
                                <?php if ($item['is_available']): ?>
                                    <span class="menu-avail-badge available"><span class="avail-dot" aria-hidden="true"></span>Available</span>
                                <?php else: ?>
                                    <span class="menu-avail-badge unavailable">Unavailable</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                </div>
            <?php endforeach; ?>
            <div id="noResults" class="col-12 text-center py-5" style="display: none;">
                <div class="pos-empty-icon mb-3"><i class="bi bi-search"></i></div>
                <h4 class="font-heading text-nt-dark fw-bold mb-1">No matching items found</h4>
                <p class="text-nt-muted mb-3">We couldn't find any dishes or drinks matching your filter criteria.</p>
                <button type="button" class="btn btn-outline-garden-dark btn-sm" id="resetMenuFilterBtn">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Show All Items
                </button>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php ob_start(); ?>
<script>
(function() {
    function initPublicMenuFilter() {
        const filterBtns = document.querySelectorAll('.filter-btn');
        const searchInput = document.getElementById('searchInput');
        const menuItems = document.querySelectorAll('.menu-item-wrapper');
        const countBadge = document.getElementById('menuVisibleCount');
        const resetBtn = document.getElementById('resetMenuFilterBtn');

        let currentCategory = 'all';
        let currentSearch = '';

        function updateUrlState() {
            if (typeof history === 'undefined' || typeof history.replaceState !== 'function') return;
            try {
                const url = new URL(window.location.href);
                if (currentSearch !== '') {
                    url.searchParams.set('q', searchInput ? searchInput.value.trim() : currentSearch);
                } else {
                    url.searchParams.delete('q');
                }
                if (currentCategory && currentCategory !== 'all') {
                    url.searchParams.set('category', currentCategory);
                } else {
                    url.searchParams.delete('category');
                }
                history.replaceState(null, '', url.toString());
            } catch (e) {}
        }

        function filterMenu(animate) {
            let visibleCount = 0;
            menuItems.forEach(item => {
                const itemCat = item.getAttribute('data-category') || '';
                const itemSearch = item.getAttribute('data-search') || item.getAttribute('data-name') || '';

                const matchCategory = (currentCategory === 'all' || itemCat === currentCategory);
                const matchSearch = (currentSearch === '' || itemSearch.includes(currentSearch));

                if (matchCategory && matchSearch) {
                    item.style.display = '';
                    item.style.opacity = '1';
                    item.classList.add('is-visible');
                    if (animate) {
                        item.classList.remove('nt-filter-pop');
                        item.style.animationDelay = Math.min(visibleCount, 12) * 28 + 'ms';
                        void item.offsetWidth;
                        item.classList.add('nt-filter-pop');
                    }
                    visibleCount++;
                } else {
                    item.style.display = 'none';
                    item.style.opacity = '0';
                    item.classList.remove('nt-filter-pop');
                }
            });

            if (countBadge) {
                countBadge.textContent = `${visibleCount} item${visibleCount === 1 ? '' : 's'}`;
                if (animate) {
                    countBadge.classList.remove('badge-bounce');
                    void countBadge.offsetWidth;
                    countBadge.classList.add('badge-bounce');
                }
            }

            const noResults = document.getElementById('noResults');
            if (noResults) {
                noResults.style.display = (visibleCount === 0 && menuItems.length > 0) ? 'block' : 'none';
            }
        }

        function syncFromDomAndUrl() {
            const params = new URLSearchParams(window.location.search);
            const urlQ = params.get('q');
            const urlCat = params.get('category');

            if (searchInput) {
                if (searchInput.value.trim() === '' && urlQ) {
                    searchInput.value = urlQ;
                }
                currentSearch = searchInput.value.toLowerCase().trim();
            } else if (urlQ) {
                currentSearch = urlQ.toLowerCase().trim();
            } else {
                currentSearch = '';
            }

            if (urlCat) {
                let matched = false;
                filterBtns.forEach(b => {
                    const isMatch = b.getAttribute('data-category') === urlCat;
                    if (isMatch) matched = true;
                    b.classList.toggle('active', isMatch);
                });
                currentCategory = matched ? urlCat : 'all';
                if (!matched) {
                    filterBtns.forEach(b => b.classList.toggle('active', b.getAttribute('data-category') === 'all'));
                }
            } else {
                const activeBtn = document.querySelector('.filter-btn.active');
                currentCategory = activeBtn ? (activeBtn.getAttribute('data-category') || 'all') : 'all';
            }

            if (currentSearch !== '' || currentCategory !== 'all') {
                filterMenu(false);
            } else {
                // Ensure visible count and visibility match clean initial state
                filterMenu(false);
            }
        }

        filterBtns.forEach(btn => {
            btn.addEventListener('click', function() {
                filterBtns.forEach(b => b.classList.remove('active'));
                this.classList.add('active');
                currentCategory = this.getAttribute('data-category') || 'all';
                updateUrlState();
                filterMenu(true);
            });
        });

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                currentSearch = this.value.toLowerCase().trim();
                updateUrlState();
                filterMenu(false);
            });
            searchInput.addEventListener('search', function() {
                currentSearch = this.value.toLowerCase().trim();
                updateUrlState();
                filterMenu(false);
            });
        }

        if (resetBtn) {
            resetBtn.addEventListener('click', function() {
                currentCategory = 'all';
                currentSearch = '';
                if (searchInput) searchInput.value = '';
                filterBtns.forEach(b => b.classList.toggle('active', b.getAttribute('data-category') === 'all'));
                updateUrlState();
                filterMenu(true);
            });
        }

        // Sync immediately, after browser form-state restoration, and on BFCache pageshow
        syncFromDomAndUrl();
        setTimeout(syncFromDomAndUrl, 0);
        window.addEventListener('pageshow', () => {
            syncFromDomAndUrl();
            setTimeout(syncFromDomAndUrl, 0);
        });
        window.addEventListener('popstate', syncFromDomAndUrl);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPublicMenuFilter);
    } else {
        initPublicMenuFilter();
    }
})();
</script>
<?php
$extraScripts = ob_get_clean();
require_once __DIR__ . '/../includes/footer.php';
?>
