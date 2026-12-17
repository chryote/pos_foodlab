<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Dsh\SalesAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Analitik penjualan dasbor manajemen: periode, KPI + pertumbuhan, tren, produk terlaris, jam ramai. */
class SalesAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private SalesAnalyticsService $svc;
    private Outlet $a;
    private Outlet $b;
    private int $kasir;
    private int $catId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Carbon::setTestNow('2026-10-10 15:00:00');

        $co = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->a = Outlet::create(['company_id' => $co->id, 'name' => 'Outlet A']);
        $this->b = Outlet::create(['company_id' => $co->id, 'name' => 'Outlet B']);
        $this->kasir = User::create(['name' => 'k', 'username' => 'k', 'password' => 'secret'])->id;
        $this->catId = DB::table('product_categories')->insertGetId(['name' => 'Kopi']);
        $this->svc = new SalesAnalyticsService;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(string $name, int $price): int
    {
        return DB::table('products')->insertGetId(['category_id' => $this->catId, 'name' => $name, 'price' => $price, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function order(Outlet $outlet, string $at, int $total, string $status = 'diambil', array $items = []): int
    {
        static $n = 0;
        $shift = DB::table('shifts')->where('outlet_id', $outlet->id)->value('id')
            ?? DB::table('shifts')->insertGetId(['outlet_id' => $outlet->id, 'kasir_id' => $this->kasir, 'modal_awal' => 1, 'opened_at' => $at, 'status' => 'berjalan', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('orders')->insertGetId(['outlet_id' => $outlet->id, 'shift_id' => $shift, 'kasir_id' => $this->kasir, 'invoice_no' => 'I'.(++$n), 'queue_no' => $n, 'total' => $total, 'payment_method' => 'tunai', 'status' => $status, 'created_at' => $at]);
        foreach ($items as [$pid, $qty, $price]) {
            DB::table('order_items')->insert(['order_id' => $id, 'product_id' => $pid, 'qty' => $qty, 'price' => $price]);
        }

        return $id;
    }

    public function test_period_ranges(): void
    {
        $r = fn (array $f) => array_map(fn ($d) => $d->toDateString(), $this->svc->range($f));

        $this->assertSame(['2026-10-10', '2026-10-10'], $r(['period' => 'hari_ini']));
        $this->assertSame(['2026-10-04', '2026-10-10'], $r(['period' => '7_hari']));
        $this->assertSame(['2026-09-11', '2026-10-10'], $r(['period' => '30_hari']));
        $this->assertSame(['2026-10-01', '2026-10-10'], $r(['period' => 'bulan_ini']));
        $this->assertSame(['2026-09-01', '2026-09-30'], $r(['period' => 'bulan_lalu']));
        $this->assertSame(['2026-09-03', '2026-09-05'], $r(['period' => 'kustom', 'dari' => '2026-09-03', 'sampai' => '2026-09-05']));
        $this->assertSame(['2026-09-03', '2026-09-05'], $r(['period' => 'kustom', 'dari' => '2026-09-05', 'sampai' => '2026-09-03']));   // terbalik dibetulkan
    }

    public function test_previous_range_is_the_same_length_right_before(): void
    {
        [$s, $e] = $this->svc->range(['period' => '7_hari']);
        [$ps, $pe] = $this->svc->previousRange($s, $e);

        $this->assertSame('2026-09-27', $ps->toDateString());
        $this->assertSame('2026-10-03', $pe->toDateString());
    }

    public function test_kpi_excludes_cancelled_orders_and_computes_growth(): void
    {
        // Periode ini (7 hari): 3 order sah = 300.000 + 1 batal. Periode sebelumnya: 200.000.
        $this->order($this->a, '2026-10-08 09:00:00', 100000);
        $this->order($this->a, '2026-10-09 10:00:00', 100000);
        $this->order($this->b, '2026-10-10 11:00:00', 100000);
        $this->order($this->b, '2026-10-10 12:00:00', 999999, 'dibatalkan');
        $this->order($this->a, '2026-09-30 10:00:00', 200000);

        $k = $this->svc->kpi(['period' => '7_hari']);

        $this->assertEquals(300000, $k['revenue']);
        $this->assertSame(3, $k['orders']);
        $this->assertEquals(100000, $k['avgTicket']);
        $this->assertEquals(25.0, $k['cancelRate']);                       // 1 dari 4 pesanan
        $this->assertEquals(200000, $k['prevRevenue']);
        $this->assertEquals(50.0, round($k['revenueGrowth'], 1));          // (300−200)/200
    }

    public function test_growth_is_null_when_there_is_no_previous_period_data(): void
    {
        $this->order($this->a, '2026-10-09 10:00:00', 100000);

        $this->assertNull($this->svc->kpi(['period' => '7_hari'])['revenueGrowth']);
    }

    public function test_outlet_filter_limits_all_figures(): void
    {
        $this->order($this->a, '2026-10-09 10:00:00', 100000);
        $this->order($this->b, '2026-10-09 10:00:00', 400000);

        $this->assertEquals(100000, $this->svc->kpi(['period' => '7_hari', 'outlet' => $this->a->id])['revenue']);
        $this->assertEquals(500000, $this->svc->kpi(['period' => '7_hari'])['revenue']);
    }

    public function test_cash_variance_sums_closed_shifts_in_the_period(): void
    {
        foreach ([[-5000, '2026-10-09 21:00:00'], [3000, '2026-10-09 21:00:00'], [-99999, '2026-08-01 21:00:00']] as [$sel, $closed]) {
            DB::table('shifts')->insert(['outlet_id' => $this->a->id, 'kasir_id' => $this->kasir, 'modal_awal' => 1, 'opened_at' => $closed, 'closed_at' => $closed, 'kas_fisik' => 1, 'selisih' => $sel, 'status' => 'ditutup', 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertEquals(-2000, $this->svc->kpi(['period' => '7_hari'])['cashVariance']);   // shift Agustus tidak ikut
    }

    public function test_revenue_trend_has_a_series_per_outlet_and_fills_empty_days_with_zero(): void
    {
        $this->order($this->a, '2026-10-09 10:00:00', 100000);
        $this->order($this->a, '2026-10-09 15:00:00', 50000);
        $this->order($this->b, '2026-10-10 10:00:00', 70000);

        $t = $this->svc->revenueTrend(['period' => '7_hari']);

        $this->assertCount(7, $t['labels']);
        $this->assertSame(['Outlet A', 'Outlet B'], array_column($t['series'], 'name'));
        $this->assertEquals(150000, $t['series'][0]['data'][5]);           // 9 Okt = indeks 5 dari 4..10 Okt
        $this->assertEquals(0, $t['series'][0]['data'][0]);                // hari tanpa order = 0, bukan hilang
        $this->assertEquals(70000, $t['series'][1]['data'][6]);
    }

    public function test_single_day_trend_is_hourly(): void
    {
        $this->order($this->a, '2026-10-10 09:30:00', 100000);

        $t = $this->svc->revenueTrend(['period' => 'hari_ini']);

        $this->assertSame('07.00', $t['labels'][0]);
        $this->assertEquals(100000, $t['series'][0]['data'][2]);           // jam 09
    }

    public function test_top_products_rank_by_revenue_and_ignore_cancelled_orders(): void
    {
        $kopi = $this->product('Kopi Susu', 13000);
        $teh = $this->product('Teh', 7000);
        $this->order($this->a, '2026-10-09 10:00:00', 0, 'diambil', [[$kopi, 5, 13000], [$teh, 10, 7000]]);   // kopi 65rb, teh 70rb
        $this->order($this->a, '2026-10-09 11:00:00', 0, 'dibatalkan', [[$kopi, 100, 13000]]);                // batal — tidak dihitung

        $top = $this->svc->topProducts(['period' => '7_hari']);

        $this->assertSame(['Teh', 'Kopi Susu'], array_column($top, 'name'));
        $this->assertSame(10, $top[0]['qty']);
        $this->assertEquals(65000, $top[1]['revenue']);
    }

    public function test_orders_by_hour_counts_per_hour_and_outlet_comparison_orders_by_revenue(): void
    {
        $this->order($this->a, '2026-10-09 09:10:00', 10000);
        $this->order($this->a, '2026-10-09 09:50:00', 10000);
        $this->order($this->b, '2026-10-09 13:00:00', 90000);

        $h = $this->svc->ordersByHour(['period' => '7_hari']);
        $this->assertSame(2, $h['data'][array_search('09.00', $h['labels'])]);
        $this->assertSame(1, $h['data'][array_search('13.00', $h['labels'])]);

        $cmp = $this->svc->revenueByOutlet(['period' => '7_hari']);
        $this->assertSame(['Outlet B', 'Outlet A'], array_column($cmp, 'name'));
    }

    public function test_label_formats_single_day_and_range(): void
    {
        $this->assertSame('10 Okt 2026', $this->svc->label(['period' => 'hari_ini']));
        $this->assertStringContainsString('–', $this->svc->label(['period' => '7_hari']));
    }
}
