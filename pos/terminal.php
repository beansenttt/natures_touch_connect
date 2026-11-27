<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header("Location: " . getBasePath() . "/auth/login.php");
    exit;
}

$pdo = Database::getInstance();
$stmt = $pdo->query("SELECT id, name FROM categories ORDER BY sort_order, name");
$categories = $stmt->fetchAll();

$csrf_token = generateCsrfToken();
$pageTitle = 'POS Terminal - Nature\'s Touch';
$extraHead = '<meta name="csrf-token" content="' . sanitize($csrf_token) . '">';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<script>
// Immediate fail-safe Focus Mode Controller (runs before buttons render)
function enterPosFocusMode() {
    if (typeof window.enterPosFocusModeInternal === 'function') {
        window.enterPosFocusModeInternal();
    } else {
        document.body.classList.add('pos-focus-active');
        sessionStorage.setItem('nt_pos_focus_mode', '1');
    }
}
function exitPosFocusMode() {
    if (typeof window.exitPosFocusModeInternal === 'function') {
        window.exitPosFocusModeInternal();
    } else {
        document.body.classList.remove('pos-focus-active');
        sessionStorage.removeItem('nt_pos_focus_mode');
    }
}
function togglePosFocusMode() {
    if (typeof window.togglePosFocusModeInternal === 'function') {
        window.togglePosFocusModeInternal();
    } else {
        if (document.body.classList.contains('pos-focus-active')) {
            exitPosFocusMode();
        } else {
            enterPosFocusMode();
        }
    }
}
window.enterPosFocusMode = enterPosFocusMode;
window.exitPosFocusMode = exitPosFocusMode;
window.togglePosFocusMode = togglePosFocusMode;

// Restore state immediately to prevent layout flickering
if (sessionStorage.getItem('nt_pos_focus_mode') === '1') {
    document.body.classList.add('pos-focus-active');
}
</script>

