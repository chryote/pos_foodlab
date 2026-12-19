<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Models\WeatherLog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RainCounterTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;

    private Outlet $outlet;

    private Outlet $otherOutlet;

    private User $kasir;

    private string $token = 'tok-hujan';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Condongcatur']);
        $this->otherOutlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Terban']);
        $this->kasir = User::create(['name' => 'Azar', 'username' => 'kasir_azar', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(string $path): string
    {
        return $path.'?device_token='.$this->token;
    }

    public function test_cashier_can_start_and_stop_multiple_rain_periods_in_a_day_with_summary_and_total_duration(): void
    {
        $day = Carbon::create(2026, 12, 19, 10, 0, 0, 'Asia/Jakarta');

        // Period 1: 10.00 - 11.00 (1 hour)
        Carbon::setTestNow($day->copy()->setTime(10, 0));
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'))->assertRedirect(route('pos.cuaca'));
        $this->assertSame('hujan', $this->actingAs($this->kasir)->get($this->url('/pos'))->viewData('page')['props']['weather']);

        Carbon::setTestNow($day->copy()->setTime(11, 0));
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'))->assertRedirect(route('pos.cuaca'));
        $this->assertSame('normal', $this->actingAs($this->kasir)->get($this->url('/pos'))->viewData('page')['props']['weather']);

        // Period 2: 13.00 - 18.00 (5 hours)
        Carbon::setTestNow($day->copy()->setTime(13, 0));
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'))->assertRedirect(route('pos.cuaca'));

        Carbon::setTestNow($day->copy()->setTime(18, 0));
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'))->assertRedirect(route('pos.cuaca'));

        $page = $this->actingAs($this->kasir)->get($this->url('/pos/cuaca'))->viewData('page');
        $this->assertSame('Pos/Cuaca', $page['component']);
        $this->assertSame('normal', $page['props']['status']);

        $today = $page['props']['todaySummary'];
        $this->assertTrue($today['isToday']);
        $this->assertSame(2, $today['periodCount']);
        $this->assertSame(360, $today['totalMinutes']);
        $this->assertSame('6 jam', $today['totalLabel']);
        $this->assertSame('10.00 - 11.00 Hujan', $today['periods'][0]['label']);
        $this->assertSame('1 jam', $today['periods'][0]['durationLabel']);
        $this->assertSame('13.00 - 18.00 Hujan', $today['periods'][1]['label']);
        $this->assertSame('5 jam', $today['periods'][1]['durationLabel']);
        $this->assertFalse($today['periods'][0]['isAutoCutoff']);

        $this->assertDatabaseHas('activity_logs', ['action' => 'pos.rain_toggled', 'user_id' => $this->kasir->id]);
    }

    public function test_ongoing_rain_period_is_counted_and_isolated_per_outlet(): void
    {
        $day = Carbon::create(2026, 12, 19, 14, 0, 0, 'Asia/Jakarta');

        Carbon::setTestNow($day);
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'));

        // Another outlet has its own rain log that shouldn't leak into Condongcatur
        WeatherLog::create([
            'outlet_id' => $this->otherOutlet->id,
            'status' => 'hujan',
            'changed_by' => $this->kasir->id,
            'changed_at' => $day->copy()->setTime(9, 0),
        ]);
        WeatherLog::create([
            'outlet_id' => $this->otherOutlet->id,
            'status' => 'normal',
            'changed_by' => $this->kasir->id,
            'changed_at' => $day->copy()->setTime(11, 30),
        ]);

        Carbon::setTestNow($day->copy()->setTime(14, 45));
        $page = $this->actingAs($this->kasir)->get($this->url('/pos/cuaca'))->viewData('page');

        $this->assertSame('hujan', $page['props']['status']);
        $today = $page['props']['todaySummary'];
        $this->assertSame(1, $today['periodCount']);
        $this->assertTrue($today['hasOngoing']);
        $this->assertSame('14.00 - sekarang Hujan', $today['periods'][0]['label']);
        $this->assertSame('45 menit', $today['totalLabel']);
    }

    public function test_forgotten_rain_period_is_automatically_cut_off_at_10_pm(): void
    {
        $day = Carbon::create(2026, 12, 19, 19, 0, 0, 'Asia/Jakarta');

        Carbon::setTestNow($day);
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'));

        // Before 22:00, still raining
        Carbon::setTestNow($day->copy()->setTime(21, 30));
        $this->artisan('pos:close-rain-cutoff')->assertExitCode(0);
        $this->assertSame('hujan', $this->actingAs($this->kasir)->get($this->url('/pos'))->viewData('page')['props']['weather']);

        // At 22:00 cutoff command closes it cleanly
        Carbon::setTestNow($day->copy()->setTime(22, 0));
        $this->artisan('pos:close-rain-cutoff')->assertExitCode(0);

        // Idempotent when called again
        $this->artisan('pos:close-rain-cutoff')->assertExitCode(0);
        $this->assertSame(2, WeatherLog::where('outlet_id', $this->outlet->id)->count());

        // Next morning: POS shows normal, and yesterday's summary has 19.00 - 22.00 Hujan (3 jam) with cutoff badge
        Carbon::setTestNow($day->copy()->addDay()->setTime(8, 30));
        $homeProps = $this->actingAs($this->kasir)->get($this->url('/pos'))->viewData('page')['props'];
        $this->assertSame('normal', $homeProps['weather']);

        $cuacaProps = $this->actingAs($this->kasir)->get($this->url('/pos/cuaca'))->viewData('page')['props'];
        $summaries = collect($cuacaProps['dailySummaries'])->keyBy('date');

        $yesterday = $summaries['2026-12-19'];
        $this->assertSame('3 jam', $yesterday['totalLabel']);
        $this->assertSame('19.00 - 22.00 Hujan', $yesterday['periods'][0]['label']);
        $this->assertTrue($yesterday['periods'][0]['isAutoCutoff']);

        $today = $summaries['2026-12-20'];
        $this->assertSame(0, $today['periodCount']);
        $this->assertSame('0 menit', $today['totalLabel']);
    }

    public function test_lazy_cutoff_triggers_when_loading_pos_after_10_pm_without_cron(): void
    {
        $day = Carbon::create(2026, 12, 19, 17, 30, 0, 'Asia/Jakarta');

        Carbon::setTestNow($day);
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'));

        // Next morning without running cron, opening /pos auto-closes at 22:00
        Carbon::setTestNow($day->copy()->addDay()->setTime(9, 0));
        $homeProps = $this->actingAs($this->kasir)->get($this->url('/pos'))->viewData('page')['props'];
        $this->assertSame('normal', $homeProps['weather']);

        $closingLog = WeatherLog::where('outlet_id', $this->outlet->id)->orderByDesc('id')->first();
        $this->assertSame('normal', $closingLog->status);
        $this->assertTrue($closingLog->is_auto_cutoff);
        $this->assertSame('2026-12-19 22:00:00', $closingLog->changed_at->format('Y-m-d H:i:s'));
    }
}
