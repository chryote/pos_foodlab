<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductionBatches\Pages\ListProductionBatches;
use App\Filament\Resources\ProductionOrders\ProductionOrderResource;
use App\Filament\Resources\WarehouseStocks\Pages\ViewWarehouseStock;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLot;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\WarehouseLotService;
use App\Services\Scm\WarehouseStockService;
use Database\Seeders\DevelopmentSeeder;
use Database\Seeders\ItemMasterSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Perbaikan modul Produksi (2026-10-03, setelah audit): cadangan batch stok, finish ganda/validasi,
 * klaim retur kumulatif, penjaga cadangan pada koreksi/buang lot, Lepas Batch, kedaluwarsa lot koreksi,
 * biaya perkiraan master item, dan rebuild yang tidak menghapus master.
 */
class ProduksiPerbaikanTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;

    private Outlet $outlet;

    private User $spv;

    private Ingredient $milk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A']);
        $this->spv = $this->user('spv_produksi', $this->produksi);
        $this->milk = Ingredient::create(['name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30]);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function batches(): ProductionBatchService
    {
        return app(ProductionBatchService::class);
    }

    private function lots(): WarehouseLotService
    {
        return app(WarehouseLotService::class);
    }

    private function po(float $qty, ?Ingredient $ing = null): PurchaseOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => ($ing ?? $this->milk)->id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty]);

        return $po->fresh();
    }

    /** Batch pesanan selesai (hasil = qty) — belum dikemas, jadi stoknya dicadangkan. */
    private function finishedBatch(float $qty): ProductionBatch
    {
        $batch = $this->batches()->start($this->po($qty), $this->spv);

        return $this->batches()->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => $qty, 'expiry_date' => now()->addDays(60)->toDateString()]]);
    }

    private function stock(): float
    {
        return (float) WarehouseStock::where('ingredient_id', $this->milk->id)->value('current_stock');
    }

    private function usable(): float
    {
        return $this->lots()->usableQty($this->produksi->id, $this->milk->id);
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

    // ---- 1. produksi stok tidak mencadangkan apa pun ---------------------

    public function test_stock_production_batch_does_not_reserve_its_own_stock(): void
    {
        $stok = $this->batches()->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 120]]);
        $this->batches()->finish($stok, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 120]]);

        $this->assertEquals(120, $this->stock());
        $this->assertEquals(0, $this->lots()->reservedQty($this->milk->id));
        $this->assertEquals(120, $this->usable());

        $fulfilled = $this->batches()->fulfillFromStock($this->po(100), $this->spv);   // dulu gagal: "layak kemas 0"
        $this->assertSame('dari_stok', $fulfilled->kind);
        $this->assertEquals(100, $this->lots()->reservedQty($this->milk->id));         // yang dari stok tetap mencadangkan
        $this->assertEquals(20, $this->usable());
    }

    // ---- 2 & 4. finish: dobel klik, validasi bahan/jumlah ---------------

    public function test_finishing_a_batch_twice_from_a_stale_copy_does_not_double_the_stock(): void
    {
        $batch = $this->batches()->start($this->po(10), $this->spv);
        $stale = ProductionBatch::find($batch->id);                                      // salinan basi: status masih "diproses"

        $this->batches()->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 10]]);
        $this->expectFailure(fn () => $this->batches()->finish($stale, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 10]]), 'sudah selesai');

        $this->assertEquals(10, $this->stock());
        $this->assertSame(1, $batch->items()->count());
    }

    public function test_cancelling_a_batch_that_was_finished_in_the_meantime_is_refused(): void
    {
        $batch = $this->batches()->start($this->po(10), $this->spv);
        $stale = ProductionBatch::find($batch->id);
        $this->batches()->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 10]]);

        $this->expectFailure(fn () => $this->batches()->cancel($stale, $this->spv, 'salah_mulai', null), 'sudah selesai');
        $this->assertSame('selesai', $batch->fresh()->status);
    }

    public function test_finish_rejects_ingredients_outside_the_plan_and_negative_quantities(): void
    {
        $gula = Ingredient::create(['name' => 'Gula', 'unit' => 'unit']);
        $batch = $this->batches()->start($this->po(5), $this->spv);

        $this->expectFailure(fn () => $this->batches()->finish($batch, [
            ['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 5],
            ['ingredient_id' => $gula->id, 'qty_dihasilkan' => 7],
        ]), 'tidak ada di rencana');

        $this->expectFailure(fn () => $this->batches()->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => -50]]), '0 atau lebih');

        $this->assertSame('diproses', $batch->fresh()->status);
        $this->assertEquals(0, $this->stock());
        $this->assertSame(0, $batch->items()->count());
    }

    public function test_finish_rejects_ingredients_outside_the_plan_of_a_stock_batch_too(): void
    {
        $gula = Ingredient::create(['name' => 'Gula', 'unit' => 'unit']);
        $stok = $this->batches()->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 10]]);

        $this->expectFailure(fn () => $this->batches()->finish($stok, [['ingredient_id' => $gula->id, 'qty_dihasilkan' => 3]]), 'tidak ada di rencana');
    }

    public function test_a_purchase_order_cannot_get_two_active_batches_from_a_stale_copy(): void
    {
        $po = $this->po(10);
        $stale = PurchaseOrder::find($po->id);
        $this->batches()->start($po, $this->spv);

        $this->expectFailure(fn () => $this->batches()->start($stale, $this->spv), 'sudah punya batch');
        $this->assertSame(1, ProductionBatch::count());
    }

    // ---- 3. retur: klaim kumulatif per invoice --------------------------

    private function returnFixture(): array
    {
        $kasir = User::create(['name' => 'kasir', 'username' => 'kasir'.uniqid(), 'password' => 'secret']);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 1000]);
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'invoice_no' => 'SJ-1', 'tanggal' => today(), 'status' => 'disetujui']);
        DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $this->milk->id, 'qty_kirim' => 500, 'qty_real' => 480, 'qty_posted' => 480]);

        return [$kasir, $invoice];
    }

    private function claim($kasir, $invoice, float $qty)
    {
        return app(ReturnRequestService::class)->submit($this->outlet, $kasir, 'barang_rusak', $invoice->id, null,
            [['ingredient_id' => $this->milk->id, 'qty' => $qty, 'reason' => 'rusak']], ['returns/a.png']);
    }

    public function test_damaged_return_claims_are_cumulative_per_invoice(): void
    {
        [$kasir, $invoice] = $this->returnFixture();

        $this->claim($kasir, $invoice, 300);
        $this->expectFailure(fn () => $this->claim($kasir, $invoice, 200), 'sudah diklaim di retur lain');   // 300 + 200 > 480
        $this->claim($kasir, $invoice, 180);                                                                    // pas 480

        $this->assertSame(2, ReturnRequest::count());
        $this->expectFailure(fn () => $this->claim($kasir, $invoice, 1), 'sudah diklaim di retur lain');
    }

    public function test_rejected_returns_free_up_the_invoice_claim(): void
    {
        [$kasir, $invoice] = $this->returnFixture();
        $svc = app(ReturnRequestService::class);

        $first = $this->claim($kasir, $invoice, 480);
        $svc->reject($first, $this->user('spv_regional', Company::first()), 'Stok masih cukup');

        $again = $this->claim($kasir, $invoice, 480);                                                           // klaim sebelumnya ditolak → bebas lagi
        $this->assertSame('diajukan', $again->status);
    }

    // ---- 5. koreksi stok & buang lot vs cadangan ------------------------

    public function test_adjustment_below_reserved_stock_needs_confirmation_and_is_logged(): void
    {
        $this->finishedBatch(100);                                                                              // 100 dicadangkan untuk batch ini
        $svc = app(WarehouseStockService::class);

        $this->expectFailure(fn () => $svc->adjust($this->milk, 60, 'stock_opname', null, $this->spv), 'dicadangkan');
        $this->assertEquals(100, $this->stock());                                                               // tidak ada yang berubah

        $svc->adjust($this->milk, 60, 'stock_opname', null, $this->spv, null, true);
        $this->assertEquals(60, $this->stock());

        $log = ActivityLog::where('action', 'stock.adjusted')->latest('id')->firstOrFail();
        $this->assertNotEmpty($log->properties['melanggar_cadangan']);
    }

    public function test_adjustment_that_keeps_reserved_stock_intact_needs_no_confirmation(): void
    {
        $this->finishedBatch(100);
        $this->lots()->receive($this->produksi->id, $this->milk->id, 50, 'LOT-BEBAS', 'koreksi', now()->addDays(40));   // 50 stok bebas
        $svc = app(WarehouseStockService::class);

        $svc->adjust($this->milk, 100, 'rusak_susut', null, $this->spv);                                        // turun 50, cadangan 100 masih utuh
        $this->assertEquals(100, $this->stock());
        $this->assertNull($svc->adjustConflict($this->milk, 100));
        $this->assertNotNull($svc->adjustConflict($this->milk, 99));
    }

    public function test_expired_lots_are_removed_first_so_trimming_them_does_not_conflict(): void
    {
        $this->finishedBatch(100);
        $this->lots()->receive($this->produksi->id, $this->milk->id, 40, 'LOT-LEWAT', 'koreksi', now()->subDays(3));
        $svc = app(WarehouseStockService::class);

        $this->assertNull($svc->adjustConflict($this->milk, 100));                                              // 40 yang kedaluwarsa habis dulu (FEFO)
        $svc->adjust($this->milk, 100, 'stock_opname', null, $this->spv);
        $this->assertEquals(0, WarehouseStockLot::where('lot_no', 'LOT-LEWAT')->value('qty_remaining'));
    }

    public function test_discarding_a_fresh_reserved_lot_is_guarded_but_an_expired_lot_is_not(): void
    {
        $this->finishedBatch(100);
        $lot = WarehouseStockLot::where('ingredient_id', $this->milk->id)->firstOrFail();
        $expired = $this->lots()->receive($this->produksi->id, $this->milk->id, 30, 'LOT-LEWAT', 'koreksi', now()->subDay());
        $svc = app(WarehouseStockService::class);

        $svc->discardLot($expired, 30, 'kedaluwarsa', null, $this->spv);                                        // tak mengurangi stok layak kemas
        $this->assertEquals(100, $this->stock());

        $this->expectFailure(fn () => $svc->discardLot($lot, 10, 'rusak', null, $this->spv), 'dicadangkan');
        $this->assertEquals(100, $lot->fresh()->qty_remaining);

        $svc->discardLot($lot, 10, 'rusak', null, $this->spv, true);
        $this->assertEquals(90, $this->stock());
    }

    public function test_adjust_action_shows_confirmation_only_when_needed(): void
    {
        $this->finishedBatch(100);
        $this->actingAs($this->spv);
        $stock = WarehouseStock::first();

        Livewire::test(ViewWarehouseStock::class, ['record' => $stock->getKey()])
            ->callAction('adjust', ['counted' => 60, 'reason' => 'stock_opname'])
            ->assertHasActionErrors(['confirm_reserved']);
        $this->assertEquals(100, $this->stock());

        Livewire::test(ViewWarehouseStock::class, ['record' => $stock->getKey()])
            ->callAction('adjust', ['counted' => 60, 'reason' => 'stock_opname', 'confirm_reserved' => true])
            ->assertHasNoActionErrors();
        $this->assertEquals(60, $this->stock());
    }

    // ---- 5b. Lepas Batch ------------------------------------------------

    public function test_releasing_a_finished_unpacked_batch_frees_the_reservation_and_returns_the_po(): void
    {
        $batch = $this->finishedBatch(100);
        $packing = app(PackingOrderService::class)->start($batch, $this->spv);                                  // paket menunggu
        app(WarehouseStockService::class)->adjust($this->milk, 0, 'stock_opname', null, $this->spv, null, true); // hasilnya "hilang"

        $this->expectFailure(fn () => app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]]), 'tidak cukup');

        $released = $this->batches()->release($batch, $this->spv, 'stok_hilang', null);

        $this->assertSame('dibatalkan', $released->status);
        $this->assertSame('dilepas_stok_hilang', $released->cancel_reason);
        $this->assertSame('disetujui_spv', $batch->purchaseOrder->fresh()->status);
        $this->assertNull(PackingOrder::find($packing->id));                                                    // paket menunggu dihapus
        $this->assertEquals(0, $this->lots()->reservedQty($this->milk->id));
        $this->assertTrue(ProductionOrderResource::getEloquentQuery()->whereKey($batch->purchase_order_id)->exists());
        $this->assertNotNull(ActivityLog::where('action', 'production.released')->first());

        $again = $this->batches()->start($batch->purchaseOrder->fresh(), $this->spv);                           // bisa diproduksi ulang
        $this->assertSame('diproses', $again->status);
    }

    public function test_releasing_keeps_leftover_stock_as_free_stock(): void
    {
        $batch = $this->finishedBatch(100);

        $this->assertEquals(0, $this->usable());                                                                // 100 dicadangkan
        $this->batches()->release($batch, $this->spv, 'po_dibatalkan', null);

        $this->assertEquals(100, $this->stock());
        $this->assertEquals(100, $this->usable());                                                              // kini stok bebas
    }

    public function test_releasing_a_from_stock_batch_frees_the_reservation(): void
    {
        $this->lots()->receive($this->produksi->id, $this->milk->id, 150, 'STOK', 'koreksi', now()->addDays(30));
        $batch = $this->batches()->fulfillFromStock($this->po(100), $this->spv);

        $this->assertEquals(50, $this->usable());
        $this->batches()->release($batch, $this->spv, 'po_dibatalkan', null);
        $this->assertEquals(150, $this->usable());
    }

    public function test_release_is_refused_for_packed_stock_running_and_invalid_input(): void
    {
        $running = $this->batches()->start($this->po(10), $this->spv);
        $this->expectFailure(fn () => $this->batches()->release($running, $this->spv, 'stok_hilang', null), 'sudah selesai');

        $stok = $this->batches()->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 10]]);
        $this->batches()->finish($stok, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 10]]);
        $this->expectFailure(fn () => $this->batches()->release($stok->fresh(), $this->spv, 'stok_hilang', null), 'tidak mencadangkan');

        $batch = $this->finishedBatch(20);
        $this->expectFailure(fn () => $this->batches()->release($batch, $this->spv, 'ngawur', null), 'tidak valid');
        $this->expectFailure(fn () => $this->batches()->release($batch, $this->spv, 'lainnya', ' '), 'Keterangan wajib');

        $packing = app(PackingOrderService::class)->start($batch, $this->spv);
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 20]]);
        $this->expectFailure(fn () => $this->batches()->release($batch->fresh(), $this->spv, 'stok_hilang', null), 'sudah dikemas');
    }

    public function test_release_action_is_offered_only_for_finished_unpacked_order_batches(): void
    {
        $finished = $this->finishedBatch(100);
        $running = $this->batches()->start($this->po(10), $this->spv);
        $stok = $this->batches()->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 5]]);
        $this->batches()->finish($stok, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 5]]);
        $this->actingAs($this->spv);

        Livewire::test(ListProductionBatches::class)
            ->assertTableActionVisible('release', $finished)
            ->assertTableActionHidden('release', $running)
            ->assertTableActionHidden('release', $stok->fresh())
            ->callAction(TestAction::make('release')->table($finished), ['reason' => 'stok_hilang'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame('dibatalkan', $finished->fresh()->status);
    }

    // ---- 6. lot koreksi: kedaluwarsa ------------------------------------

    public function test_adjustment_that_adds_stock_of_an_expiring_item_gets_an_expiry_date(): void
    {
        $svc = app(WarehouseStockService::class);

        $svc->adjust($this->milk, 50, 'stock_opname', null, $this->spv);                                        // default: masa simpan 30 hari
        $lot = WarehouseStockLot::where('ingredient_id', $this->milk->id)->firstOrFail();
        $this->assertSame(now()->addDays(30)->toDateString(), $lot->expiry_date->toDateString());

        $svc->adjust($this->milk, 80, 'stock_opname', null, $this->spv, now()->addDays(12));                    // tanggal dari petugas
        $this->assertDatabaseHas('warehouse_stock_lots', ['ingredient_id' => $this->milk->id, 'qty_remaining' => 30, 'expiry_date' => now()->addDays(12)->toDateString()]);

        $this->expectFailure(fn () => $svc->adjust($this->milk, 90, 'stock_opname', null, $this->spv, now()->subDay()), 'masa lalu');
    }

    public function test_adjustment_adding_an_expiring_item_without_shelf_life_requires_a_date(): void
    {
        $tanpaMasaSimpan = Ingredient::create(['name' => 'Aneh', 'unit' => 'unit', 'track_expiry' => true]);

        $this->expectFailure(fn () => app(WarehouseStockService::class)->adjust($tanpaMasaSimpan, 10, 'stock_opname', null, $this->spv), 'wajib diisi');
        $this->assertSame(0, WarehouseStockLot::where('ingredient_id', $tanpaMasaSimpan->id)->count());

        app(WarehouseStockService::class)->adjust($tanpaMasaSimpan, 10, 'stock_opname', null, $this->spv, now()->addDays(5));
        $this->assertSame(1, WarehouseStockLot::where('ingredient_id', $tanpaMasaSimpan->id)->whereNotNull('expiry_date')->count());
    }

    public function test_adjustment_adding_a_non_expiring_item_stays_without_expiry(): void
    {
        $air = Ingredient::create(['name' => 'Air', 'unit' => 'unit', 'track_expiry' => false]);

        app(WarehouseStockService::class)->adjust($air, 100, 'stock_opname', null, $this->spv);
        $this->assertNull(WarehouseStockLot::where('ingredient_id', $air->id)->value('expiry_date'));
    }

    // ---- master item: biaya perkiraan & rebuild -------------------------

    public function test_every_master_item_in_the_csv_has_an_estimated_cost(): void
    {
        $handle = fopen(database_path('seeders/data/master_item.csv'), 'r');
        $header = fgetcsv($handle);
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $missing = [];

        while (($row = fgetcsv($handle)) !== false) {
            if (count($row) !== count($header)) {
                continue;
            }

            $code = array_combine($header, $row)['item_code'];

            if (empty(ItemMasterSeeder::COST[$code])) {
                $missing[] = $code;
            }
        }

        fclose($handle);
        $this->assertSame([], $missing, 'Item tanpa biaya perkiraan: '.implode(', ', $missing));
    }

    public function test_seeding_the_master_sets_cost_and_transfer_price_but_never_overwrites_admin_edits(): void
    {
        $this->seed(ItemMasterSeeder::class);

        $latte = Ingredient::where('code', 'RM-MIX-001')->firstOrFail();
        $this->assertEquals(3750, $latte->cost_per_unit);
        $this->assertEquals(4500, $latte->transfer_price);                                                       // biaya x 1,2

        $latte->update(['cost_per_unit' => 200, 'transfer_price' => 260]);                                      // koreksi admin
        $this->seed(ItemMasterSeeder::class);

        $this->assertEquals(200, $latte->fresh()->cost_per_unit);
        $this->assertEquals(260, $latte->fresh()->transfer_price);
    }

    public function test_the_cost_migration_only_fills_items_that_are_still_zero(): void
    {
        $this->seed(ItemMasterSeeder::class);
        Ingredient::where('code', 'RM-MIX-001')->update(['cost_per_unit' => 0, 'transfer_price' => 0]);          // belum diisi
        Ingredient::where('code', 'RM-MIX-002')->update(['cost_per_unit' => 999, 'transfer_price' => 1200]);     // sudah diisi admin

        (require database_path('migrations/2026_10_03_600001_fill_estimated_item_costs.php'))->up();

        $this->assertEquals(3750, Ingredient::where('code', 'RM-MIX-001')->value('cost_per_unit'));
        $this->assertEquals(4500, Ingredient::where('code', 'RM-MIX-001')->value('transfer_price'));
        $this->assertEquals(999, Ingredient::where('code', 'RM-MIX-002')->value('cost_per_unit'));
        $this->assertEquals(1200, Ingredient::where('code', 'RM-MIX-002')->value('transfer_price'));
    }

    public function test_dummy_rebuild_keeps_master_items_and_recipes(): void
    {
        $category = ProductCategory::create(['name' => 'Kopi']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Kopi Susu',
            'price' => 10000,
            'is_active' => true,
        ]);
        $recipe = ProductIngredient::create([
            'product_id' => $product->id,
            'ingredient_id' => $this->milk->id,
            'qty_per_unit' => 20,
        ]);
        $purchaseOrder = $this->po(10);

        app(DevelopmentSeeder::class)->resetDummyState();

        $this->assertDatabaseHas('ingredients', ['id' => $this->milk->id]);
        $this->assertDatabaseHas('product_ingredients', [
            'id' => $recipe->id,
            'product_id' => $product->id,
            'ingredient_id' => $this->milk->id,
        ]);
        $this->assertDatabaseMissing('purchase_orders', ['id' => $purchaseOrder->id]);
    }
}
