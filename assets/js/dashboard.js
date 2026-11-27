document.addEventListener('DOMContentLoaded', function() {
    // 1. REVENUE TREND CHART (line chart)
    const revenueCanvas = document.getElementById('revenueChart');
    if (revenueCanvas && DASHBOARD_DATA) {
        const ctx = revenueCanvas.getContext('2d');
        
        // Create gradient
        const gradient = ctx.createLinearGradient(0, 0, 0, 400);
        gradient.addColorStop(0, 'rgba(45, 90, 39, 0.3)');
        gradient.addColorStop(1, 'rgba(45, 90, 39, 0)');
        
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: DASHBOARD_DATA.salesDates,
                datasets: [{
                    label: 'Daily Revenue',
                    data: DASHBOARD_DATA.salesTotals,
                    borderColor: '#2D5A27',
                    backgroundColor: gradient,
                    borderWidth: 2,
                    pointBackgroundColor: '#2D5A27',
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    fill: true,
                    tension: 0.4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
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
                        }
                    },
                    y: {
                        beginAtZero: true,
                        grid: {
                            color: '#E2E8F0'
                        },
                        ticks: {
                            callback: function(value) {
                                return '₱' + value;
                            }
                        }
                    }
                }
            }
        });
    }

    // 2. PAYMENT METHOD CHART (doughnut chart)
    const paymentCanvas = document.getElementById('paymentChart');
    if (paymentCanvas && DASHBOARD_DATA) {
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
                    backgroundColor: ['#2D5A27', '#87A96B'],
                    borderWidth: 0,
                    hoverOffset: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            padding: 20,
                            usePointStyle: true
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                let label = context.label || '';
                                let value = context.parsed || 0;
                                let meta = (context.chart && context.chart._metasets && context.chart._metasets[context.datasetIndex]) ? context.chart._metasets[context.datasetIndex] : null;
                                let total = meta ? meta.total : 0;
                                let percentage = total > 0 ? (Math.round((value / total) * 100) + '%') : '0%';
                                return `${label}: ${value} (${percentage})`;
                            }
                        }
                    }
                }
            }
        });
    }

    // 3. TRANSACTION FILTER & SEARCH functionality (Unified)
    const searchInput = document.getElementById('modalSearchOrders');
    const btnFilterDates = document.getElementById('btnFilterDates');
    const btnResetFilter = document.getElementById('btnResetFilter');
    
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