<div class="pos-wrapper">
  <!-- POS Focus Mode Banner (Visible only when Focus Mode / Fullscreen is active) -->
  <div id="posFocusExitBar" class="pos-focus-exit-bar">
    <div class="d-flex align-items-center gap-2">
      <img src="<?= sanitize($basePath) ?>/assets/images/logo.png" alt="Nature's Touch" width="24" height="24" class="rounded-circle bg-white" style="width: 24px !important; height: 24px !important; object-fit: cover;">
      <span class="fw-bold">Nature's Touch POS</span>
      <span class="badge-focus d-none d-sm-inline-flex"><i class="bi bi-display me-1"></i>Focus Mode</span>
    </div>
    <div class="d-flex align-items-center gap-2 gap-sm-3">
      <span class="small opacity-75 d-none d-md-inline">Cashier: <?= sanitize($_SESSION['full_name'] ?? 'Staff') ?></span>
      <span id="posFocusClock" class="small fw-semibold d-none d-sm-inline"></span>
      <button type="button" id="btnExitFocusMode" onclick="exitPosFocusMode();" class="btn btn-sm btn-outline-light py-1 px-2.5 fw-semibold d-inline-flex align-items-center gap-1" title="Exit Focus Mode (Esc)">
        <i class="bi bi-fullscreen-exit"></i>
        <span>Exit Focus</span>
      </button>
    </div>
  </div>

  <!-- Mobile & Tablet Switcher Bar -->
  <div class="pos-mobile-nav d-lg-none p-2 bg-white border-bottom d-flex gap-2 align-items-center">
    <button type="button" class="btn btn-sm btn-garden flex-fill" id="btnShowMobileMenu">
      <i class="bi bi-grid-3x3-gap-fill me-1"></i>Products Menu
    </button>
    <button type="button" class="btn btn-sm btn-outline-garden-dark flex-fill" id="btnShowMobileCart">
      <i class="bi bi-cart3 me-1"></i>Order Cart (<span id="mobileCartBadge">0</span>)
    </button>
    <button type="button" class="btn btn-sm btn-outline-garden-dark" id="btnMobileFocusMode" onclick="togglePosFocusMode();" title="Fullscreen Focus Mode">
      <i class="bi bi-arrows-fullscreen"></i>
    </button>
  </div>

  <div class="pos-container">
    <!-- LEFT PANEL -->
    <div class="pos-left-panel" id="posLeftPanel">
      <!-- .pos-left-header: flex row, title 'Menu Items' + date -->
      <div class="pos-left-header d-flex justify-content-between align-items-center">
        <div class="d-flex align-items-center gap-2">
          <h5 class="mb-0 fw-bold"><i class="bi bi-grid-3x3-gap-fill me-2 text-nt-primary"></i>Menu Items</h5>
          <span class="text-muted small d-none d-sm-inline" id="posHeaderDateTime"><?php echo date('F j, Y &bull; h:i A'); ?></span>
        </div>
      </div>
      <!-- .pos-left-filters: category tabs (touch scroll) + search -->
      <div class="pos-left-filters">
        <div class="pos-category-pills-wrap">
          <ul class="nav nav-pills" id="posCategoryTabs">
              <li class="nav-item">
                  <button class="nav-link active btn-garden" data-category="all">All</button>
              </li>
              <?php foreach ($categories as $cat): ?>
                  <li class="nav-item">
                      <button class="nav-link btn-garden-outline" data-category="<?php echo sanitize((string)$cat['id']); ?>">
                          <?php echo sanitize($cat['name']); ?>
                      </button>
                  </li>
              <?php endforeach; ?>
          </ul>
        </div>
        <div class="input-group input-group-sm">
          <span class="input-group-text"><i class="bi bi-search"></i></span>
          <input type="text" class="form-control" id="posSearch" placeholder="Search menu...">
        </div>
      </div>
      <!-- .pos-left-scroll: the scrollable product grid -->
      <div class="pos-left-scroll">
        <div class="row g-2" id="posProductGrid"></div>
      </div>
    </div>

    <!-- RIGHT PANEL -->
    <div class="pos-right-panel" id="posRightPanel">
      <!-- .pos-right-header: 'Current Order' title + count badge -->
      <div class="pos-right-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0 fw-bold"><i class="bi bi-cart3 me-2 text-nt-primary"></i>Current Order</h5>
        <span class="badge rounded-pill bg-nt-primary" id="orderCountBadge">0</span>
      </div>
      <!-- .pos-cart-scroll: scrollable cart items -->
      <div class="pos-cart-scroll" id="posCartList">
        <div class="text-center text-muted mt-5">
            <i class="bi bi-cart-x fs-1"></i>
            <p class="mt-2">Cart is empty</p>
        </div>
      </div>
      <!-- .pos-right-footer: fixed bottom section -->
      <div class="pos-right-footer">
        <!-- .pos-totals-area: subtotal/tax/discount/total rows -->
        <div class="pos-totals-area">
          <div class="pos-total-row"><span>Subtotal</span><span id="posSubtotal">₱0.00</span></div>
          <div class="pos-total-row"><span>Tax (0%)</span><span id="posTax">₱0.00</span></div>
          <div class="pos-total-row"><span>Discount</span><span id="posDiscount">₱0.00</span></div>
          <div class="pos-total-row grand"><span class="pos-grand-total-label">TOTAL</span><span id="posTotal">₱0.00</span></div>
        </div>
        <!-- .pos-payment-area: payment method selector + cash input -->
        <div class="pos-payment-area">
          <div class="d-flex justify-content-between align-items-center mb-1">
            <label class="fw-bold mb-0">Payment Method</label>
            <div class="btn-group btn-group-sm" role="group">
              <input type="radio" class="btn-check" name="payment_method" id="payCash" value="cash" checked>
              <label class="btn btn-outline-success py-1 px-2.5 fw-semibold" for="payCash"><i class="bi bi-cash me-1"></i>Cash</label>
              <input type="radio" class="btn-check" name="payment_method" id="payGcash" value="gcash">
              <label class="btn btn-outline-primary py-1 px-2.5 fw-semibold" for="payGcash"><i class="bi bi-phone me-1"></i>GCash</label>
            </div>
          </div>
          <div id="cashInputContainer">
            <div class="row g-2 align-items-center mt-0.5">
              <div class="col-7">
                <div class="input-group input-group-sm">
                  <span class="input-group-text py-1 px-2">₱</span>
                  <input type="number" class="form-control form-control-sm text-end py-1" id="cashTendered" min="0" step="0.01" placeholder="0.00">
                </div>
              </div>
              <div class="col-5 text-end small fw-bold">
                <span class="text-muted" style="font-size: 0.76rem;">Change: </span><span id="changeAmount" class="text-success" style="font-size: 0.86rem;">₱0.00</span>
              </div>
            </div>
          </div>
        </div>
        <!-- .pos-action-area: checkout + clear buttons side-by-side -->
        <div class="pos-action-area d-flex gap-2 p-2 px-3">
          <button type="button" class="btn btn-outline-danger btn-sm px-2.5 d-flex align-items-center justify-content-center" id="clearCartBtn" title="Clear Cart">
            <i class="bi bi-trash fs-6"></i>
          </button>
          <button type="button" class="btn btn-garden flex-grow-1 py-2 fw-bold d-flex align-items-center justify-content-center gap-2" id="checkoutBtn" disabled>
            <i class="bi bi-check-circle-fill"></i>
            <span>Complete Order</span>
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- Mobile Quick Floating Cart Bar (Shown when cart has items on phone view) -->
  <div id="posMobileFloatingCart" class="pos-mobile-floating-cart d-lg-none" style="display: none;">
    <div class="d-flex align-items-center gap-2">
      <span class="badge bg-white text-nt-primary fw-bold" id="floatCartBadge">0 items</span>
      <span class="fw-bold" id="floatCartTotal">₱0.00</span>
    </div>
    <div class="d-flex align-items-center gap-1 small fw-bold">
      <span>View Cart</span>
      <i class="bi bi-arrow-right"></i>
    </div>
  </div>
