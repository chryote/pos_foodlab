# Panduan Memasang CBMS di Server Sendiri

Untuk developer yang menjalankan CBMS di server/hosting miliknya sendiri. **Tidak ada kredensial server lama yang diperlukan**: semua nilai rahasia (kunci aplikasi, password database) Anda buat sendiri. Panduan ini melengkapi `README-SERAH-TERIMA.md` (baca bagian 1–5 lebih dulu).

## 1. Kebutuhan server

| Komponen | Syarat |
|---|---|
| PHP | 8.3 atau lebih baru |
| Ekstensi PHP | `ctype`, `curl`, `dom`, `fileinfo`, `filter`, `gd`, `hash`, `iconv`, `intl`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo_mysql`, `session`, `tokenizer`, `xml`, `xmlreader`, `zip` (`gd` dipakai untuk kompres foto dan thumbnail PDF) |
| Database | MySQL 8 atau MariaDB 11 (WAJIB MySQL/MariaDB, sqlite tidak bisa) |
| Alat build | Composer 2, Node 22 + npm (di komputer build atau di server) |
| Web server | Apache atau Nginx dengan HTTPS (kamera/verifikasi wajah, pindai QR, dan Bluetooth hanya jalan di HTTPS) |
| Cron | 1 entri per menit (langkah 8) |

## 2. Ambil kode dan bangun

Di komputer build (atau server):
```
git clone 03-repo-git.bundle cbms          # atau ekstrak 01-kode-sumber.zip
cd cbms
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```
Hasil yang perlu ada di server: seluruh isi proyek (termasuk `vendor/` dan `public/build/`), **tanpa** `node_modules/`, `tests/`, `docs/`, `.git`.

## 3. Letak berkas dan folder web

**Cara disarankan (VPS / server dengan akses penuh):** letakkan proyek di mis. `/var/www/cbms` dan arahkan *document root* web server ke `/var/www/cbms/public`. Tidak ada yang perlu diubah di kode.

**Hosting bersama yang document root-nya tidak bisa dipindah:** simpan kode di luar folder web (mis. `~/cbms`), lalu salin isi `public/` ke folder web (mis. `public_html`). Ganti `index.php` di folder web dengan versi berikut, yang menunjuk ke folder kode:
```php
<?php
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));
$base = '/path/ke/cbms';   // folder kode (ganti)

if (file_exists($maintenance = $base.'/storage/framework/maintenance.php')) {
    require $maintenance;
}
require $base.'/vendor/autoload.php';
\Illuminate\Support\Env::disablePutenv();

