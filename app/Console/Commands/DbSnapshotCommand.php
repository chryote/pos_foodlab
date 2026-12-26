<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\DatabaseSnapshotHelper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

#[Signature('db:snapshot
    {--database= : Source database name (defaults to active DB_DATABASE)}
    {--output= : Output file path (.sql.gz or .sql); defaults to _backups/snapshot-<db>-<timestamp>.sql.gz}
    {--stdout : Stream gzipped SQL directly to stdout}
    {--include-transient : Include data from sessions, cache, cache_locks, jobs, job_batches, failed_jobs}
    {--mysqldump= : Explicit path to mysqldump binary}')]
#[Description('Create a lightweight gzipped MySQL snapshot (usable in Coolify terminal or locally).')]
class DbSnapshotCommand extends Command
{
    public function handle(): int
    {
        $startedAt = microtime(true);
        $stdout = (bool) $this->option('stdout');
        $includeTransient = (bool) $this->option('include-transient');

        try {
            $cfg = DatabaseSnapshotHelper::mysqlConfig($this->option('database') ?: null);
            $mysqldump = DatabaseSnapshotHelper::findBinary('mysqldump', $this->option('mysqldump') ?: null);
            $existingTransient = $includeTransient ? [] : $this->existingTransientTables($cfg);

            $baseArgs = ['--single-transaction', '--quick', '--no-tablespaces'];
            if (DatabaseSnapshotHelper::supportsSetGtidPurged($mysqldump)) {
                $baseArgs[] = '--set-gtid-purged=OFF';
            }
            $baseArgs = array_merge($baseArgs, DatabaseSnapshotHelper::mysqlConnectionArgs($cfg));

            $passes = $existingTransient === []
                ? [array_merge([$mysqldump], $baseArgs, [$cfg['database']])]
                : [
                    array_merge([$mysqldump, '--no-data'], $baseArgs, [$cfg['database']]),
                    array_merge(
                        [$mysqldump, '--no-create-info', '--skip-triggers'],
                        $baseArgs,
                        array_map(
                            static fn (string $table): string => '--ignore-table='.$cfg['database'].'.'.$table,
                            $existingTransient,
                        ),
                        [$cfg['database']],
                    ),
                ];

            $env = DatabaseSnapshotHelper::mysqlChildEnv($cfg);

            if ($stdout) {
                $bytes = $this->streamToStdout($passes, $env);
                $elapsed = number_format(microtime(true) - $startedAt, 2);
                fwrite(STDERR, "Snapshot streamed ({$bytes} bytes) in {$elapsed}s.\n");

                return self::SUCCESS;
            }

            $outputPath = $this->resolveOutputPath($cfg['database']);
            $bytes = $this->streamToFile($passes, $env, $outputPath);
            $elapsed = number_format(microtime(true) - $startedAt, 2);

            $this->info("Snapshot saved: {$outputPath}");
            $this->line('Size: '.DatabaseSnapshotHelper::formatBytes($bytes)." | Time: {$elapsed}s");
            if ($existingTransient !== []) {
                $this->line('Transient data skipped (schema kept): '.implode(', ', $existingTransient));
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            if ($stdout) {
                fwrite(STDERR, 'Snapshot failed: '.$e->getMessage()."\n");
            } else {
                $this->error('Snapshot failed: '.$e->getMessage());
            }

            return self::FAILURE;
        }
    }

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string, socket: string}  $cfg
     * @return list<string>
     */
    private function existingTransientTables(array $cfg): array
    {
        $pdo = DatabaseSnapshotHelper::connectPdo($cfg, $cfg['database']);
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) ?: [];

        return array_values(array_intersect(DatabaseSnapshotHelper::TRANSIENT_TABLES, $tables));
    }

    private function resolveOutputPath(string $database): string
    {
        $custom = $this->option('output');
        if (is_string($custom) && $custom !== '') {
            $dir = dirname($custom);
            if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
                throw new RuntimeException("Unable to create output directory: {$dir}");
            }

            return $custom;
        }

        $dir = base_path(DatabaseSnapshotHelper::DEFAULT_BACKUP_DIR);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create backup directory: {$dir}");
        }

        $safeDb = preg_replace('/[^A-Za-z0-9_-]/', '_', $database) ?: 'db';
        $timestamp = now()->format('Ymd-His');

        return $dir.DIRECTORY_SEPARATOR."snapshot-{$safeDb}-{$timestamp}.sql.gz";
    }

    /**
     * @param  list<list<string>>  $passes
     * @param  array<string, string>  $env
     */
    private function streamToFile(array $passes, array $env, string $outputPath): int
    {
        $gzip = str_ends_with(strtolower($outputPath), '.gz');
        $tempPath = $outputPath.'.part';

        $handle = $gzip ? gzopen($tempPath, 'wb6') : fopen($tempPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open {$tempPath} for writing.");
        }

        try {
            foreach ($passes as $command) {
                $this->runDumpPass($command, $env, static function (string $chunk) use ($handle, $gzip): void {
                    $written = $gzip ? gzwrite($handle, $chunk) : fwrite($handle, $chunk);
                    if ($written === false) {
                        throw new RuntimeException('Failed while writing snapshot output.');
                    }
                });
            }
        } catch (Throwable $e) {
            $gzip ? gzclose($handle) : fclose($handle);
            @unlink($tempPath);
            throw $e;
        }

        $gzip ? gzclose($handle) : fclose($handle);

        if (! @rename($tempPath, $outputPath)) {
            @unlink($tempPath);
            throw new RuntimeException("Unable to move {$tempPath} to {$outputPath}.");
        }

        $size = filesize($outputPath);

        return $size === false ? 0 : $size;
    }

    /**
     * @param  list<list<string>>  $passes
     * @param  array<string, string>  $env
     */
    private function streamToStdout(array $passes, array $env): int
    {
        $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        if ($deflate === false) {
            throw new RuntimeException('Unable to initialize gzip stream.');
        }

        $bytes = 0;

        foreach ($passes as $command) {
            $this->runDumpPass($command, $env, static function (string $chunk) use ($deflate, &$bytes): void {
                $compressed = deflate_add($deflate, $chunk, ZLIB_NO_FLUSH);
                if ($compressed === false) {
                    throw new RuntimeException('Failed while compressing snapshot stream.');
                }
                if ($compressed !== '') {
                    fwrite(STDOUT, $compressed);
                    $bytes += strlen($compressed);
                }
            });
        }

        $trailer = deflate_add($deflate, '', ZLIB_FINISH);
        if ($trailer === false) {
            throw new RuntimeException('Failed while finalizing gzip stream.');
        }
        if ($trailer !== '') {
            fwrite(STDOUT, $trailer);
            $bytes += strlen($trailer);
        }

        return $bytes;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     * @param  callable(string): void  $onChunk
     */
    private function runDumpPass(array $command, array $env, callable $onChunk): void
    {
        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            base_path(),
            $env,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Failed to start mysqldump process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], true);

        while (! feof($pipes[1])) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk === false) {
                break;
            }
            if ($chunk !== '') {
                $onChunk($chunk);
            }
        }

        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException("mysqldump exited with code {$exitCode}: ".trim($stderr));
        }
    }
}
