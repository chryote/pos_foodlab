<?php

/**
 * Konsep Kas & Pengeluaran Outlet (disetujui klien 2026-10-02, lihat
 * docs/Konsep_Kas_dan_Pengeluaran_v1.md).
 *
 * Batas bisa diubah lewat .env tanpa mengubah kode.
 */
return [
    // Pengeluaran per transaksi di atas ini TIDAK lewat laci — diajukan ke pusat.
    'expense_limit_per_transaction' => (int) env('KAS_EXPENSE_LIMIT_PER_TRANSACTION', 100000),

    // Total pengeluaran dari laci dalam 1 shift.
    'expense_limit_per_shift' => (int) env('KAS_EXPENSE_LIMIT_PER_SHIFT', 300000),

    // Semua kategori (untuk tampilan & laporan). 'es_batu' dan 'kemasan' adalah kategori lama: kini dibeli lewat "Belanja bahan".
    'expense_categories' => [
        'belanja_bahan' => 'Belanja bahan',
        'es_batu' => 'Es batu',
        'gas' => 'Gas / LPG',
        'kebersihan' => 'Kebersihan',
        'kemasan' => 'Kemasan (plastik, sedotan)',
        'transport' => 'Transport / parkir',
        'lainnya' => 'Lain-lain',
    ],

    // Kategori yang bisa dipilih kasir pada "Pengeluaran lain" (tanpa stok).
    'expense_categories_manual' => ['gas', 'kebersihan', 'transport', 'lainnya'],

    // Belanja bahan 1 bahan: harga per unit di atas (rasio x harga master) ditandai "perlu ditinjau" (tidak diblokir).
    'purchase_price_flag_ratio' => (float) env('KAS_PURCHASE_PRICE_FLAG_RATIO', 1.5),
];
