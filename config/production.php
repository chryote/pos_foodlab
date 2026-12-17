<?php

/**
 * Pengaturan produksi PT Produksi (Fase 3, 2026-10-03).
 */
return [
    // Saran "Produksi Stok": target harian × jumlah hari ini dikurangi stok layak kemas saat ini.
    'stock_days' => (int) env('PRODUCTION_STOCK_DAYS', 3),
];
