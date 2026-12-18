# CBMS (Coffee Booth Management System) — Paket Serah Terima Developer

**Tanggal paket:** 4 Desember 2026
**Sistem:** ERP + POS untuk bisnis kopi booth (multi-outlet, rantai pasok Produksi → Packing → Pengiriman → Outlet, kas, gaji, laporan).
**Tujuan paket:** memberi developer penerus semua yang dibutuhkan untuk **menjalankan dan melanjutkan pengembangan di server/komputer sendiri**. Tidak ada kredensial, data klien, atau akses ke server kami di dalamnya.

> **Mulai dari `PANDUAN-INSTALASI-SERVER-BARU.md`** untuk memasang. Dokumen ini adalah gambaran, arsitektur, dan jebakan yang perlu diketahui. Detail tiap fitur ada di `CHANGELOG.md` dan `docs/CATATAN-TEKNIS.md` (di dalam kode sumber).

---

## 1. Isi paket

| Berkas | Isi |
|---|---|
| `PANDUAN-INSTALASI-SERVER-BARU.md` | Langkah memasang di server/hosting sendiri: kebutuhan, build, database, `.env`, cron, akun pertama. |
| `01-kode-sumber.zip` | Seluruh kode sumber (versi terakhir), **tanpa** `vendor/`, `node_modules/`, `.env`. Termasuk `tests/`, `docs/`, `resources/js` (React). |
| `03-repo-git.bundle` | Repo git lengkap (semua cabang, tag, riwayat). Pakai: `git clone 03-repo-git.bundle cbms` |
| `04-database-data-awal.sql.gz` | Database **siap pakai**: struktur + master data (PT, outlet, wilayah, 42 bahan, 20 menu + resep, target produksi, batas stok) + stok awal. **Tanpa** transaksi, data wajah, token perangkat, kredensial harian, log, dan password (semua password dinonaktifkan; lihat panduan langkah 7). |
| `05-database-struktur.sql.gz` | Hanya struktur tabel (kosong total). |
| `06-env.example` | Contoh `.env` dengan penjelasan tiap variabel. Nilai rahasia Anda buat sendiri. |
| `CHECKSUM.txt` | SHA-256 tiap berkas (`certutil -hashfile <berkas> SHA256`). |

Aplikasi tidak menyimpan berkas unggahan penting di dalam paket: foto bukti dibuat saat sistem dipakai (disk `storage/app/private` dan `public`).

## 2. Teknologi

- **Backend:** PHP 8.3, Laravel 13, Filament 4 (panel admin `/admin`), Livewire, DomPDF (PDF), OpenSpout (ekspor Excel/CSV).
- **Frontend POS/kasir:** React 19 + Inertia 3, Vite 8, Tailwind 4; `face-api.js` (verifikasi wajah, model di `public/models`), `jsqr` (pindai QR).
- **Database:** MySQL 8 / MariaDB 11. **Wajib MySQL/MariaDB** — migrasi memakai SQL khusus MySQL, sqlite tidak bisa.
- **Antrean/cache/sesi:** `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=file`.
- **Zona waktu:** Asia/Jakarta (`APP_TIMEZONE` dan `DB_TIMEZONE=+07:00`) — jangan diubah, batas "hari ini" dan antrean bergantung padanya.
- **Tes:** 495 test case terdeteksi (`php artisan test`); 51 file Feature dan 1 file Unit (saat ini masih tes contoh). Menggunakan DB MySQL terpisah `erpkopibooth_test` (lihat `phpunit.xml`). Jangan arahkan `RefreshDatabase` ke DB kerja.

## 3. Menjalankan di komputer developer (ringkas)

Versi lengkap dan versi server ada di `PANDUAN-INSTALASI-SERVER-BARU.md`.

1. PHP 8.3 + Composer + Node 22 + MySQL/MariaDB.
2. `git clone 03-repo-git.bundle cbms` (atau ekstrak `01-kode-sumber.zip`), `cd cbms`.
3. `composer install` dan `npm ci`.
4. Salin `06-env.example` menjadi `.env`, isi `DB_*`, lalu `php artisan key:generate`.
5. Buat database kosong, impor `04-database-data-awal.sql.gz` (atau `05-…struktur…` untuk kosong total).
   - ⚠️ Jangan mengandalkan `php artisan migrate --seed` pada DB kosong — seeder instalasi baru masih rusak (bagian 7 butir 1).
6. `npm run build`, lalu jalankan lewat Apache/Nginx lokal (di Windows `php artisan serve` single-thread dan aset paralel bisa gagal; catatan di `docs/CATATAN-TEKNIS.md` bagian "Perintah lokal").
7. Kamera (verifikasi wajah, QR) dan Web Bluetooth hanya jalan di **HTTPS atau localhost**.
8. Scheduler: lokal `php artisan schedule:work`; di server 1 baris cron (panduan langkah 8).

