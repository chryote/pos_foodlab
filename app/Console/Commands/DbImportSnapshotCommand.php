<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\DatabaseSnapshotHelper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PDO;
use RuntimeException;
use Throwable;

#[Signature('db:import-snapshot
    {file? : Path to .sql or .sql.gz snapshot (defaults to newest file in _backups/)}
    {--database= : Target local MySQL database (defaults to active DB_DATABASE)}
    {--backup-current : Create a local snapshot of the target DB before overwriting it}
    {--keep-passwords : Keep production password hashes instead of resetting local dev access}
    {--reset-all-passwords : Reset ALL users and shared credentials to --password for easy local impersonation}
    {--password=Demo@2026 : Password applied when resetting local dev accounts}
    {--skip-migrate : Skip running pending migrations after import}
    {--keep-transient : Do not clear sessions, cache, jobs, or employee_daily_pins}
    {--mysql= : Explicit path to mysql client binary}
    {--force : Skip confirmation prompt}')]
#[Description('Import a production .sql/.sql.gz snapshot into the local dev MySQL database and prepare it for debugging.')]
class DbImportSnapshotCommand extends Command
{
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Rejected: db:import-snapshot cannot run in APP_ENV=production.');

            return self::FAILURE;
        }

        try {
            $filePath = $this->resolveSnapshotFile();
            $cfg = DatabaseSnapshotHelper::mysqlConfig($this->option('database') ?: null);
            $targetDb = $cfg['database'];

            if (str_ends_with($targetDb, '_test')) {
                $this->error("Refusing to overwrite test database [{$targetDb}].");

                return self::FAILURE;
            }

            $mysqlBin = DatabaseSnapshotHelper::findBinary('mysql', $this->option('mysql') ?: null);
            $fileSize = DatabaseSnapshotHelper::formatBytes((int) (filesize($filePath) ?: 0));

            if (! $this->option('force') && $this->input->isInteractive()) {
                $confirmed = $this->confirm(
                    "Replace all tables in local MySQL database [{$targetDb}] ({$cfg['host']}:{$cfg['port']}) with [{$filePath}] ({$fileSize})?",
                    false,
                );
                if (! $confirmed) {
                    $this->warn('Import cancelled.');

                    return self::FAILURE;
                }
            }

            if ($this->option('backup-current') && $this->databaseExists($cfg, $targetDb)) {
                $this->info("Backing up current [{$targetDb}] before import...");
                $backupExit = $this->call('db:snapshot', ['--database' => $targetDb]);
                if ($backupExit !== self::SUCCESS) {
                    return self::FAILURE;
                }
            }

            $startedAt = microtime(true);
            $this->info("Preparing target database [{$targetDb}]...");
            $this->recreateSchemaTarget($cfg, $targetDb);

            $this->info("Importing [{$filePath}] ({$fileSize})...");
            $this->streamIntoMysql($mysqlBin, $cfg, $filePath);

            DatabaseSnapshotHelper::withTargetDatabase($targetDb, function () use ($targetDb): void {
                if (! $this->option('skip-migrate')) {
                    $this->info('Running pending migrations...');
                    $this->call('migrate', ['--force' => true]);
                }

                if (! $this->option('keep-transient')) {
                    $this->clearTransientAndEncryptedTables();
                }

                $this->adjustPasswordsForLocalDev();
                $this->info("Local database [{$targetDb}] sanitized and ready.");
            });

            $defaultDb = (string) config('database.connections.'.config('database.default').'.database');
            if ($targetDb === $defaultDb) {
                $this->call('optimize:clear');
                if (PHP_OS_FAMILY === 'Windows') {
                    $this->call('view:cache');
                }
            } else {
                $this->line("Note: Active .env DB_DATABASE is [{$defaultDb}]. Set DB_DATABASE={$targetDb} in .env when debugging this snapshot.");
            }

            $elapsed = number_format(microtime(true) - $startedAt, 2);
            $this->info("Import complete in {$elapsed}s.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Import failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveSnapshotFile(): string
    {
        $arg = $this->argument('file');
        if (is_string($arg) && $arg !== '') {
            if (! is_file($arg)) {
                throw new RuntimeException("Snapshot file not found: {$arg}");
            }

            return $arg;
        }

        $backups = DatabaseSnapshotHelper::listBackups();
        if ($backups === []) {
            throw new RuntimeException('No .sql or .sql.gz snapshots found in '.DatabaseSnapshotHelper::DEFAULT_BACKUP_DIR.'/. Pass a file path explicitly or run db:pull-prod first.');
        }

        $this->line("Using latest snapshot: {$backups[0]}");

        return $backups[0];
    }

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string, socket: string}  $cfg
     */
    private function databaseExists(array $cfg, string $database): bool
    {
        $pdo = DatabaseSnapshotHelper::connectPdo($cfg);
        $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
        $stmt->execute([$database]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Ensure target database exists and drop any pre-existing tables/views so stale schema never lingers.
     *
     * @param  array{host: string, port: string, database: string, username: string, password: string, socket: string}  $cfg
     */
    private function recreateSchemaTarget(array $cfg, string $database): void
    {
        $pdo = DatabaseSnapshotHelper::connectPdo($cfg);
        $escapedDb = str_replace('`', '``', $database);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$escapedDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        $targetPdo = DatabaseSnapshotHelper::connectPdo($cfg, $database);
        $rows = $targetPdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) ?: [];

        if ($rows === []) {
            return;
        }

        $targetPdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($rows as $row) {
                $name = str_replace('`', '``', (string) $row[0]);
                $type = strtoupper((string) ($row[1] ?? 'BASE TABLE'));
                $statement = $type === 'VIEW'
                    ? "DROP VIEW IF EXISTS `{$name}`"
                    : "DROP TABLE IF EXISTS `{$name}`";
                $targetPdo->exec($statement);
            }
        } finally {
            $targetPdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string, socket: string}  $cfg
     */
    private function streamIntoMysql(string $mysqlBin, array $cfg, string $filePath): void
    {
        $isGzip = str_ends_with(strtolower($filePath), '.gz');
        if ($isGzip) {
            $magic = file_get_contents($filePath, false, null, 0, 2);
            if ($magic !== "\x1f\x8b") {
                throw new RuntimeException("File [{$filePath}] has .gz extension but is not valid gzip data.");
            }
        }

        $reader = $isGzip ? gzopen($filePath, 'rb') : fopen($filePath, 'rb');
        if ($reader === false) {
            throw new RuntimeException("Unable to open snapshot file [{$filePath}].");
        }

        $command = array_merge(
            [$mysqlBin],
            DatabaseSnapshotHelper::mysqlConnectionArgs($cfg),
            [$cfg['database']],
        );

        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            base_path(),
            DatabaseSnapshotHelper::mysqlChildEnv($cfg),
        );

        if (! is_resource($process)) {
            $isGzip ? gzclose($reader) : fclose($reader);
            throw new RuntimeException('Failed to start mysql client process.');
        }

        $streamError = null;
        $firstChunk = true;

        try {
            while (! ($isGzip ? gzeof($reader) : feof($reader))) {
                $chunk = $isGzip ? gzread($reader, 65536) : fread($reader, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('Failed reading snapshot file.');
                }
                if ($firstChunk && $chunk !== '') {
                    $chunk = (string) preg_replace('/^\/\*M?!999999\\\\- enable the sandbox mode \*\/\R?/m', '', $chunk);
                    $firstChunk = false;
                }
                if ($chunk !== '') {
                    $this->writeAll($pipes[0], $chunk);
                }
            }
        } catch (Throwable $e) {
            $streamError = $e;
        } finally {
            $isGzip ? gzclose($reader) : fclose($reader);
            fclose($pipes[0]);
        }

        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException("mysql import exited with code {$exitCode}: ".trim($stderr ?: $stdout));
        }

        if ($streamError !== null) {
            throw $streamError;
        }
    }

    /**
     * @param  resource  $pipe
     */
    private function writeAll($pipe, string $data): void
    {
        $total = strlen($data);
        $offset = 0;

        while ($offset < $total) {
            $written = fwrite($pipe, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Broken pipe while streaming SQL into mysql.');
            }
            $offset += $written;
        }
    }

    private function clearTransientAndEncryptedTables(): void
    {
        $tables = array_merge(DatabaseSnapshotHelper::TRANSIENT_TABLES, ['employee_daily_pins']);

        Schema::disableForeignKeyConstraints();
        try {
            foreach ($tables as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->truncate();
                }
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function adjustPasswordsForLocalDev(): void
    {
        if ($this->option('keep-passwords')) {
            return;
        }

        $password = (string) ($this->option('password') ?: 'Demo@2026');
        $hash = Hash::make($password);
        $encrypted = Crypt::encryptString($password);

        if ($this->option('reset-all-passwords')) {
            if (Schema::hasTable('users')) {
                DB::table('users')->update([
                    'password' => $hash,
                    'is_active' => true,
                    'must_change_password' => false,
                    'updated_at' => now(),
                ]);
            }

            foreach (['companies', 'outlets'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->whereNotNull('shared_username')->update([
                        'shared_password' => $hash,
                        'shared_password_encrypted' => $encrypted,
                        'updated_at' => now(),
                    ]);
                }
            }

            $this->line("Reset ALL user & shared login passwords to [{$password}].");

            return;
        }

        if (Schema::hasTable('users')) {
            DB::table('users')->where('username', 'admin')->update([
                'password' => $hash,
                'is_active' => true,
                'must_change_password' => false,
                'updated_at' => now(),
            ]);
        }

        foreach (['companies', 'outlets'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'shared_password_encrypted')) {
                DB::table($table)->update(['shared_password_encrypted' => null]);
            }
        }

        $this->line("Reset [admin] password to [{$password}] (use --reset-all-passwords to reset every account).");
    }
}
