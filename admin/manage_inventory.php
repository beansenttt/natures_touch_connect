<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/inventory.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();
$basePath = getBasePath();
ensureEnhancedSchema($db);

// ============================================================================
// CSV EXPORTS (Ingredient Checklist CSV & Movement Audit Log CSV)
// ============================================================================
$exportType = trim((string)($_GET['export'] ?? ''));

if ($exportType === 'inventory_csv') {
    checkRateLimit('admin_csv_export', 20, 60);
    logAuditEvent(
        'INVENTORY',
        'INGREDIENT_INVENTORY_EXPORT_CSV',
        sprintf("Administrator @%s exported Cafe Ingredient Inventory Checklist to CSV.", $_SESSION['username'] ?? 'admin'),
        'INFO',
        'ingredient_inventory.csv'
    );

    $rows = $db->query("
        SELECT section, category, name, stock_qty, unit, low_stock_threshold, COALESCE(remarks, '') AS remarks, updated_at
        FROM inventory_ingredients
        WHERE is_active = 1
        ORDER BY sort_order ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="natures_touch_ingredients_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Section', 'Category', 'Ingredient / Supply', 'In Stock', 'Unit', 'Low Threshold', 'Status', 'Remarks', 'Last Updated (PST)']);
    foreach ($rows as $r) {
        $q = (int)$r['stock_qty'];
        $t = (int)$r['low_stock_threshold'];
        $status = $q <= 0 ? 'OUT OF STOCK' : ($q <= $t ? 'LOW STOCK' : 'IN STOCK');
        fputcsv($out, [
            csvSafeCell($r['section']), csvSafeCell($r['category']), csvSafeCell($r['name']),
            $q, csvSafeCell($r['unit']), $t, $status, csvSafeCell($r['remarks']), csvSafeCell($r['updated_at'])
        ]);
    }
    fclose($out);
    exit;
}

if ($exportType === 'stock_csv') {
    checkRateLimit('admin_csv_export', 20, 60);
    logAuditEvent(
        'INVENTORY',
        'INGREDIENT_MOVEMENTS_EXPORT_CSV',
        sprintf("Administrator @%s exported Ingredient Stock Movements to CSV.", $_SESSION['username'] ?? 'admin'),
        'INFO',
        'ingredient_movements.csv'
    );

    $rows = $db->query("
        SELECT m.id, m.created_at, i.section, i.name AS ingredient_name, i.unit,
               m.movement_type, m.shift, m.qty_change, m.before_qty, m.after_qty,
               COALESCE(u.full_name, 'System') AS actor_name,
               COALESCE(m.remarks, '') AS remarks
        FROM ingredient_movements m
        JOIN inventory_ingredients i ON i.id = m.ingredient_id
        LEFT JOIN users u ON u.id = m.user_id
        ORDER BY m.created_at DESC, m.id DESC
        LIMIT 5000
    ")->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="natures_touch_ingredient_movements_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Movement ID', 'Timestamp (PST)', 'Section', 'Ingredient', 'Unit', 'Type', 'Shift', 'Change', 'Before', 'After', 'Recorded By', 'Remarks']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'], csvSafeCell($r['created_at']), csvSafeCell($r['section']), csvSafeCell($r['ingredient_name']),
            csvSafeCell($r['unit']), csvSafeCell($r['movement_type']), csvSafeCell($r['shift']),
            $r['qty_change'], $r['before_qty'], $r['after_qty'],
            csvSafeCell($r['actor_name']), csvSafeCell($r['remarks'])
        ]);
    }
    fclose($out);
    exit;
}

$successMsg = '';
$errorMsg = '';
$adminUserId = (int)($_SESSION['user_id'] ?? 0);