Alamat penting: `/` (Ringkasan Modul — kartu per peran/outlet), `/staff/login` (staf PT), `/pos/login` (kasir & SPV Regional), `/admin` (panel).

## 4. Arsitektur dan peran

- **Struktur bisnis:** Holding → Perusahaan Afiliasi (PT Produksi, PT Packing, PT Pengiriman, PT Penjualan) → Wilayah → Outlet. Data awal: 6 outlet dalam 2 wilayah.
- **Peran:** Owner, Manajer Holding, Admin Pusat, SPV Produksi, SPV Packing, SPV Pengiriman, SPV Regional, Kasir. Hak akses panel dibatasi per peran (`canView()` pada widget WAJIB diisi — default Filament menampilkan ke semua).
- **Alur rantai pasok:** PO outlet → persetujuan SPV Regional → Produksi (batch) → Packing (QC + foto) → Pengiriman → penerimaan kasir (invoice, persetujuan berdasarkan pengecualian) → tagihan selisih / retur.
- **Kunci arsitektur (jangan dilanggar):**
  - Perubahan stok gudang hanya lewat `WarehouseLotService` / `WarehouseStockService`; stok outlet lewat `OutletLotService`; retur lewat `ReturnRequestService`; invoice penerimaan lewat `DeliveryInvoiceService::settleStock`. Jangan ubah kolom stok langsung.
  - Kamus status: `App\Support\PoStatus`, `PackingStatus` (jangan tulis label status di tempat lain).
  - Dokumen PDF lewat satu pintu `App\Support\Documents` (Cetak = tab baru, Unduh = berkas).
  - Aksi penting dicatat lewat `ActivityLogger` (log append-only).
- **Perangkat:** POS/staf diakses hanya dari perangkat yang sudah "di-provision" (token perangkat di cookie). Selama masa review ada **login terbuka** (`REVIEW_OPEN_LOGIN=true`) yang melonggarkan ini.
- Penjelasan per fitur, keputusan desain, dan jebakan: `docs/CATATAN-TEKNIS.md` + `CHANGELOG.md` (urut terbaru di atas) + `docs/` (ERD, spesifikasi fungsional, matriks approval, konsep kas, asumsi sementara, runbook).

## 5. Catatan konfigurasi

- **`APP_ENV`**: fitur masa review (`REVIEW_OPEN_LOGIN`, `REVIEW_DEMO_FACE_BYPASS`, `dummy:rebuild`, `review:test-accounts`) **menolak jalan di `production`**. Selama pengembangan/review pakai `staging` atau `local`; `production` hanya setelah checklist go-live (bagian 8).
- **Foto privat** (QC, retur, setoran, kendala): disajikan lewat rute bertanda tangan `/foto?p=…&signature=…` (`PrivateFileUrl` + `PrivateFileController`), bukan `/storage/xxx.jpg?...`. Alasannya: sebagian CDN membuang query string pada URL berakhiran gambar sehingga tautan bertanda tangan menjadi 403. Jangan diganti ke URL berekstensi gambar.
- **Hosting bersama tanpa akses ubah document root:** simpan kode di luar folder web, salin isi `public/` ke folder web dengan `index.php` yang menunjuk ke folder kode dan memanggil `$app->usePublicPath(__DIR__)`, serta symlink `storage` ke `storage/app/public`. Contoh polanya ada di panduan langkah 3.
- **Cache setelah menyalin file ke server (WAJIB):** `php artisan config:cache && php artisan route:cache && php artisan view:cache`. Permintaan pertama setelah itu lambat.

## 6. Operasional

**Cron (wajib):** `* * * * * cd /path/ke/cbms && php artisan schedule:run >> /dev/null 2>&1`. Isi jadwal (`php artisan schedule:list`): `stk:check-auto-order` tiap 15 menit; `pos:generate-daily-credential-semua-outlet` tiap 00:05. Tanpa cron, auto-order stok dan kredensial harian kasir tidak berjalan.

**Cek kesehatan:** `php artisan migrate:status` (semua `Ran`, migrasi terakhir `2026_10_04_950001_expense_purchase_items`), `php artisan schedule:list`.

**Akun & perangkat (perintah artisan):** `pos:set-password {username}`, `pos:provision-device {outlet_id}`, `pos:provision-company-device {company_id}`, `pos:assign-company-role`, `pos:generate-daily-credential {outlet_id}`, `users:require-password-change`, `review:test-accounts [--deactivate]`. Pembuatan/reset akun juga bisa lewat panel Admin Pusat → **Akun Pengguna**. Panduan lama: `docs/Runbook_Operasional_v1.md` (ditulis sebelum fitur Akun Pengguna).

