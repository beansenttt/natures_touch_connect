// POS Global State
let cart = [];
let products = [];
let activeCategory = 'all';
let searchQuery = '';

// HTML escape helper to prevent DOM XSS
function escapeHtml(str) {
    const div = document.createElement('div');
    div.appendChild(document.createTextNode(String(str)));
    return div.innerHTML;
}

function initPosApp() {
    fetchProducts();
    bindEventListeners();
    if (typeof initClock === 'function') {
        initClock();
    }
    if (sessionStorage.getItem('nt_pos_focus_mode') === '1') {
        if (typeof window.enterPosFocusMode === 'function') {
            window.enterPosFocusMode();
        }
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPosApp);
} else {
    initPosApp();
}

function bindEventListeners() {
    // Category Tabs
    document.querySelectorAll('#posCategoryTabs .nav-link').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const btnTarget = e.currentTarget || e.target.closest('button');
            if (!btnTarget) return;

            // Update active state
            document.querySelectorAll('#posCategoryTabs .nav-link').forEach(b => {
                b.classList.remove('active', 'btn-garden');
                b.classList.add('btn-garden-outline');
            });
            btnTarget.classList.add('active', 'btn-garden');
            btnTarget.classList.remove('btn-garden-outline');

            activeCategory = btnTarget.getAttribute('data-category') || 'all';
            renderProducts();
        });
    });

    // Search Input
    document.getElementById('posSearch').addEventListener('input', (e) => {
        searchQuery = e.target.value.toLowerCase();
        renderProducts();
    });

    // Payment Method Toggle
    document.querySelectorAll('input[name="payment_method"]').forEach(radio => {
        radio.addEventListener('change', (e) => {
            const method = e.target.value;
            const cashContainer = document.getElementById('cashInputContainer');
            const cashTendered = document.getElementById('cashTendered');
            
            if (method === 'cash') {
                cashContainer.style.display = 'block';
                cashTendered.value = '';
                calculateChange();
            } else {
                cashContainer.style.display = 'none';
                cashTendered.value = calculateTotals().total.toFixed(2);
                calculateChange();
            }
        });
    });

    // Cash Tendered Input
    document.getElementById('cashTendered').addEventListener('input', calculateChange);

    // Checkout Button
    document.getElementById('checkoutBtn').addEventListener('click', handleCheckout);

    // Mobile / Tablet Tab Switcher (Products vs Cart)
    const btnShowMenu = document.getElementById('btnShowMobileMenu');
    const btnShowCart = document.getElementById('btnShowMobileCart');
    const leftPanel = document.getElementById('posLeftPanel');
    const rightPanel = document.getElementById('posRightPanel');
    const floatCart = document.getElementById('posMobileFloatingCart');

    if (btnShowMenu && btnShowCart && leftPanel && rightPanel) {
        // Initial setup on page load for screens < 992px
        if (window.innerWidth < 992) {
            const isFocusTablet = window.innerWidth >= 768 && document.body.classList.contains('pos-focus-active');
            if (isFocusTablet) {
                leftPanel.style.display = 'flex';
                rightPanel.style.display = 'flex';
            } else {
                leftPanel.style.display = 'flex';
                rightPanel.style.display = 'none';
                btnShowMenu.classList.add('btn-garden', 'active');
                btnShowMenu.classList.remove('btn-outline-garden-dark');
                btnShowCart.classList.remove('btn-garden', 'active');
                btnShowCart.classList.add('btn-outline-garden-dark');
            }
        }

        btnShowMenu.addEventListener('click', () => {
            btnShowMenu.classList.add('btn-garden', 'active');
            btnShowMenu.classList.remove('btn-outline-garden-dark');
            btnShowCart.classList.remove('btn-garden', 'active');
            btnShowCart.classList.add('btn-outline-garden-dark');
            
            leftPanel.style.display = 'flex';
            rightPanel.style.display = 'none';
            updateFloatingCartBar();
        });

        btnShowCart.addEventListener('click', () => {
            btnShowCart.classList.add('btn-garden', 'active');
            btnShowCart.classList.remove('btn-outline-garden-dark');
            btnShowMenu.classList.remove('btn-garden', 'active');
            btnShowMenu.classList.add('btn-outline-garden-dark');
            
            leftPanel.style.display = 'none';
            rightPanel.style.display = 'flex';
            if (floatCart) floatCart.style.display = 'none';
        });

        if (floatCart) {
            floatCart.addEventListener('click', () => {
                btnShowCart.click();
            });
        }

        window.addEventListener('resize', () => {
            const inFocus = document.body.classList.contains('pos-focus-active');
            if (window.innerWidth >= 992 || (inFocus && window.innerWidth >= 768)) {
                leftPanel.style.display = 'flex';
                rightPanel.style.display = 'flex';
                if (floatCart) floatCart.style.display = 'none';
            } else {
                if (btnShowCart.classList.contains('active')) {
                    leftPanel.style.display = 'none';
                    rightPanel.style.display = 'flex';
                    if (floatCart) floatCart.style.display = 'none';
                } else {
                    leftPanel.style.display = 'flex';
                    rightPanel.style.display = 'none';
                    updateFloatingCartBar();
                }
            }
        });
    }

    // Clear Cart Button
    document.getElementById('clearCartBtn').addEventListener('click', () => {
        if (cart.length > 0) {
            Swal.fire({
                title: 'Clear Cart?',
                text: 'Are you sure you want to remove all items?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'Yes, clear it!'
            }).then((result) => {
                if (result.isConfirmed) {
                    cart = [];
                    renderCart();
                }
            });
        }
    });

    // Focus Mode / Fullscreen Handlers
    initFocusMode();

    // Receipt Modal Buttons
    document.getElementById('printReceiptBtn').addEventListener('click', printReceipt);
    document.getElementById('newOrderBtn').addEventListener('click', newOrder);
}

