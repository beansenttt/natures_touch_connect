<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';
require_once __DIR__ . '/../config/inventory.php';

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
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<!-- 1. CINEMATIC FULL-BLEED MINIMAL HERO (Authentic Sunset Garden Photo + Ambient Fairy Lights) -->
<section class="hero-section">
    <div class="hero-bg-photo" style="background-image: url('<?= sanitize($basePath) ?>/assets/images/cafe/fb_sunset_garden.jpg');" aria-hidden="true"></div>
    <div class="hero-scrim" aria-hidden="true"></div>

    <!-- Ambient Floating Night Garden Fairy Lights -->
    <div class="hero-fireflies" aria-hidden="true">
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
        <span class="hero-firefly"></span>
    </div>

    <div class="container hero-content">
        <div class="row align-items-center gy-4 gy-lg-5">
            <div class="col-lg-7">
                <div class="hero-crest-row hero-anim-1">
                    <img src="<?= sanitize(getLogoUrl()) ?>" alt="Nature's Touch Garden Food &amp; Cafe Crest" width="76" height="76" class="hero-logo-img nt-logo-hero">
                    <div>
                        <div class="hero-motto mb-1">&ldquo;Sip Happy, Live Fresh&rdquo;</div>
                        <div class="hero-eyebrow tabular-nums">
                            <span><i class="bi bi-clock-fill text-nt-gold me-1"></i>Open Daily 10:00&nbsp;AM &ndash; 10:00&nbsp;PM</span>
                            <span class="opacity-50 d-none d-sm-inline">&bull;</span>
                            <span><i class="bi bi-geo-alt-fill text-nt-gold me-1"></i>Nasugbu, Batangas</span>
                        </div>
                    </div>
                </div>

                <h1 class="hero-title hero-anim-2">Nature's Touch<br><span class="text-accent">Garden Food &amp; Cafe</span></h1>
                <p class="hero-subtitle hero-anim-3">
                    A quiet botanical sanctuary in Brgy. Bilaran &mdash; handcrafted coffee, comforting plates, and golden sunset mountain views under warm fairy lights.
                </p>
                <div class="hero-cta-row d-flex flex-wrap justify-content-center justify-content-lg-start gap-2 gap-sm-3 hero-anim-3">
                    <a href="<?= sanitize($basePath) ?>/public/menu.php" class="btn btn-hero-primary">
                        <i class="bi bi-book-half me-2"></i>Explore Menu
                    </a>
                    <a href="#visitSection" class="btn btn-hero-fb">
                        <i class="bi bi-geo-alt me-2"></i>Visit the Garden
                    </a>
                </div>
                <div class="hero-tagline hero-anim-4">
                    <span>Artisan Coffee</span> &middot; <span>Comfort Food</span> &middot; <span>Night Garden Lights</span>
                </div>

                <!-- Live IoT Garden Climate Pill (ESP32 + DHT22) -->
                <div class="hero-climate-pill hero-anim-4 mt-3" id="heroClimatePill" role="status" aria-live="polite">
                    <span class="climate-live-dot <?= $iotClimate['online'] ? 'is-online' : 'is-standby' ?>" id="heroClimateDot" aria-hidden="true"></span>
                    <span class="climate-label">Garden Climate</span>
                    <span class="climate-sep" aria-hidden="true">&bull;</span>
                    <?php if ($iotClimate['has_reading']): ?>
                        <span class="climate-metric font-monospace tabular-nums" id="heroClimateTemp"><i class="bi bi-thermometer-half text-nt-gold me-1"></i><?= number_format((float)$iotClimate['temperature_c'], 1) ?>&deg;C</span>
                        <span class="climate-sep" aria-hidden="true">&middot;</span>
                        <span class="climate-metric font-monospace tabular-nums" id="heroClimateHum"><i class="bi bi-droplet-half text-nt-gold me-1"></i><?= number_format((float)$iotClimate['humidity_pct'], 0) ?>%</span>
                        <span class="climate-feel d-none d-sm-inline-flex" id="heroClimateFeel"><?= sanitize((string)$iotClimate['comfort']['label']) ?></span>
                    <?php else: ?>
                        <span class="climate-metric font-monospace tabular-nums" id="heroClimateTemp"><i class="bi bi-thermometer-half text-nt-gold me-1"></i>--.-&deg;C</span>
                        <span class="climate-sep" aria-hidden="true">&middot;</span>
                        <span class="climate-metric font-monospace tabular-nums" id="heroClimateHum"><i class="bi bi-droplet-half text-nt-gold me-1"></i>--%</span>
                        <span class="climate-feel d-none d-sm-inline-flex" id="heroClimateFeel">Sensor Standby</span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Minimal Floating Glass Showcase (Real Backlit Cafe Counter Photo) -->
            <div class="col-lg-5 d-none d-md-block">
                <div class="hero-spotlight-card hero-anim-photo-2">
                    <div class="hero-spotlight-media">
                        <img src="<?= sanitize($basePath) ?>/assets/images/cafe/fb_iced_drinks_bar.jpg" alt="Handcrafted iced drinks at the backlit Nature's Touch Garden Cafe counter" loading="eager" decoding="async">
                    </div>
                    <div class="hero-spotlight-caption">
                        <div>
                            <div class="small fw-bold text-white">Crafted Fresh Daily</div>
                            <div class="small" style="color: rgba(250, 246, 238, 0.72);">Free Hatid-Sundo &bull; 6&ndash;10&nbsp;PM</div>
                        </div>
                        <a href="<?= sanitize($basePath) ?>/public/menu.php" class="btn btn-sm rounded-pill px-3 fw-semibold" style="background: rgba(235, 195, 126, 0.2); color: #FCE9C8; border: 1px solid rgba(235, 195, 126, 0.45);">
                            Menu <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="hero-scroll" aria-hidden="true">
        <i class="bi bi-chevron-down"></i>
    </div>
