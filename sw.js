/**
 * Nature's Touch Connect — Offline-Capable POS Service Worker (PWA)
 *
 * Caching strategy:
 *  - Core static assets & CDN libraries: Cache-first / Stale-while-revalidate.
 *  - POS terminal shell (/pos/terminal.php) & menu data (/api/menu_data.php):
 *    Network-first with runtime cache fallback so cashiers can continue working offline.
 *  - Admin, Auth, and mutating API routes: NEVER cached (network-only).
 *  - Background Sync ('nt-pos-sync'): Automatically uploads queued offline orders
 *    from IndexedDB once connectivity returns, preserving idempotency keys.
 */

const STATIC_CACHE  = 'nt-pos-static-v2';
const RUNTIME_CACHE = 'nt-pos-runtime-v1';
const DB_NAME       = 'nt_pos_offline_db';
const DB_VERSION    = 1;
const STORE_NAME    = 'order_queue';
const SYNC_TAG      = 'nt-pos-sync';

function getScopeBasePath() {
    try {
        const url = new URL(self.registration.scope);
        return url.pathname.replace(/\/$/, '');
    } catch (e) {
        return '';
    }
}

const PRECACHE_PATHS = [
    '/manifest.webmanifest',
    '/assets/css/style.css',
    '/assets/js/pos-offline.js',
    '/assets/js/pos.js',
    '/assets/images/logo.png'
];

self.addEventListener('install', (event) => {
    const base = getScopeBasePath();
    event.waitUntil(
        caches.open(STATIC_CACHE).then((cache) =>
            Promise.allSettled(
                PRECACHE_PATHS.map((p) => cache.add(new Request(base + p, { cache: 'reload' })))
            )
        ).then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    const keep = new Set([STATIC_CACHE, RUNTIME_CACHE]);
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((k) => !keep.has(k)).map((k) => caches.delete(k)))
        ).then(() => self.clients.claim())
    );
});

self.addEventListener('message', (event) => {
    const msg = event.data || {};
    if (msg.type === 'SKIP_WAITING') {
        self.skipWaiting();
    } else if (msg.type === 'CLEAR_POS_CACHE') {
        event.waitUntil(caches.delete(RUNTIME_CACHE));
    }
});

function isPosShellRequest(url, base) {
    return url.pathname === base + '/pos/terminal.php';
}

function isMenuApiRequest(url, base) {
    return url.pathname === base + '/api/menu_data.php';
}

function isStaticAssetRequest(url, base) {
    if (url.origin === self.location.origin) {
        return url.pathname.startsWith(base + '/assets/') || url.pathname === base + '/manifest.webmanifest';
    }
    return (
        url.hostname === 'cdn.jsdelivr.net' ||
        url.hostname === 'fonts.googleapis.com' ||
        url.hostname === 'fonts.gstatic.com'
    );
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;

    const url = new URL(req.url);
    const base = getScopeBasePath();

    // Never cache admin, auth, backup, or sensitive API routes
    if (url.origin === self.location.origin) {
        if (
            url.pathname.startsWith(base + '/admin/') ||
            url.pathname.startsWith(base + '/auth/') ||
            (url.pathname.startsWith(base + '/api/') && !isMenuApiRequest(url, base))
        ) {
            return;
        }
    }

    // Network-first with cache fallback for POS terminal shell & menu catalog API
    if (url.origin === self.location.origin && (isPosShellRequest(url, base) || isMenuApiRequest(url, base))) {
        event.respondWith(
            fetch(req).then((networkResp) => {
                if (networkResp && networkResp.ok && networkResp.type === 'basic') {
                    // Only cache authenticated POS shell (skip redirects to login)
                    if (!networkResp.redirected) {
                        const clone = networkResp.clone();
                        caches.open(RUNTIME_CACHE).then((cache) => cache.put(req, clone)).catch(() => {});
                    }
                }
                return networkResp;
            }).catch(async () => {
                const cached = await caches.match(req, { ignoreSearch: isPosShellRequest(url, base) });
                if (cached) return cached;
                if (isMenuApiRequest(url, base)) {
                    return new Response(JSON.stringify([]), {
                        status: 503,
                        headers: { 'Content-Type': 'application/json' }
                    });
                }
                return new Response(
                    '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline - Nature\'s Touch POS</title><style>body{font-family:system-ui,sans-serif;background:#F7F4EC;color:#0F291E;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:1.5rem;text-align:center}.card{background:#fff;border:1px solid #E5DFD3;border-radius:16px;padding:2rem;max-width:400px;box-shadow:0 8px 24px rgba(15,41,30,.08)}h1{font-size:1.25rem;margin:0 0 .5rem}p{color:#5A655C;font-size:.9rem;margin:0 0 1rem}button{background:#1B4332;color:#fff;border:0;padding:.6rem 1.2rem;border-radius:10px;font-weight:600;cursor:pointer}</style></head><body><div class="card"><h1>You are offline</h1><p>Open the POS terminal once while online so it can be cached for offline shifts.</p><button onclick="location.reload()">Retry Connection</button></div></body></html>',
                    { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } }
                );
            })
        );
        return;
    }

    // Stale-while-revalidate for static assets & CDN fonts/CSS/JS
    if (isStaticAssetRequest(url, base)) {
        event.respondWith(
            caches.match(req).then((cached) => {
                const networkPromise = fetch(req).then((resp) => {
                    if (resp && (resp.ok || resp.type === 'opaque')) {
                        const clone = resp.clone();
                        caches.open(STATIC_CACHE).then((cache) => cache.put(req, clone)).catch(() => {});
                    }
                    return resp;
                }).catch(async () => {
                    if (cached) return cached;
                    const fallback = await caches.match(req, { ignoreSearch: true });
                    return fallback || new Response('', { status: 504, statusText: 'Offline' });
                });

                return cached || networkPromise;
            })
        );
    }
});

