# Coolify Production Settings & Multi-Service Server Guide

This document describes the production Docker Compose configuration used by **ERP FoodLab** (`docker-compose.prod.yml`) for Coolify deployments, along with strict operational rules and watchouts when deploying additional services onto the same Coolify server.

---

## 1. Current Production Architecture (`docker-compose.prod.yml`)

In  Coolify, the production stack is deployed as a **Docker Compose** resource pointing to `docker-compose.prod.yml` (never `docker-compose.yml`, which is strictly for local development).

```text
Internet / Client
   │  HTTPS (443)
   ▼
Coolify Proxy (Traefik)
   │  HTTP (80) ──▶ [frontend] (only service with `expose: "80"`)
   │                     │
   │                     ├── /                  ──▶ React SPA static files (/usr/share/nginx/html)
   │                     └── /api/*, /storage/* ──▶ http://nginx:80 (via Docker DNS 127.0.0.11)
   │                                                    │
   │                                                    ├── /storage/* ──▶ storage_data (read-only)
   │                                                    └── PHP / API  ──▶ app:9000 (PHP-FPM 8.4)
   │
   └─ Internal Network: foodlab_net (bridge)
        ├── app         (php:8.4-fpm-alpine, storage_data rw)
        ├── queue       (php artisan queue:work redis --tries=3 --sleep=1 --max-time=3600)
        ├── mysql       (mysql:8.0, mysql_data)
        ├── redis       (redis:7.4-alpine, redis_data)
        └── meilisearch (getmeili/meilisearch:v1.12, meili_data)
```

### Services Summary

| Service | Image / Build | Command / Role | Volumes | Healthcheck |
| :--- | :--- | :--- | :--- | :--- |
| `frontend` | `./frontend/Dockerfile` (`target: production`) | `nginx:1.27-alpine` serving Vite `dist/` + reverse-proxying `/api` & `/storage` to `nginx:80` | — | `wget -qO- http://127.0.0.1/` (10s / 3s / 5 retries) |
| `nginx` | `docker/nginx/Dockerfile` (context `.`) | `nginx:1.27-alpine` serving `backend/public` + FastCGI to `app:9000` | `storage_data:/var/www/html/storage:ro` | None (`depends_on: app` healthy) |
| `app` | `./backend/Dockerfile` | `php-fpm` (PHP 8.4); runs `php artisan scout:bootstrap` on start | `storage_data:/var/www/html/storage`, `docker/php/php.ini` (`ro`) | `nc -z 127.0.0.1 9000` (5s / 3s / 10 retries / 10s start) |
| `queue` | `./backend/Dockerfile` | `php artisan queue:work redis --tries=3 --sleep=1 --max-time=3600` | `storage_data:/var/www/html/storage`, `docker/php/php.ini` (`ro`) | None (`depends_on: mysql, redis, meilisearch` healthy) |
| `mysql` | `mysql:8.0` | Primary relational database (`utf8mb4`) | `mysql_data:/var/lib/mysql` | `mysqladmin ping` (10s / 5s / 10 retries / 30s start) |
| `redis` | `redis:7.4-alpine` | `redis-server /usr/local/etc/redis/redis.conf` (cache, sessions, queue) | `redis_data:/data`, `docker/redis/redis.conf` (`ro`) | `redis-cli ping` (10s / 5s / 5 retries) |
| `meilisearch` | `getmeili/meilisearch:v1.12` | Full-text search engine (`MEILI_ENV=production`) | `meili_data:/meili_data` | `http://127.0.0.1:7700/health` (10s / 5s / 10 retries) |

### Key Config Files in Repo

- Orchestration: `docker-compose.prod.yml`
- Backend image & startup: `backend/Dockerfile`, `backend/docker-entrypoint.sh`, `docker/php/php.ini`
- Backend web server: `docker/nginx/Dockerfile`, `docker/nginx/default.conf`
- Frontend build & edge proxy: `frontend/Dockerfile`, `frontend/nginx.conf`
- Redis config: `docker/redis/redis.conf`

---

## 2. Coolify Service & Proxy Settings

1. **Build Pack / Compose Path**
   - Deploy from Git using **Docker Compose** with `docker-compose.prod.yml`.
