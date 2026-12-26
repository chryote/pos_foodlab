<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Pengirim notifikasi error ringan ke Discord Webhook.
 *
 * Dirancang non-blocking dan tahan gagal (never throws) agar error pada jalur
 * transaksi kasir/operasional tetap cepat terdeteksi tanpa mengganggu request,
 * serta menyajikan konteks terstruktur (lokasi file relatif, rute, aktor, dan
 * ringkasan stack trace aplikasi) bagi tim teknis maupun agentic coder.
 */
class DiscordErrorReporter
{
    private static bool $reporting = false;

    /**
     * Kirim laporan exception ke Discord bila konfigurasi dan cooldown terpenuhi.
     */
    public function report(Throwable $exception, bool $force = false): bool
    {
        if (self::$reporting) {
            return false;
        }

        self::$reporting = true;

        try {
            $webhookUrl = $this->webhookUrl();
            if ($webhookUrl === null || ! $this->isEligible($force)) {
                return false;
            }

            $fingerprint = $this->fingerprint($exception);
            if (! $force && ! $this->acquireCooldown($fingerprint)) {
                return false;
            }

            $timeout = max(0.5, (float) config('services.discord.error_timeout_seconds', 2.0));
            $payload = $this->buildPayload($exception, $fingerprint);

            $response = Http::timeout($timeout)
                ->connectTimeout(min($timeout, 1.5))
                ->acceptJson()
                ->post($webhookUrl, $payload);

            return $response->successful();
        } catch (Throwable) {
            return false;
        } finally {
            self::$reporting = false;
        }
    }

    /**
     * Bangun payload webhook Discord terstruktur yang ringkas dan mudah diparsing.
     *
     * @return array{username: string, embeds: list<array<string, mixed>>}
     */
    public function buildPayload(Throwable $exception, ?string $fingerprint = null): array
    {
        $fingerprint ??= $this->fingerprint($exception);
        $env = (string) app()->environment();
        $shortClass = class_basename($exception);
        $summaryMessage = $this->singleLine($exception->getMessage(), 180);
        $location = sprintf('%s:%d', $this->relativePath($exception->getFile()), $exception->getLine());

        $descriptionLines = [
            sprintf('**Exception:** `%s`', $exception::class),
            "**Message:**\n```\n".$this->truncate($this->sanitizeText($exception->getMessage()), 600)."\n```",
        ];

        $previous = $exception->getPrevious();
        if ($previous instanceof Throwable) {
            $descriptionLines[] = sprintf(
                '**Caused by:** `%s` — %s (`%s:%d`)',
                $previous::class,
                $this->singleLine($previous->getMessage(), 160),
                $this->relativePath($previous->getFile()),
                $previous->getLine(),
            );
        }

        $appName = (string) config('app.name', 'Laravel');

        return [
            'username' => mb_substr("{$appName} Alerts", 0, 80),
            'embeds' => [
                [
                    'title' => mb_substr("[{$env}] {$shortClass}: {$summaryMessage}", 0, 250),
                    'color' => 15158332,
                    'description' => $this->truncate(implode("\n", $descriptionLines), 3500),
                    'fields' => [
                        [
                            'name' => 'Location',
                            'value' => "`{$location}`",
                            'inline' => false,
                        ],
                        [
                            'name' => 'Target',
                            'value' => "`{$this->resolveTargetContext()}`",
                            'inline' => true,
                        ],
                        [
                            'name' => 'Context',
                            'value' => "`{$this->resolveActorContext()}`",
                            'inline' => true,
                        ],
                        [
                            'name' => 'Stack Trace',
                            'value' => $this->formatStackTrace($exception),
                            'inline' => false,
                        ],
                    ],
                    'footer' => [
                        'text' => sprintf(
                            'fingerprint:%s | log:storage/logs/laravel-%s.log',
                            $fingerprint,
                            now()->format('Y-m-d'),
                        ),
                    ],
                    'timestamp' => now()->toIso8601String(),
                ],
            ],
        ];
    }

    private function webhookUrl(): ?string
    {
        $url = config('services.discord.error_webhook_url');
        if (! is_string($url)) {
            return null;
        }

        $trimmed = trim($url);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return $trimmed;
    }

    private function isEligible(bool $force): bool
    {
        if ($force) {
            return true;
        }

        if (! (bool) config('services.discord.error_enabled', true)) {
            return false;
        }

        $environments = config('services.discord.error_environments', ['production']);
        if (! is_array($environments) || $environments === []) {
            return true;
        }

        return (bool) app()->environment($environments);
    }

    private function fingerprint(Throwable $exception): string
    {
        $raw = implode('|', [
            $exception::class,
            $this->relativePath($exception->getFile()),
            (string) $exception->getLine(),
        ]);

        return substr(sha1($raw), 0, 12);
    }