</section>

<!-- 2. KINETIC BOTANICAL MARQUEE RIBBON -->
<div class="nt-marquee-bar" aria-label="Cafe Highlights">
    <div class="nt-marquee-track">
        <?php for ($m = 0; $m < 2; $m++): ?>
            <span class="nt-marquee-item"><span class="nt-marquee-dot"></span>Open Daily 10:00 AM &ndash; 10:00 PM</span>
            <span class="nt-marquee-item"><span class="nt-marquee-dot"></span>Artisan Coffee &amp; Frappes</span>
            <span class="nt-marquee-item"><span class="nt-marquee-dot"></span>&#8369;99 Signature Rice Meals</span>
            <span class="nt-marquee-item"><span class="nt-marquee-dot"></span>Free Hatid-Sundo Shuttle (6&ndash;10 PM)</span>
            <span class="nt-marquee-item"><span class="nt-marquee-dot"></span>Free Delivery in Brgy. Bilaran</span>
            <span class="nt-marquee-item"><span class="nt-marquee-dot"></span>Plantitas Greenhouse Haven</span>
            <span class="nt-marquee-item"><span class="nt-marquee-dot"></span>Sunset &amp; Night Garden Lights</span>
        <?php endfor; ?>
    </div>
</div>

<!-- 3. EDITORIAL EXPERIENCE STORY (Real Face-Free Cafe Photos) -->
<section class="about-section">
    <div class="container">
        <div class="section-header text-center mb-5 nt-reveal">
            <span class="section-kicker">The Experience</span>
            <h2 class="section-title centered">Welcome to Our Garden</h2>
            <p class="section-subtitle">Slow afternoons, warm evening string lights, thriving houseplants, and comforting food crafted fresh in Nasugbu.</p>
        </div>

        <div class="row g-4">
            <div class="col-md-6 col-lg-4 nt-reveal nt-delay-1">
                <article class="story-card">
                    <div class="story-card-media">
                        <img src="<?= sanitize($basePath) ?>/assets/images/cafe/fb_sunset_chairs.jpg" alt="Sunset over the hills with camp chairs and hanging fairy lights at Nature's Touch" loading="lazy" decoding="async">
                    </div>
                    <div class="story-card-body">
                        <span class="story-card-tag">Golden Hour &amp; Evenings</span>
                        <h3>Night Garden &amp; Mountain View</h3>
                        <p>Unwind outdoors beneath warm fairy lights as the mountain breeze sweeps across Bilaran at dusk.</p>
                    </div>
                </article>
            </div>
            <div class="col-md-6 col-lg-4 nt-reveal nt-delay-2">
                <article class="story-card">
                    <div class="story-card-media">
                        <img src="<?= sanitize($basePath) ?>/assets/images/hero_artisan_table.jpg" alt="Golden croffles, iced matcha latte, and iced caramel coffee on rustic wood" loading="lazy" decoding="async">
                    </div>
                    <div class="story-card-body">
                        <span class="story-card-tag">Kitchen &amp; Brew Bar</span>
                        <h3>Signature Comfort Food</h3>
                        <p>Delight in our fan-favorite &#8369;99 Chicken Fillet on Stick, crispy Ebi Tempura, Loaded Nachos, and golden artisan Croffles.</p>
                    </div>
                </article>
            </div>
            <div class="col-md-12 col-lg-4 nt-reveal nt-delay-3">
                <article class="story-card">
                    <div class="story-card-media">
                        <img src="<?= sanitize($basePath) ?>/assets/images/cafe/fb_plantitas_haven.jpg" alt="Lush potted tropical plants and succulents inside the Nature's Touch greenhouse" loading="lazy" decoding="async">
                    </div>
                    <div class="story-card-body">
                        <span class="story-card-tag">Botanical Greenhouse</span>
                        <h3>Plantitas Haven</h3>
                        <p>Browse our thriving collection of potted aroids, monsteras, and succulents tucked inside our garden greenhouse.</p>
                    </div>
                </article>
            </div>
        </div>

        <!-- Minimal Hairline Hospitality Perks Strip -->
        <div class="perks-minimal-strip mt-4 nt-reveal nt-delay-2">
            <div class="row g-4 align-items-center">
                <div class="col-md-6">
                    <div class="perk-minimal-item">
                        <div class="perk-minimal-icon shuttle"><i class="bi bi-bicycle"></i></div>
                        <div>
                            <div class="small fw-bold text-nt-primary text-uppercase letter-spacing-1" style="font-size: 0.68rem;">Complimentary Ride</div>
                            <h4 class="font-heading h6 fw-bold text-nt-dark mb-1">Free Hatid-Sundo E-Trike</h4>
                            <p class="text-nt-muted small mb-0">Direct ride from the highway to our garden cafe daily, <strong class="text-nt-dark">6:00&nbsp;PM &ndash; 10:00&nbsp;PM</strong>.</p>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 border-md-start">
                    <div class="perk-minimal-item">
                        <div class="perk-minimal-icon delivery"><i class="bi bi-bag-check-fill"></i></div>
                        <div>
                            <div class="small fw-bold text-nt-wood text-uppercase letter-spacing-1" style="font-size: 0.68rem;">Direct Delivery</div>
                            <h4 class="font-heading h6 fw-bold text-nt-dark mb-1">Free Delivery in Brgy. Bilaran</h4>
                            <p class="text-nt-muted small mb-0">Order meals &amp; drinks straight to your door. Call/text <a href="tel:09266683360" class="fw-bold text-decoration-none text-nt-primary tabular-nums">0926&nbsp;668&nbsp;3360</a>.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- 4. CURATED GARDEN FAVORITES -->
