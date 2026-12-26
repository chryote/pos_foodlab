/**
 * Penyimpanan & sinkronisasi transaksi POS offline (IndexedDB + fallback localStorage).
 */

const DB_NAME = 'pos_foodlab_offline';
const DB_VERSION = 1;
const STORE_ORDERS = 'orders';
const STORE_SNAPSHOTS = 'snapshots';
const STORE_PRINT_SKIPS = 'print_skips';
const FALLBACK_ORDERS_KEY = 'pos.offline.orders.v1';
const FALLBACK_SNAPSHOT_KEY = 'pos.offline.snapshots.v1';
const FALLBACK_SKIPS_KEY = 'pos.offline.print_skips.v1';
const OFFLINE_STARTED_AT_KEY = 'pos.offline.started_at.v1';

const WIB_DATE_FORMATTER = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Jakarta',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
});

let dbPromise = null;
let activeSyncPromise = null;

function todayWibDateKey(date = new Date()) {
    return WIB_DATE_FORMATTER.format(date);
}

function hasIndexedDb() {
    return typeof indexedDB !== 'undefined';
}

function openDb() {
    if (!hasIndexedDb()) {
        return Promise.resolve(null);
    }

    if (dbPromise) {
        return dbPromise;
    }

    dbPromise = new Promise((resolve) => {
        try {
            const request = indexedDB.open(DB_NAME, DB_VERSION);

            request.onupgradeneeded = () => {
                const db = request.result;
                if (!db.objectStoreNames.contains(STORE_ORDERS)) {
                    const orders = db.createObjectStore(STORE_ORDERS, { keyPath: 'idempotencyKey' });
                    orders.createIndex('outletId', 'outletId', { unique: false });
                    orders.createIndex('createdAt', 'createdAt', { unique: false });
                }
                if (!db.objectStoreNames.contains(STORE_SNAPSHOTS)) {
                    db.createObjectStore(STORE_SNAPSHOTS, { keyPath: 'outletId' });
                }
                if (!db.objectStoreNames.contains(STORE_PRINT_SKIPS)) {
                    db.createObjectStore(STORE_PRINT_SKIPS, { keyPath: 'id' });
                }
            };

            request.onsuccess = () => resolve(request.result);
            request.onerror = () => resolve(null);
        } catch {
            resolve(null);
        }
    });

    return dbPromise;
}

