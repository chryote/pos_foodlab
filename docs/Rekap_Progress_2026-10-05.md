# Rekap Progress 5-6 Oktober 2026 (deploy server demo, git, perbaikan POS)

Baca bersama `docs/CATATAN-TEKNIS.md` ("Git & deploy") dan `CHANGELOG.md` (entri teknis per perubahan).

## 1. Server demo (Hostinger, akun mirafrastudios)
- URL: https://blue-sardine-285717.hostingersite.com (domain sementara). `APP_ENV=staging`, `APP_DEBUG=false`, `REVIEW_OPEN_LOGIN` dan `REVIEW_DEMO_FACE_BYPASS` aktif, noindex (header + robots.txt + meta); blok Basic Auth ada di `.htaccess` tetapi dikomentari (keputusan: tidak dipasang selama review).
- Tata letak: kode di `~/cbms`, `public/` disalin ke `public_html` dengan `index.php` kustom; DB `u438007335_cbms` (MariaDB 11.8); cron `schedule:run` tiap menit (via API Hostinger).
- Data: transaksi dikosongkan atas permintaan klien (`php artisan data:kosongkan-transaksi --force --naikkan-stok-ke-par`); master, konfigurasi, dan stok (saldo + lot) dipertahankan. **Server kini tempat klien bekerja: JANGAN reset dengan impor dump.** Klien sudah memasukkan data uji sendiri (jangan dihapus).
- Arsip dump (di luar git): lokal `_backups/server_demo_dataset_20261005.sql.gz` (dataset demo penuh) dan `_backups/server_post_wipe_20261005.sql.gz`; di server `~/demo_dataset_*`, `~/pre_wipe_*`, `~/post_wipe_*`.
- Seeder dari DB kosong RUSAK (`PilotOutletSeeder` membuat PT Penjualan tanpa `type` dan peran tak masuk `user_company_roles`); data server berasal dari dump DB lokal, tanpa data wajah (`spv1` tidak bisa login di server; pakai `tes.spv` / kasir `w2.*`).

## 2. Git dan deploy
- Repo privat `hajarsabrani/cbms-erp-kopi-booth`, branch `main`, PR #1-#7 sudah di-merge. Tag `review-20261005` (baseline) dan `deployed-*` (tiap deploy; terakhir `deployed-20261006-060021`).
- Alur: diskusi -> cabang `fitur/...` -> tes penuh (478) + cek browser lokal -> PR + merge -> `cd deploy && node deploy.cjs` (dry-run) -> persetujuan user -> `node deploy.cjs --run` (`--migrate` bila ada migrasi; backup + rollback otomatis; `--rollback <waktu>`).

## 3. Yang selesai dan live
1. Foto privat lewat `/foto?p=...&signature=...` (CDN Hostinger membuang query string URL `.jpg`).
2. Lencana angka antrian di tombol Antrian (hanya `diproses`, hilang di 0).
3. Tombol "Yang Baru" (kiri bawah layar kasir) + tombol "Tunjukkan" (sorotan letak perubahan). Data: `config/changelog.php`; aturan: fitur dan perbaikan atas laporan klien wajib punya entri, bahasa klien.
4. Perintah `data:kosongkan-transaksi`.
5. Pratinjau struk di layar (`POS_PRINTER_DEFAULT=preview`, Transaksi Baru langsung aktif); pilihan printer lama direset sekali (`SETTINGS_VERSION=2`).
6. Dialog pembayaran muat di layar pendek (varian `short:`/`tiny:`, footer menempel).
7. Pengujian cabang di server: QC Gagal/Kemas Ulang, Tolak Paket, Lapor Kendala, kelebihan dan kekurangan penerimaan, tagihan selisih, Retur Barang Rusak (lokal).

## 4. Masih terbuka
- Uji: Musnahkan (BA Pemusnahan), Retur Kelebihan Stok, Retur Kredit.
- Perbaiki seeder dari DB kosong (syarat deploy produksi baru).
- Putuskan hosting dan domain produksi (demo = staging permanen; produksi = deploy baru dari tag rilis, `APP_ENV=production`, hapus flag `REVIEW_*`, `data:kosongkan-transaksi --termasuk-stok`, enroll wajah).
- Model printer klien: Web Bluetooth hanya BLE (bukan Classic/SPP); alternatif USB OTG atau RawBT. Bahas saat bertemu klien; go-live set `POS_PRINTER_DEFAULT`.
- Rotasi token API Hostinger (sempat tertempel di chat).
- Pertanyaan klien lama: lihat `docs/Asumsi_Sementara.md`.

## 5. Catatan kerja
- Backup DB lokal sebelum uji browser yang membuat data, pulihkan sesudahnya (cek dump tidak berisi data uji).
- Ukur dialog di tinggi layar 540-720 px; waspadai nilai bawaan yang ikut tersimpan ke localStorage.
- Skrip Playwright/ssh2 ada di scratchpad sesi (tidak di repo); tulis ulang bila perlu (Windows: path lokal pakai `pwd -W`, SFTP remote relatif dari home).