<section class="favorites-section">
    <div class="container">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end mb-5 gap-3 nt-reveal">
            <div>
                <span class="section-kicker">Freshly Prepared</span>
                <h2 class="section-title mb-2">Our Garden Favorites</h2>
                <p class="text-nt-muted mb-0" style="max-width: 500px;">Crafted fresh for your cozy afternoons and starry nights.</p>
            </div>
            <a href="<?= sanitize($basePath) ?>/public/menu.php" class="btn btn-outline-garden-dark rounded-pill px-4 align-self-start align-self-md-end">
                View Full Menu <i class="bi bi-arrow-right ms-1"></i>
            </a>
        </div>

        <div class="row g-4">
            <?php $favIdx = 0; foreach ($featuredItems as $item): $favIdx++; ?>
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
                $delayClass = 'nt-delay-' . min($favIdx, 6);
                ?>
                <div class="col-lg-4 col-md-6 nt-reveal-scale <?= $delayClass ?>">
                    <article class="menu-card">
                        <?php if (!empty($item['image_url'])): ?>
                            <div class="menu-card-media">
                                <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="<?= sanitize($item['name']) ?>" loading="lazy" decoding="async">
                                <span class="cat-badge"><?= sanitize($item['category_name']) ?></span>
                            </div>
                        <?php else: ?>
                            <div class="menu-card-media <?= sanitize($imgClass) ?>">
                                <i class="bi <?= sanitize($icon) ?> menu-fallback-icon" aria-hidden="true"></i>
                                <span class="cat-badge"><?= sanitize($item['category_name']) ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="menu-card-body">
                            <h4><?= sanitize($item['name']) ?></h4>
                            <p class="text-truncate-2"><?= sanitize((string)$item['description']) ?></p>
                            <div class="menu-price-row">
                                <span class="menu-price">&#8369;<?= number_format((float)$item['price'], 2) ?></span>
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
        </div>
    </div>
