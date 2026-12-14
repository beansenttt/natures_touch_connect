<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();
$basePath = getBasePath();

ensureAuditLogsTable($db);

// ============================================================================
// CSV EXPORT HANDLERS (Audit Trail CSV & POS Transactions CSV)
// ============================================================================
$exportType = trim((string)($_GET['export'] ?? ''));
if ($exportType === 'audit_csv') {
    logAuditEvent(
        'SECURITY',
        'AUDIT_EXPORT_CSV',
        sprintf("Administrator @%s exported the System Audit Trail to CSV.", $_SESSION['username'] ?? 'admin'),
        'INFO',
        'audit_logs.csv'
    );

    $stmt = $db->query("SELECT * FROM `audit_logs` ORDER BY `created_at` DESC, `id` DESC LIMIT 2000");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="natures_touch_audit_logs_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Event ID', 'Timestamp (Asia/Manila)', 'Username', 'Full Name', 'Role', 'Module', 'Action', 'Severity', 'Target Ref', 'Description', 'IP Address', 'User Agent', 'Metadata JSON']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'],
            $r['created_at'],
            $r['username'],
            $r['full_name'],
            $r['user_role'],
            $r['module'],
            $r['action'],
            $r['severity'],
            $r['target_ref'] ?? '',
            $r['description'],
            $r['ip_address'],
            $r['user_agent'] ?? '',
            $r['metadata_json'] ?? ''
        ]);
    }
    fclose($out);
    exit;
}

if ($exportType === 'orders_csv') {
    logAuditEvent(
        'POS',
        'ORDERS_EXPORT_CSV',
        sprintf("Administrator @%s exported POS Transaction Logs to CSV.", $_SESSION['username'] ?? 'admin'),
        'INFO',
        'pos_transactions.csv'
    );

    $stmt = $db->query("
        SELECT o.*, COALESCE(u.full_name, 'Staff Cashier') AS cashier_name, COALESCE(u.username, 'cashier') AS cashier_username,
               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS line_count
        FROM `orders` o
        LEFT JOIN `users` u ON o.cashier_id = u.id
        ORDER BY o.created_at DESC, o.id DESC
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="natures_touch_pos_transactions_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Order ID', 'Order Reference', 'Timestamp (Asia/Manila)', 'Cashier Name', 'Cashier Username', 'Items Count', 'Subtotal (PHP)', 'Tax (PHP)', 'Discount (PHP)', 'Total (PHP)', 'Payment Method', 'Amount Tendered (PHP)', 'Change (PHP)']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'],
            $r['order_ref'],
            $r['created_at'],
            $r['cashier_name'],
            $r['cashier_username'],
            $r['line_count'],
            number_format((float)$r['subtotal'], 2, '.', ''),
            number_format((float)$r['tax'], 2, '.', ''),
            number_format((float)$r['discount'], 2, '.', ''),
            number_format((float)$r['total'], 2, '.', ''),
            strtoupper((string)$r['payment_method']),
            number_format((float)$r['amount_tendered'], 2, '.', ''),
            number_format((float)$r['change_amount'], 2, '.', '')
        ]);
    }
    fclose($out);
    exit;
}

// ============================================================================
// FETCH AUDIT LOGS & SUMMARY KPIS
// ============================================================================
$auditLogs = $db->query("SELECT * FROM `audit_logs` ORDER BY `created_at` DESC, `id` DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);

$totalAuditCount = count($auditLogs);
$todayDateStr = date('Y-m-d');
$todayAuditCount = 0;
$securityAlertsCount = 0;
$catalogStaffCount = 0;

foreach ($auditLogs as $log) {
    if (str_starts_with((string)$log['created_at'], $todayDateStr)) {
        $todayAuditCount++;
    }
    if (in_array($log['module'], ['SECURITY', 'AUTH'], true) || in_array($log['severity'], ['WARNING', 'DANGER'], true)) {
        $securityAlertsCount++;
    }
    if (in_array($log['module'], ['MENU', 'STAFF', 'GALLERY', 'PROFILE'], true)) {
        $catalogStaffCount++;
    }
}

// ============================================================================
// FETCH POS TRANSACTION LOGS (FULL-HISTORY AGGREGATES + INITIAL PAGE)
// ============================================================================
$orderAgg = $db->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(total), 0) AS rev FROM `orders`")->fetch(PDO::FETCH_ASSOC);
$totalOrdersCount = (int)($orderAgg['cnt'] ?? 0);
$totalOrdersRevenue = (float)($orderAgg['rev'] ?? 0.0);
$initialPerPage = 50;
$initialTotalPages = max(1, (int)ceil($totalOrdersCount / $initialPerPage));

$ordersStmt = $db->query("
    SELECT o.*, COALESCE(u.full_name, 'Staff Cashier') AS cashier_name, COALESCE(u.username, 'cashier') AS cashier_username
    FROM `orders` o
    LEFT JOIN `users` u ON o.cashier_id = u.id
    ORDER BY o.created_at DESC, o.id DESC
    LIMIT {$initialPerPage}
");
$posOrders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);

$orderItemsMap = [];
if (!empty($posOrders)) {
    $orderIds = array_map(static fn($o) => (int)$o['id'], $posOrders);
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $oiStmt = $db->prepare("SELECT * FROM `order_items` WHERE `order_id` IN ({$placeholders}) ORDER BY `id` ASC");
    $oiStmt->execute($orderIds);
    foreach ($oiStmt->fetchAll(PDO::FETCH_ASSOC) as $oi) {
        $oid = (int)$oi['order_id'];
        $orderItemsMap[$oid][] = [
            'item_name' => $oi['item_name'],
            'size_label' => isset($oi['size_label']) && $oi['size_label'] !== null ? (string)$oi['size_label'] : null,
            'quantity' => (int)$oi['quantity'],
            'unit_price' => (float)$oi['unit_price'],
            'line_total' => (float)$oi['line_total']
        ];
    }
}