/** @var Application $app */
$app = require_once $base.'/bootstrap/app.php';
$app->usePublicPath(__DIR__);   // manifest Vite dan aset Filament dicari di folder ini
$app->handleRequest(Request::capture());
```
Buat symlink `storage` di folder web menuju `<kode>/storage/app/public`. Setiap kali `public/` berubah (mis. setelah `npm run build`), salin ulang isinya, **tanpa menimpa** `index.php`, `.htaccess`, dan `robots.txt` buatan Anda.

Izin tulis untuk user web server: `storage/` dan `bootstrap/cache/` (semua isinya).

## 4. Database

```sql
CREATE DATABASE cbms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'cbms'@'localhost' IDENTIFIED BY '<password-kuat-buatan-Anda>';
GRANT ALL ON cbms.* TO 'cbms'@'localhost';
```
Impor salah satu:
```
gzip -dc 04-database-data-awal.sql.gz | mysql -u cbms -p cbms     # disarankan: master data + stok awal, siap dipakai
gzip -dc 05-database-struktur.sql.gz  | mysql -u cbms -p cbms     # struktur kosong total (tanpa master data)
```
Dump data awal berisi: 5 PT, 6 outlet, 42 bahan, 20 menu + resep, target produksi, batas stok, stok awal, serta 42 akun/39 data karyawan (tanpa password, HP, email). Tidak ada transaksi, data wajah, atau token perangkat. Sudah diuji diimpor ke MySQL 8.4 tanpa galat (64 tabel, tidak ada migrasi tertunda). **Jangan** mengandalkan `php artisan migrate --seed` pada database kosong (seeder instalasi baru masih rusak, lihat README bagian 7).

## 5. File `.env`

Salin `06-env.example` menjadi `.env` di root proyek, lalu isi:

| Variabel | Isi |
|---|---|
| `APP_KEY` | jalankan `php artisan key:generate`. **Kunci baru aman**: tidak ada data di database yang dienkripsi dengan `APP_KEY` (sudah diperiksa). Efek samping: semua sesi login yang ada tidak berlaku, pengguna login ulang. |
| `APP_URL` | alamat HTTPS Anda |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | sesuai langkah 4 (`DB_HOST=127.0.0.1`) |
| `MAIL_FROM_ADDRESS` | alamat email pengirim (email belum aktif, `MAIL_MAILER=log`) |
| `APP_ENV` | biarkan `staging` selama masa review; `production` hanya setelah checklist go-live (README bagian 8) |

Pertahankan `APP_TIMEZONE=Asia/Jakarta` dan `DB_TIMEZONE=+07:00`. File `.env` jangan pernah masuk git atau dikirim lewat chat.

## 6. Finalisasi

```
php artisan storage:link        # hanya jika document root = public/ ; di hosting bersama pakai symlink manual (langkah 3)
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan migrate:status      # semua harus "Ran" (jika memakai dump); bila ada tertunda: php artisan migrate --force
```

## 7. Akun untuk login pertama

Semua akun di dump **tidak punya password yang bisa dipakai** (sengaja dinonaktifkan). Anda memberi password sendiri untuk akun yang ingin dipakai. Agar Anda bisa masuk:
1. Cari akun admin (di data awal bernama `admin`, peran Admin Pusat): 
   ```sql
   SELECT u.id, u.username, u.name, r.role FROM users u
   JOIN user_company_roles r ON r.user_id = u.id
   WHERE r.role IN ('admin_pusat','owner','manajer_holding') AND u.is_active = 1;
   ```
2. Beri password yang Anda ketahui sendiri: `php artisan pos:set-password <username>` (tanpa argumen kedua, password acak ditampilkan sekali).
3. Buka `https://<domain>/staff/login` (selama `REVIEW_OPEN_LOGIN=true`, halaman ini bisa dibuka tanpa token perangkat). Anda akan diminta mengganti password pada login pertama.
4. Verifikasi wajah: data wajah tidak ada di dump, jadi daftarkan wajah lebih dulu di `/pos/dev/enroll-face`. Untuk uji tanpa wajah, akun uji (`tes.spv`, kasir `w2.*`) melewatinya selama `REVIEW_DEMO_FACE_BYPASS=true` dan bukan production (beri password dengan `pos:set-password` bila perlu).
5. Akun lain dibuat/diubah di panel Admin Pusat: menu **Akun Pengguna**.

## 8. Jadwal otomatis (cron)

Satu entri tiap menit:
```
* * * * * cd /path/ke/cbms && php artisan schedule:run >> /dev/null 2>&1
```
Cek: `php artisan schedule:list` harus menampilkan `stk:check-auto-order` (tiap 15 menit) dan `pos:generate-daily-credential-semua-outlet` (00:05). Tanpa cron, auto-order stok dan kredensial harian kasir tidak berjalan.

## 9. Perangkat (kasir/staf) di domain baru

Dump tidak memuat token perangkat, jadi buat yang baru untuk tiap perangkat: `php artisan pos:provision-device <outlet_id>` (kasir/SPV Regional) atau `php artisan pos:provision-company-device <company_id>` (staf PT), lalu buka URL aktivasi yang ditampilkan. Selama `REVIEW_OPEN_LOGIN=true`, halaman login bisa dibuka tanpa langkah ini.

## 10. Uji cepat

- `https://<domain>/` menampilkan Ringkasan Modul.
- `/staff/login` dan `/pos/login` terbuka; `/admin` tanpa login mengalihkan ke login.
- Login admin berhasil dan dasbor `/admin` tampil.
- `php artisan test` (opsional, membutuhkan database terpisah `erpkopibooth_test`; lihat `phpunit.xml`).

## 11. Keamanan setelah terpasang

- Pastikan `.env`, `storage/`, dan `vendor/` tidak bisa diakses lewat web (document root hanya `public/`).
- Hapus berkas dump (`*.sql.gz`) dari server setelah impor, dan jangan simpan di folder yang bisa diakses web.
- Data wajah yang Anda daftarkan nanti adalah data biometrik: simpan dan cadangkan dengan perlindungan yang sesuai.
- Sebelum dipakai sungguhan, ikuti checklist go-live di `README-SERAH-TERIMA.md` bagian 8.
