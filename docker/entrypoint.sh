#!/bin/sh
set -e

cd /var/www/html

export RUN_SCHEDULER="${RUN_SCHEDULER:-true}"
export RUN_QUEUE_WORKER="${RUN_QUEUE_WORKER:-true}"

mkdir -p \
    storage/app/private \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache

if [ ! -L public/storage ]; then
    php artisan storage:link --no-interaction
fi

if [ "${DB_CONNECTION:-sqlite}" = "mysql" ] || [ "${DB_CONNECTION:-sqlite}" = "mariadb" ]; then
    echo "Waiting for database (${DB_HOST:-127.0.0.1}:${DB_PORT:-3306})..."
    php -r '
        $host = getenv("DB_HOST") ?: "127.0.0.1";
        $port = getenv("DB_PORT") ?: "3306";
        $db   = getenv("DB_DATABASE") ?: "";
        $user = getenv("DB_USERNAME") ?: "";
        $pass = getenv("DB_PASSWORD") ?: "";
        $dsn  = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
        $maxAttempts = 30;
        for ($i = 1; $i <= $maxAttempts; $i++) {
            try {
                new PDO($dsn, $user, $pass, [PDO::ATTR_TIMEOUT => 3]);
                exit(0);
            } catch (Throwable $e) {
                if ($i === $maxAttempts) {
                    fwrite(STDERR, "Database connection failed after {$maxAttempts} attempts: " . $e->getMessage() . "\n");
                    exit(1);
                }
                sleep(2);
            }
        }
    '
fi

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan migrate --force --no-interaction
fi

if [ "${RUN_SEEDERS:-if-empty}" = "true" ]; then
    php artisan db:seed --force --no-interaction
elif [ "${RUN_SEEDERS:-if-empty}" = "if-empty" ]; then
    USER_COUNT=$(php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo Illuminate\Support\Facades\Schema::hasTable("users")
            ? Illuminate\Support\Facades\DB::table("users")->count()
            : 0;
    ')
    if [ "${USER_COUNT:-1}" = "0" ]; then
        echo "Empty database detected; running initial database seeders..."
        php artisan db:seed --force --no-interaction
    fi
fi

php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction

if [ "${RUN_ERP_SYNC:-true}" = "true" ] && [ "${ERP_SYNC_ENABLED:-false}" = "true" ] && [ -n "${ERP_SYNC_SECRET:-}" ]; then
    echo "Running initial ERP master-data sync..."
    if [ "${ERP_SYNC_DEACTIVATE_UNLINKED:-false}" = "true" ]; then
        php artisan erp:sync-master-data --deactivate-unlinked --no-interaction || echo "Warning: Initial ERP sync failed; scheduled sync will retry."
    else
        php artisan erp:sync-master-data --no-interaction || echo "Warning: Initial ERP sync failed; scheduled sync will retry."
    fi
fi

exec "$@"