function readFallbackList(key) {
    try {
        const raw = localStorage.getItem(key);
        const parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

function writeFallbackList(key, list) {
    try {
        localStorage.setItem(key, JSON.stringify(list));
    } catch {
        /* abaikan bila penyimpanan penuh/diblokir */
    }
}

function idbRequest(req) {
    return new Promise((resolve, reject) => {
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}

function getXsrfToken() {
    if (typeof document === 'undefined' || !document.cookie) return null;
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : null;
}

export async function savePosSnapshot(outletId, snapshot) {
    if (!outletId) return;

    const record = {
        outletId: Number(outletId),
        ...snapshot,
        savedAt: new Date().toISOString(),
        dateKey: todayWibDateKey(),
    };

    const db = await openDb();
    if (!db) {
        try {
            const all = JSON.parse(localStorage.getItem(FALLBACK_SNAPSHOT_KEY) || '{}');
            all[String(outletId)] = record;
            localStorage.setItem(FALLBACK_SNAPSHOT_KEY, JSON.stringify(all));
        } catch {
            /* abaikan */
        }
        return;
    }

    const tx = db.transaction(STORE_SNAPSHOTS, 'readwrite');
    await idbRequest(tx.objectStore(STORE_SNAPSHOTS).put(record));
}

export async function loadPosSnapshot(outletId) {
    if (!outletId) return null;

    const db = await openDb();
    if (!db) {
        try {
            const all = JSON.parse(localStorage.getItem(FALLBACK_SNAPSHOT_KEY) || '{}');
            return all[String(outletId)] || null;
        } catch {
            return null;
        }
    }

    const tx = db.transaction(STORE_SNAPSHOTS, 'readonly');
    return (await idbRequest(tx.objectStore(STORE_SNAPSHOTS).get(Number(outletId)))) || null;
}

export async function clearPosSnapshot(outletId) {
    const db = await openDb();
    if (!db) {
        try {
            if (!outletId) {
                localStorage.removeItem(FALLBACK_SNAPSHOT_KEY);
                return;
            }
            const all = JSON.parse(localStorage.getItem(FALLBACK_SNAPSHOT_KEY) || '{}');
            delete all[String(outletId)];
            localStorage.setItem(FALLBACK_SNAPSHOT_KEY, JSON.stringify(all));
        } catch {
            /* abaikan */
        }
        return;
    }

    const tx = db.transaction(STORE_SNAPSHOTS, 'readwrite');
    const store = tx.objectStore(STORE_SNAPSHOTS);
    if (outletId) {
        await idbRequest(store.delete(Number(outletId)));
    } else {
        await idbRequest(store.clear());
    }
}

export async function getPendingOrders(outletId = null) {
    const db = await openDb();
    let all;

    if (!db) {
        all = readFallbackList(FALLBACK_ORDERS_KEY);
    } else {
        const tx = db.transaction(STORE_ORDERS, 'readonly');
        const store = tx.objectStore(STORE_ORDERS);
        all = outletId !== null
            ? await idbRequest(store.index('outletId').getAll(Number(outletId)))
            : await idbRequest(store.getAll());
    }

    return all
        .filter((item) => outletId === null || Number(item.outletId) === Number(outletId))
        .sort((a, b) => new Date(a.createdAt).getTime() - new Date(b.createdAt).getTime());
}

export async function getPendingOrderCount(outletId = null) {
    const orders = await getPendingOrders(outletId);
    return orders.length;
}

export async function enqueueOfflineOrder({
    idempotencyKey,
    outletId,
    kasirId,
    kasirName,
    cart,
    payment,
    total,
    serverMaxQueueNoToday = 0,
}) {
    const now = new Date();
    const dateKey = todayWibDateKey(now);
    const yyyymmdd = dateKey.replace(/-/g, '');
    const existing = await getPendingOrders(outletId);
    const todayMaxLocal = existing
        .filter((order) => order.dateKey === dateKey)
        .reduce((max, order) => Math.max(max, Number(order.localQueueNo || 0)), 0);

    const localQueueNo = Math.max(Number(serverMaxQueueNoToday || 0), todayMaxLocal) + 1;
    const clientInvoiceNo = `OFF-${yyyymmdd}-${String(outletId).padStart(2, '0')}-${String(localQueueNo).padStart(4, '0')}`;
    const createdAt = now.toISOString();
    const couponCode = payment.method === 'kupon' ? String(payment.coupon || '').trim().toUpperCase() : null;
    const paymentDetail = payment.method === 'qris' ? (payment.detail || 'QRIS lain-lain') : null;
    const tunaiDibayar = payment.method === 'tunai' ? Number(payment.tunai) : null;
    const kembalian = payment.method === 'tunai' ? Math.max(0, Number(payment.tunai) - Number(total)) : 0;

    const record = {
        idempotencyKey,
        outletId: Number(outletId),
        kasirId: Number(kasirId),
        kasirName: String(kasirName || 'Kasir'),
        clientInvoiceNo,
        localQueueNo,
        createdAt,
        dateKey,
        items: cart.map((item) => ({
            product_id: Number(item.productId),
            qty: Number(item.qty),
            name: item.name,
            price: Number(item.price),
        })),
        paymentMethod: payment.method,
        paymentDetail,
        tunaiDibayar,
        couponCode,
        total: Number(total),
        status: 'pending',
        attempts: 0,
        lastError: null,
        receipt: {
            invoiceNo: clientInvoiceNo,
            queueNo: localQueueNo,
            kasir: String(kasirName || 'Kasir'),
            createdAt,
            items: cart.map((item) => ({
                name: item.name,
                qty: Number(item.qty),
                price: Number(item.price),
            })),
            total: Number(total),
            paymentMethod: payment.method,
            paymentDetail,
            tunaiDibayar: tunaiDibayar ?? 0,
            kembalian,
            couponCode,
            isOffline: true,
        },
    };

    const db = await openDb();
    if (!db) {
        const list = readFallbackList(FALLBACK_ORDERS_KEY).filter((o) => o.idempotencyKey !== idempotencyKey);
        list.push(record);
        writeFallbackList(FALLBACK_ORDERS_KEY, list);
        return record;
    }

    const tx = db.transaction(STORE_ORDERS, 'readwrite');
    await idbRequest(tx.objectStore(STORE_ORDERS).put(record));

    return record;
}

export async function updateOfflineOrder(record) {
    const db = await openDb();
    if (!db) {
        const list = readFallbackList(FALLBACK_ORDERS_KEY).map((item) =>
            item.idempotencyKey === record.idempotencyKey ? record : item
        );
        writeFallbackList(FALLBACK_ORDERS_KEY, list);
        return;
    }

    const tx = db.transaction(STORE_ORDERS, 'readwrite');
    await idbRequest(tx.objectStore(STORE_ORDERS).put(record));
}

export async function removeOfflineOrder(idempotencyKey) {
    const db = await openDb();
    if (!db) {
        const list = readFallbackList(FALLBACK_ORDERS_KEY).filter((item) => item.idempotencyKey !== idempotencyKey);
        writeFallbackList(FALLBACK_ORDERS_KEY, list);
        return;
    }

    const tx = db.transaction(STORE_ORDERS, 'readwrite');
    await idbRequest(tx.objectStore(STORE_ORDERS).delete(idempotencyKey));
}

export async function enqueueOfflinePrintSkip({ outletId, invoiceNo, reason }) {
    const record = {
        id: `${outletId}:${invoiceNo}:${Date.now()}`,
        outletId: Number(outletId),
        invoice_no: String(invoiceNo),
        reason: String(reason || ''),
        createdAt: new Date().toISOString(),
    };

    const db = await openDb();
    if (!db) {
        const list = readFallbackList(FALLBACK_SKIPS_KEY);
        list.push(record);
        writeFallbackList(FALLBACK_SKIPS_KEY, list);
        return;
    }

    const tx = db.transaction(STORE_PRINT_SKIPS, 'readwrite');
    await idbRequest(tx.objectStore(STORE_PRINT_SKIPS).put(record));
}

async function getPendingPrintSkips(outletId) {
    const db = await openDb();
    let list;
    if (!db) {
        list = readFallbackList(FALLBACK_SKIPS_KEY);
    } else {
        const tx = db.transaction(STORE_PRINT_SKIPS, 'readonly');
        list = await idbRequest(tx.objectStore(STORE_PRINT_SKIPS).getAll());
    }

    return list.filter((item) => Number(item.outletId) === Number(outletId));
}

async function removeOfflinePrintSkip(id) {
    const db = await openDb();
    if (!db) {
        writeFallbackList(FALLBACK_SKIPS_KEY, readFallbackList(FALLBACK_SKIPS_KEY).filter((item) => item.id !== id));
        return;
    }

    const tx = db.transaction(STORE_PRINT_SKIPS, 'readwrite');
    await idbRequest(tx.objectStore(STORE_PRINT_SKIPS).delete(id));
}

/**
 * Hitung sisa porsi efektif tiap menu dengan mengurangi pemakaian dari keranjang aktif
 * DAN antrian transaksi offline yang belum tersinkronkan.
 */
export function computeRemainingPortions({
    product,
    recipes = null,
    ingredientStocks = null,
    pendingOrders = [],
    cart = [],
    stockMode = 'block',
}) {
    if (stockMode !== 'block') {
        return null;
    }

    const productRecipe = recipes && typeof recipes === 'object' ? recipes[product.id] : null;

    if (Array.isArray(productRecipe) && productRecipe.length > 0 && ingredientStocks && typeof ingredientStocks === 'object') {
        const usedIngredients = {};

        const consumeProduct = (productId, qty) => {
            const lines = recipes[productId];
            if (!Array.isArray(lines)) return;
            for (const line of lines) {
                const ingId = String(line.ingredientId);
                usedIngredients[ingId] = (usedIngredients[ingId] || 0) + Number(line.qty || 0) * Number(qty || 0);
            }
        };

        for (const order of pendingOrders) {
            for (const item of order.items || []) {
                consumeProduct(item.product_id, item.qty);
            }
        }

        for (const item of cart) {
            consumeProduct(item.productId, item.qty);
        }

        let portions = null;
        for (const line of productRecipe) {
            const need = Number(line.qty || 0);
            if (need <= 0) continue;
            const ingId = String(line.ingredientId);
            const available = Math.max(0, Number(ingredientStocks[ingId] ?? 0) - (usedIngredients[ingId] || 0));
            const canMake = Math.floor(available / need);
            if (portions === null || canMake < portions) {
                portions = canMake;
            }
        }

        return portions;
    }

    if (product.portions === null || product.portions === undefined) {
        return null;
    }

    const pendingQty = pendingOrders.reduce(
        (sum, order) => sum + (order.items || []).filter((it) => Number(it.product_id) === Number(product.id)).reduce((s, it) => s + Number(it.qty || 0), 0),
        0
    );
    const cartQty = cart.find((item) => Number(item.productId) === Number(product.id))?.qty ?? 0;

    return Math.max(0, Number(product.portions) - pendingQty - cartQty);
}

async function fetchWithTimeout(url, options = {}, timeoutMs = 12000) {
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    const timer = controller ? setTimeout(() => controller.abort(), timeoutMs) : null;

    try {
        return await fetch(url, {
            ...options,
            ...(controller ? { signal: controller.signal } : {}),
        });
    } finally {
        if (timer) clearTimeout(timer);
    }
}

async function postJsonWithCsrfRetry(url, body, refreshUrl) {
    const send = () => {
        const xsrf = getXsrfToken();
        return fetchWithTimeout(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
            },
            body: JSON.stringify(body),
        });
    };

    let response = await send();

    if (response.status === 419 && refreshUrl) {
        const refreshRes = await fetchWithTimeout(refreshUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'text/html' },
        });
        if (refreshRes.ok && !refreshRes.url.includes('/pos/login')) {
            response = await send();
        }
    }

    return response;
}

