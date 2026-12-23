<?php

/**
 * Daftar perubahan yang dibaca KLIEN lewat tombol "Yang Baru" (kiri bawah layar kasir). Bahasa sederhana, tanpa istilah
 * teknis: apa yang berubah dan apa dampaknya bagi pengguna. Catatan teknis untuk developer ada di CHANGELOG.md.
 *
 * Yang dimasukkan (disepakati 2026-10-05): (1) FITUR baru dan perubahan perilaku yang terlihat pengguna; (2) PERBAIKAN atas
 * laporan/keluhan klien sendiri. TIDAK dimasukkan: perbaikan teknis internal, langkah operasional (mis. reset pengaturan
 * perangkat, pengosongan data), dan hal yang sudah tercakup entri lain; semua itu cukup di CHANGELOG.md.
 *
 * Tambahkan entri BARU DI ATAS. Kunci (`key`) unik dan tidak diubah lagi.
 *  - tanggal : YYYY-MM-DD (entri 7 hari terakhir diberi chip "Baru")
 *  - modul   : daftar modul tujuan; saat ini hanya 'pos' (siap diperluas ke modul panel)
 *  - jenis   : fitur | perbaikan | perubahan
 *  - sorot   : (opsional, WAJIB bila perubahan punya tempat fisik di layar) tombol "Tunjukkan" di panel membuka
 *              `halaman` (nama rute) lalu menyorot elemen ber-atribut data-sorot="<target>" dengan gelembung `catatan`.
 *              Sorot elemen yang SELALU tampil (mis. tombolnya), bukan yang kadang hilang (mis. angka di dalamnya).
 *
 * Dijaga `ChangelogTest` (kunci unik, tanggal sah, jenis & modul dikenal, rute `sorot.halaman` ada, penanda
 * data-sorot ada di kode).
 */
