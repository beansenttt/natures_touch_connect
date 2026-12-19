<?php declare(strict_types=1);

/**
 * MVC Controller: Security Audit Trail & POS Receipt Logs
 */
class AdminAuditController
{
    public function index(): void
    {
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
        View::render('admin/audit_logs', get_defined_vars());
    }
}
