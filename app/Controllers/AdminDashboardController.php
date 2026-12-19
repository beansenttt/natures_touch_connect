<?php declare(strict_types=1);

/**
 * MVC Controller: Admin Store Overview, Date-Range Analytics & Sales CSV Export
 */
class AdminDashboardController
{
    public function index(): void
    {
        require_once NT_APP_DIR . '/Models/IoTModel.php';
        require_once NT_APP_DIR . '/Models/InventoryModel.php';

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
        View::render('admin/dashboard', get_defined_vars());
    }
}
