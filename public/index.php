<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
$db = Database::getInstance();

// Get featured menu items
$stmt = $db->query("
    SELECT m.*, c.name as category_name 
    FROM menu_items m 
    JOIN categories c ON m.category_id = c.id 
    WHERE m.is_available = 1 AND m.is_deleted = 0 
    ORDER BY RAND() 
    LIMIT 6
");
$featuredItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch active gallery items
$galleryStmt = $db->query("SELECT * FROM gallery_items WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
$galleryItems = $galleryStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Nature\'s Touch Garden Food & Cafe';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="hero-section">
    <div class="hero-bg-decor"><i class="bi bi-tree"></i></div>
    <div class="container hero-content">
        <!-- Cafe Official Circular Logo Badge -->
        <div class="mb-3">
            <img src="<?= sanitize($basePath) ?>/assets/images/logo.png" alt="Nature's Touch Logo" width="110" height="110" class="hero-logo-img" style="width: 110px !important; height: 110px !important; border-radius: 50% !important; object-fit: cover !important;">
        </div>
        <div class="hero-eyebrow">
            <i class="bi bi-clock-fill"></i> Open Daily 10:00 AM &ndash; 10:00 PM &bull; <i class="bi bi-telephone-fill ms-2"></i> 0926 668 3360
        </div>
        <h1 class="hero-title">Nature's Touch <br><span class="text-accent">Garden Food &amp; Cafe</span></h1>
        <p class="hero-subtitle">Your Cozy Botanical Sanctuary in Nasugbu, Batangas</p>
        <div class="hero-tagline">
            <span>Artisan Coffee</span> &middot; <span>Comfort Food</span> &middot; <span>Night Garden Lights</span>
        </div>
        <div class="d-flex flex-wrap justify-content-center gap-3">
            <a href="<?= sanitize($basePath) ?>/public/menu.php" class="btn btn-hero-primary">
                <i class="bi bi-book-half me-1"></i> View Menu
            </a>
            <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" class="btn btn-hero-fb">
                <i class="bi bi-facebook me-1"></i> Follow Us
            </a>
        </div>
    </div>
    <div class="hero-scroll">
        <i class="bi bi-chevron-double-down"></i>
    </div>
</div>

<div class="about-section">
    <div class="container">
        <div class="section-header text-center mb-5">
            <h2 class="section-title centered">Welcome to Our Garden</h2>
            <p class="section-subtitle">Experience the perfect blend of botanical beauty, cozy evening fairy lights, and comforting food.</p>
        </div>
        <div class="row g-4">
            <div class="col-md-4">
                <div class="feature-card green-accent">
                    <div class="feature-icon-wrap green"><i class="bi bi-stars"></i></div>
                    <h3>Night Garden &amp; Mountain View</h3>
                    <p>Unwind in our serene outdoor seating illuminated by warm fairy lights with the gentle mountain breeze of Nasugbu.</p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="feature-card sage-accent">
                    <div class="feature-icon-wrap sage"><i class="bi bi-fire"></i></div>
                    <h3>Signature Comfort Food</h3>
                    <p>Delight in our fan-favorite &#8369;99 Chicken Fillet on Stick, crispy Ebi Tempura, Loaded Nachos, and golden artisan Croffles.</p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="feature-card amber-accent">
                    <div class="feature-icon-wrap amber"><i class="bi bi-flower2"></i></div>
                    <h3>Plantitas Haven</h3>
                    <p>Browse our beautiful collection of potted houseplants and succulents, perfect for cozy gatherings and photos.</p>
                </div>
            </div>
        </div>
        
        <!-- Complimentary Guest Services: Free Delivery & Free Shuttle -->
        <div class="row g-4 mt-3">
            <div class="col-md-6">
                <div class="p-4 rounded-4 shadow-sm border h-100 bg-white d-flex align-items-center gap-3">
                    <div class="feature-icon-wrap green flex-shrink-0" style="width: 56px; height: 56px; font-size: 1.5rem; display: flex; align-items: center; justify-content: center; background: #e8f5e9; color: #2e7d32; border-radius: 12px;"><i class="bi bi-bicycle"></i></div>
                    <div>
                        <div class="badge bg-success-subtle text-success fw-bold text-uppercase mb-1" style="font-size: 0.72rem; letter-spacing: 0.5px;">Complimentary Ride</div>
                        <h4 class="h5 mb-1 fw-bold">Free Hatid-Sundo E-Trike</h4>
                        <p class="text-muted small mb-0">Hassle-free shuttle ride from the highway directly to our garden cafe daily from <strong>6:00 PM &ndash; 10:00 PM</strong>.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="p-4 rounded-4 shadow-sm border h-100 bg-white d-flex align-items-center gap-3">
                    <div class="feature-icon-wrap sage flex-shrink-0" style="width: 56px; height: 56px; font-size: 1.5rem; display: flex; align-items: center; justify-content: center; background: #f1f8e9; color: #558b2f; border-radius: 12px;"><i class="bi bi-bag-check-fill"></i></div>
                    <div>
                        <div class="badge bg-primary-subtle text-primary fw-bold text-uppercase mb-1" style="font-size: 0.72rem; letter-spacing: 0.5px;">Direct Delivery</div>
                        <h4 class="h5 mb-1 fw-bold">Free Delivery in Bilaran</h4>
                        <p class="text-muted small mb-0">Craving our meals &amp; drinks at home? Free delivery within Brgy. Bilaran! Call/text hotline: <a href="tel:09266683360" class="fw-bold text-decoration-none text-success">0926 668 3360</a>.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="favorites-section">
    <div class="container">
        <div class="section-header text-center">
            <h2 class="section-title centered">Our Garden Favorites</h2>
            <p class="section-subtitle">Crafted fresh for your cozy afternoons and starry nights</p>
        </div>
        <div class="row g-4 mb-5">
            <?php foreach ($featuredItems as $item): ?>
                <?php
                $catLower = strtolower($item['category_name']);
                $imgClass = match($catLower) {
                    'iced & hot coffee drinks', 'milk tea & frappes', 'fruit teas, juices & refreshers' => 'drink',
                    'garden rice meals', 'snack bites & barkada treats' => 'food',
                    'artisan croffles & croissants' => 'sweet',
                    default => 'special'
                };
                $icon = match($catLower) {
                    'iced & hot coffee drinks', 'milk tea & frappes', 'fruit teas, juices & refreshers' => 'bi-cup-hot-fill',
                    'garden rice meals', 'snack bites & barkada treats' => 'bi-egg-fried',
                    'artisan croffles & croissants' => 'bi-cake2-fill',
                    default => 'bi-star-fill'
                };
                ?>
                <div class="col-lg-4 col-md-6">
                    <div class="menu-card">
                        <?php if (!empty($item['image_url'])): ?>
                            <div class="menu-card-img" style="background: url('<?= sanitize($basePath . $item['image_url']) ?>') center/cover no-repeat;">
                                <span class="cat-badge"><?= sanitize($item['category_name']) ?></span>
                            </div>
                        <?php else: ?>
                            <div class="menu-card-img <?= sanitize($imgClass) ?>">
                                <i class="bi <?= sanitize($icon) ?> text-white"></i>
                                <span class="cat-badge"><?= sanitize($item['category_name']) ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="menu-card-body">
                            <h4><?= sanitize($item['name']) ?></h4>
                            <p><?= sanitize(mb_substr((string)$item['description'], 0, 80) . (mb_strlen((string)$item['description']) > 80 ? '...' : '')) ?></p>
                            <div class="menu-price-row">
                                <span class="menu-price">&#8369;<?= number_format((float)$item['price'], 2) ?></span>
                                <?php if ($item['is_available']): ?>
                                    <span class="menu-avail-badge available">Available</span>
                                <?php else: ?>
                                    <span class="menu-avail-badge unavailable">Unavailable</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="text-center">
            <a href="<?= sanitize($basePath) ?>/public/menu.php" class="btn btn-garden px-4 py-2">View Full Menu</a>
        </div>
    </div>
</div>

<div class="gallery-section" id="gallerySection">
    <div class="container">
        <div class="section-header text-center">
            <h2 class="section-title centered">Life at Nature's Touch</h2>
            <p class="section-subtitle">Snapshots of relaxing nights, delicious bites, and botanical wonder</p>
        </div>
        <div class="gallery-grid">
            <?php foreach ($galleryItems as $gItem): ?>
                <?php 
                    $hasPhoto = !empty($gItem['image_url']);
                    $photoSrc = $hasPhoto ? sanitize($basePath . $gItem['image_url']) : '';
                    $titleEsc = htmlspecialchars($gItem['title'], ENT_QUOTES, 'UTF-8');
                    $descEsc = htmlspecialchars($gItem['description'] ?: '', ENT_QUOTES, 'UTF-8');
                    $badgeEsc = htmlspecialchars($gItem['badge_text'] ?: 'Cafe Life', ENT_QUOTES, 'UTF-8');
                ?>
                <div class="gallery-item <?= $hasPhoto ? 'has-custom-photo' : '' ?>" 
                     role="button"
                     tabindex="0"
                     data-gallery-title="<?= $titleEsc ?>"
                     data-gallery-desc="<?= $descEsc ?>"
                     data-gallery-photo="<?= $photoSrc ?>"
                     data-gallery-badge="<?= $badgeEsc ?>"
                     onclick="handleGalleryClick(this)"
                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();handleGalleryClick(this);}">
                    <?php if ($hasPhoto): ?>
                        <img src="<?= $photoSrc ?>" alt="<?= $titleEsc ?>" class="gallery-photo-img">
                        <div class="gallery-item-overlay">
                            <span class="gallery-overlay-badge"><?= $badgeEsc ?></span>
                            <span class="gallery-overlay-title"><?= $titleEsc ?></span>
                            <i class="bi bi-arrows-fullscreen gallery-overlay-icon"></i>
                        </div>
                    <?php else: ?>
                        <div class="gallery-item-content">
                            <i class="bi <?= sanitize($gItem['icon_class'] ?: 'bi-image') ?>"></i>
                            <span><?= $titleEsc ?></span>
                            <?php if (!empty($gItem['badge_text'])): ?>
                                <small class="gallery-tag-pill"><?= $badgeEsc ?></small>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Dynamic Gallery Lightbox Modal -->
<div class="modal fade" id="galleryModal" tabindex="-1" aria-labelledby="galleryModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg overflow-hidden">
      <div class="modal-header bg-nt-primary text-white">
        <h5 class="modal-title fw-bold" id="galleryModalLabel">
            <i class="bi bi-images me-2"></i><span id="lightboxTitle">Nature's Touch Gallery</span>
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-0">
        <!-- Photo display container -->
        <div id="lightboxPhotoContainer" class="bg-dark text-center" style="display: none; max-height: 480px; overflow: hidden;">
            <img id="lightboxImg" src="" alt="Snapshot" class="img-fluid" style="max-height: 480px; width: 100%; object-fit: contain;">
        </div>
        <!-- Gradient fallback when no image uploaded yet -->
        <div id="lightboxFallback" class="text-center py-5 px-4" style="background: linear-gradient(135deg, #1B3817 0%, #2D5A27 100%); color: white;">
            <i class="bi bi-flower1 fs-1 text-nt-secondary mb-2 d-block"></i>
            <h4 class="fw-bold mb-1" id="lightboxFallbackTitle">Life at Nature's Touch</h4>
            <span class="badge bg-light text-dark px-3 py-1 mb-3" id="lightboxBadge">Cafe Life</span>
            <p class="text-white-50 mx-auto" style="max-width: 480px;" id="lightboxFallbackDesc">
                Experience the relaxing atmosphere, fresh mountain air, and heartwarming hospitality in Nasugbu, Batangas.
            </p>
        </div>
        <!-- Caption bar -->
        <div class="p-3 bg-white border-top d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
            <div>
                <span class="badge bg-light text-nt-primary border mb-1" id="lightboxFooterBadge">Cafe Life</span>
                <p class="text-muted small mb-0" id="lightboxDesc">Visit our official page for more updates.</p>
            </div>
            <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" class="btn btn-hero-fb btn-sm text-nowrap">
                <i class="bi bi-facebook me-1"></i> See on Facebook
            </a>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
function handleGalleryClick(el) {
    if (!el) return;
    openGalleryLightbox(
        el.dataset.galleryTitle || '',
        el.dataset.galleryDesc || '',
        el.dataset.galleryPhoto || '',
        el.dataset.galleryBadge || 'Cafe Life'
    );
}

function openGalleryLightbox(title, desc, photoUrl, badge) {
    document.getElementById('lightboxTitle').textContent = title;
    document.getElementById('lightboxFooterBadge').textContent = badge;
    document.getElementById('lightboxDesc').textContent = desc || 'Captured at Nature\'s Touch Garden Food & Cafe, Nasugbu.';
    
    const photoContainer = document.getElementById('lightboxPhotoContainer');
    const photoImg = document.getElementById('lightboxImg');
    const fallback = document.getElementById('lightboxFallback');
    
    if (photoUrl) {
        photoImg.src = photoUrl;
        photoContainer.style.display = 'block';
        fallback.style.display = 'none';
    } else {
        photoContainer.style.display = 'none';
        fallback.style.display = 'block';
        document.getElementById('lightboxFallbackTitle').textContent = title;
        document.getElementById('lightboxBadge').textContent = badge;
        document.getElementById('lightboxFallbackDesc').textContent = desc || 'Experience the relaxing atmosphere, fresh mountain air, and heartwarming hospitality in Nasugbu, Batangas.';
    }
    
    bootstrap.Modal.getOrCreateInstance(document.getElementById('galleryModal')).show();
}
</script>

<div class="contact-section">
    <div class="container">
        <div class="row align-items-center g-4">
            <div class="col-lg-6">
                <div class="contact-map">
                    <iframe src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d3079.022506469709!2d120.6837658!3d14.0551813!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x33bd97a090c1b8b3%3A0xf9c5a65f7165bf02!2sNature%27s%20Touch%20Garden!5e0!3m2!1sen!2sph!4v1" width="100%" height="420" allowfullscreen="" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="contact-card">
                    <h3 class="font-heading mb-4">Visit Our Garden Cafe</h3>
                    
                    <div class="contact-info-item">
                        <div class="contact-icon"><i class="bi bi-geo-alt-fill"></i></div>
                        <div>
                            <h6>Find Us</h6>
                            <p>Camalig St., Sitio Camatchilihan, Brgy. Bilaran, Nasugbu, Batangas, Philippines</p>
                            <a href="https://maps.app.goo.gl/jH3Pdoeqf9HLFVG47" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-light mt-2">
                                <i class="bi bi-pin-map-fill me-1"></i> Open in Google Maps
                            </a>
                        </div>
                    </div>

                    <div class="contact-info-item">
                        <div class="contact-icon"><i class="bi bi-clock-fill"></i></div>
                        <div>
                            <h6>Opening Hours</h6>
                            <p>Open Daily: 10:00 AM &ndash; 10:00 PM</p>
                            <small class="d-block mt-1 opacity-75">Serving lunch, afternoon coffee, snacks &amp; evening garden dining</small>
                        </div>
                    </div>

                    <div class="contact-info-item">
                        <div class="contact-icon"><i class="bi bi-telephone-fill"></i></div>
                        <div>
                            <h6>Delivery &amp; Customer Hotline</h6>
                            <p class="mb-1"><a href="tel:09266683360" class="text-white fw-bold text-decoration-none fs-5"><i class="bi bi-phone me-1"></i>0926 668 3360</a></p>
                            <small class="d-block opacity-75">Free delivery in Brgy. Bilaran &bull; Free Hatid-Sundo Shuttle (6 PM &ndash; 10 PM)</small>
                        </div>
                    </div>
                    
                    <div class="contact-info-item">
                        <div class="contact-icon"><i class="bi bi-facebook"></i></div>
                        <div>
                            <h6>Follow on Facebook</h6>
                            <p class="mb-2">Connect with us for daily specials, menu updates and reservations:</p>
                            <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-light mt-1">
                                <i class="bi bi-facebook me-1"></i> Nature Touch Garden on FB
                            </a>
                        </div>
                    </div>
                    
                    <hr class="border-white opacity-25 my-4">
                    
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="small opacity-75">Follow our journey:</span>
                        <div class="social-links d-flex gap-2">
                            <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" title="Facebook Page"><i class="bi bi-facebook"></i></a>
                            <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" title="Messenger"><i class="bi bi-messenger"></i></a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
