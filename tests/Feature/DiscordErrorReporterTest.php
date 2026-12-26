<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Services\DiscordErrorReporter;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class DiscordErrorReporterTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_URL = 'https://discord.com/api/webhooks/123456789/test-token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
    }

    public function test_it_sends_structured_discord_embed_when_enabled_for_current_environment(): void
    {
        Http::fake([
            self::WEBHOOK_URL => Http::response(null, 204),
        ]);

        config([
            'services.discord.error_webhook_url' => self::WEBHOOK_URL,
            'services.discord.error_enabled' => true,
            'services.discord.error_environments' => ['testing'],
            'services.discord.error_cooldown_seconds' => 60,
        ]);

        $previous = new InvalidArgumentException('Stok tidak mencukupi');
        $exception = new RuntimeException('Gagal sinkronisasi order POS', 0, $previous);

        $sent = app(DiscordErrorReporter::class)->report($exception);

        $this->assertTrue($sent);

        Http::assertSent(function (HttpRequest $request): bool {
            $payload = $request->data();
            $embed = $payload['embeds'][0] ?? [];
            $fields = collect($embed['fields'] ?? [])->keyBy('name');

            return $request->url() === self::WEBHOOK_URL
                && str_contains((string) ($embed['title'] ?? ''), '[testing] RuntimeException: Gagal sinkronisasi order POS')
                && str_contains((string) ($embed['description'] ?? ''), 'RuntimeException')
                && str_contains((string) ($embed['description'] ?? ''), 'Caused by:')
                && str_contains((string) ($embed['description'] ?? ''), 'InvalidArgumentException')
                && str_contains((string) ($fields['Location']['value'] ?? ''), 'tests/Feature/DiscordErrorReporterTest.php:')
                && str_contains((string) ($fields['Stack Trace']['value'] ?? ''), '```text')
                && str_contains((string) ($embed['footer']['text'] ?? ''), 'fingerprint:')
                && str_contains((string) ($embed['footer']['text'] ?? ''), 'storage/logs/laravel-');
        });
    }

    public function test_it_skips_when_environment_is_not_allowed_or_disabled_or_missing_webhook(): void
    {
        Http::fake();

        $reporter = app(DiscordErrorReporter::class);
        $exception = new RuntimeException('Should not send');

        config([
            'services.discord.error_webhook_url' => self::WEBHOOK_URL,
            'services.discord.error_enabled' => true,
            'services.discord.error_environments' => ['production'],
        ]);
        $this->assertFalse($reporter->report($exception));

        config([
            'services.discord.error_environments' => ['testing'],
            'services.discord.error_enabled' => false,
        ]);
        $this->assertFalse($reporter->report($exception));

        config([
            'services.discord.error_enabled' => true,
            'services.discord.error_webhook_url' => '',
        ]);
        $this->assertFalse($reporter->report($exception));

        Http::assertNothingSent();
    }

    public function test_it_deduplicates_same_exception_location_within_cooldown_and_allows_distinct_locations(): void
    {
        Http::fake([
            self::WEBHOOK_URL => Http::response(null, 204),
        ]);

        config([
            'services.discord.error_webhook_url' => self::WEBHOOK_URL,
            'services.discord.error_enabled' => true,
            'services.discord.error_environments' => ['testing'],
            'services.discord.error_cooldown_seconds' => 60,
        ]);

        $reporter = app(DiscordErrorReporter::class);
        $makeExceptionAtSameLine = static fn (): RuntimeException => new RuntimeException('Repeated failure');

        $this->assertTrue($reporter->report($makeExceptionAtSameLine()));
        $this->assertFalse($reporter->report($makeExceptionAtSameLine()));
        $this->assertTrue($reporter->report(new RuntimeException('Different line failure')));

        Http::assertSentCount(2);
    }

    public function test_it_swallows_http_failures_and_timeouts_without_throwing(): void
    {
        Http::fake([
            self::WEBHOOK_URL => static fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ]);

        config([
            'services.discord.error_webhook_url' => self::WEBHOOK_URL,
            'services.discord.error_enabled' => true,
            'services.discord.error_environments' => ['testing'],
            'services.discord.error_cooldown_seconds' => 0,
        ]);

        $this->assertFalse(app(DiscordErrorReporter::class)->report(new RuntimeException('Webhook unreachable')));
    }

    public function test_it_falls_back_to_file_cache_when_default_cache_driver_throws(): void
    {
        Http::fake([
            self::WEBHOOK_URL => Http::response(null, 204),
        ]);

        config([
            'services.discord.error_webhook_url' => self::WEBHOOK_URL,
            'services.discord.error_enabled' => true,
            'services.discord.error_environments' => ['testing'],
            'services.discord.error_cooldown_seconds' => 60,
        ]);

        $fileCache = Mockery::mock(CacheRepository::class);
        $fileCache->shouldReceive('add')->once()->andReturnTrue();

        Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('MySQL connection refused'));
        Cache::shouldReceive('store')->once()->with('file')->andReturn($fileCache);

        $this->assertTrue(app(DiscordErrorReporter::class)->report(new RuntimeException('DB outage')));
        Http::assertSentCount(1);
    }

    public function test_exception_handler_reports_server_errors_with_http_context_and_ignores_validation_or_404(): void
    {
        Http::fake([
            self::WEBHOOK_URL => Http::response(null, 204),
        ]);

        config([
            'services.discord.error_webhook_url' => self::WEBHOOK_URL,
            'services.discord.error_enabled' => true,
            'services.discord.error_environments' => ['testing'],
            'services.discord.error_cooldown_seconds' => 0,
        ]);

        report(ValidationException::withMessages(['qty' => 'Wajib diisi']));
        report(new NotFoundHttpException('Halaman tidak ditemukan'));
        Http::assertNothingSent();

        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $outlet = Outlet::create(['company_id' => $company->id, 'name' => 'Caturtunggal']);
        $kasir = User::create(['name' => 'Kasir Uji', 'username' => 'kasir_discord', 'password' => 'secret']);

        Route::middleware('web')->get('/_test/discord-boom', function (): void {
            throw new RuntimeException('Ledakan uji di endpoint POS');
        })->name('test.discord.boom');

        $this->actingAs($kasir)
            ->withSession(['pos_outlet_id' => $outlet->id])
            ->get('/_test/discord-boom')
            ->assertStatus(500);

        Http::assertSent(function (HttpRequest $request) use ($kasir, $outlet): bool {
            $fields = collect($request->data()['embeds'][0]['fields'] ?? [])->keyBy('name');
            $target = (string) ($fields['Target']['value'] ?? '');
            $context = (string) ($fields['Context']['value'] ?? '');

            return str_contains($target, 'GET /_test/discord-boom (test.discord.boom)')
                && str_contains($context, "user:#{$kasir->id} (kasir_discord)")
                && str_contains($context, "outlet:#{$outlet->id}");
        });
    }

    public function test_artisan_discord_test_error_command_validates_configuration_and_sends_test_alert(): void
    {
        Http::fake([
            self::WEBHOOK_URL => Http::response(null, 204),
        ]);

        config(['services.discord.error_webhook_url' => '']);
        $this->artisan('discord:test-error')
            ->expectsOutputToContain('DISCORD_ERROR_WEBHOOK_URL belum diisi atau tidak valid.')
            ->assertFailed();

        config([
            'services.discord.error_webhook_url' => self::WEBHOOK_URL,
            'services.discord.error_environments' => ['production'],
        ]);
        $this->artisan('discord:test-error')
            ->expectsOutputToContain('Notifikasi uji berhasil dikirim ke Discord.')
            ->assertSuccessful();

        Http::assertSentCount(1);
    }
}
