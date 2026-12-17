<?php

declare(strict_types=1);

/**
 * Consolidated local development setup script for CBMS (pos_foodlab).
 *
 * Usage:
 *   php setup-dev.php [options]
 *   composer setup [-- options]
 */
final class DevSetup
{
    private const MIN_PHP_VERSION = '8.3.0';

    private const MIN_NODE_MAJOR = 22;

    /** @var list<string> */
    private const REQUIRED_EXTENSIONS = [
        'ctype',
        'curl',
        'dom',
        'exif',
        'fileinfo',
        'filter',
        'gd',
        'hash',
        'iconv',
        'intl',
        'json',
        'libxml',
        'mbstring',
        'openssl',
        'pcre',
        'pdo_mysql',
        'session',
        'tokenizer',
        'xml',
        'xmlreader',
        'zip',
    ];

    private const DEMO_PASSWORD = 'Demo@2026';

    /** @var list<string> */
    private const DEMO_USERNAMES = [
        'admin',
        'manajerholding',
        'owner',
        'spvproduksi',
        'spvpacking',
        'spvpengiriman',
        'spv1',
        'tes.spv',
        'rangga',
        'dewi',
        'yusuf',
    ];

    /** @var array<string, mixed> */
    private array $options = [
        'fresh' => false,
        'seed' => false,
        'scale' => null,
        'reset-env' => false,
        'reset-passwords' => false,
        'keep-passwords' => false,
        'skip-install' => false,
        'skip-build' => false,
        'no-test-db' => false,
        'no-interaction' => false,
        'help' => false,
        'url' => null,
        'db-host' => null,
        'db-port' => null,
        'db-name' => null,
        'db-user' => null,
        'db-password' => null,
    ];

    public function __construct(private readonly string $rootDir) {}

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        chdir($this->rootDir);

        try {
            $this->parseArgs($argv);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            $this->printUsage();

            return 1;
        }

        if ($this->options['help']) {
            $this->printUsage();

            return 0;
        }

        $this->banner('CBMS (pos_foodlab) — Consolidated Development Setup');

        $this->step('1/7', 'Checking prerequisites');
        $this->checkPrerequisites();

        $this->step('2/7', 'Configuring .env');
        $this->ensureEnvFile();
        $env = $this->readEnvFile($this->rootDir.'/.env');

        $this->step('3/7', 'Installing PHP and Node dependencies');
        $this->installDependencies();

        $this->step('4/7', 'Preparing application key and storage link');
        $this->prepareApplication($env);
        $env = $this->readEnvFile($this->rootDir.'/.env');

        $this->step('5/7', 'Ensuring MySQL databases exist');
        $this->ensureDatabases($env);

        $this->step('6/7', 'Running migrations and seeders');
        $this->migrateAndSeed($env);

        $this->step('7/7', 'Building frontend assets and caching views');
        $this->buildAndCache();

        $this->printSummary($env);

