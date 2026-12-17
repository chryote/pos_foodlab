<?php

namespace Tests\Feature;

use App\Filament\Resources\PackingOrders\Pages\ListPackingOrders;
use App\Filament\Resources\PackingOrders\Schemas\PackingOrderInfolist;
use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\Dsh\ScmInsightsService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\WarehouseLotService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Perbaikan modul Packing (2026-10-03, setelah audit): kemas ganda, jumlah negatif / melebihi hasil batch,
 * kemas kurang → alasan + PO susulan, penguncian QC/kemas ulang/musnahkan, paket ganda per batch,
 * antrean tanpa batch stok, dan tampilan (aksi di kiri, "yang harus dikemas", packing list).
 */
class PackingPerbaikanTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;
    private Outlet $outlet;
    private User $spv;
    private User $packer;
    private Ingredient $milk;
    private Ingredient $cup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $packing = Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A']);
        $this->spv = $this->user('spv_produksi', $this->produksi);
        $this->packer = $this->user('spv_packing', $packing);
        $this->milk = Ingredient::create(['name' => 'Susu', 'unit' => 'ml', 'track_expiry' => true, 'shelf_life_days' => 30]);
        $this->cup = Ingredient::create(['name' => 'Cup', 'unit' => 'pcs']);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function packing(): PackingOrderService
    {
        return app(PackingOrderService::class);
    }

    /**
     * PO (ordered: [ingredient_id => qty]) → batch selesai dengan hasil (produced) → paket menunggu.
     *
     * @return array{0: PurchaseOrder, 1: ProductionBatch, 2: PackingOrder}
     */
    private function waitingPackage(array $ordered, ?array $produced = null): array
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);

        foreach ($ordered as $id => $qty) {
            $po->items()->create(['ingredient_id' => $id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty, 'unit_price' => 10]);
        }

        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po->fresh(), $this->spv);
        $produced ??= $ordered;
        $batch = $svc->finish(
            $batch,
            collect($produced)->map(fn ($q, $id) => ['ingredient_id' => $id, 'qty_dihasilkan' => $q, 'expiry_date' => now()->addDays(60)->toDateString()])->values()->all(),
            'bahan_kurang',
            false,
        );

        return [$po->fresh(), $batch, $this->packing()->start($batch, $this->packer)];
    }

    private function stock(?Ingredient $ing = null): float
    {
        return (float) WarehouseStock::where('ingredient_id', ($ing ?? $this->milk)->id)->value('current_stock');
    }

    private function expectFailure(callable $fn, string $contains): void
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }

        $this->fail("Harus ditolak dengan pesan berisi: {$contains}");
    }

    // ---- kemas ganda, jumlah tidak sah ------------------------------------

    public function test_packing_twice_from_a_stale_copy_does_not_cut_the_stock_twice(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 100]);
        app(WarehouseLotService::class)->receive($this->produksi->id, $this->milk->id, 500, 'EXTRA', 'koreksi', now()->addDays(40));   // supaya pemotongan kedua tidak gagal karena stok
        $stale = PackingOrder::find($pack->id);
        $before = $this->stock();

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]);
        $this->expectFailure(fn () => $this->packing()->pack($stale, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]), 'sudah dikemas');

        $this->assertEquals($before - 100, $this->stock());
        $this->assertSame(1, $pack->items()->count());
    }

    public function test_negative_zero_and_foreign_quantities_are_rejected(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 50]);
        $before = $this->stock();

        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => -40]]), '0 atau lebih');
        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 'abc']]), '0 atau lebih');
        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 0]]), 'lebih dari 0');
        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->cup->id, 'qty_dikemas' => 5]]), 'tidak ada di PO');

        $this->assertEquals($before, $this->stock());
        $this->assertSame('menunggu', $pack->fresh()->status);
        $this->assertSame(0, $pack->items()->count());
    }

    public function test_packing_cannot_exceed_the_batch_result_even_if_the_po_asks_for_more(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 100], [$this->milk->id => 60]);   // PO 100, hasil batch 60
        app(WarehouseLotService::class)->receive($this->produksi->id, $this->milk->id, 500, 'EXTRA', 'koreksi', now()->addDays(40));   // stok bebas yang dulu "dicuri"

        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]), 'melebihi hasil produksi batch');
        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 61]]), 'maksimal 60');

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 60]]);   // pas hasil batch → sah tanpa alasan
        $this->assertSame('dikemas', $pack->fresh()->status);
    }

    public function test_packing_cannot_exceed_the_po_quantity(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 100], [$this->milk->id => 100]);

        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 101]]), 'melebihi pesanan');
    }

    // ---- kemas kurang → alasan + PO susulan -------------------------------

    public function test_packing_less_than_the_batch_result_needs_a_reason_and_creates_a_backorder(): void
    {
        [$po, $batch, $pack] = $this->waitingPackage([$this->milk->id => 100]);

        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 40]]), 'pilih alasan');
        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 40]], null, 'ngawur'), 'pilih alasan');
        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 40]], null, 'lainnya', true, ' '), 'Keterangan wajib');
        $this->assertSame('menunggu', $pack->fresh()->status);
        $this->assertEquals(100, $this->stock());

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 40]], $this->packer, 'barang_rusak');

        $pack->refresh();
        $this->assertSame('dikemas', $pack->status);
        $this->assertSame('barang_rusak', $pack->shortfall_reason);
        $this->assertSame($this->packer->id, $pack->packed_by);
        $this->assertEquals(60, $this->stock());                                                               // 60 sisa tetap di gudang

        $backorder = PurchaseOrder::where('parent_po_id', $po->id)->firstOrFail();
        $this->assertSame('susulan', $backorder->source);
        $this->assertSame('disetujui_spv', $backorder->status);
        $this->assertEquals(60, $backorder->items->first()->qty_disetujui);
        $this->assertEquals(10, $backorder->items->first()->unit_price);                                       // harga PO asal
        $this->assertTrue(ProductionOrderResource::getEloquentQuery()->whereKey($backorder->id)->exists());   // muncul di Order Masuk
        $this->assertNotNull(ActivityLog::where('action', 'packing.backorder')->first());

        // sisa 60 jadi stok bebas yang bisa langsung memenuhi PO susulan
        $this->assertEquals(60, app(WarehouseLotService::class)->usableQty($this->produksi->id, $this->milk->id));
        app(ProductionBatchService::class)->fulfillFromStock($backorder, $this->spv);
    }

    public function test_backorder_can_be_switched_off_and_an_unmentioned_ingredient_counts_as_not_packed(): void
    {
        [$po, , $pack] = $this->waitingPackage([$this->milk->id => 100, $this->cup->id => 20]);

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]], null, 'kemasan_kurang', false);   // cup tidak dikemas sama sekali

        $this->assertSame('dikemas', $pack->fresh()->status);
        $this->assertSame(0, PurchaseOrder::where('parent_po_id', $po->id)->count());                          // tanpa PO susulan
        $this->assertSame(1, $pack->items()->count());                                                         // item nol tidak dicatat
        $this->assertEquals(20, $this->stock($this->cup));
    }

    public function test_unmentioned_ingredient_without_a_reason_is_refused(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 100, $this->cup->id => 20]);

        $this->expectFailure(fn () => $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]), 'pilih alasan');
        $this->assertSame('menunggu', $pack->fresh()->status);
    }

    public function test_packing_exactly_the_batch_result_needs_no_reason_and_makes_no_backorder(): void
    {
        [$po, , $pack] = $this->waitingPackage([$this->milk->id => 100], [$this->milk->id => 60]);

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 60]]);

        $this->assertNull($pack->fresh()->shortfall_reason);
        $this->assertSame(0, PurchaseOrder::where('parent_po_id', $po->id)->count());
    }

    // ---- penguncian QC / kemas ulang / musnahkan --------------------------

    public function test_a_stale_qc_pass_cannot_override_a_qc_failure(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 30]);
        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 30]]);
        $stale = PackingOrder::find($pack->id);

        $this->packing()->qc($pack->fresh(), $this->packer, false, null, 'kemasan_rusak', ['qc/a.png']);
        $this->expectFailure(fn () => $this->packing()->qc($stale, $this->packer, true, null, null, ['qc/a.png'], \App\Support\QcChecklist::allChecked()), 'sudah di-QC');

        $this->assertSame('qc_gagal', $pack->fresh()->status);
    }

    public function test_stale_repack_and_destroy_do_not_apply_twice(): void
    {
        [, $batch, $pack] = $this->waitingPackage([$this->milk->id => 30]);
        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 30]]);
        $this->packing()->qc($pack->fresh(), $this->packer, false, null, 'kemasan_rusak', ['qc/a.png']);

        $stale = PackingOrder::find($pack->id);
        $this->packing()->repack($pack->fresh(), $this->packer);
        $this->expectFailure(fn () => $this->packing()->repack($stale, $this->packer), 'sudah ditindaklanjuti');
        $this->assertSame(1, $pack->fresh()->repack_count);

        $this->packing()->qc($pack->fresh(), $this->packer, false, null, 'kemasan_rusak', ['qc/a.png']);
        $staleDestroy = PackingOrder::find($pack->id);
        $this->packing()->destroy($pack->fresh(), $this->packer, 'Dibuang');
        $this->expectFailure(fn () => $this->packing()->destroy($staleDestroy, $this->packer, 'Dibuang lagi'), 'sudah ditindaklanjuti');

        // PO sudah diproduksi ulang → pemusnahan basi tidak boleh mengembalikan PO ke Order Masuk
        $again = app(ProductionBatchService::class)->start($batch->purchaseOrder->fresh(), $this->spv);
        $this->expectFailure(fn () => $this->packing()->destroy(PackingOrder::find($pack->id), $this->packer, 'Lagi'), 'Hanya paket QC gagal');
        $this->assertSame('diproses_produksi', $batch->purchaseOrder->fresh()->status);
        $this->assertSame('diproses', $again->fresh()->status);
    }

    public function test_a_batch_can_only_have_one_packing_order(): void
    {
        [, $batch, $pack] = $this->waitingPackage([$this->milk->id => 30]);

        // paket dibuat otomatis saat batch selesai; memanggil lagi mengembalikan paket yang sama
        $this->assertSame($pack->id, $this->packing()->ensureFor($batch->fresh())->id);
        $this->assertSame($pack->id, $this->packing()->start($batch->fresh(), $this->packer)->id);
        $this->assertSame(1, PackingOrder::where('production_batch_id', $batch->id)->count());

        $this->expectException(QueryException::class);                                                          // indeks unik database sebagai jaring pengaman
        PackingOrder::create(['production_batch_id' => $batch->id, 'status' => 'menunggu', 'packed_by' => $this->packer->id]);
    }

    // ---- paket dibuat otomatis -----------------------------------------------

    public function test_the_package_is_created_automatically_when_a_batch_finishes(): void
    {
        $svc = app(ProductionBatchService::class);
        $po = $this->po(40);
        $batch = $svc->start($po, $this->spv);

        $this->assertNull($batch->packingOrder);                                                                // masih diproduksi → belum ada paket

        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 40]]);

        $pack = $batch->fresh()->packingOrder;
        $this->assertNotNull($pack);
        $this->assertSame('menunggu', $pack->status);
        $this->assertNull($pack->packed_by);                                                                    // pengemas baru dicatat saat hasil kemas disimpan
        $this->assertNotNull(ActivityLog::where('action', 'packing.created')->first());

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 40]], $this->packer);
        $this->assertSame($this->packer->id, $pack->fresh()->packed_by);
    }

    public function test_a_from_stock_batch_gets_a_package_but_a_stock_batch_does_not(): void
    {
        app(WarehouseLotService::class)->receive($this->produksi->id, $this->milk->id, 500, 'STOK', 'koreksi', now()->addDays(30));
        $svc = app(ProductionBatchService::class);

        $fromStock = $svc->fulfillFromStock($this->po(50), $this->spv);
        $this->assertSame('menunggu', $fromStock->fresh()->packingOrder->status);

        $stok = $svc->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 10]]);
        $svc->finish($stok, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 10]]);
        $this->assertNull($stok->fresh()->packingOrder);                                                        // batch stok masuk gudang, tak dikemas
        $this->assertNull($this->packing()->ensureFor($stok->fresh()));
        $this->assertSame(1, PackingOrder::count());
    }

    public function test_releasing_a_batch_removes_its_package_and_finishing_the_rerun_creates_a_new_one(): void
    {
        [$po, $batch, $pack] = $this->waitingPackage([$this->milk->id => 30]);

        app(ProductionBatchService::class)->release($batch, $this->spv, 'po_dibatalkan', null);
        $this->assertNull(PackingOrder::find($pack->id));

        $again = app(ProductionBatchService::class)->start($po->fresh(), $this->spv);
        app(ProductionBatchService::class)->finish($again, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 30]]);

        $fresh = $again->fresh()->packingOrder;
        $this->assertNotNull($fresh);
        $this->assertNotSame($pack->id, $fresh->id);
        $this->assertSame(1, PackingOrder::count());
    }

    public function test_after_a_destroyed_package_the_rerun_gets_its_own_new_package(): void
    {
        [$po, $batch, $pack] = $this->waitingPackage([$this->milk->id => 30]);
        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 30]]);
        $this->packing()->qc($pack->fresh(), $this->packer, false, null, 'produk_cacat', ['qc/a.png']);
        $this->packing()->destroy($pack->fresh(), $this->packer, 'Dibuang');

        $again = app(ProductionBatchService::class)->start($po->fresh(), $this->spv);
        app(ProductionBatchService::class)->finish($again, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 30]]);

        $this->assertSame('dimusnahkan', $pack->fresh()->status);
        $this->assertSame('menunggu', $again->fresh()->packingOrder->status);
        $this->assertSame(2, PackingOrder::count());
    }

    // ---- antrean tanpa batch stok -----------------------------------------

    public function test_stock_batches_are_not_counted_as_awaiting_packing(): void
    {
        [, , $done] = $this->waitingPackage([$this->milk->id => 30]);
        $this->packing()->pack($done, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 30]]);
        $this->waitingPackage([$this->milk->id => 20]);                                                         // 1 paket menunggu dikemas

        $stok = app(ProductionBatchService::class)->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 10]]);
        app(ProductionBatchService::class)->finish($stok, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 10]]);
        $fromStockBatch = app(ProductionBatchService::class)->fulfillFromStock($this->po(5), $this->spv);       // batch dari stok MEMANG perlu dikemas

        $this->assertNotContains($stok->id, ProductionBatch::awaitingPacking()->pluck('id')->all());
        $this->assertSame(0, ProductionBatch::awaitingPacking()->count());                                      // semua batch non-stok sudah punya paket
        $this->assertSame('menunggu', $fromStockBatch->fresh()->packingOrder->status);
        $this->assertSame(2, PackingOrder::where('status', 'menunggu')->count());                               // 20 + dari stok
        $this->assertSame(2, app(ScmInsightsService::class)->packingQueue()['menungguKemas']);
    }

    private function po(float $qty): PurchaseOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty]);

        return $po->fresh();
    }

    // ---- tampilan ---------------------------------------------------------

    public function test_pack_action_enforces_limits_and_asks_for_a_reason_when_short(): void
    {
        [$po, , $pack] = $this->waitingPackage([$this->milk->id => 100]);
        $this->actingAs($this->packer);
        $row = fn (float $qty) => ['items' => [['ingredient_id' => $this->milk->id, 'produced' => 100, 'max_qty' => 100, 'qty_dikemas' => $qty]]];

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('pack')->table($pack), $row(120))
            ->assertHasActionErrors();
        $this->assertSame('menunggu', $pack->fresh()->status);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('pack')->table($pack), $row(70))
            ->assertHasActionErrors(['shortfall_reason' => 'required']);
        $this->assertSame('menunggu', $pack->fresh()->status);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('pack')->table($pack), $row(70) + ['shortfall_reason' => 'barang_rusak', 'create_backorder' => true])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame('dikemas', $pack->fresh()->status);
        $this->assertSame(1, PurchaseOrder::where('parent_po_id', $po->id)->count());
        $this->assertEquals(30, PurchaseOrder::where('parent_po_id', $po->id)->first()->items->first()->qty_disetujui);
    }

    public function test_pack_form_starts_from_the_maximum_allowed_quantity(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 100], [$this->milk->id => 60]);

        $rows = \App\Filament\Resources\PackingOrders\Tables\PackingOrdersTable::packRows($pack);

        $this->assertCount(1, $rows);
        $this->assertEquals(60, $rows[0]['qty_dikemas']);
        $this->assertEquals(60, $rows[0]['max_qty']);
        $this->assertSame('100 / 60', $rows[0]['plan']);
    }

    public function test_detail_shows_what_must_be_packed_and_what_was_packed(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 100, $this->cup->id => 20]);

        $before = PackingOrderInfolist::toPack($pack);
        $this->assertCount(2, $before);
        $this->assertSame('—', $before[0]['packed']);
        $this->assertSame(now()->addDays(60)->format('d M Y'), $before[0]['expiry']);                          // lot terdekat yang akan dipakai

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]], null, 'kemasan_kurang', false);
        $after = collect(PackingOrderInfolist::toPack($pack->fresh()))->keyBy('name');
        $this->assertSame('100 ml', $after['Susu']['packed']);
        $this->assertSame('—', $after['Cup']['packed']);
    }

    public function test_row_actions_sit_before_the_columns_so_they_stay_visible(): void
    {
        $this->actingAs($this->packer);

        $table = Livewire::test(ListPackingOrders::class)->instance()->getTable();

        $this->assertSame(\Filament\Tables\Enums\RecordActionsPosition::BeforeCells, $table->getRecordActionsPosition());
    }

    public function test_packing_list_pdf_renders_with_shortfall_and_unpacked_items(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 100, $this->cup->id => 20]);
        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 80]], null, 'lainnya', true, 'Tumpah saat pindah');
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('printPackingList')->table($pack->fresh()))
            ->assertHasNoActionErrors();

        $html = view('pdf.packing-list', ['packing' => $pack->fresh()->load('productionBatch.purchaseOrder.outlet', 'productionBatch.purchaseOrder.items', 'productionBatch.items.ingredient', 'items.ingredient', 'items.lots.lot')])->render();
        $this->assertStringContainsString('Dipesan', $html);
        $this->assertStringContainsString('tidak dikemas', $html);
        $this->assertStringContainsString('Tumpah saat pindah', $html);
    }

    // ---- tampilan: urutan, pencarian, label, dasbor, lencana -------------------

    public function test_list_puts_actionable_packages_first_and_oldest_first_within_a_priority(): void
    {
        [, , $waitingOld] = $this->waitingPackage([$this->milk->id => 10]);
        [, , $handedOver] = $this->waitingPackage([$this->milk->id => 11]);
        [, , $qcPending] = $this->waitingPackage([$this->milk->id => 12]);
        [, , $failed] = $this->waitingPackage([$this->milk->id => 13]);
        [, , $waitingNew] = $this->waitingPackage([$this->milk->id => 14]);

        $this->packing()->pack($handedOver, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 11]]);
        $this->packing()->qc($handedOver->fresh(), $this->packer, true, null, null, ['qc/a.png'], \App\Support\QcChecklist::allChecked());
        $shipment = app(\App\Services\Scm\ShipmentService::class)->dispatch($handedOver->fresh(), $this->packer, 'JNE');
        $this->packing()->pack($qcPending, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 12]]);
        $this->packing()->pack($failed, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 13]]);
        $this->packing()->qc($failed->fresh(), $this->packer, false, null, 'label_salah', ['qc/a.png']);
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->assertCanSeeTableRecords([$failed, $qcPending, $waitingOld, $waitingNew, $handedOver], inOrder: true);   // QC gagal → menunggu QC → menunggu dikemas (lama dulu) → sudah diserahkan
    }

    public function test_search_finds_packages_by_outlet_name_too(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 10]);
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->searchTable('Outlet A')
            ->assertCanSeeTableRecords([$pack])
            ->searchTable('tidak-ada-outlet-ini')
            ->assertCanNotSeeTableRecords([$pack]);
    }

    public function test_the_list_has_no_manual_start_button_and_a_needs_action_filter(): void
    {
        [, , $waiting] = $this->waitingPackage([$this->milk->id => 10]);
        [, , $done] = $this->waitingPackage([$this->milk->id => 11]);
        $this->packing()->pack($done, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 11]]);
        $this->packing()->qc($done->fresh(), $this->packer, true, null, null, ['qc/a.png'], \App\Support\QcChecklist::allChecked());
        app(\App\Services\Scm\ShipmentService::class)->dispatch($done->fresh(), $this->packer, 'JNE');
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->assertActionDoesNotExist('start')
            ->filterTable('perlu_tindakan', true)
            ->assertCanSeeTableRecords([$waiting])
            ->assertCanNotSeeTableRecords([$done]);
    }

    public function test_every_packing_status_has_a_label_and_color(): void
    {
        $column = DB::selectOne("SHOW COLUMNS FROM packing_orders WHERE Field = 'status'");
        preg_match_all("/'([^']+)'/", $column->Type, $m);

        foreach ($m[1] as $status) {
            $this->assertArrayHasKey($status, \App\Support\PackingStatus::LABELS, "Status paket '{$status}' belum punya label");
            $this->assertArrayHasKey($status, \App\Support\PackingStatus::COLORS, "Status paket '{$status}' belum punya warna");
        }

        $this->assertSame('Dikemas, menunggu QC', \App\Support\PackingStatus::label('dikemas'));
        $this->assertSame('Diserahkan ke Pengiriman', \App\Support\PackingStatus::label('handover_pengiriman'));
    }

    public function test_waiting_age_overdue_and_next_action_follow_the_status(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 10]);

        $this->assertSame('catat hasil kemas', $pack->nextActionLabel());
        $this->assertFalse($pack->isOverdue());

        $this->travel(25)->hours();
        $this->assertTrue($pack->fresh()->isOverdue());                                                         // batas 24 jam (pack_pending)

        $this->packing()->pack($pack->fresh(), [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 10]]);
        $this->assertSame('periksa QC', $pack->fresh()->nextActionLabel());
        $this->assertFalse($pack->fresh()->isOverdue());                                                        // umur tunggu dihitung ulang dari waktu dikemas
    }

    public function test_navigation_badge_counts_packages_that_need_action(): void
    {
        $this->assertNull(\App\Filament\Resources\PackingOrders\PackingOrderResource::getNavigationBadge());

        [, , $a] = $this->waitingPackage([$this->milk->id => 10]);
        [, , $b] = $this->waitingPackage([$this->milk->id => 11]);
        $this->assertSame('2', \App\Filament\Resources\PackingOrders\PackingOrderResource::getNavigationBadge());
        $this->assertSame('warning', \App\Filament\Resources\PackingOrders\PackingOrderResource::getNavigationBadgeColor());

        $this->packing()->pack($b, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 11]]);
        $this->packing()->qc($b->fresh(), $this->packer, false, null, 'label_salah', ['qc/a.png']);
        $this->assertSame('danger', \App\Filament\Resources\PackingOrders\PackingOrderResource::getNavigationBadgeColor());   // ada QC gagal
    }

    public function test_dashboard_cards_link_to_the_filtered_list_and_the_work_list_shows_urgent_first(): void
    {
        [, , $waiting] = $this->waitingPackage([$this->milk->id => 10]);
        [, , $failed] = $this->waitingPackage([$this->milk->id => 11]);
        $this->packing()->pack($failed, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 11]]);
        $this->packing()->qc($failed->fresh(), $this->packer, false, null, 'label_salah', ['qc/a.png']);
        $this->actingAs($this->packer);

        $cards = collect(Livewire::test(\App\Filament\Widgets\PackingQueueWidget::class)->instance()->cards());
        $this->assertTrue($cards->every(fn ($c) => ! empty($c['url'])));
        $this->assertStringContainsString('filters[status][value]=qc_gagal', $cards->firstWhere('label', 'QC Gagal')['url']);
        $this->assertStringContainsString('filters[status][value]=menunggu', $cards->firstWhere('label', 'Menunggu Dikemas')['url']);

        $widget = Livewire::test(\App\Filament\Widgets\PackingWorkListWidget::class);
        $ids = $widget->instance()->getPackages()->pluck('id')->all();
        $this->assertSame([$failed->id, $waiting->id], $ids);                                                   // QC gagal lebih mendesak
        $widget->assertSee($failed->productionBatch->batch_no)->assertSee('QC gagal (karantina)');

        $this->actingAs($this->spv);
        $this->assertFalse(\App\Filament\Widgets\PackingWorkListWidget::canView());
    }

    public function test_timeline_shows_reason_labels_not_raw_codes(): void
    {
        [$po, , $pack] = $this->waitingPackage([$this->milk->id => 100]);
        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 90]], $this->packer, 'barang_rusak');
        $this->packing()->qc($pack->fresh(), $this->packer, false, null, 'kemasan_rusak', ['qc/a.png']);

        $steps = collect(app(\App\Services\Dsh\PoTimelineService::class)->steps($po->fresh()));
        $packed = $steps->firstWhere('label', 'Dikemas')['note'];
        $failed = $steps->firstWhere('label', 'QC gagal')['note'];

        $this->assertStringContainsString('Sebagian barang rusak', $packed);
        $this->assertStringNotContainsString('barang_rusak', $packed);
        $this->assertSame('Kemasan rusak / bocor', $failed);
    }

    public function test_detail_page_merges_the_package_content_and_renders_the_compact_timeline(): void
    {
        [, , $pack] = $this->waitingPackage([$this->milk->id => 1500]);
        $this->actingAs($this->packer);

        Livewire::test(\App\Filament\Resources\PackingOrders\Pages\ViewPackingOrder::class, ['record' => $pack->getKey()])
            ->assertSee('Isi paket')
            ->assertSee('Belum dikemas')                                                                        // pengemas belum ada sebelum hasil kemas dicatat
            ->assertSee('1.500 ml')                                                                             // angka berformat + satuan
            ->assertSee('sekarang')                                                                             // lini masa ringkas menandai tahap berjalan
            ->assertDontSee('Item Dikemas (lot terpakai)');

        $this->packing()->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 1500]], $this->packer);
        $table = \App\Filament\Resources\PackingOrders\Schemas\PackingOrderInfolist::toPack($pack->fresh());
        $this->assertStringContainsString('× 1.500', $table[0]['lots']);                                        // lot yang terpakai tampil di tabel yang sama
    }
}
