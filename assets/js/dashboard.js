document.addEventListener('DOMContentLoaded', function() {
    const chartFontFamily = "'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif";
    const chartMonoFont = "'JetBrains Mono', ui-monospace, monospace";

    // 0. SMOOTH KPI COUNT-UP ANIMATION (Progressive, respects reduced-motion)
    const prefersReduced = (typeof window !== 'undefined' && window.matchMedia)
        ? window.matchMedia('(prefers-reduced-motion: reduce)').matches
        : true;
    if (!prefersReduced && typeof requestAnimationFrame === 'function' && typeof document.querySelectorAll === 'function') {
        const counters = document.querySelectorAll('[data-countup]');
        counters.forEach(el => {
            const target = parseFloat(el.getAttribute('data-countup') || '0');
            if (!target || target <= 0) return;
            const prefix = el.getAttribute('data-prefix') || '';
            const decimals = parseInt(el.getAttribute('data-decimals') || '0', 10);
            const duration = 680;
            const start = performance.now();

            function step(now) {
                const progress = Math.min(1, (now - start) / duration);
                const eased = 1 - Math.pow(1 - progress, 3);
                const current = target * eased;
                el.textContent = prefix + current.toLocaleString('en-PH', {
                    minimumFractionDigits: decimals,
                    maximumFractionDigits: decimals
                });
                if (progress < 1) {
                    requestAnimationFrame(step);
                }
            }
            requestAnimationFrame(step);
        });
    }

    // 1. REVENUE TREND CHART (Smart Bar for sparse <= 3 days, Smooth Area Line for 4+ days)
    const revenueCanvas = document.getElementById('revenueChart');
    if (revenueCanvas && DASHBOARD_DATA && typeof Chart !== 'undefined') {
        const ctx = revenueCanvas.getContext('2d');
        const pointCount = Array.isArray(DASHBOARD_DATA.salesDates) ? DASHBOARD_DATA.salesDates.length : 0;
        const useBarMode = pointCount > 0 && pointCount <= 3;

        const gradient = ctx.createLinearGradient(0, 0, 0, 300);
        gradient.addColorStop(0, useBarMode ? 'rgba(27, 67, 50, 0.92)' : 'rgba(27, 67, 50, 0.26)');
        gradient.addColorStop(0.7, useBarMode ? 'rgba(45, 90, 39, 0.78)' : 'rgba(127, 160, 101, 0.09)');
        gradient.addColorStop(1, useBarMode ? 'rgba(127, 160, 101, 0.55)' : 'rgba(247, 244, 236, 0)');

        new Chart(ctx, {
            type: useBarMode ? 'bar' : 'line',
            data: {
                labels: pointCount > 0 ? DASHBOARD_DATA.salesDates : ['No Sales Yet'],
                datasets: [{
                    label: 'Daily Revenue',
                    data: pointCount > 0 ? DASHBOARD_DATA.salesTotals : [0],
                    borderColor: '#1B4332',
                    backgroundColor: gradient,
                    borderWidth: useBarMode ? 0 : 2.5,
                    borderRadius: useBarMode ? 10 : 0,
                    maxBarThickness: 48,
                    pointBackgroundColor: '#FFFDF9',
                    pointBorderColor: '#1B4332',
                    pointBorderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6.5,
                    pointHoverBackgroundColor: '#D49A4A',
                    pointHoverBorderColor: '#0F291E',
                    fill: !useBarMode,
                    tension: 0.38
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: {
                    duration: prefersReduced ? 0 : 750,
                    easing: 'easeOutQuart'
                },
                interaction: {
                    mode: 'index',
                    intersect: false
                },
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
                        backgroundColor: '#0F291E',
                        titleColor: '#FCE9C8',
                        bodyColor: '#FFFDF9',
                        borderColor: 'rgba(212, 154, 74, 0.45)',
                        borderWidth: 1,
                        padding: 12,
                        cornerRadius: 10,
                        titleFont: { family: chartFontFamily, weight: '600', size: 12 },
                        bodyFont: { family: chartMonoFont, weight: '600', size: 12 },
                        callbacks: {
                            label: function(context) {
                                let label = context.dataset.label || '';
                                if (label) {
                                    label += ': ';
                                }
                                if (context.parsed.y !== null) {
                                    label += new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(context.parsed.y);
                                }
                                return label;
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: {
                            display: false
                        },
                        border: {
                            color: '#E5DFD3'
                        },
                        ticks: {
                            color: '#5A655C',
                            font: { family: chartFontFamily, size: 11, weight: '600' }
                        }
                    },
                    y: {
                        beginAtZero: true,
                        border: {
                            display: false
                        },
                        grid: {
                            color: '#ECE7DC',
                            tickLength: 0
                        },
                        ticks: {
                            color: '#5A655C',
                            padding: 8,
                            font: { family: chartMonoFont, size: 11 },
                            callback: function(value) {
                                return '₱' + Number(value).toLocaleString('en-PH');
                            }
                        }
                    }
                }
            }
        });
    }

    // 2. PAYMENT METHOD CHART (Evergreen vs Warm Gold Doughnut)
    const paymentCanvas = document.getElementById('paymentChart');
    if (paymentCanvas && DASHBOARD_DATA && typeof Chart !== 'undefined') {
        const pCtx = paymentCanvas.getContext('2d');

        new Chart(pCtx, {
            type: 'doughnut',
            data: {
                labels: ['Cash', 'GCash'],
                datasets: [{
                    data: [
                        DASHBOARD_DATA.paymentMethods.cash || 0,
                        DASHBOARD_DATA.paymentMethods.gcash || 0
                    ],
                    backgroundColor: ['#1B4332', '#D49A4A'],
                    hoverBackgroundColor: ['#0F291E', '#B4690E'],
                    borderColor: '#FFFFFF',
                    borderWidth: 3,
                    hoverOffset: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '72%',
                animation: {
                    duration: prefersReduced ? 0 : 800,
                    easing: 'easeOutQuart'
                },
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            padding: 16,
                            usePointStyle: true,
                            pointStyle: 'circle',
                            color: '#1F2620',
                            font: { family: chartFontFamily, size: 12, weight: '600' }
                        }
                    },
                    tooltip: {
                        backgroundColor: '#0F291E',
                        titleColor: '#FCE9C8',
                        bodyColor: '#FFFDF9',
                        borderColor: 'rgba(212, 154, 74, 0.45)',
                        borderWidth: 1,
                        padding: 11,
                        cornerRadius: 10,
                        titleFont: { family: chartFontFamily, weight: '600', size: 12 },
                        bodyFont: { family: chartMonoFont, weight: '600', size: 12 },
                        callbacks: {
                            label: function(context) {
                                let label = context.label || '';
                                let value = context.parsed || 0;
                                let meta = (context.chart && context.chart._metasets && context.chart._metasets[context.datasetIndex]) ? context.chart._metasets[context.datasetIndex] : null;
                                let total = meta ? meta.total : 0;
                                let percentage = total > 0 ? (Math.round((value / total) * 100) + '%') : '0%';
                                const revKey = label.toLowerCase();
                                const rev = (DASHBOARD_DATA.paymentRevenue && typeof DASHBOARD_DATA.paymentRevenue[revKey] === 'number')
                                    ? ` — ₱${DASHBOARD_DATA.paymentRevenue[revKey].toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
                                    : '';
                                return `${label}: ${value} (${percentage})${rev}`;
                            }
                        }
                    }
                }
            }
        });
    }

    // 2B. PEAK ORDER HOURS CHART (Bar Chart)
    const peakCanvas = document.getElementById('peakHoursChart');
    if (peakCanvas && DASHBOARD_DATA && Array.isArray(DASHBOARD_DATA.peakHourLabels) && typeof Chart !== 'undefined') {
        const pkCtx = peakCanvas.getContext('2d');
        new Chart(pkCtx, {
            type: 'bar',
            data: {
                labels: DASHBOARD_DATA.peakHourLabels,
                datasets: [{
                    label: 'Orders',
                    data: DASHBOARD_DATA.peakHourCounts || [],
                    backgroundColor: 'rgba(27, 67, 50, 0.84)',
                    hoverBackgroundColor: '#D49A4A',
                    borderRadius: 6,
                    maxBarThickness: 22
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0F291E',
                        titleColor: '#FCE9C8',
                        bodyColor: '#FFFDF9',
                        cornerRadius: 8,
                        padding: 10
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#5A655C', font: { family: chartFontFamily, size: 10 } }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: { stepSize: 1, precision: 0, color: '#5A655C', font: { family: chartMonoFont, size: 10 } },
                        grid: { color: '#ECE7DC' }
                    }
                }
            }
        });
    }

    // 2C. ADMIN QUICK VOID / REFUND HELPER
    window.adminVoidOrder = async function(orderId, orderRef, totalAmount) {
        if (typeof Swal === 'undefined') return;
        const result = await Swal.fire({
            title: `Void / Refund ${orderRef}?`,
            html: `
                <div class="text-start small">
                    <p class="text-muted mb-2">Total: <strong class="font-monospace">₱${Number(totalAmount || 0).toFixed(2)}</strong>. Any tracked stock will be restored automatically.</p>
                    <label class="form-label small fw-semibold">Action</label>
                    <select id="swalVoidType" class="form-select form-select-sm mb-2">
                        <option value="voided">Void Order</option>
                        <option value="refunded">Refund Order</option>
                    </select>
                    <label class="form-label small fw-semibold">Reason *</label>
                    <input id="swalVoidReason" class="form-control form-control-sm" placeholder="e.g. Duplicate punch / Customer refund">
                </div>
            `,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#B83232',
            cancelButtonColor: '#5A655C',
            confirmButtonText: 'Confirm Void / Refund',
            preConfirm: () => {
                const reason = (document.getElementById('swalVoidReason')?.value || '').trim();
                const voidType = document.getElementById('swalVoidType')?.value || 'voided';
                if (reason.length < 3) {
                    Swal.showValidationMessage('Please enter a reason (at least 3 characters).');
                    return false;
                }
                return { reason, voidType };
            }
        });
        if (!result.isConfirmed || !result.value) return;

        try {
            const res = await fetch(`${DASHBOARD_DATA.basePath}/api/order_void.php`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({
                    order_id: orderId,
                    void_type: result.value.voidType,
                    reason: result.value.reason,
                    csrf_token: DASHBOARD_DATA.csrfToken
                })
            });
            const data = await res.json();
            if (data && data.new_csrf_token) DASHBOARD_DATA.csrfToken = data.new_csrf_token;
            if (data && data.success) {
                await Swal.fire({
                    icon: 'success',
                    title: 'Order Updated',
                    text: `${data.order_ref} marked as ${data.status}.`,
                    timer: 1800,
                    showConfirmButton: false
                });
                window.location.reload();
            } else {
                Swal.fire('Error', (data && data.message) || 'Could not void order.', 'error');
            }
        } catch (err) {
            Swal.fire('Network Error', 'Failed to contact the server.', 'error');
        }
    };

    // 3. TRANSACTION FILTER & SEARCH functionality (Unified + Full-History Server Search)
    const searchInput = document.getElementById('modalSearchOrders');
    const btnFilterDates = document.getElementById('btnFilterDates');
    const btnResetFilter = document.getElementById('btnResetFilter');
    let remoteOrderSearchTimer = null;

    function escapeDashHtml(val) {
        return String(val ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function renderRemoteTransactions(orders, totalCount) {
        const tbody = document.getElementById('transactionsTableBody');
        const countDisplay = document.getElementById('transactionCount');
        if (!tbody) return;

        if (!Array.isArray(orders) || orders.length === 0) {
            tbody.innerHTML = '<tr id="noTransactionsRow"><td colspan="7" class="text-center py-4 text-nt-muted">No matching transactions found.</td></tr>';
            if (countDisplay) countDisplay.textContent = 'Showing 0 transactions';
            return;
        }

        tbody.innerHTML = orders.map(order => {
            const d = new Date(order.created_at ? order.created_at.replace(' ', 'T') : Date.now());
            const dateIso = isNaN(d.getTime()) ? '' : `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
            const dateLabel = isNaN(d.getTime()) ? String(order.created_at) : d.toLocaleString('en-US', {
                month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true
            });
            const method = String(order.payment_method || 'cash').toLowerCase();
            const badgeCls = method === 'cash' ? 'nt-badge-success' : 'nt-badge-gold';
            const st = String(order.status || 'completed').toLowerCase();
            const stHtml = st !== 'completed' ? `<span class="badge rounded-pill nt-badge-danger text-uppercase ms-1" style="font-size:0.62rem;">${escapeDashHtml(st)}</span>` : '';
            const totalCls = st !== 'completed' ? 'text-decoration-line-through text-nt-muted' : 'text-nt-primary';
            const searchTxt = `${order.order_ref} ${order.cashier_name}`.toLowerCase();
            return `
                <tr class="transaction-row" data-date="${escapeDashHtml(dateIso)}" data-search="${escapeDashHtml(searchTxt)}">
                    <td class="fw-bold text-nt-dark font-monospace">${escapeDashHtml(order.order_ref)}</td>
                    <td>${escapeDashHtml(order.cashier_name)}</td>
                    <td class="font-monospace tabular-nums">₱${Number(order.subtotal || 0).toFixed(2)}</td>
                    <td class="font-monospace tabular-nums">₱${Number(order.discount || 0).toFixed(2)}</td>
                    <td class="fw-bold font-monospace tabular-nums ${totalCls}">₱${Number(order.total || 0).toFixed(2)}</td>
                    <td><span class="badge rounded-pill ${badgeCls}">${escapeDashHtml(method.charAt(0).toUpperCase() + method.slice(1))}</span>${stHtml}</td>
                    <td class="text-nt-muted small font-monospace tabular-nums">${escapeDashHtml(dateLabel)}</td>
                </tr>
            `;
        }).join('');

        if (countDisplay) {
            const shown = orders.length;
            const total = Number(totalCount || shown);
            countDisplay.textContent = total > shown
                ? `Showing ${shown} of ${total} matching transactions`
                : `Showing ${total} transactions`;
        }
    }

    function queryRemoteTransactions(term, startDate, endDate) {
        if (typeof fetch !== 'function' || typeof DASHBOARD_DATA === 'undefined' || !DASHBOARD_DATA || typeof DASHBOARD_DATA.basePath !== 'string') {
            return;
        }
        clearTimeout(remoteOrderSearchTimer);
        remoteOrderSearchTimer = setTimeout(async () => {
            try {
                const params = new URLSearchParams({
                    q: term || '',
                    start_date: startDate || '',
                    end_date: endDate || '',
                    page: '1',
                    per_page: '100'
                });
                const res = await fetch(`${DASHBOARD_DATA.basePath}/api/orders_search.php?${params.toString()}`, {
                    headers: { 'Accept': 'application/json' }
                });
                if (!res.ok) return;
                const data = await res.json();
                if (data && data.success) {
                    renderRemoteTransactions(data.orders || [], data.total_count || 0);
                }
            } catch (e) {}
        }, 200);
    }

    function filterTransactions(start, end) {
        const term = (searchInput ? searchInput.value : '').toLowerCase().trim();
        const startDate = (typeof start === 'string') ? start : (document.getElementById('filterStartDate')?.value || '');
        const endDate = (typeof end === 'string') ? end : (document.getElementById('filterEndDate')?.value || '');
        const rows = document.querySelectorAll('.transaction-row');
        const noDataRow = document.getElementById('noTransactionsRow');
        let visibleCount = 0;

        rows.forEach(row => {
            const rowDate = row.getAttribute('data-date') || '';
            const searchTxt = (row.getAttribute('data-search') || '').toLowerCase();
            let show = true;

            if (term && !searchTxt.includes(term)) {
                show = false;
            }
            if (startDate && rowDate < startDate) {
                show = false;
            }
            if (endDate && rowDate > endDate) {
                show = false;
            }

            if (show) {
                row.style.display = '';
                visibleCount++;
            } else {
                row.style.display = 'none';
            }
        });

        if (noDataRow) {
            noDataRow.style.display = (visibleCount === 0 && rows.length > 0) ? '' : 'none';
        }

        const countDisplay = document.getElementById('transactionCount');
        if (countDisplay) {
            countDisplay.textContent = `Showing ${visibleCount} transactions`;
        }

        // Also query server-side full order history in live browser contexts
        queryRemoteTransactions(term, startDate, endDate);
    }

    window.filterTransactions = filterTransactions;

    if (searchInput) {
        searchInput.addEventListener('input', function() {
            filterTransactions();
        });
    }

    if (btnFilterDates) {
        btnFilterDates.addEventListener('click', function() {
            const startDate = document.getElementById('filterStartDate').value;
            const endDate = document.getElementById('filterEndDate').value;
            filterTransactions(startDate, endDate);
        });
    }

    if (btnResetFilter) {
        btnResetFilter.addEventListener('click', function() {
            if (searchInput) searchInput.value = '';
            const startDateEl = document.getElementById('filterStartDate');
            const endDateEl = document.getElementById('filterEndDate');
            if (startDateEl) startDateEl.value = '';
            if (endDateEl) endDateEl.value = '';
            filterTransactions('', '');
        });
    }
});