function fetchProducts() {
    fetch(`${POS_CONFIG.basePath}/api/menu_data.php?available_only=1`)
        .then(response => response.json())
        .then(data => {
            products = data;
            renderProducts();
        })
        .catch(error => {
            console.error('Error fetching products:', error);
            Swal.fire('Error', 'Failed to load menu items', 'error');
        });
}

function renderProducts() {
    const grid = document.getElementById('posProductGrid');
    grid.innerHTML = '';

    const filtered = products.filter(p => {
        const matchesCat = activeCategory === 'all' || p.category_id == activeCategory;
        const matchesSearch = p.name.toLowerCase().includes(searchQuery);
        return matchesCat && matchesSearch;
    });

    if (filtered.length === 0) {
        grid.innerHTML = '<div class="col-12 text-center text-muted py-5">No items found</div>';
        return;
    }

    filtered.forEach(p => {
        const price = parseFloat(p.price);
        
        const card = document.createElement('div');
        card.className = 'col-6 col-sm-6 col-md-4 col-xl-3';
        
        let imgHtml = '';
        if (p.image_url) {
            imgHtml = `<img src="${escapeHtml(POS_CONFIG.basePath + p.image_url)}" class="pos-item-img shadow-xs" alt="${escapeHtml(p.name)}">`;
        } else {
            imgHtml = `<div class="pos-item-placeholder shadow-xs"><i class="bi bi-cup-hot-fill text-nt-secondary"></i></div>`;
        }
        
        card.innerHTML = `
            <div class="card h-100 pos-item-card shadow-sm border-0" data-item-id="${parseInt(p.id)}" data-item-name="${escapeHtml(p.name)}" data-item-price="${price}">
                <div class="card-body text-center d-flex flex-column justify-content-between p-2 p-sm-3">
                    ${imgHtml}
                    <h6 class="card-title fw-bold text-nt-dark mb-1 text-truncate" title="${escapeHtml(p.name)}">${escapeHtml(p.name)}</h6>
                    <div class="text-success fw-bold mt-auto small">${formatCurrency(price)}</div>
                </div>
            </div>
        `;
        // Attach event listener safely instead of inline onclick
        card.querySelector('.pos-item-card').addEventListener('click', function() {
            addToCart(parseInt(this.dataset.itemId), this.dataset.itemName, parseFloat(this.dataset.itemPrice));
        });
        grid.appendChild(card);
    });
}

function addToCart(id, name, price) {
    const existing = cart.find(item => item.id === id);
    if (existing) {
        existing.quantity += 1;
    } else {
        cart.push({ id, name, price, quantity: 1 });
    }
    renderCart();
    
    // Visual feedback
    const rightPanel = document.querySelector('.pos-right-panel');
    rightPanel.style.transition = 'background-color 0.2s';
    rightPanel.style.backgroundColor = 'rgba(45, 90, 39, 0.1)';
    setTimeout(() => {
        rightPanel.style.backgroundColor = '#fff';
    }, 200);
}

function removeFromCart(id) {
    cart = cart.filter(item => item.id !== id);
    renderCart();
}