</section>

<!-- 5. LIFE AT NATURE'S TOUCH GALLERY (12-Column Zero-Orphan Bento Grid) -->
<section class="gallery-section" id="gallerySection">
    <div class="container">
        <div class="section-header text-center nt-reveal">
            <span class="section-kicker">Atmosphere &amp; Moments</span>
            <h2 class="section-title centered">Life at Nature's Touch</h2>
            <p class="section-subtitle">Snapshots of relaxing nights, delicious bites, and botanical wonder</p>
        </div>

        <div class="gallery-grid">
            <?php $galIdx = 0; foreach ($galleryItems as $gItem): $galIdx++; ?>
                <?php
                    $hasPhoto = !empty($gItem['image_url']);
                    $photoSrc = $hasPhoto ? sanitize($basePath . $gItem['image_url']) : '';
                    $titleEsc = htmlspecialchars($gItem['title'], ENT_QUOTES, 'UTF-8');
                    $descEsc = htmlspecialchars($gItem['description'] ?: '', ENT_QUOTES, 'UTF-8');
                    $badgeEsc = htmlspecialchars($gItem['badge_text'] ?: 'Cafe Life', ENT_QUOTES, 'UTF-8');
                    $galDelay = 'nt-delay-' . min($galIdx, 6);
                ?>
                <div class="gallery-item nt-reveal-scale <?= $galDelay ?> <?= $hasPhoto ? 'has-custom-photo' : '' ?>"
                     role="button"
                     tabindex="0"
                     aria-label="View gallery photo: <?= $titleEsc ?>"
                     data-gallery-title="<?= $titleEsc ?>"
                     data-gallery-desc="<?= $descEsc ?>"
                     data-gallery-photo="<?= $photoSrc ?>"
                     data-gallery-badge="<?= $badgeEsc ?>"
                     onclick="handleGalleryClick(this)"
                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();handleGalleryClick(this);}">
                    <?php if ($hasPhoto): ?>
                        <img src="<?= $photoSrc ?>" alt="<?= $titleEsc ?>" class="gallery-photo-img" loading="lazy" decoding="async">
                        <div class="gallery-item-overlay">
                            <span class="gallery-overlay-badge"><?= $badgeEsc ?></span>
                            <span class="gallery-overlay-title"><?= $titleEsc ?></span>
                            <span class="gallery-overlay-icon" aria-hidden="true"><i class="bi bi-arrows-fullscreen"></i></span>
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
</section>

