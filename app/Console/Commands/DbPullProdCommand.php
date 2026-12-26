<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\DatabaseSnapshotHelper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

#[Signature('db:pull-prod
    {--host= : SSH target (e.g. root@vps-ip or SSH config alias; defaults to PROD_SSH_HOST env)}
    {--port= : SSH port (defaults to PROD_SSH_PORT env or 22)}
    {--key= : Path to SSH private key (defaults to PROD_SSH_KEY env)}
    {--container= : Exact Docker container name on Hostinger VPS (auto-discovers Coolify pos_mysql container if omitted)}
    {--service=pos_mysql : Docker Compose service name to discover (pos_mysql or pos_app)}
    {--output= : Local output path (defaults to _backups/prod-<timestamp>.sql.gz)}
    {--include-transient : Include data from sessions, cache, cache_locks, jobs, job_batches, failed_jobs}
    {--import : Immediately import the pulled snapshot into the local dev database}
    {--database= : Target local DB name when --import is used (defaults to active DB_DATABASE)}
    {--keep-passwords : Preserve production passwords when --import is used}
    {--reset-all-passwords : Reset all user & shared passwords to Demo@2026 when --import is used}
    {--force : Skip confirmation prompt when --import is used}
    {--ssh= : Explicit path to ssh binary}
    {--dry-run : Print SSH command plan and output path without connecting}')]
#[Description('Pull a lightweight gzipped snapshot from Coolify production MySQL over SSH into _backups/.')]
class DbPullProdCommand extends Command
{
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Rejected: db:pull-prod is strictly for local development environments.');