</div>

<!-- RECEIPT MODAL -->
<div class="modal fade" id="receiptModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-sm">
        <div class="modal-content">
            <div class="modal-body p-4" id="receiptContent">
                <div class="text-center mb-4">
                    <img src="<?= sanitize($basePath) ?>/assets/images/logo.png" alt="Nature's Touch" width="50" height="50" class="rounded-circle mb-2" style="width: 50px !important; height: 50px !important; max-width: 50px !important; max-height: 50px !important; object-fit: cover !important;">
                    <h5 class="fw-bold mb-1">Nature's Touch</h5>
                    <p class="mb-0 small">Garden Food &amp; Cafe</p>
                    <p class="small text-muted border-bottom pb-2 mb-2">Camalig St., Brgy. Bilaran, Nasugbu, Batangas</p>
                    <div class="d-flex justify-content-between small text-start">
                        <span id="receiptDate"></span>
                        <span id="receiptTime"></span>
                    </div>
                    <div class="d-flex justify-content-between small text-start mt-1">
                        <span>Order #:</span>
                        <span id="receiptOrderRef" class="fw-bold"></span>
                    </div>
                    <div class="d-flex justify-content-between small text-start mt-1">
                        <span>Cashier:</span>
                        <span id="receiptCashier"></span>
                    </div>
                </div>

                <table class="table table-sm table-borderless small mb-3">
                    <thead>
                        <tr class="border-bottom">
                            <th>Qty</th>
                            <th>Item</th>
                            <th class="text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody id="receiptItems">
                        <!-- Populated by JS -->
                    </tbody>
                </table>

                <div class="border-top pt-2 small">
                    <div class="d-flex justify-content-between mb-1">
                        <span>Subtotal:</span>
                        <span id="receiptSubtotal"></span>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span>Tax:</span>
                        <span id="receiptTax"></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>Discount:</span>
                        <span id="receiptDiscount"></span>
                    </div>
                    <div class="d-flex justify-content-between fw-bold fs-6 border-top pt-2 mb-3">
                        <span>TOTAL:</span>
                        <span id="receiptTotal"></span>
                    </div>
                </div>

                <div class="border-top pt-2 small mb-4">
                    <div class="d-flex justify-content-between mb-1">
                        <span id="receiptPaymentMethodLabel">Cash Tendered:</span>
                        <span id="receiptTendered"></span>
                    </div>
                    <div class="d-flex justify-content-between fw-bold">
                        <span>Change:</span>
                        <span id="receiptChange"></span>
                    </div>
                </div>

                <div class="text-center small fst-italic">
                    Thank you for dining with us!
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="newOrderBtn">New Order</button>
                <button type="button" class="btn btn-garden btn-sm" id="printReceiptBtn"><i class="bi bi-printer me-1"></i>Print</button>
            </div>
        </div>
    </div>
