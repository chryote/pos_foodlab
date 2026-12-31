<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\KasRecapWidget;
use App\Filament\Widgets\OutletComparisonChart;
use App\Filament\Widgets\PackingQueueWidget;
use App\Filament\Widgets\PeakHoursChart;
use App\Filament\Widgets\PeriodKpiWidget;
use App\Filament\Widgets\ProductionQueueWidget;
use App\Filament\Widgets\ProductionTargetWidget;
use App\Filament\Widgets\QuickActionsWidget;
use App\Filament\Widgets\RegionApprovalWidget;
use App\Filament\Widgets\SalesTodayWidget;
use App\Filament\Widgets\SalesTrendChart;
use App\Filament\Widgets\ScmPipelineWidget;
use App\Filament\Widgets\ShippingQueueWidget;
use App\Filament\Widgets\StockAlertMonitorWidget;
use App\Filament\Widgets\TopProductsChart;
use App\Filament\Widgets\WarehouseStockWidget;
use App\Filament\Widgets\WeatherVsRevenueWidget;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\ProductionSetting;
use App\Models\User;
use App\Services\Dsh\ScmInsightsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Dasbor per role (2026-10-02): data keuangan hanya untuk role manajemen;
 * tiap SPV hanya melihat widget tahapnya. Plus perhitungan angka widget.
 */
class RoleDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $produksi;

    private Company $penjualan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
    }

    private function userWithRole(string $role, ?Company $company = null): User
    {
        $user = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id, 'company_id' => ($company ?? $this->holding)->id, 'role' => $role,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    public static function visibilityMatrix(): array
    {
        $quick = QuickActionsWidget::class;      // pintasan: semua role panel, isinya menyesuaikan role
        $mgmt = [
            SalesTodayWidget::class, WeatherVsRevenueWidget::class, KasRecapWidget::class,
            PeriodKpiWidget::class, SalesTrendChart::class, TopProductsChart::class, PeakHoursChart::class, OutletComparisonChart::class,
            StockAlertMonitorWidget::class, $quick,
        ];

        return [
            'admin_pusat' => ['admin_pusat', $mgmt],
            'manajer_holding' => ['manajer_holding', $mgmt],
            'owner' => ['owner', $mgmt],
            'spv_produksi' => ['spv_produksi', [ProductionQueueWidget::class, ProductionTargetWidget::class, WarehouseStockWidget::class, $quick]],
            'spv_packing' => ['spv_packing', [PackingQueueWidget::class, $quick]],
            'spv_pengiriman' => ['spv_pengiriman', [ShippingQueueWidget::class, $quick]],
            'spv_regional' => ['spv_regional', []],
        ];
    }

    #[DataProvider('visibilityMatrix')]
    public function test_each_role_sees_exactly_its_own_widgets(string $role, array $expected): void
    {
        $all = [
            SalesTodayWidget::class, WeatherVsRevenueWidget::class, KasRecapWidget::class, ScmPipelineWidget::class,
            ProductionQueueWidget::class, ProductionTargetWidget::class, WarehouseStockWidget::class,
            PackingQueueWidget::class, ShippingQueueWidget::class, RegionApprovalWidget::class,
            PeriodKpiWidget::class, SalesTrendChart::class, TopProductsChart::class, PeakHoursChart::class, OutletComparisonChart::class,
            StockAlertMonitorWidget::class, QuickActionsWidget::class,
        ];

        $this->actingAs($this->userWithRole($role));

        foreach ($all as $widget) {
            $this->assertSame(in_array($widget, $expected, true), $widget::canView(), "$role vs $widget");
        }
    }

    public function test_filter_form_is_rendered_only_for_management_so_spv_dashboards_have_no_blank_gap(): void
    {
        Filament::setCurrentPanel('admin');

        // SPV: tidak ada wadah filter sama sekali (dulu tetap dirender kosong → dasbor turun ±24 px).
        $this->actingAs($this->userWithRole('spv_produksi', $this->produksi));
        Livewire::test(Dashboard::class)
            ->assertDontSee('Semua outlet')
            ->assertDontSee('30 hari terakhir');

        // Manajemen: filter periode & outlet tampil.
        $this->actingAs($this->userWithRole('admin_pusat'));
        $this->assertContains(StockAlertMonitorWidget::class, Filament::getWidgets());
        Livewire::test(Dashboard::class)
            ->assertSeeHtml('wire:poll.60s="checkLowStock"')
            ->assertSee('Semua outlet')
            ->assertSee('30 hari terakhir');
    }

    public function test_stock_alert_monitor_polls_from_the_management_dashboard(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->userWithRole('admin_pusat'));

        $this->assertFalse(StockAlertMonitorWidget::isLazyLoaded());

        Livewire::test(StockAlertMonitorWidget::class)
            ->assertSeeHtml('wire:poll.60s="checkLowStock"')
            ->call('checkLowStock')
            ->assertDispatched('stock-alerts-checked');
    }

    public function test_financial_widgets_are_hidden_from_all_operational_roles(): void
    {
        foreach (['spv_produksi', 'spv_packing', 'spv_pengiriman', 'spv_regional'] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->assertFalse(SalesTodayWidget::canView(), $role);   // memuat total setoran kas semua outlet
            $this->assertFalse(KasRecapWidget::canView(), $role);
        }
    }

    public function test_production_target_compares_last_7_days_to_daily_target_times_7(): void
    {
        $ing = Ingredient::create(['name' => 'Kopi', 'unit' => 'unit']);
        ProductionSetting::create(['ingredient_id' => $ing->id, 'target_daily_qty' => 100, 'min_stock_qty' => 50]);
        $user = $this->userWithRole('spv_produksi', $this->produksi);

        $mkBatch = function (string $no, $finishedAt, float $qty) use ($ing, $user) {
            $id = DB::table('production_batches')->insertGetId([
                'batch_no' => $no, 'status' => 'selesai', 'produced_by' => $user->id,
                'started_at' => $finishedAt, 'finished_at' => $finishedAt, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('production_batch_items')->insert(['production_batch_id' => $id, 'ingredient_id' => $ing->id, 'qty_dihasilkan' => $qty]);
        };
        $mkBatch('B1', now()->subDays(2), 300);   // dihitung
        $mkBatch('B2', now()->subDays(10), 999);  // di luar 7 hari — tidak dihitung

        $row = app(ScmInsightsService::class)->productionTarget(7)[0];

        $this->assertSame('Kopi', $row['name']);
        $this->assertEquals(700, $row['target']);
        $this->assertEquals(300, $row['realisasi']);
        $this->assertSame(43, $row['pct']);
    }

    public function test_warehouse_stock_status_is_kosong_menipis_or_aman_sorted_worst_first(): void
    {
        $service = app(ScmInsightsService::class);
        foreach ([['A', 0], ['B', 30], ['C', 60]] as [$name, $stock]) {
            $ing = Ingredient::create(['name' => $name, 'unit' => 'unit']);
            ProductionSetting::create(['ingredient_id' => $ing->id, 'target_daily_qty' => 10, 'min_stock_qty' => 50]);
            DB::table('warehouse_stocks')->insert(['company_id' => $this->produksi->id, 'ingredient_id' => $ing->id, 'current_stock' => $stock]);
        }

        $rows = $service->warehouseStock();

        $this->assertSame(['kosong', 'menipis', 'aman'], array_column($rows, 'status'));
        $this->assertSame(['A', 'B', 'C'], array_column($rows, 'name'));
    }

    public function test_ingredients_without_minimum_are_not_monitored(): void
    {
        $ing = Ingredient::create(['name' => 'Tanpa Minimum', 'unit' => 'unit']);
        ProductionSetting::create(['ingredient_id' => $ing->id, 'target_daily_qty' => 0, 'min_stock_qty' => 0]);

        $this->assertSame([], app(ScmInsightsService::class)->warehouseStock());
        $this->assertSame([], app(ScmInsightsService::class)->productionTarget());
    }

    public function test_region_approval_counts_only_outlets_in_the_spv_region(): void
    {
        $mine = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Region Saya']);
        $other = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Region Lain']);
        $spv = $this->userWithRole('spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $mine->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        foreach ([$mine, $mine, $other] as $i => $o) {
            DB::table('purchase_orders')->insert(['outlet_id' => $o->id, 'po_no' => 'PO-'.$i, 'status' => 'menunggu_approval_spv', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        }
        $kasir = User::create(['name' => 'k', 'username' => 'k', 'password' => 'secret']);
        $shiftIds = [];
        foreach ([$mine, $other] as $o) {
            $shiftIds[$o->id] = DB::table('shifts')->insertGetId(['outlet_id' => $o->id, 'kasir_id' => $kasir->id, 'modal_awal' => 1, 'opened_at' => now(), 'status' => 'berjalan', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('orders')->insert(['outlet_id' => $o->id, 'shift_id' => $shiftIds[$o->id], 'kasir_id' => $kasir->id, 'invoice_no' => 'I-'.$o->id, 'queue_no' => 1, 'total' => 50000, 'payment_method' => 'tunai', 'status' => 'diambil', 'created_at' => now()]);
        }

        $q = app(ScmInsightsService::class)->regionApproval($spv);

        $this->assertSame(2, $q['poMenunggu']);
        $this->assertSame(1, $q['jumlahOutlet']);
        $this->assertEquals(50000, $q['penjualanHariIni']);   // outlet region lain tidak ikut
        $this->assertSame(1, $q['transaksiHariIni']);
    }
}