function updateQuantity(id, delta) {
    const item = cart.find(i => i.id === id);
    if (item) {
        item.quantity += delta;
        if (item.quantity <= 0) {
            removeFromCart(id);
        } else {
            renderCart();
        }
    }
}

function formatCurrency(amount) {
    return '₱' + parseFloat(amount).toFixed(2);
}

function calculateTotals() {
    let subtotal = 0;
    cart.forEach(item => {
        subtotal += (item.price * item.quantity);
    });
    subtotal = Math.round(subtotal * 100) / 100;
    const tax = 0;
    const discount = 0;
    const total = Math.round((subtotal + tax - discount) * 100) / 100;
    return { subtotal, tax, discount, total };
}

function renderCart() {
    const cartList = document.getElementById('posCartList');
    const badge = document.getElementById('orderCountBadge');
    const checkoutBtn = document.getElementById('checkoutBtn');
    
    let totalItems = 0;
    cart.forEach(i => totalItems += i.quantity);
    if (badge) {
        badge.textContent = totalItems;
        badge.classList.remove('badge-bounce');
        void badge.offsetWidth;
        badge.classList.add('badge-bounce');
    }
    const mobileCartBadge = document.getElementById('mobileCartBadge');
    if (mobileCartBadge) {
        mobileCartBadge.textContent = totalItems;
        mobileCartBadge.classList.remove('badge-bounce');
        void mobileCartBadge.offsetWidth;
        mobileCartBadge.classList.add('badge-bounce');
    }

    if (cart.length === 0) {
        cartList.innerHTML = `
            <div class="text-center text-muted mt-5">
                <i class="bi bi-cart-x fs-1"></i>
                <p class="mt-2">Cart is empty</p>
            </div>
        `;
        checkoutBtn.disabled = true;
        document.getElementById('posSubtotal').textContent = '₱0.00';
        document.getElementById('posTax').textContent = '₱0.00';
        document.getElementById('posDiscount').textContent = '₱0.00';
        document.getElementById('posTotal').textContent = '₱0.00';
        calculateChange();
        updateFloatingCartBar();
        return;
    }

    checkoutBtn.disabled = false;
    cartList.innerHTML = '';

    cart.forEach(item => {
        const lineTotal = item.price * item.quantity;
        const safeId = parseInt(item.id);
        const row = document.createElement('div');
        row.className = 'd-flex justify-content-between align-items-center mb-2 p-2 bg-light rounded border';
        row.innerHTML = `
            <div class="flex-grow-1">
                <div class="fw-bold text-nt-dark">${escapeHtml(item.name)}</div>
                <div class="small text-muted">${formatCurrency(item.price)}</div>
            </div>
            <div class="d-flex align-items-center mx-3">
                <button class="btn btn-sm btn-outline-secondary px-2 py-0 qty-minus" data-id="${safeId}">-</button>
                <span class="mx-2 fw-bold" style="min-width: 20px; text-align: center;">${item.quantity}</span>
                <button class="btn btn-sm btn-outline-secondary px-2 py-0 qty-plus" data-id="${safeId}">+</button>
            </div>
            <div class="text-end" style="min-width: 70px;">
                <div class="fw-bold text-nt-primary mb-1">${formatCurrency(lineTotal)}</div>
                <button class="btn btn-sm text-danger p-0 cart-remove" data-id="${safeId}"><i class="bi bi-trash"></i></button>
            </div>
        `;
        row.querySelector('.qty-minus').addEventListener('click', () => updateQuantity(safeId, -1));
        row.querySelector('.qty-plus').addEventListener('click', () => updateQuantity(safeId, 1));
        row.querySelector('.cart-remove').addEventListener('click', () => removeFromCart(safeId));
        cartList.appendChild(row);
    });

    const totals = calculateTotals();
    document.getElementById('posSubtotal').textContent = formatCurrency(totals.subtotal);
    document.getElementById('posTax').textContent = formatCurrency(totals.tax);
    document.getElementById('posDiscount').textContent = formatCurrency(totals.discount);
    document.getElementById('posTotal').textContent = formatCurrency(totals.total);
    
    calculateChange();
    updateFloatingCartBar();
}

