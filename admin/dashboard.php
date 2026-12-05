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

$recentPreviewOrders = array_slice($allOrders, 0, 5);

$pageTitle = "Dashboard";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Minimalist Header Banner -->
    <div class="admin-page-header d-flex flex-column flex-xl-row justify-content-between align-items-xl-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <h2 class="mb-0">Store Overview</h2>
                <span class="badge nt-badge-success rounded-pill px-2 py-1" style="font-size: 0.68rem;">
                    <span class="admin-live-dot" aria-hidden="true"></span>Live
                </span>
            </div>
            <p class="text-nt-muted small mb-0">Real-time cafe metrics &bull; Select any metric card to inspect details.</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge bg-white text-nt-muted border px-3 py-2 shadow-2xs rounded-pill text-nowrap">
                <i class="bi bi-calendar3 me-1 text-nt-primary"></i> <?= date('M j, Y') ?>
            </span>
            <a href="<?= sanitize($basePath) ?>/admin/manage_gallery.php" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-images me-1"></i> Gallery
            </a>
            <a href="<?= sanitize($basePath) ?>/pos/terminal.php" class="btn btn-garden btn-sm text-nowrap">
                <i class="bi bi-calculator me-1"></i> Open POS
            </a>
        </div>
    </div>

    <!-- 4 Minimalist Animated KPI Cards -->
    <div class="row g-3 mb-4">
        <!-- Card 1: Today's Sales -->
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive sales admin-anim-1" data-bs-toggle="modal" data-bs-target="#todaySalesModal" role="button" tabindex="0" title="Click to view today's orders">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Today's Sales</div>
                        <div class="kpi-metric-value" data-countup="<?= number_format($todaySales, 2, '.', '') ?>" data-prefix="₱" data-decimals="2">₱<?= number_format($todaySales, 2) ?></div>
                    </div>
                    <div class="kpi-medallion">
                        <i class="bi bi-cash-coin"></i>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>Today's Orders (<?= count($todayOrders) ?>)</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <!-- Card 2: Weekly Revenue -->
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive revenue admin-anim-2" data-bs-toggle="modal" data-bs-target="#weeklyRevenueModal" role="button" tabindex="0" title="Click to view weekly breakdown">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Weekly Revenue</div>
                        <div class="kpi-metric-value" data-countup="<?= number_format($weeklyRevenue, 2, '.', '') ?>" data-prefix="₱" data-decimals="2">₱<?= number_format($weeklyRevenue, 2) ?></div>
                    </div>
                    <div class="kpi-medallion">
                        <i class="bi bi-graph-up-arrow"></i>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>7-Day Breakdown</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <!-- Card 3: Total Orders -->
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive orders admin-anim-3" data-bs-toggle="modal" data-bs-target="#totalOrdersModal" role="button" tabindex="0" title="Click to view all transactions">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Total Orders</div>
                        <div class="kpi-metric-value" data-countup="<?= $totalOrders ?>" data-decimals="0"><?= number_format($totalOrders) ?></div>
                    </div>
                    <div class="kpi-medallion">
                        <i class="bi bi-receipt"></i>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>All Transactions</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <!-- Card 4: Active Items -->
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive items admin-anim-4" data-bs-toggle="modal" data-bs-target="#activeItemsModal" role="button" tabindex="0" title="Click to view active dishes & drinks">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Active Items</div>
                        <div class="kpi-metric-value" data-countup="<?= $activeItems ?>" data-decimals="0"><?= number_format($activeItems) ?></div>
                    </div>
                    <div class="kpi-medallion">
                        <i class="bi bi-menu-button-wide"></i>
                    </div>
                </div>
                <div class="kpi-view-badge">
                    <span>Active Catalog (<?= count($activeMenuItems) ?>)</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Charts Section -->
    <div class="row g-3 mb-4">
        <div class="col-lg-8 admin-anim-5">
            <div class="card card-garden h-100">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center gap-2">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-graph-up me-2 text-nt-primary"></i>Revenue Trajectory (Last 30 Days)
                    </h5>
                    <span class="badge nt-badge-sage rounded-pill text-nowrap">Daily Trend</span>
                </div>
                <div class="card-body p-4">
                    <div style="height: 290px;">
                        <canvas id="revenueChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4 admin-anim-6">
            <div class="card card-garden h-100">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center gap-2">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark text-truncate">
                        <i class="bi bi-pie-chart me-2 text-nt-primary"></i>Payments
                    </h5>
                    <span class="badge nt-badge-gold rounded-pill text-nowrap">Cash vs GCash</span>
                </div>
                <div class="card-body p-4 d-flex flex-column align-items-center justify-content-center">
                    <div style="height: 225px; width: 100%;" class="d-flex justify-content-center align-items-center">
                        <canvas id="paymentChart"></canvas>
                    </div>
                    <div class="d-flex justify-content-center gap-4 mt-3 w-100 border-top pt-3" style="border-color: var(--nt-border-subtle) !important;">
                        <div class="text-center">
                            <span class="small text-nt-muted d-block">Cash Orders</span>
                            <span class="fw-bold text-nt-primary font-monospace fs-6 tabular-nums"><?= $paymentCounts['cash'] ?></span>
                        </div>
                        <div class="text-center">
                            <span class="small text-nt-muted d-block">GCash Orders</span>
                            <span class="fw-bold text-nt-wood font-monospace fs-6 tabular-nums"><?= $paymentCounts['gcash'] ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Clean Recent Activity Preview Card -->
    <div class="card card-garden admin-anim-6">
        <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center gap-2">
            <div>
                <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                    <i class="bi bi-clock-history me-2 text-nt-primary"></i>Recent POS Activity
                </h5>
            </div>
            <button type="button" class="btn btn-sm btn-outline-garden-dark rounded-pill px-3" data-bs-toggle="modal" data-bs-target="#totalOrdersModal">
                View All <i class="bi bi-arrow-right ms-1"></i>
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-garden table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-4">Order Ref</th>
                            <th>Cashier</th>
                            <th>Payment</th>
                            <th>Date &amp; Time</th>
                            <th class="pe-4 text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentPreviewOrders)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-4 text-nt-muted">No recent POS orders recorded yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($recentPreviewOrders as $ord): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-nt-dark font-monospace"><?= sanitize($ord['order_ref']) ?></td>
                                    <td class="text-nt-dark"><?= sanitize($ord['cashier_name']) ?></td>
                                    <td>
                                        <span class="badge rounded-pill <?= strtolower($ord['payment_method']) === 'cash' ? 'nt-badge-success' : 'nt-badge-gold' ?>">
                                            <?= ucfirst(sanitize($ord['payment_method'])) ?>
                                        </span>
                                    </td>
                                    <td class="text-nt-muted small font-monospace tabular-nums"><?= date('M j, Y h:i A', strtotime($ord['created_at'])) ?></td>
                                    <td class="pe-4 text-end fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format((float)$ord['total'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     INTERACTIVE DRILL-DOWN MODALS
     ========================================================================= -->