<!-- Dynamic Gallery Lightbox Modal -->
<div class="modal fade gallery-lightbox-modal" id="galleryModal" tabindex="-1" aria-labelledby="galleryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg overflow-hidden">
            <div class="modal-header gallery-lightbox-header text-white">
                <h5 class="modal-title fw-bold mb-0 d-flex align-items-center gap-2" id="galleryModalLabel">
                    <i class="bi bi-images text-nt-gold"></i>
                    <span id="lightboxTitle">Nature's Touch Gallery</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <div id="lightboxPhotoContainer" class="text-center" style="display: none; max-height: 520px; overflow: hidden; background: #0B120E;">
                    <img id="lightboxImg" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="Snapshot" class="img-fluid" style="max-height: 520px; width: 100%; object-fit: contain;">
                </div>
                <div id="lightboxFallback" class="text-center py-5 px-4" style="background: linear-gradient(135deg, #0F291E 0%, #1B4332 100%); color: #FFFDF9;">
                    <i class="bi bi-flower1 fs-1 text-nt-gold mb-2 d-block"></i>
                    <h4 class="font-heading fw-bold mb-2" id="lightboxFallbackTitle">Life at Nature's Touch</h4>
                    <span class="badge nt-badge-gold rounded-pill px-3 py-1 mb-3" id="lightboxBadge">Cafe Life</span>
                    <p class="mx-auto mb-0" style="max-width: 480px; color: rgba(247, 244, 236, 0.85);" id="lightboxFallbackDesc">
                        Experience the relaxing atmosphere, fresh mountain air, and heartwarming hospitality in Nasugbu, Batangas.
                    </p>
                </div>
                <div class="gallery-lightbox-caption d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3">
                    <div>
                        <span class="badge nt-badge-sage rounded-pill mb-1" id="lightboxFooterBadge">Cafe Life</span>
                        <p class="text-nt-muted small mb-0" id="lightboxDesc">Visit our official page for more updates.</p>
                    </div>
                    <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" class="btn btn-garden btn-sm text-nowrap">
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
        photoImg.alt = title || 'Snapshot';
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

