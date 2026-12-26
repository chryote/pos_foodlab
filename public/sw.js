// Service worker POS Kopi Booth — cache aset statis, shell /pos, dan media
// (foto menu, header struk, QRIS) agar aplikasi POS tetap bisa dibuka dan
// melayani transaksi saat koneksi internet terputus.

const STATIC_CACHE = 'pos-static-v3';
const MEDIA_CACHE = 'pos-media-v1';
const SHELL_CACHE = 'pos-shell-v1';
const ACTIVE_CACHES = [STATIC_CACHE, MEDIA_CACHE, SHELL_CACHE];

const STATIC_PATH_PREFIXES = ['/build/', '/icons/', '/models/', '/fonts/'];

function isStaticAsset(url) {
    return STATIC_PATH_PREFIXES.some((prefix) => url.pathname.startsWith(prefix));
}

function isPosShellNavigation(request, url) {
    if (request.mode !== 'navigate') {
        return false;
    }

    return url.pathname === '/pos' || url.pathname === '/pos/';
}

function isPosMediaAsset(url) {
    return url.pathname === '/foto';
}

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => !ACTIVE_CACHES.includes(k)).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('message', (event) => {
    const data = event.data;
    if (!data || typeof data !== 'object') {
        return;
    }

    if (data.type === 'CLEAR_POS_SHELL') {
        event.waitUntil(caches.delete(SHELL_CACHE));
        return;
    }

    if (data.type === 'WARM_POS_URLS' && Array.isArray(data.urls)) {
        event.waitUntil(
            caches.open(MEDIA_CACHE).then(async (cache) => {
                for (const rawUrl of data.urls) {
                    if (typeof rawUrl !== 'string' || !rawUrl) continue;
                    try {
                        const url = new URL(rawUrl, self.location.origin);
                        if (url.origin !== self.location.origin) continue;
                        const existing = await cache.match(url.href);
                        if (existing) continue;
                        const res = await fetch(url.href, { credentials: 'same-origin' });
                        if (res.ok) {
                            await cache.put(url.href, res.clone());
                        }
                    } catch {
                        // Abaikan URL media yang gagal di-prefetch
                    }
                }
            })
        );
    }
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (isStaticAsset(url)) {
        // Cache-first — aset statis di-fingerprint (hash) oleh Vite.
        event.respondWith(
            caches.open(STATIC_CACHE).then(async (cache) => {
                const cached = await cache.match(request);
                if (cached) return cached;

                const response = await fetch(request);
                if (response.ok) cache.put(request, response.clone());
                return response;
            })
        );
        return;
    }

    if (isPosMediaAsset(url)) {
        // Cache-first untuk foto produk, logo struk, dan QRIS (/foto bertanda tangan).
        event.respondWith(
            caches.open(MEDIA_CACHE).then(async (cache) => {
                const cached = await cache.match(request);
                if (cached) return cached;

                const response = await fetch(request);
                if (response.ok) cache.put(request, response.clone());
                return response;
            })
        );
        return;
    }

    if (isPosShellNavigation(request, url)) {
        // Network-first untuk halaman kasir /pos; fallback ke shell tersimpan saat offline.
        event.respondWith(
            fetch(request)
                .then(async (response) => {
                    try {
                        const finalPath = new URL(response.url || request.url).pathname;
                        if (response.ok && !response.redirected && (finalPath === '/pos' || finalPath === '/pos/')) {
                            const cache = await caches.open(SHELL_CACHE);
                            await cache.put('/pos', response.clone());
                        }
                    } catch {
                        // Abaikan kegagalan penyimpanan cache shell
                    }
                    return response;
                })
                .catch(async () => {
                    const cache = await caches.open(SHELL_CACHE);
                    return (await cache.match('/pos')) || (await caches.match(request));
                })
        );
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() => caches.match(request))
        );
    }
});
