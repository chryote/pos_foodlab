<?php

namespace Tests\Feature;

use App\Filament\Pages\LaporanKeuangan;
use App\Filament\Widgets\AdminWorkListWidget;
use App\Filament\Widgets\FinanceSnapshotWidget;
use App\Filament\Widgets\ManagementAttentionWidget;
use App\Filament\Widgets\QuickActionsWidget;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Services\Keu\KeuReportService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Audit Manajer Holding / Owner 2026-10-04: daftar "Perlu perhatian", strip keuangan bulan ini, aksi cepat,
 * pembanding bulan lalu di Laporan Keuangan, dan batas akses (hanya melihat).
 */
class ManagerOwnerAuditTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $manager;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru', 'address' => 'A']);
        $this->admin = $this->user('admin', 'admin_pusat');
        $this->manager = $this->user('manajer', 'manajer_holding');
        $this->owner = $this->user('owner', 'owner');
    }

    private function user(string $username, string $role, ?Company $company = null): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => ($company ?? $this->holding)->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    public function test_attention_and_finance_widgets_are_for_manager_and_owner_only(): void
    {
        $this->actingAs($this->owner);
        $this->assertTrue(ManagementAttentionWidget::canView(), $this->owner->username);
        $this->assertTrue(FinanceSnapshotWidget::canView(), $this->owner->username);
        $this->assertFalse(AdminWorkListWidget::canView(), $this->owner->username);

        foreach ([$this->admin, $this->manager] as $u) {
            $this->actingAs($u);
            $this->assertFalse(ManagementAttentionWidget::canView(), $u->username);
            $this->assertFalse(FinanceSnapshotWidget::canView(), $u->username);
            $this->assertTrue(AdminWorkListWidget::canView(), $u->username);
        }

        $spv = $this->user('spv', 'spv_produksi', $this->penjualan);
        $this->actingAs($spv);
        $this->assertFalse(ManagementAttentionWidget::canView());
    }

    public function test_attention_list_shows_stuck_queues_and_alerts_with_report_links_and_overdue_first(): void
    {
        $spv = $this->user('spv', 'spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        CashHandover::create(['outlet_id' => $this->outlet->id, 'spv_id' => $spv->id, 'total_kas_fisik' => 2000000, 'status' => 'disetor', 'taken_at' => now()->subDays(5), 'deposited_at' => now()->subDays(4)]);
        PayrollPeriod::create(['company_id' => $this->penjualan->id, 'period_month' => now()->subMonths(2)->startOfMonth()->toDateString(), 'status' => 'draft']);
        PayrollPeriod::create(['company_id' => $this->holding->id, 'period_month' => now()->subMonth()->startOfMonth()->toDateString(), 'status' => 'final']);

        $this->actingAs($this->owner);
        $items = Livewire::test(ManagementAttentionWidget::class)->instance()->getItems();
        $byLabel = $items->keyBy('label');

        $handover = $byLabel['Setoran menunggu konfirmasi lunas'];
        $this->assertSame(1, $handover['count']);
        $this->assertStringContainsString('Rp2.000.000', $handover['note']);
        $this->assertStringContainsString('laporan-region', $handover['url']);
        $this->assertTrue($handover['overdue']);

        $this->assertFalse($byLabel->has('Periode gaji belum difinalkan'));
        $this->assertFalse($byLabel->has('Gaji final belum ditandai dibayar'));
        $this->assertTrue($items->first()['overdue'], 'yang lewat batas ada di atas');
        $this->assertTrue($items->every(fn ($i) => $i['url'] === null || ! str_contains($i['url'], '/cash-handovers')), 'tautan ke laporan, bukan halaman aksi');
        $this->assertNull($items->first(fn ($i) => str_contains($i['label'], 'Outlet belum punya SPV')), 'tidak ada peringatan SPV Regional');
    }

    public function test_attention_list_is_empty_when_nothing_is_stuck(): void
    {
        $spv = $this->user('spv', 'spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->owner);

        Livewire::test(ManagementAttentionWidget::class)->assertSee('Tidak ada yang perlu perhatian saat ini.');
    }

    public function test_finance_snapshot_matches_the_financial_report_and_counts_pending_deposits(): void
    {
        $spv = $this->user('spv', 'spv_regional', $this->penjualan);
        CashHandover::create(['outlet_id' => $this->outlet->id, 'spv_id' => $spv->id, 'total_kas_fisik' => 750000, 'status' => 'disetor', 'taken_at' => now(), 'deposited_at' => now()]);
        CashHandover::create(['outlet_id' => $this->outlet->id, 'spv_id' => $spv->id, 'total_kas_fisik' => 1000000, 'received_amount' => 950000, 'status' => 'lunas', 'taken_at' => now(), 'deposited_at' => now(), 'confirmed_at' => now(), 'confirmed_by' => $this->admin->id]);
        $this->actingAs($this->owner);

        $s = Livewire::test(FinanceSnapshotWidget::class)->instance()->getSnapshot();
        $report = app(KeuReportService::class)->buildConsolidated(now()->format('Y-m'));

        $this->assertEquals($report['totalRevenue'], $s['revenue']);
        $this->assertEquals($report['totalNetProfit'], $s['net']);
        $this->assertEquals(950000, $s['cash'], 'kas terkonfirmasi memakai jumlah diterima');
        $this->assertEquals(750000, $s['pending']);
        $this->assertSame(1, $s['pendingCount']);

        Livewire::test(FinanceSnapshotWidget::class)->assertSee('Setoran tertahan')->assertSee('Rp750.000');
    }

    public function test_quick_actions_for_manager_and_owner_link_to_read_only_pages(): void
    {
        $this->actingAs($this->owner);
        $ownerLabels = collect(Livewire::test(QuickActionsWidget::class)->instance()->getActions())->pluck('label')->all();
        $this->assertSame(['Laporan Keuangan', 'Ringkasan Rantai Pasok', 'Laporan Region'], $ownerLabels);

        $this->actingAs($this->manager);
        $managerLabels = collect(Livewire::test(QuickActionsWidget::class)->instance()->getActions())->pluck('label')->all();
        $this->assertContains('Persetujuan Koreksi Stok', $managerLabels);
        $this->assertContains('Akun Pengguna', $managerLabels);
    }

    public function test_financial_report_shows_previous_month_comparison(): void
    {
        $this->actingAs($this->manager);
        $component = Livewire::test(LaporanKeuangan::class);
        $this->assertNotEmpty($component->get('previous'));
        $this->assertSame(
            Carbon::parse($component->get('periodMonth'))->subMonthNoOverflow()->startOfMonth()->toDateString(),
            $component->get('previous')['periodMonth'],
        );

        $component->assertSee('Total Pendapatan')->assertSee('bulan lalu (penuh)');   // bulan berjalan: tampilkan angka bulan lalu, bukan persen

        $component->set('periodMonth', now()->subMonthNoOverflow()->format('Y-m'))->assertSee('bulan lalu: Rp0')->assertDontSee('bulan lalu (penuh)');
    }

    public function test_manager_and_owner_cannot_use_action_resources_and_the_panduan_covers_current_reports(): void
    {
        $this->actingAs($this->owner);
        foreach (['\App\Filament\Resources\Users\UserResource', '\App\Filament\Resources\CashHandovers\CashHandoverResource', '\App\Filament\Resources\PayrollPeriods\PayrollPeriodResource', '\App\Filament\Resources\Employees\EmployeeResource', '\App\Filament\Resources\Ingredients\IngredientResource', '\App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource', '\App\Filament\Resources\PurchaseOrders\PurchaseOrderResource', '\App\Filament\Resources\ReturnRequests\ReturnRequestResource', '\App\Filament\Resources\Shipments\ShipmentResource', '\App\Filament\Resources\PackingOrders\PackingOrderResource', '\App\Filament\Resources\ProductionBatches\ProductionBatchResource', '\App\Filament\Resources\WarehouseStocks\WarehouseStockResource'] as $resource) {
            $this->assertFalse($resource::canViewAny(), $this->owner->username.' '.$resource);
        }

        $this->actingAs($this->manager);
        foreach (['\App\Filament\Resources\Users\UserResource', '\App\Filament\Resources\CashHandovers\CashHandoverResource', '\App\Filament\Resources\Employees\EmployeeResource', '\App\Filament\Resources\Ingredients\IngredientResource', '\App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource', '\App\Filament\Resources\PurchaseOrders\PurchaseOrderResource', '\App\Filament\Resources\ReturnRequests\ReturnRequestResource', '\App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource'] as $resource) {
            $this->assertTrue($resource::canViewAny(), $this->manager->username.' '.$resource);
        }

        foreach (['owner'] as $role) {
            $text = implode(' ', config("panduan.peran.$role.langkah"));
            foreach (['Perlu perhatian', 'Laporan Keuangan', 'Laporan Packing', 'Laporan Region', 'Masukan Pengguna'] as $needle) {
                $this->assertStringContainsString($needle, $text, "$role: $needle");
            }
        }
        $holdingText = implode(' ', config('panduan.peran.manajer_holding.langkah'));
        $this->assertStringContainsString('Persetujuan Koreksi Stok', $holdingText);
    }
}