</div>

<style>
.nav-pills .nav-link.active { background-color: var(--nt-primary) !important; color: white !important; }
.nav-pills .nav-link:not(.active) { color: var(--nt-primary); }
@media print {
    @page {
        margin: 8mm;
    }
    html,
    body,
    body.is-pos-page,
    body:has(.pos-wrapper),
    .app-layout,
    .app-main-content,
    body.is-pos-page .app-main-content,
    body:has(.pos-wrapper) .app-main-content,
    .app-content-body,
    body.is-pos-page .app-content-body,
    body:has(.pos-wrapper) .app-content-body {
        height: auto !important;
        min-height: 0 !important;
        max-height: none !important;
        overflow: visible !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
        display: block !important;
        position: static !important;
        background: #ffffff !important;
        color: #000000 !important;
    }
    .app-sidebar,
    .sidebar-backdrop,
    .app-topbar,
    .pos-focus-exit-bar,
    .pos-wrapper,
    .pos-mobile-floating-cart,
    .app-staff-footer,
    #userProfileModal,
    .modal-backdrop,
    .swal2-container,
    #receiptModal .modal-footer {
        display: none !important;
    }
    #receiptModal,
    #receiptModal.fade,
    #receiptModal.show {
        position: static !important;
        display: block !important;
        opacity: 1 !important;
        visibility: visible !important;
        overflow: visible !important;
        width: 100% !important;
        height: auto !important;
        max-height: none !important;
        margin: 0 !important;
        padding: 0 !important;
        background: #ffffff !important;
    }
    #receiptModal .modal-dialog {
        position: static !important;
        display: block !important;
        transform: none !important;
        width: 100% !important;
        max-width: 320px !important;
        height: auto !important;
        max-height: none !important;
        margin: 0 auto !important;
        padding: 0 !important;
        overflow: visible !important;
    }
    #receiptModal .modal-content {
        position: static !important;
        display: block !important;
        width: 100% !important;
        height: auto !important;
        max-height: none !important;
        overflow: visible !important;
        border: 1px dashed #9ca3af !important;
        border-radius: 6px !important;
        box-shadow: none !important;
        background: #ffffff !important;
        color: #000000 !important;
    }
    #receiptContent {
        position: static !important;
        display: block !important;
        visibility: visible !important;
        opacity: 1 !important;
        overflow: visible !important;
        width: 100% !important;
        height: auto !important;
        max-height: none !important;
        padding: 16px !important;
        background: #ffffff !important;
        color: #000000 !important;
    }
    #receiptContent * {
        visibility: visible !important;
        color: #000000 !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    #receiptContent table {
        width: 100% !important;
        border-collapse: collapse !important;
    }
}
</style>

<?php
ob_start();
?>
<script>
    const POS_CONFIG = {
        csrfToken: <?= json_encode($csrf_token) ?>,
        cashierName: <?= json_encode($_SESSION['full_name'] ?? 'Unknown Cashier') ?>,
        basePath: <?= json_encode($basePath) ?>,
        cashierId: <?= (int)($_SESSION['user_id'] ?? 0) ?>
    };
</script>
<?php
$posJsFile = __DIR__ . '/../assets/js/pos.js';
$posJsVer = file_exists($posJsFile) ? (string)filemtime($posJsFile) : (string)time();
?>
<script src="<?= sanitize($basePath) ?>/assets/js/pos.js?v=<?= $posJsVer ?>"></script>
<?php
$extraScripts = ob_get_clean();
require_once __DIR__ . '/../includes/footer.php';
?>