function calculateChange() {
    const totals = calculateTotals();
    const method = document.querySelector('input[name="payment_method"]:checked').value;
    const changeAmountEl = document.getElementById('changeAmount');
    
    if (cart.length === 0) {
        changeAmountEl.textContent = '₱0.00';
        changeAmountEl.className = 'text-success';
        return;
    }

    if (method === 'cash') {
        const tendered = Math.round((parseFloat(document.getElementById('cashTendered').value) || 0) * 100) / 100;
        const change = Math.round((tendered - totals.total) * 100) / 100;
        
        if (change < 0) {
            changeAmountEl.textContent = 'Insufficient';
            changeAmountEl.className = 'text-danger fw-bold';
        } else {
            changeAmountEl.textContent = formatCurrency(change);
            changeAmountEl.className = 'text-success fw-bold';
        }
    } else {
        changeAmountEl.textContent = '₱0.00';
        changeAmountEl.className = 'text-success fw-bold';
    }
}

function handleCheckout() {
    if (cart.length === 0) {
        Swal.fire('Empty Cart', 'Please add items to cart first.', 'warning');
        return;
    }

    const method = document.querySelector('input[name="payment_method"]:checked').value;
    const totals = calculateTotals();
    let tenderedValue = totals.total;

    if (method === 'cash') {
        tenderedValue = Math.round((parseFloat(document.getElementById('cashTendered').value) || 0) * 100) / 100;
        if (tenderedValue < totals.total) {
            Swal.fire('Insufficient Amount', 'Amount tendered is less than total.', 'error');
            return;
        }
    }

    Swal.fire({
        title: 'Confirm Order',
        text: `Total: ${formatCurrency(totals.total)}`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#2D5A27',
        cancelButtonColor: '#d33',
        confirmButtonText: 'Yes, Complete Order'
    }).then((result) => {
        if (result.isConfirmed) {
            processCheckout(method, tenderedValue);
        }
    });
}

function processCheckout(method, tenderedValue) {
    const payload = {
        items: cart.map(item => ({ id: item.id, quantity: item.quantity })),
        payment_method: method,
        amount_tendered: parseFloat(tenderedValue),
        csrf_token: POS_CONFIG.csrfToken
    };

    fetch(`${POS_CONFIG.basePath}/api/pos_checkout.php`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json'
        },
        body: JSON.stringify(payload)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            if (data.new_csrf_token) {
                POS_CONFIG.csrfToken = data.new_csrf_token;
                document.querySelector('meta[name="csrf-token"]').setAttribute('content', data.new_csrf_token);
            }
            showReceipt(data.order);
            cart = [];
            renderCart();
            document.getElementById('cashTendered').value = '';
        } else {
            Swal.fire('Error', data.message || 'Failed to process order', 'error');
            if (data.new_csrf_token) {
                POS_CONFIG.csrfToken = data.new_csrf_token;
            }
        }
    })
    .catch(error => {
        console.error('Checkout error:', error);
        Swal.fire('Error', 'A network error occurred. Please try again.', 'error');
    });
}

