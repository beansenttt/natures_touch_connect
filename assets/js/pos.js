// POS Global State
let cart = [];
let products = [];
let activeCategory = 'all';
let searchQuery = '';
let activeMobileTab = 'menu';
let checkoutInFlight = false;
let pendingCheckout = null;

function safeSessionStorageGet(key) {
    try {
        return (typeof sessionStorage !== 'undefined' && sessionStorage) ? sessionStorage.getItem(key) : null;
    } catch (e) {
        return null;
    }
}

function safeSessionStorageSet(key, val) {
    try {
        if (typeof sessionStorage !== 'undefined' && sessionStorage) {
            sessionStorage.setItem(key, val);
        }
    } catch (e) {}
}

function safeSessionStorageRemove(key) {
    try {
        if (typeof sessionStorage !== 'undefined' && sessionStorage) {
            sessionStorage.removeItem(key);
        }
    } catch (e) {}
}

function generateIdempotencyKey() {
    try {
        if (typeof crypto !== 'undefined' && crypto && typeof crypto.randomUUID === 'function') {
            return 'pos_' + crypto.randomUUID().replace(/-/g, '');
        }
        if (typeof crypto !== 'undefined' && crypto && typeof crypto.getRandomValues === 'function') {
            const arr = new Uint8Array(16);
            crypto.getRandomValues(arr);
            return 'pos_' + Array.from(arr, b => b.toString(16).padStart(2, '0')).join('');
        }
    } catch (e) {}
    return 'pos_' + Date.now().toString(16) + '_' + Math.random().toString(16).slice(2) + Math.random().toString(16).slice(2);
}

function getPendingCheckoutStorageKey() {
    const cid = (typeof POS_CONFIG !== 'undefined' && POS_CONFIG && POS_CONFIG.cashierId) ? POS_CONFIG.cashierId : 'default';
    return `nt_pos_pending_checkout_${cid}`;
}

function getCartSignature(method, tenderedValue) {
    const normalized = cart.map(item => ({
        id: parseInt(item.id, 10),
        variant_id: item.variant_id ? parseInt(item.variant_id, 10) : null,
        size_label: item.size_label || null,
        quantity: parseInt(item.quantity, 10)
    })).sort((a, b) => (a.id - b.id) || ((a.variant_id || 0) - (b.variant_id || 0)));
    return JSON.stringify({ items: normalized, method: String(method || ''), tendered: Number(tenderedValue || 0).toFixed(2) });
}

function clearPendingCheckout() {
    pendingCheckout = null;
    safeSessionStorageRemove(getPendingCheckoutStorageKey());
}

function getOrCreatePendingCheckout(method, tenderedValue) {
    const signature = getCartSignature(method, tenderedValue);
    if (!pendingCheckout) {
        const stored = safeSessionStorageGet(getPendingCheckoutStorageKey());
        if (stored) {
            try {
                const parsed = JSON.parse(stored);
                if (parsed && parsed.signature === signature && parsed.key) {
                    pendingCheckout = parsed;
                }
            } catch (e) {}
        }
    }
    if (pendingCheckout && pendingCheckout.signature === signature && pendingCheckout.key) {
        return pendingCheckout;
    }
    pendingCheckout = {
        key: generateIdempotencyKey(),
        signature: signature,
        createdAt: Date.now()
    };
    safeSessionStorageSet(getPendingCheckoutStorageKey(), JSON.stringify(pendingCheckout));
    return pendingCheckout;
}

function getCartItemKey(id, variantId) {
    const safeId = parseInt(id, 10);
    const safeVar = variantId ? parseInt(variantId, 10) : 0;
    return safeVar > 0 ? `${safeId}:v${safeVar}` : `${safeId}:base`;
}

function stripSizeSuffix(name) {
    return String(name || '').replace(/\s*\((Regular|Medium|Large|B1T1)\)\s*$/i, '').trim();
}

