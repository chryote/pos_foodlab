// Service worker POS Kopi Booth — cuma untuk installability + caching aset
// statis (JS/CSS/font/model wajah). Sesuai Keputusan Arsitektur Dokumen 2
// Bagian 2: sistem online-only, BUKAN untuk antrian transaksi offline.

const CACHE_VERSION = 'pos-static-v2';

const STATIC_PATH_PREFIXES = ['/build/', '/icons/', '/models/', '/fonts/'];

function isStaticAsset(url) {
    return STATIC_PATH_PREFIXES.some((prefix) => url.pathname.startsWith(prefix));
}

self.addEventListener('install', (event) => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE_VERSION).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Cuma tangani GET same-origin — jangan sentuh POST/PUT/dst (form submit,
    // XHR Inertia) supaya tidak mengganggu alur transaksi online-only.
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (isStaticAsset(url)) {
        // Cache-first — aset statis di-fingerprint (hash) oleh Vite, jadi aman
        // di-cache agresif; build baru otomatis dapat nama file baru.
        event.respondWith(
            caches.open(CACHE_VERSION).then(async (cache) => {
                const cached = await cache.match(request);
                if (cached) return cached;

                const response = await fetch(request);
                if (response.ok) cache.put(request, response.clone());
                return response;
            })
        );
        return;
    }

    if (request.mode === 'navigate') {
        // Network-first untuk halaman — selalu utamakan data terbaru (online-only),
        // fallback ke cache cuma sebagai jaring pengaman kalau benar-benar offline.
        event.respondWith(
            fetch(request).catch(() => caches.match(request))
        );
    }
});
