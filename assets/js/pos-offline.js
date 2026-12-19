/**
 * Nature's Touch Connect — Offline-Capable POS Queue & PWA Sync Manager
 *
 * Provides:
 *  - Service Worker registration & PWA Install prompt handling
 *  - IndexedDB durable transaction queue (shared with /sw.js Background Sync)
 *    with automatic localStorage fallback if IndexedDB is restricted
 *  - Local menu catalog cache for offline shifts + optimistic stock deduction
 *  - Sequential background/foreground syncing with fresh CSRF rotation & idempotency keys
 */
(function (window) {
    'use strict';

    const DB_NAME          = 'nt_pos_offline_db';
    const DB_VERSION       = 1;
    const STORE_NAME       = 'order_queue';
    const SYNC_TAG         = 'nt-pos-sync';
    const LS_QUEUE_KEY     = 'nt_pos_offline_queue_fallback_v1';
    const LS_MENU_KEY      = 'nt_pos_menu_cache_v1';

    let dbPromise = null;
    let swRegistration = null;
    let deferredInstallPrompt = null;
    let syncInProgress = false;
    let periodicTimer = null;

    function getConfig() {
        return (typeof POS_CONFIG !== 'undefined' && POS_CONFIG) ? POS_CONFIG : {
            basePath: '',
            csrfToken: '',
            cashierId: 0,
            cashierName: 'Staff Cashier',
            userRole: 'cashier'
        };
    }

    function hasIndexedDb() {
        return typeof window.indexedDB !== 'undefined' && window.indexedDB !== null;
    }

    function openDb() {
        if (!hasIndexedDb()) return Promise.reject(new Error('IndexedDB unavailable'));
        if (dbPromise) return dbPromise;
        dbPromise = new Promise((resolve, reject) => {
            try {
                const req = window.indexedDB.open(DB_NAME, DB_VERSION);
                req.onupgradeneeded = (e) => {
                    const db = e.target.result;
                    if (!db.objectStoreNames.contains(STORE_NAME)) {
                        const store = db.createObjectStore(STORE_NAME, { keyPath: 'idempotency_key' });
                        store.createIndex('status', 'status', { unique: false });
                        store.createIndex('queued_at', 'queued_at', { unique: false });
                    }
                };
                req.onsuccess = () => resolve(req.result);
                req.onerror = () => { dbPromise = null; reject(req.error); };
            } catch (err) {
                dbPromise = null;
                reject(err);
            }
        });
        return dbPromise;
    }

    function readFallbackQueue() {
        try {
            const raw = localStorage.getItem(LS_QUEUE_KEY);
            const arr = raw ? JSON.parse(raw) : [];
            return Array.isArray(arr) ? arr : [];
        } catch (e) {
            return [];
        }
    }

    function writeFallbackQueue(arr) {
        try {
            localStorage.setItem(LS_QUEUE_KEY, JSON.stringify(arr));
        } catch (e) {}
    }

    async function getAllEntries() {
        try {
            const db = await openDb();
            return await new Promise((resolve, reject) => {
                const tx = db.transaction(STORE_NAME, 'readonly');
                const req = tx.objectStore(STORE_NAME).getAll();
                req.onsuccess = () => {
                    const list = Array.isArray(req.result) ? req.result : [];
                    list.sort((a, b) => String(b.queued_at || '').localeCompare(String(a.queued_at || '')));
                    resolve(list);
                };
                req.onerror = () => reject(req.error);
            });
        } catch (e) {
            return readFallbackQueue().sort((a, b) => String(b.queued_at || '').localeCompare(String(a.queued_at || '')));
        }
    }

    async function putEntry(entry) {
        try {
            const db = await openDb();
            await new Promise((resolve, reject) => {
                const tx = db.transaction(STORE_NAME, 'readwrite');
                tx.objectStore(STORE_NAME).put(entry);
                tx.oncomplete = () => resolve();
                tx.onerror = () => reject(tx.error);
            });
        } catch (e) {
            const list = readFallbackQueue().filter((x) => x.idempotency_key !== entry.idempotency_key);
            list.push(entry);
            writeFallbackQueue(list);
        }
    }

    async function deleteEntry(idempotencyKey) {
        try {
            const db = await openDb();
            await new Promise((resolve, reject) => {
                const tx = db.transaction(STORE_NAME, 'readwrite');
                tx.objectStore(STORE_NAME).delete(idempotencyKey);
                tx.oncomplete = () => resolve();
                tx.onerror = () => reject(tx.error);
            });
        } catch (e) {
            writeFallbackQueue(readFallbackQueue().filter((x) => x.idempotency_key !== idempotencyKey));
        }
    }

    // ---- Menu Catalog Cache (enables offline catalog browsing & stock estimates) ----
    function saveMenuCache(items) {
        if (!Array.isArray(items)) return;
        try {
            localStorage.setItem(LS_MENU_KEY, JSON.stringify({
                saved_at: new Date().toISOString(),
                items: items
            }));
        } catch (e) {}
    }

    function loadMenuCache() {
        try {
            const raw = localStorage.getItem(LS_MENU_KEY);
            if (!raw) return null;
            const parsed = JSON.parse(raw);
            if (parsed && Array.isArray(parsed.items)) return parsed;
        } catch (e) {}
        return null;
    }

    async function getPendingQtyByMenuItem() {
        const entries = await getAllEntries();
        const map = {};
        entries.forEach((e) => {
            if (e && (e.status === 'pending' || e.status === 'syncing')) {
                const items = (e.payload && Array.isArray(e.payload.items)) ? e.payload.items : [];
                items.forEach((it) => {
                    const id = parseInt(it.id, 10);
                    const qty = parseInt(it.quantity, 10) || 0;
                    if (id > 0 && qty > 0) {
                        map[id] = (map[id] || 0) + qty;
                    }
                });
            }
        });
        return map;
    }

    function generateOfflineRef() {
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        const datePart = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}`;
        const randPart = String(Math.floor(1000 + Math.random() * 9000));
        return `OFF-${datePart}-${randPart}`;
    }

    async function requestBackgroundSync() {
        if (!swRegistration) return false;
        try {
            if ('sync' in swRegistration && swRegistration.sync) {
                await swRegistration.sync.register(SYNC_TAG);
                return true;
            }
        } catch (e) {
            // Background Sync unsupported or denied; foreground online listener handles sync
        }
        return false;
    }

    async function enqueueOrder(payload, receiptPreview) {
        const cfg = getConfig();
        const offlineRef = generateOfflineRef();
        const nowIso = new Date().toISOString();

        const entry = {
            idempotency_key: payload.idempotency_key,
            offline_ref: offlineRef,
            cashier_id: cfg.cashierId || 0,
            cashier_name: cfg.cashierName || 'Staff Cashier',
            queued_at: nowIso,
            payload: Object.assign({}, payload),
            receipt_preview: Object.assign({}, receiptPreview, {
                order_ref: offlineRef,
                created_at: nowIso,
                cashier_name: cfg.cashierName || 'Staff Cashier',
                is_offline_queued: true,
                status: 'offline_queued'
            }),
            status: 'pending',
            attempts: 0,
            last_error: '',
            synced_order_ref: null,
            synced_at: null
        };

        // Never persist a stale CSRF token inside the durable queue; refresh on sync
        delete entry.payload.csrf_token;

        await putEntry(entry);
        await requestBackgroundSync();
        await updateUiStatus();
        return entry;
    }

    async function refreshCsrfToken() {
        const cfg = getConfig();
        const res = await fetch(`${cfg.basePath}/api/pos_csrf.php`, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        if (res.status === 401 || res.status === 403) {
            return { authError: true, token: null };
        }
        if (!res.ok) {
            throw new Error(`CSRF heartbeat HTTP ${res.status}`);
        }
        const data = await res.json();
        if (data && data.csrf_token) {
            if (typeof window.syncGlobalCsrfFromPos === 'function') {
                window.syncGlobalCsrfFromPos(data.csrf_token);
            } else {
                cfg.csrfToken = data.csrf_token;
            }
            return { authError: false, token: data.csrf_token };
        }
        throw new Error('Invalid CSRF heartbeat payload');
    }

    async function syncQueue(options) {
        const opts = options || {};
        if (syncInProgress) return { skipped: true };
        if (!navigator.onLine) {
            await updateUiStatus();
            return { offline: true, synced: 0, failed: 0 };
        }

        const all = await getAllEntries();
        const candidates = all
            .filter((e) => e && (e.status === 'pending' || (opts.retryFailed && (e.status === 'failed' || e.status === 'auth_required'))))
            .sort((a, b) => String(a.queued_at || '').localeCompare(String(b.queued_at || '')));

        if (candidates.length === 0) {
            await updateUiStatus();
            return { synced: 0, failed: 0, remaining: 0 };
        }

        syncInProgress = true;
        await updateUiStatus();

        const cfg = getConfig();
        let syncedCount = 0;
        let failedCount = 0;
        let authExpired = false;

        try {
            const csrfCheck = await refreshCsrfToken();
            if (csrfCheck.authError) {
                authExpired = true;
                for (const entry of candidates) {
                    entry.status = 'auth_required';
                    entry.last_error = 'Session expired. Please sign in again to upload queued orders.';
                    await putEntry(entry);
                }
            } else {
                let activeToken = csrfCheck.token || cfg.csrfToken;

                for (const entry of candidates) {
                    entry.status = 'syncing';
                    await putEntry(entry);
                    await updateUiStatus();

                    const sendPayload = Object.assign({}, entry.payload, {
                        idempotency_key: entry.idempotency_key,
                        csrf_token: activeToken
                    });

                    try {
                        const res = await fetch(`${cfg.basePath}/api/pos_checkout.php`, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-Idempotency-Key': entry.idempotency_key
                            },
                            body: JSON.stringify(sendPayload)
                        });

                        let data = null;
                        try { data = await res.json(); } catch (e) {}

                        if (data && data.new_csrf_token) {
                            activeToken = String(data.new_csrf_token);
                            if (typeof window.syncGlobalCsrfFromPos === 'function') {
                                window.syncGlobalCsrfFromPos(activeToken);
                            }
                        }

                        if (res.ok && data && data.success) {
                            entry.status = 'synced';
                            entry.synced_order_ref = (data.order && data.order.order_ref) ? data.order.order_ref : null;
                            entry.synced_at = new Date().toISOString();
                            entry.last_error = '';
                            if (data.order) {
                                entry.synced_order = data.order;
                            }
                            await putEntry(entry);
                            syncedCount++;
                        } else if (res.status === 401 || res.status === 403) {
                            authExpired = true;
                            entry.status = 'auth_required';
                            entry.last_error = (data && data.message) || 'Session expired. Sign in again to retry.';
                            await putEntry(entry);
                            break;
                        } else if (res.status >= 400 && res.status < 500) {
                            entry.status = 'failed';
                            entry.attempts = (entry.attempts || 0) + 1;
                            entry.last_error = (data && data.message) || `Rejected by server (HTTP ${res.status})`;
                            await putEntry(entry);
                            failedCount++;
                        } else {
                            // 5xx: keep pending for automatic retry
                            entry.status = 'pending';
                            entry.attempts = (entry.attempts || 0) + 1;
                            entry.last_error = (data && data.message) || `Temporary server error (HTTP ${res.status})`;
                            await putEntry(entry);
                        }
                    } catch (netErr) {
                        // Connection dropped mid-sync: revert to pending & stop loop
                        entry.status = 'pending';
                        entry.attempts = (entry.attempts || 0) + 1;
                        entry.last_error = 'Waiting for stable connection...';
                        await putEntry(entry);
                        await requestBackgroundSync();
                        break;
                    }
                }
            }
        } catch (err) {
            // Heartbeat failed (briefly offline again) — keep items pending
            await requestBackgroundSync();
        } finally {
            syncInProgress = false;
            await updateUiStatus();
        }

        if (syncedCount > 0) {
            if (typeof window.fetchProducts === 'function') {
                window.fetchProducts();
            }
            if (!opts.silent && typeof Swal !== 'undefined') {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `${syncedCount} offline order${syncedCount === 1 ? '' : 's'} synced!`,
                    showConfirmButton: false,
                    timer: 2600,
                    timerProgressBar: true
                });
            }
        }

        if (authExpired && !opts.silent && typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'warning',
                title: 'Session Expired',
                text: 'Your offline orders are safely saved on this device. Please sign in again and click Sync Now.',
                confirmButtonColor: '#1B4332'
            });
        }

        return { synced: syncedCount, failed: failedCount, authExpired: authExpired };
    }

    async function retrySingleEntry(idempotencyKey) {
        const all = await getAllEntries();
        const target = all.find((e) => e.idempotency_key === idempotencyKey);
        if (!target) return;
        target.status = 'pending';
        target.last_error = '';
        await putEntry(target);
        await syncQueue({ silent: false });
    }

    async function removeEntry(idempotencyKey) {
        await deleteEntry(idempotencyKey);
        await updateUiStatus();
    }

    async function clearSyncedEntries() {
        const all = await getAllEntries();
        for (const e of all) {
            if (e && e.status === 'synced') {
                await deleteEntry(e.idempotency_key);
            }
        }
        await updateUiStatus();
    }

    function escapeHtmlSafe(str) {
        const div = document.createElement('div');
        div.appendChild(document.createTextNode(String(str == null ? '' : str)));
        return div.innerHTML;
    }

    function formatPhp(val) {
        return '₱' + (parseFloat(val) || 0).toFixed(2);
    }

    async function updateUiStatus() {
        const all = await getAllEntries();
        const pendingCount = all.filter((e) => e.status === 'pending' || e.status === 'syncing').length;
        const attentionCount = all.filter((e) => e.status === 'failed' || e.status === 'auth_required').length;
        const syncedCount = all.filter((e) => e.status === 'synced').length;
        const online = navigator.onLine;

        // Top POS Connection / Queue Status Pill
        const btn = document.getElementById('posOfflineStatusBtn');
        const dot = document.getElementById('posOfflineDot');
        const label = document.getElementById('posOfflineLabel');
        const badge = document.getElementById('posOfflineQueueBadge');

        if (btn && dot && label) {
            btn.classList.remove('nt-conn-online', 'nt-conn-offline', 'nt-conn-syncing', 'nt-conn-warn');
            if (syncInProgress) {
                btn.classList.add('nt-conn-syncing');
                label.textContent = 'Syncing...';
            } else if (!online) {
                btn.classList.add('nt-conn-offline');
                label.textContent = 'Offline Mode';
            } else if (attentionCount > 0) {
                btn.classList.add('nt-conn-warn');
                label.textContent = 'Sync Needs Review';
            } else if (pendingCount > 0) {
                btn.classList.add('nt-conn-syncing');
                label.textContent = 'Pending Sync';
            } else {
                btn.classList.add('nt-conn-online');
                label.textContent = 'Online';
            }
        }

        if (badge) {
            const totalActive = pendingCount + attentionCount;
            badge.textContent = String(totalActive);
            badge.style.display = totalActive > 0 ? 'inline-flex' : 'none';
        }

        // Offline banner bar inside POS
        const banner = document.getElementById('posOfflineBanner');
        if (banner) {
            banner.style.display = !online ? 'flex' : 'none';
        }

        // Sync Now button state inside modal
        const syncNowBtn = document.getElementById('btnSyncOfflineQueueNow');
        if (syncNowBtn) {
            syncNowBtn.disabled = syncInProgress || !online || (pendingCount + attentionCount === 0);
            syncNowBtn.innerHTML = syncInProgress
                ? '<span class="spinner-border spinner-border-sm me-1"></span>Syncing...'
                : '<i class="bi bi-cloud-arrow-up me-1"></i>Sync Now';
        }

        const clearSyncedBtn = document.getElementById('btnClearSyncedQueue');
        if (clearSyncedBtn) {
            clearSyncedBtn.style.display = syncedCount > 0 ? 'inline-flex' : 'none';
        }

        renderQueueModalList(all);
    }

    function renderQueueModalList(entries) {
        const box = document.getElementById('offlineQueueList');
        if (!box) return;

        if (!entries || entries.length === 0) {
            box.innerHTML = `
                <div class="text-center py-4 text-nt-muted small">
                    <i class="bi bi-cloud-check fs-2 d-block mb-2 text-nt-primary opacity-75"></i>
                    <div class="fw-semibold text-nt-dark">All caught up</div>
                    <div>No offline-queued orders on this device.</div>
                </div>
            `;
            return;
        }

        box.innerHTML = entries.map((e) => {
            const preview = e.receipt_preview || {};
            const items = Array.isArray(preview.items) ? preview.items : [];
            const itemCount = items.reduce((s, it) => s + (parseInt(it.quantity, 10) || 0), 0);
            const dt = e.queued_at ? new Date(e.queued_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';

            let statusPill = '<span class="badge nt-badge-gold rounded-pill">Pending Sync</span>';
            if (e.status === 'syncing') {
                statusPill = '<span class="badge bg-info text-dark rounded-pill">Syncing...</span>';
            } else if (e.status === 'synced') {
                statusPill = `<span class="badge nt-badge-success rounded-pill"><i class="bi bi-check2-circle me-1"></i>Synced${e.synced_order_ref ? ' &rarr; ' + escapeHtmlSafe(e.synced_order_ref) : ''}</span>`;
            } else if (e.status === 'auth_required') {
                statusPill = '<span class="badge nt-badge-danger rounded-pill">Sign-In Required</span>';
            } else if (e.status === 'failed') {
                statusPill = '<span class="badge nt-badge-danger rounded-pill">Needs Review</span>';
            }

            const errHtml = e.last_error
                ? `<div class="small text-danger mt-1"><i class="bi bi-exclamation-circle me-1"></i>${escapeHtmlSafe(e.last_error)}</div>`
                : '';

            const retryBtn = (e.status === 'failed' || e.status === 'auth_required' || e.status === 'pending')
                ? `<button type="button" class="btn btn-xs btn-garden offline-retry-btn" data-key="${escapeHtmlSafe(e.idempotency_key)}"><i class="bi bi-arrow-clockwise me-1"></i>Retry</button>`
                : '';
            const removeBtn = (e.status === 'synced' || e.status === 'failed')
                ? `<button type="button" class="btn btn-xs btn-outline-danger offline-remove-btn" data-key="${escapeHtmlSafe(e.idempotency_key)}" title="Dismiss"><i class="bi bi-trash"></i></button>`
                : '';

            return `
                <div class="p-3 rounded-3 border bg-white mb-2">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div class="min-w-0">
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <code class="fw-bold text-nt-dark">${escapeHtmlSafe(e.offline_ref)}</code>
                                ${statusPill}
                            </div>
                            <div class="small text-nt-muted mt-1">
                                ${itemCount} item${itemCount === 1 ? '' : 's'} &bull; ${escapeHtmlSafe((preview.payment_method || 'cash').toUpperCase())} &bull; Queued ${escapeHtmlSafe(dt)}
                            </div>
                            ${errHtml}
                        </div>
                        <div class="text-end flex-shrink-0">
                            <div class="fw-bold font-monospace text-nt-primary mb-1">${formatPhp(preview.total)}</div>
                            <div class="d-flex gap-1 justify-content-end">
                                <button type="button" class="btn btn-xs btn-outline-garden-dark offline-receipt-btn" data-key="${escapeHtmlSafe(e.idempotency_key)}" title="View Receipt"><i class="bi bi-receipt"></i></button>
                                ${retryBtn}
                                ${removeBtn}
                            </div>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        box.querySelectorAll('.offline-retry-btn').forEach((btn) => {
            btn.addEventListener('click', () => retrySingleEntry(btn.getAttribute('data-key')));
        });
        box.querySelectorAll('.offline-remove-btn').forEach((btn) => {
            btn.addEventListener('click', () => removeEntry(btn.getAttribute('data-key')));
        });
        box.querySelectorAll('.offline-receipt-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                const key = btn.getAttribute('data-key');
                const found = entries.find((x) => x.idempotency_key === key);
                if (found && typeof window.showReceipt === 'function') {
                    const ord = found.synced_order || found.receipt_preview;
                    window.showReceipt(ord);
                }
            });
        });
    }

    async function registerServiceWorker() {
        const swBadge = document.getElementById('posPwaStatusBadge');
        if (!('serviceWorker' in navigator)) {
            if (swBadge) swBadge.textContent = 'Local Queue Active';
            return;
        }
        try {
            const cfg = getConfig();
            const swUrl = `${cfg.basePath}/sw.js`;
            const scope = `${cfg.basePath || ''}/`;
            swRegistration = await navigator.serviceWorker.register(swUrl, { scope: scope });
            if (swBadge) {
                swBadge.textContent = ('sync' in swRegistration) ? 'PWA + Background Sync Ready' : 'PWA Offline Cache Ready';
            }

            navigator.serviceWorker.addEventListener('message', (event) => {
                if (event.data && event.data.type === 'NT_TRIGGER_SYNC') {
                    syncQueue({ silent: false });
                }
            });
        } catch (err) {
            if (swBadge) swBadge.textContent = 'Local Queue Active';
        }
    }

    function setupInstallPrompt() {
        const installBtn = document.getElementById('btnInstallPosPwa');
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredInstallPrompt = e;
            if (installBtn) installBtn.classList.remove('d-none');
        });
        window.addEventListener('appinstalled', () => {
            deferredInstallPrompt = null;
            if (installBtn) installBtn.classList.add('d-none');
        });
        if (installBtn) {
            installBtn.addEventListener('click', async () => {
                if (!deferredInstallPrompt) return;
                deferredInstallPrompt.prompt();
                try { await deferredInstallPrompt.userChoice; } catch (e) {}
                deferredInstallPrompt = null;
                installBtn.classList.add('d-none');
            });
        }
    }

    function init() {
        registerServiceWorker();
        setupInstallPrompt();

        const statusBtn = document.getElementById('posOfflineStatusBtn');
        if (statusBtn) {
            statusBtn.addEventListener('click', () => {
                updateUiStatus();
                const modalEl = document.getElementById('offlineQueueModal');
                if (modalEl && typeof bootstrap !== 'undefined') {
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                }
            });
        }

        const syncBtn = document.getElementById('btnSyncOfflineQueueNow');
        if (syncBtn) {
            syncBtn.addEventListener('click', () => syncQueue({ retryFailed: true, silent: false }));
        }

        const clearBtn = document.getElementById('btnClearSyncedQueue');
        if (clearBtn) {
            clearBtn.addEventListener('click', () => clearSyncedEntries());
        }

        window.addEventListener('online', () => {
            updateUiStatus();
            syncQueue({ silent: false });
        });
        window.addEventListener('offline', () => {
            updateUiStatus();
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'warning',
                    title: 'Offline Mode active — orders will queue & auto-sync',
                    showConfirmButton: false,
                    timer: 3200,
                    timerProgressBar: true
                });
            }
        });

        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && navigator.onLine) {
                syncQueue({ silent: true });
            }
        });

        // Periodic retry fallback for browsers without Background Sync API
        periodicTimer = setInterval(() => {
            if (navigator.onLine && !syncInProgress) {
                syncQueue({ silent: true });
            }
        }, 30000);

        updateUiStatus();
        if (navigator.onLine) {
            syncQueue({ silent: true });
        }
    }

    window.PosOffline = {
        init,
        enqueueOrder,
        syncQueue,
        getAllEntries,
        saveMenuCache,
        loadMenuCache,
        getPendingQtyByMenuItem,
        updateUiStatus
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(window);