export function warmPosMedia(urls = []) {
    if (typeof navigator === 'undefined' || !navigator.serviceWorker?.controller) {
        return;
    }

    const filtered = Array.from(new Set(urls.filter((u) => typeof u === 'string' && u.length > 0)));
    if (filtered.length === 0) return;

    navigator.serviceWorker.controller.postMessage({
        type: 'WARM_POS_URLS',
        urls: filtered,
    });
}

export function clearSwPosShell() {
    if (typeof navigator === 'undefined' || !navigator.serviceWorker?.controller) {
        return;
    }

    navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_POS_SHELL' });
}

export function markOfflineStarted(timestampIso = null) {
    try {
        if (!localStorage.getItem(OFFLINE_STARTED_AT_KEY)) {
            localStorage.setItem(OFFLINE_STARTED_AT_KEY, timestampIso || new Date().toISOString());
        }
    } catch {
        /* abaikan bila localStorage diblokir */
    }
}

export function getOfflineStartedAt() {
    try {
        return localStorage.getItem(OFFLINE_STARTED_AT_KEY) || null;
    } catch {
        return null;
    }
}

export function clearOfflineStartedAt() {
    try {
        localStorage.removeItem(OFFLINE_STARTED_AT_KEY);
    } catch {
        /* abaikan */
    }
}

