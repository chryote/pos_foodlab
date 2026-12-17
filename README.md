# CBMS — Coffee Booth Management System (`pos_foodlab`)

ERP + POS system for multi-outlet coffee booth operations (Holding, Production, Packing, Delivery, Regional Supervision, Cashier POS, Cash/Expenses, Payroll, and Reporting).

- **Backend:** PHP 8.3+, Laravel 13, Filament 4 (`/admin`), Livewire, DomPDF, OpenSpout
- **Frontend:** React 19 + Inertia 3, Vite 8, Tailwind CSS 4, `face-api.js`, `jsqr`
- **Database:** MySQL 8 or MariaDB 11 (**required** — migrations use MySQL-specific SQL; SQLite is not supported)

For deeper handover notes and architecture details, see [README-SERAH-TERIMA.md](README-SERAH-TERIMA.md) and [PANDUAN-INSTALASI-SERVER-BARU.md](PANDUAN-INSTALASI-SERVER-BARU.md).

---

## 1. Local Development Setup (Laragon / Windows)

### Prerequisites
- **PHP 8.3+** (with `ctype`, `curl`, `dom`, `exif`, `fileinfo`, `filter`, `gd`, `hash`, `iconv`, `intl`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo_mysql`, `session`, `tokenizer`, `xml`, `xmlreader`, `zip`)
- **MySQL 8** or **MariaDB 11**
- **Composer 2** & **Node.js 22+** with `npm`
- **Laragon** (Apache/Nginx virtual host with SSL enabled, e.g., `https://pos_foodlab.test`)

> **Important:** Use Laragon's Apache/Nginx virtual host instead of `php artisan serve` (single-threaded on Windows, which can fail parallel asset requests). Camera/face verification, QR scanning, and Web Bluetooth also require **HTTPS** or `localhost`.

### Installation Steps

1. **Install dependencies**
   ```powershell
   composer install
   npm ci
   ```

2. **Create `.env` from `06-env.example`** *(do not use `.env.example`, which defaults to `sqlite`)*
   ```powershell
   Copy-Item 06-env.example .env
   ```
   Update local values in `.env`:
   ```dotenv
   APP_ENV=local
   APP_DEBUG=true
   APP_URL=https://pos_foodlab.test
   APP_TIMEZONE=Asia/Jakarta

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=pos_foodlab
   DB_USERNAME=root
   DB_PASSWORD=
   DB_TIMEZONE=+07:00

   SESSION_SECURE_COOKIE=false
   LOG_LEVEL=debug

   REVIEW_BANNER=false
   REVIEW_OPEN_LOGIN=true
   REVIEW_DEMO_FACE_BYPASS=true
   ```
   *(If port `3306` is used by another local MySQL/Docker service, set Laragon MySQL and `DB_PORT` to an available port.)*

3. **Generate app key, link storage, and build assets**
   ```powershell
   php artisan key:generate
   php artisan storage:link
   npm run build
   ```
   *(Use `npm run dev` while actively editing frontend React/CSS files.)*

4. **Create MySQL database & import initial dump**
   > **Do not** run `php artisan migrate --seed` on an empty database — the fresh-install seeder is currently broken. Import one of the provided SQL dumps instead.

   Create the database:
   ```sql
   CREATE DATABASE pos_foodlab CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
   Import `04-database-data-awal.sql.gz` (recommended: master data + initial stock) or `05-database-struktur.sql.gz` (empty schema), then verify migrations:
   ```powershell
   php artisan migrate:status
   ```
   All migrations should show `Ran`.

### Required Artisan Commands After Importing the Dump

The sanitized database dump has **disabled user passwords**, **0 device provisioning tokens**, and **no face enrollment data**. Run these commands after importing:

1. **Set user password(s)**
   ```powershell
   php artisan pos:set-password admin
   ```
   *(Omit the second argument to generate a random password, or pass a specific password as the second argument.)*

2. **Provision device tokens (required even when `REVIEW_OPEN_LOGIN=true`)**
   Both `/staff/login` and `/pos/login` look up an active `device_provisionings` record when resolving the company or outlet:
   ```powershell
   # Companies (1 = PT Penjualan, 5 = PT Holding, 6 = PT Produksi, 7 = PT Packing, 8 = PT Pengiriman)
   php artisan pos:provision-company-device 5

   # Outlets (1 = Kotabaru, 2 = Terban, 3 = Demangan, 4 = Caturtunggal, 5 = Condongcatur, 6 = Maguwoharjo)
   php artisan pos:provision-device 1
   ```
   Provision any additional company IDs (`1`, `6`, `7`, `8`) or outlet IDs (`2`–`6`) you want to test.

3. **Generate today's kasir credential (optional, if testing `/pos/login` immediately)**
   ```powershell
   php artisan pos:generate-daily-credential 1
   ```

4. **Run scheduler locally (optional)**
   ```powershell
   php artisan schedule:work
   ```

5. **Windows Livewire tip**
   If you ever run `php artisan optimize:clear` or `php artisan view:clear` on Windows, run `php artisan view:cache` afterward to avoid 500 errors on `/livewire/update`.

### Local Login URLs
- `/` — Module & demo account overview
- `/staff/login` — Login for `admin` (`admin_pusat`), `owner`, `manajer_holding`, `spv_produksi`, `spv_packing`, `spv_pengiriman` (redirects to `/admin`)
- `/pos/login` — Login for `kasir` and `spv_regional`
- `/admin` — Filament admin panel
- `/pos/dev/enroll-face` — Face registration for roles that require face verification

---

## 2. Coolify Production / Staging Deployment

This repository includes a Coolify-ready Docker setup:
- [Dockerfile](Dockerfile) — Multi-stage build (`php:8.4-fpm-bookworm`, `node:22-bookworm-slim`, `composer:2`) with Nginx, Supervisor, required PHP extensions (`gd` with freetype/jpeg/webp, `intl`, `zip`, `pdo_mysql`, `bcmath`, `exif`, `pcntl`, `opcache`), Vite asset build, and `HEALTHCHECK` on `/up`
- [.dockerignore](.dockerignore)
- [docker/nginx.conf](docker/nginx.conf), [docker/php.ini](docker/php.ini), [docker/supervisord.conf](docker/supervisord.conf), [docker/entrypoint.sh](docker/entrypoint.sh)
- [bootstrap/app.php](bootstrap/app.php) — Configured with `$middleware->trustProxies(at: '*')` so Coolify's Traefik/Caddy TLS termination works properly with secure cookies, redirects, and `/foto` signed URLs

### Step 1: Create Database in Coolify
1. Create a **MySQL 8** (or **MariaDB 11**) database resource in Coolify.
2. On initial setup, import `04-database-data-awal.sql.gz` (or `05-database-struktur.sql.gz`) into that database before or right after deploying the app.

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

SESSION_DRIVER=database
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

3. **Provision devices for every active PT and outlet**
   ```bash
   php artisan pos:provision-company-device 5
   php artisan pos:provision-company-device 6
   php artisan pos:provision-company-device 7
   php artisan pos:provision-company-device 8
   php artisan pos:provision-company-device 1

   php artisan pos:provision-device 1
   # Repeat for outlets 2..6 as needed
   ```
   Open each printed activation URL once on the corresponding staff/cashier device so the device token cookie is stored.

4. **Go-Live Checklist (before setting `APP_ENV=production`)**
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
   - Enroll faces for all staff/cashiers at `https://your-domain.com/pos/dev/enroll-face`.

---

## 3. Running Tests

Tests require a separate MySQL test database named `erpkopibooth_test` (configured in [phpunit.xml](phpunit.xml)):

```powershell
php artisan test
```