2. **Domain / Port Mapping**
   - `frontend` is the **only** service with `expose: ["80"]`.
   - Point Coolify's public domain (FQDN, e.g., `https://erp.example.com`) to **`frontend` on port `80`**.
   - Do **not** expose `nginx`, `app`, `mysql`, `redis`, or `meilisearch` to public ports or domains.
3. **Health Check Endpoints**
   - External HTTP liveness check: `GET /api/health` (handled by `HealthController`, checks MySQL PDO + Redis Cache `put`/`get`; returns HTTP `200` when healthy or `503` when degraded).
   - Container-level healthchecks are already defined inside `docker-compose.prod.yml` for `app`, `frontend`, `mysql`, `redis`, and `meilisearch`.
4. **Upload & Request Limits**
   - `frontend/nginx.conf`: `client_max_body_size 10M;`
   - `docker/nginx/default.conf`: `client_max_body_size 10M;` (returns JSON `413` on `/api/*` overflow)
   - `docker/php/php.ini`: `upload_max_filesize = 10M`, `post_max_size = 10M`, `memory_limit = 512M`, `max_execution_time = 60`
   - `DOCUMENTS_MAX_SIZE_KB` default: `10240` (10 MB)
5. **Metrics Endpoint Watchout (`/api/metrics`)**
   - `GET /api/metrics` (`MetricsController`) is intentionally unauthenticated in `backend/routes/api.php` for Prometheus scraping. In production, restrict `/api/metrics` at Traefik/CDN/firewall level (or disable via `PROMETHEUS_ENABLED=false` once mapped in `x-backend-env`).

---

## 3. Environment Variables Reference

### A. Required Variables (`docker-compose.prod.yml` fails without these)

| Variable | Target | Notes |
| :--- | :--- | :--- |
| `APP_KEY` | `app`, `queue` | Laravel `base64:...` encryption key |
| `MYSQL_PASSWORD` | `app`, `queue`, `mysql` | Password for `MYSQL_USER` |
| `MYSQL_ROOT_PASSWORD` | `mysql` | Used by MySQL init & `mysqladmin ping` healthcheck |
| `MEILISEARCH_KEY` | `app`, `queue`, `meilisearch` | Master key for Meilisearch (`>= 16` bytes recommended) |

### B. Frontend Build-Time Arguments (Coolify **Build Variable**)

Because `frontend` compiles static assets during `docker build` (`npm run build`), changing these requires a **rebuild**, not a restart:

| Variable | Default | Notes |
| :--- | :--- | :--- |
| `VITE_API_BASE_URL` | `/api` | Keep `/api` when `frontend` and `nginx` share the same origin |
| `VITE_GOOGLE_MAP_API_KEY` | *(empty)* | Google Maps API key for CMO wilayah / competitor map features |
| `VITE_DEMO_GOOGLE_MAP_API_KEY` | *(empty)* | Optional demo Google Maps API key |

### C. Backend & Infrastructure Variables Currently Mapped in `x-backend-env`