// HTML escape helper to prevent DOM XSS
function escapeHtml(str) {
    const div = document.createElement('div');
    div.appendChild(document.createTextNode(String(str)));
    return div.innerHTML;
}

function getCategoryMeta(categoryName) {
    const lower = String(categoryName || '').toLowerCase();
    if (lower.includes('milk tea') || lower.includes('frappe') || lower.includes('fruit') || lower.includes('juice') || lower.includes('refresher')) {
        return { icon: 'bi-cup-straw', tone: 'pos-placeholder-cold' };
    }
    if (lower.includes('coffee') || lower.includes('tea') || lower.includes('drink')) {
        return { icon: 'bi-cup-hot-fill', tone: 'pos-placeholder-drink' };
    }
    if (lower.includes('croffle') || lower.includes('croissant') || lower.includes('sweet') || lower.includes('pastry')) {
        return { icon: 'bi-cake2-fill', tone: 'pos-placeholder-sweet' };
    }
    if (lower.includes('snack') || lower.includes('barkada')) {
        return { icon: 'bi-basket2-fill', tone: 'pos-placeholder-snack' };
    }
    if (lower.includes('rice') || lower.includes('meal')) {
        return { icon: 'bi-fire', tone: 'pos-placeholder-food' };
    }
    return { icon: 'bi-cup-hot-fill', tone: 'pos-placeholder-drink' };
}