<!-- Modal 1: Today's Sales Details -->
<div class="modal fade" id="todaySalesModal" tabindex="-1" aria-labelledby="todaySalesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="todaySalesModalLabel">
                    <i class="bi bi-cash-coin me-2 text-nt-gold"></i>Today's Sales Breakdown
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-warm-surface">
                <div class="row g-3 mb-4">
                    <div class="col-sm-4">
                        <div class="p-3 bg-white rounded-3 text-center border">
                            <span class="small text-nt-muted d-block">Today's Revenue</span>
                            <span class="fs-4 fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format($todaySales, 2) ?></span>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 bg-white rounded-3 text-center border">
                            <span class="small text-nt-muted d-block">Orders Completed</span>
                            <span class="fs-4 fw-bold text-nt-dark font-monospace tabular-nums"><?= count($todayOrders) ?></span>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 bg-white rounded-3 text-center border">
                            <span class="small text-nt-muted d-block">Average Ticket</span>
                            <span class="fs-4 fw-bold text-nt-dark font-monospace tabular-nums">
                                ₱<?= count($todayOrders) > 0 ? number_format($todaySales / count($todayOrders), 2) : '0.00' ?>
                            </span>
                        </div>
                    </div>
                </div>

                <h6 class="fw-bold mb-3 text-nt-dark">Orders Completed Today</h6>
                <div class="table-responsive rounded-3 border overflow-hidden">
                    <table class="table table-garden table-hover align-middle table-sm mb-0">
                        <thead>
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
                                    <td colspan="5" class="text-center py-4 text-nt-muted">No orders processed yet today.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($todayOrders as $ord): ?>
                                    <tr>
                                        <td class="fw-bold text-nt-dark font-monospace"><?= sanitize($ord['order_ref']) ?></td>
                                        <td><?= sanitize($ord['cashier_name']) ?></td>
                                        <td class="fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format((float)$ord['total'], 2) ?></td>
                                        <td>
                                            <span class="badge rounded-pill <?= strtolower($ord['payment_method']) === 'cash' ? 'nt-badge-success' : 'nt-badge-gold' ?>">
                                                <?= ucfirst(sanitize($ord['payment_method'])) ?>
                                            </span>
                                        </td>
                                        <td class="text-nt-muted small font-monospace tabular-nums"><?= date('h:i A', strtotime($ord['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal 2: Weekly Revenue Details -->
<div class="modal fade" id="weeklyRevenueModal" tabindex="-1" aria-labelledby="weeklyRevenueModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header nt-modal-header-gold">
                <h5 class="modal-title fw-bold" id="weeklyRevenueModalLabel">
                    <i class="bi bi-graph-up-arrow me-2"></i>Weekly Revenue Breakdown (Last 7 Days)
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-warm-surface">
                <div class="p-3 rounded-3 border bg-white d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <span class="small text-nt-muted d-block">7-Day Gross Revenue</span>
                        <strong class="fs-4 text-nt-primary font-monospace tabular-nums">₱<?= number_format($weeklyRevenue, 2) ?></strong>
                    </div>
                    <span class="badge nt-badge-gold rounded-pill px-3 py-2 fs-6 font-monospace tabular-nums"><?= array_sum(array_column($weeklyBreakdown, 'order_count')) ?> Total Orders</span>
                </div>

                <h6 class="fw-bold mb-3 text-nt-dark">Daily Breakdown</h6>
                <div class="table-responsive rounded-3 border overflow-hidden">
                    <table class="table table-garden table-hover align-middle table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Orders Processed</th>
                                <th class="text-end">Daily Revenue</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($weeklyBreakdown)): ?>
                                <tr>
                                    <td colspan="3" class="text-center py-4 text-nt-muted">No sales recorded in the past 7 days.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($weeklyBreakdown as $day): ?>
                                    <tr>
                                        <td class="fw-semibold"><?= date('F j, Y (D)', strtotime($day['sale_date'])) ?></td>
                                        <td><span class="badge nt-badge-sage rounded-pill font-monospace"><?= $day['order_count'] ?> orders</span></td>
                                        <td class="text-end fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format((float)$day['daily_total'], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal 3: Total Orders & Transaction Log -->
<div class="modal fade" id="totalOrdersModal" tabindex="-1" aria-labelledby="totalOrdersModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header nt-modal-header-wood">
                <h5 class="modal-title fw-bold" id="totalOrdersModalLabel">
                    <i class="bi bi-receipt me-2 text-nt-gold"></i>All Orders &amp; Transaction History
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-warm-surface">
                <!-- Search and Date Filter Bar -->
                <div class="card card-garden mb-3">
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
                                <button type="button" id="btnResetFilter" class="btn btn-outline-garden-dark btn-sm">Reset</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="table-responsive rounded-3 border overflow-hidden">
                    <table class="table table-garden table-hover align-middle table-sm mb-0" id="transactionsTable">
                        <thead>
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
                                    <td colspan="7" class="text-center py-4 text-nt-muted">No transactions recorded yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($allOrders as $order): ?>
                                    <tr class="transaction-row" data-date="<?= date('Y-m-d', strtotime($order['created_at'])) ?>" data-search="<?= strtolower(sanitize($order['order_ref'] . ' ' . $order['cashier_name'])) ?>">
                                        <td class="fw-bold text-nt-dark font-monospace"><?= sanitize($order['order_ref']) ?></td>
                                        <td><?= sanitize($order['cashier_name']) ?></td>
                                        <td class="font-monospace tabular-nums">₱<?= number_format((float)$order['subtotal'], 2) ?></td>
                                        <td class="font-monospace tabular-nums">₱<?= number_format((float)$order['tax'], 2) ?></td>
                                        <td class="fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format((float)$order['total'], 2) ?></td>
                                        <td>
                                            <span class="badge rounded-pill <?= strtolower($order['payment_method']) === 'cash' ? 'nt-badge-success' : 'nt-badge-gold' ?>">
                                                <?= ucfirst(sanitize($order['payment_method'])) ?>
                                            </span>
                                        </td>
                                        <td class="text-nt-muted small font-monospace tabular-nums"><?= date('M j, Y h:i A', strtotime($order['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <span class="text-nt-muted small tabular-nums" id="transactionCount">Showing <?= count($allOrders) ?> transactions</span>
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal 4: Active Items Details -->
<div class="modal fade" id="activeItemsModal" tabindex="-1" aria-labelledby="activeItemsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header nt-modal-header-sage">
                <h5 class="modal-title fw-bold" id="activeItemsModalLabel">
                    <i class="bi bi-menu-button-wide me-2"></i>Active Menu Items Catalog
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-warm-surface">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <span class="text-nt-muted small">Dishes and beverages currently enabled for POS &amp; Public showcase.</span>
                    <a href="<?= sanitize($basePath) ?>/admin/manage_menu.php" class="btn btn-sm btn-garden">
                        <i class="bi bi-pencil-square me-1"></i> Open Menu CRUD
                    </a>
                </div>
                <div class="table-responsive rounded-3 border overflow-hidden">
                    <table class="table table-garden table-hover align-middle table-sm mb-0">
                        <thead>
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
                                    <td style="width: 56px;">
                                        <?php if (!empty($item['image_url'])): ?>
                                            <img src="<?= sanitize($basePath . $item['image_url']) ?>" alt="<?= sanitize($item['name']) ?>" class="menu-item-thumb" loading="lazy">
                                        <?php else: ?>
                                            <div class="menu-item-placeholder"><i class="bi bi-cup-hot"></i></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="fw-bold text-nt-dark"><?= sanitize($item['name']) ?></td>
                                    <td><span class="badge nt-badge-sage rounded-pill"><?= sanitize($item['category_name']) ?></span></td>
                                    <td class="text-end fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format((float)$item['price'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    const DASHBOARD_DATA = {
        basePath: <?= json_encode($basePath) ?>,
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
