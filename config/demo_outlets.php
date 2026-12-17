<?php

/**
 * Outlet DEMO / review klien: 6 outlet dalam 2 wilayah (satu wilayah = satu kecamatan), nama memakai kelurahan/desa
 * di Yogyakarta (rencana lokasi klien). Dipakai `App\Support\DemoOutlets` (membuat/mengganti nama outlet, akun, perangkat)
 * dan halaman Ringkasan Modul. Alamat hanya sampai kelurahan/kecamatan — alamat lengkap diganti saat lokasi pasti.
 *
 *  - Wilayah 1: aturan sebenarnya (verifikasi wajah wajib untuk kasir & SPV Regional).
 *  - Wilayah 2: mode demo — kasir `w2.*` dan SPV `tes.spv` melewati wajah (lihat config/review.php).
 *
 * `days` = lama riwayat data demo (hari terakhir sebelum akhir simulasi); `null` = seluruh 60 hari.
 */
return [
    'outlets' => [
        ['name' => 'Kotabaru', 'address' => 'Kel. Kotabaru, Kec. Gondokusuman, Kota Yogyakarta', 'code' => 'K', 'mult' => 1.0, 'region' => 1, 'days' => null],
        ['name' => 'Terban', 'address' => 'Kel. Terban, Kec. Gondokusuman, Kota Yogyakarta', 'code' => 'T', 'mult' => 1.25, 'region' => 1, 'days' => null],
        ['name' => 'Demangan', 'address' => 'Kel. Demangan, Kec. Gondokusuman, Kota Yogyakarta', 'code' => 'D', 'mult' => 0.8, 'region' => 1, 'days' => null],
        ['name' => 'Caturtunggal', 'address' => 'Desa Caturtunggal, Kec. Depok, Kab. Sleman', 'code' => 'C', 'mult' => 1.1, 'region' => 2, 'days' => 14],
        ['name' => 'Condongcatur', 'address' => 'Desa Condongcatur, Kec. Depok, Kab. Sleman', 'code' => 'N', 'mult' => 0.9, 'region' => 2, 'days' => 14],
        ['name' => 'Maguwoharjo', 'address' => 'Desa Maguwoharjo, Kec. Depok, Kab. Sleman', 'code' => 'G', 'mult' => 1.0, 'region' => 2, 'days' => 14],
    ],

    'regions' => [
        1 => ['title' => 'Wilayah 1 — Kec. Gondokusuman', 'subtitle' => 'Aturan sebenarnya: kasir dan SPV Regional wajib verifikasi wajah.', 'spv' => 'spv1', 'face' => true],
        2 => ['title' => 'Wilayah 2 — Kec. Depok (Sleman)', 'subtitle' => 'Mode demo: langsung masuk tanpa verifikasi wajah (khusus masa review).', 'spv' => 'tes.spv', 'face' => false],
    ],

    // Nama kasir untuk outlet yang dibuat otomatis (indeks outlet 3..5 → 3 kasir).
    'kasir_names' => [
        3 => ['Ayu Lestari', 'Bagas Wicaksono', 'Citra Maharani'],
        4 => ['Dwi Hartanto', 'Endah Pramesti', 'Farhan Nugroho'],
        5 => ['Galih Setiawan', 'Hesti Rahayu', 'Ilham Prakoso'],
    ],
];