export function collectPosClientInfo() {
    const nav = typeof navigator !== 'undefined' ? navigator : {};
    const win = typeof window !== 'undefined' ? window : {};

    return {
        online: typeof nav.onLine === 'boolean' ? nav.onLine : null,
        isAndroidPos: typeof win.PosAndroidPrinter?.printBase64 === 'function',
        swControlled: Boolean(nav.serviceWorker?.controller),
        userAgent: typeof nav.userAgent === 'string' ? nav.userAgent.slice(0, 250) : null,
        platform: typeof nav.platform === 'string' ? nav.platform.slice(0, 80) : null,
        screen: win.screen ? { width: win.screen.width, height: win.screen.height } : null,
    };
}

export async function reportConnectivityEvent({ event = 'back_online', url, refreshUrl = '/pos', pendingCount = 0, startedAt = null }) {
    if (!url) return false;
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return false;

    try {
        const res = await postJsonWithCsrfRetry(
            url,
            {
                event,
                started_at: startedAt ?? getOfflineStartedAt(),
                pending_count: Number(pendingCount || 0),
                client_info: collectPosClientInfo(),
            },
            refreshUrl
        );

        if (res.ok && event === 'back_online') {
            clearOfflineStartedAt();
        }

        return res.ok;
    } catch {
        return false;
    }
}

