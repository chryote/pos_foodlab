<?php

return [
    /*
     * Bypass verifikasi wajah untuk role non-Filament yang tidak butuh
     * absensi selama masa review klien (SPV Regional/Produksi/Packing/
     * Pengiriman via halaman ringkasan ERP di `/`) — Kasir POS TETAP wajib
     * verifikasi wajah sungguhan (fitur nyata yang memang mau didemokan,
     * klien diarahkan enroll wajahnya sendiri lewat /pos/dev/enroll-face).
     *
     * WAJIB di-set false lagi (atau dihapus dari .env) sebelum go-live
     * produksi — ini murni kemudahan sementara untuk masa review klien,
     * bukan keputusan arsitektur permanen (beda dari bypass admin_pusat/
     * manajer_holding/owner di Staff\AuthController yang memang permanen).
     */
    'demo_face_bypass' => env('REVIEW_DEMO_FACE_BYPASS', false),

    /*
     * Akun UJI (dibuat `php artisan review:test-accounts`) yang melewati verifikasi wajah
     * — termasuk KASIR dan SPV Regional di panel — supaya fitur bisa diuji tanpa kamera.
     * Hanya berlaku saat `demo_face_bypass` menyala dan bukan production (lihat
     * App\Support\ReviewBypass). Hapus akunnya (atau matikan flag) sebelum go-live.
     */
    /*
     * @deprecated Device-provisioning telah dihentikan; halaman login (/staff/login, /pos/login) dan panel /admin
     * selalu dapat diakses langsung dengan kredensial tanpa token perangkat.
     */
    'open_login' => env('REVIEW_OPEN_LOGIN', false),

    'face_bypass_usernames' => ['tes.spv'],

    // Awalan username yang juga melewati wajah: kasir demo Wilayah 2 (`w2.kasir41`, dst.; lihat config/demo_outlets.php).
    'face_bypass_prefixes' => ['w2.'],
];
