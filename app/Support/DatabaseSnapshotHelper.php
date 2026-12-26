<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * Shared utilities for taking, pulling, and importing lightweight MySQL snapshots.
 */
final class DatabaseSnapshotHelper
{
    /** @var list<string> */
    public const TRANSIENT_TABLES = [
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    public const DEFAULT_BACKUP_DIR = '_backups';

    /**
     * Resolve the active MySQL/MariaDB connection configuration.
     *
     * @return array{driver: string, host: string, port: string, database: string, username: string, password: string, socket: string}
     */
    public static function mysqlConfig(?string $databaseOverride = null): array
    {
        $connectionName = (string) config('database.default');
        $connection = config("database.connections.{$connectionName}");

        if (! is_array($connection)) {
            throw new RuntimeException("Database connection [{$connectionName}] is not configured.");
        }

        $driver = (string) ($connection['driver'] ?? '');
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException("Database snapshot commands require a MySQL/MariaDB connection (got '{$driver}').");
        }

        $database = $databaseOverride !== null && $databaseOverride !== ''
            ? $databaseOverride
            : (string) ($connection['database'] ?? '');

        if ($database === '') {
            throw new RuntimeException('Target database name is empty.');
        }

        return [
            'driver' => $driver,
            'host' => (string) ($connection['host'] ?? '127.0.0.1'),
            'port' => (string) ($connection['port'] ?? '3306'),
            'database' => $database,
            'username' => (string) ($connection['username'] ?? 'root'),
            'password' => (string) ($connection['password'] ?? ''),
            'socket' => (string) ($connection['unix_socket'] ?? ''),
        ];
    }

    /**
     * Locate a MySQL client binary (`mysql` or `mysqldump`) on PATH or common Laragon/MySQL locations.
     */
    public static function findBinary(string $name, ?string $override = null): string
    {
        if ($override !== null && $override !== '') {
            if (! is_file($override)) {
                throw new RuntimeException("Specified binary does not exist: {$override}");
            }

            return $override;
        }

        $finder = PHP_OS_FAMILY === 'Windows'
            ? 'where '.escapeshellarg($name).' 2>NUL'
            : 'command -v '.escapeshellarg($name).' 2>/dev/null';

        $output = [];
        $exitCode = 1;
        exec($finder, $output, $exitCode);

        if ($exitCode === 0 && ! empty($output[0]) && is_file(trim($output[0]))) {
            return trim($output[0]);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $patterns = [
                "D:\\laragon\\bin\\mysql\\*\\bin\\{$name}.exe",
                "C:\\laragon\\bin\\mysql\\*\\bin\\{$name}.exe",
                "C:\\Program Files\\MySQL\\MySQL Server *\\bin\\{$name}.exe",
                "C:\\xampp\\mysql\\bin\\{$name}.exe",
            ];

            foreach ($patterns as $pattern) {
                $matches = glob($pattern) ?: [];
                if ($matches !== []) {
                    rsort($matches, SORT_NATURAL);

                    return $matches[0];
                }
            }
        }

        throw new RuntimeException("Could not find '{$name}' binary on PATH. Pass --{$name}=<path> explicitly.");
    }

    /**
     * Open a direct PDO connection to the MySQL server (optionally selecting a database).
     *
     * @param  array{host: string, port: string, username: string, password: string, socket: string}  $cfg
     */
    public static function connectPdo(array $cfg, ?string $database = null): PDO
    {
        $dsn = $cfg['socket'] !== ''
            ? "mysql:unix_socket={$cfg['socket']};charset=utf8mb4"
            : "mysql:host={$cfg['host']};port={$cfg['port']};charset=utf8mb4";

        if ($database !== null && $database !== '') {
            $dsn .= ";dbname={$database}";
        }

        return new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /**
     * Build environment variables for child `mysql` / `mysqldump` processes without leaking passwords in argv.
     *
     * @param  array{password: string}  $cfg
     * @return array<string, string>
     */
    public static function mysqlChildEnv(array $cfg): array
    {
        $env = getenv();
        if (! is_array($env)) {
            $env = [];
        }

        $env['MYSQL_PWD'] = $cfg['password'];

        return $env;
    }

    /**
     * Build common host/port/socket/user CLI flags for `mysql` and `mysqldump`.
     *
     * @param  array{host: string, port: string, username: string, socket: string}  $cfg
     * @return list<string>
     */
    public static function mysqlConnectionArgs(array $cfg): array
    {
        $args = ['--default-character-set=utf8mb4'];

        if ($cfg['socket'] !== '') {
            $args[] = '--socket='.$cfg['socket'];
        } else {
            $args[] = '--host='.$cfg['host'];
            $args[] = '--port='.$cfg['port'];
        }

        $args[] = '--user='.$cfg['username'];

        return $args;
    }

    /**
     * Detect whether the given `mysqldump` binary supports Oracle MySQL's `--set-gtid-purged` flag.
     */
    public static function supportsSetGtidPurged(string $mysqldumpBin): bool
    {
        $process = proc_open(
            [$mysqldumpBin, '--help'],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        if (! is_resource($process)) {
            return false;
        }

        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) ?: '';
        $err = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return str_contains($out.$err, 'set-gtid-purged');
    }

    /**
     * List existing `.sql.gz` and `.sql` files in the backup directory, newest first.
     *
     * @return list<string>
     */
    public static function listBackups(?string $directory = null): array
    {
        $dir = $directory ?? base_path(self::DEFAULT_BACKUP_DIR);
        if (! is_dir($dir)) {
            return [];
        }

        $files = array_merge(
            glob($dir.DIRECTORY_SEPARATOR.'*.sql.gz') ?: [],
            glob($dir.DIRECTORY_SEPARATOR.'*.sql') ?: [],
        );

        usort($files, static fn (string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));

        return array_values($files);
    }

    /**
     * Run a callback while temporarily pointing the active `mysql` connection to `$database`.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withTargetDatabase(string $database, callable $callback): mixed
    {
        $connectionName = (string) config('database.default');
        $originalDatabase = (string) config("database.connections.{$connectionName}.database");

        if ($originalDatabase === $database) {
            return $callback();
        }

        config(["database.connections.{$connectionName}.database" => $database]);
        DB::purge($connectionName);

        try {
            return $callback();
        } finally {
            config(["database.connections.{$connectionName}.database" => $originalDatabase]);
            DB::purge($connectionName);
        }
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        $units = ['KB', 'MB', 'GB'];
        $value = $bytes / 1024;
        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'GB') {
                return number_format($value, 2).' '.$unit;
            }
            $value /= 1024;
        }

        return number_format($bytes).' B';
    }
}
