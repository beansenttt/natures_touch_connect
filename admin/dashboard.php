<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';
require_once __DIR__ . '/../config/inventory.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();
$basePath = getBasePath();
ensureEnhancedSchema($db);

$iotLatest = getLatestEnvironmentReading($db);
$iotShift  = getLiveClockedInSummary($db);
$invSummary = getIngredientInventorySummary($db);

// ============================================================================
// CUSTOM DATE-RANGE FILTER RESOLUTION (Presets + Custom From/To)
// ============================================================================
$preset = strtolower(trim((string)($_GET['range'] ?? '30d')));
$customFrom = trim((string)($_GET['from'] ?? ''));
$customTo   = trim((string)($_GET['to'] ?? ''));

$todayStr = date('Y-m-d');
$rangeFrom = date('Y-m-d', strtotime('-29 days'));
$rangeTo   = $todayStr;
$rangeLabel = 'Last 30 Days';

if ($customFrom !== '' && $customTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customTo)) {
    if ($customFrom > $customTo) {
        [$customFrom, $customTo] = [$customTo, $customFrom];
    }
    $rangeFrom = $customFrom;
    $rangeTo   = $customTo;
    $preset    = 'custom';
    $rangeLabel = date('M j, Y', strtotime($rangeFrom)) . ' – ' . date('M j, Y', strtotime($rangeTo));
} else {
    switch ($preset) {
        case 'today':
            $rangeFrom = $todayStr;
            $rangeTo   = $todayStr;
            $rangeLabel = 'Today';
            break;
        case '7d':
            $rangeFrom = date('Y-m-d', strtotime('-6 days'));
            $rangeTo   = $todayStr;
            $rangeLabel = 'Last 7 Days';
            break;
        case 'month':
            $rangeFrom = date('Y-m-01');
            $rangeTo   = $todayStr;
            $rangeLabel = date('F Y');
            break;
        case 'all':
            $rangeFrom = '2020-01-01';
            $rangeTo   = $todayStr;
            $rangeLabel = 'All Time';
            break;
        default:
            $preset = '30d';
            $rangeFrom = date('Y-m-d', strtotime('-29 days'));
            $rangeTo   = $todayStr;
            $rangeLabel = 'Last 30 Days';
            break;
    }
}

$rangeStartDt = $rangeFrom . ' 00:00:00';
$rangeEndDt   = $rangeTo . ' 23:59:59';

// ============================================================================
// CSV EXPORT: FILTERED SALES REPORT
// ============================================================================
if (trim((string)($_GET['export'] ?? '')) === 'sales_csv') {
    checkRateLimit('admin_csv_export', 20, 60);
    logAuditEvent(
        'POS',
        'SALES_REPORT_EXPORT_CSV',
        sprintf("Administrator @%s exported Sales Report CSV (%s to %s).", $_SESSION['username'] ?? 'admin', $rangeFrom, $rangeTo),
        'INFO',
        "sales_{$rangeFrom}_to_{$rangeTo}.csv"
    );

    $expStmt = $db->prepare("
        SELECT o.order_ref, o.created_at, COALESCE(u.full_name, 'Staff Cashier') AS cashier_name,
               o.status, o.order_type, COALESCE(o.table_number, '') AS table_number,
               o.subtotal, o.discount, o.discount_type, COALESCE(o.discount_id_ref, '') AS discount_id_ref,
               o.tax, o.total, o.payment_method, COALESCE(o.payment_reference, '') AS payment_reference,
               o.amount_tendered, o.change_amount, COALESCE(o.void_reason, '') AS void_reason
        FROM orders o
        LEFT JOIN users u ON o.cashier_id = u.id
        WHERE o.created_at BETWEEN ? AND ?
        ORDER BY o.created_at DESC, o.id DESC
    ");
    $expStmt->execute([$rangeStartDt, $rangeEndDt]);
    $expRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="natures_touch_sales_' . $rangeFrom . '_to_' . $rangeTo . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Order Ref', 'Date & Time (PST)', 'Cashier', 'Status', 'Order Type', 'Table #',
        'Subtotal (PHP)', 'Discount (PHP)', 'Discount Type', 'Discount ID Ref',
        'Tax (PHP)', 'Total (PHP)', 'Payment Method', 'GCash Ref #',
        'Amount Tendered', 'Change', 'Void/Refund Reason'
    ]);
    foreach ($expRows as $r) {
        fputcsv($out, [
            csvSafeCell($r['order_ref']), csvSafeCell($r['created_at']), csvSafeCell($r['cashier_name']), strtoupper((string)$r['status']),
            $r['order_type'] === 'take_out' ? 'Take-Out' : 'Dine-In', csvSafeCell($r['table_number']),
            number_format((float)$r['subtotal'], 2, '.', ''),
            number_format((float)$r['discount'], 2, '.', ''),
            csvSafeCell($r['discount_type']), csvSafeCell($r['discount_id_ref']),
            number_format((float)$r['tax'], 2, '.', ''),
            number_format((float)$r['total'], 2, '.', ''),
            strtoupper((string)$r['payment_method']), csvSafeCell($r['payment_reference']),
            number_format((float)$r['amount_tendered'], 2, '.', ''),
            number_format((float)$r['change_amount'], 2, '.', ''),
            csvSafeCell($r['void_reason'])
        ]);
    }
    fclose($out);
    exit;
}