| Variable | Default in `docker-compose.prod.yml` | Production Recommendation / Notes |
| :--- | :--- | :--- |
| `APP_NAME` | `"ERP FoodLab"` | Also influences default Redis/cache prefixes if not overridden |
| `APP_ENV` | `production` | Keep `production` (`viewApiDocs` Scramble gate is disabled outside `local`/`testing`) |
| `APP_DEBUG` | `false` | Always `false` in production |
| `APP_TIMEZONE` | `UTC` | Set explicitly if needed (e.g. `Asia/Jakarta` or keep `UTC`) |
| `APP_URL` | `http://localhost` | Set to public HTTPS URL (e.g. `https://erp.example.com`) |
| `LOG_CHANNEL` | `stderr` | Streams Laravel logs to container stderr for Coolify log viewer |
| `LOG_LEVEL` | `warning` | `warning` or `error` in production |
| `MYSQL_DATABASE` | `erp_foodlab` | Database name |
| `MYSQL_USER` | `foodlab` | App DB user |
| `CACHE_PREFIX` | `erp_foodlab_cache_` | Keep unique per environment/app |
| `SESSION_LIFETIME` | `120` | Minutes |
| `REDIS_PASSWORD` | `null` | **Watchout**: `docker/redis/redis.conf` has no `requirepass`; keep `null` unless `redis.conf` is updated too |
| `SCOUT_DRIVER` | `meilisearch` | Triggers `php artisan scout:bootstrap` on `app` container boot |
| `SCOUT_QUEUE` | `true` | Indexing jobs run on `queue` container |
| `DOCUMENTS_DISK` | `public` | Uses `storage_data` volume (or switch to `s3` + `private` for cloud object storage) |
| `DOCUMENTS_VISIBILITY` | `public` | `public` or `private` |
| `DOCUMENTS_MAX_SIZE_KB` | `10240` | Keep aligned with `nginx` (`10M`) and `php.ini` (`10M`) |
| `DOCUMENTS_TEMPORARY_URL_TTL` | `15` | Signed URL TTL in minutes (for `private` cloud disks) |
| `CORS_ALLOWED_ORIGINS` | `*` | **Override in prod!** Set to exact origin(s), e.g. `https://erp.example.com` |
| `MIDTRANS_IS_PRODUCTION` | `false` | Set `true` for live Midtrans payments |
| `MIDTRANS_SERVER_KEY` / `MIDTRANS_CLIENT_KEY` / `MIDTRANS_SIGNATURE_SECRET_KEY` | *(empty)* | Live Midtrans credentials (used when `MIDTRANS_IS_PRODUCTION=true`) |
| `MIDTRANS_SANDBOX_SERVER_KEY` / `MIDTRANS_SANDBOX_CLIENT_KEY` / `MIDTRANS_SANDBOX_SIGNATURE_SECRET_KEY` | *(empty)* | Sandbox credentials (used when `MIDTRANS_IS_PRODUCTION=false`) |
| `MIDTRANS_DEFAULT_BANK` | `mandiri` | Default VA bank |
| `MIDTRANS_EXPIRY_MINUTES` | `10` | VA/payment expiry |
| `GOOGLE_CALENDAR_API_KEY` | *(empty)* | Optional; falls back to public `.ics` feed when empty |
| `HOLIDAYS_GOOGLE_CALENDAR_ID` | `id.indonesian#holiday@group.v.calendar.google.com` | Indonesian public holiday calendar |
| `HOLIDAYS_GOOGLE_ICS_URL` | Google public `.ics` URL | Fallback feed |
| `HOLIDAYS_TIMEOUT_SECONDS` | `15` | HTTP timeout |
| `WHATSAPP_ENABLED` | `false` | Meta WhatsApp Cloud API toggle |
| `WHATSAPP_GRAPH_VERSION` | `v22.0` | Graph API version |
| `WHATSAPP_BASE_URL` | `https://graph.facebook.com` | Graph API base URL |
| `WHATSAPP_ACCESS_TOKEN` / `WHATSAPP_APP_SECRET` / `WHATSAPP_WEBHOOK_VERIFY_TOKEN` | *(empty)* | Meta WhatsApp credentials & webhook verification |
| `WHATSAPP_PHONE_NUMBER_ID` / `WHATSAPP_BUSINESS_ACCOUNT_ID` | *(empty)* | Meta WhatsApp account IDs |
| `WHATSAPP_DEFAULT_COUNTRY_CODE` | `62` | Indonesia default |
| `WHATSAPP_DEFAULT_LANGUAGE` | `id` | Template default language |

### D. Watchout: Env Vars Used in Laravel That Are Missing from `x-backend-env`

Because `.dockerignore` and `backend/.dockerignore` exclude `.env`, the built image has no `.env` file. On container startup, `backend/docker-entrypoint.sh` copies `/var/www/html/.env.example` to `/var/www/html/.env`. Any Coolify environment variable **not** forwarded under `x-backend-env` in `docker-compose.prod.yml` will **not** enter the `app` or `queue` containers and will silently fall back to `backend/.env.example` defaults:

