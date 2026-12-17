import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { route } from 'ziggy-js';
import { Toaster } from '@/components/ui/sonner';
import FlashToast from '@/Components/FlashToast';

window.route = route;

createInertiaApp({
    // Lazy (bukan `eager: true`) supaya Vite men-split tiap halaman jadi chunk
    // sendiri — sebelumnya semua halaman (termasuk face-api.js/TensorFlow.js
    // yang cuma dipakai Login) digabung jadi satu bundle ~1.2MB yang ikut
    // ke-load bahkan waktu buka Transaksi/Antrian/Dashboard.
    resolve: (name) =>
        resolvePageComponent(`./Pages/${name}.jsx`, import.meta.glob('./Pages/**/*.jsx')),
    setup({ el, App, props }) {
        // `children` di sini adalah render-function bawaan Inertia yang dieksekusi
        // DI DALAM PageContext.Provider miliknya — bukan sibling seperti tadinya.
        // FlashToast pakai usePage(), yang cuma valid di dalam context itu; kalau
        // dirender sebagai sibling dari <App>, usePage() selalu throw dan bikin
        // seluruh halaman blank putih (persis bug yang barusan dilaporkan).
        createRoot(el).render(
            <App
                {...props}
                children={({ Component, props: pageProps, key }) => (
                    <>
                        <Component key={key} {...pageProps} />
                        {/* bottom-left — aman dari tombol "Bayar" (kanan-bawah) & nav header
                            (atas) di semua halaman, tidak tergantung lebar layar seperti
                            top-center yang bisa ketutupan kalau nav header wrap 2 baris di
                            tablet sempit. richColors bikin toast lebih ke-notice (background
                            berwarna sesuai jenis) untuk mengkompensasi posisi pojok yang
                            kurang "kena mata" dibanding tengah-atas. */}
                        <Toaster position="bottom-left" richColors />
                        <FlashToast />
                    </>
                )}
            />
        );
    },
});

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {
            // Diamkan — kegagalan registrasi SW tidak boleh menghentikan aplikasi
            // (online-only, SW cuma untuk installability & cache aset statis).
        });
    });
}