return [
    [
        'key' => '2026-12-23-konfirmasi-setoran-admin',
        'tanggal' => '2026-12-23',
        'modul' => ['pos'],
        'jenis' => 'perubahan',
        'judul' => 'Setoran shift langsung ke Admin Pusat',
        'isi' => 'Setelah tutup shift, setoran kas kini langsung masuk ke dasbor Admin Pusat untuk dikonfirmasi tanpa perantara SPV Regional.',
    ],
    [
        'key' => '2026-12-23-absen-pulang-pos',
        'tanggal' => '2026-12-23',
        'modul' => ['pos'],
        'jenis' => 'fitur',
        'judul' => 'Absen pulang (check-out) dari layar kasir',
        'isi' => 'Kasir yang sudah check-in kini dapat mencatat absen pulang (check-out) lewat tombol Absensi atau tombol Absen Pulang di halaman Tutup Shift hanya dengan mengambil foto kamera, lalu admin dapat meninjau foto masuk dan pulang di menu Absensi.',
        'sorot' => [
            'halaman' => 'pos.home',
            'target' => 'tombol-absensi',
            'catatan' => 'Ketuk tombol ini untuk check-in karyawan lain maupun check-out pulang dengan foto.',
        ],
    ],
    [
        'key' => '2026-12-23-modal-outlet-otomatis',
        'tanggal' => '2026-12-23',
        'modul' => ['pos'],
        'jenis' => 'perubahan',
        'judul' => 'Modal awal outlet cukup dicatat sekali',
        'isi' => 'Setelah modal awal outlet dicatat pertama kali, shift berikutnya langsung terbuka otomatis tanpa meminta input modal lagi. Saat tutup shift, kasir cukup mengisi modal yang ditinggal di laci untuk shift selanjutnya.',
        'sorot' => [
            'halaman' => 'pos.home',
            'target' => 'tombol-tutup-shift',
            'catatan' => 'Saat tutup shift, isi modal untuk shift berikutnya bersama kas fisik.',
        ],
    ],
    [
        'key' => '2026-12-19-penghitung-hujan',
        'tanggal' => '2026-12-19',
        'modul' => ['pos'],
        'jenis' => 'fitur',
        'judul' => 'Penghitung Hujan dan ringkasan harian di outlet',
        'isi' => 'Menu Cuaca kini mencatat periode hujan per hari (jam mulai hingga selesai) beserta total durasi hujan harian. Jika kasir lupa menekan "Hujan Berhenti", periode hujan otomatis ditutup pada pukul 22.00 WIB.',
        'sorot' => [
            'halaman' => 'pos.home',
            'target' => 'tombol-cuaca',
            'catatan' => 'Ketuk tombol ini untuk membuka Penghitung Hujan dan melihat ringkasan hujan per hari.',
        ],
    ],
    [
        'key' => '2026-12-19-menu-stok-masuk',
        'tanggal' => '2026-12-19',
        'modul' => ['pos'],
        'jenis' => 'fitur',
        'judul' => 'Menu "Stok Masuk" di layar kasir',
        'isi' => 'Saat ada stok baru datang ke outlet, kasir kini bisa langsung mencatatnya lewat tombol "Stok Masuk" di bagian atas layar. Stok outlet langsung bertambah, termasuk tanggal kedaluwarsa untuk bahan yang memerlukannya.',
        'sorot' => [
            'halaman' => 'pos.home',
            'target' => 'tombol-stok-masuk',
            'catatan' => 'Ketuk tombol ini untuk mencatat stok baru yang masuk ke outlet.',
        ],
    ],
    [
        'key' => '2026-10-05-dialog-bayar-layar-pendek',
        'tanggal' => '2026-10-05',
        'modul' => ['pos'],
        'jenis' => 'perbaikan',
        'judul' => 'Layar pembayaran tidak lagi terpotong di layar pendek',
        'isi' => 'Di tablet atau laptop berlayar pendek, layar pembayaran dulu terpotong di atas dan bawah sehingga tombol "Selesaikan Pembayaran" tidak terlihat. Kini isinya bisa digeser, tombol "Selesaikan Pembayaran" selalu terlihat di bawah, dan di layar yang sangat pendek tampilannya dibagi dua kolom (ringkasan di kiri, tombol angka di kanan).',
    ],
    [
        'key' => '2026-10-05-pratinjau-struk',
        'tanggal' => '2026-10-05',
        'modul' => ['pos'],
        'jenis' => 'fitur',
        'judul' => 'Struk tampil di layar selama printer belum terhubung',
        'isi' => 'Selama printer belum terhubung, setelah pembayaran muncul tombol "Lihat Struk" yang menampilkan struk persis seperti hasil printer thermal. Tombol "Transaksi Baru" langsung aktif, jadi transaksi berikutnya tidak tertahan. Setelah printer terpasang, jenisnya dipilih di Pengaturan Printer.',
        'sorot' => [
            'halaman' => 'pos.home',
            'target' => 'menu-lainnya',
            'catatan' => 'Pengaturan Printer ada di menu ini. Di sana Anda bisa memilih Pratinjau di layar, Bluetooth, USB, atau dialog cetak, dan melihat contoh struk.',
        ],
    ],
    [
        'key' => '2026-10-05-tombol-tunjukkan',
        'tanggal' => '2026-10-05',
        'modul' => ['pos'],
        'jenis' => 'fitur',
        'judul' => 'Tombol "Tunjukkan" di daftar perubahan',
        'isi' => 'Setiap perubahan yang punya tempat di layar kini punya tombol "Tunjukkan". Ketuk untuk membuka halaman yang dimaksud dan menyorot bagian yang berubah, lengkap dengan penjelasan singkat.',
    ],
    [
        'key' => '2026-10-05-tombol-yang-baru',
        'tanggal' => '2026-10-05',
        'modul' => ['pos'],
        'jenis' => 'fitur',
        'judul' => 'Tombol "Yang Baru" untuk melihat daftar perubahan',
        'isi' => 'Di kiri bawah layar kasir kini ada tombol "Yang Baru". Ketuk untuk membaca daftar perubahan aplikasi, yang terbaru di atas. Perubahan dalam 7 hari terakhir diberi tanda "Baru".',
        'sorot' => [
            'halaman' => 'pos.home',
            'target' => 'tombol-yang-baru',
            'catatan' => 'Tombol ini ada di kiri bawah setiap halaman kerja kasir. Ketuk kapan saja untuk membaca daftar perubahan.',
        ],
    ],
    [
        'key' => '2026-10-05-angka-antrian',
        'tanggal' => '2026-10-05',
        'modul' => ['pos'],
        'jenis' => 'fitur',
        'judul' => 'Angka antrian di tombol Antrian',
        'isi' => 'Tombol Antrian kini menampilkan angka pesanan yang sedang dibuat (belum ditandai siap). Angka bertambah saat ada pesanan baru, berkurang saat pesanan ditandai siap, dan hilang kalau tidak ada antrian.',
        'sorot' => [
            'halaman' => 'pos.home',
            'target' => 'tombol-antrian',
            'catatan' => 'Angka biru muncul di pojok kanan atas tombol Antrian saat ada pesanan yang sedang dibuat. Kalau tidak ada antrian, angkanya tidak tampil.',
        ],
    ],
];