**Deploy:** folder `deploy/` berisi `deploy.cjs` (Node + `ssh2`) yang ditulis untuk pola hosting bersama kami sebelumnya (unggah per file lewat SFTP, backup, cache, smoke test, rollback otomatis). `deploy/config.json` memuat nama domain dan folder spesifik lingkungan itu. Untuk infrastruktur Anda sendiri, **sesuaikan skrip tersebut atau ganti dengan alur deploy Anda** (git pull + `composer install --no-dev` + `npm run build` + `php artisan migrate --force` + cache). Cadangan database tidak otomatis; ambil dengan `mysqldump` sebelum deploy yang memuat migrasi.

**Aturan changelog untuk klien:** setiap fitur atau perubahan perilaku yang terlihat pengguna, dan perbaikan atas laporan klien, WAJIB menambah entri di `config/changelog.php` (tombol "Yang Baru" di layar kasir; bahasa sederhana). Bila perubahan punya tempat fisik di layar, sertakan `sorot` + penanda `data-sorot`. Catatan teknis tetap masuk `CHANGELOG.md`. Detail di `docs/CATATAN-TEKNIS.md`.

**Mengosongkan data transaksi:** `php artisan data:kosongkan-transaksi` (dry-run bawaan; `--force`, `--naikkan-stok-ke-par`, `--termasuk-stok` untuk go-live). Master data dan stok dipertahankan. Uji dulu di salinan DB.

## 7. Jebakan yang sudah diketahui

1. **Seeder dari DB kosong rusak:** `PilotOutletSeeder` membuat PT Penjualan tanpa `type` dan tidak mengisi `user_company_roles`, sehingga `DummyDataSeeder` gagal ("No query results for model Company"). Karena itu paket menyertakan dump database siap pakai. **Perbaikan seeder adalah prasyarat sebelum membuat instalasi produksi baru dari nol.**
2. **Jangan pernah mereset sistem yang sedang dipakai klien dengan mengimpor dump** — data transaksi mereka akan hilang. Impor dump hanya untuk lingkungan baru/uji.
3. **Hosting bersama bisa lambat** (1–2,5 detik per halaman pada beban tinggi): tes browser otomatis mudah flaky. Uji logika di lokal; di server cukup smoke test. Gunakan penantian berbasis kondisi, dan verifikasi status lewat DB, bukan log skrip.
4. **Printer:** Web Bluetooth hanya mendukung printer **BLE**; printer murah berbasis Classic/SPP tidak bisa dipakai langsung dari browser. Pilihan: printer BLE, USB OTG (`usb`), atau aplikasi perantara semacam RawBT. Default sekarang `preview` (struk tampil di layar). Pengaturan printer tersimpan di localStorage dengan `SETTINGS_VERSION` (naikkan angkanya untuk mereset semua perangkat). Model printer klien belum diputuskan.
5. **Dialog di layar pendek:** ukur dialog di tinggi 540–720 px; default yang ikut tersimpan ke localStorage bisa menyulitkan perbaikan di kemudian hari.
6. **Widget Filament** ber-`$view` kustom wajib punya `wire:poll` di tag widget (properti `$pollingInterval` hanya bekerja di widget bawaan) dan wajib `canView()`.
7. **Kelas Tailwind baru** (juga di file Blade baru) butuh `npm run build`.
8. Di Windows lokal, setelah `optimize:clear`/`view:clear` jalankan `php artisan view:cache` agar tidak terjadi 500 pada `/livewire/update` (rename view bersamaan).
9. **Verifikasi wajah:** dump tidak memuat data wajah. Akun dengan kewajiban wajah (mis. `spv1`) tidak bisa login sampai wajah didaftarkan (`/pos/dev/enroll-face`). Untuk uji tanpa wajah: akun `tes.spv` dan kasir `w2.*` (hanya bila `REVIEW_DEMO_FACE_BYPASS=true` dan bukan production).

## 8. Checklist go-live (produksi = instalasi BARU)

- [ ] Perbaiki seeder instalasi baru (bagian 7 butir 1) atau siapkan DB awal dari dump.
- [ ] Putuskan hosting dan domain produksi; set `APP_URL`.
- [ ] `.env`: `APP_ENV=production`, `APP_DEBUG=false`, hapus `REVIEW_OPEN_LOGIN`, `REVIEW_DEMO_FACE_BYPASS`, dan `REVIEW_BANNER`.
- [ ] `php artisan review:test-accounts --deactivate` (menonaktifkan `tes.*` dan `w2.*`); atur password semua akun nyata (`users:require-password-change --all`).
- [ ] `php artisan data:kosongkan-transaksi --termasuk-stok` bila ada data uji, isi stok awal sebenarnya, serta periksa master item/harga (`docs/Asumsi_Sementara.md` memuat angka perkiraan yang menunggu konfirmasi klien: biaya produksi, harga serah, masa simpan, SLA).
- [ ] Provision perangkat dan **daftarkan wajah** semua pengguna (`/pos/dev/enroll-face`).
- [ ] Printer: tentukan model, set `POS_PRINTER_DEFAULT=bluetooth|usb`.
- [ ] Cron `schedule:run` tiap menit; cek `schedule:list`.
- [ ] Email nyata bila dibutuhkan (`MAIL_MAILER` bawaan `log`).
- [ ] Rencana cadangan rutin DB dan `storage/` (termasuk `storage/app/private` — foto bukti).