// ============================================================================
// IndexedDB Helpers for Background Sync (shared with assets/js/pos-offline.js)
// ============================================================================
function openQueueDb() {
    return new Promise((resolve, reject) => {
        const req = indexedDB.open(DB_NAME, DB_VERSION);
        req.onupgradeneeded = (e) => {
            const db = e.target.result;
            if (!db.objectStoreNames.contains(STORE_NAME)) {
                const store = db.createObjectStore(STORE_NAME, { keyPath: 'idempotency_key' });
                store.createIndex('status', 'status', { unique: false });
                store.createIndex('queued_at', 'queued_at', { unique: false });
            }
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}

async function getPendingOrders() {
    const db = await openQueueDb();
    return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, 'readonly');
        const store = tx.objectStore(STORE_NAME);
        const req = store.getAll();
        req.onsuccess = () => {
            const all = Array.isArray(req.result) ? req.result : [];
            const pending = all
                .filter((item) => item && item.status === 'pending')
                .sort((a, b) => String(a.queued_at || '').localeCompare(String(b.queued_at || '')));
            resolve(pending);
        };
        req.onerror = () => reject(req.error);
    });
}

async function putQueueEntry(entry) {
    const db = await openQueueDb();
    return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, 'readwrite');
        tx.objectStore(STORE_NAME).put(entry);
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error);
    });
}

async function syncQueuedOrdersInBackground() {
    const base = getScopeBasePath();

    // If an active POS terminal tab is open, delegate sync to it so live UI & stock update smoothly
    const windowClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: false });
    const posClients = windowClients.filter((c) => c.url && c.url.includes('/pos/terminal.php'));
    if (posClients.length > 0) {
        posClients.forEach((client) => client.postMessage({ type: 'NT_TRIGGER_SYNC' }));
        return;
    }

    const pending = await getPendingOrders();
    if (pending.length === 0) return;

    // Fetch a fresh authenticated CSRF token before replaying queued checkouts
    const csrfResp = await fetch(base + '/api/pos_csrf.php', {
        method: 'GET',
        credentials: 'include',
        headers: { 'Accept': 'application/json' }
    });
    if (!csrfResp.ok) {
        if (csrfResp.status === 401 || csrfResp.status === 403) {
            for (const entry of pending) {
                entry.status = 'auth_required';
                entry.last_error = 'Session expired. Sign in to sync this queued order.';
                await putQueueEntry(entry);
            }
            return;
        }
        throw new Error('CSRF refresh failed: HTTP ' + csrfResp.status);
    }

    const csrfData = await csrfResp.json();
    let activeCsrf = csrfData && csrfData.csrf_token ? String(csrfData.csrf_token) : '';
    if (!activeCsrf) throw new Error('Missing CSRF token');

    let remainingPending = 0;
    for (const entry of pending) {
        const payload = Object.assign({}, entry.payload, {
            idempotency_key: entry.idempotency_key,
            csrf_token: activeCsrf
        });

        try {
            const res = await fetch(base + '/api/pos_checkout.php', {
                method: 'POST',
                credentials: 'include',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Idempotency-Key': entry.idempotency_key
                },
                body: JSON.stringify(payload)
            });

            let data = null;
            try { data = await res.json(); } catch (e) {}

            if (data && data.new_csrf_token) {
                activeCsrf = String(data.new_csrf_token);
            }

            if (res.ok && data && data.success) {
                entry.status = 'synced';
                entry.synced_order_ref = (data.order && data.order.order_ref) ? data.order.order_ref : null;
                entry.synced_at = new Date().toISOString();
                entry.last_error = '';
                await putQueueEntry(entry);
            } else if (res.status === 401 || res.status === 403) {
                entry.status = 'auth_required';
                entry.last_error = (data && data.message) || 'Session expired. Sign in to sync.';
                await putQueueEntry(entry);
                break;
            } else if (res.status >= 400 && res.status < 500) {
                entry.status = 'failed';
                entry.attempts = (entry.attempts || 0) + 1;
                entry.last_error = (data && data.message) || ('Rejected (HTTP ' + res.status + ')');
                await putQueueEntry(entry);
            } else {
                entry.attempts = (entry.attempts || 0) + 1;
                entry.last_error = (data && data.message) || ('Server error (HTTP ' + res.status + ')');
                await putQueueEntry(entry);
                remainingPending++;
            }
        } catch (netErr) {
            entry.attempts = (entry.attempts || 0) + 1;
            entry.last_error = 'Network interrupted during background sync.';
            await putQueueEntry(entry);
            remainingPending++;
            throw netErr; // Ask browser to retry Background Sync later
        }
    }

    if (remainingPending > 0) {
        throw new Error('Some queued orders still pending retry');
    }
}

self.addEventListener('sync', (event) => {
    if (event.tag === SYNC_TAG) {
        event.waitUntil(syncQueuedOrdersInBackground());
    }
});
