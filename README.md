# CBMS — Coffee Booth Management System (`pos_foodlab`)

ERP + POS system for multi-outlet coffee booth operations (Holding, Production, Packing, Delivery, Regional Supervision, Cashier POS, Cash/Expenses, Payroll, and Reporting).

- **Backend:** PHP 8.3+, Laravel 13, Filament 4 (`/admin`), Livewire, DomPDF, OpenSpout
- **Frontend:** React 19 + Inertia 3, Vite 8, Tailwind CSS 4, `face-api.js`, `jsqr`
- **Database:** MySQL 8 or MariaDB 11 (**required** — migrations use MySQL-specific SQL; SQLite is not supported)

For deeper handover notes and architecture details, see [README-SERAH-TERIMA.md](README-SERAH-TERIMA.md) and [PANDUAN-INSTALASI-SERVER-BARU.md](PANDUAN-INSTALASI-SERVER-BARU.md).

---

## 1. Local Development Setup

### Prerequisites
- **PHP 8.3+** (with `ctype`, `curl`, `dom`, `exif`, `fileinfo`, `filter`, `gd`, `hash`, `iconv`, `intl`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo_mysql`, `session`, `tokenizer`, `xml`, `xmlreader`, `zip`)
- **MySQL 8** or **MariaDB 11** (running locally)
- **Composer 2** & **Node.js 22+** with `npm`
- **Laragon** (recommended on Windows: Apache/Nginx virtual host with SSL enabled, e.g. `https://pos_foodlab.test`)

> **Important:** On Windows, serve the app through Laragon's Apache/Nginx virtual host instead of `php artisan serve` (single-threaded on Windows, which can fail parallel asset requests). Camera/face verification, QR scanning, and Web Bluetooth also require **HTTPS** or `localhost`.

### One-Command Setup

Run the consolidated setup script from the repository root (either via PHP or Composer):

```powershell
php setup-dev.php
# or
composer setup
```

What [setup-dev.php](setup-dev.php) automates in one pass:
1. Verifies PHP version, required PHP extensions, Composer, Node.js, and `npm`.
2. Creates `.env` from [06-env.example](06-env.example) if missing, configured with local MySQL & development defaults (`APP_ENV=local`, `APP_DEBUG=true`, `APP_URL=https://pos_foodlab.test`, `DB_CONNECTION=mysql`, `DB_DATABASE=pos_foodlab`, `SESSION_SECURE_COOKIE=false`, `REVIEW_OPEN_LOGIN=true`, `REVIEW_DEMO_FACE_BYPASS=true`). Existing `.env` files are preserved unless `--reset-env` is passed.
3. Installs PHP (`composer install`) and Node dependencies (`npm ci` on fresh clones, `npm install` when updating existing `node_modules`, or skips when already up to date).
4. Generates `APP_KEY` (if empty) and creates the `public/storage` symlink (`php artisan storage:link`).
5. Creates the MySQL development database (`pos_foodlab` or your `.env` `DB_DATABASE`) and the PHPUnit test database (`erpkopibooth_test` from [phpunit.xml](phpunit.xml)).
6. Runs `php artisan migrate` and seeds initial master + development data when the database is empty (preserving existing data on re-runs unless `--fresh` or `--seed` is passed).
7. Builds frontend assets (`npm run build`), clears stale caches (`php artisan optimize:clear`), and warms view cache (`php artisan view:cache`) to avoid Windows Livewire `/livewire/update` 500 errors.

### Common Setup Options

Pass flags directly to `php setup-dev.php` or after `--` with `composer setup --`:

```powershell
php setup-dev.php --fresh               # Drop & re-create all tables + seeders
php setup-dev.php --fresh --scale=2     # Fresh database with 2x dummy data volume
php setup-dev.php --seed --scale=3      # Rebuild dummy data in-place at 3x scale
php setup-dev.php --reset-passwords     # Reset all seeded demo & shared passwords to Demo@2026
php setup-dev.php --keep-passwords      # Preserve existing admin/user passwords
php setup-dev.php --reset-env           # Recreate .env from 06-env.example (backs up to .env.backup)
php setup-dev.php --skip-install        # Skip composer install / npm ci
php setup-dev.php --skip-build          # Skip npm run build (when running npm run dev)
php setup-dev.php --no-test-db          # Skip creating erpkopibooth_test
php setup-dev.php --db-port=3307 --url=https://cbms.test
```

Run `php setup-dev.php --help` to see all supported flags.

### Day-to-Day Development Commands

```powershell
npm run dev                  # Watch & HMR React/Tailwind assets while editing frontend code
php artisan schedule:work    # Run scheduled tasks locally (auto-order & daily credentials)
php artisan dev:seed 2       # Reseed dummy data at 2x scale (60 days, extra outlets/staff, etc.)
php artisan view:cache       # Re-warm view cache on Windows if you run optimize:clear / view:clear
```

*(If restoring a client snapshot such as `04-database-data-awal.sql.gz` or `05-database-struktur.sql.gz` into MySQL, run `php setup-dev.php` afterward to apply pending migrations and rebuild assets, then set a password for `admin` with `php artisan pos:set-password admin`.)*

### Local URLs
- `/` — Module & demo account overview (also displays today's generated daily credentials for active outlets)
- `/staff/login` — Staff login for `admin`, `owner`, `manajerholding`, `spvproduksi`, `spvpacking`, `spvpengiriman` (redirects to `/admin`)
- `/pos/login` — Cashier POS & `spv_regional` login
- `/admin` — Filament admin panel
- `/pos/dev/enroll-face` — Face registration for roles that require face verification (requires `admin` session)

### LAN / IP Address Access (Development)

To let other devices on the same Wi-Fi/LAN access your local dev server by IP address (e.g., `http://192.168.18.45` or `https://192.168.18.45`):

1. **Point Laragon Apache's default VirtualHost to `public/`**
   Laragon's `auto.pos_foodlab.test.conf` only matches `pos_foodlab.test`, so IP requests hit Apache's default VirtualHost (`<laragon-dir>/etc/apache2/sites-enabled/00-default.conf`). Update `<VirtualHost _default_:80>` and `<VirtualHost _default_:443>` to point to the project's `public` directory:
   ```apache
   <VirtualHost _default_:80>
       DocumentRoot "D:/laragon/www/pos_foodlab/public"
       <Directory "D:/laragon/www/pos_foodlab/public">
           AllowOverride All
           Require all granted
       </Directory>
   </VirtualHost>
   <VirtualHost _default_:443>
       DocumentRoot "D:/laragon/www/pos_foodlab/public"
       <Directory "D:/laragon/www/pos_foodlab/public">
           AllowOverride All
           Require all granted
       </Directory>

       SSLEngine on
       SSLCertificateFile      D:/laragon/etc/ssl/laragon.crt
       SSLCertificateKeyFile   D:/laragon/etc/ssl/laragon.key
   </VirtualHost>
   ```
   *(Adjust the `D:/laragon/...` paths if your Laragon or repository is located elsewhere, then restart Apache in Laragon. Existing `*.test` virtual hosts continue working normally.)*

2. **Verify `.env` cookie settings**
   Keep `SESSION_DOMAIN=null` and `SESSION_SECURE_COOKIE=false` in `.env` so sessions and CSRF tokens work across both `pos_foodlab.test` and `http://` / `https://<lan-ip>`.

3. **Build or run Vite for LAN devices**
   - **Recommended (HTTP & HTTPS):** Run `npm run build` (and stop `npm run dev` so `public/hot` is removed) to serve built assets from `/build/` on the same origin.
   - **Live HMR over LAN (HTTP only):** [vite.config.js](vite.config.js) binds Vite to `0.0.0.0` with `cors: true` and auto-detects your active LAN IPv4 address for HMR (skipping virtual adapters like VirtualBox; set `VITE_DEV_HOST=<lan-ip>` in `.env` to override). Access the app via `http://<lan-ip>` (not `https://`, as browsers block mixed content from Vite's HTTP `:5173` server).

4. **Allow through Windows Firewall & connect**
   - Ensure Windows Defender Firewall allows inbound connections for Laragon's `httpd.exe` (ports `80`/`443`) and `node.exe` (port `5173` if using `npm run dev`) on your active network profile (`Private`/`Public`).
   - Run `ipconfig` to find the host machine's IPv4 address, then open `http://<lan-ip>` or `https://<lan-ip>` on devices in the same network.
   - For `https://<lan-ip>`, accept Laragon's self-signed certificate warning in the browser once; HTTPS is required for webcam face verification, QR scanning, and Web Bluetooth on non-`localhost` origins.

---

## 2. Credentials & Login Guide

> **Note:** Legacy device-token provisioning (`pos:provision-device` / `pos:provision-company-device`) has been **deprecated**. `/staff/login`, `/pos/login`, and `/admin` are accessed directly using personal, shared company/outlet, or daily outlet credentials.

### A. Seeded Demo Accounts (Password: `Demo@2026`)

| Scope | Personal Usernames | Shared Login |
|---|---|---|
| Holding / Management | `admin`, `manajerholding`, `owner` | `holding.staff` |
| Affiliated Companies | `spvproduksi`, `spvpacking`, `spvpengiriman` | `produksi.staff`, `packing.staff`, `pengiriman.staff`, `penjualan.staff` |
| SPV Regional | `spv1` (Wilayah 1, face required), `tes.spv` (Wilayah 2, demo bypass) | — |
| Outlets (Kasir POS) | `rangga`, `dewi`, `yusuf`, `dm.kasir*`, `w2.kasir*` | `kotabaru.pos`, `terban.pos`, `demangan.pos`, `caturtunggal.pos`, `condongcatur.pos`, `maguwoharjo.pos` |

### B. Daily Credentials (for Kasir POS)
In addition to shared outlet credentials (`<outlet>.pos`), each outlet also has a **shared daily credential** (`<outlet-slug>-<MMDD>`, e.g. `condongcatur-1217`, plus a random 6-digit PIN) rotated daily at `00:05` WIB by the scheduler.

- **Generate / rotate today's credential for an outlet manually:**
  ```powershell
  php artisan pos:generate-daily-credential 5   # Condongcatur (outlet_id = 5)
  ```
- **View active daily credentials:** Visit `/` (Module Overview) while logged out to see today's generated credentials for active outlets in non-production environments.

### C. How to Login by Role

> **Tip when testing multiple roles locally:** Log out of `/admin` first or use an **Incognito/Private window** for `/pos/login`.

#### 1. Admin Pusat / Owner / Manajer Holding / SPV PT (`/staff/login`)
1. Open `/staff/login`.
2. Enter either a **personal** account (`admin`, `manajerholding`, `owner`, `spvproduksi`, etc.) or a **shared company credential** (`holding.staff`, `produksi.staff`, etc., then pick a staff member).
   - `admin_pusat`, `manajer_holding`, and `owner` bypass face verification and redirect straight to `/admin`.
   - `spv_produksi`, `spv_packing`, and `spv_pengiriman` bypass face verification in non-production when `REVIEW_DEMO_FACE_BYPASS=true`, and otherwise verify via webcam before redirecting to `/admin`.

#### 2. Kasir (`/pos/login` — 4-Step Flow)
1. Ensure the cashier has an enrolled face (logged in as `admin` → `/admin/akun-pengguna` → **Daftar Wajah**, or `/pos/dev/enroll-face`), unless using a Wilayah 2 demo account (`w2.*`) with `REVIEW_DEMO_FACE_BYPASS=true`.
2. Open `/pos/login` in a logged-out browser session:
   - **Step 1 (Outlet Credential):** Enter the outlet's **daily credential** (or **shared outlet credential**, e.g. `kotabaru.pos`) — do not enter a personal kasir username here.
   - **Step 2 (Select Kasir):** Pick the kasir name from the outlet's active cashier list.
   - **Step 3 (Face Verification):** Verify via webcam (`https://` or `localhost` required; skipped for `w2.*` when `REVIEW_DEMO_FACE_BYPASS=true`).
   - **Step 4 (Opening Checklist):** Complete the booth opening checklist (`meja`, `tv`, `mesin`, `alat`) to enter `/pos`.

#### 3. SPV Regional (`/pos/login` or `/staff/login`)
- **POS / Cashier Supervisor mode (`/pos/login`):** Enter the SPV Regional's personal username and password (`spv1` or `tes.spv`) and complete face verification (skipped for `tes.spv` while `REVIEW_DEMO_FACE_BYPASS=true` in non-production) → lands on `/pos/spv`.
- **Admin Panel mode (`/staff/login`):** SPV Regional accounts assigned to `PT Penjualan` can also sign in at `/staff/login` to access `/admin`.

---

## 3. Coolify Production / Staging Deployment

This repository includes a Coolify-ready Docker setup:
- [Dockerfile](Dockerfile) — Multi-stage build (`php:8.4-fpm-bookworm`, `node:22-bookworm-slim`, `composer:2`) with Nginx, Supervisor, required PHP extensions (`gd` with freetype/jpeg/webp, `intl`, `zip`, `pdo_mysql`, `bcmath`, `exif`, `pcntl`, `opcache`), Vite asset build, and `HEALTHCHECK` on `/up`
- [.dockerignore](.dockerignore)
- [docker/nginx.conf](docker/nginx.conf), [docker/php.ini](docker/php.ini), [docker/supervisord.conf](docker/supervisord.conf), [docker/entrypoint.sh](docker/entrypoint.sh)
- [bootstrap/app.php](bootstrap/app.php) — Configured with `$middleware->trustProxies(at: '*')` so Coolify's Traefik/Caddy TLS termination works properly with secure cookies, redirects, and `/foto` signed URLs

### Step 1: Create Database in Coolify
1. Create a **MySQL 8** (or **MariaDB 11**) database resource in Coolify.
2. On initial setup, import `04-database-data-awal.sql.gz` (or `05-database-struktur.sql.gz`) into that database before or right after deploying the app (or run `php artisan db:seed --force` on an empty staging/production database once verified).

### Step 2: Create Application & Persistent Volumes in Coolify
1. Connect this Git repository using **Build Pack: Dockerfile** and **Port Exposes: `80`**.
2. Add **Persistent Storage** mounts so uploaded evidence photos survive redeploys:
   - `/var/www/html/storage/app/private`
   - `/var/www/html/storage/app/public`

### Step 3: Environment Variables in Coolify
Configure these environment variables (use `APP_ENV=staging` while reviewing; switch to `APP_ENV=production` only after completing the go-live checklist below):

```dotenv
APP_NAME="CBMS - Coffee Booth Management System"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:<generate-with-php-artisan-key:generate>
APP_URL=https://your-domain.com
APP_LOCALE=id
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=id_ID
APP_TIMEZONE=Asia/Jakarta

LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=<coolify-mysql-host>
DB_PORT=3306
DB_DATABASE=<db-name>
DB_USERNAME=<db-user>
DB_PASSWORD=<db-password>
DB_TIMEZONE=+07:00

SESSION_DRIVER=file
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=database
CACHE_STORE=database

MAIL_MAILER=log
MAIL_FROM_ADDRESS=noreply@your-domain.com
MAIL_FROM_NAME="${APP_NAME}"

# Container startup & supervisor toggles
RUN_MIGRATIONS=true
RUN_SCHEDULER=true
RUN_QUEUE_WORKER=true
```

> **Note:** Keep `APP_TIMEZONE=Asia/Jakarta` and `DB_TIMEZONE=+07:00` unchanged—daily cutoff logic and scheduled credential generation (`00:05` WIB) depend on them. If scaling to multiple replicas, set `RUN_SCHEDULER=false` and `RUN_QUEUE_WORKER=false` on web containers and run a dedicated worker / Coolify Scheduled Task (`php artisan schedule:run` every minute).

### Step 4: Post-Deploy & Go-Live Artisan Commands
On container startup, `docker/entrypoint.sh` automatically runs `storage:link`, `migrate --force` (when `RUN_MIGRATIONS=true`), `config:cache`, `route:cache`, and `view:cache`.

Run the following once via the **Coolify Terminal** for your deployed container:

1. **Verify database migrations and scheduled tasks**
   ```bash
   php artisan migrate:status
   php artisan schedule:list
   ```
   `schedule:list` should show `stk:check-auto-order` (every 15 minutes) and `pos:generate-daily-credential-semua-outlet` (daily at `00:05`).

2. **Set passwords & enforce password rotation**
   ```bash
   php artisan pos:set-password admin
   php artisan users:require-password-change --all
   ```

3. **Go-Live Checklist (before setting `APP_ENV=production`)**
   - Remove `REVIEW_OPEN_LOGIN`, `REVIEW_DEMO_FACE_BYPASS`, and `REVIEW_BANNER` from Coolify env vars (review bypass features automatically refuse to run when `APP_ENV=production`).
   - Deactivate review test accounts:
     ```bash
     php artisan review:test-accounts --deactivate
     ```
   - *(If clearing test transactions before launch)* Run dry-run first, then force:
     ```bash
     php artisan data:kosongkan-transaksi
     php artisan data:kosongkan-transaksi --force
     # Add --termasuk-stok if resetting stock balances as well
     ```
   - Enroll faces for all staff/cashiers at `https://your-domain.com/pos/dev/enroll-face` (or via Admin Panel → **Akun Pengguna** → **Daftar Wajah**).

---

## 4. Running Tests

Tests require a separate MySQL test database named `erpkopibooth_test` (configured in [phpunit.xml](phpunit.xml) and created automatically by `php setup-dev.php`):

```powershell
php artisan test
```