function initPosApp() {
    fetchProducts();
    bindEventListeners();
    if (typeof initClock === 'function') {
        initClock();
    }
    if (safeSessionStorageGet('nt_pos_focus_mode') === '1') {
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

function syncResponsivePanels() {
    const btnShowMenu = document.getElementById('btnShowMobileMenu');
    const btnShowCart = document.getElementById('btnShowMobileCart');
    const leftPanel = document.getElementById('posLeftPanel');
    const rightPanel = document.getElementById('posRightPanel');
    const floatCart = document.getElementById('posMobileFloatingCart');

    if (!leftPanel || !rightPanel) return;

    const inFocus = document.body && document.body.classList && document.body.classList.contains('pos-focus-active');
    const isSideBySide = (window.innerWidth >= 992) || (inFocus && window.innerWidth >= 768);

    if (isSideBySide) {
        leftPanel.style.display = 'flex';
        rightPanel.style.display = 'flex';
        if (floatCart) floatCart.style.display = 'none';
        return;
    }

    if (activeMobileTab === 'cart') {
        if (btnShowCart) {
            btnShowCart.classList.add('btn-garden', 'active');
            btnShowCart.classList.remove('btn-outline-garden-dark');
        }
        if (btnShowMenu) {
            btnShowMenu.classList.remove('btn-garden', 'active');
            btnShowMenu.classList.add('btn-outline-garden-dark');
        }
        leftPanel.style.display = 'none';
        rightPanel.style.display = 'flex';
        if (floatCart) floatCart.style.display = 'none';
    } else {
        if (btnShowMenu) {
            btnShowMenu.classList.add('btn-garden', 'active');
            btnShowMenu.classList.remove('btn-outline-garden-dark');
        }
        if (btnShowCart) {
            btnShowCart.classList.remove('btn-garden', 'active');
            btnShowCart.classList.add('btn-outline-garden-dark');
        }
        leftPanel.style.display = 'flex';
        rightPanel.style.display = 'none';
        updateFloatingCartBar();
    }
}

function bindEventListeners() {
    // Category Tabs
    document.querySelectorAll('#posCategoryTabs .nav-link').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const btnTarget = e.currentTarget || e.target.closest('button');
            if (!btnTarget) return;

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
    const searchEl = document.getElementById('posSearch');
    if (searchEl) {
        searchEl.addEventListener('input', (e) => {
            searchQuery = e.target.value.toLowerCase();
            renderProducts();
        });
    }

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
    const cashTenderedEl = document.getElementById('cashTendered');
    if (cashTenderedEl) {
        cashTenderedEl.addEventListener('input', calculateChange);
    }

    // Checkout Button
    const checkoutBtnEl = document.getElementById('checkoutBtn');
    if (checkoutBtnEl) {
        checkoutBtnEl.addEventListener('click', handleCheckout);
    }

    // Mobile / Tablet Tab Switcher (Products vs Cart)
    const btnShowMenu = document.getElementById('btnShowMobileMenu');
    const btnShowCart = document.getElementById('btnShowMobileCart');
    const floatCart = document.getElementById('posMobileFloatingCart');

    if (btnShowMenu && btnShowCart) {
        syncResponsivePanels();

        btnShowMenu.addEventListener('click', () => {
            activeMobileTab = 'menu';
            syncResponsivePanels();
        });

        btnShowCart.addEventListener('click', () => {
            activeMobileTab = 'cart';
            syncResponsivePanels();
        });

        if (floatCart) {
            floatCart.addEventListener('click', () => {
                activeMobileTab = 'cart';
                syncResponsivePanels();
            });
        }

        window.addEventListener('resize', syncResponsivePanels);
        window.addEventListener('orientationchange', () => {
            setTimeout(syncResponsivePanels, 80);
        });
    }

    // Clear Cart Button
    const clearCartBtnEl = document.getElementById('clearCartBtn');
    if (clearCartBtnEl) {
        clearCartBtnEl.addEventListener('click', () => {
            if (cart.length > 0) {
                Swal.fire({
                    title: 'Clear Cart?',
                    text: 'Are you sure you want to remove all items?',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#B83232',
                    cancelButtonColor: '#5A655C',
                    confirmButtonText: 'Yes, clear it!'
                }).then((result) => {
                    if (result.isConfirmed) {
                        cart = [];
                        clearPendingCheckout();
                        renderCart();
                    }
                });
            }
        });
    }

    // Focus Mode / Fullscreen Handlers
    initFocusMode();

    // Receipt Modal Buttons
    const printBtn = document.getElementById('printReceiptBtn');
    const newOrderBtn = document.getElementById('newOrderBtn');
    if (printBtn) printBtn.addEventListener('click', printReceipt);
    if (newOrderBtn) newOrderBtn.addEventListener('click', newOrder);
}

function fetchProducts() {
    fetch(`${POS_CONFIG.basePath}/api/menu_data.php?available_only=1`)
        .then(response => response.json())
        .then(data => {
            products = Array.isArray(data) ? data : [];
            renderProducts();
        })
        .catch(error => {
            console.error('Error fetching products:', error);
            Swal.fire('Error', 'Failed to load menu items', 'error');
        });
}

function getCartQtyForItem(itemId) {
    return cart.reduce((sum, c) => sum + (parseInt(c.id, 10) === parseInt(itemId, 10) ? c.quantity : 0), 0);
}

function syncProductCartBadges() {
    document.querySelectorAll('#posProductGrid .pos-item-card').forEach(cardEl => {
        const id = parseInt(cardEl.dataset.itemId, 10);
        const qty = getCartQtyForItem(id);
        const badgeEl = cardEl.querySelector('.pos-item-qty-pill');
        if (qty > 0) {
            cardEl.classList.add('in-cart');
            if (badgeEl) {
                badgeEl.textContent = qty;
                badgeEl.style.display = 'inline-flex';
            }
        } else {
            cardEl.classList.remove('in-cart');
            if (badgeEl) {
                badgeEl.style.display = 'none';
            }
        }
    });
}

function openSizePicker(product) {
    const modalEl = document.getElementById('posSizeModal');
    const titleEl = document.getElementById('posSizeModalLabel');
    const subEl = document.getElementById('posSizeModalSubtitle');
    const listEl = document.getElementById('posSizeOptionsList');

    if (!modalEl || !listEl || !product || !Array.isArray(product.variants) || product.variants.length === 0) {
        addToCart(parseInt(product.id, 10), product.name, parseFloat(product.price));
        return;
    }

    const baseName = product.base_name || stripSizeSuffix(product.name);
    if (titleEl) titleEl.textContent = baseName;
    if (subEl) subEl.textContent = 'Choose cup size or promo option';
    listEl.innerHTML = '';

    product.variants.forEach(variant => {
        const vPrice = parseFloat(variant.price);
        const vId = parseInt(variant.id, 10);
        const vLabel = String(variant.size_label);
        const existingItem = cart.find(c => getCartItemKey(c.id, c.variant_id) === getCartItemKey(product.id, vId));
        const inCartQty = existingItem ? existingItem.quantity : 0;

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn pos-size-option-btn d-flex justify-content-between align-items-center text-start px-3 py-2';
        btn.setAttribute('data-variant-id', String(vId));
        btn.setAttribute('data-size-label', vLabel);
        btn.innerHTML = `
            <span class="d-flex align-items-center gap-2">
                <span class="fw-bold text-nt-dark">${escapeHtml(vLabel)}</span>
                ${variant.is_default ? '<span class="badge nt-badge-sage rounded-pill" style="font-size: 0.65rem;">Standard</span>' : ''}
                ${inCartQty > 0 ? `<span class="badge bg-nt-primary rounded-pill" style="font-size: 0.65rem;">${inCartQty} in cart</span>` : ''}
            </span>
            <span class="fw-bold font-monospace text-nt-primary">${formatCurrency(vPrice)}</span>
        `;
        btn.addEventListener('click', () => {
            addToCart(parseInt(product.id, 10), baseName, vPrice, vId, vLabel);
            if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                const inst = bootstrap.Modal.getOrCreateInstance(modalEl);
                inst.hide();
            }
        });
        listEl.appendChild(btn);
    });

    if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
}

function handleProductTap(product) {
    if (!product) return;
    if (Array.isArray(product.variants) && product.variants.length > 0) {
        openSizePicker(product);
    } else {
        addToCart(parseInt(product.id, 10), product.name, parseFloat(product.price));
    }
}

function renderProducts() {
    const grid = document.getElementById('posProductGrid');
    if (!grid) return;
    grid.innerHTML = '';

    const filtered = products.filter(p => {
        const matchesCat = activeCategory === 'all' || p.category_id == activeCategory;
        const nameLower = String(p.name || '').toLowerCase();
        const baseLower = String(p.base_name || '').toLowerCase();
        const matchesSearch = nameLower.includes(searchQuery) || baseLower.includes(searchQuery);
        return matchesCat && matchesSearch;
    });

    if (filtered.length === 0) {
        grid.innerHTML = `
            <div class="col-12 text-center text-nt-muted py-5">
                <div class="pos-empty-icon mb-2"><i class="bi bi-search"></i></div>
                <div class="fw-semibold text-nt-dark">No items found</div>
                <div class="small">Try a different search term or category.</div>
            </div>
        `;
        return;
    }

    filtered.forEach((p, idx) => {
        const price = parseFloat(p.price);
        const itemId = parseInt(p.id, 10);
        const qtyInCart = getCartQtyForItem(itemId);
        const variants = Array.isArray(p.variants) ? p.variants : [];
        const hasSizes = variants.length > 0;
        const displayTitle = hasSizes ? (p.base_name || stripSizeSuffix(p.name)) : p.name;

        let priceDisplay = formatCurrency(price);
        if (hasSizes) {
            const prices = variants.map(v => parseFloat(v.price)).filter(v => !isNaN(v));
            const minP = Math.min(...prices);
            const maxP = Math.max(...prices);
            priceDisplay = minP === maxP ? formatCurrency(minP) : `₱${minP.toFixed(0)}–₱${maxP.toFixed(0)}`;
        }

        const card = document.createElement('div');
        card.className = 'col-6 col-sm-6 col-md-4 col-xl-3 pos-tile-pop';
        card.style.animationDelay = `${Math.min(idx, 12) * 22}ms`;

        let mediaHtml = '';
        if (p.image_url) {
            const loadMode = idx < 12 ? 'eager' : 'lazy';
            mediaHtml = `<img src="${escapeHtml(POS_CONFIG.basePath + p.image_url)}" class="pos-item-img" alt="${escapeHtml(displayTitle)}" loading="${loadMode}" decoding="async">`;
        } else {
            const catMeta = getCategoryMeta(p.category_name);
            mediaHtml = `<div class="pos-item-placeholder ${catMeta.tone}"><i class="bi ${catMeta.icon}"></i></div>`;
        }

        card.innerHTML = `
            <div class="card h-100 pos-item-card shadow-xs ${qtyInCart > 0 ? 'in-cart' : ''}" role="button" tabindex="0" data-item-id="${itemId}" data-item-name="${escapeHtml(displayTitle)}" data-item-price="${price}" data-has-sizes="${hasSizes ? '1' : '0'}">
                <div class="pos-item-media">
                    ${mediaHtml}
                    ${hasSizes ? `<span class="pos-size-chip">${variants.length} sizes</span>` : ''}
                    <span class="pos-item-qty-pill" style="display: ${qtyInCart > 0 ? 'inline-flex' : 'none'};">${qtyInCart}</span>
                </div>
                <div class="card-body text-center d-flex flex-column justify-content-between p-2">
                    <h6 class="card-title pos-item-title text-truncate-2 mb-2" title="${escapeHtml(displayTitle)}">${escapeHtml(displayTitle)}</h6>
                    <div class="mt-auto">
                        <span class="pos-item-price-pill">${escapeHtml(priceDisplay)}</span>
                    </div>
                </div>
            </div>
        `;
        const cardEl = card.querySelector('.pos-item-card');
        cardEl.addEventListener('click', () => handleProductTap(p));
        cardEl.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                handleProductTap(p);
            }
        });
        grid.appendChild(card);
    });
}

