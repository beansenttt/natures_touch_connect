<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
requireAuth(['admin', 'cashier']);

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
      <img src="<?= sanitize(getLogoUrl()) ?>" alt="Nature's Touch" width="26" height="26" class="nt-logo-focus">
      <span class="fw-bold font-heading">Nature's Touch POS</span>
      <span class="badge-focus d-none d-sm-inline-flex align-items-center"><i class="bi bi-display me-1"></i>Focus Mode</span>
    </div>
    <div class="d-flex align-items-center gap-2 gap-sm-3">
      <span class="small opacity-75 d-none d-md-inline">Cashier: <?= sanitize($_SESSION['full_name'] ?? 'Staff') ?></span>
      <span id="posFocusClock" class="small fw-semibold font-monospace tabular-nums d-none d-sm-inline"></span>
      <button type="button" id="btnExitFocusMode" onclick="exitPosFocusMode();" class="btn btn-sm btn-outline-light py-1 px-3 fw-semibold d-inline-flex align-items-center gap-1 rounded-pill" title="Exit Focus Mode (Esc)">
        <i class="bi bi-fullscreen-exit"></i>
        <span>Exit Focus</span>
      </button>
    </div>
  </div>

  <!-- Mobile & Tablet Switcher Bar -->
  <div class="pos-mobile-nav d-lg-none p-2 bg-warm-surface border-bottom d-flex gap-2 align-items-center">
    <button type="button" class="btn btn-sm btn-garden flex-fill" id="btnShowMobileMenu">
      <i class="bi bi-grid-3x3-gap-fill me-1"></i>Products Menu
    </button>
    <button type="button" class="btn btn-sm btn-outline-garden-dark flex-fill" id="btnShowMobileCart">
      <i class="bi bi-cart3 me-1"></i>Order Cart (<span id="mobileCartBadge" class="tabular-nums">0</span>)
    </button>
    <button type="button" class="btn btn-sm btn-outline-garden-dark" id="btnMobileFocusMode" onclick="togglePosFocusMode();" title="Fullscreen Focus Mode" aria-label="Toggle Focus Mode">
      <i class="bi bi-arrows-fullscreen"></i>
    </button>
  </div>

  <div class="pos-container">
    <!-- LEFT PANEL -->
    <div class="pos-left-panel" id="posLeftPanel">
      <!-- .pos-left-header -->
      <div class="pos-left-header d-flex justify-content-between align-items-center">
        <div class="d-flex align-items-center gap-2">
          <h5 class="mb-0 fw-bold font-heading text-nt-dark"><i class="bi bi-grid-3x3-gap-fill me-2 text-nt-primary"></i>Menu Items</h5>
        </div>
        <span class="text-nt-muted small d-none d-sm-inline font-monospace tabular-nums" id="posHeaderDateTime"><?php echo date('F j, Y &bull; h:i A'); ?></span>
      </div>
      <!-- .pos-left-filters -->
      <div class="pos-left-filters">
        <div class="pos-category-pills-wrap">
          <ul class="nav nav-pills" id="posCategoryTabs">
              <li class="nav-item">
                  <button type="button" class="nav-link active btn-garden" data-category="all">All</button>
              </li>
              <?php foreach ($categories as $cat): ?>
                  <li class="nav-item">
                      <button type="button" class="nav-link btn-garden-outline" data-category="<?php echo sanitize((string)$cat['id']); ?>">
                          <?php echo sanitize($cat['name']); ?>
                      </button>
                  </li>
              <?php endforeach; ?>
          </ul>
        </div>
        <div class="input-group input-group-sm">
          <span class="input-group-text"><i class="bi bi-search"></i></span>
          <label for="posSearch" class="visually-hidden">Search menu items</label>
          <input type="text" class="form-control" id="posSearch" placeholder="Search dishes, drinks, or treats...">
        </div>
      </div>
      <!-- .pos-left-scroll -->
      <div class="pos-left-scroll">
        <div class="row g-2" id="posProductGrid"></div>
      </div>
    </div>

    <!-- RIGHT PANEL -->
    <div class="pos-right-panel" id="posRightPanel">
      <!-- .pos-right-header -->
      <div class="pos-right-header d-flex justify-content-between align-items-center" id="posRightHeader">
        <h5 class="mb-0 fw-bold font-heading text-nt-dark"><i class="bi bi-cart3 me-2 text-nt-primary"></i>Current Order</h5>
        <span class="badge rounded-pill bg-nt-primary px-3 py-1 tabular-nums" id="orderCountBadge">0</span>
      </div>
      <!-- .pos-cart-scroll -->
      <div class="pos-cart-scroll" id="posCartList">
        <div class="pos-empty-state">
            <div class="pos-empty-icon"><i class="bi bi-cart3"></i></div>
            <div class="fw-bold text-nt-dark mb-1">Cart is empty</div>
            <p class="small text-nt-muted mb-0">Tap any menu item on the left to start an order.</p>
        </div>
      </div>
      <!-- .pos-right-footer -->
      <div class="pos-right-footer">
        <!-- .pos-totals-area -->
        <div class="pos-totals-area">
          <div class="pos-total-row"><span>Subtotal</span><span id="posSubtotal">₱0.00</span></div>
          <div class="pos-total-row"><span>Tax (0%)</span><span id="posTax">₱0.00</span></div>
          <div class="pos-total-row"><span>Discount</span><span id="posDiscount">₱0.00</span></div>
          <div class="pos-total-row grand"><span class="pos-grand-total-label">TOTAL</span><span id="posTotal">₱0.00</span></div>
        </div>
        <!-- .pos-payment-area -->
        <div class="pos-payment-area">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <label class="pos-payment-label mb-0">Payment Method</label>
            <div class="btn-group btn-group-sm pos-payment-toggle gap-1" role="group" aria-label="Payment method">
              <input type="radio" class="btn-check" name="payment_method" id="payCash" value="cash" checked>
              <label class="btn btn-pay-cash" for="payCash"><i class="bi bi-cash me-1"></i>Cash</label>
              <input type="radio" class="btn-check" name="payment_method" id="payGcash" value="gcash">
              <label class="btn btn-pay-gcash" for="payGcash"><i class="bi bi-phone me-1"></i>GCash</label>
            </div>
          </div>
          <div id="cashInputContainer">
            <div class="row g-2 align-items-center">
              <div class="col-7">
                <div class="input-group input-group-sm">
                  <span class="input-group-text fw-bold">₱</span>
                  <label for="cashTendered" class="visually-hidden">Cash tendered amount</label>
                  <input type="number" class="form-control form-control-sm text-end font-monospace tabular-nums fw-semibold" id="cashTendered" min="0" step="0.01" placeholder="Cash tendered (0.00)">
                </div>
              </div>
              <div class="col-5 text-end">
                <div class="pos-change-pill">
                  <span class="text-nt-muted">Change:</span>
                  <span id="changeAmount" class="text-success fw-bold font-monospace">₱0.00</span>
                </div>
              </div>
            </div>
          </div>
        </div>
        <!-- .pos-action-area -->
        <div class="pos-action-area d-flex gap-2">
          <button type="button" class="btn btn-outline-danger btn-sm px-3 d-flex align-items-center justify-content-center" id="clearCartBtn" title="Clear Cart" aria-label="Clear Cart">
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

  <!-- Mobile Quick Floating Cart Bar -->
  <div id="posMobileFloatingCart" class="pos-mobile-floating-cart d-lg-none" style="display: none;">
    <div class="d-flex align-items-center gap-2">
      <span class="badge bg-white text-nt-primary fw-bold rounded-pill px-2 tabular-nums" id="floatCartBadge">0 items</span>
      <span class="fw-bold font-monospace tabular-nums" id="floatCartTotal">₱0.00</span>
    </div>
    <div class="d-flex align-items-center gap-1 small fw-bold">
      <span>View Cart</span>
      <i class="bi bi-arrow-right"></i>
    </div>
  </div>
