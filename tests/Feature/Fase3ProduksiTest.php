<?php

namespace Tests\Feature;

use App\Filament\Pages\BahanMentah;
use App\Filament\Resources\ProductionBatches\Pages\ListProductionBatches;
use App\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use App\Filament\Resources\WarehouseStocks\Pages\ViewWarehouseStock;
use App\Filament\Resources\WarehouseStocks\RelationManagers\LotsRelationManager;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\ProductionSetting;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLot;
use App\Models\WarehouseStockMovement;
use App\Services\Dsh\ProductionReportService;
use App\Services\Dsh\ScmInsightsService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\WarehouseLotService;
use App\Services\Scm\WarehouseStockService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Fase 3A/3B: lot kedaluwarsa tak boleh dikemas, buang lot, batas kemas, PO susulan, produksi stok, penuhi dari stok. */
class Fase3ProduksiTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;
    private Outlet $outlet;
    private User $spv;
    private User $spvPacking;
    private Ingredient $milk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $packing = Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A']);
        $this->spv = $this->user('spv_produksi', $this->produksi);
        $this->spvPacking = $this->user('spv_packing', $packing);
        $this->milk = Ingredient::create(['name' => 'Susu', 'unit' => 'ml', 'track_expiry' => true, 'shelf_life_days' => 30]);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function lots(): WarehouseLotService
    {
        return app(WarehouseLotService::class);
    }

    private function lot(string $no, float $qty, ?string $expiry, ?Ingredient $ing = null): WarehouseStockLot
    {
        return $this->lots()->receive($this->produksi->id, ($ing ?? $this->milk)->id, $qty, $no, 'koreksi', $expiry ? now()->parse($expiry) : null);
    }

    private function po(float $qty, ?Ingredient $ing = null, string $status = 'disetujui_spv', string $source = 'manual'): PurchaseOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => $status, 'source' => $source, 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => ($ing ?? $this->milk)->id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty]);

        return $po->fresh();
    }

    private function stock(?Ingredient $ing = null): float
    {
        return (float) WarehouseStock::where('ingredient_id', ($ing ?? $this->milk)->id)->value('current_stock');
    }

    // ---- 3A: lot kedaluwarsa ---------------------------------------------

    public function test_packing_skips_expired_lots_and_reports_them_when_stock_is_insufficient(): void
    {
        $this->lot('LOT-LEWAT', 300, now()->subDays(3)->toDateString());
        $this->lot('LOT-BAIK', 200, now()->addDays(20)->toDateString());

        $alloc = $this->lots()->consume($this->produksi->id, $this->milk->id, 150);
        $this->assertSame('LOT-BAIK', $alloc[0]['lot']->lot_no);          // yang kedaluwarsa dilewati
        $this->assertEquals(300, WarehouseStockLot::where('lot_no', 'LOT-LEWAT')->value('qty_remaining'));

        try {
            $this->lots()->consume($this->produksi->id, $this->milk->id, 100);   // layak kemas tinggal 50
            $this->fail('Harus ditolak: sisanya kedaluwarsa.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('300 kedaluwarsa belum dibuang', $e->getMessage());
        }

        $this->assertEquals(50, $this->lots()->usableQty($this->produksi->id, $this->milk->id));
        $this->assertEquals(300, $this->lots()->expiredQty($this->produksi->id, $this->milk->id));
    }

    public function test_stock_correction_still_counts_expired_stock_physically(): void
    {
        $this->lot('LOT-LEWAT', 300, now()->subDay()->toDateString());
        $this->lot('LOT-BAIK', 200, now()->addDays(20)->toDateString());

        app(WarehouseStockService::class)->adjust($this->milk, 250, 'stock_opname', null, $this->spv);

        $this->assertEquals(250, $this->stock());
        $this->assertEquals(50, WarehouseStockLot::where('lot_no', 'LOT-LEWAT')->value('qty_remaining'));   // opname mengurangi yang paling tua dulu, termasuk yang kedaluwarsa
        $this->assertEquals(200, WarehouseStockLot::where('lot_no', 'LOT-BAIK')->value('qty_remaining'));
    }

    public function test_discard_lot_logs_movement_and_enforces_reason_rules(): void
    {
        $expired = $this->lot('LOT-LEWAT', 300, now()->subDays(2)->toDateString());
        $fresh = $this->lot('LOT-BAIK', 200, now()->addDays(20)->toDateString());
        $svc = app(WarehouseStockService::class);

        $m = $svc->discardLot($expired, 120, 'kedaluwarsa', null, $this->spv);

        $this->assertSame('buang', $m->type);
        $this->assertEquals(-120, $m->qty);
        $this->assertEquals(180, $expired->fresh()->qty_remaining);
        $this->assertEquals(380, $this->stock());
        $this->assertDatabaseHas('activity_logs', ['action' => 'stock.discarded']);

        foreach ([
            fn () => $svc->discardLot($fresh, 10, 'kedaluwarsa', null, $this->spv),   // belum kedaluwarsa
            fn () => $svc->discardLot($fresh, 10, 'lainnya', ' ', $this->spv),         // keterangan wajib
            fn () => $svc->discardLot($fresh, 9999, 'rusak', null, $this->spv),         // melebihi sisa
            fn () => $svc->discardLot($fresh, 0, 'rusak', null, $this->spv),
            fn () => $svc->discardLot($fresh, 5, 'ngawur', null, $this->spv),
        ] as $i => $bad) {
            try {
                $bad();
                $this->fail("Kasus {$i} harus ditolak");
            } catch (RuntimeException) {
            }
        }

        $this->assertEquals(380, $this->stock());                                       // tidak ada yang bocor
        $svc->discardLot($fresh, 5, 'rusak', null, $this->spv);                         // lot belum kedaluwarsa boleh dibuang karena rusak
        $this->assertEquals(375, $this->stock());
    }

    public function test_discard_all_expired_only_touches_expired_lots(): void
    {
        $this->lot('A', 100, now()->subDays(5)->toDateString());
        $this->lot('B', 40, now()->subDay()->toDateString());
        $this->lot('C', 70, now()->addDays(9)->toDateString());

        $n = app(WarehouseStockService::class)->discardExpired($this->milk, $this->spv);

        $this->assertSame(2, $n);
        $this->assertEquals(70, $this->stock());
        $this->assertSame(2, WarehouseStockMovement::where('type', 'buang')->count());
    }

    public function test_stock_status_and_widget_use_usable_stock_only(): void
    {
        ProductionSetting::create(['ingredient_id' => $this->milk->id, 'target_daily_qty' => 100, 'min_stock_qty' => 150]);
        $this->lot('LEWAT', 500, now()->subDay()->toDateString());
        $this->lot('BAIK', 100, now()->addDays(40)->toDateString());

        $row = collect(app(ScmInsightsService::class)->warehouseStock())->firstWhere('name', 'Susu');

        $this->assertEquals(100, $row['stock']);            // 500 kedaluwarsa tidak dihitung
        $this->assertEquals(500, $row['expired']);
        $this->assertSame('menipis', $row['status']);        // 100 < minimum 150, walau total 600
    }

    // ---- 3A: batas kemas --------------------------------------------------

    private function producedPacking(float $qty): array
    {
        $po = $this->po($qty);
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po, $this->spv);
        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => $qty]]);

        return [$po, $batch->fresh(), app(PackingOrderService::class)->start($batch->fresh(), $this->spvPacking)];
    }

    public function test_packing_cannot_exceed_po_quantity_or_use_items_outside_the_po(): void
    {
        $this->lot('STOK-LAIN', 1000, now()->addDays(30)->toDateString());       // stok cukup, tapi bukan hak PO ini
        [, , $packing] = $this->producedPacking(100);
        $other = Ingredient::create(['name' => 'Gula', 'unit' => 'g']);
        $svc = app(PackingOrderService::class);

        foreach ([
            [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 101]],
            [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 60], ['ingredient_id' => $this->milk->id, 'qty_dikemas' => 60]],
            [['ingredient_id' => $other->id, 'qty_dikemas' => 5]],
        ] as $i => $items) {
            try {
                $svc->pack($packing, $items);
                $this->fail("Kasus {$i} harus ditolak");
            } catch (RuntimeException) {
                $this->assertSame('menunggu', $packing->fresh()->status);
            }
        }

        $svc->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]);
        $this->assertSame('dikemas', $packing->fresh()->status);
    }

    // ---- 3A: kekurangan produksi → PO susulan ----------------------------

    public function test_shortfall_requires_reason_and_creates_a_priority_backorder(): void
    {
        $po = $this->po(500);
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po, $this->spv);
        $items = [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 420]];

        try {
            $svc->finish($batch, $items);
            $this->fail('Alasan wajib');
        } catch (RuntimeException) {
            $this->assertSame('diproses', $batch->fresh()->status);
        }

        try {
            $svc->finish($batch, $items, 'lainnya');                       // lainnya wajib keterangan
            $this->fail('Keterangan wajib');
        } catch (RuntimeException) {
        }

        $svc->finish($batch, $items, 'bahan_kurang', true);

        $bo = PurchaseOrder::where('source', 'susulan')->first();
        $this->assertSame($po->id, $bo->parent_po_id);
        $this->assertSame('disetujui_spv', $bo->status);                    // tanpa approval ulang
        $this->assertEquals(80, $bo->items->first()->qty_disetujui);
        $this->assertSame('bahan_kurang', $batch->fresh()->shortfall_reason);
        $this->assertDatabaseHas('activity_logs', ['action' => 'production.backorder']);
    }

    public function test_shortfall_without_backorder_or_full_result_creates_no_extra_po(): void
    {
        $svc = app(ProductionBatchService::class);

        $b1 = $svc->start($this->po(200), $this->spv);
        $svc->finish($b1, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 150]], 'kendala_alat', false);
        $b2 = $svc->start($this->po(100), $this->spv);
        $svc->finish($b2, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 100]]);

        $this->assertSame(0, PurchaseOrder::where('source', 'susulan')->count());
    }

    public function test_backorder_is_listed_with_priority_tag_and_task_in_order_masuk(): void
    {
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($this->po(300), $this->spv);
        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 250]], 'waktu_tidak_cukup');
        $normal = $this->po(50);
        $normal->update(['approved_at' => now()->subDays(5)]);
        $this->actingAs($this->spv);

        $bo = PurchaseOrder::where('source', 'susulan')->first();
        Livewire::test(ListProductionOrders::class)->assertCanSeeTableRecords([$bo, $normal], inOrder: true);   // susulan di atas walau lebih baru

        $keys = array_column(app(\App\Services\Dsh\TaskInboxService::class)->forUser($this->spv)['tasks'], 'key');
        $this->assertContains('po_susulan', $keys);
        $this->assertSame(1, collect(app(\App\Services\Dsh\TaskInboxService::class)->forUser($this->spv)['tasks'])->firstWhere('key', 'po_produksi')['count']);
    }

    // ---- 3B: produksi stok ------------------------------------------------

    public function test_stock_production_runs_without_po_and_adds_lots_but_is_never_packed(): void
    {
        $svc = app(ProductionBatchService::class);
        $batch = $svc->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 300], ['ingredient_id' => $this->milk->id, 'qty' => 200]]);

        $this->assertSame('stok', $batch->kind);
        $this->assertNull($batch->purchase_order_id);
        $this->assertStringStartsWith('STOK-', $batch->batch_no);
        $this->assertEquals(500, $batch->plan_items[0]['qty']);              // baris bahan yang sama digabung

        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 480]]);   // tanpa alasan: stok tidak punya PO

        $this->assertEquals(480, $this->stock());
        $this->assertEquals(500, $batch->fresh()->items->first()->qty_rencana);
        $this->assertSame(0, PurchaseOrder::count());

        $this->expectException(RuntimeException::class);
        app(PackingOrderService::class)->start($batch->fresh(), $this->spvPacking);
    }

    public function test_stock_production_validation_and_cancel(): void
    {
        $svc = app(ProductionBatchService::class);
        $inactive = Ingredient::create(['name' => 'Lama', 'unit' => 'g', 'is_active' => false]);

        foreach ([[], [['ingredient_id' => $this->milk->id, 'qty' => 0]], [['ingredient_id' => $inactive->id, 'qty' => 5]]] as $plan) {
            try {
                $svc->startStock($this->spv, $plan);
                $this->fail('Harus ditolak');
            } catch (RuntimeException) {
            }
        }
        $this->assertSame(0, ProductionBatch::count());

        $batch = $svc->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 10]]);
        $svc->cancel($batch, $this->spv, 'kendala_alat', null);                 // PO kosong tidak boleh membuat error
        $this->assertSame('dibatalkan', $batch->fresh()->status);
    }

    public function test_stock_suggestions_cover_only_items_below_minimum(): void
    {
        config(['production.stock_days' => 3]);
        $gula = Ingredient::create(['name' => 'Gula', 'unit' => 'g']);
        ProductionSetting::create(['ingredient_id' => $this->milk->id, 'target_daily_qty' => 100, 'min_stock_qty' => 150]);
        ProductionSetting::create(['ingredient_id' => $gula->id, 'target_daily_qty' => 50, 'min_stock_qty' => 40]);
        $this->lot('M', 120, now()->addDays(30)->toDateString());                       // susu 120 < 150 → disarankan
        $this->lot('G', 500, null, $gula);                                              // gula aman

        $s = app(ProductionBatchService::class)->stockSuggestions();

        $this->assertCount(1, $s);
        $this->assertSame($this->milk->id, $s[0]['ingredient_id']);
        $this->assertEquals(180, $s[0]['qty']);                                         // 100 × 3 − 120
    }

    public function test_produksi_stok_header_action_starts_a_stock_batch(): void
    {
        ProductionSetting::create(['ingredient_id' => $this->milk->id, 'target_daily_qty' => 100, 'min_stock_qty' => 150]);
        $this->actingAs($this->spv);

        Livewire::test(ListProductionBatches::class)
            ->callAction('produksiStok', ['plan' => [['ingredient_id' => $this->milk->id, 'qty' => 250]]])
            ->assertHasNoActionErrors();

        $batch = ProductionBatch::first();
        $this->assertSame('stok', $batch->kind);
        $this->assertSame($this->spv->id, $batch->produced_by);
    }

    // ---- 3B: penuhi dari stok ---------------------------------------------

    public function test_fulfill_from_stock_requires_enough_usable_stock(): void
    {
        $this->lot('LEWAT', 400, now()->subDay()->toDateString());
        $this->lot('BAIK', 60, now()->addDays(10)->toDateString());
        $po = $this->po(100);

        try {
            app(ProductionBatchService::class)->fulfillFromStock($po, $this->spv);
            $this->fail('Stok layak kemas hanya 60');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('belum cukup', $e->getMessage());
        }

        $this->assertSame('disetujui_spv', $po->fresh()->status);
        $this->assertSame(0, ProductionBatch::count());
    }

    public function test_fulfill_from_stock_creates_finished_batch_reserves_stock_and_leaves_it_for_packing(): void
    {
        $this->lot('STOK', 500, now()->addDays(30)->toDateString());
        $po1 = $this->po(300);
        $po2 = $this->po(300);
        $svc = app(ProductionBatchService::class);

        $batch = $svc->fulfillFromStock($po1, $this->spv);

        $this->assertSame('dari_stok', $batch->kind);
        $this->assertSame('selesai', $batch->status);
        $this->assertSame('diproses_produksi', $po1->fresh()->status);
        $this->assertEquals(500, $this->stock());                                       // stok belum keluar, baru saat dikemas
        $this->assertDatabaseCount('warehouse_stock_movements', 0);                    // belum ada gerakan stok sama sekali

        // Stok 300 sudah dicadangkan → PO kedua tidak bisa memakai stok yang sama.
        $this->assertEquals(200, $this->lots()->usableQty($this->produksi->id, $this->milk->id));
        try {
            $svc->fulfillFromStock($po2, $this->spv);
            $this->fail('Stok sudah dicadangkan');
        } catch (RuntimeException) {
        }

        // PO pertama tetap bisa dikemas penuh, lalu cadangan terlepas.
        $packing = app(PackingOrderService::class)->start($batch, $this->spvPacking);
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 300]]);

        $this->assertEquals(200, $this->stock());
        $this->assertEquals(200, $this->lots()->usableQty($this->produksi->id, $this->milk->id));
        $this->assertSame(1, PackingOrder::count());
    }

    public function test_finished_unpacked_batches_reserve_their_stock_against_from_stock_fulfilment(): void
    {
        [, , $packing] = $this->producedPacking(400);                                   // 400 sudah milik PO ini, belum dikemas
        $po = $this->po(100);

        $this->assertEquals(0, $this->lots()->usableQty($this->produksi->id, $this->milk->id));
        $this->expectException(RuntimeException::class);
        app(ProductionBatchService::class)->fulfillFromStock($po, $this->spv);
    }

    public function test_order_masuk_offers_fulfil_from_stock_only_when_stock_is_enough(): void
    {
        $this->lot('STOK', 150, now()->addDays(30)->toDateString());
        $enough = $this->po(100);
        $notEnough = $this->po(200);
        $this->actingAs($this->spv);

        Livewire::test(ListProductionOrders::class)
            ->assertTableActionVisible('fromStock', $enough)
            ->assertTableActionHidden('fromStock', $notEnough)
            ->callAction(TestAction::make('fromStock')->table($enough))
            ->assertNotified();

        $this->assertSame('dari_stok', ProductionBatch::first()->kind);
        Livewire::test(ListProductionOrders::class)->assertCanNotSeeTableRecords([$enough]);
    }

    public function test_report_excludes_from_stock_batches_from_production_volume(): void
    {
        $this->lot('STOK', 500, now()->addDays(30)->toDateString());
        ProductionSetting::create(['ingredient_id' => $this->milk->id, 'target_daily_qty' => 50, 'min_stock_qty' => 10]);
        $svc = app(ProductionBatchService::class);
        $svc->fulfillFromStock($this->po(200), $this->spv);
        $stok = $svc->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 120]]);
        $svc->finish($stok, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 120]]);

        [$from, $to] = ProductionReportService::range('7_hari');
        $r = app(ProductionReportService::class)->build($from, $to);

        $this->assertSame(1, $r['kpi']['batchSelesai']);                // hanya produksi stok; yang dari stok bukan produksi
        $this->assertSame(1, $r['kpi']['batchStok']);
        $this->assertSame(1, $r['kpi']['dariStok']);
        $this->assertEquals(120, $r['perIngredient'][0]['hasil']);
    }

    // ---- UI lot & halaman catatan ----------------------------------------

    public function test_lots_relation_manager_discards_a_lot_for_spv_produksi(): void
    {
        $lot = $this->lot('LOT-LEWAT', 80, now()->subDay()->toDateString());
        $stock = WarehouseStock::first();
        $this->actingAs($this->spv);

        Livewire::test(LotsRelationManager::class, ['ownerRecord' => $stock, 'pageClass' => ViewWarehouseStock::class])
            ->callAction(TestAction::make('discard')->table($lot), ['qty' => 30, 'reason' => 'kedaluwarsa', 'note' => null])
            ->assertHasNoActionErrors();

        $this->assertEquals(50, $lot->fresh()->qty_remaining);
        $this->assertEquals(50, $this->stock());
    }

    public function test_raw_material_notes_page_is_visible_to_production_and_management_only(): void
    {
        $holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);

        $this->actingAs($this->spv);
        $this->assertTrue(BahanMentah::canAccess());
        $this->actingAs($this->user('manajer_holding', $holding));
        $this->assertTrue(BahanMentah::canAccess());
        $this->actingAs($this->spvPacking);
        $this->assertFalse(BahanMentah::canAccess());

        $this->actingAs($this->spv);
        Livewire::test(BahanMentah::class)->assertOk()->assertSee('belum aktif')->assertSee('Data yang dibutuhkan dari klien');
    }
}
