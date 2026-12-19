<?php
require NT_APP_DIR . '/Views/layouts/header.php';
require NT_APP_DIR . '/Views/layouts/navbar.php';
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
                        <div class="col-12 col-lg-5">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" id="invSearch" class="form-control" placeholder="Search ingredient, syrup, cup...">
                            </div>
                        </div>
                        <div class="col-6 col-lg-4">
                            <select id="invSecFilter" class="form-select form-select-sm" aria-label="Filter by section">
                                <option value="">All Sections (<?= $summary['section_count'] ?>)</option>
                                <?php foreach ($sectionNames as $sec): ?>
                                    <option value="<?= sanitize($sec) ?>"><?= sanitize($sec) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6 col-lg-3">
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

            <div class="card card-garden mobile-card-wrapper">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-garden table-hover align-middle mb-0 table-sm" id="movementLogTable">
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
                                        <td class="mv-td-time ps-3 small text-nt-muted font-monospace text-nowrap"><?= date('M j, Y h:i A', strtotime($mv['created_at'])) ?></td>
                                        <td class="mv-td-ing">
                                            <div class="fw-semibold text-nt-dark small"><?= sanitize($mv['ingredient_name']) ?></div>
                                            <div class="text-nt-muted" style="font-size: 0.68rem;"><?= sanitize($mv['section']) ?></div>
                                        </td>
                                        <td class="mv-td-type text-nowrap">
                                            <span class="badge rounded-pill <?= $mBadge ?>"><?= $mLabel ?></span>
                                            <?php if (!empty($mv['shift']) && $mv['shift'] !== 'ANY'): ?>
                                                <span class="badge bg-warm-surface border text-nt-dark rounded-pill ms-1" style="font-size: 0.65rem;"><?= sanitize($mv['shift']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="mv-td-delta text-end fw-bold font-monospace tabular-nums <?= $delta >= 0 ? 'text-success' : 'text-danger' ?>">
                                            <?= $delta >= 0 ? '+' . $delta : $delta ?>
                                        </td>
                                        <td class="mv-td-flow text-center font-monospace small text-nt-muted tabular-nums">
                                            <?= (int)$mv['before_qty'] ?> &rarr; <strong class="text-nt-dark"><?= (int)$mv['after_qty'] ?></strong>
                                        </td>
                                        <td class="mv-td-user small"><?= sanitize($mv['actor_name']) ?></td>
                                        <td class="mv-td-remarks pe-3 small text-nt-muted"><?= sanitize((string)($mv['remarks'] ?? '—')) ?></td>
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

<?php require NT_APP_DIR . '/Views/layouts/footer.php'; ?>