function addToCart(id, name, price, variantId = null, sizeLabel = null) {
    const safeId = parseInt(id, 10);
    const safeVarId = variantId ? parseInt(variantId, 10) : null;
    const safeSize = sizeLabel ? String(sizeLabel) : null;
    const lineKey = getCartItemKey(safeId, safeVarId);

    const existing = cart.find(item => getCartItemKey(item.id, item.variant_id) === lineKey);
    if (existing) {
        existing.quantity += 1;
    } else {
        cart.push({
            id: safeId,
            variant_id: safeVarId,
            size_label: safeSize,
            cart_key: lineKey,
            name: String(name),
            price: parseFloat(price),
            quantity: 1
        });
    }
    clearPendingCheckout();
    renderCart();

    const rightHeader = document.getElementById('posRightHeader') || document.querySelector('.pos-right-header');
    if (rightHeader && rightHeader.classList) {
        rightHeader.classList.remove('pos-header-pulse');
        void rightHeader.offsetWidth;
        rightHeader.classList.add('pos-header-pulse');
        setTimeout(() => {
            rightHeader.classList.remove('pos-header-pulse');
        }, 260);
    }
}

function removeFromCart(idOrKey) {
    const keyStr = String(idOrKey);
    cart = cart.filter(item => {
        if (keyStr.includes(':')) {
            return getCartItemKey(item.id, item.variant_id) !== keyStr;
        }
        return item.id !== idOrKey;
    });
    clearPendingCheckout();
    renderCart();
}

