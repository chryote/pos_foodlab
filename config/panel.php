<?php

/**
 * Pengaturan keamanan panel back-office (/admin). Aplikasi kasir (POS) TIDAK
 * ikut — sesinya sengaja panjang karena kasir bekerja seharian di tablet.
 */
return [
    // Menit tanpa aktivitas pengguna sebelum sesi panel berakhir otomatis.
    'idle_minutes' => (int) env('PANEL_IDLE_MINUTES', 60),

    // Banner "Mode Review" di atas panel (masa review klien). Matikan sebelum go-live.
    // Default MATI (2026-10-02, atas permintaan: banner membuat dasbor turun, tombol "Beri Masukan" di header sudah cukup).
    'review_banner' => (bool) env('REVIEW_BANNER', false),
];