    private function acquireCooldown(string $fingerprint): bool
    {
        $cooldown = max(0, (int) config('services.discord.error_cooldown_seconds', 60));
        if ($cooldown === 0) {
            return true;
        }

        $cacheKey = 'discord_error_cooldown:'.$fingerprint;

        try {
            return Cache::add($cacheKey, 1, $cooldown);
        } catch (Throwable) {
            // Jika CACHE_STORE memakai database dan DB sedang bermasalah, fallback ke file cache agar tetap terdeduplikasi.
            try {
                return Cache::store('file')->add($cacheKey, 1, $cooldown);
            } catch (Throwable) {
                return true;
            }
        }
    }

    private function isConsoleContext(): bool
    {
        if (! app()->runningInConsole()) {
            return false;
        }

        if (app()->runningUnitTests()) {
            try {
                return request()->route() === null;
            } catch (Throwable) {
                return true;
            }
        }

        return true;
    }

    private function resolveTargetContext(): string
    {
        if ($this->isConsoleContext()) {
            $argv = $_SERVER['argv'] ?? [];
            if (! is_array($argv) || $argv === []) {
                return 'CLI: artisan';
            }

            $args = array_map(static function (mixed $arg): string {
                $value = (string) $arg;
                if (preg_match('/^--(password|token|secret|key)=/i', $value) === 1) {
                    return preg_replace('/=.*/', '=[REDACTED]', $value) ?? $value;
                }

                return $value;
            }, array_slice($argv, 1));

            $command = trim(implode(' ', $args));

            return $this->truncate('CLI: '.($command !== '' ? $command : 'artisan'), 200);
        }

        try {
            $request = request();
            $method = strtoupper($request->method());
            $path = '/'.ltrim($request->path(), '/');
            $routeName = $request->route()?->getName();

            $target = is_string($routeName) && $routeName !== ''
                ? "{$method} {$path} ({$routeName})"
                : "{$method} {$path}";

            return $this->truncate($target, 200);
        } catch (Throwable) {
            return 'HTTP: unknown';
        }
    }

    private function resolveActorContext(): string
    {
        $parts = [];

        try {
            $user = Auth::user();
            if ($user !== null) {
                $label = $user->username ?? $user->name ?? 'user';
                $parts[] = sprintf('user:#%s (%s)', (string) $user->getAuthIdentifier(), (string) $label);
            } else {
                $parts[] = 'guest';
            }
        } catch (Throwable) {
            $parts[] = 'user:unknown';
        }

        if (! $this->isConsoleContext()) {
            try {
                $request = request();
                if ($request->hasSession()) {
                    $outletId = $request->session()->get('pos_outlet_id');
                    if ($outletId !== null && $outletId !== '') {
                        $parts[] = "outlet:#{$outletId}";
                    }
                }
            } catch (Throwable) {
                // Abaikan jika session belum tersedia.
            }
        }

        return $this->truncate(implode(' | ', $parts), 200);
    }

    private function formatStackTrace(Throwable $exception): string
    {
        $allFrames = [];
        $appFrames = [];

        foreach (array_slice($exception->getTrace(), 0, 50) as $index => $frame) {
            if (! isset($frame['file'], $frame['line'])) {
                continue;
            }

            $relative = $this->relativePath((string) $frame['file']);
            $callable = $this->formatFrameCallable($frame);
            $formatted = sprintf('#%d %s:%d %s', $index, $relative, (int) $frame['line'], $callable);

            $allFrames[] = $formatted;
            if ($this->isAppPath($relative)) {
                $appFrames[] = $formatted;
            }
        }

        $selected = $appFrames !== [] ? array_slice($appFrames, 0, 8) : array_slice($allFrames, 0, 6);
        if ($selected === []) {
            $selected = [sprintf('#0 %s:%d', $this->relativePath($exception->getFile()), $exception->getLine())];
        }

        return "```text\n".$this->truncate(implode("\n", $selected), 980)."\n```";
    }

    /**
     * @param  array<string, mixed>  $frame
     */
    private function formatFrameCallable(array $frame): string
    {
        $function = (string) ($frame['function'] ?? '{closure}');
        if (isset($frame['class'])) {
            $class = class_basename((string) $frame['class']);
            $type = (string) ($frame['type'] ?? '::');

            return "{$class}{$type}{$function}()";
        }

        return "{$function}()";
    }

    private function isAppPath(string $relativePath): bool
    {
        foreach (['app/', 'routes/', 'bootstrap/', 'config/', 'database/'] as $prefix) {
            if (str_starts_with($relativePath, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function relativePath(string $path): string
    {
        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedBase = rtrim(str_replace('\\', '/', base_path()), '/').'/';

        if (str_starts_with($normalizedPath, $normalizedBase)) {
            return substr($normalizedPath, strlen($normalizedBase));
        }

        return $normalizedPath;
    }

    private function singleLine(string $text, int $limit): string
    {
        $cleaned = preg_replace('/\s+/', ' ', trim($this->sanitizeText($text))) ?? '';

        return $this->truncate($cleaned !== '' ? $cleaned : '(empty message)', $limit);
    }

    private function sanitizeText(string $text): string
    {
        return str_replace('```', "'''", trim($text));
    }

    private function truncate(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return mb_substr($text, 0, max(0, $limit - 3)).'...';
    }
}