</div>

<!-- DRINK SIZE SELECTION MODAL -->
<div class="modal fade" id="posSizeModal" tabindex="-1" aria-labelledby="posSizeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header py-3">
                <div>
                    <h6 class="modal-title fw-bold mb-0" id="posSizeModalLabel">Select Drink Size</h6>
                    <small class="text-white-50" id="posSizeModalSubtitle"></small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3 bg-warm-surface">
                <div class="d-grid gap-2" id="posSizeOptionsList"></div>
            </div>
        </div>
    </div>
</div>

<!-- RECEIPT MODAL -->
<div class="modal fade" id="receiptModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-sm">
        <div class="modal-content">
            <div class="modal-body p-4 receipt-paper" id="receiptContent">
                <div class="text-center mb-3">
                    <img src="<?= sanitize(getLogoUrl()) ?>" alt="Nature's Touch" width="52" height="52" class="nt-logo-receipt mb-2">
                    <h5 class="fw-bold mb-0">Nature's Touch</h5>
                    <p class="mb-0 small fw-semibold text-nt-primary">Garden Food &amp; Cafe</p>
                    <p class="small text-nt-muted pb-2 mb-2" style="border-bottom: 1px dashed var(--nt-border);">Camalig St., Brgy. Bilaran, Nasugbu, Batangas</p>
                    <div class="d-flex justify-content-between small text-start font-monospace">
                        <span id="receiptDate"></span>
                        <span id="receiptTime"></span>
                    </div>
                    <div class="d-flex justify-content-between small text-start mt-1">
                        <span class="text-nt-muted">Order #:</span>
                        <span id="receiptOrderRef" class="fw-bold font-monospace"></span>
                    </div>
                    <div class="d-flex justify-content-between small text-start mt-1">
                        <span class="text-nt-muted">Cashier:</span>
                        <span id="receiptCashier" class="fw-semibold"></span>
                    </div>
                </div>

                <table class="table table-sm table-borderless small mb-3">
                    <thead>
                        <tr style="border-bottom: 1px dashed var(--nt-border);">
                            <th>Qty</th>
                            <th>Item</th>
                            <th class="text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody id="receiptItems">
                        <!-- Populated by JS -->
                    </tbody>
                </table>

                <div class="receipt-divider pt-2 small">
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-nt-muted">Subtotal:</span>
                        <span id="receiptSubtotal" class="font-monospace"></span>
                    </div>
                    <div class="d-flex justify-content-between mb-1">
                        <span class="text-nt-muted">Tax:</span>
                        <span id="receiptTax" class="font-monospace"></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-nt-muted">Discount:</span>
                        <span id="receiptDiscount" class="font-monospace"></span>
                    </div>
                    <div class="d-flex justify-content-between fw-bold fs-6 receipt-divider pt-2 mb-3">
                        <span>TOTAL:</span>
                        <span id="receiptTotal" class="font-monospace text-nt-primary"></span>
                    </div>
                </div>

                <div class="receipt-divider pt-2 small mb-4">
                    <div class="d-flex justify-content-between mb-1">
                        <span id="receiptPaymentMethodLabel" class="text-nt-muted">Cash Tendered:</span>
                        <span id="receiptTendered" class="font-monospace"></span>
                    </div>
                    <div class="d-flex justify-content-between fw-bold">
                        <span>Change:</span>
                        <span id="receiptChange" class="font-monospace"></span>
                    </div>
                </div>

                <div class="text-center small fst-italic text-nt-muted">
                    Thank you for dining with us!<br>
                    <span class="fw-semibold">Sip Happy, Live Fresh</span>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-garden-dark btn-sm" id="newOrderBtn">New Order</button>
                <button type="button" class="btn btn-garden btn-sm" id="printReceiptBtn"><i class="bi bi-printer me-1"></i>Print</button>
            </div>
        </div>
    </div>
</div>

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