function updateQuantity(idOrKey, delta) {
    const keyStr = String(idOrKey);
    const item = cart.find(i => {
        if (keyStr.includes(':')) {
            return getCartItemKey(i.id, i.variant_id) === keyStr;
        }
        return i.id === idOrKey;
    });
    if (item) {
        item.quantity += delta;
        if (item.quantity <= 0) {
            removeFromCart(keyStr.includes(':') ? keyStr : item.id);
        } else {
            clearPendingCheckout();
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
        if (badge.classList) {
            badge.classList.remove('badge-bounce');
            void badge.offsetWidth;
            badge.classList.add('badge-bounce');
        }
    }
    const mobileCartBadge = document.getElementById('mobileCartBadge');
    if (mobileCartBadge) {
        mobileCartBadge.textContent = totalItems;
        if (mobileCartBadge.classList) {
            mobileCartBadge.classList.remove('badge-bounce');
            void mobileCartBadge.offsetWidth;
            mobileCartBadge.classList.add('badge-bounce');
        }
    }

    syncProductCartBadges();

    if (cart.length === 0) {
        if (cartList) {
            cartList.innerHTML = `
                <div class="pos-empty-state">
                    <div class="pos-empty-icon"><i class="bi bi-cart3"></i></div>
                    <div class="fw-bold text-nt-dark mb-1">Cart is empty</div>
                    <p class="small text-nt-muted mb-0">Tap any menu item on the left to start an order.</p>
                </div>
            `;
        }
        if (checkoutBtn) checkoutBtn.disabled = true;
        document.getElementById('posSubtotal').textContent = '₱0.00';
        document.getElementById('posTax').textContent = '₱0.00';
        document.getElementById('posDiscount').textContent = '₱0.00';
        document.getElementById('posTotal').textContent = '₱0.00';
        calculateChange();
        updateFloatingCartBar();
        return;
    }

    if (checkoutBtn && !checkoutInFlight) checkoutBtn.disabled = false;
    if (cartList) {
        cartList.innerHTML = '';

        cart.forEach(item => {
            const lineTotal = item.price * item.quantity;
            const lineKey = getCartItemKey(item.id, item.variant_id);
            const sizeBadgeHtml = item.size_label
                ? `<span class="badge nt-badge-gold rounded-pill ms-1" style="font-size: 0.66rem;">${escapeHtml(item.size_label)}</span>`
                : '';
            const row = document.createElement('div');
            row.className = 'pos-cart-item';
            row.innerHTML = `
                <div class="pos-cart-item-info">
                    <div class="pos-cart-item-name text-truncate-2">${escapeHtml(item.name)}${sizeBadgeHtml}</div>
                    <div class="pos-cart-item-price">${formatCurrency(item.price)} each</div>
                </div>
                <div class="pos-qty-controls">
                    <button type="button" class="pos-qty-btn qty-minus" data-key="${escapeHtml(lineKey)}" aria-label="Decrease quantity">&minus;</button>
                    <span class="pos-qty-display">${item.quantity}</span>
                    <button type="button" class="pos-qty-btn qty-plus" data-key="${escapeHtml(lineKey)}" aria-label="Increase quantity">+</button>
                </div>
                <div class="pos-item-total-col">
                    <div class="pos-item-total">${formatCurrency(lineTotal)}</div>
                    <button type="button" class="pos-remove-btn cart-remove" data-key="${escapeHtml(lineKey)}" title="Remove item" aria-label="Remove item"><i class="bi bi-trash"></i></button>
                </div>
            `;
            row.querySelector('.qty-minus').addEventListener('click', () => updateQuantity(lineKey, -1));
            row.querySelector('.qty-plus').addEventListener('click', () => updateQuantity(lineKey, 1));
            row.querySelector('.cart-remove').addEventListener('click', () => removeFromCart(lineKey));
            cartList.appendChild(row);
        });
    }

    const totals = calculateTotals();
    document.getElementById('posSubtotal').textContent = formatCurrency(totals.subtotal);
    document.getElementById('posTax').textContent = formatCurrency(totals.tax);
    document.getElementById('posDiscount').textContent = formatCurrency(totals.discount);
    const totalEl = document.getElementById('posTotal');
    totalEl.textContent = formatCurrency(totals.total);
    if (totalEl.classList) {
        totalEl.classList.remove('pos-total-pop');
        void totalEl.offsetWidth;
        totalEl.classList.add('pos-total-pop');
    }

    // Keep GCash tendered synced if cart changed while GCash is selected
    const selectedMethodEl = document.querySelector('input[name="payment_method"]:checked');
    if (selectedMethodEl && selectedMethodEl.value === 'gcash') {
        const cashTenderedEl = document.getElementById('cashTendered');
        if (cashTenderedEl) cashTenderedEl.value = totals.total.toFixed(2);
    }

    calculateChange();
    updateFloatingCartBar();
}

function calculateChange() {
    const totals = calculateTotals();
    const methodEl = document.querySelector('input[name="payment_method"]:checked');
    const method = methodEl ? methodEl.value : 'cash';
    const changeAmountEl = document.getElementById('changeAmount');

    if (cart.length === 0) {
        changeAmountEl.textContent = '₱0.00';
        changeAmountEl.className = 'text-success fw-bold font-monospace';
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
            changeAmountEl.className = 'text-success fw-bold font-monospace';
        }
    } else {
        changeAmountEl.textContent = '₱0.00';
        changeAmountEl.className = 'text-success fw-bold font-monospace';
    }
}