        return 0;
    }

    /** @param list<string> $argv */
    private function parseArgs(array $argv): void
    {
        $valueFlags = ['scale', 'url', 'db-host', 'db-port', 'db-name', 'db-user', 'db-password'];
        $boolFlags = ['fresh', 'seed', 'reset-env', 'reset-passwords', 'keep-passwords', 'skip-install', 'skip-build', 'no-test-db', 'no-interaction', 'help'];

        $args = array_slice($argv, 1);
        $count = count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];

            if ($arg === '-h') {
                $this->options['help'] = true;

                continue;
            }

            if ($arg === '-n') {
                $this->options['no-interaction'] = true;

                continue;
            }

            if (! str_starts_with($arg, '--')) {
                throw new InvalidArgumentException("Unknown argument: {$arg}");
            }

            $body = substr($arg, 2);
            $value = null;

            if (str_contains($body, '=')) {
                [$name, $value] = explode('=', $body, 2);
            } else {
                $name = $body;
            }

            if (in_array($name, $boolFlags, true)) {
                if ($value !== null) {
                    throw new InvalidArgumentException("Flag --{$name} does not accept a value.");
                }
                $this->options[$name] = true;

                continue;
            }

            if (in_array($name, $valueFlags, true)) {
                if ($value === null) {
                    if ($i + 1 >= $count) {
                        throw new InvalidArgumentException("Flag --{$name} requires a value.");
                    }
                    $value = $args[++$i];
                }

                if ($name === 'scale') {
                    if (! ctype_digit($value) || (int) $value < 1) {
                        throw new InvalidArgumentException('--scale must be an integer >= 1.');
                    }
                    $this->options['scale'] = (int) $value;
                } else {
                    $this->options[$name] = $value;
                }

                continue;
            }

            throw new InvalidArgumentException("Unknown option: --{$name}");
        }
    }

    private function checkPrerequisites(): void
    {
        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '<')) {
            throw new RuntimeException('PHP '.self::MIN_PHP_VERSION.'+ is required; found '.PHP_VERSION.'.');
        }
        $this->info('PHP '.PHP_VERSION.' ('.PHP_BINARY.')');

        $missingExt = array_values(array_filter(
            self::REQUIRED_EXTENSIONS,
            static fn (string $ext): bool => ! extension_loaded($ext),
        ));

        if ($missingExt !== []) {
            throw new RuntimeException('Missing required PHP extensions: '.implode(', ', $missingExt));
        }
        $this->info('All required PHP extensions loaded.');

        if (! $this->options['skip-install']) {
            $this->requireCommand('composer', 'Composer 2 is required on PATH.');
        }

        if (! $this->options['skip-install'] || ! $this->options['skip-build']) {
            $this->requireCommand('node', 'Node.js '.self::MIN_NODE_MAJOR.'+ is required on PATH.');
            $this->requireCommand('npm', 'npm is required on PATH.');

            $nodeVersion = trim((string) shell_exec('node -v 2>&1'));
            if (preg_match('/^v(\d+)/', $nodeVersion, $matches) === 1 && (int) $matches[1] < self::MIN_NODE_MAJOR) {
                $this->warn("Node.js {$nodeVersion} detected; Node.js ".self::MIN_NODE_MAJOR.'+ is recommended.');
            } else {
                $this->info("Node.js {$nodeVersion}");
            }
        }
    }

    private function ensureEnvFile(): void
    {
        $envPath = $this->rootDir.'/.env';
        $templatePath = is_file($this->rootDir.'/06-env.example')
            ? $this->rootDir.'/06-env.example'
            : $this->rootDir.'/.env.example';

        if (! is_file($templatePath)) {
            throw new RuntimeException('Environment template (06-env.example or .env.example) not found.');
        }

        $created = false;

        if (! is_file($envPath) || $this->options['reset-env']) {
            if (is_file($envPath) && $this->options['reset-env']) {
                $backupPath = $this->rootDir.'/.env.backup';
                copy($envPath, $backupPath);
                $this->info('Backed up existing .env to .env.backup.');
            }

            if (! copy($templatePath, $envPath)) {
                throw new RuntimeException("Failed to copy {$templatePath} to .env.");
            }
            $created = true;
            $this->info('Created .env from '.basename($templatePath).'.');
        } else {
            $this->info('Existing .env found; preserving current configuration.');
        }

        $updates = [];

        if ($created) {
            $updates = [
                'APP_ENV' => 'local',
                'APP_KEY' => '',
                'APP_DEBUG' => 'true',
                'APP_URL' => $this->options['url'] ?? 'https://pos_foodlab.test',
                'APP_TIMEZONE' => 'Asia/Jakarta',
                'LOG_LEVEL' => 'debug',
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => $this->options['db-host'] ?? '127.0.0.1',
                'DB_PORT' => $this->options['db-port'] ?? '3306',
                'DB_DATABASE' => $this->options['db-name'] ?? 'pos_foodlab',
                'DB_USERNAME' => $this->options['db-user'] ?? 'root',
                'DB_PASSWORD' => $this->options['db-password'] ?? '',
                'DB_TIMEZONE' => '+07:00',
                'SESSION_DRIVER' => 'file',
                'SESSION_SECURE_COOKIE' => 'false',
                'MAIL_FROM_ADDRESS' => '"noreply@pos-foodlab.test"',
                'REVIEW_BANNER' => 'false',
                'REVIEW_OPEN_LOGIN' => 'true',
                'REVIEW_DEMO_FACE_BYPASS' => 'true',
            ];
        } else {
            $current = $this->readEnvFile($envPath);

            if ($this->isPlaceholder($current['APP_KEY'] ?? '')) {
                $updates['APP_KEY'] = '';
            }
            if ($this->isPlaceholder($current['DB_DATABASE'] ?? '')) {
                $updates['DB_DATABASE'] = $this->options['db-name'] ?? 'pos_foodlab';
            }
            if ($this->isPlaceholder($current['DB_USERNAME'] ?? '')) {
                $updates['DB_USERNAME'] = $this->options['db-user'] ?? 'root';
            }
            if ($this->isPlaceholder($current['DB_PASSWORD'] ?? '')) {
                $updates['DB_PASSWORD'] = $this->options['db-password'] ?? '';
            }
            if ($this->isPlaceholder($current['MAIL_FROM_ADDRESS'] ?? '')) {
                $updates['MAIL_FROM_ADDRESS'] = '"noreply@pos-foodlab.test"';
            }

            $overrideMap = [
                'url' => 'APP_URL',
                'db-host' => 'DB_HOST',
                'db-port' => 'DB_PORT',
                'db-name' => 'DB_DATABASE',
                'db-user' => 'DB_USERNAME',
                'db-password' => 'DB_PASSWORD',
            ];

            foreach ($overrideMap as $optKey => $envKey) {
                if ($this->options[$optKey] !== null) {
                    $updates[$envKey] = (string) $this->options[$optKey];
                }
            }
        }

        if ($updates !== []) {
            $this->updateEnvFile($envPath, $updates);
            $this->info('Updated .env values: '.implode(', ', array_keys($updates)).'.');
        }
    }

    private function installDependencies(): void
    {
        if ($this->options['skip-install']) {
            $this->info('Skipped (--skip-install).');

            return;
        }

        $composerCmd = 'composer install --prefer-dist';
        if ($this->options['no-interaction']) {
            $composerCmd .= ' --no-interaction';
        }
        $this->runCommand($composerCmd);

        $this->installNodeDependencies();
    }

    private function installNodeDependencies(): void
    {
        $lockPath = $this->rootDir.'/package-lock.json';
        $hasLock = is_file($lockPath);
        $hasNodeModules = is_dir($this->rootDir.'/node_modules');
        $markerPath = $this->rootDir.'/node_modules/.setup-lock-hash';
        $lockHash = $hasLock ? hash_file('sha256', $lockPath) : null;

        if ($hasNodeModules && is_file($this->rootDir.'/node_modules/.package-lock.json')) {
            $hashMatches = $lockHash === null
                || ! is_file($markerPath)
                || trim((string) file_get_contents($markerPath)) === $lockHash;

            if ($hashMatches && $this->nodeDependenciesSatisfied()) {
                if ($lockHash !== null && ! is_file($markerPath)) {
                    @file_put_contents($markerPath, $lockHash);
                }
                $this->info('Node dependencies already installed and up to date.');

                return;
            }
        }

        if ($hasLock && ! $hasNodeModules) {
            $this->info('> npm ci --no-audit --no-fund');
            passthru('npm ci --no-audit --no-fund', $npmExit);

            if ($npmExit === 0) {
                if ($lockHash !== null) {
                    @file_put_contents($markerPath, $lockHash);
                }

                return;
            }

            $this->warn('npm ci failed (often due to a locked native binary on Windows); falling back to npm install...');
        }

        $cmd = 'npm install --no-audit --no-fund';
        $this->info("> {$cmd}");
        passthru($cmd, $installExit);

        if ($installExit !== 0) {
            throw new RuntimeException(
                "Command failed with exit code {$installExit}: {$cmd}. "
                .'On Windows, if a .node binary (such as tailwindcss-oxide) is locked with EPERM/EBUSY, '
                .'close running Vite watchers or IDE Tailwind language servers and re-run, or pass --skip-install if node_modules is already complete.'
            );
        }

        if ($lockHash !== null && is_dir($this->rootDir.'/node_modules')) {
            @file_put_contents($markerPath, $lockHash);
        }
    }

    private function nodeDependenciesSatisfied(): bool
    {
        $probe = PHP_OS_FAMILY === 'Windows'
            ? 'npm ls --depth=0 >NUL 2>NUL'
            : 'npm ls --depth=0 >/dev/null 2>&1';

        passthru($probe, $code);

        return $code === 0;
    }

    /** @param array<string, string> $env */
    private function prepareApplication(array $env): void
    {
        $requiredDirs = [
            'storage/app/private',
            'storage/app/public',
            'storage/framework/cache/data',
            'storage/framework/sessions',
            'storage/framework/views',
            'storage/logs',
            'bootstrap/cache',
        ];

        foreach ($requiredDirs as $dir) {
            $fullPath = $this->rootDir.'/'.$dir;
            if (! is_dir($fullPath) && ! mkdir($fullPath, 0775, true) && ! is_dir($fullPath)) {
                throw new RuntimeException("Failed to create directory: {$dir}");
            }
        }

        $appKey = $env['APP_KEY'] ?? '';
        if ($appKey === '' || $this->isPlaceholder($appKey)) {
            $this->runArtisan('key:generate --force');
        } else {
            $this->info('APP_KEY already set.');
        }

        $publicStorage = $this->rootDir.'/public/storage';
        if (! file_exists($publicStorage) && ! is_link($publicStorage)) {
            $this->runArtisan('storage:link');
        } else {
            $this->info('public/storage link already exists.');
        }
    }

    /** @param array<string, string> $env */
    private function ensureDatabases(array $env): void
    {
        $connection = $env['DB_CONNECTION'] ?? 'mysql';
        if ($connection !== 'mysql') {
            throw new RuntimeException("DB_CONNECTION={$connection} is not supported. MySQL 8 or MariaDB 11 is required.");
        }

        $dbName = $env['DB_DATABASE'] ?? 'pos_foodlab';
        if ($dbName === '' || $this->isPlaceholder($dbName)) {
            throw new RuntimeException('DB_DATABASE in .env is empty or invalid.');
        }

        $pdo = $this->connectMysql($env);
        $this->createDatabaseIfMissing($pdo, $dbName);

        if (! $this->options['no-test-db']) {
            $testDb = $this->resolveTestDatabaseName();
            if ($testDb !== null && $testDb !== $dbName && str_ends_with($testDb, '_test')) {
                $this->createDatabaseIfMissing($pdo, $testDb);
            }
        }
    }

    /** @param array<string, string> $env */
    private function migrateAndSeed(array $env): void
    {
        if (($env['APP_ENV'] ?? 'local') === 'production') {
            throw new RuntimeException('Refusing to run dev setup seeding when APP_ENV=production.');
        }

        $scale = $this->options['scale'];
        $restoreEnv = null;

        if ($scale !== null) {
            $previous = getenv('DEV_SEED_SCALE');
            $restoreEnv = $previous === false ? null : $previous;
            putenv("DEV_SEED_SCALE={$scale}");
        }

        try {
            if ($this->options['fresh']) {
                $this->info('Running fresh migration and seeding...');
                $this->runArtisan('migrate:fresh --seed --force');

                return;
            }

            $this->runArtisan('migrate --force');

            $pdo = $this->connectMysql($env, $env['DB_DATABASE'] ?? 'pos_foodlab');
            $userCount = $this->countUsers($pdo);

            if ($userCount === 0) {
                $this->info('Empty database detected; running initial seed...');
                $this->runArtisan('db:seed --force');
            } elseif ($this->options['seed'] || $scale !== null) {
                $cmd = 'dev:seed --force';
                if ($scale !== null) {
                    $cmd .= " --scale={$scale}";
                }
                $this->info('Rebuilding dummy development data...');
                $this->runArtisan($cmd);
            } else {
                $this->info("Existing database has {$userCount} user(s); skipping seed to preserve data (use --fresh or --seed to re-seed).");
            }

            $this->ensureDevPasswords($pdo);
        } finally {
            if ($scale !== null) {
                putenv($restoreEnv === null ? 'DEV_SEED_SCALE' : "DEV_SEED_SCALE={$restoreEnv}");
            }
        }
    }

    private function buildAndCache(): void
    {
        if ($this->options['skip-build']) {
            $this->info('Asset build skipped (--skip-build).');
        } else {
            $this->runCommand('npm run build');
        }

        $this->runArtisan('optimize:clear');
        $this->runArtisan('view:cache');
    }

    /** @param array<string, string> $env */
    private function printSummary(array $env): void
    {
        $appUrl = rtrim($env['APP_URL'] ?? 'https://pos_foodlab.test', '/');
        $dbName = $env['DB_DATABASE'] ?? 'pos_foodlab';

        echo "\n";
        $this->banner('Development Setup Complete');
        echo "  App URL      : {$appUrl}\n";
        echo "  Database     : {$dbName} (MySQL @ ".($env['DB_HOST'] ?? '127.0.0.1').':'.($env['DB_PORT'] ?? '3306').")\n";
        echo "\n";
        echo "  Key URLs:\n";
        echo "    {$appUrl}/                 Module & demo account overview (includes daily kasir credentials)\n";
        echo "    {$appUrl}/staff/login      Staff / Admin / SPV PT login (redirects to /admin)\n";
        echo "    {$appUrl}/pos/login        Cashier POS & SPV Regional login\n";
        echo "    {$appUrl}/admin            Filament Admin Panel\n";
        echo "    {$appUrl}/pos/dev/enroll-face  Face enrollment (when logged in as admin)\n";
        echo "\n";
        echo "  Seeded Demo Accounts (password: Demo@2026):\n";
        echo "    Staff / Admin : admin, manajerholding, owner, spvproduksi, spvpacking, spvpengiriman\n";
        echo "    Shared PT     : holding.staff, produksi.staff, packing.staff, pengiriman.staff, penjualan.staff\n";
        echo "    SPV Regional  : spv1 (Wilayah 1 - face required), tes.spv (Wilayah 2 - demo face bypass)\n";
        echo "    Shared Outlet : kotabaru.pos, terban.pos, demangan.pos, caturtunggal.pos, condongcatur.pos, maguwoharjo.pos\n";
        echo "\n";
        echo "  Useful Commands:\n";
        echo "    npm run dev                    Watch & compile React/CSS assets while developing\n";
        echo "    php artisan schedule:work      Run scheduled tasks locally (auto-order & daily credentials)\n";
        echo "    php artisan dev:seed 2         Rebuild dummy dataset at 2x scale\n";
        echo "    php artisan test               Run PHPUnit test suite (uses erpkopibooth_test)\n";
        echo "\n";
    }

    private function printUsage(): void
    {
        echo <<<'TEXT'

CBMS (pos_foodlab) Consolidated Development Setup

Usage:
  php setup-dev.php [options]
  composer setup [-- options]

Options:
  --fresh              Drop all tables and re-run migrations + seeders
  --seed               Rebuild dummy data via dev:seed even if database already has data
  --scale=<N>          Integer multiplier >= 1 for DevelopmentSeeder (sets DEV_SEED_SCALE)
  --reset-env          Recreate .env from 06-env.example (backs up existing .env to .env.backup)
  --reset-passwords    Reset all seeded demo & shared passwords to Demo@2026
  --keep-passwords     Preserve existing admin/user passwords without resetting to Demo@2026
  --skip-install       Skip composer install and npm ci
  --skip-build         Skip npm run build
  --no-test-db         Skip creating the PHPUnit test database (erpkopibooth_test)
  --url=<url>          Set APP_URL in .env (default on new .env: https://pos_foodlab.test)
  --db-host=<host>     Set DB_HOST in .env
  --db-port=<port>     Set DB_PORT in .env
  --db-name=<name>     Set DB_DATABASE in .env
  --db-user=<user>     Set DB_USERNAME in .env
  --db-password=<pwd>  Set DB_PASSWORD in .env
  -n, --no-interaction Run Composer non-interactively
  -h, --help           Show this help message

TEXT;
    }

    /** @param array<string, string> $env */
    private function connectMysql(array $env, ?string $database = null): PDO
    {
        $host = $env['DB_HOST'] ?? '127.0.0.1';
        $port = $env['DB_PORT'] ?? '3306';
        $user = $env['DB_USERNAME'] ?? 'root';
        $pass = $env['DB_PASSWORD'] ?? '';

        $dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
        if ($database !== null) {
            $dsn .= ";dbname={$database}";
        }

        try {
            return new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException(
                "Could not connect to MySQL at {$host}:{$port} as '{$user}'. Ensure MySQL/Laragon is running and DB_* values in .env are correct. Details: ".$e->getMessage(),
                previous: $e,
            );
        }
    }

    private function createDatabaseIfMissing(PDO $pdo, string $database): void
    {
        $escaped = str_replace('`', '``', $database);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$escaped}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->info("Database ready: {$database}");
    }

    private function countUsers(PDO $pdo): int
    {
        $exists = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        if ($exists === false) {
            return 0;
        }

        return (int) $pdo->query('SELECT COUNT(*) FROM `users`')->fetchColumn();
    }

    private function ensureDevPasswords(PDO $pdo): void
    {
        if ($this->options['keep-passwords']) {
            return;
        }

        $hash = password_hash(self::DEMO_PASSWORD, PASSWORD_BCRYPT, ['cost' => 12]);

        if ($this->options['reset-passwords']) {
            $placeholders = implode(', ', array_fill(0, count(self::DEMO_USERNAMES), '?'));
            $stmt = $pdo->prepare(
                "UPDATE `users` SET `password` = ?, `is_active` = 1, `must_change_password` = 0, `updated_at` = NOW()
                 WHERE `username` IN ({$placeholders})
                    OR `username` LIKE 'dm.kasir%'
                    OR `username` LIKE 'w2.kasir%'
                    OR `username` LIKE 'dev.kasir%'"
            );
            $stmt->execute(array_merge([$hash], self::DEMO_USERNAMES));

            $pdo->prepare('UPDATE `companies` SET `shared_password` = ?, `updated_at` = NOW() WHERE `shared_username` IS NOT NULL')
                ->execute([$hash]);
            $pdo->prepare('UPDATE `outlets` SET `shared_password` = ?, `updated_at` = NOW() WHERE `shared_username` IS NOT NULL')
                ->execute([$hash]);

            $this->ensureAdminRole($pdo);
            $this->info('Reset all seeded demo & shared passwords to '.self::DEMO_PASSWORD.'.');

            return;
        }

        $stmt = $pdo->prepare('SELECT `id`, `password`, `is_active`, `must_change_password` FROM `users` WHERE `username` = ? LIMIT 1');
        $stmt->execute(['admin']);
        $admin = $stmt->fetch();

        if ($admin === false) {
            $this->ensureAdminRole($pdo);
            $this->info("Created missing 'admin' account with password ".self::DEMO_PASSWORD.'.');

            return;
        }

        $needsPasswordReset = ! password_verify(self::DEMO_PASSWORD, (string) $admin['password']);
        $needsStatusReset = ! (bool) $admin['is_active'] || (bool) $admin['must_change_password'];

        if ($needsPasswordReset || $needsStatusReset) {
            $pdo->prepare('UPDATE `users` SET `password` = ?, `is_active` = 1, `must_change_password` = 0, `updated_at` = NOW() WHERE `id` = ?')
                ->execute([$hash, $admin['id']]);
            $this->info("Reset local 'admin' password to ".self::DEMO_PASSWORD.' (pass --keep-passwords to preserve custom passwords).');
        }

        $this->ensureAdminRole($pdo);

        $otherDemo = ['manajerholding', 'owner', 'spvproduksi', 'spvpacking', 'spvpengiriman', 'spv1', 'tes.spv'];
        $placeholders = implode(', ', array_fill(0, count($otherDemo), '?'));
        $checkStmt = $pdo->prepare("SELECT `username`, `password` FROM `users` WHERE `username` IN ({$placeholders})");
        $checkStmt->execute($otherDemo);

        foreach ($checkStmt->fetchAll() as $row) {
            if (! password_verify(self::DEMO_PASSWORD, (string) $row['password'])) {
                $this->warn('Some other demo accounts in this DB do not use '.self::DEMO_PASSWORD.' (run php setup-dev.php --reset-passwords to reset them).');
                break;
            }
        }
    }

    private function ensureAdminRole(PDO $pdo): void
    {
        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM `user_company_roles` ucr
             INNER JOIN `users` u ON u.`id` = ucr.`user_id`
             WHERE u.`username` = 'admin' AND ucr.`role` = 'admin_pusat' AND ucr.`is_active` = 1"
        );

        if ((int) $stmt->fetchColumn() === 0) {
            $this->runArtisan('db:seed --class=CompanyStructureSeeder --force');
        }
    }

    private function resolveTestDatabaseName(): ?string
    {
        $phpunitPath = $this->rootDir.'/phpunit.xml';
        if (! is_file($phpunitPath)) {
            return 'erpkopibooth_test';
        }

        $xml = @simplexml_load_file($phpunitPath);
        if ($xml === false) {
            return 'erpkopibooth_test';
        }

        foreach ($xml->xpath('//php/env[@name="DB_DATABASE"]') ?: [] as $node) {
            $value = (string) ($node['value'] ?? '');
            if ($value !== '') {
                return $value;
            }
        }

        return 'erpkopibooth_test';
    }

    /** @return array<string, string> */
    private function readEnvFile(string $path): array
    {
        $values = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }

            [$key, $rawValue] = explode('=', $trimmed, 2);
            $key = trim($key);
            $value = $this->stripInlineEnvComment(trim($rawValue));
            $value = $this->unquoteEnvValue($value);
            $values[$key] = $value;
        }

        return $values;
    }

    /** @param array<string, string> $updates */
    private function updateEnvFile(string $path, array $updates): void
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Unable to read {$path}");
        }

        $newline = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split("/\r\n|\n|\r/", $content) ?: [];
        $remaining = $updates;

        foreach ($lines as $idx => $line) {
            if (! preg_match('/^\s*([A-Z0-9_]+)\s*=/', $line, $matches)) {
                continue;
            }

            $key = $matches[1];
            if (array_key_exists($key, $remaining)) {
                $lines[$idx] = $key.'='.$remaining[$key];
                unset($remaining[$key]);
            }
        }

        foreach ($remaining as $key => $value) {
            $lines[] = $key.'='.$value;
        }

        $updated = implode($newline, $lines);
        if (! str_ends_with($updated, $newline)) {
            $updated .= $newline;
        }

        if (file_put_contents($path, $updated) === false) {
            throw new RuntimeException("Unable to write {$path}");
        }
    }

    private function stripInlineEnvComment(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $firstChar = $value[0];
        if ($firstChar === '"' || $firstChar === "'") {
            $closing = strpos($value, $firstChar, 1);
            if ($closing !== false) {
                return substr($value, 0, $closing + 1);
            }

            return $value;
        }

        $hashPos = strpos($value, ' #');
        if ($hashPos !== false) {
            return rtrim(substr($value, 0, $hashPos));
        }

        return $value;
    }

    private function unquoteEnvValue(string $value): string
    {
        $len = strlen($value);
        if ($len >= 2 && (($value[0] === '"' && $value[$len - 1] === '"') || ($value[0] === "'" && $value[$len - 1] === "'"))) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    private function isPlaceholder(string $value): bool
    {
        return str_starts_with($value, '<ISI');
    }

    private function requireCommand(string $command, string $errorMessage): void
    {
        $probe = PHP_OS_FAMILY === 'Windows'
            ? "where {$command} >NUL 2>NUL"
            : "command -v {$command} >/dev/null 2>&1";

        passthru($probe, $code);
        if ($code !== 0) {
            throw new RuntimeException($errorMessage);
        }
    }

    private function runArtisan(string $arguments): void
    {
        $php = escapeshellarg(PHP_BINARY);
        $this->runCommand("{$php} artisan {$arguments}");
    }

    private function runCommand(string $command): void
    {
        $this->info("> {$command}");
        passthru($command, $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException("Command failed with exit code {$exitCode}: {$command}");
        }
    }

    private function banner(string $title): void
    {
        $line = str_repeat('=', 60);
        echo "\n{$line}\n  {$title}\n{$line}\n";
    }

    private function step(string $index, string $label): void
    {
        echo "\n[{$index}] {$label}...\n";
    }

    private function info(string $message): void
    {
        echo "  - {$message}\n";
    }

    private function warn(string $message): void
    {
        echo "  ! {$message}\n";
    }

    private function error(string $message): void
    {
        fwrite(STDERR, "\n[ERROR] {$message}\n");
    }
}

try {
    exit((new DevSetup(__DIR__))->run($argv));
} catch (Throwable $e) {
    fwrite(STDERR, "\n[ERROR] ".$e->getMessage()."\n");
    exit(1);
}
