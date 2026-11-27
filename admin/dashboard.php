<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();

// 1. Query KPI data
$stmt = $db->query("SELECT COALESCE(SUM(total), 0) FROM orders WHERE DATE(created_at) = CURDATE()");
$todaySales = (float)$stmt->fetchColumn();

$stmt = $db->query("SELECT COALESCE(SUM(total), 0) FROM orders WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
$weeklyRevenue = (float)$stmt->fetchColumn();

$stmt = $db->query("SELECT COUNT(*) FROM orders");
$totalOrders = (int)$stmt->fetchColumn();

$stmt = $db->query("SELECT COUNT(*) FROM menu_items WHERE is_available = 1 AND is_deleted = 0");
$activeItems = (int)$stmt->fetchColumn();

// 2. Query 30-day daily sales for Charts
$stmt = $db->query("SELECT DATE(created_at) as sale_date, COALESCE(SUM(total), 0) as daily_total, COUNT(*) as order_count 
                    FROM orders 
                    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) 
                    GROUP BY DATE(created_at) 
                    ORDER BY sale_date");
$salesData = $stmt->fetchAll(PDO::FETCH_ASSOC);

$salesDates = [];
$salesTotals = [];
$orderCounts = [];

foreach ($salesData as $row) {
    $salesDates[] = date('M d', strtotime($row['sale_date']));
    $salesTotals[] = (float)$row['daily_total'];
    $orderCounts[] = (int)$row['order_count'];
}

// 3. Query Detailed Data for the Interactive KPI Card Modals
// Today's Orders
$stmt = $db->query("SELECT o.*, u.full_name as cashier_name 
                    FROM orders o 
                    JOIN users u ON o.cashier_id = u.id 
                    WHERE DATE(o.created_at) = CURDATE() 
                    ORDER BY o.created_at DESC");
$todayOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Weekly 7-day breakdown
$stmt = $db->query("SELECT DATE(created_at) as sale_date, COALESCE(SUM(total), 0) as daily_total, COUNT(*) as order_count 
                    FROM orders 
                    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) 
                    GROUP BY DATE(created_at) 
                    ORDER BY sale_date DESC");
$weeklyBreakdown = $stmt->fetchAll(PDO::FETCH_ASSOC);

// All recent orders for Total Orders Modal
$stmt = $db->query("SELECT o.*, u.full_name as cashier_name 
                    FROM orders o 
                    JOIN users u ON o.cashier_id = u.id 
                    ORDER BY o.created_at DESC 
                    LIMIT 100");
$allOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Active Menu Items
$stmt = $db->query("SELECT m.*, c.name as category_name 
                    FROM menu_items m 
                    JOIN categories c ON m.category_id = c.id 
                    WHERE m.is_available = 1 AND m.is_deleted = 0 
                    ORDER BY c.sort_order, m.name");
$activeMenuItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 4. Query payment method distribution
$stmt = $db->query("SELECT payment_method, COUNT(*) as count FROM orders GROUP BY payment_method");
$paymentData = $stmt->fetchAll(PDO::FETCH_ASSOC);

$paymentCounts = ['cash' => 0, 'gcash' => 0];
foreach ($paymentData as $row) {
    if (isset($paymentCounts[$row['payment_method']])) {
        $paymentCounts[$row['payment_method']] = (int)$row['count'];
    }
}

$pageTitle = "Dashboard";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Welcome Header Banner -->
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="h3 fw-bold text-nt-dark mb-1">Store Overview</h2>
            <p class="text-muted small mb-0">Live business metrics &bull; Click any card below to view details.</p>
        </div>
        <div class="mt-3 mt-md-0 d-flex align-items-center gap-2">
            <span class="badge bg-white text-muted border px-3 py-2 shadow-sm">
                <i class="bi bi-calendar-check me-1 text-nt-primary"></i> <?= date('l, F j, Y') ?>
            </span>
            <a href="<?= sanitize($basePath) ?>/admin/manage_gallery.php" class="btn btn-outline-garden-dark btn-sm shadow-sm">
                <i class="bi bi-images me-1"></i> Showcase Gallery
            </a>
            <a href="<?= sanitize($basePath) ?>/pos/terminal.php" class="btn btn-garden btn-sm shadow-sm">
                <i class="bi bi-calculator me-1"></i> Open POS
            </a>
        </div>
    </div>

    <!-- 4 Interactive KPI Cards (Image 2 Redesign with click-to-view inside) -->
    <div class="row g-3 mb-4">
        <!-- Card 1: Today's Sales -->
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card-interactive sales" data-bs-toggle="modal" data-bs-target="#todaySalesModal" role="button" tabindex="0" title="Click to view today's orders">
                <div class="d-flex align-items-center">
                    <div class="rounded-circle bg-light p-3 me-3 text-nt-primary border">
                        <i class="bi bi-cash-coin fs-3"></i>
                    </div>
                    <div class="min-w-0">
                        <div class="text-muted small text-uppercase fw-semibold letter-spacing-1">Today's Sales</div>
                        <div class="fs-4 fw-bold text-nt-dark">₱<?= number_format($todaySales, 2) ?></div>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>View Today's Orders (<?= count($todayOrders) ?>)</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <!-- Card 2: Weekly Revenue -->
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card-interactive revenue" data-bs-toggle="modal" data-bs-target="#weeklyRevenueModal" role="button" tabindex="0" title="Click to view weekly breakdown">
                <div class="d-flex align-items-center">
                    <div class="rounded-circle bg-light p-3 me-3 text-primary border">
                        <i class="bi bi-graph-up-arrow fs-3"></i>
                    </div>
                    <div class="min-w-0">
                        <div class="text-muted small text-uppercase fw-semibold letter-spacing-1">Weekly Revenue</div>
                        <div class="fs-4 fw-bold text-nt-dark">₱<?= number_format($weeklyRevenue, 2) ?></div>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>View 7-Day Breakdown</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <!-- Card 3: Total Orders -->
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card-interactive orders" data-bs-toggle="modal" data-bs-target="#totalOrdersModal" role="button" tabindex="0" title="Click to view all transactions">
                <div class="d-flex align-items-center">
                    <div class="rounded-circle bg-light p-3 me-3 text-warning border">
                        <i class="bi bi-receipt fs-3" style="color: #fd7e14;"></i>
                    </div>
                    <div class="min-w-0">
                        <div class="text-muted small text-uppercase fw-semibold letter-spacing-1">Total Orders</div>
                        <div class="fs-4 fw-bold text-nt-dark"><?= number_format($totalOrders) ?></div>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>View All Transactions</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <!-- Card 4: Active Items -->
        <div class="col-xl-3 col-sm-6">
            <div class="kpi-card-interactive items" data-bs-toggle="modal" data-bs-target="#activeItemsModal" role="button" tabindex="0" title="Click to view active dishes & drinks">
                <div class="d-flex align-items-center">
                    <div class="rounded-circle bg-light p-3 me-3 text-purple border" style="color: #6f42c1;">
                        <i class="bi bi-menu-button-wide fs-3"></i>
                    </div>
                    <div class="min-w-0">
                        <div class="text-muted small text-uppercase fw-semibold letter-spacing-1">Active Items</div>
                        <div class="fs-4 fw-bold text-nt-dark"><?= number_format($activeItems) ?></div>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>View Active Catalog (<?= count($activeMenuItems) ?>)</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Charts Section (Clean and focused, no clutter) -->
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card card-garden shadow-sm border h-100">
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-graph-up me-2 text-nt-primary"></i>Revenue Trajectory (Last 30 Days)
                    </h5>
                    <span class="badge bg-light text-muted border">Daily Trend</span>
                </div>
                <div class="card-body">
                    <div style="height: 300px;">
                        <canvas id="revenueChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card card-garden shadow-sm border h-100">
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-pie-chart me-2 text-nt-primary"></i>Payment Distribution
                    </h5>
                    <span class="badge bg-light text-muted border">Cash vs GCash</span>
                </div>
                <div class="card-body d-flex flex-column align-items-center justify-content-center">
                    <div style="height: 250px; width: 100%;" class="d-flex justify-content-center align-items-center">
                        <canvas id="paymentChart"></canvas>
                    </div>
                    <div class="d-flex justify-content-center gap-4 mt-3 w-100 border-top pt-2">
                        <div class="text-center">
                            <span class="small text-muted d-block">Cash Orders</span>
                            <span class="fw-bold text-success fs-6"><?= $paymentCounts['cash'] ?></span>
                        </div>
                        <div class="text-center">
                            <span class="small text-muted d-block">GCash Orders</span>
                            <span class="fw-bold text-primary fs-6"><?= $paymentCounts['gcash'] ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     INTERACTIVE MODALS - WHAT'S INSIDE THE 4 CARDS (Image 2 implementation)
     ========================================================================= -->

<!-- Modal 1: Today's Sales Details -->
<div class="modal fade" id="todaySalesModal" tabindex="-1" aria-labelledby="todaySalesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-nt-primary text-white">
                <h5 class="modal-title fw-bold" id="todaySalesModalLabel">
                    <i class="bi bi-cash-coin me-2"></i>Today's Sales Breakdown
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3 mb-4">
                    <div class="col-sm-4">
                        <div class="p-3 bg-light rounded text-center border">
                            <span class="small text-muted d-block">Today's Revenue</span>
                            <span class="fs-4 fw-bold text-nt-primary">₱<?= number_format($todaySales, 2) ?></span>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 bg-light rounded text-center border">
                            <span class="small text-muted d-block">Orders Completed</span>
                            <span class="fs-4 fw-bold text-nt-dark"><?= count($todayOrders) ?></span>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 bg-light rounded text-center border">
                            <span class="small text-muted d-block">Average Ticket</span>
                            <span class="fs-4 fw-bold text-nt-dark">
                                ₱<?= count($todayOrders) > 0 ? number_format($todaySales / count($todayOrders), 2) : '0.00' ?>
                            </span>
                        </div>
                    </div>
                </div>

                <h6 class="fw-bold mb-3 text-nt-dark">Orders Completed Today</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle table-sm border">
                        <thead class="table-light">
                            <tr>
                                <th>Order Ref</th>
                                <th>Cashier</th>
                                <th>Total</th>
                                <th>Payment</th>
                                <th>Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($todayOrders)): ?>
                                <tr>
                                    <td colspan="5" class="text-center py-4 text-muted">No orders processed yet today.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($todayOrders as $ord): ?>
                                    <tr>
                                        <td class="fw-bold text-nt-dark"><?= sanitize($ord['order_ref']) ?></td>
                                        <td><?= sanitize($ord['cashier_name']) ?></td>
                                        <td class="fw-bold text-nt-primary">₱<?= number_format((float)$ord['total'], 2) ?></td>
                                        <td>
                                            <span class="badge bg-<?= strtolower($ord['payment_method']) === 'cash' ? 'success' : 'primary' ?>">
                                                <?= ucfirst(sanitize($ord['payment_method'])) ?>
                                            </span>
                                        </td>
                                        <td class="text-muted small"><?= date('h:i A', strtotime($ord['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal 2: Weekly Revenue Details -->
<div class="modal fade" id="weeklyRevenueModal" tabindex="-1" aria-labelledby="weeklyRevenueModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold" id="weeklyRevenueModalLabel">
                    <i class="bi bi-graph-up-arrow me-2"></i>Weekly Revenue Breakdown (Last 7 Days)
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-info py-2 d-flex justify-content-between align-items-center mb-4">
                    <span><strong>7-Day Gross Revenue:</strong> ₱<?= number_format($weeklyRevenue, 2) ?></span>
                    <span class="badge bg-primary fs-6"><?= array_sum(array_column($weeklyBreakdown, 'order_count')) ?> Total Orders</span>
                </div>

                <h6 class="fw-bold mb-3 text-nt-dark">Daily Breakdown</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle table-sm border">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th>Orders Processed</th>
                                <th class="text-end">Daily Revenue</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($weeklyBreakdown)): ?>
                                <tr>
                                    <td colspan="3" class="text-center py-4 text-muted">No sales recorded in the past 7 days.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($weeklyBreakdown as $day): ?>
                                    <tr>
                                        <td class="fw-semibold"><?= date('F j, Y (D)', strtotime($day['sale_date'])) ?></td>
                                        <td><span class="badge bg-light text-dark border"><?= $day['order_count'] ?> orders</span></td>
                                        <td class="text-end fw-bold text-success">₱<?= number_format((float)$day['daily_total'], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal 3: Total Orders & Transaction Log (Moved inside card as requested!) -->
<div class="modal fade" id="totalOrdersModal" tabindex="-1" aria-labelledby="totalOrdersModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-warning text-dark" style="background-color: #fd7e14 !important; color: white !important;">
                <h5 class="modal-title fw-bold" id="totalOrdersModalLabel">
                    <i class="bi bi-receipt me-2"></i>All Orders &amp; Transaction History
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Search and Date Filter Bar inside the transaction viewer -->
                <div class="card bg-light border mb-3">
                    <div class="card-body p-3">
                        <div class="row g-2 align-items-center">
                            <div class="col-md-4">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                                    <input type="text" id="modalSearchOrders" class="form-control" placeholder="Search order ref or cashier...">
                                </div>
                            </div>
                            <div class="col-md-3">
                                <input type="date" id="filterStartDate" class="form-control form-control-sm" title="Start Date">
                            </div>
                            <div class="col-md-3">
                                <input type="date" id="filterEndDate" class="form-control form-control-sm" title="End Date">
                            </div>
                            <div class="col-md-2 d-flex gap-1">
                                <button type="button" id="btnFilterDates" class="btn btn-garden btn-sm w-100">Filter</button>
                                <button type="button" id="btnResetFilter" class="btn btn-secondary btn-sm">Reset</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle table-sm border mb-0" id="transactionsTable">
                        <thead class="table-light">
                            <tr>
                                <th>Order Ref</th>
                                <th>Cashier</th>
                                <th>Subtotal</th>
                                <th>Tax</th>
                                <th>Total</th>
                                <th>Payment</th>
                                <th>Date/Time</th>
                            </tr>
                        </thead>
                        <tbody id="transactionsTableBody">
                            <?php if (empty($allOrders)): ?>
                                <tr id="noTransactionsRow">
                                    <td colspan="7" class="text-center py-4 text-muted">No transactions recorded yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($allOrders as $order): ?>
                                    <tr class="transaction-row" data-date="<?= date('Y-m-d', strtotime($order['created_at'])) ?>" data-search="<?= strtolower(sanitize($order['order_ref'] . ' ' . $order['cashier_name'])) ?>">
                                        <td class="fw-bold text-nt-dark font-monospace"><?= sanitize($order['order_ref']) ?></td>
                                        <td><?= sanitize($order['cashier_name']) ?></td>
                                        <td>₱<?= number_format((float)$order['subtotal'], 2) ?></td>
                                        <td>₱<?= number_format((float)$order['tax'], 2) ?></td>
                                        <td class="fw-bold text-nt-primary">₱<?= number_format((float)$order['total'], 2) ?></td>
                                        <td>
                                            <span class="badge bg-<?= strtolower($order['payment_method']) === 'cash' ? 'success' : 'primary' ?>">
                                                <?= ucfirst(sanitize($order['payment_method'])) ?>
                                            </span>
                                        </td>
                                        <td class="text-muted small"><?= date('M j, Y h:i A', strtotime($order['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <span class="text-muted small" id="transactionCount">Showing <?= count($allOrders) ?> transactions</span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal 4: Active Items Details -->
<div class="modal fade" id="activeItemsModal" tabindex="-1" aria-labelledby="activeItemsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header text-white" style="background-color: #6f42c1 !important;">
                <h5 class="modal-title fw-bold" id="activeItemsModalLabel">
                    <i class="bi bi-menu-button-wide me-2"></i>Active Menu Items Catalog
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span class="text-muted small">Dishes and beverages currently enabled for POS &amp; Public showcase.</span>
                    <a href="<?= sanitize($basePath) ?>/admin/manage_menu.php" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-pencil-square me-1"></i> Open Menu CRUD
                    </a>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle table-sm border">
                        <thead class="table-light">
                            <tr>
                                <th>Photo</th>
                                <th>Item Name</th>
                                <th>Category</th>
                                <th class="text-end">Price</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($activeMenuItems as $item): ?>
                                <tr>
                                    <td style="width: 50px;">
                                        <?php if (!empty($item['image_url'])): ?>
                                            <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="thumbnail" class="menu-item-thumb">
                                        <?php else: ?>
                                            <div class="menu-item-placeholder"><i class="bi bi-cup-hot"></i></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-bold text-nt-dark"><?= sanitize($item['name']) ?></td>
                                    <td><span class="badge bg-light text-dark border"><?= sanitize($item['category_name']) ?></span></td>
                                    <td class="text-end fw-bold text-nt-primary">₱<?= number_format((float)$item['price'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    const DASHBOARD_DATA = {
        salesDates: <?= json_encode($salesDates) ?>,
        salesTotals: <?= json_encode($salesTotals) ?>,
        orderCounts: <?= json_encode($orderCounts) ?>,
        paymentMethods: <?= json_encode($paymentCounts) ?>
    };
</script>

<?php
$extraScripts = '
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="' . sanitize($basePath) . '/assets/js/dashboard.js"></script>
';
require_once __DIR__ . '/../includes/footer.php';
?>