export async function syncOfflineOrders({ outletId, syncUrl, printSkipUrl = null, refreshUrl = '/pos' }) {
    if (activeSyncPromise) {
        return activeSyncPromise;
    }

    activeSyncPromise = (async () => {
        const orders = await getPendingOrders(outletId);
        const printSkips = await getPendingPrintSkips(outletId);

        if (orders.length === 0 && printSkips.length === 0) {
            return {
                ok: true,
                syncedCount: 0,
                duplicateCount: 0,
                failedCount: 0,
                warnings: [],
                authRequired: false,
                offline: false,
            };
        }

        if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            return {
                ok: false,
                syncedCount: 0,
                duplicateCount: 0,
                failedCount: 0,
                warnings: [],
                authRequired: false,
                offline: true,
            };
        }

        let syncedCount = 0;
        let duplicateCount = 0;
        let failedCount = 0;
        const warnings = [];
        let maxQueueNoToday = null;
        let queueCount = null;

        try {
            const offlineStartedAt = getOfflineStartedAt() || orders[0]?.createdAt || null;
            const clientInfo = collectPosClientInfo();

            for (let i = 0; i < orders.length; i += 25) {
                const chunk = orders.slice(i, i + 25);
                const payload = {
                    offline_started_at: offlineStartedAt,
                    remaining_pending_count: Math.max(0, orders.length - i - chunk.length),
                    client_info: clientInfo,
                    orders: chunk.map((order) => ({
                        idempotency_key: order.idempotencyKey,
                        client_invoice_no: order.clientInvoiceNo,
                        local_queue_no: order.localQueueNo,
                        created_at: order.createdAt,
                        items: (order.items || []).map((it) => ({
                            product_id: Number(it.product_id),
                            qty: Number(it.qty),
                        })),
                        payment_method: order.paymentMethod,
                        payment_detail: order.paymentDetail ?? null,
                        tunai_dibayar: order.paymentMethod === 'tunai' ? Number(order.tunaiDibayar ?? 0) : null,
                        coupon_code: order.paymentMethod === 'kupon' ? order.couponCode : null,
                    })),
                };

                const response = await postJsonWithCsrfRetry(syncUrl, payload, refreshUrl);

                if (response.status === 401 || response.status === 419 || (response.redirected && response.url.includes('/pos/login'))) {
                    return {
                        ok: false,
                        syncedCount,
                        duplicateCount,
                        failedCount,
                        warnings,
                        authRequired: true,
                        offline: false,
                    };
                }

                if (response.status >= 500) {
                    return {
                        ok: false,
                        syncedCount,
                        duplicateCount,
                        failedCount,
                        warnings,
                        authRequired: false,
                        offline: true,
                    };
                }

                if (!response.ok) {
                    const errData = await response.json().catch(() => ({}));
                    return {
                        ok: false,
                        syncedCount,
                        duplicateCount,
                        failedCount,
                        warnings,
                        authRequired: false,
                        offline: false,
                        error: errData?.message || 'Sinkronisasi transaksi offline ditolak server.',
                    };
                }

                const data = await response.json();
                if (typeof data.maxQueueNoToday === 'number') {
                    maxQueueNoToday = data.maxQueueNoToday;
                }
                if (typeof data.queueCount === 'number') {
                    queueCount = data.queueCount;
                }

                const resultByKey = new Map((data.results || []).map((res) => [res.idempotency_key, res]));

                for (const order of chunk) {
                    const res = resultByKey.get(order.idempotencyKey);
                    if (!res) continue;

                    if (res.status === 'synced' || res.status === 'duplicate') {
                        await removeOfflineOrder(order.idempotencyKey);
                        if (res.status === 'synced') syncedCount += 1;
                        if (res.status === 'duplicate') duplicateCount += 1;
                        if (Array.isArray(res.warnings) && res.warnings.length > 0) {
                            warnings.push(...res.warnings);
                        }
                    } else {
                        failedCount += 1;
                        await updateOfflineOrder({
                            ...order,
                            status: 'failed',
                            attempts: Number(order.attempts || 0) + 1,
                            lastError: res.error || 'Gagal disinkronkan.',
                        });
                    }
                }
            }

            if (printSkipUrl && printSkips.length > 0) {
                for (const skip of printSkips) {
                    const res = await postJsonWithCsrfRetry(
                        printSkipUrl,
                        { invoice_no: skip.invoice_no, reason: skip.reason },
                        refreshUrl
                    );
                    if (res.ok || res.status === 422) {
                        await removeOfflinePrintSkip(skip.id);
                    }
                }
            }

            if (failedCount === 0) {
                clearOfflineStartedAt();
            }

            return {
                ok: failedCount === 0,
                syncedCount,
                duplicateCount,
                failedCount,
                warnings,
                maxQueueNoToday,
                queueCount,
                authRequired: false,
                offline: false,
            };
        } catch {
            return {
                ok: false,
                syncedCount,
                duplicateCount,
                failedCount,
                warnings,
                authRequired: false,
                offline: true,
            };
        }
    })().finally(() => {
        activeSyncPromise = null;
    });

    return activeSyncPromise;
}