// ============================================================================
// 1. CORE KPI METRICS (Excludes voided / refunded orders from revenue)
// ============================================================================
$todaySales = (float)$db->query("SELECT COALESCE(SUM(total), 0) FROM orders WHERE status = 'completed' AND DATE(created_at) = CURDATE()")->fetchColumn();
$weeklyRevenue = (float)$db->query("SELECT COALESCE(SUM(total), 0) FROM orders WHERE status = 'completed' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn();
$totalOrders = (int)$db->query("SELECT COUNT(*) FROM orders WHERE status = 'completed'")->fetchColumn();
$voidedOrdersCount = (int)$db->query("SELECT COUNT(*) FROM orders WHERE status != 'completed'")->fetchColumn();
$activeItems = (int)$db->query("SELECT COUNT(*) FROM menu_items WHERE is_available = 1 AND is_deleted = 0")->fetchColumn();

// Range-filtered Summary (Revenue, Completed Orders, AOV, Total Discounts)
$rangeAggStmt = $db->prepare("
    SELECT
        COUNT(CASE WHEN status = 'completed' THEN 1 END) AS completed_count,
        COUNT(CASE WHEN status != 'completed' THEN 1 END) AS voided_count,
        COALESCE(SUM(CASE WHEN status = 'completed' THEN total ELSE 0 END), 0) AS range_revenue,
        COALESCE(SUM(CASE WHEN status = 'completed' THEN discount ELSE 0 END), 0) AS range_discounts
    FROM orders
    WHERE created_at BETWEEN ? AND ?
");
$rangeAggStmt->execute([$rangeStartDt, $rangeEndDt]);
$rangeAgg = $rangeAggStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$rangeCompleted = (int)($rangeAgg['completed_count'] ?? 0);
$rangeVoided    = (int)($rangeAgg['voided_count'] ?? 0);
$rangeRevenue   = (float)($rangeAgg['range_revenue'] ?? 0);
$rangeDiscounts = (float)($rangeAgg['range_discounts'] ?? 0);
$rangeAov       = $rangeCompleted > 0 ? round($rangeRevenue / $rangeCompleted, 2) : 0.0;

// 2. Daily Sales Trajectory for Selected Date Range
$trajStmt = $db->prepare("
    SELECT DATE(created_at) AS sale_date, COALESCE(SUM(total), 0) AS daily_total, COUNT(*) AS order_count
    FROM orders
    WHERE status = 'completed' AND created_at BETWEEN ? AND ?
    GROUP BY DATE(created_at)
    ORDER BY sale_date ASC
");
$trajStmt->execute([$rangeStartDt, $rangeEndDt]);
$salesData = $trajStmt->fetchAll(PDO::FETCH_ASSOC);

$salesDates = [];
$salesTotals = [];
$orderCounts = [];
foreach ($salesData as $row) {
    $salesDates[] = date('M d', strtotime($row['sale_date']));
    $salesTotals[] = (float)$row['daily_total'];
    $orderCounts[] = (int)$row['order_count'];
}

// 3. Payment Method Breakdown (Count + Peso Revenue for Selected Range)
$payStmt = $db->prepare("
    SELECT payment_method, COUNT(*) AS cnt, COALESCE(SUM(total), 0) AS rev
    FROM orders
    WHERE status = 'completed' AND created_at BETWEEN ? AND ?
    GROUP BY payment_method
");
$payStmt->execute([$rangeStartDt, $rangeEndDt]);
$paymentCounts = ['cash' => 0, 'gcash' => 0];
$paymentRevenue = ['cash' => 0.0, 'gcash' => 0.0];
foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $m = strtolower((string)$row['payment_method']);
    if (isset($paymentCounts[$m])) {
        $paymentCounts[$m] = (int)$row['cnt'];
        $paymentRevenue[$m] = (float)$row['rev'];
    }
}

// 4. Top 10 Best-Sellers (Selected Date Range)
$topStmt = $db->prepare("
    SELECT oi.menu_item_id, m.name AS item_name, c.name AS category_name,
           SUM(oi.quantity) AS units_sold, COALESCE(SUM(oi.line_total), 0) AS gross_rev,
           m.track_stock, m.stock_qty, m.low_stock_threshold
    FROM order_items oi
    JOIN orders o ON o.id = oi.order_id
    JOIN menu_items m ON m.id = oi.menu_item_id
    JOIN categories c ON c.id = m.category_id
    WHERE o.status = 'completed' AND o.created_at BETWEEN ? AND ?
    GROUP BY oi.menu_item_id, m.name, c.name, m.track_stock, m.stock_qty, m.low_stock_threshold
    ORDER BY units_sold DESC, gross_rev DESC
    LIMIT 10
");
$topStmt->execute([$rangeStartDt, $rangeEndDt]);
$topSellers = $topStmt->fetchAll(PDO::FETCH_ASSOC);

// 5. Category Revenue Breakdown (Selected Date Range)
$catStmt = $db->prepare("
    SELECT c.name AS category_name, SUM(oi.quantity) AS units_sold, COALESCE(SUM(oi.line_total), 0) AS cat_rev
    FROM order_items oi
    JOIN orders o ON o.id = oi.order_id
    JOIN menu_items m ON m.id = oi.menu_item_id
    JOIN categories c ON c.id = m.category_id
    WHERE o.status = 'completed' AND o.created_at BETWEEN ? AND ?
    GROUP BY c.id, c.name
    ORDER BY cat_rev DESC
");
$catStmt->execute([$rangeStartDt, $rangeEndDt]);
$categoryBreakdown = $catStmt->fetchAll(PDO::FETCH_ASSOC);
$catTotalRev = array_sum(array_map(static fn($r) => (float)$r['cat_rev'], $categoryBreakdown));

// 6. Peak Hours Distribution (08:00 to 22:00)
$hourStmt = $db->prepare("
    SELECT HOUR(created_at) AS hr, COUNT(*) AS cnt, COALESCE(SUM(total), 0) AS rev
    FROM orders
    WHERE status = 'completed' AND created_at BETWEEN ? AND ?
    GROUP BY HOUR(created_at)
    ORDER BY hr ASC
");
$hourStmt->execute([$rangeStartDt, $rangeEndDt]);
$hourMap = [];
foreach ($hourStmt->fetchAll(PDO::FETCH_ASSOC) as $hrRow) {
    $hourMap[(int)$hrRow['hr']] = ['cnt' => (int)$hrRow['cnt'], 'rev' => (float)$hrRow['rev']];
}
$peakHourLabels = [];
$peakHourCounts = [];
$busiestHourLabel = '—';
$busiestHourOrders = 0;
for ($h = 9; $h <= 22; $h++) {
    $lbl = date('g A', mktime($h, 0, 0));
    $c = $hourMap[$h]['cnt'] ?? 0;
    $peakHourLabels[] = $lbl;
    $peakHourCounts[] = $c;
    if ($c > $busiestHourOrders) {
        $busiestHourOrders = $c;
        $busiestHourLabel = $lbl;
    }
}

// 7. Climate-vs-Sales Insight (IoT DHT22 + POS Order Correlation)
$climateInsight = [
    'has_data' => false,
    'warm_orders' => 0,
    'warm_cold_drinks' => 0,
    'cool_orders' => 0,
    'cool_cold_drinks' => 0,
    'warm_avg_temp' => null,
    'cool_avg_temp' => null,
];
try {
    $climRows = $db->query("
        SELECT
            DATE(e.recorded_at) AS day_key,
            AVG(e.temperature_c) AS avg_temp
        FROM iot_environment_logs e
        GROUP BY DATE(e.recorded_at)
    ")->fetchAll(PDO::FETCH_KEY_PAIR);

    if (!empty($climRows)) {
        $daySales = $db->query("
            SELECT
                DATE(o.created_at) AS day_key,
                COUNT(DISTINCT o.id) AS ord_cnt,
                SUM(CASE WHEN LOWER(c.name) REGEXP 'coffee|milk tea|frappe|fruit|juice|refresher' THEN oi.quantity ELSE 0 END) AS drink_qty
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            JOIN menu_items m ON m.id = oi.menu_item_id
            JOIN categories c ON c.id = m.category_id
            WHERE o.status = 'completed'
            GROUP BY DATE(o.created_at)
        ")->fetchAll(PDO::FETCH_ASSOC);

        $warmTemps = [];
        $coolTemps = [];
        foreach ($daySales as $ds) {
            $dk = (string)$ds['day_key'];
            if (!isset($climRows[$dk])) continue;
            $avgT = (float)$climRows[$dk];
            $climateInsight['has_data'] = true;
            if ($avgT >= 29.0) {
                $climateInsight['warm_orders'] += (int)$ds['ord_cnt'];
                $climateInsight['warm_cold_drinks'] += (int)$ds['drink_qty'];
                $warmTemps[] = $avgT;
            } else {
                $climateInsight['cool_orders'] += (int)$ds['ord_cnt'];
                $climateInsight['cool_cold_drinks'] += (int)$ds['drink_qty'];
                $coolTemps[] = $avgT;
            }
        }
        if (!empty($warmTemps)) $climateInsight['warm_avg_temp'] = round(array_sum($warmTemps) / count($warmTemps), 1);
        if (!empty($coolTemps)) $climateInsight['cool_avg_temp'] = round(array_sum($coolTemps) / count($coolTemps), 1);
    }
} catch (\Throwable $ce) {
    // Graceful degradation if IoT table is empty
}

// 8. Detailed Data for Interactive KPI Card Modals
$todayOrders = $db->query("
    SELECT o.*, u.full_name AS cashier_name
    FROM orders o
    JOIN users u ON o.cashier_id = u.id
    WHERE DATE(o.created_at) = CURDATE()
    ORDER BY o.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$weeklyBreakdown = $db->query("
    SELECT DATE(created_at) AS sale_date, COALESCE(SUM(total), 0) AS daily_total, COUNT(*) AS order_count
    FROM orders
    WHERE status = 'completed' AND created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    GROUP BY DATE(created_at)
    ORDER BY sale_date DESC
")->fetchAll(PDO::FETCH_ASSOC);

$allOrders = $db->query("
    SELECT o.*, u.full_name AS cashier_name
    FROM orders o
    JOIN users u ON o.cashier_id = u.id
    ORDER BY o.created_at DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

$activeMenuItems = $db->query("
    SELECT m.*, c.name AS category_name
    FROM menu_items m
    JOIN categories c ON m.category_id = c.id
    WHERE m.is_available = 1 AND m.is_deleted = 0
    ORDER BY c.sort_order, m.name
")->fetchAll(PDO::FETCH_ASSOC);

$recentPreviewOrders = array_slice($allOrders, 0, 8);
$csrfToken = generateCsrfToken();

$pageTitle = "Dashboard";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Header Banner -->
    <div class="admin-page-header d-flex flex-column flex-xl-row justify-content-between align-items-xl-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                <h2 class="mb-0">Store Overview</h2>
                <span class="badge nt-badge-success rounded-pill px-2 py-1" style="font-size: 0.68rem;">
                    <span class="admin-live-dot" aria-hidden="true"></span>Live
                </span>
            </div>
            <p class="text-nt-muted small mb-0">Real-time cafe sales, inventory alerts, and analytics &bull; Select any metric card to inspect details.</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <a href="<?= sanitize($basePath) ?>/admin/dashboard.php?export=sales_csv&amp;from=<?= urlencode($rangeFrom) ?>&amp;to=<?= urlencode($rangeTo) ?>" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-file-earmark-spreadsheet me-1 text-nt-primary"></i> Export Sales CSV
            </a>
            <a href="<?= sanitize($basePath) ?>/admin/manage_inventory.php" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-box-seam me-1"></i> Inventory
                <?php if ($invSummary['alert_count'] > 0): ?>
                    <span class="badge bg-danger rounded-pill ms-1"><?= $invSummary['alert_count'] ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= sanitize($basePath) ?>/admin/iot_monitor.php" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-cpu me-1"></i> IoT &amp; Attendance
            </a>
            <a href="<?= sanitize($basePath) ?>/pos/terminal.php" class="btn btn-garden btn-sm text-nowrap">
                <i class="bi bi-calculator me-1"></i> Open POS
            </a>
        </div>
    </div>

    <!-- Custom Date-Range Analytics Filter Bar -->
    <form method="GET" action="" class="nt-date-range-bar mb-4 admin-anim-1 d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-2">
        <div class="d-flex align-items-center gap-1 flex-wrap">
            <span class="small fw-semibold text-nt-muted me-1"><i class="bi bi-calendar-range text-nt-primary me-1"></i>Period:</span>
            <?php foreach (['today' => 'Today', '7d' => '7 Days', '30d' => '30 Days', 'month' => 'This Month', 'all' => 'All Time'] as $pKey => $pLbl): ?>
                <a href="?range=<?= $pKey ?>" class="btn btn-xs <?= $preset === $pKey ? 'btn-garden' : 'btn-outline-garden-dark' ?> rounded-pill px-2">
                    <?= $pLbl ?>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <div class="input-group input-group-sm" style="width: auto;">
                <span class="input-group-text small">From</span>
                <input type="date" name="from" class="form-control form-control-sm" value="<?= sanitize($rangeFrom) ?>" aria-label="Report start date">
            </div>
            <div class="input-group input-group-sm" style="width: auto;">
                <span class="input-group-text small">To</span>
                <input type="date" name="to" class="form-control form-control-sm" value="<?= sanitize($rangeTo) ?>" aria-label="Report end date">
            </div>
            <button type="submit" class="btn btn-garden btn-sm text-nowrap"><i class="bi bi-funnel me-1"></i>Apply</button>
        </div>
    </form>

    <?php if ($invSummary['alert_count'] > 0): ?>
    <!-- Low-Stock Ingredient Alert Strip -->
    <div class="card card-garden mb-4 border-warning admin-anim-1" style="border-left: 4px solid var(--nt-warning) !important;">
        <div class="card-body py-2 px-3 d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="badge nt-badge-danger rounded-pill"><i class="bi bi-exclamation-triangle-fill me-1"></i>Ingredient Stock Alert</span>
                <span class="small text-nt-dark fw-semibold"><?= $invSummary['out_of_stock_count'] ?> out of stock &bull; <?= $invSummary['low_stock_count'] ?> low stock:</span>
                <?php foreach (array_slice($invSummary['low_items'], 0, 5) as $li): ?>
                    <span class="badge bg-warm-surface border text-nt-dark rounded-pill small font-monospace">
                        <?= sanitize($li['name']) ?> (<?= (int)$li['stock_qty'] ?>)
                    </span>
                <?php endforeach; ?>
                <?php if (count($invSummary['low_items']) > 5): ?>
                    <span class="small text-nt-muted">+<?= count($invSummary['low_items']) - 5 ?> more</span>
                <?php endif; ?>
            </div>
            <a href="<?= sanitize($basePath) ?>/admin/manage_inventory.php" class="btn btn-sm btn-garden text-nowrap flex-shrink-0">
                Manage Ingredients <i class="bi bi-arrow-right ms-1"></i>
            </a>
        </div>
    </div>
    <?php endif; ?>

    <!-- 4 Interactive KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive sales admin-anim-1" data-bs-toggle="modal" data-bs-target="#todaySalesModal" role="button" tabindex="0" title="Click to view today's orders">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Today's Sales</div>
                        <div class="kpi-metric-value" data-countup="<?= number_format($todaySales, 2, '.', '') ?>" data-prefix="₱" data-decimals="2">₱<?= number_format($todaySales, 2) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-cash-coin"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>Today's Orders (<?= count($todayOrders) ?>)</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive revenue admin-anim-2" data-bs-toggle="modal" data-bs-target="#weeklyRevenueModal" role="button" tabindex="0" title="Click to view weekly breakdown">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Period Revenue</div>
                        <div class="kpi-metric-value" data-countup="<?= number_format($rangeRevenue, 2, '.', '') ?>" data-prefix="₱" data-decimals="2">₱<?= number_format($rangeRevenue, 2) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-graph-up-arrow"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span class="text-truncate"><?= sanitize($rangeLabel) ?> &bull; AOV ₱<?= number_format($rangeAov, 0) ?></span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive orders admin-anim-3" data-bs-toggle="modal" data-bs-target="#totalOrdersModal" role="button" tabindex="0" title="Click to view all transactions">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Completed Orders</div>
                        <div class="kpi-metric-value" data-countup="<?= $totalOrders ?>" data-decimals="0"><?= number_format($totalOrders) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-receipt"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span><?= $rangeCompleted ?> in period<?= $voidedOrdersCount > 0 ? " &bull; {$voidedOrdersCount} void/ref" : '' ?></span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="kpi-card-interactive items admin-anim-4" data-bs-toggle="modal" data-bs-target="#activeItemsModal" role="button" tabindex="0" title="Click to view active dishes & drinks">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-2">Active Items</div>
                        <div class="kpi-metric-value" data-countup="<?= $activeItems ?>" data-decimals="0"><?= number_format($activeItems) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-menu-button-wide"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>Active Catalog (<?= count($activeMenuItems) ?>)</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Live IoT & RFID Attendance Glance Strip -->
    <div class="row g-3 mb-4">
        <div class="col-12 col-lg-6 admin-anim-5">
            <a href="<?= sanitize($basePath) ?>/admin/iot_monitor.php#climate" class="iot-glance-card">
                <div class="d-flex align-items-center gap-3 min-w-0">
                    <div class="iot-glance-icon climate"><i class="bi bi-thermometer-half"></i></div>
                    <div class="min-w-0">
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="kpi-metric-label mb-0">Garden Climate (ESP32)</span>
                            <span class="badge <?= $iotLatest['online'] ? 'nt-badge-success' : 'nt-badge-neutral' ?> rounded-pill" style="font-size: 0.65rem;">
                                <?= $iotLatest['online'] ? 'Online' : 'Standby' ?>
                            </span>
                        </div>
                        <div class="d-flex align-items-baseline gap-3 flex-wrap">
                            <?php if ($iotLatest['has_reading']): ?>
                                <span class="iot-glance-value font-monospace tabular-nums"><?= number_format((float)$iotLatest['temperature_c'], 1) ?>&deg;C</span>
                                <span class="iot-glance-sub font-monospace tabular-nums"><i class="bi bi-droplet-half text-nt-primary me-1"></i><?= number_format((float)$iotLatest['humidity_pct'], 1) ?>% RH</span>
                                <span class="badge nt-badge-<?= sanitize((string)$iotLatest['comfort']['tone']) ?> rounded-pill"><?= sanitize((string)$iotLatest['comfort']['label']) ?></span>
                            <?php else: ?>
                                <span class="iot-glance-value font-monospace tabular-nums text-nt-muted">--.-&deg;C</span>
                                <span class="small text-nt-muted">Waiting for first DHT22 reading</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <span class="iot-glance-arrow" aria-hidden="true"><i class="bi bi-arrow-right"></i></span>
            </a>
        </div>
        <div class="col-12 col-lg-6 admin-anim-6">
            <a href="<?= sanitize($basePath) ?>/admin/iot_monitor.php#attendance" class="iot-glance-card">
                <div class="d-flex align-items-center gap-3 min-w-0">
                    <div class="iot-glance-icon attendance"><i class="bi bi-person-vcard-fill"></i></div>
                    <div class="min-w-0">
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="kpi-metric-label mb-0">RFID Staff On Duty</span>
                            <span class="badge nt-badge-sage rounded-pill font-monospace" style="font-size: 0.68rem;">
                                IN: <?= (int)$iotShift['in_count'] ?>/<?= (int)$iotShift['enrolled_count'] ?>
                            </span>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <?php if (!empty($iotShift['on_duty'])): ?>
                                <?php foreach (array_slice($iotShift['on_duty'], 0, 3) as $onStaff): ?>
                                    <span class="badge bg-warm-surface border text-nt-dark rounded-pill fw-semibold">
                                        <span class="avail-dot" aria-hidden="true"></span><?= sanitize((string)$onStaff['full_name']) ?>
                                    </span>
                                <?php endforeach; ?>
                                <?php if (count($iotShift['on_duty']) > 3): ?>
                                    <span class="small text-nt-muted">+<?= count($iotShift['on_duty']) - 3 ?> more</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="small text-nt-muted">No staff clocked in yet today &bull; Tap RFID card to log shift</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <span class="iot-glance-arrow" aria-hidden="true"><i class="bi bi-arrow-right"></i></span>
            </a>
        </div>
    </div>

    <!-- Primary Charts Row: Revenue Trajectory + Cash vs GCash (Count & Peso Totals) -->
    <div class="row g-3 mb-4">
        <div class="col-lg-8 admin-anim-5">
            <div class="card card-garden h-100">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center gap-2 flex-wrap">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-graph-up me-2 text-nt-primary"></i>Revenue Trajectory (<?= sanitize($rangeLabel) ?>)
                    </h5>
                    <div class="d-flex align-items-center gap-2">
                        <?php if ($rangeDiscounts > 0): ?>
                            <span class="badge nt-badge-gold rounded-pill font-monospace">Discounts: ₱<?= number_format($rangeDiscounts, 2) ?></span>
                        <?php endif; ?>
                        <span class="badge nt-badge-sage rounded-pill text-nowrap">Daily Trend</span>
                    </div>
                </div>
                <div class="card-body p-4">
                    <div style="height: 280px;">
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
                    <div style="height: 205px; width: 100%;" class="d-flex justify-content-center align-items-center">
                        <canvas id="paymentChart"></canvas>
                    </div>
                    <div class="row g-2 mt-3 w-100 border-top pt-3 text-center" style="border-color: var(--nt-border-subtle) !important;">
                        <div class="col-6">
                            <span class="small text-nt-muted d-block">Cash (<?= $paymentCounts['cash'] ?>)</span>
                            <span class="fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format($paymentRevenue['cash'], 2) ?></span>
                        </div>
                        <div class="col-6 border-start" style="border-color: var(--nt-border-subtle) !important;">
                            <span class="small text-nt-muted d-block">GCash (<?= $paymentCounts['gcash'] ?>)</span>
                            <span class="fw-bold text-nt-wood font-monospace tabular-nums">₱<?= number_format($paymentRevenue['gcash'], 2) ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Analytics Row 2: Top Best-Sellers + Category Breakdown + Peak Hours & Climate Insight -->
    <div class="row g-3 mb-4">
        <!-- Top 10 Best-Sellers -->
        <div class="col-12 col-xl-5">
            <div class="card card-garden h-100">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center gap-2">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-trophy me-2 text-nt-gold"></i>Top Selling Items
                    </h5>
                    <span class="badge nt-badge-sage rounded-pill"><?= sanitize($rangeLabel) ?></span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">#</th>
                                    <th>Item</th>
                                    <th class="text-end">Sold</th>
                                    <th class="pe-3 text-end">Revenue</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($topSellers)): ?>
                                    <tr><td colspan="4" class="text-center py-4 text-nt-muted small">No completed sales in this period yet.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($topSellers as $idx => $ts):
                                        $isLowTop = ((int)$ts['track_stock'] === 1 && (int)$ts['stock_qty'] <= (int)$ts['low_stock_threshold']);
                                    ?>
                                    <tr>
                                        <td class="ps-3 fw-bold font-monospace text-nt-muted"><?= $idx + 1 ?></td>
                                        <td>
                                            <div class="fw-semibold text-nt-dark small"><?= sanitize($ts['item_name']) ?></div>
                                            <div class="d-flex align-items-center gap-1">
                                                <span class="text-nt-muted" style="font-size: 0.7rem;"><?= sanitize($ts['category_name']) ?></span>
                                                <?php if ($isLowTop): ?>
                                                    <span class="badge nt-badge-danger rounded-pill" style="font-size: 0.62rem;">Low: <?= (int)$ts['stock_qty'] ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="text-end font-monospace fw-semibold tabular-nums"><?= (int)$ts['units_sold'] ?></td>
                                        <td class="pe-3 text-end font-monospace fw-bold text-nt-primary tabular-nums">₱<?= number_format((float)$ts['gross_rev'], 2) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Category Revenue Breakdown -->
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card card-garden h-100">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-layers me-2 text-nt-primary"></i>By Category
                    </h5>
                </div>
                <div class="card-body p-3">
                    <?php if (empty($categoryBreakdown)): ?>
                        <div class="text-center py-5 text-nt-muted small">No category sales yet.</div>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-3">
                            <?php foreach ($categoryBreakdown as $cb):
                                $cRev = (float)$cb['cat_rev'];
                                $share = $catTotalRev > 0 ? round(($cRev / $catTotalRev) * 100, 1) : 0;
                            ?>
                            <div>
                                <div class="d-flex justify-content-between align-items-baseline mb-1">
                                    <span class="small fw-semibold text-nt-dark text-truncate pe-2"><?= sanitize($cb['category_name']) ?></span>
                                    <span class="small font-monospace fw-bold text-nt-primary text-nowrap">₱<?= number_format($cRev, 0) ?></span>
                                </div>
                                <div class="nt-stat-bar-track mb-1">
                                    <div class="nt-stat-bar-fill" style="width: <?= max(4, min(100, $share)) ?>%;"></div>
                                </div>
                                <div class="d-flex justify-content-between text-nt-muted" style="font-size: 0.7rem;">
                                    <span><?= (int)$cb['units_sold'] ?> items</span>
                                    <span class="font-monospace"><?= $share ?>%</span>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Peak Hours + Climate-vs-Sales Insight -->
        <div class="col-12 col-md-6 col-xl-4 d-flex flex-column gap-3">
            <div class="card card-garden flex-grow-1">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-clock me-2 text-nt-primary"></i>Peak Order Hours
                    </h5>
                    <span class="badge nt-badge-gold rounded-pill font-monospace">Peak: <?= sanitize($busiestHourLabel) ?></span>
                </div>
                <div class="card-body p-3">
                    <div style="height: 155px;">
                        <canvas id="peakHoursChart"></canvas>
                    </div>
                </div>
            </div>

            <div class="card card-garden">
                <div class="card-body p-3">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="small fw-bold text-nt-dark"><i class="bi bi-brightness-high-fill text-nt-gold me-1"></i>Garden Climate vs. Beverage Sales</span>
                        <span class="badge nt-badge-sage rounded-pill" style="font-size: 0.65rem;">IoT + POS</span>
                    </div>
                    <?php if ($climateInsight['has_data']): ?>
                        <div class="row g-2 text-center">
                            <div class="col-6">
                                <div class="p-2 rounded-3 bg-warm-surface border">
                                    <div class="small text-nt-muted">Warm Days (&ge;29&deg;C)</div>
                                    <div class="fw-bold font-monospace text-nt-wood"><?= (int)$climateInsight['warm_cold_drinks'] ?> drinks</div>
                                    <div class="text-nt-muted" style="font-size: 0.7rem;"><?= (int)$climateInsight['warm_orders'] ?> orders<?= $climateInsight['warm_avg_temp'] !== null ? " &bull; avg {$climateInsight['warm_avg_temp']}°C" : '' ?></div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="p-2 rounded-3 bg-warm-surface border">
                                    <div class="small text-nt-muted">Cool Days (&lt;29&deg;C)</div>
                                    <div class="fw-bold font-monospace text-nt-primary"><?= (int)$climateInsight['cool_cold_drinks'] ?> drinks</div>
                                    <div class="text-nt-muted" style="font-size: 0.7rem;"><?= (int)$climateInsight['cool_orders'] ?> orders<?= $climateInsight['cool_avg_temp'] !== null ? " &bull; avg {$climateInsight['cool_avg_temp']}°C" : '' ?></div>
                                </div>
                            </div>
                        </div>
                    <?php else: ?>
                        <p class="small text-nt-muted mb-0">Correlates daily ESP32 DHT22 temperature logs with beverage order volume once both sensor telemetry and POS orders overlap on the same date.</p>
                    <?php endif; ?>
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
            <button type="button" class="btn btn-sm btn-outline-garden-dark rounded-pill px-3 text-nowrap flex-shrink-0" data-bs-toggle="modal" data-bs-target="#totalOrdersModal">
                View All <i class="bi bi-arrow-right ms-1"></i>
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-garden table-hover align-middle mb-0" id="recentPosTable">
                    <thead>
                        <tr>
                            <th class="ps-4">Order Ref</th>
                            <th>Cashier</th>
                            <th>Service / Payment</th>
                            <th>Status</th>
                            <th>Date &amp; Time</th>
                            <th class="text-end">Total</th>
                            <th class="pe-4 text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentPreviewOrders)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-nt-muted">No recent POS orders recorded yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($recentPreviewOrders as $ord):
                                $ordStatus = (string)($ord['status'] ?? 'completed');
                                $stBadge = $ordStatus === 'completed' ? 'nt-badge-success' : ($ordStatus === 'refunded' ? 'nt-badge-gold' : 'nt-badge-danger');
                                $svcLabel = ($ord['order_type'] ?? 'dine_in') === 'take_out' ? 'Take-Out' : 'Dine-In';
                            ?>
                                <tr class="recent-pos-row">
                                    <td class="rpos-td-ref ps-4 fw-bold text-nt-dark font-monospace text-nowrap">
                                        <?= sanitize($ord['order_ref']) ?>
                                        <?php if (!empty($ord['table_number'])): ?>
                                            <span class="badge bg-warm-surface border text-nt-muted ms-1" style="font-size: 0.65rem;">T#<?= sanitize($ord['table_number']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="rpos-td-cashier text-nt-dark text-nowrap"><?= sanitize($ord['cashier_name']) ?></td>
                                    <td class="rpos-td-meta text-nowrap">
                                        <span class="badge nt-badge-sage rounded-pill me-1"><?= $svcLabel ?></span>
                                        <span class="badge rounded-pill <?= strtolower($ord['payment_method']) === 'cash' ? 'nt-badge-success' : 'nt-badge-gold' ?>">
                                            <?= ucfirst(sanitize($ord['payment_method'])) ?>
                                        </span>
                                        <span class="badge rounded-pill <?= $stBadge ?> text-uppercase d-inline d-lg-none ms-1" style="font-size: 0.65rem;"><?= sanitize($ordStatus) ?></span>
                                        <?php if (!empty($ord['payment_reference'])): ?>
                                            <span class="small font-monospace text-nt-muted ms-1"><?= sanitize($ord['payment_reference']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="rpos-td-status text-nowrap">
                                        <span class="badge rounded-pill <?= $stBadge ?> text-uppercase" style="font-size: 0.68rem;"><?= sanitize($ordStatus) ?></span>
                                    </td>
                                    <td class="rpos-td-time text-nt-muted small font-monospace tabular-nums text-nowrap"><?= date('M j, h:i A', strtotime($ord['created_at'])) ?></td>
                                    <td class="rpos-td-total text-end fw-bold font-monospace tabular-nums text-nowrap <?= $ordStatus !== 'completed' ? 'text-decoration-line-through text-nt-muted' : 'text-nt-primary' ?>">
                                        ₱<?= number_format((float)$ord['total'], 2) ?>
                                    </td>
                                    <td class="rpos-td-action pe-4 text-end text-nowrap">
                                        <?php if ($ordStatus === 'completed'): ?>
                                            <button type="button" class="btn btn-xs btn-outline-danger text-nowrap d-inline-flex align-items-center gap-1"
                                                    onclick="adminVoidOrder(<?= (int)$ord['id'] ?>, <?= htmlspecialchars(json_encode($ord['order_ref']), ENT_QUOTES, 'UTF-8') ?>, <?= (float)$ord['total'] ?>)">
                                                <i class="bi bi-x-circle"></i><span>Void</span>
                                            </button>
                                        <?php else: ?>
                                            <span class="small text-nt-muted fst-italic" title="<?= sanitize((string)($ord['void_reason'] ?? '')) ?>">
                                                <?= sanitize(mb_strimwidth((string)($ord['void_reason'] ?? 'Voided'), 0, 20, '…')) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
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
                <?php
                    $todayCompletedOrders = array_filter($todayOrders, static fn($o) => ($o['status'] ?? 'completed') === 'completed');
                    $todayCompletedCount = count($todayCompletedOrders);
                ?>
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
                            <span class="fs-4 fw-bold text-nt-dark font-monospace tabular-nums"><?= $todayCompletedCount ?></span>
                        </div>
                    </div>
                    <div class="col-sm-4">
                        <div class="p-3 bg-white rounded-3 text-center border">
                            <span class="small text-nt-muted d-block">Average Ticket</span>
                            <span class="fs-4 fw-bold text-nt-dark font-monospace tabular-nums">
                                ₱<?= $todayCompletedCount > 0 ? number_format($todaySales / $todayCompletedCount, 2) : '0.00' ?>
                            </span>
                        </div>
                    </div>
                </div>

                <h6 class="fw-bold mb-3 text-nt-dark">Orders Processed Today</h6>
                <div class="table-responsive rounded-3 border overflow-hidden">
                    <table class="table table-garden table-hover align-middle table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Order Ref</th>
                                <th>Cashier</th>
                                <th>Status</th>
                                <th>Total</th>
                                <th>Payment</th>
                                <th>Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($todayOrders)): ?>
                                <tr><td colspan="6" class="text-center py-4 text-nt-muted">No orders processed yet today.</td></tr>
                            <?php else: ?>
                                <?php foreach ($todayOrders as $ord):
                                    $st = (string)($ord['status'] ?? 'completed');
                                ?>
                                    <tr>
                                        <td class="fw-bold text-nt-dark font-monospace"><?= sanitize($ord['order_ref']) ?></td>
                                        <td><?= sanitize($ord['cashier_name']) ?></td>
                                        <td><span class="badge rounded-pill <?= $st === 'completed' ? 'nt-badge-success' : 'nt-badge-danger' ?> text-uppercase" style="font-size:0.65rem;"><?= sanitize($st) ?></span></td>
                                        <td class="fw-bold text-nt-primary font-monospace tabular-nums">₱<?= number_format((float)$ord['total'], 2) ?></td>
                                        <td><span class="badge rounded-pill <?= strtolower($ord['payment_method']) === 'cash' ? 'nt-badge-success' : 'nt-badge-gold' ?>"><?= ucfirst(sanitize($ord['payment_method'])) ?></span></td>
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
                        <span class="small text-nt-muted d-block">7-Day Net Completed Revenue</span>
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
                                <tr><td colspan="3" class="text-center py-4 text-nt-muted">No sales recorded in the past 7 days.</td></tr>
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
                                <th>Discount</th>
                                <th>Total</th>
                                <th>Payment / Status</th>
                                <th>Date/Time</th>
                            </tr>
                        </thead>
                        <tbody id="transactionsTableBody">
                            <?php if (empty($allOrders)): ?>
                                <tr id="noTransactionsRow">
                                    <td colspan="7" class="text-center py-4 text-nt-muted">No transactions recorded yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($allOrders as $order):
                                    $st = (string)($order['status'] ?? 'completed');
                                ?>
                                    <tr class="transaction-row" data-date="<?= date('Y-m-d', strtotime($order['created_at'])) ?>" data-search="<?= strtolower(sanitize($order['order_ref'] . ' ' . $order['cashier_name'])) ?>">
                                        <td class="fw-bold text-nt-dark font-monospace"><?= sanitize($order['order_ref']) ?></td>
                                        <td><?= sanitize($order['cashier_name']) ?></td>
                                        <td class="font-monospace tabular-nums">₱<?= number_format((float)$order['subtotal'], 2) ?></td>
                                        <td class="font-monospace tabular-nums">₱<?= number_format((float)$order['discount'], 2) ?></td>
                                        <td class="fw-bold font-monospace tabular-nums <?= $st !== 'completed' ? 'text-decoration-line-through text-nt-muted' : 'text-nt-primary' ?>">₱<?= number_format((float)$order['total'], 2) ?></td>
                                        <td>
                                            <span class="badge rounded-pill <?= strtolower($order['payment_method']) === 'cash' ? 'nt-badge-success' : 'nt-badge-gold' ?>">
                                                <?= ucfirst(sanitize($order['payment_method'])) ?>
                                            </span>
                                            <?php if ($st !== 'completed'): ?>
                                                <span class="badge rounded-pill nt-badge-danger text-uppercase ms-1" style="font-size: 0.62rem;"><?= sanitize($st) ?></span>
                                            <?php endif; ?>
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
        basePath: <?= safeJsonForHtml($basePath) ?>,
        csrfToken: <?= safeJsonForHtml($csrfToken) ?>,
        salesDates: <?= safeJsonForHtml($salesDates) ?>,
        salesTotals: <?= safeJsonForHtml($salesTotals) ?>,
        orderCounts: <?= safeJsonForHtml($orderCounts) ?>,
        paymentMethods: <?= safeJsonForHtml($paymentCounts) ?>,
        paymentRevenue: <?= safeJsonForHtml($paymentRevenue) ?>,
        peakHourLabels: <?= safeJsonForHtml($peakHourLabels) ?>,
        peakHourCounts: <?= safeJsonForHtml($peakHourCounts) ?>
    };
</script>

<?php
$dashJsFile = __DIR__ . '/../assets/js/dashboard.js';
$dashJsVer = file_exists($dashJsFile) ? (string)filemtime($dashJsFile) : (string)time();
$extraScripts = '
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="' . sanitize($basePath) . '/assets/js/dashboard.js?v=' . $dashJsVer . '"></script>
';
require_once __DIR__ . '/../includes/footer.php';
?>