- **Email / Hostinger Mail API** (`config/mail.php`, `HostingerMailService`, `TransactionalEmailService`):
  - `MAIL_MAILER` (falls back to `log` in `.env.example`!)
  - `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`
  - `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `MAIL_REPLY_TO_ADDRESS`
  - `HOSTINGER_EMAIL_API_TOKEN`, `HOSTINGER_EMAIL_MAILBOX_ID`, `HOSTINGER_EMAIL_DISPLAY_NAME`
- **Frontend Link Generation** (`config/app.php`, `TransactionalEmailService`):
  - `FRONTEND_URL` (falls back to `http://localhost:5173` in `.env.example`!)
- **Other Configs**:
  - `CORS_ALLOWED_ORIGIN_PATTERNS` (`config/cors.php`)
  - `WHATSAPP_TIMEOUT_SECONDS` (`config/whatsapp.php`)
  - `PROMETHEUS_ENABLED`, `PROMETHEUS_NAMESPACE` (`config/prometheus.php`)

> **Rule:** Whenever you need any of the variables above in production, add them to `x-backend-env` in `docker-compose.prod.yml` before relying on them in Coolify's Environment Variables UI.

---

## 4. Post-Deployment Commands (First Boot & Releases)

`backend/docker-entrypoint.sh` runs `php artisan scout:bootstrap` automatically when `app` boots, but it does **not** run database migrations or seeders. After each production deployment (matching `Makefile` `deploy`), run inside `app`:

```bash
php artisan migrate --force
php artisan db:seed --class=EnsureRbacSeeder --force
php artisan db:seed --class=WilayahSeeder --force
php artisan cache:forget erp_foodlab:wilayah:provinsi:list
php artisan scout:sync-index-settings
php artisan scout:bootstrap --force-import   # imports ExpenseItem, Item, Packet, Employee, LabSample
php artisan optimize
php artisan queue:restart
```

*(Note: `docker-compose.prod.yml` does not include a Laravel scheduler container; `routes/console.php` currently only defines the default `inspire` command.)*

---

## 5. Rules & Watchouts When Deploying Another Service on the Same Coolify Server

If you deploy another app, API, staging environment, or microservice using the **same Coolify instance and VPS**, follow these rules strictly to prevent outages, cross-app traffic hijacking, or data loss.

### 1. Never Deploy `docker-compose.yml` (Dev) on the Server
- `docker-compose.yml` hardcodes global `container_name: erp_foodlab_*` and binds host ports `5173`, `8000`, `3306`, `6379`, `7700`, `9090`, and `3000`.
- `docker-compose.prod.yml` intentionally omits `container_name` and binds **zero** host ports. Keep it that way for both ERP FoodLab and any new service.

### 2. Avoid Generic Service Name Collisions on Coolify's Shared `coolify` Network (CRITICAL)
- Inside `docker-compose.prod.yml`, internal routing relies on generic service names:
  - `frontend/nginx.conf` proxies `/api` and `/storage` to `http://nginx:80`
  - `docker/nginx/default.conf` proxies PHP to `app:9000`
  - `app` and `queue` connect to `mysql:3306`, `redis:6379`, and `http://meilisearch:7700`
- **Watchout:** If you enable Coolify's **"Connect To Predefined Network"** (`coolify` network) on multiple Docker Compose stacks on the same server, every container attached to `coolify` becomes resolvable on that shared network by its service name (`nginx`, `app`, `redis`, `mysql`, `frontend`, `meilisearch`). If the second service also uses generic names like `nginx`, `app`, `redis`, or `mysql` on the shared `coolify` network, Docker DNS (`127.0.0.11`) can route traffic or database/Redis calls to the **wrong application**.
- **Rule:**
  - Keep `foodlab_net` isolated as the stack's private bridge network. Only `frontend` needs proxy reachability from Traefik; do **not** attach `mysql`, `redis`, `meilisearch`, `app`, `nginx`, or `queue` to a shared multi-app Docker network.
  - For any new Compose stack on the same server, either disable connecting internal services to the shared `coolify` network or prefix internal service names uniquely (e.g., `svc2_app`, `svc2_nginx`, `svc2_redis`, `svc2_mysql`).

### 3. Keep `COMPOSE_PROJECT_NAME` & Coolify Resources Separate
- **Rule:** Deploy the second service as a separate Coolify Application/Resource with its own directory and project name (never reuse `erp_foodlab`). Reusing a project name causes Compose to adopt, overwrite, or collide with `mysql_data`, `redis_data`, `meili_data`, `storage_data`, and `foodlab_net`.

