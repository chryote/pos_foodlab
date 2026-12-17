<?php

namespace Tests\Feature;

use App\Filament\Pages\LaporanProduksi;
use App\Filament\Resources\PackingOrders\Pages\ListPackingOrders;
use App\Filament\Resources\ProductionBatches\Pages\ListProductionBatches;
use App\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use App\Filament\Widgets\ExpiryWatchWidget;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\ProductionSetting;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WarehouseStockLot;
use App\Services\Dsh\ProductionReportService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\PurchaseOrderService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Tahap 1 SPV Produksi: Order Masuk, batch (selesai/batal), QC gagal di UI, laporan, lonceng & peringatan kedaluwarsa. */
class ProductionUiTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;
    private Company $packing;
    private Outlet $outlet;
    private User $spvProduksi;
    private User $spvPacking;
    private Ingredient $milk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->packing = Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A']);
        $this->spvProduksi = $this->user('spv_produksi', $this->produksi);
        $this->spvPacking = $this->user('spv_packing', $this->packing);
        $this->milk = Ingredient::create(['name' => 'Susu', 'unit' => 'ml', 'track_expiry' => true, 'shelf_life_days' => 30]);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function approvedPo(float $qty = 100): PurchaseOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'menunggu_approval_spv', 'source' => 'manual']);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => $qty]);
        app(PurchaseOrderService::class)->approve($po->fresh('items'), [], $this->spvProduksi);

        return $po->fresh();
    }

    private function packedFailedPackage(): array
    {
        $po = $this->approvedPo(100);
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po, $this->spvProduksi);
        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 100]]);
        $packing = app(PackingOrderService::class)->start($batch->fresh(), $this->spvPacking);
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]);
        app(PackingOrderService::class)->qc($packing->fresh(), $this->spvPacking, false, null, 'kemasan_rusak', ['qc/a.png']);

        return [$po, $batch->fresh(), $packing->fresh()];
    }

    // ---- Order Masuk ------------------------------------------------------

    public function test_order_masuk_lists_only_approved_orders_without_active_batch_and_tags_rework(): void
    {
        $fresh = $this->approvedPo();
        $started = $this->approvedPo();
        app(ProductionBatchService::class)->start($started, $this->spvProduksi);
        [$rework] = $this->packedFailedPackage();
        app(PackingOrderService::class)->destroy(PackingOrder::first(), $this->spvPacking, 'Dimusnahkan');
        $pending = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-MENUNGGU', 'status' => 'menunggu_approval_spv', 'source' => 'manual']);

        $this->actingAs($this->spvProduksi);

        Livewire::test(ListProductionOrders::class)
            ->assertCanSeeTableRecords([$fresh, $rework->fresh()])
            ->assertCanNotSeeTableRecords([$started, $pending]);

        $this->assertTrue($rework->fresh()->isRework());
        $this->assertFalse($fresh->isRework());
    }

    public function test_starting_production_from_order_masuk_row_creates_batch_and_removes_order(): void
    {
        $po = $this->approvedPo();
        $this->actingAs($this->spvProduksi);

        Livewire::test(ListProductionOrders::class)
            ->callAction(TestAction::make('start')->table($po))
            ->assertNotified();

        $this->assertDatabaseHas('production_batches', ['purchase_order_id' => $po->id, 'status' => 'diproses']);
        $this->assertSame('diproses_produksi', $po->fresh()->status);

        Livewire::test(ListProductionOrders::class)->assertCanNotSeeTableRecords([$po]);
    }

    public function test_only_spv_produksi_can_open_order_masuk(): void
    {
        $this->actingAs($this->spvPacking);
        $this->assertFalse(\App\Filament\Resources\ProductionOrders\ProductionOrderResource::canViewAny());
        $this->assertFalse(LaporanProduksi::canAccess());

        $this->actingAs($this->spvProduksi);
        $this->assertTrue(\App\Filament\Resources\ProductionOrders\ProductionOrderResource::canViewAny());
        $this->assertTrue(LaporanProduksi::canAccess());
    }

    // ---- Batch ------------------------------------------------------------

    public function test_finish_action_records_lot_with_chosen_expiry(): void
    {
        $po = $this->approvedPo(300);
        $batch = app(ProductionBatchService::class)->start($po, $this->spvProduksi);
        $this->actingAs($this->spvProduksi);
        $expiry = now()->addDays(45)->toDateString();

        Livewire::test(ListProductionBatches::class)
            ->callAction(TestAction::make('finish')->table($batch), [
                'items' => [['ingredient_id' => $this->milk->id, 'track_expiry' => true, 'plan_qty' => 300, 'qty_dihasilkan' => 290, 'expiry_date' => $expiry]],
                'shortfall_reason' => 'kendala_alat',
                'create_backorder' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('purchase_orders', ['source' => 'susulan', 'parent_po_id' => $po->id, 'status' => 'disetujui_spv']);

        $lot = WarehouseStockLot::where('ingredient_id', $this->milk->id)->first();
        $this->assertEquals(290, $lot->qty_remaining);
        $this->assertSame($expiry, $lot->expiry_date->toDateString());
        $this->assertEquals(300, $batch->items()->first()->qty_rencana);
    }

    public function test_cancel_action_requires_reason_and_returns_po_to_order_masuk(): void
    {
        $po = $this->approvedPo();
        $batch = app(ProductionBatchService::class)->start($po, $this->spvProduksi);
        $this->actingAs($this->spvProduksi);

        Livewire::test(ListProductionBatches::class)
            ->callAction(TestAction::make('cancel')->table($batch), ['reason' => null])
            ->assertHasActionErrors(['reason' => 'required']);

        Livewire::test(ListProductionBatches::class)
            ->callAction(TestAction::make('cancel')->table($batch), ['reason' => 'kendala_alat', 'note' => null])
            ->assertHasNoActionErrors();

        $this->assertSame('dibatalkan', $batch->fresh()->status);
        $this->assertSame('disetujui_spv', $po->fresh()->status);
    }

    // ---- QC gagal di UI ---------------------------------------------------

    public function test_qc_fail_modal_requires_a_reason_and_records_it(): void
    {
        $po = $this->approvedPo();
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po, $this->spvProduksi);
        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 100]]);
        $packing = app(PackingOrderService::class)->start($batch->fresh(), $this->spvPacking);
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]);
        $this->actingAs($this->spvPacking);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('qcFail')->table($packing), ['reason' => null])
            ->assertHasActionErrors(['reason' => 'required']);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('qcFail')->table($packing), ['reason' => 'label_salah', 'note' => 'Label terbalik'])
            ->assertHasActionErrors(['photos' => 'required']);                                                   // foto bukti wajib

        \Illuminate\Support\Facades\Storage::fake('public');
        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('qcFail')->table($packing), ['reason' => 'label_salah', 'note' => 'Label terbalik', 'photos' => [\Illuminate\Http\UploadedFile::fake()->image('label.jpg')]])
            ->assertHasNoActionErrors();

        $this->assertSame('qc_gagal', $packing->fresh()->status);
        $this->assertSame('label_salah', $packing->fresh()->qc_fail_reason);
        $this->assertCount(1, $packing->fresh()->qc_photo_paths);
        $this->assertSame($packing->fresh()->qc_photo_paths, $packing->fresh()->qc_fail_photo_paths);
    }

    public function test_repack_and_destroy_actions_follow_the_rules(): void
    {
        [, , $packing] = $this->packedFailedPackage();
        $this->actingAs($this->spvPacking);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('repack')->table($packing), ['note' => 'Ganti kemasan'])
            ->assertHasNoActionErrors();
        $this->assertSame('dikemas', $packing->fresh()->status);
        $this->assertSame(1, $packing->fresh()->repack_count);

        app(PackingOrderService::class)->qc($packing->fresh(), $this->spvPacking, false, null, 'produk_cacat', ['qc/a.png']);
        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('destroy')->table($packing), ['note' => null])
            ->assertHasActionErrors(['note' => 'required']);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('destroy')->table($packing), ['note' => 'Dimusnahkan'])
            ->assertHasNoActionErrors();
        $this->assertSame('dimusnahkan', $packing->fresh()->status);
    }

    public function test_repack_button_is_hidden_after_two_repacks(): void
    {
        [, , $packing] = $this->packedFailedPackage();
        $svc = app(PackingOrderService::class);
        $svc->repack($packing->fresh(), $this->spvPacking);
        $svc->qc($packing->fresh(), $this->spvPacking, false, null, 'kemasan_rusak', ['qc/a.png']);
        $svc->repack($packing->fresh(), $this->spvPacking);
        $svc->qc($packing->fresh(), $this->spvPacking, false, null, 'kemasan_rusak', ['qc/a.png']);
        $this->actingAs($this->spvPacking);

        Livewire::test(ListPackingOrders::class)
            ->assertTableActionHidden('repack', $packing->fresh())
            ->assertTableActionVisible('destroy', $packing->fresh());
    }

    // ---- Lonceng, peringatan, laporan ------------------------------------

    public function test_task_inbox_separates_rework_and_warns_about_expiring_lots(): void
    {
        [, $batch, $packing] = $this->packedFailedPackage();
        $this->approvedPo();                       // order baru biasa
        app(PackingOrderService::class)->destroy($packing, $this->spvPacking, 'Dimusnahkan');

        WarehouseStockLot::create(['company_id' => $this->produksi->id, 'ingredient_id' => $this->milk->id, 'lot_no' => 'L1', 'source' => 'produksi',
            'expiry_date' => now()->addDays(10)->toDateString(), 'qty_received' => 50, 'qty_remaining' => 50, 'received_at' => now()]);
        WarehouseStockLot::create(['company_id' => $this->produksi->id, 'ingredient_id' => $this->milk->id, 'lot_no' => 'L2', 'source' => 'produksi',
            'expiry_date' => now()->addDays(120)->toDateString(), 'qty_received' => 50, 'qty_remaining' => 50, 'received_at' => now()]);

        $inbox = app(TaskInboxService::class)->forUser($this->spvProduksi);
        $keys = array_column($inbox['tasks'], 'key');
        $this->assertContains('po_rework', $keys);
        $this->assertContains('po_produksi', $keys);
        $this->assertSame(1, collect($inbox['tasks'])->firstWhere('key', 'po_rework')['count']);
        $this->assertSame(1, collect($inbox['tasks'])->firstWhere('key', 'po_produksi')['count']);   // rework tidak dihitung dua kali

        $alert = collect($inbox['alerts'])->firstWhere('key', 'alert_kedaluwarsa');
        $this->assertSame(1, $alert['count']);                                                       // hanya lot ≤ 30 hari

        $packInbox = app(TaskInboxService::class)->forUser($this->spvPacking);
        $this->assertNotContains('qc_failed', array_column($packInbox['tasks'], 'key'));            // sudah dimusnahkan
    }

    public function test_qc_failed_package_is_a_task_for_spv_packing(): void
    {
        $this->packedFailedPackage();

        $keys = array_column(app(TaskInboxService::class)->forUser($this->spvPacking)['tasks'], 'key');
        $this->assertContains('qc_failed', $keys);
    }

    public function test_expiry_widget_only_shows_for_spv_produksi_when_there_are_lots_to_watch(): void
    {
        $this->actingAs($this->spvProduksi);
        $this->assertFalse(ExpiryWatchWidget::canView());

        WarehouseStockLot::create(['company_id' => $this->produksi->id, 'ingredient_id' => $this->milk->id, 'lot_no' => 'L1', 'source' => 'produksi',
            'expiry_date' => now()->subDay()->toDateString(), 'qty_received' => 5, 'qty_remaining' => 5, 'received_at' => now()]);
        $this->assertTrue(ExpiryWatchWidget::canView());

        $this->actingAs($this->spvPacking);
        $this->assertFalse(ExpiryWatchWidget::canView());
    }

    public function test_production_report_counts_quality_and_yield_for_the_period(): void
    {
        ProductionSetting::create(['ingredient_id' => $this->milk->id, 'target_daily_qty' => 50, 'min_stock_qty' => 10]);
        [, , $failed] = $this->packedFailedPackage();                 // 1 QC gagal
        app(PackingOrderService::class)->repack($failed, $this->spvPacking);
        $svc = app(ProductionBatchService::class);
        $short = $svc->start($this->approvedPo(200), $this->spvProduksi);
        $svc->finish($short, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 180]], 'kendala_alat');   // 90% dari rencana
        $cancelled = $svc->start($this->approvedPo(), $this->spvProduksi);
        $svc->cancel($cancelled, $this->spvProduksi, 'salah_mulai', null);

        [$from, $to] = ProductionReportService::range('7_hari');
        $r = app(ProductionReportService::class)->build($from, $to);

        $this->assertSame(2, $r['kpi']['batchSelesai']);
        $this->assertSame(95, $r['kpi']['avgYield']);                 // rata-rata (100 + 90) / 2
        $this->assertSame(1, $r['kpi']['qcGagal']);
        $this->assertSame(1, $r['kpi']['kemasUlang']);
        $this->assertSame(1, $r['kpi']['dibatalkan']);
        $this->assertSame('Kemasan rusak / bocor', $r['failReasons'][0]['label']);
        $this->assertSame(7, $r['days']);
        $this->assertEquals(350, $r['perIngredient'][0]['target']);   // 50 × 7 hari
        $this->assertEquals(280, $r['perIngredient'][0]['hasil']);    // 100 + 180
    }

    public function test_laporan_produksi_page_renders_for_spv_produksi(): void
    {
        $this->packedFailedPackage();
        $this->actingAs($this->spvProduksi);

        Livewire::test(LaporanProduksi::class)
            ->assertOk()
            ->assertSee('Realisasi per bahan')
            ->set('period', 'kustom')
            ->set('from', now()->subDays(3)->toDateString())
            ->set('to', now()->toDateString())
            ->assertSee('Penyebab QC gagal');
    }
}