<!-- 6. CLEAN ARCHITECTURAL VISIT SECTION -->
<section class="contact-section-light" id="visitSection">
    <div class="container">
        <div class="row align-items-center g-4 g-lg-5">
            <div class="col-lg-6 nt-reveal nt-delay-1">
                <div class="contact-map-clean">
                    <iframe
                        title="Nature's Touch Garden Food &amp; Cafe Map"
                        src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d1936.0!2d120.6823476!3d14.0554059!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x33bd97a090c1b8b3%3A0xf9c5a65f7165bf02!2sNature%E2%80%99s%20Touch%20Garden!5e0!3m2!1sen!2sph!4v1733229000000!5m2!1sen!2sph"
                        width="100%"
                        height="450"
                        allowfullscreen=""
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade"></iframe>
                </div>
            </div>
            <div class="col-lg-6 nt-reveal nt-delay-2">
                <div class="contact-card-clean">
                    <span class="section-kicker mb-2">Nasugbu, Batangas</span>
                    <h2 class="section-title mb-3">Visit Our Garden Cafe</h2>

                    <div class="contact-row-clean">
                        <div class="contact-row-icon"><i class="bi bi-geo-alt-fill"></i></div>
                        <div>
                            <div class="contact-row-label">Address</div>
                            <p class="mb-2 text-nt-dark small fw-medium">Camalig St., Sitio Camatchilihan, Brgy. Bilaran, Nasugbu, Batangas</p>
                            <a href="https://maps.app.goo.gl/h3WZH6LSZoMMhqSTA" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-garden-dark rounded-pill px-3">
                                <i class="bi bi-pin-map-fill me-1 text-nt-primary"></i> Open in Google Maps
                            </a>
                        </div>
                    </div>

                    <div class="contact-row-clean">
                        <div class="contact-row-icon"><i class="bi bi-clock-fill"></i></div>
                        <div>
                            <div class="contact-row-label">Opening Hours</div>
                            <div class="fw-semibold text-nt-dark small">Open Daily: 10:00&nbsp;AM &ndash; 10:00&nbsp;PM</div>
                            <div class="text-nt-muted small">Lunch, afternoon coffee, snacks &amp; evening garden dining</div>
                        </div>
                    </div>

                    <div class="contact-row-clean" id="visitClimateRow">
                        <div class="contact-row-icon"><i class="bi bi-thermometer-sun"></i></div>
                        <div>
                            <div class="contact-row-label">Live Garden Conditions</div>
                            <?php if ($iotClimate['has_reading']): ?>
                                <div class="fw-semibold text-nt-dark small tabular-nums" id="visitClimateValues">
                                    <span class="font-monospace"><?= number_format((float)$iotClimate['temperature_c'], 1) ?>&deg;C</span>
                                    &bull;
                                    <span class="font-monospace"><?= number_format((float)$iotClimate['humidity_pct'], 0) ?>% Humidity</span>
                                    <span class="badge nt-badge-<?= sanitize((string)$iotClimate['comfort']['tone']) ?> rounded-pill ms-1" id="visitClimateFeel"><?= sanitize((string)$iotClimate['comfort']['label']) ?></span>
                                </div>
                                <div class="text-nt-muted small" id="visitClimateMeta"><?= $iotClimate['online'] ? 'Live reading from our Nasugbu garden sensor' : 'Last recorded garden sensor reading' ?></div>
                            <?php else: ?>
                                <div class="fw-semibold text-nt-dark small" id="visitClimateValues">Fresh Nasugbu mountain breeze</div>
                                <div class="text-nt-muted small" id="visitClimateMeta">Live garden sensor standby</div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="contact-row-clean">
                        <div class="contact-row-icon"><i class="bi bi-telephone-fill"></i></div>
                        <div>
                            <div class="contact-row-label">Delivery &amp; Hotline</div>
                            <a href="tel:09266683360" class="text-nt-primary fw-bold text-decoration-none fs-5 font-monospace tabular-nums d-inline-block">0926 668 3360</a>
                            <div class="text-nt-muted small">Free delivery in Brgy. Bilaran &bull; Free Hatid-Sundo (6&ndash;10&nbsp;PM)</div>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 mt-1 border-top" style="border-color: var(--nt-border-subtle) !important;">
                        <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" class="btn btn-garden btn-sm rounded-pill px-3">
                            <i class="bi bi-facebook me-1"></i> Follow on Facebook
                        </a>
                        <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" class="btn btn-outline-garden-dark btn-sm rounded-pill px-3">
                            <i class="bi bi-messenger me-1"></i> Message Us
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
(function initPublicClimatePoll() {
    const endpoint = <?= json_encode($basePath . '/api/iot_status.php') ?>;
    function refreshClimate() {
        fetch(endpoint, { headers: { 'Accept': 'application/json' } })
            .then(r => r.ok ? r.json() : null)
            .then(data => {
                if (!data || !data.ok) return;
                const dot = document.getElementById('heroClimateDot');
                const tempEl = document.getElementById('heroClimateTemp');
                const humEl = document.getElementById('heroClimateHum');
                const feelEl = document.getElementById('heroClimateFeel');
                const visitVals = document.getElementById('visitClimateValues');
                const visitMeta = document.getElementById('visitClimateMeta');

                if (dot) {
                    dot.classList.toggle('is-online', !!data.online);
                    dot.classList.toggle('is-standby', !data.online);
                }
                if (data.has_reading && data.temperature_c !== null && data.humidity_pct !== null) {
                    const tStr = Number(data.temperature_c).toFixed(1);
                    const hStr = Math.round(Number(data.humidity_pct));
                    const label = (data.comfort && data.comfort.label) ? data.comfort.label : 'Garden Breeze';
                    const tone = (data.comfort && data.comfort.tone) ? data.comfort.tone : 'sage';

                    if (tempEl) tempEl.innerHTML = `<i class="bi bi-thermometer-half text-nt-gold me-1"></i>${tStr}&deg;C`;
                    if (humEl) humEl.innerHTML = `<i class="bi bi-droplet-half text-nt-gold me-1"></i>${hStr}%`;
                    if (feelEl) feelEl.textContent = label;
                    if (visitVals) {
                        visitVals.textContent = '';
                        const s1 = document.createElement('span');
                        s1.className = 'font-monospace';
                        s1.textContent = `${tStr}°C`;
                        const sep = document.createTextNode(' • ');
                        const s2 = document.createElement('span');
                        s2.className = 'font-monospace';
                        s2.textContent = `${hStr}% Humidity `;
                        const b = document.createElement('span');
                        b.className = `badge nt-badge-${tone} rounded-pill ms-1`;
                        b.textContent = label;
                        visitVals.append(s1, sep, s2, b);
                    }
                    if (visitMeta) {
                        visitMeta.textContent = data.online
                            ? 'Live reading from our Nasugbu garden sensor'
                            : 'Last recorded garden sensor reading';
                    }
                }
            })
            .catch(() => {});
    }
    setInterval(refreshClimate, 30000);
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