function setCheckoutBusy(isBusy) {
    checkoutInFlight = isBusy;
    const btn = document.getElementById('checkoutBtn');
    if (!btn) return;
    if (isBusy) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span><span>Processing...</span>';
    } else {
        btn.disabled = cart.length === 0;
        btn.innerHTML = '<i class="bi bi-check-circle-fill"></i><span>Complete Order</span>';
    }
}

function handleCheckout() {
    if (checkoutInFlight) return;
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
        confirmButtonColor: '#1B4332',
        cancelButtonColor: '#B83232',
        confirmButtonText: 'Yes, Complete Order'
    }).then((result) => {
        if (result.isConfirmed) {
            processCheckout(method, tenderedValue);
        }
    });
}

function syncGlobalCsrfFromPos(newToken) {
    if (!newToken) return;
    POS_CONFIG.csrfToken = newToken;
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.setAttribute('content', newToken);
    document.querySelectorAll('input[name="csrf_token"]').forEach(inp => {
        inp.value = newToken;
    });
}

function processCheckout(method, tenderedValue) {
    if (checkoutInFlight) return;
    const pending = getOrCreatePendingCheckout(method, tenderedValue);

    const payload = {
        idempotency_key: pending.key,
        items: cart.map(item => {
            const entry = { id: item.id, quantity: item.quantity };
            if (item.variant_id) entry.variant_id = item.variant_id;
            if (item.size_label) entry.size_label = item.size_label;
            return entry;
        }),
        payment_method: method,
        amount_tendered: parseFloat(tenderedValue),
        csrf_token: POS_CONFIG.csrfToken
    };

    setCheckoutBusy(true);

    fetch(`${POS_CONFIG.basePath}/api/pos_checkout.php`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Idempotency-Key': pending.key
        },
        body: JSON.stringify(payload)
    })
    .then(async response => {
        let data = null;
        try {
            data = await response.json();
        } catch (parseErr) {
            throw new Error('Malformed server response');
        }
        return { ok: response.ok, status: response.status, data };
    })
    .then(({ status, data }) => {
        setCheckoutBusy(false);

        if (data && data.new_csrf_token) {
            syncGlobalCsrfFromPos(data.new_csrf_token);
        }

        if (data && data.success) {
            clearPendingCheckout();
            showReceipt(data.order);
            cart = [];
            renderCart();
            const cashEl = document.getElementById('cashTendered');
            if (cashEl) cashEl.value = '';
        } else if (status >= 500) {
            // Keep pendingCheckout key so retry is safe
            promptCheckoutRecovery(method, tenderedValue, (data && data.message) || 'Server error while finishing order.');
        } else {
            // Definitive 4xx rejection (e.g., invalid cart/cash/auth) -> clear idempotency key
            if (status === 400 || status === 409) {
                clearPendingCheckout();
            }
            Swal.fire('Error', (data && data.message) || 'Failed to process order', 'error');
        }
    })
    .catch(error => {
        setCheckoutBusy(false);
        console.error('Checkout error:', error);
        promptCheckoutRecovery(
            method,
            tenderedValue,
            'Connection was interrupted before the receipt arrived. Retrying safely checks for the original receipt and prevents duplicate sales.'
        );
    });
}