### 4. Host Port & Traefik Domain Discipline
- Coolify's Traefik reverse proxy owns host ports `80` and `443` server-wide.
- **Rule:**
  - Never bind `ports: "80:80"` or `"443:443"` in the new service's Compose file—use `expose:` and let Coolify/Traefik terminate TLS and route by FQDN.
  - Assign a distinct domain/subdomain to every service in Coolify so Traefik host rules never conflict.
  - Do not bind standard database/cache ports (`3306`, `5432`, `6379`, `7700`) directly on `0.0.0.0` of the host; if host access is needed for debugging, bind to `127.0.0.1:<unique_port>` or use SSH tunneling / Coolify terminal.

### 5. Do Not Share ERP FoodLab's Redis, MySQL, or Meilisearch Without Hardening
- **Redis (`docker/redis/redis.conf`) watchouts:**
  - Currently configured with `protected-mode no`, **no password (`requirepass` not set)**, `maxmemory 256mb`, and `maxmemory-policy allkeys-lru`.
  - Because Laravel uses this single Redis instance for **cache, sessions, AND queues** (`CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`), sharing it with another service risks:
    1. Evicting active ERP user sessions or queued jobs under `allkeys-lru` when the 256 MB cap is hit.
    2. Key/prefix collisions or unauthorized access if placed on a shared network.
  - **Rule:** Give the second service its own dedicated Redis/DB/Search containers (or at minimum separate DBs/instances with authentication enabled).

### 6. CPU, RAM, and Build Contention on the Same VPS
- **ERP FoodLab baseline footprint (7 containers):** `mysql:8.0`, `meilisearch:v1.12`, `redis:7.4-alpine` (`256mb` cap), `app` (`php-fpm` with `memory_limit = 512M`), `queue` (`memory_limit = 512M`), `nginx`, and `frontend`.
- **Watchout during deployments:** Coolify builds images on the target server by default. Running `npm ci` + `vite build`, `composer install`, or heavy builds for another service on the same live VPS can spike CPU/RAM and cause OOM kills on `mysql`, `meilisearch`, or `php-fpm` (or trigger healthcheck timeouts).
- **Rule:**
  - Monitor host RAM + swap (`free -h`) before adding another stack; configure swap or offload builds to CI (e.g. GitHub Actions -> GHCR) and have Coolify pull pre-built images if RAM is tight.
  - Leave headroom so `mysql` (`start_period: 30s`) and `meilisearch` do not fail healthchecks during concurrent deploys.

### 7. Disk Space, Docker Log Rotation & Volume Safety
- **Log rotation watchout:** `docker-compose.prod.yml` sets `LOG_CHANNEL=stderr` and leaves Docker's logging driver to the host daemon default. Without `/etc/docker/daemon.json` log rotation (`max-size` / `max-file`), combined container logs from multiple Coolify services can silently fill `/` on the VPS and corrupt or halt `mysql` and `meilisearch`.
- **Persistent volume safety (`mysql_data`, `storage_data`, `redis_data`, `meili_data`):**
  - `storage_data` holds all uploaded ERP documents (`DOCUMENTS_DISK=public`), and `mysql_data` holds all ERP data.
  - **Rule:** When cleaning up disk space for a second service, **never** run `docker compose down -v` or `docker system prune --volumes` on the host. Use `docker image prune` / `docker builder prune` selectively instead.
  - Configure automated off-host backups (e.g., Coolify S3 backup for `mysql_data` and `storage_data`) before introducing additional services on the same machine.

### 8. Security & Secrets Isolation
- Never reuse `APP_KEY`, database passwords, `MEILISEARCH_KEY`, Midtrans keys, or WhatsApp secrets across services.
- Set `CORS_ALLOWED_ORIGINS` to the exact production frontend URL (avoid leaving the fallback `*` in production).
- Keep `APP_DEBUG=false` and `opcache` / PHP settings isolated per service. Note that `docker/php/php.ini` currently has `opcache.validate_timestamps = 1` and `opcache.revalidate_freq = 0`; if you tune OPcache later for performance, remember container restarts/rebuilds are required for PHP changes to take effect.