## 9. Data dalam paket

`04-database-data-awal.sql.gz` sudah dibersihkan: tidak ada transaksi, data wajah, token perangkat, kredensial harian, log aktivitas, nomor HP/email, maupun password (semua akun disetel ke password acak yang tidak diketahui siapa pun dan ditandai "wajib ganti password"). Yang tersisa adalah nama pengguna/karyawan (untuk peran dan uji alur) dan master data bisnis. Perlakukan tetap sebagai data internal proyek.

## 10. Status pekerjaan dan item terbuka (per 4 Des 2026)

**Fitur yang sudah diimplementasikan** (rincian di `CHANGELOG.md` dan `docs/CATATAN-TEKNIS.md`):
- **POS outlet:** login kasir/SPV, penjualan tunai dan kupon, resep dan pengurangan stok, antrean + layar TV, pratinjau/cetak struk, shift, closing stock, pengeluaran/pembelian bahan, penerimaan barang, retur.
- **Rantai pasok:** PO dan approval Regional, produksi per batch dan stok lot/FEFO, packing + QC/foto/kemas ulang, pengiriman + bukti/kendala, invoice penerimaan + pemeriksaan selisih/tagihan.
- **Keuangan & SDM:** kas/setoran dan rekonsiliasi, payroll, laporan penjualan/produksi/pengiriman/region/keuangan, konsolidasi antar-PT.
- **Admin & operasional:** dasbor berbasis peran, akun/role, device provisioning, task inbox/SLA, log aktivitas, feedback, ekspor Excel/CSV, PDF, foto bukti privat, pembersihan transaksi dummy.
- **Lintas modul:** verifikasi wajah, pembatasan sesi/login, fasilitas review, PWA/static asset caching, "Yang Baru" + "Tunjukkan".

**Yang perlu dilanjutkan, diprioritaskan:**
1. **Validasi data bisnis dengan klien:** resep final, harga/biaya serah, masa simpan, kemasan, target dan SLA masih memakai asumsi di `docs/Asumsi_Sementara.md`.
2. **Tutup blocker instalasi/go-live:** perbaiki fresh-install seeder; tentukan hosting/domain; siapkan password dan device provisioning produksi, enrollment wajah, scheduler, backup DB + `storage/`, serta matikan flag review dan akun uji.
3. **Uji alur yang belum terverifikasi end-to-end:** Musnahkan/BA Pemusnahan, Retur Kelebihan Stok, dan Retur Kredit.
4. **Tentukan kebutuhan bisnis yang masih terbuka:** jumlah kardus diterima di invoice; mekanisme sanggah tagihan selisih; jurnal piutang/utang antar-PT; apakah kelebihan penerimaan besar butuh approval.
5. **Konfirmasi integrasi/perangkat dan kapasitas:** uji model printer fisik; keputusan QRIS/VA, pengiriman kupon/laporan WhatsApp, QR/barcode paket, mode offline dan uji volume besar. Ini belum atau belum sepenuhnya aktif; service worker hanya menyimpan aset statis.

## 11. Dokumen yang ada di dalam kode sumber

`docs/CATATAN-TEKNIS.md` (catatan teknis dan jebakan per modul), `AGENTS.md` (berkas bawaan Laravel Boost untuk alat bantu pengembangan; boleh diabaikan atau dihapus), `CHANGELOG.md`, `docs/Spesifikasi_Fungsional_POS_Kopi_Booth_v1.md`, `docs/ERD_Skema_Database_*.md`, `docs/Matriks_Peran_Approval_POS_Kopi_Booth_v1.md`, `docs/Keputusan_Arsitektur_Integrasi_POS_Kopi_Booth_v1.md`, `docs/Konsep_Kas_dan_Pengeluaran_v1.md`, `docs/Runbook_Operasional_v1.md`, `docs/Asumsi_Sementara.md`, `docs/Rekap_Progress_*.md`, `docs/wireframe/`. Beberapa dokumen riwayat (`docs/Rekap_Progress_*`) menyebut lingkungan demo lama; abaikan bagian itu.