function showReceipt(order) {
    let d = new Date(order.created_at ? order.created_at.replace(' ', 'T') : Date.now());
    if (isNaN(d.getTime())) {
        d = new Date();
    }
    document.getElementById('receiptDate').textContent = d.toLocaleDateString();
    document.getElementById('receiptTime').textContent = d.toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
    document.getElementById('receiptOrderRef').textContent = order.order_ref;
    document.getElementById('receiptCashier').textContent = order.cashier_name || POS_CONFIG.cashierName;

    const itemsContainer = document.getElementById('receiptItems');
    itemsContainer.innerHTML = '';
    order.items.forEach(item => {
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td class="align-top">${item.quantity}</td>
            <td>
                <div>${escapeHtml(item.item_name)}</div>
                <div class="text-muted" style="font-size: 0.75rem;">@ ${formatCurrency(item.unit_price)}</div>
            </td>
            <td class="text-end align-top">${formatCurrency(item.line_total)}</td>
        `;
        itemsContainer.appendChild(tr);
    });

    document.getElementById('receiptSubtotal').textContent = formatCurrency(order.subtotal);
    document.getElementById('receiptTax').textContent = formatCurrency(order.tax);
    document.getElementById('receiptDiscount').textContent = formatCurrency(order.discount);
    document.getElementById('receiptTotal').textContent = formatCurrency(order.total);

    document.getElementById('receiptPaymentMethodLabel').textContent = 
        order.payment_method === 'cash' ? 'Cash Tendered:' : 'GCash Payment:';
    document.getElementById('receiptTendered').textContent = formatCurrency(order.amount_tendered);
    document.getElementById('receiptChange').textContent = formatCurrency(order.change_amount);

    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('receiptModal'));
    modal.show();
}

function printReceipt() {
    window.print();
}

function newOrder() {
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('receiptModal'));
    if (modal) {
        modal.hide();
    }
    cart = [];
    renderCart();
    // Optional: Reset category and search
    document.querySelector('button[data-category="all"]').click();
    document.getElementById('posSearch').value = '';
    searchQuery = '';
    renderProducts();
}

/**
 * Mobile Quick Floating Cart Bar
 * Appears when cart has items on phone screens and user is looking at product menu
 */
function updateFloatingCartBar() {
    const floatBar = document.getElementById('posMobileFloatingCart');
    const badge = document.getElementById('floatCartBadge');
    const total = document.getElementById('floatCartTotal');
    const leftPanel = document.getElementById('posLeftPanel');
    
    if (!floatBar) return;
    
    const inFocus = document.body.classList.contains('pos-focus-active');
    const isTabletOrDesktop = window.innerWidth >= 768;
    if (inFocus || isTabletOrDesktop) {
        floatBar.style.display = 'none';
        return;
    }

    const isMobile = window.innerWidth < 768;
    const isLeftPanelVisible = leftPanel && leftPanel.style.display !== 'none';
    
    if (cart.length > 0 && isMobile && isLeftPanelVisible) {
        let totalItems = 0;
        cart.forEach(i => totalItems += i.quantity);
        const totals = calculateTotals();
        if (badge) badge.textContent = `${totalItems} item${totalItems > 1 ? 's' : ''}`;
        if (total) total.textContent = formatCurrency(totals.total);
        floatBar.style.display = 'flex';
    } else {
        floatBar.style.display = 'none';
    }
}

/**
 * Focus Mode & Fullscreen Controller
 * Dedicated for cashier terminals, tablets, and mobile cashiering
 */
let nativeFullscreenEngaged = false;

function enterPosFocusModeInternal() {
    document.body.classList.add('pos-focus-active');
    sessionStorage.setItem('nt_pos_focus_mode', '1');

    const leftPanel = document.getElementById('posLeftPanel');
    const rightPanel = document.getElementById('posRightPanel');
    const btnShowCart = document.getElementById('btnShowMobileCart');

    if (window.innerWidth >= 768) {
        // Tablet & Desktop: split side-by-side
        if (leftPanel) leftPanel.style.display = 'flex';
        if (rightPanel) rightPanel.style.display = 'flex';
    } else {
        // Phone (< 768px): single panel full width
        if (btnShowCart && btnShowCart.classList.contains('active')) {
            if (leftPanel) leftPanel.style.display = 'none';
            if (rightPanel) rightPanel.style.display = 'flex';
        } else {
            if (leftPanel) leftPanel.style.display = 'flex';
            if (rightPanel) rightPanel.style.display = 'none';
        }
    }

    // Attempt native fullscreen if supported
    const elem = document.documentElement;
    if (!document.fullscreenElement && !document.webkitFullscreenElement) {
        try {
            const req = elem.requestFullscreen || elem.webkitRequestFullscreen || elem.mozRequestFullScreen || elem.msRequestFullscreen;
            if (req) {
                const p = req.call(elem);
                if (p && typeof p.then === 'function') {
                    p.then(() => {
                        nativeFullscreenEngaged = true;
                    }).catch(() => {
                        // Application focus mode continues even if native fullscreen is not granted
                    });
                } else {
                    nativeFullscreenEngaged = true;
                }
            }
        } catch (e) {
            // Safe fallback
        }
    }
    updateFocusUiState(true);
}

function exitPosFocusModeInternal() {
    document.body.classList.remove('pos-focus-active');
    sessionStorage.removeItem('nt_pos_focus_mode');

    const leftPanel = document.getElementById('posLeftPanel');
    const rightPanel = document.getElementById('posRightPanel');
    const btnShowCart = document.getElementById('btnShowMobileCart');

    if (window.innerWidth < 992) {
        if (btnShowCart && btnShowCart.classList.contains('active')) {
            if (leftPanel) leftPanel.style.display = 'none';
            if (rightPanel) rightPanel.style.display = 'flex';
        } else {
            if (leftPanel) leftPanel.style.display = 'flex';
            if (rightPanel) rightPanel.style.display = 'none';
        }
    } else {
        if (leftPanel) leftPanel.style.display = '';
        if (rightPanel) rightPanel.style.display = '';
    }

    if (document.fullscreenElement || document.webkitFullscreenElement) {
        try {
            const exit = document.exitFullscreen || document.webkitExitFullscreen || document.mozCancelFullScreen || document.msExitFullscreen;
            if (exit) {
                const p = exit.call(document);
                if (p && typeof p.then === 'function') {
                    p.catch(() => {});
                }
            }
        } catch (e) {}
    }
    nativeFullscreenEngaged = false;
    updateFocusUiState(false);
}

function togglePosFocusModeInternal() {
    if (document.body.classList.contains('pos-focus-active')) {
        exitPosFocusModeInternal();
    } else {
        enterPosFocusModeInternal();
    }
}

// Global exports
window.enterPosFocusModeInternal = enterPosFocusModeInternal;
window.exitPosFocusModeInternal = exitPosFocusModeInternal;
window.togglePosFocusModeInternal = togglePosFocusModeInternal;
window.enterPosFocusMode = enterPosFocusModeInternal;
window.exitPosFocusMode = exitPosFocusModeInternal;
window.togglePosFocusMode = togglePosFocusModeInternal;

function updateFocusUiState(isActive) {
    const btnToggle = document.getElementById('btnToggleFocusMode');
    const btnMobile = document.getElementById('btnMobileFocusMode');
    const btnTopbar = document.getElementById('topbarFocusModeBtn');

    [btnToggle, btnMobile, btnTopbar].forEach(btn => {
        if (!btn) return;
        const icon = btn.querySelector('i');
        const text = btn.querySelector('span');
        if (isActive) {
            if (icon) icon.className = 'bi bi-fullscreen-exit';
            if (text) text.textContent = 'Exit Focus';
            btn.classList.add('btn-secondary');
            btn.classList.remove('btn-outline-garden-dark', 'btn-garden');
        } else {
            if (icon) icon.className = 'bi bi-arrows-fullscreen';
            if (text) text.textContent = 'Focus Mode';
            btn.classList.remove('btn-secondary');
            if (btn === btnTopbar) {
                btn.classList.add('btn-garden');
            } else {
                btn.classList.add('btn-outline-garden-dark');
            }
        }
    });

    if (typeof updateFloatingCartBar === 'function') {
        updateFloatingCartBar();
    }
}

function initClock() {
    const clockEl = document.getElementById('posFocusClock');
    const headerClockEl = document.getElementById('posHeaderDateTime');
    
    function tick() {
        const now = new Date();
        const timeStr = now.toLocaleTimeString('en-US', {
            timeZone: 'Asia/Manila',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: true
        });
        
        if (clockEl) {
            clockEl.textContent = timeStr;
        }
        
        if (headerClockEl) {
            const dateStr = now.toLocaleDateString('en-US', {
                timeZone: 'Asia/Manila',
                month: 'long',
                day: 'numeric',
                year: 'numeric'
            });
            headerClockEl.innerHTML = `${dateStr} &bull; ${timeStr}`;
        }
    }
    tick();
    setInterval(tick, 1000);
}

function initFocusMode() {
    initClock();

    const btnToggle = document.getElementById('btnToggleFocusMode');
    const btnMobile = document.getElementById('btnMobileFocusMode');
    const btnExit = document.getElementById('btnExitFocusMode');
    const btnTopbar = document.getElementById('topbarFocusModeBtn');

    if (btnToggle) btnToggle.onclick = () => togglePosFocusModeInternal();
    if (btnMobile) btnMobile.onclick = () => togglePosFocusModeInternal();
    if (btnExit) btnExit.onclick = () => exitPosFocusModeInternal();
    if (btnTopbar) btnTopbar.onclick = () => togglePosFocusModeInternal();

    // Listen for Escape key on keyboard
    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && document.body.classList.contains('pos-focus-active')) {
            exitPosFocusModeInternal();
        }
    });

    // Only exit focus mode if native fullscreen was actually active and the user exited it
    const fullscreenEvents = ['fullscreenchange', 'webkitfullscreenchange', 'mozfullscreenchange', 'MSFullscreenChange'];
    fullscreenEvents.forEach(evt => {
        document.addEventListener(evt, () => {
            const isFullNow = !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement || document.msFullscreenElement);
            if (isFullNow) {
                nativeFullscreenEngaged = true;
            } else if (nativeFullscreenEngaged) {
                nativeFullscreenEngaged = false;
                if (document.body.classList.contains('pos-focus-active')) {
                    exitPosFocusModeInternal();
                }
            }
        });
    });

    // Check if session previously had focus mode active
    if (sessionStorage.getItem('nt_pos_focus_mode') === '1') {
        enterPosFocusModeInternal();
    }
}