            return self::FAILURE;
        }

        try {
            $host = $this->resolveSshHost();
            $port = $this->resolveSshPort();
            $key = $this->resolveSshKey();
            $service = $this->validateIdentifier((string) ($this->option('service') ?: 'pos_mysql'), '--service');
            $container = $this->option('container');
            $container = is_string($container) && $container !== ''
                ? $this->validateIdentifier($container, '--container')
                : null;
            $includeTransient = (bool) $this->option('include-transient');
            $outputPath = $this->resolveOutputPath();

            $remoteScript = $this->buildRemoteScript($service, $container, $includeTransient);
            $sshBin = $this->option('dry-run')
                ? (is_string($this->option('ssh')) && $this->option('ssh') !== '' ? $this->option('ssh') : 'ssh')
                : DatabaseSnapshotHelper::findBinary('ssh', $this->option('ssh') ?: null);

            $sshCommand = $this->buildSshCommand($sshBin, $host, $port, $key, $remoteScript);

            if ($this->option('dry-run')) {
                $this->info('Dry run (no connection made):');
                $this->line("  SSH target : {$host} (port {$port})");
                $this->line('  Container  : '.($container ?? "auto-discover Coolify service '{$service}'"));
                $this->line('  Transient  : '.($includeTransient ? 'included' : 'schema-only'));
                $this->line("  Output     : {$outputPath}");

                return self::SUCCESS;
            }

            $startedAt = microtime(true);
            $this->info("Streaming production MySQL snapshot from {$host}...");

            $bytes = $this->streamOverSsh($sshCommand, $outputPath);
            $elapsed = number_format(microtime(true) - $startedAt, 2);

            $this->info("Snapshot downloaded: {$outputPath}");
            $this->line('Size: '.DatabaseSnapshotHelper::formatBytes($bytes)." | Time: {$elapsed}s");

            if ($this->option('import')) {
                $importArgs = ['file' => $outputPath];
                if ($this->option('database')) {
                    $importArgs['--database'] = $this->option('database');
                }
                if ($this->option('keep-passwords')) {
                    $importArgs['--keep-passwords'] = true;
                }
                if ($this->option('reset-all-passwords')) {
                    $importArgs['--reset-all-passwords'] = true;
                }
                if ($this->option('force')) {
                    $importArgs['--force'] = true;
                }

                return $this->call('db:import-snapshot', $importArgs);
            }

            $this->line('Next: php artisan db:import-snapshot '.escapeshellarg($outputPath));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Pull failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveSshHost(): string
    {
        $host = $this->option('host') ?: env('PROD_SSH_HOST');
        if (! is_string($host) || trim($host) === '') {
            throw new RuntimeException('SSH host is required. Pass --host=user@vps-ip or set PROD_SSH_HOST in .env.');
        }

        return trim($host);
    }

    private function resolveSshPort(): string
    {
        $port = $this->option('port') ?: env('PROD_SSH_PORT') ?: '22';

        return (string) max(1, (int) $port);
    }

    private function resolveSshKey(): ?string
    {
        $key = $this->option('key') ?: env('PROD_SSH_KEY');
        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        $key = trim($key);
        if (! is_file($key)) {
            throw new RuntimeException("SSH key file not found: {$key}");
        }

        return $key;
    }

    private function validateIdentifier(string $value, string $flag): string
    {
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $value) !== 1) {
            throw new RuntimeException("Invalid {$flag} value: {$value}");
        }

        return $value;
    }

    private function resolveOutputPath(): string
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

        return $dir.DIRECTORY_SEPARATOR.'prod-'.now()->format('Ymd-His').'.sql.gz';
    }

    public function buildRemoteScript(string $service, ?string $container, bool $includeTransient): string
    {
        $escapedService = str_replace("'", "'\\''", $service);
        $escapedContainer = $container !== null ? str_replace("'", "'\\''", $container) : '';
        $includeFlag = $includeTransient ? '1' : '0';
        $transientList = implode(' ', DatabaseSnapshotHelper::TRANSIENT_TABLES);

        return <<<SH
set -eu
SERVICE='{$escapedService}'
CONTAINER='{$escapedContainer}'
INCLUDE_TRANSIENT='{$includeFlag}'

if [ -n "\$CONTAINER" ]; then
    RUNNING=\$(docker inspect -f '{{.State.Running}}' "\$CONTAINER" 2>/dev/null || true)
    if [ "\$RUNNING" != "true" ]; then
        echo "Container '\$CONTAINER' is not running." >&2
        exit 1
    fi
else
    CANDIDATES=\$(docker ps --filter "status=running" --filter "label=com.docker.compose.service=\$SERVICE" --format '{{.Names}}')
    if [ -z "\$CANDIDATES" ]; then
        CANDIDATES=\$(docker ps --filter "status=running" --format '{{.Names}}' | grep -E "(^|[_-])\${SERVICE}($|[_-])" || true)
    fi
    COUNT=\$(printf '%s\n' "\$CANDIDATES" | grep -c . || true)
    if [ "\$COUNT" -eq 0 ]; then
        echo "No running container found for service '\$SERVICE'. Running containers:" >&2
        docker ps --format '  - {{.Names}} ({{.Image}})' >&2 || true
        exit 1
    fi
    if [ "\$COUNT" -gt 1 ]; then
        echo "Multiple running containers match '\$SERVICE'. Re-run with --container=<name>:" >&2
        printf '  - %s\n' \$CANDIDATES >&2
        exit 1
    fi
    CONTAINER="\$CANDIDATES"
fi

echo "Using container: \$CONTAINER" >&2

docker exec -i -e INCLUDE_TRANSIENT="\$INCLUDE_TRANSIENT" "\$CONTAINER" sh -ec '
DB_HOST="\${DB_HOST:-127.0.0.1}"
DB_PORT="\${DB_PORT:-3306}"
DB_NAME="\${MYSQL_DATABASE:-\${DB_DATABASE:-pos_foodlab}}"
DB_USER="\${MYSQL_USER:-\${DB_USERNAME:-pos_foodlab}}"
DB_PASS="\${MYSQL_PASSWORD:-\${DB_PASSWORD:-}}"

if [ -z "\$DB_PASS" ] && [ -n "\${MYSQL_ROOT_PASSWORD:-}" ]; then
    DB_USER="root"
    DB_PASS="\$MYSQL_ROOT_PASSWORD"
fi

export MYSQL_PWD="\$DB_PASS"

EXTRA_ARGS=""
if mysqldump --help 2>&1 | grep -q "set-gtid-purged"; then
    EXTRA_ARGS="--set-gtid-purged=OFF"
fi

HOST_ARGS=""
if [ "\$DB_HOST" != "127.0.0.1" ] || [ "\$DB_PORT" != "3306" ]; then
    HOST_ARGS="-h \$DB_HOST -P \$DB_PORT"
fi

if [ "\$INCLUDE_TRANSIENT" = "1" ]; then
    mysqldump --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 \$EXTRA_ARGS \$HOST_ARGS -u "\$DB_USER" "\$DB_NAME"
else
    IGNORE_ARGS=""
    for tbl in {$transientList}; do
        IGNORE_ARGS="\$IGNORE_ARGS --ignore-table=\${DB_NAME}.\${tbl}"
    done
    mysqldump --no-data --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 \$EXTRA_ARGS \$HOST_ARGS -u "\$DB_USER" "\$DB_NAME"
    mysqldump --no-create-info --skip-triggers --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 \$EXTRA_ARGS \$HOST_ARGS \$IGNORE_ARGS -u "\$DB_USER" "\$DB_NAME"
fi
' | gzip -c
SH;
    }

    /**
     * @return list<string>
     */
    private function buildSshCommand(string $sshBin, string $host, string $port, ?string $key, string $remoteScript): array
    {
        $command = [
            $sshBin,
            '-p',
            $port,
            '-o',
            'ServerAliveInterval=15',
            '-o',
            'ServerAliveCountMax=4',
        ];

        if ($key !== null) {
            $command[] = '-i';
            $command[] = $key;
        }

        $encoded = base64_encode($remoteScript);
        $command[] = $host;
        $command[] = "printf '%s' {$encoded} | base64 -d | sh";

        return $command;
    }

    /**
     * @param  list<string>  $sshCommand
     */
    private function streamOverSsh(array $sshCommand, string $outputPath): int
    {
        $tempPath = $outputPath.'.part';
        $file = fopen($tempPath, 'wb');
        if ($file === false) {
            throw new RuntimeException("Unable to open {$tempPath} for writing.");
        }

        $interactive = $this->input->isInteractive() && defined('STDIN') && defined('STDERR');

        $process = proc_open(
            $sshCommand,
            [
                0 => $interactive ? STDIN : ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => $interactive ? STDERR : ['pipe', 'w'],
            ],
            $pipes,
            base_path(),
        );

        if (! is_resource($process)) {
            fclose($file);
            @unlink($tempPath);
            throw new RuntimeException('Failed to start ssh process.');
        }

        if (isset($pipes[0])) {
            fclose($pipes[0]);
        }
        stream_set_blocking($pipes[1], true);

        try {
            while (! feof($pipes[1])) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk !== '' && fwrite($file, $chunk) === false) {
                    throw new RuntimeException('Failed writing downloaded snapshot chunk.');
                }
            }
        } catch (Throwable $e) {
            fclose($file);
            fclose($pipes[1]);
            if (isset($pipes[2])) {
                fclose($pipes[2]);
            }
            proc_close($process);
            @unlink($tempPath);
            throw $e;
        }

        $stderr = isset($pipes[2]) ? (stream_get_contents($pipes[2]) ?: '') : '';
        fclose($pipes[1]);
        if (isset($pipes[2])) {
            fclose($pipes[2]);
        }
        fclose($file);
        $exitCode = proc_close($process);

        foreach (array_filter(array_map('trim', explode("\n", $stderr))) as $line) {
            $this->line("  [vps] {$line}");
        }

        if ($exitCode !== 0) {
            @unlink($tempPath);
            throw new RuntimeException("SSH dump failed with exit code {$exitCode}.");
        }

        $size = filesize($tempPath);
        if ($size === false || $size < 20) {
            @unlink($tempPath);
            throw new RuntimeException('Downloaded snapshot is empty or invalid.');
        }

        $magic = file_get_contents($tempPath, false, null, 0, 2);
        if ($magic !== "\x1f\x8b") {
            @unlink($tempPath);
            throw new RuntimeException('Downloaded stream is not valid gzip data.');
        }

        if (! @rename($tempPath, $outputPath)) {
            @unlink($tempPath);
            throw new RuntimeException("Unable to finalize {$outputPath}.");
        }

        return $size;
    }
}