$pageTitle = "Audit & System Logs - Nature's Touch";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Page Header -->
    <div class="admin-page-header admin-anim-1 d-flex flex-column flex-md-row justify-content-between align-items-md-center">
        <div>
            <h2 class="mb-1">Audit &amp; System Logs</h2>
            <p class="text-nt-muted small mb-0">
                <span class="admin-live-dot" aria-hidden="true"></span>Security trail, staff actions &amp; POS receipt archives
            </p>
        </div>
        <div class="mt-3 mt-md-0 d-grid d-sm-flex gap-2">
            <a href="<?= sanitize($basePath) ?>/admin/audit_logs.php?export=audit_csv" class="btn btn-outline-garden-dark btn-sm shadow-xs d-inline-flex align-items-center justify-content-center gap-1">
                <i class="bi bi-file-earmark-spreadsheet text-nt-primary"></i>
                <span>Export Audit CSV</span>
            </a>
            <a href="<?= sanitize($basePath) ?>/admin/audit_logs.php?export=orders_csv" class="btn btn-garden btn-sm shadow-xs d-inline-flex align-items-center justify-content-center gap-1">
                <i class="bi bi-receipt-cutoff"></i>
                <span>Export POS CSV</span>
            </a>
        </div>
    </div>

    <!-- Summary KPI Row -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3 admin-anim-1">
            <div class="kpi-card-interactive sales" onclick="switchLogTab('tab-audit-btn')" role="button" tabindex="0">
                <div>
                    <div class="d-flex justify-content-between align-items-start gap-1 mb-2">
                        <span class="kpi-metric-label">Audit Events</span>
                        <span class="badge nt-badge-success rounded-pill d-none d-sm-inline-flex align-items-center"><i class="bi bi-activity me-1"></i>Live</span>
                    </div>
                    <div class="kpi-metric-value mb-1" data-countup="<?= (int)$totalAuditCount ?>"><?= number_format($totalAuditCount) ?></div>
                    <small class="text-nt-muted"><?= number_format($todayAuditCount) ?> today</small>
                </div>
                <div class="kpi-view-badge">
                    <span>Activity Trail</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-2">
            <div class="kpi-card-interactive orders" onclick="filterSecurityEvents()" role="button" tabindex="0">
                <div>
                    <div class="d-flex justify-content-between align-items-start gap-1 mb-2">
                        <span class="kpi-metric-label">Auth &amp; Security</span>
                        <span class="badge nt-badge-terracotta rounded-pill d-none d-sm-inline-flex align-items-center"><i class="bi bi-shield-lock me-1"></i>Guard</span>
                    </div>
                    <div class="kpi-metric-value mb-1" data-countup="<?= (int)$securityAlertsCount ?>"><?= number_format($securityAlertsCount) ?></div>
                    <small class="text-nt-muted">Sign-ins &amp; alerts</small>
                </div>
                <div class="kpi-view-badge">
                    <span>Filter Security</span>
                    <i class="bi bi-funnel"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-3">
            <div class="kpi-card-interactive revenue" onclick="switchLogTab('tab-pos-btn')" role="button" tabindex="0">
                <div>
                    <div class="d-flex justify-content-between align-items-start gap-1 mb-2">
                        <span class="kpi-metric-label">POS Orders</span>
                        <span class="badge nt-badge-gold rounded-pill d-none d-sm-inline-flex align-items-center"><i class="bi bi-receipt me-1"></i>Receipts</span>
                    </div>
                    <div class="kpi-metric-value text-nt-primary mb-1" data-countup="<?= (int)$totalOrdersCount ?>"><?= number_format($totalOrdersCount) ?></div>
                    <small class="text-nt-muted font-monospace tabular-nums">₱<?= number_format($totalOrdersRevenue, 2) ?></small>
                </div>
                <div class="kpi-view-badge">
                    <span>Reprint Receipts</span>
                    <i class="bi bi-printer"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-4">
            <div class="kpi-card-interactive items" onclick="filterCatalogEvents()" role="button" tabindex="0">
                <div>
                    <div class="d-flex justify-content-between align-items-start gap-1 mb-2">
                        <span class="kpi-metric-label">Admin Updates</span>
                        <span class="badge nt-badge-sage rounded-pill d-none d-sm-inline-flex align-items-center"><i class="bi bi-sliders me-1"></i>Admin</span>
                    </div>
                    <div class="kpi-metric-value mb-1" data-countup="<?= (int)$catalogStaffCount ?>"><?= number_format($catalogStaffCount) ?></div>
                    <small class="text-nt-muted">Menu, gallery &amp; staff</small>
                </div>
                <div class="kpi-view-badge">
                    <span>Filter Changes</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- Navigation Tabs: Audit Trail vs POS Transaction Logs -->
    <ul class="nav nav-pills mb-3 gap-2 admin-anim-5 audit-tabs-bar" id="logsMainTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-semibold d-flex align-items-center justify-content-center gap-2 px-3 py-2" id="tab-audit-btn" data-bs-toggle="pill" data-bs-target="#pane-audit-trail" type="button" role="tab">
                <i class="bi bi-journal-check"></i>
                <span class="d-none d-sm-inline">System &amp; Security Audit Trail</span>
                <span class="d-inline d-sm-none">Audit Trail</span>
                <span class="badge bg-white text-nt-primary ms-1 font-monospace"><?= number_format($totalAuditCount) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-semibold d-flex align-items-center justify-content-center gap-2 px-3 py-2" id="tab-pos-btn" data-bs-toggle="pill" data-bs-target="#pane-pos-logs" type="button" role="tab">
                <i class="bi bi-receipt-cutoff"></i>
                <span class="d-none d-sm-inline">POS Transaction &amp; Receipt Logs</span>
                <span class="d-inline d-sm-none">POS Receipts</span>
                <span class="badge nt-badge-neutral ms-1 font-monospace"><?= number_format($totalOrdersCount) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content admin-anim-6">
        <!-- =================================================================
             TAB 1: SYSTEM & SECURITY AUDIT TRAIL
             ================================================================= -->
        <div class="tab-pane fade show active" id="pane-audit-trail" role="tabpanel">
            <!-- Filter Bar -->
            <div class="card card-garden mb-3">
                <div class="card-body p-3">
                    <div class="row g-2 align-items-center">
                        <div class="col-12 col-md-4">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" id="auditSearchInput" class="form-control" placeholder="Search user, action, target, description, IP...">
                            </div>
                        </div>
                        <div class="col-6 col-md-2">
                            <select id="auditModuleFilter" class="form-select form-select-sm">
                                <option value="">All Modules</option>
                                <option value="AUTH">AUTH (Sign-In/Out)</option>
                                <option value="SECURITY">SECURITY (Alerts)</option>
                                <option value="POS">POS (Checkouts)</option>
                                <option value="MENU">MENU (Catalog)</option>
                                <option value="STAFF">STAFF (Accounts)</option>
                                <option value="GALLERY">GALLERY (Photos)</option>
                                <option value="IOT">IOT (RFID &amp; Sensors)</option>
                                <option value="PROFILE">PROFILE (Self)</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <select id="auditSeverityFilter" class="form-select form-select-sm">
                                <option value="">All Severities</option>
                                <option value="SUCCESS">Success</option>
                                <option value="INFO">Info</option>
                                <option value="WARNING">Warning</option>
                                <option value="DANGER">Danger / Critical</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <select id="auditDateFilter" class="form-select form-select-sm">
                                <option value="all">All Dates</option>
                                <option value="today">Today (<?= date('M d') ?>)</option>
                                <option value="7d">Last 7 Days</option>
                                <option value="30d">Last 30 Days</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-2 text-end d-flex justify-content-end align-items-center gap-2">
                            <button type="button" id="resetAuditFiltersBtn" class="btn btn-outline-garden-dark btn-sm w-100">
                                <i class="bi bi-arrow-counterclockwise me-1"></i>Reset
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Audit Trail Table / Mobile Cards -->
            <div class="card card-garden mobile-card-wrapper">
                <div class="card-header py-3 px-3 d-flex justify-content-between align-items-center">
                    <span class="small fw-bold text-nt-dark"><i class="bi bi-list-ul me-1 text-nt-primary"></i>Chronological Audit Events</span>
                    <span class="badge nt-badge-sage rounded-pill font-monospace" id="auditVisibleCounter">Showing <?= $totalAuditCount ?> events</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover align-middle mb-0" id="auditTable">
                            <thead>
                                <tr>
                                    <th class="ps-3" style="width: 155px;">Timestamp</th>
                                    <th style="width: 190px;">Actor</th>
                                    <th style="width: 160px;">Module / Event</th>
                                    <th style="width: 130px;">Target</th>
                                    <th>Description</th>
                                    <th style="width: 95px;">Severity</th>
                                    <th style="width: 115px;">IP Address</th>
                                    <th class="pe-3 text-end" style="width: 75px;">Inspect</th>
                                </tr>
                            </thead>
                            <tbody id="auditTableBody">
                                <?php if (empty($auditLogs)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-5 text-nt-muted">No audit events recorded yet.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($auditLogs as $log):
                                        $sev = strtoupper((string)$log['severity']);
                                        $sevBadge = match ($sev) {
                                            'SUCCESS' => 'nt-badge-success',
                                            'WARNING' => 'nt-badge-gold',
                                            'DANGER'  => 'nt-badge-danger',
                                            default   => 'nt-badge-info',
                                        };
                                        $mod = strtoupper((string)$log['module']);
                                        $modIcon = match ($mod) {
                                            'AUTH'     => 'bi-key-fill text-nt-primary',
                                            'SECURITY' => 'bi-shield-exclamation text-danger',
                                            'POS'      => 'bi-calculator-fill text-nt-primary',
                                            'MENU'     => 'bi-journal-bookmark-fill text-nt-secondary',
                                            'STAFF'    => 'bi-people-fill text-nt-wood',
                                            'GALLERY'  => 'bi-images text-nt-gold',
                                            'IOT'      => 'bi-cpu-fill text-nt-primary',
                                            'PROFILE'  => 'bi-person-lines-fill text-nt-muted',
                                            default    => 'bi-hdd-stack text-nt-muted',
                                        };
                                        $tsUnix = strtotime((string)$log['created_at']) ?: time();
                                        $dateIso = date('Y-m-d', $tsUnix);
                                        $dateFormatted = date('M d, Y', $tsUnix);
                                        $timeFormatted = date('h:i:s A', $tsUnix);
                                    ?>
                                    <tr class="audit-row"
                                        data-module="<?= sanitize($mod) ?>"
                                        data-severity="<?= sanitize($sev) ?>"
                                        data-date="<?= sanitize($dateIso) ?>"
                                        data-ts="<?= $tsUnix ?>">
                                        <td class="ps-3 audit-td-time">
                                            <div class="fw-semibold text-nt-dark small font-monospace tabular-nums"><?= sanitize($dateFormatted) ?></div>
                                            <div class="text-nt-muted font-monospace tabular-nums" style="font-size: 0.72rem;"><i class="bi bi-clock me-1"></i><?= sanitize($timeFormatted) ?></div>
                                        </td>
                                        <td class="audit-td-actor">
                                            <div class="fw-bold text-nt-dark small text-truncate" style="max-width: 175px;"><?= sanitize((string)$log['full_name']) ?></div>
                                            <div class="d-flex align-items-center gap-1">
                                                <span class="text-nt-muted font-monospace" style="font-size: 0.72rem;">@<?= sanitize((string)$log['username']) ?></span>
                                                <span class="badge nt-badge-neutral rounded-pill" style="font-size: 0.62rem;"><?= sanitize(strtoupper((string)$log['user_role'])) ?></span>
                                            </div>
                                        </td>
                                        <td class="audit-td-module">
                                            <div class="d-flex align-items-center gap-1 fw-bold small text-nt-dark">
                                                <i class="bi <?= $modIcon ?>"></i>
                                                <span><?= sanitize($mod) ?></span>
                                            </div>
                                            <code class="text-nt-muted" style="font-size: 0.7rem;"><?= sanitize((string)$log['action']) ?></code>
                                        </td>
                                        <td class="audit-td-target">
                                            <?php if (!empty($log['target_ref'])): ?>
                                                <span class="badge nt-badge-neutral font-monospace"><?= sanitize((string)$log['target_ref']) ?></span>
                                            <?php else: ?>
                                                <span class="text-nt-muted small">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="audit-td-desc">
                                            <div class="small text-nt-dark" style="line-height: 1.4;"><?= sanitize((string)$log['description']) ?></div>
                                        </td>
                                        <td class="audit-td-severity">
                                            <span class="badge rounded-pill <?= $sevBadge ?>" style="font-size: 0.7rem;"><?= sanitize($sev) ?></span>
                                        </td>
                                        <td class="audit-td-ip">
                                            <code class="small text-nt-muted"><?= sanitize((string)$log['ip_address']) ?></code>
                                        </td>
                                        <td class="pe-3 text-end audit-td-actions">
                                            <button type="button"
                                                class="btn btn-sm btn-outline-garden-dark inspect-audit-btn"
                                                title="Inspect Event Details"
                                                aria-label="Inspect event #<?= (int)$log['id'] ?>"
                                                data-id="<?= (int)$log['id'] ?>"
                                                data-time="<?= sanitize($dateFormatted . ' ' . $timeFormatted) ?>"
                                                data-actor="<?= sanitize($log['full_name'] . ' (@' . $log['username'] . ')') ?>"
                                                data-role="<?= sanitize(strtoupper((string)$log['user_role'])) ?>"
                                                data-module="<?= sanitize($mod) ?>"
                                                data-action="<?= sanitize((string)$log['action']) ?>"
                                                data-severity="<?= sanitize($sev) ?>"
                                                data-target="<?= sanitize((string)($log['target_ref'] ?? 'N/A')) ?>"
                                                data-desc="<?= sanitize((string)$log['description']) ?>"
                                                data-ip="<?= sanitize((string)$log['ip_address']) ?>"
                                                data-ua="<?= sanitize((string)($log['user_agent'] ?? 'Unknown')) ?>"
                                                data-meta="<?= sanitize((string)($log['metadata_json'] ?? '{}')) ?>">
                                                <i class="bi bi-eye"></i>
                                            </button>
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

        <!-- =================================================================
             TAB 2: POS TRANSACTION & RECEIPT LOGS
             ================================================================= -->
        <div class="tab-pane fade" id="pane-pos-logs" role="tabpanel">
            <!-- POS Logs Filter Bar -->
            <div class="card card-garden mb-3">
                <div class="card-body p-3">
                    <div class="row g-2 align-items-center">
                        <div class="col-12 col-md-5">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" id="posLogSearchInput" class="form-control" placeholder="Search Order # (e.g. NT-...), cashier, or dish name...">
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <select id="posLogMethodFilter" class="form-select form-select-sm">
                                <option value="">All Payment Methods</option>
                                <option value="cash">Cash</option>
                                <option value="gcash">GCash</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-4 text-end d-flex justify-content-end align-items-center gap-2">
                            <span class="badge nt-badge-sage rounded-pill py-2 px-3 font-monospace" id="posLogVisibleCounter">
                                <?= $totalOrdersCount ?> orders
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- POS Transactions Table -->
            <div class="card card-garden mobile-card-wrapper">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover align-middle mb-0" id="posLogsTable">
                            <thead>
                                <tr>
                                    <th class="ps-3">Order Ref</th>
                                    <th>Date &amp; Time</th>
                                    <th>Cashier</th>
                                    <th>Items Ordered</th>
                                    <th>Payment</th>
                                    <th class="text-end">Tendered / Change</th>
                                    <th class="text-end">Total</th>
                                    <th class="pe-3 text-end">Receipt</th>
                                </tr>
                            </thead>
                            <tbody id="posLogsTableBody">
                                <?php if (empty($posOrders)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-5 text-nt-muted">No POS transactions recorded yet.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($posOrders as $ord):
                                        $oid = (int)$ord['id'];
                                        $itemsList = $orderItemsMap[$oid] ?? [];
                                        $totalQty = 0;
                                        $itemNamesPreview = [];
                                        foreach ($itemsList as $it) {
                                            $totalQty += $it['quantity'];
                                            $itemNamesPreview[] = $it['quantity'] . 'x ' . $it['item_name'];
                                        }
                                        $previewText = implode(', ', $itemNamesPreview);
                                        $ordUnix = strtotime((string)$ord['created_at']) ?: time();
                                        $ordDate = date('M d, Y', $ordUnix);
                                        $ordTime = date('h:i A', $ordUnix);
                                        $methodLower = strtolower((string)$ord['payment_method']);
                                        $receiptPayload = [
                                            'order_ref' => $ord['order_ref'],
                                            'created_at' => $ord['created_at'],
                                            'cashier_name' => $ord['cashier_name'],
                                            'subtotal' => (float)$ord['subtotal'],
                                            'tax' => (float)$ord['tax'],
                                            'discount' => (float)$ord['discount'],
                                            'total' => (float)$ord['total'],
                                            'payment_method' => $methodLower,
                                            'amount_tendered' => (float)$ord['amount_tendered'],
                                            'change_amount' => (float)$ord['change_amount'],
                                            'items' => $itemsList
                                        ];
                                    ?>
                                    <tr class="pos-log-row" data-method="<?= sanitize($methodLower) ?>">
                                        <td class="ps-3 fw-bold text-nt-dark">
                                            <code class="text-nt-primary fw-bold"><?= sanitize((string)$ord['order_ref']) ?></code>
                                        </td>
                                        <td>
                                            <div class="small fw-semibold text-nt-dark font-monospace tabular-nums"><?= sanitize($ordDate) ?></div>
                                            <div class="text-nt-muted font-monospace tabular-nums" style="font-size: 0.72rem;"><?= sanitize($ordTime) ?></div>
                                        </td>
                                        <td>
                                            <div class="small fw-semibold text-nt-dark"><?= sanitize((string)$ord['cashier_name']) ?></div>
                                            <div class="text-nt-muted font-monospace" style="font-size: 0.72rem;">@<?= sanitize((string)$ord['cashier_username']) ?></div>
                                        </td>
                                        <td style="max-width: 280px;">
                                            <span class="badge bg-nt-primary rounded-pill me-1 font-monospace"><?= $totalQty ?> item<?= $totalQty === 1 ? '' : 's' ?></span>
                                            <span class="small text-nt-muted text-truncate d-inline-block align-bottom" style="max-width: 200px;" title="<?= sanitize($previewText) ?>">
                                                <?= sanitize($previewText ?: 'Standard Order') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge rounded-pill <?= $methodLower === 'cash' ? 'nt-badge-success' : 'nt-badge-gold' ?>">
                                                <i class="bi bi-<?= $methodLower === 'cash' ? 'cash' : 'phone' ?> me-1"></i><?= strtoupper(sanitize($methodLower)) ?>
                                            </span>
                                        </td>
                                        <td class="text-end small font-monospace tabular-nums">
                                            <div>Paid: <strong>₱<?= number_format((float)$ord['amount_tendered'], 2) ?></strong></div>
                                            <div class="text-nt-muted" style="font-size: 0.72rem;">Change: ₱<?= number_format((float)$ord['change_amount'], 2) ?></div>
                                        </td>
                                        <td class="text-end fw-bold text-nt-primary font-monospace tabular-nums fs-6">
                                            ₱<?= number_format((float)$ord['total'], 2) ?>
                                        </td>
                                        <td class="pe-3 text-end">
                                            <button type="button"
                                                class="btn btn-sm btn-garden reprint-receipt-btn"
                                                title="View &amp; Print Official Receipt"
                                                data-order="<?= sanitize((string)json_encode($receiptPayload, JSON_UNESCAPED_UNICODE)) ?>">
                                                <i class="bi bi-printer me-1"></i>Receipt
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-between align-items-center p-3 border-top bg-warm-surface <?= $initialTotalPages <= 1 ? 'd-none' : '' ?>" id="posLogsPagination">
                        <button type="button" class="btn btn-sm btn-outline-garden-dark" id="posLogsPrevBtn" disabled>
                            <i class="bi bi-chevron-left me-1"></i>Previous
                        </button>
                        <span class="small text-nt-muted fw-semibold tabular-nums" id="posLogsPageInfo">Page 1 of <?= $initialTotalPages ?></span>
                        <button type="button" class="btn btn-sm btn-outline-garden-dark" id="posLogsNextBtn" <?= $initialTotalPages <= 1 ? 'disabled' : '' ?>>
                            Next<i class="bi bi-chevron-right ms-1"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL 1: FORENSIC AUDIT EVENT INSPECTOR
     ========================================================================= -->
<div class="modal fade" id="auditInspectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-garden text-white">
                <h5 class="modal-title fw-bold">
                    <i class="bi bi-shield-check me-2 text-nt-gold"></i>Audit Event Forensic Details
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4 bg-warm-surface">
                <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
                    <div>
                        <span class="text-nt-muted small d-block">Event ID</span>
                        <strong class="text-nt-dark font-monospace fs-5" id="insEventId">#0</strong>
                    </div>
                    <div class="text-end">
                        <span class="text-nt-muted small d-block">Timestamp (PST)</span>
                        <strong class="text-nt-dark font-monospace small" id="insTime"></strong>
                    </div>
                </div>
                <div class="row g-2 mb-3 small">
                    <div class="col-6">
                        <div class="p-2 bg-white rounded-3 border h-100">
                            <span class="text-nt-muted d-block" style="font-size: 0.7rem;">Actor / Account</span>
                            <strong id="insActor" class="text-nt-dark"></strong>
                            <span class="badge bg-nt-primary rounded-pill ms-1" id="insRole"></span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-2 bg-white rounded-3 border h-100">
                            <span class="text-nt-muted d-block" style="font-size: 0.7rem;">Module &amp; Action</span>
                            <strong id="insModule" class="text-nt-dark"></strong> &bull; <code id="insAction"></code>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-2 bg-white rounded-3 border h-100">
                            <span class="text-nt-muted d-block" style="font-size: 0.7rem;">Target Reference</span>
                            <strong id="insTarget" class="font-monospace"></strong>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-2 bg-white rounded-3 border h-100">
                            <span class="text-nt-muted d-block" style="font-size: 0.7rem;">Client IP Address</span>
                            <code id="insIp"></code>
                        </div>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-nt-dark mb-1">Event Description</label>
                    <div class="p-3 bg-white rounded-3 border small text-nt-dark" id="insDesc"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-nt-dark mb-1">Client User-Agent</label>
                    <div class="p-2 bg-white rounded-3 border text-nt-muted font-monospace" style="font-size: 0.73rem; word-break: break-all;" id="insUa"></div>
                </div>
                <div>
                    <label class="form-label small fw-bold text-nt-dark mb-1">Structured Metadata (JSON)</label>
                    <pre class="p-3 rounded-3 small mb-0" style="background: #0F291E; color: #EAF1E5; font-size: 0.76rem; max-height: 190px; overflow-y: auto;" id="insMeta"></pre>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL 2: OFFICIAL POS RECEIPT VIEWER & REPRINT MODAL
     ========================================================================= -->
<div class="modal fade" id="receiptModal" tabindex="-1" aria-hidden="true">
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
                    <tbody id="receiptItems"></tbody>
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
                <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-garden btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print Receipt</button>
            </div>
        </div>
    </div>
</div>

<script>
function escapeHtmlLog(str) {
    const div = document.createElement('div');
    div.appendChild(document.createTextNode(String(str)));
    return div.innerHTML;
}

function formatPhpCurrency(val) {
    return '₱' + (parseFloat(val) || 0).toFixed(2);
}

function switchLogTab(btnId) {
    const btn = document.getElementById(btnId);
    if (btn) {
        bootstrap.Tab.getOrCreateInstance(btn).show();
    }
}

function filterSecurityEvents() {
    switchLogTab('tab-audit-btn');
    document.getElementById('auditModuleFilter').value = 'SECURITY';
    applyAuditFilters();
}

function filterCatalogEvents() {
    switchLogTab('tab-audit-btn');
    document.getElementById('auditModuleFilter').value = 'MENU';
    applyAuditFilters();
}

function applyAuditFilters() {
    const q = (document.getElementById('auditSearchInput').value || '').toLowerCase().trim();
    const mod = document.getElementById('auditModuleFilter').value;
    const sev = document.getElementById('auditSeverityFilter').value;
    const dateRange = document.getElementById('auditDateFilter').value;

    const nowSec = Math.floor(Date.now() / 1000);
    const todayStr = '<?= date('Y-m-d') ?>';

    let visibleCount = 0;
    document.querySelectorAll('#auditTableBody tr.audit-row').forEach(row => {
        const rowMod = row.getAttribute('data-module') || '';
        const rowSev = row.getAttribute('data-severity') || '';
        const rowDate = row.getAttribute('data-date') || '';
        const rowTs = parseInt(row.getAttribute('data-ts') || '0', 10);
        const text = row.textContent.toLowerCase();

        let match = true;
        if (q && !text.includes(q)) match = false;
        if (mod && rowMod !== mod) match = false;
        if (sev && rowSev !== sev) match = false;
        if (dateRange === 'today' && rowDate !== todayStr) match = false;
        if (dateRange === '7d' && (nowSec - rowTs) > 7 * 86400) match = false;
        if (dateRange === '30d' && (nowSec - rowTs) > 30 * 86400) match = false;

        row.style.display = match ? '' : 'none';
        if (match) visibleCount++;
    });

    const counter = document.getElementById('auditVisibleCounter');
    if (counter) {
        counter.textContent = `Showing ${visibleCount} event${visibleCount === 1 ? '' : 's'}`;
    }
}

const AUDIT_BASE_PATH = <?= json_encode($basePath) ?>;
let posLogsPage = 1;
let posLogsTotalPages = <?= (int)$initialTotalPages ?>;
let posLogsSearchTimer = null;

function stripReceiptSizeSuffix(name) {
    return String(name || '').replace(/\s*\((Regular|Medium|Large|B1T1)\)\s*$/i, '').trim();
}

function openOrderReceiptModal(order) {
    if (!order) return;
    let d = new Date(order.created_at ? order.created_at.replace(' ', 'T') : Date.now());
    if (isNaN(d.getTime())) d = new Date();

    document.getElementById('receiptDate').textContent = d.toLocaleDateString();
    document.getElementById('receiptTime').textContent = d.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
    document.getElementById('receiptOrderRef').textContent = order.order_ref;
    document.getElementById('receiptCashier').textContent = order.cashier_name || 'Staff Cashier';

    const tbody = document.getElementById('receiptItems');
    tbody.innerHTML = '';
    (order.items || []).forEach(item => {
        const sizeLabel = item.size_label ? String(item.size_label) : '';
        const displayTitle = sizeLabel ? stripReceiptSizeSuffix(item.item_name) : String(item.item_name);
        const sizeMeta = sizeLabel
            ? `<div class="small fw-semibold text-nt-primary" style="font-size: 0.72rem;">Size: ${escapeHtmlLog(sizeLabel)}</div>`
            : '';
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td class="align-top font-monospace">${parseInt(item.quantity, 10)}</td>
            <td>
                <div class="fw-semibold">${escapeHtmlLog(displayTitle)}</div>
                ${sizeMeta}
                <div class="text-nt-muted font-monospace" style="font-size: 0.72rem;">@ ${formatPhpCurrency(item.unit_price)}</div>
            </td>
            <td class="text-end align-top font-monospace">${formatPhpCurrency(item.line_total)}</td>
        `;
        tbody.appendChild(tr);
    });

    document.getElementById('receiptSubtotal').textContent = formatPhpCurrency(order.subtotal);
    document.getElementById('receiptTax').textContent = formatPhpCurrency(order.tax);
    document.getElementById('receiptDiscount').textContent = formatPhpCurrency(order.discount);
    document.getElementById('receiptTotal').textContent = formatPhpCurrency(order.total);
    document.getElementById('receiptPaymentMethodLabel').textContent =
        order.payment_method === 'cash' ? 'Cash Tendered:' : 'GCash Payment:';
    document.getElementById('receiptTendered').textContent = formatPhpCurrency(order.amount_tendered);
    document.getElementById('receiptChange').textContent = formatPhpCurrency(order.change_amount);

    bootstrap.Modal.getOrCreateInstance(document.getElementById('receiptModal')).show();
}

function renderPosLogRows(orders) {
    const tbody = document.getElementById('posLogsTableBody');
    if (!tbody) return;
    tbody.innerHTML = '';

    if (!Array.isArray(orders) || orders.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-center py-5 text-nt-muted">No matching POS receipts found across order history.</td></tr>';
        return;
    }

    orders.forEach(ord => {
        const items = Array.isArray(ord.items) ? ord.items : [];
        let totalQty = 0;
        const previewArr = [];
        items.forEach(it => {
            const q = parseInt(it.quantity, 10) || 0;
            totalQty += q;
            previewArr.push(`${q}x ${it.item_name}`);
        });
        const previewText = previewArr.join(', ') || 'Standard Order';
        const d = new Date(ord.created_at ? ord.created_at.replace(' ', 'T') : Date.now());
        const ordDate = isNaN(d.getTime()) ? String(ord.created_at) : d.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' });
        const ordTime = isNaN(d.getTime()) ? '' : d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: true });
        const methodLower = String(ord.payment_method || 'cash').toLowerCase();

        const tr = document.createElement('tr');
        tr.className = 'pos-log-row';
        tr.setAttribute('data-method', methodLower);
        tr.innerHTML = `
            <td class="ps-3 fw-bold text-nt-dark">
                <code class="text-nt-primary fw-bold">${escapeHtmlLog(ord.order_ref)}</code>
            </td>
            <td>
                <div class="small fw-semibold text-nt-dark font-monospace tabular-nums">${escapeHtmlLog(ordDate)}</div>
                <div class="text-nt-muted font-monospace tabular-nums" style="font-size: 0.72rem;">${escapeHtmlLog(ordTime)}</div>
            </td>
            <td>
                <div class="small fw-semibold text-nt-dark">${escapeHtmlLog(ord.cashier_name || 'Staff Cashier')}</div>
                <div class="text-nt-muted font-monospace" style="font-size: 0.72rem;">@${escapeHtmlLog(ord.cashier_username || 'cashier')}</div>
            </td>
            <td style="max-width: 280px;">
                <span class="badge bg-nt-primary rounded-pill me-1 font-monospace">${totalQty} item${totalQty === 1 ? '' : 's'}</span>
                <span class="small text-nt-muted text-truncate d-inline-block align-bottom" style="max-width: 200px;" title="${escapeHtmlLog(previewText)}">
                    ${escapeHtmlLog(previewText)}
                </span>
            </td>
            <td>
                <span class="badge rounded-pill ${methodLower === 'cash' ? 'nt-badge-success' : 'nt-badge-gold'}">
                    <i class="bi bi-${methodLower === 'cash' ? 'cash' : 'phone'} me-1"></i>${escapeHtmlLog(methodLower.toUpperCase())}
                </span>
            </td>
            <td class="text-end small font-monospace tabular-nums">
                <div>Paid: <strong>${formatPhpCurrency(ord.amount_tendered)}</strong></div>
                <div class="text-nt-muted" style="font-size: 0.72rem;">Change: ${formatPhpCurrency(ord.change_amount)}</div>
            </td>
            <td class="text-end fw-bold text-nt-primary font-monospace tabular-nums fs-6">
                ${formatPhpCurrency(ord.total)}
            </td>
            <td class="pe-3 text-end">
                <button type="button" class="btn btn-sm btn-garden reprint-receipt-btn" title="View &amp; Print Official Receipt">
                    <i class="bi bi-printer me-1"></i>Receipt
                </button>
            </td>
        `;
        tr.querySelector('.reprint-receipt-btn').addEventListener('click', () => openOrderReceiptModal(ord));
        tbody.appendChild(tr);
    });
}

async function fetchFullOrderHistory(page = 1) {
    const q = (document.getElementById('posLogSearchInput')?.value || '').trim();
    const method = (document.getElementById('posLogMethodFilter')?.value || '').trim();
    const counter = document.getElementById('posLogVisibleCounter');
    const paginationWrap = document.getElementById('posLogsPagination');
    const pageInfo = document.getElementById('posLogsPageInfo');
    const prevBtn = document.getElementById('posLogsPrevBtn');
    const nextBtn = document.getElementById('posLogsNextBtn');

    const params = new URLSearchParams({
        q: q,
        payment_method: method,
        page: String(page),
        per_page: '50'
    });

    try {
        const res = await fetch(`${AUDIT_BASE_PATH}/api/orders_search.php?${params.toString()}`, {
            headers: { 'Accept': 'application/json' }
        });
        if (!res.ok) return;
        const data = await res.json();
        if (!data || !data.success) return;

        posLogsPage = data.page || 1;
        posLogsTotalPages = data.total_pages || 1;

        renderPosLogRows(data.orders || []);

        if (counter) {
            const cnt = Number(data.total_count || 0);
            counter.textContent = `${cnt} order${cnt === 1 ? '' : 's'}`;
        }
        if (paginationWrap) {
            paginationWrap.classList.toggle('d-none', posLogsTotalPages <= 1);
        }
        if (pageInfo) {
            pageInfo.textContent = `Page ${posLogsPage} of ${posLogsTotalPages}`;
        }
        if (prevBtn) prevBtn.disabled = posLogsPage <= 1;
        if (nextBtn) nextBtn.disabled = posLogsPage >= posLogsTotalPages;
    } catch (err) {
        console.error('Receipt history search failed:', err);
    }
}

function applyPosLogFilters() {
    clearTimeout(posLogsSearchTimer);
    posLogsSearchTimer = setTimeout(() => {
        fetchFullOrderHistory(1);
    }, 220);
}

document.addEventListener('DOMContentLoaded', () => {
    // Smooth KPI count-up animation (respects reduced motion)
    const prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!prefersReduced && typeof requestAnimationFrame === 'function') {
        document.querySelectorAll('[data-countup]').forEach(el => {
            const target = parseInt(el.getAttribute('data-countup') || '0', 10);
            if (!target || isNaN(target)) return;
            const duration = 560;
            const start = performance.now();
            function tick(now) {
                const p = Math.min(1, (now - start) / duration);
                const eased = 1 - Math.pow(1 - p, 3);
                el.textContent = Math.round(target * eased).toLocaleString();
                if (p < 1) requestAnimationFrame(tick);
            }
            requestAnimationFrame(tick);
        });
    }

    ['auditSearchInput', 'auditModuleFilter', 'auditSeverityFilter', 'auditDateFilter'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', applyAuditFilters);
            el.addEventListener('change', applyAuditFilters);
        }
    });

    const resetBtn = document.getElementById('resetAuditFiltersBtn');
    if (resetBtn) {
        resetBtn.addEventListener('click', () => {
            document.getElementById('auditSearchInput').value = '';
            document.getElementById('auditModuleFilter').value = '';
            document.getElementById('auditSeverityFilter').value = '';
            document.getElementById('auditDateFilter').value = 'all';
            applyAuditFilters();
        });
    }

    ['posLogSearchInput', 'posLogMethodFilter'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', applyPosLogFilters);
            el.addEventListener('change', applyPosLogFilters);
        }
    });

    // Forensic Audit Inspector Modal
    document.querySelectorAll('.inspect-audit-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            document.getElementById('insEventId').textContent = '#' + (btn.getAttribute('data-id') || '0');
            document.getElementById('insTime').textContent = btn.getAttribute('data-time') || '';
            document.getElementById('insActor').textContent = btn.getAttribute('data-actor') || '';
            document.getElementById('insRole').textContent = btn.getAttribute('data-role') || '';
            document.getElementById('insModule').textContent = btn.getAttribute('data-module') || '';
            document.getElementById('insAction').textContent = btn.getAttribute('data-action') || '';
            document.getElementById('insTarget').textContent = btn.getAttribute('data-target') || 'N/A';
            document.getElementById('insDesc').textContent = btn.getAttribute('data-desc') || '';
            document.getElementById('insIp').textContent = btn.getAttribute('data-ip') || '';
            document.getElementById('insUa').textContent = btn.getAttribute('data-ua') || '';

            let rawMeta = btn.getAttribute('data-meta') || '{}';
            try {
                const parsed = JSON.parse(rawMeta);
                rawMeta = JSON.stringify(parsed, null, 2);
            } catch (e) {}
            document.getElementById('insMeta').textContent = rawMeta;

            bootstrap.Modal.getOrCreateInstance(document.getElementById('auditInspectModal')).show();
        });
    });

    const posPrevBtn = document.getElementById('posLogsPrevBtn');
    const posNextBtn = document.getElementById('posLogsNextBtn');
    if (posPrevBtn) {
        posPrevBtn.addEventListener('click', () => {
            if (posLogsPage > 1) fetchFullOrderHistory(posLogsPage - 1);
        });
    }
    if (posNextBtn) {
        posNextBtn.addEventListener('click', () => {
            if (posLogsPage < posLogsTotalPages) fetchFullOrderHistory(posLogsPage + 1);
        });
    }

    // Historical Receipt Viewer & Reprint Modal (initial server-rendered rows)
    document.querySelectorAll('.reprint-receipt-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const raw = btn.getAttribute('data-order');
            if (!raw) return;
            try {
                openOrderReceiptModal(JSON.parse(raw));
            } catch (e) {
                console.error('Failed to open receipt:', e);
            }
        });
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