// ============================================================================
// POST HANDLERS (Ingredient Stock In/Out, Add/Edit/Delete, Bulk Restock)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !validateCsrfToken((string)$_POST['csrf_token'])) {
        $errorMsg = "Invalid security token. Please refresh and try again.";
    } else {
        $action = trim((string)($_POST['action'] ?? ''));

        try {
            if ($action === 'ing_stock_in') {
                $ingId = (int)($_POST['ingredient_id'] ?? 0);
                $qty = (int)($_POST['qty'] ?? 0);
                $shift = trim((string)($_POST['shift'] ?? 'AM'));
                $remarks = trim((string)($_POST['remarks'] ?? 'Delivery / Restock'));
                if ($ingId <= 0 || $qty <= 0 || $qty > 10000) {
                    throw new RuntimeException("Enter a valid restock quantity between 1 and 10,000.");
                }
                $res = adjustIngredientStock($db, $ingId, $qty, 'stock_in', $adminUserId, $shift, $remarks ?: 'Stock In');
                logAuditEvent(
                    'INVENTORY',
                    'INGREDIENT_STOCK_IN',
                    sprintf("Stocked in '%s' (+%d %s: %d → %d, %s shift). Remarks: %s", $res['name'], $qty, $res['unit'], $res['before_qty'], $res['after_qty'], $shift, $remarks ?: 'Stock In'),
                    'SUCCESS',
                    "Ingredient #{$ingId}",
                    ['ingredient_id' => $ingId, 'delta' => $qty, 'before' => $res['before_qty'], 'after' => $res['after_qty'], 'shift' => $shift]
                );
                $successMsg = sprintf("Added +%d %s to %s. Current stock: %d %s.", $qty, $res['unit'], $res['name'], $res['after_qty'], $res['unit']);
            } elseif ($action === 'ing_stock_out') {
                $ingId = (int)($_POST['ingredient_id'] ?? 0);
                $qty = (int)($_POST['qty'] ?? 0);
                $moveType = trim((string)($_POST['movement_type'] ?? 'stock_out'));
                $shift = trim((string)($_POST['shift'] ?? 'AM'));
                $remarks = trim((string)($_POST['remarks'] ?? ''));
                if ($ingId <= 0 || $qty <= 0 || $qty > 10000) {
                    throw new RuntimeException("Enter a valid quantity between 1 and 10,000.");
                }
                if (!in_array($moveType, ['stock_out', 'spoilage', 'adjustment'], true)) {
                    throw new RuntimeException("Invalid movement type.");
                }
                if ($moveType === 'spoilage' && $remarks === '') {
                    throw new RuntimeException("Please provide a reason for spoilage or waste.");
                }
                $res = adjustIngredientStock($db, $ingId, -$qty, $moveType, $adminUserId, $shift, $remarks ?: 'Shift usage');
                logAuditEvent(
                    'INVENTORY',
                    $moveType === 'spoilage' ? 'INGREDIENT_SPOILAGE' : 'INGREDIENT_STOCK_OUT',
                    sprintf("Recorded %s for '%s' (-%d %s: %d → %d, %s shift). Remarks: %s", $moveType, $res['name'], $qty, $res['unit'], $res['before_qty'], $res['after_qty'], $shift, $remarks ?: 'Shift usage'),
                    $moveType === 'spoilage' ? 'WARNING' : 'INFO',
                    "Ingredient #{$ingId}",
                    ['ingredient_id' => $ingId, 'type' => $moveType, 'delta' => -$qty, 'before' => $res['before_qty'], 'after' => $res['after_qty'], 'shift' => $shift]
                );
                $successMsg = sprintf("Deducted -%d %s from %s. Remaining: %d %s.", $qty, $res['unit'], $res['name'], $res['after_qty'], $res['unit']);
            } elseif ($action === 'ing_add') {
                $section = strtoupper(trim((string)($_POST['section'] ?? '')));
                $customSection = strtoupper(trim((string)($_POST['custom_section'] ?? '')));
                if ($section === '__CUSTOM__' && $customSection !== '') {
                    $section = $customSection;
                }
                $category = trim((string)($_POST['category'] ?? ''));
                $name = trim((string)($_POST['name'] ?? ''));
                $qty = max(0, min(100000, (int)($_POST['stock_qty'] ?? 0)));
                $unit = trim((string)($_POST['unit'] ?? 'pcs')) ?: 'pcs';
                $threshold = max(0, min(1000, (int)($_POST['low_stock_threshold'] ?? 2)));
                $remarks = trim((string)($_POST['remarks'] ?? ''));

                if ($section === '' || $name === '') {
                    throw new RuntimeException("Section and ingredient name are required.");
                }
                if ($category === '') {
                    $category = ucwords(strtolower($section));
                }

                $maxOrder = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM inventory_ingredients")->fetchColumn();
                $stmt = $db->prepare("
                    INSERT INTO inventory_ingredients (section, category, name, stock_qty, unit, low_stock_threshold, remarks, sort_order, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([
                    mb_substr($section, 0, 64),
                    mb_substr($category, 0, 64),
                    mb_substr($name, 0, 120),
                    $qty,
                    mb_substr($unit, 0, 30),
                    $threshold,
                    $remarks !== '' ? mb_substr($remarks, 0, 160) : null,
                    $maxOrder + 1
                ]);
                $newId = (int)$db->lastInsertId();
                if ($qty > 0) {
                    $db->prepare("
                        INSERT INTO ingredient_movements (ingredient_id, user_id, movement_type, qty_change, before_qty, after_qty, shift, remarks)
                        VALUES (?, ?, 'stock_in', ?, 0, ?, 'ANY', 'Initial stock entry')
                    ")->execute([$newId, $adminUserId, $qty, $qty]);
                }

                logAuditEvent('INVENTORY', 'INGREDIENT_CREATE', sprintf("Added ingredient '%s' (%d %s) under %s.", $name, $qty, $unit, $section), 'SUCCESS', "Ingredient #{$newId}");
                $successMsg = "Added '{$name}' to {$section}.";
            } elseif ($action === 'ing_edit') {
                $ingId = (int)($_POST['ingredient_id'] ?? 0);
                $section = strtoupper(trim((string)($_POST['section'] ?? '')));
                $category = trim((string)($_POST['category'] ?? ''));
                $name = trim((string)($_POST['name'] ?? ''));
                $newQty = max(0, min(100000, (int)($_POST['stock_qty'] ?? 0)));
                $unit = trim((string)($_POST['unit'] ?? 'pcs')) ?: 'pcs';
                $threshold = max(0, min(1000, (int)($_POST['low_stock_threshold'] ?? 2)));
                $remarks = trim((string)($_POST['remarks'] ?? ''));

                if ($ingId <= 0 || $section === '' || $name === '') {
                    throw new RuntimeException("Valid ingredient details are required.");
                }

                $db->beginTransaction();
                $curStmt = $db->prepare("SELECT stock_qty, name FROM inventory_ingredients WHERE id = ? AND is_active = 1 FOR UPDATE");
                $curStmt->execute([$ingId]);
                $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
                if (!$cur) {
                    throw new RuntimeException("Ingredient not found.");
                }
                $oldQty = (int)$cur['stock_qty'];

                $db->prepare("
                    UPDATE inventory_ingredients
                    SET section = ?, category = ?, name = ?, unit = ?, low_stock_threshold = ?, remarks = ?
                    WHERE id = ?
                ")->execute([
                    mb_substr($section, 0, 64),
                    mb_substr($category ?: ucwords(strtolower($section)), 0, 64),
                    mb_substr($name, 0, 120),
                    mb_substr($unit, 0, 30),
                    $threshold,
                    $remarks !== '' ? mb_substr($remarks, 0, 160) : null,
                    $ingId
                ]);

                if ($newQty !== $oldQty) {
                    adjustIngredientStock($db, $ingId, $newQty - $oldQty, 'adjustment', $adminUserId, 'ANY', 'Manual count update via Edit');
                }
                $db->commit();

                logAuditEvent('INVENTORY', 'INGREDIENT_UPDATE', sprintf("Updated ingredient #%d ('%s': %d %s, alert ≤ %d).", $ingId, $name, $newQty, $unit, $threshold), 'INFO', "Ingredient #{$ingId}");
                $successMsg = "Updated '{$name}'.";
            } elseif ($action === 'ing_delete') {
                $ingId = (int)($_POST['ingredient_id'] ?? 0);
                if ($ingId <= 0) {
                    throw new RuntimeException("Invalid ingredient ID.");
                }
                $db->prepare("UPDATE inventory_ingredients SET is_active = 0 WHERE id = ?")->execute([$ingId]);
                logAuditEvent('INVENTORY', 'INGREDIENT_ARCHIVE', sprintf("Archived ingredient #%d.", $ingId), 'WARNING', "Ingredient #{$ingId}");
                $successMsg = "Ingredient removed from active checklist.";
            } elseif ($action === 'bulk_restock_low') {
                $targetQty = max(3, min(500, (int)($_POST['target_qty'] ?? 10)));
                $shift = trim((string)($_POST['shift'] ?? 'AM'));
                $remarks = trim((string)($_POST['remarks'] ?? 'Bulk low-stock replenishment'));

                $lowRows = $db->query("
                    SELECT id, name, stock_qty, low_stock_threshold
                    FROM inventory_ingredients
                    WHERE is_active = 1 AND stock_qty <= low_stock_threshold
                ")->fetchAll(PDO::FETCH_ASSOC);

                if (empty($lowRows)) {
                    $successMsg = "All ingredients are already above their low-stock thresholds.";
                } else {
                    $db->beginTransaction();
                    $restocked = 0;
                    foreach ($lowRows as $lr) {
                        $needed = max(1, $targetQty - (int)$lr['stock_qty']);
                        adjustIngredientStock($db, (int)$lr['id'], $needed, 'stock_in', $adminUserId, $shift, $remarks);
                        $restocked++;
                    }
                    $db->commit();
                    logAuditEvent('INVENTORY', 'INGREDIENT_BULK_RESTOCK', sprintf("Bulk restocked %d low/out-of-stock ingredients up to %d units (%s shift).", $restocked, $targetQty, $shift), 'SUCCESS', "{$restocked} ingredients");
                    $successMsg = sprintf("Replenished %d low-stock ingredient%s up to %d units.", $restocked, $restocked === 1 ? '' : 's', $targetQty);
                }
            } elseif ($action === 'update_settings') {
                // Backward-compatible POS menu-item stock setting handler
                $itemId = (int)($_POST['item_id'] ?? 0);
                $trackStock = isset($_POST['track_stock']) && $_POST['track_stock'] === '1' ? 1 : 0;
                $threshold = max(0, min(1000, (int)($_POST['low_stock_threshold'] ?? 5)));
                $autoDisable = isset($_POST['auto_disable_on_zero']) && $_POST['auto_disable_on_zero'] === '1' ? 1 : 0;
                $setStockQty = isset($_POST['set_stock_qty']) && $_POST['set_stock_qty'] !== '' ? max(0, min(100000, (int)$_POST['set_stock_qty'])) : null;
                if ($itemId > 0) {
                    $db->beginTransaction();
                    $curStmt = $db->prepare("SELECT id, name, stock_qty FROM menu_items WHERE id = ? AND is_deleted = 0 FOR UPDATE");
                    $curStmt->execute([$itemId]);
                    $curItem = $curStmt->fetch(PDO::FETCH_ASSOC);
                    if ($curItem) {
                        $db->prepare("UPDATE menu_items SET track_stock = ?, low_stock_threshold = ?, auto_disable_on_zero = ? WHERE id = ?")
                            ->execute([$trackStock, $threshold, $autoDisable, $itemId]);
                        if ($trackStock === 1 && $setStockQty !== null && $setStockQty !== (int)$curItem['stock_qty']) {
                            adjustMenuItemStock($db, $itemId, $setStockQty - (int)$curItem['stock_qty'], 'adjustment', $adminUserId, null, 'Stock settings update', true);
                        }
                    }
                    $db->commit();
                    $successMsg = "Saved item stock settings.";
                }
            }
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errorMsg = $e->getMessage();
        }
    }
}

// ============================================================================
// FETCH INGREDIENT INVENTORY DATA
// ============================================================================
$summary = getIngredientInventorySummary($db);

$ingredients = $db->query("
    SELECT id, section, category, name, stock_qty, unit, low_stock_threshold, remarks, sort_order, updated_at
    FROM inventory_ingredients
    WHERE is_active = 1
    ORDER BY sort_order ASC, id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$movements = $db->query("
    SELECT m.*, i.name AS ingredient_name, i.section, i.unit,
           COALESCE(u.full_name, 'System') AS actor_name
    FROM ingredient_movements m
    JOIN inventory_ingredients i ON i.id = m.ingredient_id
    LEFT JOIN users u ON u.id = m.user_id
    ORDER BY m.created_at DESC, m.id DESC
    LIMIT 250
")->fetchAll(PDO::FETCH_ASSOC);

$sectionNames = array_map(static fn($s) => (string)$s['section'], $summary['sections']);
$csrfField = csrfInputField();

$pageTitle = "Inventory & Stocks - Nature's Touch";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <!-- Page Header -->
    <div class="admin-page-header admin-anim-1 d-flex flex-column flex-xl-row justify-content-between align-items-xl-center gap-3">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                <h2 class="mb-0">Inventory &amp; Stocks</h2>
                <?php if ($summary['alert_count'] > 0): ?>
                    <span class="badge nt-badge-danger rounded-pill px-2 py-1" style="font-size: 0.72rem;">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i><?= $summary['alert_count'] ?> Low / Out Alerts
                    </span>
                <?php else: ?>
                    <span class="badge nt-badge-success rounded-pill px-2 py-1" style="font-size: 0.72rem;">
                        <i class="bi bi-check-circle-fill me-1"></i>All Stock Healthy
                    </span>
                <?php endif; ?>
            </div>
            <p class="text-nt-muted small mb-0">Official cafe ingredients, powders, syrups, dairy, freezer stocks, drinks &amp; packaging across <?= $summary['section_count'] ?> sections.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-garden btn-sm text-nowrap" data-bs-toggle="modal" data-bs-target="#addIngredientModal">
                <i class="bi bi-plus-circle me-1"></i> Add Ingredient
            </button>
            <?php if ($summary['alert_count'] > 0): ?>
                <button type="button" class="btn btn-outline-garden-dark btn-sm text-nowrap" data-bs-toggle="modal" data-bs-target="#bulkRestockModal">
                    <i class="bi bi-box-arrow-in-down me-1"></i> Restock Low (<?= $summary['alert_count'] ?>)
                </button>
            <?php endif; ?>
            <a href="<?= sanitize($basePath) ?>/admin/manage_inventory.php?export=inventory_csv" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-file-earmark-spreadsheet me-1 text-nt-primary"></i> Checklist CSV
            </a>
            <a href="<?= sanitize($basePath) ?>/admin/manage_inventory.php?export=stock_csv" class="btn btn-outline-garden-dark btn-sm text-nowrap">
                <i class="bi bi-clock-history me-1 text-nt-primary"></i> Logs CSV
            </a>
        </div>
    </div>

    <!-- 4 Interactive KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3 admin-anim-1">
            <div class="kpi-card-interactive items" onclick="quickFilterStock('')" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Ingredients</div>
                        <div class="kpi-metric-value font-monospace tabular-nums"><?= number_format($summary['total_skus']) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-box-seam"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>Across <?= $summary['section_count'] ?> sections</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-2">
            <div class="kpi-card-interactive revenue" onclick="quickFilterStock('low')" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Low Stock</div>
                        <div class="kpi-metric-value font-monospace tabular-nums"><?= number_format($summary['low_stock_count']) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-exclamation-circle"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>At or below threshold</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-3">
            <div class="kpi-card-interactive orders" onclick="quickFilterStock('out')" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Out of Stock</div>
                        <div class="kpi-metric-value font-monospace tabular-nums"><?= number_format($summary['out_of_stock_count']) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-x-octagon"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span>Needs restock / count</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3 admin-anim-4">
            <div class="kpi-card-interactive sales" onclick="switchInvTab('tab-movements')" role="button" tabindex="0">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="kpi-metric-label mb-1">Total Units</div>
                        <div class="kpi-metric-value font-monospace tabular-nums"><?= number_format($summary['total_units']) ?></div>
                    </div>
                    <div class="kpi-medallion"><i class="bi bi-layers"></i></div>
                </div>
                <div class="kpi-view-badge">
                    <span><?= count($movements) ?> movement logs</span>
                    <i class="bi bi-arrow-right"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- 3 Tabs: Ingredient Stock Levels / Section Summary / Movement Log -->
    <ul class="nav nav-pills mb-3 gap-2 flex-wrap" id="inventoryTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active btn-garden" id="tab-levels-btn" data-bs-toggle="pill" data-bs-target="#tab-levels" type="button" role="tab">
                <i class="bi bi-boxes me-1"></i> Ingredients &amp; Supplies
                <span class="badge bg-white text-nt-primary rounded-pill ms-1 font-monospace"><?= $summary['total_skus'] ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link btn-garden-outline" id="tab-summary-btn" data-bs-toggle="pill" data-bs-target="#tab-summary" type="button" role="tab">
                <i class="bi bi-grid-3x3-gap me-1"></i> Section Summary (<?= $summary['section_count'] ?>)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link btn-garden-outline" id="tab-movements-btn" data-bs-toggle="pill" data-bs-target="#tab-movements" type="button" role="tab">
                <i class="bi bi-clock-history me-1"></i> Stock Movement Log
                <span class="badge bg-white text-nt-primary rounded-pill ms-1 font-monospace"><?= count($movements) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <!-- TAB 1: INGREDIENT STOCK LEVELS -->
        <div class="tab-pane fade show active" id="tab-levels" role="tabpanel">
            <div class="card card-garden mb-3">
                <div class="card-body p-3">
                    <div class="row g-2 align-items-center">
                        <div class="col-12 col-md-5">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" id="invSearch" class="form-control" placeholder="Search ingredient, syrup, cup...">
                            </div>
                        </div>
                        <div class="col-6 col-md-4">
                            <select id="invSecFilter" class="form-select form-select-sm" aria-label="Filter by section">
                                <option value="">All Sections (<?= $summary['section_count'] ?>)</option>
                                <?php foreach ($sectionNames as $sec): ?>
                                    <option value="<?= sanitize($sec) ?>"><?= sanitize($sec) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-md-3">
                            <select id="invStateFilter" class="form-select form-select-sm" aria-label="Filter by stock status">
                                <option value="">All Stock States</option>
                                <option value="low">Low Stock (&le; Threshold)</option>
                                <option value="out">Out of Stock (0)</option>
                                <option value="healthy">In Stock (Healthy)</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card card-garden">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover align-middle mb-0 table-sm" id="inventoryTable">
                            <thead>
                                <tr>
                                    <th class="ps-3">Ingredient / Supply</th>
                                    <th>Section</th>
                                    <th>In Stock</th>
                                    <th class="pe-3 text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ingredients as $ing):
                                    $qty = (int)$ing['stock_qty'];
                                    $thresh = (int)$ing['low_stock_threshold'];
                                    if ($qty <= 0) {
                                        $state = 'out';
                                        $badgeCls = 'nt-badge-danger';
                                        $badgeText = 'Out of Stock';
                                        $barCls = 'bg-danger';
                                    } elseif ($qty <= $thresh) {
                                        $state = 'low';
                                        $badgeCls = 'nt-badge-gold';
                                        $badgeText = 'Low Stock';
                                        $barCls = 'bg-warning';
                                    } else {
                                        $state = 'healthy';
                                        $badgeCls = 'nt-badge-success';
                                        $badgeText = 'In Stock';
                                        $barCls = 'bg-success';
                                    }
                                    $pct = min(100, (int)round(($qty / max($thresh * 4, 10)) * 100));
                                    $searchKey = strtolower(trim($ing['name'] . ' ' . $ing['section'] . ' ' . $ing['category'] . ' ' . ($ing['remarks'] ?? '')));
                                ?>
                                <tr class="inv-row"
                                    data-name="<?= sanitize($searchKey) ?>"
                                    data-section="<?= sanitize($ing['section']) ?>"
                                    data-state="<?= $state ?>">
                                    <td class="inv-td-item ps-3">
                                        <div class="fw-bold text-nt-dark small"><?= sanitize($ing['name']) ?></div>
                                        <div class="d-flex align-items-center gap-1 flex-wrap mt-1">
                                            <span class="badge nt-badge-sage rounded-pill" style="font-size: 0.65rem;"><?= sanitize($ing['category']) ?></span>
                                            <?php if (!empty($ing['remarks'])): ?>
                                                <span class="badge bg-warm-surface border text-nt-muted rounded-pill" style="font-size: 0.65rem;">
                                                    <i class="bi bi-sticky me-1"></i><?= sanitize($ing['remarks']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="inv-td-sec">
                                        <span class="small fw-semibold text-nt-muted" style="font-size: 0.74rem;"><?= sanitize($ing['section']) ?></span>
                                    </td>
                                    <td class="inv-td-stock" style="min-width: 155px; max-width: 210px;">
                                        <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                                            <span class="badge rounded-pill <?= $badgeCls ?>" style="font-size: 0.68rem;"><?= $badgeText ?></span>
                                            <span class="fw-bold font-monospace tabular-nums small text-nt-dark"><?= $qty ?> <span class="text-nt-muted fw-normal"><?= sanitize($ing['unit']) ?></span></span>
                                        </div>
                                        <div class="progress mb-1" style="height: 5px; background: var(--nt-border-subtle);">
                                            <div class="progress-bar <?= $barCls ?>" role="progressbar" style="width: <?= $pct ?>%;"></div>
                                        </div>
                                        <div class="text-nt-muted font-monospace" style="font-size: 0.66rem;">Alert &le; <?= $thresh ?> <?= sanitize($ing['unit']) ?></div>
                                    </td>
                                    <td class="inv-td-actions pe-3 text-end text-nowrap">
                                        <button type="button" class="btn btn-xs btn-garden me-1"
                                                onclick="openStockInModal(<?= (int)$ing['id'] ?>, <?= htmlspecialchars(json_encode($ing['name']), ENT_QUOTES, 'UTF-8') ?>, <?= $qty ?>, <?= htmlspecialchars(json_encode($ing['unit']), ENT_QUOTES, 'UTF-8') ?>)"
                                                title="Stock In / Restock">
                                            <i class="bi bi-plus-lg"></i> In
                                        </button>
                                        <button type="button" class="btn btn-xs btn-outline-garden-dark me-1"
                                                onclick="openStockOutModal(<?= (int)$ing['id'] ?>, <?= htmlspecialchars(json_encode($ing['name']), ENT_QUOTES, 'UTF-8') ?>, <?= $qty ?>, <?= htmlspecialchars(json_encode($ing['unit']), ENT_QUOTES, 'UTF-8') ?>)"
                                                title="Stock Out / Usage / Spoilage">
                                            <i class="bi bi-dash-lg"></i> Out
                                        </button>
                                        <button type="button" class="btn btn-xs btn-outline-secondary"
                                                onclick="openEditIngModal(this)"
                                                data-id="<?= (int)$ing['id'] ?>"
                                                data-section="<?= htmlspecialchars($ing['section'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-category="<?= htmlspecialchars($ing['category'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-name="<?= htmlspecialchars($ing['name'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-qty="<?= $qty ?>"
                                                data-unit="<?= htmlspecialchars($ing['unit'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-threshold="<?= $thresh ?>"
                                                data-remarks="<?= htmlspecialchars((string)($ing['remarks'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                                title="Edit / Delete Ingredient">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <tr id="noInvRows" style="display: none;">
                                    <td colspan="4" class="text-center py-5 text-nt-muted">No ingredients match your search or filter.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-1 px-3 py-2 border-top bg-warm-surface small text-nt-muted">
                        <span id="invShowingCount" class="font-monospace">Showing <?= count($ingredients) ?> of <?= count($ingredients) ?> ingredients</span>
                        <span>Low stock alert highlights items &le; threshold</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 2: SECTION SUMMARY (MIRRORS EXCEL SUMMARY SHEET) -->
        <div class="tab-pane fade" id="tab-summary" role="tabpanel">
            <div class="card card-garden">
                <div class="card-header py-3 px-4 d-flex justify-content-between align-items-center">
                    <h5 class="card-title h6 fw-bold mb-0 text-nt-dark">
                        <i class="bi bi-grid-3x3-gap me-2 text-nt-primary"></i>Inventory Summary by Section
                    </h5>
                    <span class="badge nt-badge-sage rounded-pill font-monospace"><?= $summary['total_skus'] ?> Total SKUs &bull; <?= number_format($summary['total_units']) ?> Units</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover align-middle mb-0 table-sm">
                            <thead>
                                <tr>
                                    <th class="ps-4">Section</th>
                                    <th class="text-center">Total SKUs</th>
                                    <th class="text-end">Total Stock Units</th>
                                    <th class="text-center">Low Stock</th>
                                    <th class="text-center">Out of Stock</th>
                                    <th class="pe-4 text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($summary['sections'] as $sec): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-nt-dark small"><?= sanitize($sec['section']) ?></td>
                                    <td class="text-center font-monospace"><?= (int)$sec['sku_count'] ?></td>
                                    <td class="text-end font-monospace fw-bold text-nt-primary tabular-nums"><?= number_format((int)$sec['total_units']) ?></td>
                                    <td class="text-center">
                                        <?php if ((int)$sec['low_count'] > 0): ?>
                                            <span class="badge nt-badge-gold rounded-pill font-monospace"><?= (int)$sec['low_count'] ?></span>
                                        <?php else: ?>
                                            <span class="text-nt-muted small">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ((int)$sec['out_count'] > 0): ?>
                                            <span class="badge nt-badge-danger rounded-pill font-monospace"><?= (int)$sec['out_count'] ?></span>
                                        <?php else: ?>
                                            <span class="text-nt-muted small">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="pe-4 text-end">
                                        <button type="button" class="btn btn-xs btn-outline-garden-dark"
                                                onclick="inspectSection(<?= htmlspecialchars(json_encode($sec['section']), ENT_QUOTES, 'UTF-8') ?>)">
                                            Inspect <i class="bi bi-arrow-right ms-1"></i>
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 3: MOVEMENT HISTORY LOG -->
        <div class="tab-pane fade" id="tab-movements" role="tabpanel">
            <div class="card card-garden mb-3">
                <div class="card-body p-3">
                    <div class="row g-2 align-items-center">
                        <div class="col-12 col-md-6">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" id="moveSearch" class="form-control" placeholder="Search ingredient, section, staff, or remarks...">
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <select id="moveTypeFilter" class="form-select form-select-sm">
                                <option value="">All Movement Types</option>
                                <option value="stock_in">Stock In (+)</option>
                                <option value="stock_out">Stock Out (-)</option>
                                <option value="spoilage">Spoilage / Waste (-)</option>
                                <option value="adjustment">Manual Recount</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-2 text-md-end">
                            <span class="small text-nt-muted font-monospace" id="moveCountLabel"><?= count($movements) ?> records</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card card-garden">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover align-middle mb-0 table-sm">
                            <thead>
                                <tr>
                                    <th class="ps-3">Timestamp</th>
                                    <th>Ingredient</th>
                                    <th>Type / Shift</th>
                                    <th class="text-end">Delta</th>
                                    <th class="text-center">Before &rarr; After</th>
                                    <th>Recorded By</th>
                                    <th class="pe-3">Remarks</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($movements)): ?>
                                    <tr>
                                        <td colspan="7" class="text-center py-5 text-nt-muted">
                                            <i class="bi bi-inbox fs-3 d-block mb-2 text-nt-secondary"></i>
                                            No ingredient stock movements logged yet. Use <strong>+ In</strong> or <strong>− Out</strong> on any ingredient to start tracking shift usage.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($movements as $mv):
                                        $mType = (string)$mv['movement_type'];
                                        $typeMap = [
                                            'stock_in'   => ['nt-badge-success', 'Stock In'],
                                            'stock_out'  => ['nt-badge-info', 'Stock Out'],
                                            'spoilage'   => ['nt-badge-danger', 'Spoilage'],
                                            'adjustment' => ['nt-badge-gold', 'Adjustment'],
                                        ];
                                        [$mBadge, $mLabel] = $typeMap[$mType] ?? ['nt-badge-neutral', ucfirst($mType)];
                                        $delta = (int)$mv['qty_change'];
                                        $searchKey = strtolower(trim($mv['ingredient_name'] . ' ' . $mv['section'] . ' ' . ($mv['remarks'] ?? '') . ' ' . ($mv['actor_name'] ?? '')));
                                    ?>
                                    <tr class="move-row" data-type="<?= sanitize($mType) ?>" data-search="<?= sanitize($searchKey) ?>">
                                        <td class="ps-3 small text-nt-muted font-monospace text-nowrap"><?= date('M j, Y h:i A', strtotime($mv['created_at'])) ?></td>
                                        <td>
                                            <div class="fw-semibold text-nt-dark small"><?= sanitize($mv['ingredient_name']) ?></div>
                                            <div class="text-nt-muted" style="font-size: 0.68rem;"><?= sanitize($mv['section']) ?></div>
                                        </td>
                                        <td class="text-nowrap">
                                            <span class="badge rounded-pill <?= $mBadge ?>"><?= $mLabel ?></span>
                                            <?php if (!empty($mv['shift']) && $mv['shift'] !== 'ANY'): ?>
                                                <span class="badge bg-warm-surface border text-nt-dark rounded-pill ms-1" style="font-size: 0.65rem;"><?= sanitize($mv['shift']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end fw-bold font-monospace tabular-nums <?= $delta >= 0 ? 'text-success' : 'text-danger' ?>">
                                            <?= $delta >= 0 ? '+' . $delta : $delta ?>
                                        </td>
                                        <td class="text-center font-monospace small text-nt-muted tabular-nums">
                                            <?= (int)$mv['before_qty'] ?> &rarr; <strong class="text-nt-dark"><?= (int)$mv['after_qty'] ?></strong>
                                        </td>
                                        <td class="small"><?= sanitize($mv['actor_name']) ?></td>
                                        <td class="pe-3 small text-nt-muted"><?= sanitize((string)($mv['remarks'] ?? '—')) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: STOCK IN -->
<div class="modal fade" id="stockInModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-box-arrow-in-down me-2 text-nt-gold"></i>Stock In / Restock</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="ing_stock_in">
                <input type="hidden" name="ingredient_id" id="inIngId">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <div class="fw-bold text-nt-dark" id="inIngName"></div>
                        <div class="small font-monospace text-nt-primary">Current Stock: <span id="inCurrentQty">0</span></div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="inQty" class="form-label small fw-semibold">Quantity to Add *</label>
                            <input type="number" class="form-control form-control-sm font-monospace" id="inQty" name="qty" min="1" max="10000" value="5" required>
                        </div>
                        <div class="col-5">
                            <label for="inShift" class="form-label small fw-semibold">Shift</label>
                            <select class="form-select form-select-sm" id="inShift" name="shift">
                                <option value="AM">AM Shift</option>
                                <option value="PM">PM Shift</option>
                            </select>
                        </div>
                    </div>
                    <div class="d-flex gap-1 mb-3">
                        <button type="button" class="btn btn-xs btn-outline-garden-dark" onclick="document.getElementById('inQty').value=1">+1</button>
                        <button type="button" class="btn btn-xs btn-outline-garden-dark" onclick="document.getElementById('inQty').value=5">+5</button>
                        <button type="button" class="btn btn-xs btn-outline-garden-dark" onclick="document.getElementById('inQty').value=10">+10</button>
                        <button type="button" class="btn btn-xs btn-outline-garden-dark" onclick="document.getElementById('inQty').value=20">+20</button>
                    </div>
                    <div class="mb-1">
                        <label for="inRemarks" class="form-label small fw-semibold">Remarks / Supplier</label>
                        <input type="text" class="form-control form-control-sm" id="inRemarks" name="remarks" placeholder="e.g. Grocery delivery, restock" maxlength="160">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm"><i class="bi bi-check-lg me-1"></i>Add Stock</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: STOCK OUT / SPOILAGE -->
<div class="modal fade" id="stockOutModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header nt-modal-header-wood">
                <h6 class="modal-title fw-bold"><i class="bi bi-box-arrow-up me-2 text-nt-gold"></i>Stock Out / Spoilage</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="ing_stock_out">
                <input type="hidden" name="ingredient_id" id="outIngId">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <div class="fw-bold text-nt-dark" id="outIngName"></div>
                        <div class="small font-monospace text-nt-muted">Available: <strong id="outCurrentQty">0</strong></div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="outType" class="form-label small fw-semibold">Type *</label>
                            <select class="form-select form-select-sm" id="outType" name="movement_type">
                                <option value="stock_out">Shift Usage (Out Stock)</option>
                                <option value="spoilage">Spoilage / Expired / Waste</option>
                            </select>
                        </div>
                        <div class="col-3">
                            <label for="outShift" class="form-label small fw-semibold">Shift</label>
                            <select class="form-select form-select-sm" id="outShift" name="shift">
                                <option value="AM">AM</option>
                                <option value="PM">PM</option>
                            </select>
                        </div>
                        <div class="col-3">
                            <label for="outQty" class="form-label small fw-semibold">Qty *</label>
                            <input type="number" class="form-control form-control-sm font-monospace" id="outQty" name="qty" min="1" max="10000" value="1" required>
                        </div>
                    </div>
                    <div class="mb-1">
                        <label for="outRemarks" class="form-label small fw-semibold">Remarks</label>
                        <input type="text" class="form-control form-control-sm" id="outRemarks" name="remarks" placeholder="e.g. Opened for AM shift / Expired batch" maxlength="160">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm"><i class="bi bi-check-lg me-1"></i>Record Out Stock</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: ADD INGREDIENT -->
<div class="modal fade" id="addIngredientModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-plus-circle me-2 text-nt-gold"></i>Add Cafe Ingredient / Supply</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="ing_add">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label for="addIngSection" class="form-label small fw-semibold">Section *</label>
                        <select class="form-select form-select-sm" id="addIngSection" name="section" onchange="document.getElementById('customSecWrap').style.display = this.value==='__CUSTOM__' ? 'block' : 'none';" required>
                            <?php foreach ($sectionNames as $sec): ?>
                                <option value="<?= sanitize($sec) ?>"><?= sanitize($sec) ?></option>
                            <?php endforeach; ?>
                            <option value="__CUSTOM__">+ Create New Section...</option>
                        </select>
                    </div>
                    <div class="mb-3" id="customSecWrap" style="display: none;">
                        <label for="addCustomSec" class="form-label small fw-semibold">New Section Name *</label>
                        <input type="text" class="form-control form-control-sm" id="addCustomSec" name="custom_section" placeholder="e.g. CLEANING SUPPLIES" maxlength="64">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="addIngName" class="form-label small fw-semibold">Ingredient / Supply Name *</label>
                            <input type="text" class="form-control form-control-sm" id="addIngName" name="name" placeholder="e.g. Oat Milk" required maxlength="120">
                        </div>
                        <div class="col-5">
                            <label for="addIngCat" class="form-label small fw-semibold">Sub-Category</label>
                            <input type="text" class="form-control form-control-sm" id="addIngCat" name="category" placeholder="e.g. Dairy" maxlength="64">
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label for="addIngQty" class="form-label small fw-semibold">Initial Stock *</label>
                            <input type="number" class="form-control form-control-sm font-monospace" id="addIngQty" name="stock_qty" min="0" value="5" required>
                        </div>
                        <div class="col-4">
                            <label for="addIngUnit" class="form-label small fw-semibold">Unit *</label>
                            <input type="text" class="form-control form-control-sm" id="addIngUnit" name="unit" value="packs" placeholder="packs, pcs, bottles" required maxlength="30">
                        </div>
                        <div class="col-4">
                            <label for="addIngThresh" class="form-label small fw-semibold">Low Alert &le;</label>
                            <input type="number" class="form-control form-control-sm font-monospace" id="addIngThresh" name="low_stock_threshold" min="0" value="2" required>
                        </div>
                    </div>
                    <div class="mb-1">
                        <label for="addIngRemarks" class="form-label small fw-semibold">Remarks (Optional)</label>
                        <input type="text" class="form-control form-control-sm" id="addIngRemarks" name="remarks" placeholder="e.g. Freezer, 2 big 3 small" maxlength="160">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm"><i class="bi bi-check-lg me-1"></i>Save Ingredient</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: EDIT INGREDIENT -->
<div class="modal fade" id="editIngredientModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2 text-nt-gold"></i>Edit Ingredient / Supply</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="ing_edit">
                <input type="hidden" name="ingredient_id" id="editIngId">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label for="editIngSection" class="form-label small fw-semibold">Section *</label>
                        <select class="form-select form-select-sm" id="editIngSection" name="section" required>
                            <?php foreach ($sectionNames as $sec): ?>
                                <option value="<?= sanitize($sec) ?>"><?= sanitize($sec) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="editIngName" class="form-label small fw-semibold">Ingredient Name *</label>
                            <input type="text" class="form-control form-control-sm" id="editIngName" name="name" required maxlength="120">
                        </div>
                        <div class="col-5">
                            <label for="editIngCat" class="form-label small fw-semibold">Sub-Category</label>
                            <input type="text" class="form-control form-control-sm" id="editIngCat" name="category" maxlength="64">
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label for="editIngQty" class="form-label small fw-semibold">Stock Qty *</label>
                            <input type="number" class="form-control form-control-sm font-monospace" id="editIngQty" name="stock_qty" min="0" required>
                        </div>
                        <div class="col-4">
                            <label for="editIngUnit" class="form-label small fw-semibold">Unit *</label>
                            <input type="text" class="form-control form-control-sm" id="editIngUnit" name="unit" required maxlength="30">
                        </div>
                        <div class="col-4">
                            <label for="editIngThresh" class="form-label small fw-semibold">Low Alert &le;</label>
                            <input type="number" class="form-control form-control-sm font-monospace" id="editIngThresh" name="low_stock_threshold" min="0" required>
                        </div>
                    </div>
                    <div class="mb-1">
                        <label for="editIngRemarks" class="form-label small fw-semibold">Remarks</label>
                        <input type="text" class="form-control form-control-sm" id="editIngRemarks" name="remarks" maxlength="160">
                    </div>
                </div>
                <div class="modal-footer justify-content-between py-2">
                    <button type="button" class="btn btn-outline-danger btn-sm" onclick="archiveCurrentIngredient()"><i class="bi bi-trash me-1"></i>Remove</button>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-garden btn-sm"><i class="bi bi-check-lg me-1"></i>Save Changes</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL: BULK RESTOCK LOW -->
<div class="modal fade" id="bulkRestockModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title fw-bold"><i class="bi bi-box-arrow-in-down me-2 text-nt-gold"></i>Bulk Restock Low Items</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= $csrfField ?>
                <input type="hidden" name="action" value="bulk_restock_low">
                <div class="modal-body p-4 bg-warm-surface">
                    <p class="small text-nt-muted">Replenish all <strong><?= $summary['alert_count'] ?></strong> low/out-of-stock ingredients up to the target count below.</p>
                    <div class="row g-2 mb-3">
                        <div class="col-7">
                            <label for="bulkTargetQty" class="form-label small fw-semibold">Target Count *</label>
                            <input type="number" class="form-control form-control-sm font-monospace" id="bulkTargetQty" name="target_qty" min="3" max="500" value="10" required>
                        </div>
                        <div class="col-5">
                            <label for="bulkShift" class="form-label small fw-semibold">Shift</label>
                            <select class="form-select form-select-sm" id="bulkShift" name="shift">
                                <option value="AM">AM</option>
                                <option value="PM">PM</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-1">
                        <label for="bulkRemarks" class="form-label small fw-semibold">Remarks</label>
                        <input type="text" class="form-control form-control-sm" id="bulkRemarks" name="remarks" value="Bulk low-stock replenishment" maxlength="160">
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm">Replenish All</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Hidden Archive Form -->
<form id="deleteIngForm" method="POST" action="" style="display: none;">
    <?= $csrfField ?>
    <input type="hidden" name="action" value="ing_delete">
    <input type="hidden" name="ingredient_id" id="deleteIngId">
</form>

<script>
    <?php if ($successMsg): ?>
    document.addEventListener('DOMContentLoaded', () => {
        Swal.fire({ icon: 'success', title: 'Inventory Updated', text: <?= safeJsonForHtml($successMsg) ?>, timer: 2400, showConfirmButton: false });
    });
    <?php endif; ?>
    <?php if ($errorMsg): ?>
    document.addEventListener('DOMContentLoaded', () => {
        Swal.fire({ icon: 'error', title: 'Error', text: <?= safeJsonForHtml($errorMsg) ?> });
    });
    <?php endif; ?>

    function switchInvTab(tabId) {
        const btn = document.getElementById(tabId + '-btn');
        if (btn && typeof bootstrap !== 'undefined') {
            bootstrap.Tab.getOrCreateInstance(btn).show();
        }
    }

    function quickFilterStock(state) {
        switchInvTab('tab-levels');
        const secSel = document.getElementById('invSecFilter');
        const stSel = document.getElementById('invStateFilter');
        if (state === '' && secSel) secSel.value = '';
        if (stSel) {
            stSel.value = state;
            stSel.dispatchEvent(new Event('change'));
        }
    }

    function inspectSection(sectionName) {
        switchInvTab('tab-levels');
        const secSel = document.getElementById('invSecFilter');
        const stSel = document.getElementById('invStateFilter');
        if (stSel) stSel.value = '';
        if (secSel) {
            secSel.value = sectionName;
            secSel.dispatchEvent(new Event('change'));
        }
    }

    function openStockInModal(id, name, qty, unit) {
        document.getElementById('inIngId').value = id;
        document.getElementById('inIngName').textContent = name;
        document.getElementById('inCurrentQty').textContent = `${qty} ${unit}`;
        document.getElementById('inQty').value = 5;
        document.getElementById('inRemarks').value = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('stockInModal')).show();
    }

    function openStockOutModal(id, name, qty, unit) {
        document.getElementById('outIngId').value = id;
        document.getElementById('outIngName').textContent = name;
        document.getElementById('outCurrentQty').textContent = `${qty} ${unit}`;
        document.getElementById('outQty').value = 1;
        document.getElementById('outRemarks').value = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('stockOutModal')).show();
    }

    function openEditIngModal(btn) {
        document.getElementById('editIngId').value = btn.dataset.id;
        document.getElementById('editIngSection').value = btn.dataset.section;
        document.getElementById('editIngCat').value = btn.dataset.category;
        document.getElementById('editIngName').value = btn.dataset.name;
        document.getElementById('editIngQty').value = btn.dataset.qty;
        document.getElementById('editIngUnit').value = btn.dataset.unit;
        document.getElementById('editIngThresh').value = btn.dataset.threshold;
        document.getElementById('editIngRemarks').value = btn.dataset.remarks || '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('editIngredientModal')).show();
    }

    function archiveCurrentIngredient() {
        const id = document.getElementById('editIngId').value;
        const name = document.getElementById('editIngName').value;
        Swal.fire({
            title: 'Remove Ingredient?',
            text: `Remove "${name}" from the active inventory checklist?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#B83232',
            cancelButtonColor: '#5A655C',
            confirmButtonText: 'Yes, remove'
        }).then(res => {
            if (res.isConfirmed) {
                document.getElementById('deleteIngId').value = id;
                document.getElementById('deleteIngForm').submit();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('#inventoryTabs button[data-bs-toggle="pill"]').forEach(btn => {
            btn.addEventListener('shown.bs.tab', () => {
                document.querySelectorAll('#inventoryTabs button').forEach(b => {
                    b.classList.remove('btn-garden');
                    b.classList.add('btn-garden-outline');
                });
                btn.classList.add('btn-garden');
                btn.classList.remove('btn-garden-outline');
            });
        });

        const invSearch = document.getElementById('invSearch');
        const invSec = document.getElementById('invSecFilter');
        const invState = document.getElementById('invStateFilter');
        const invRows = Array.from(document.querySelectorAll('.inv-row'));
        const noInvRows = document.getElementById('noInvRows');
        const showingEl = document.getElementById('invShowingCount');

        function filterInventory() {
            const q = (invSearch.value || '').toLowerCase().trim();
            const sec = invSec.value;
            const st = invState.value;
            let visible = 0;

            invRows.forEach(r => {
                const matchQ = !q || (r.dataset.name || '').includes(q);
                const matchSec = !sec || r.dataset.section === sec;
                const matchSt = !st || r.dataset.state === st;
                const show = matchQ && matchSec && matchSt;
                r.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            if (noInvRows) noInvRows.style.display = visible === 0 ? '' : 'none';
            if (showingEl) showingEl.textContent = `Showing ${visible} of ${invRows.length} ingredients`;
        }
        invSearch.addEventListener('input', filterInventory);
        invSec.addEventListener('change', filterInventory);
        invState.addEventListener('change', filterInventory);

        const moveSearch = document.getElementById('moveSearch');
        const moveType = document.getElementById('moveTypeFilter');
        const moveRows = Array.from(document.querySelectorAll('.move-row'));
        const moveCount = document.getElementById('moveCountLabel');

        function filterMoves() {
            const q = (moveSearch.value || '').toLowerCase().trim();
            const t = moveType.value;
            let visible = 0;
            moveRows.forEach(r => {
                const show = (!q || (r.dataset.search || '').includes(q)) && (!t || r.dataset.type === t);
                r.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            if (moveCount) moveCount.textContent = `${visible} records`;
        }
        moveSearch.addEventListener('input', filterMoves);
        moveType.addEventListener('change', filterMoves);
    });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