function promptCheckoutRecovery(method, tenderedValue, message) {
    Swal.fire({
        icon: 'warning',
        title: 'Connection Interrupted',
        text: message,
        showCancelButton: true,
        confirmButtonColor: '#1B4332',
        cancelButtonColor: '#5A655C',
        confirmButtonText: 'Retry & Recover Receipt',
        cancelButtonText: 'Keep Cart'
    }).then((result) => {
        if (result.isConfirmed) {
            processCheckout(method, tenderedValue);
        }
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
    (order.items || []).forEach(item => {
        const sizeLabel = item.size_label ? String(item.size_label) : '';
        const cleanTitle = sizeLabel ? stripSizeSuffix(item.item_name) : String(item.item_name);
        const sizeMetaHtml = sizeLabel
            ? `<div class="small fw-semibold text-nt-primary" style="font-size: 0.72rem;">Size: ${escapeHtml(sizeLabel)}</div>`
            : '';
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td class="align-top font-monospace">${item.quantity}</td>
            <td>
                <div class="fw-semibold">${escapeHtml(cleanTitle)}</div>
                ${sizeMetaHtml}
                <div class="text-nt-muted font-monospace" style="font-size: 0.72rem;">@ ${formatCurrency(item.unit_price)}</div>
            </td>
            <td class="text-end align-top font-monospace">${formatCurrency(item.line_total)}</td>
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
    clearPendingCheckout();
    renderCart();
    const allCatBtn = document.querySelector('button[data-category="all"]');
    if (allCatBtn) allCatBtn.click();
    const posSearchEl = document.getElementById('posSearch');
    if (posSearchEl) posSearchEl.value = '';
    searchQuery = '';
    renderProducts();
}

/**
 * Mobile & Portrait-Tablet Quick Floating Cart Bar
 * Appears when cart has items on single-panel layouts (< 992px, non-focus tablet) and product menu is visible.
 */
function updateFloatingCartBar() {
    const floatBar = document.getElementById('posMobileFloatingCart');
    const badge = document.getElementById('floatCartBadge');
    const total = document.getElementById('floatCartTotal');
    const leftPanel = document.getElementById('posLeftPanel');

    if (!floatBar) return;

    const inFocus = document.body && document.body.classList && document.body.classList.contains('pos-focus-active');
    const isSideBySide = (window.innerWidth >= 992) || (inFocus && window.innerWidth >= 768);
    if (isSideBySide) {
        floatBar.style.display = 'none';
        return;
    }

    const isLeftPanelVisible = leftPanel && leftPanel.style.display !== 'none';

    if (cart.length > 0 && isLeftPanelVisible) {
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
    safeSessionStorageSet('nt_pos_focus_mode', '1');
    syncResponsivePanels();

    const elem = document.documentElement;
    if (!document.fullscreenElement && !document.webkitFullscreenElement) {
        try {
            const req = elem.requestFullscreen || elem.webkitRequestFullscreen || elem.mozRequestFullScreen || elem.msRequestFullscreen;
            if (req) {
                const p = req.call(elem);
                if (p && typeof p.then === 'function') {
                    p.then(() => {
                        nativeFullscreenEngaged = true;
                    }).catch(() => {});
                } else {
                    nativeFullscreenEngaged = true;
                }
            }
        } catch (e) {}
    }
    updateFocusUiState(true);
}

function exitPosFocusModeInternal() {
    document.body.classList.remove('pos-focus-active');
    safeSessionStorageRemove('nt_pos_focus_mode');
    syncResponsivePanels();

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

    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && document.body.classList.contains('pos-focus-active')) {
            exitPosFocusModeInternal();
        }
    });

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

    if (safeSessionStorageGet('nt_pos_focus_mode') === '1') {
        enterPosFocusModeInternal();
    }
}
