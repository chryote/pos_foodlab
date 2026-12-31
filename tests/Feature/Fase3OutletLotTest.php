<?php

namespace Tests\Feature;

use App\Filament\Pages\TelusurLot;
use App\Models\Brand;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\DeviceProvisioning;
use App\Models\Expense;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\PurchaseOrder;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Models\WarehouseStockLot;
use App\Services\Dsh\LotTraceService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Pos\DeliveryInvoiceService;
use App\Services\Pos\OutletLotService;
use App\Services\Pos\StockDeductionService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\ShipmentService;
use App\Services\Scm\WarehouseLotService;
use App\Services\Scm\WarehouseStockService;
use App\Support\OutletStockScope;
use App\Support\QcChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Fase 3D: stok outlet per lot (item berkedaluwarsa): penerimaan, FEFO penjualan, Stock Kecil, closing, buang, telusur. */
class Fase3OutletLotTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;

    private Company $produksi;

    private Company $holding;

    private Outlet $outlet;

    private Outlet $other;

    private User $spv;

    private User $admin;

    private User $kasir;

    private Ingredient $milk;

    private Ingredient $cup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet A']);
        $this->other = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet B']);
        $this->spv = $this->companyUser('spv_produksi', $this->produksi);
        $this->admin = $this->companyUser('admin_pusat', $this->holding);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);

        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30, 'outlet_purchasable' => true, 'transfer_price' => 10]);
        $this->cup = Ingredient::create(['code' => 'PK-CUP-016', 'name' => 'Cup', 'unit' => 'unit', 'transfer_price' => 500]);
    }

    private function companyUser(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function lots(): OutletLotService
    {
        return app(OutletLotService::class);
    }

    private function stock(Ingredient $i, ?Outlet $o = null): float
    {
        return (float) IngredientStock::where('outlet_id', ($o ?? $this->outlet)->id)->where('ingredient_id', $i->id)->value('current_stock');
    }

    private function lotSum(Ingredient $i, ?Outlet $o = null): float
    {
        return (float) OutletStockLot::where('outlet_id', ($o ?? $this->outlet)->id)->where('ingredient_id', $i->id)->sum('qty_remaining');
    }

    private function addLot(string $no, float $qty, ?string $expiry, ?Outlet $o = null): OutletStockLot
    {
        return $this->lots()->increase(($o ?? $this->outlet)->id, $this->milk->id, $qty, $no, 'pengiriman', $expiry ? now()->parse($expiry) : null);
    }

    /** PO → batch → packing → QC lolos → kirim → tiba → invoice (qty_real) → setujui. */
    private function deliver(array $items, array $realQty): DeliveryInvoice
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        foreach ($items as $ing => $qty) {
            $po->items()->create(['ingredient_id' => $ing, 'qty_diminta' => $qty, 'qty_disetujui' => $qty]);
        }
        $prod = app(ProductionBatchService::class);
        $batch = $prod->start($po->fresh(), $this->spv);
        $prod->finish($batch, collect($items)->map(fn ($q, $ing) => ['ingredient_id' => $ing, 'qty_dihasilkan' => $q])->values()->all());
        $pack = app(PackingOrderService::class);
        $packing = $pack->start($batch->fresh(), $this->spv);
        $pack->pack($packing, collect($items)->map(fn ($q, $ing) => ['ingredient_id' => $ing, 'qty_dikemas' => $q])->values()->all());
        $pack->qc($packing->fresh(), $this->spv, true, null, null, ['qc/a.png'], QcChecklist::allChecked());
        $shipment = app(ShipmentService::class)->dispatch($packing->fresh(), $this->spv, 'JNE');
        app(ShipmentService::class)->markDelivered($shipment);

        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'shipment_id' => $shipment->id, 'invoice_no' => 'SJ-'.uniqid(), 'tanggal' => today(), 'status' => 'menunggu_approval']);
        foreach ($items as $ing => $qty) {
            DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $ing, 'qty_kirim' => $qty, 'qty_real' => $realQty[$ing] ?? $qty]);
        }
        app(DeliveryInvoiceService::class)->approve($invoice->fresh('items'), $this->admin, 'pengiriman');   // selisih kurang butuh penanggung

        return $invoice->fresh('items');
    }

    // ---- penerimaan --------------------------------------------------------

    public function test_approved_invoice_creates_outlet_lots_with_expiry_and_origin_for_tracked_items_only(): void
    {
        // dua lot gudang berbeda kedaluwarsa dipakai satu pengiriman
        $wh = app(WarehouseLotService::class);
        $wh->receive($this->produksi->id, $this->milk->id, 300, 'LOT-CEPAT', 'koreksi', now()->addDays(10));
        $wh->receive($this->produksi->id, $this->milk->id, 500, 'LOT-LAMA', 'koreksi', now()->addDays(60));

        $invoice = $this->deliver([$this->milk->id => 400, $this->cup->id => 50], [$this->milk->id => 380]);   // diterima 380 dari 400

        $lots = OutletStockLot::where('outlet_id', $this->outlet->id)->orderBy('expiry_date')->get();
        $this->assertSame('LOT-CEPAT', $lots->first()->lot_no);                                         // FEFO gudang: kedaluwarsa terdekat dulu
        $this->assertGreaterThan(1, $lots->count());                                                    // sisanya dari lot lain, terpisah per lot
        $this->assertEquals(380, $lots->sum('qty_remaining'));                                        // sebesar yang DITERIMA
        $this->assertEquals(380, $this->stock($this->milk));
        $this->assertSame(now()->addDays(10)->toDateString(), $lots->first()->expiry_date->toDateString());
        $this->assertNotNull($lots->first()->warehouse_stock_lot_id);                                   // jejak ke lot gudang
        $this->assertSame($invoice->id, $lots->first()->delivery_invoice_id);

        $this->assertEquals(50, $this->stock($this->cup));
        $this->assertSame(0, OutletStockLot::where('ingredient_id', $this->cup->id)->count());           // item tanpa kedaluwarsa tidak ber-lot
    }

    public function test_invoice_without_shipment_becomes_one_manual_lot_without_expiry(): void
    {
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'invoice_no' => 'SJ-M', 'tanggal' => today(), 'status' => 'menunggu_approval']);
        DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $this->milk->id, 'qty_kirim' => 70, 'qty_real' => 70]);

        app(DeliveryInvoiceService::class)->approve($invoice->fresh('items'), $this->admin);

        $lot = OutletStockLot::first();
        $this->assertSame('MANUAL-SJ-M', $lot->lot_no);
        $this->assertNull($lot->expiry_date);
        $this->assertEquals(70, $lot->qty_remaining);
    }

    // ---- penjualan FEFO ----------------------------------------------------

    private function sell(float $milkMl): void
    {
        $cat = ProductCategory::firstOrCreate(['name' => 'Kopi']);
        $product = Product::create(['category_id' => $cat->id, 'name' => 'Kopi '.uniqid(), 'price' => 10000]);
        ProductIngredient::create(['product_id' => $product->id, 'ingredient_id' => $this->milk->id, 'qty_per_unit' => $milkMl]);
        $shift = Shift::firstOrCreate(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id], ['modal_awal' => 0, 'opened_at' => now(), 'status' => 'berjalan']);
        $order = Order::create(['outlet_id' => $this->outlet->id, 'shift_id' => $shift->id, 'kasir_id' => $this->kasir->id, 'invoice_no' => 'INV-'.uniqid(), 'queue_no' => 1, 'total' => 10000, 'payment_method' => 'tunai', 'status' => 'diambil']);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'qty' => 1, 'price' => 10000]);

        app(StockDeductionService::class)->deductForOrder($order->fresh('items'));
    }

    public function test_sales_use_fresh_lots_first_and_leave_expired_lots_visible(): void
    {
        $this->addLot('LEWAT', 200, now()->subDay()->toDateString());
        $this->addLot('CEPAT', 100, now()->addDays(3)->toDateString());
        $this->addLot('LAMA', 300, now()->addDays(40)->toDateString());

        $this->sell(150);

        $this->assertEquals(200, OutletStockLot::where('lot_no', 'LEWAT')->value('qty_remaining'));      // tidak "tersamar" oleh penjualan
        $this->assertEquals(0, OutletStockLot::where('lot_no', 'CEPAT')->value('qty_remaining'));
        $this->assertEquals(250, OutletStockLot::where('lot_no', 'LAMA')->value('qty_remaining'));
        $this->assertEquals(450, $this->stock($this->milk));
        $this->assertEquals($this->stock($this->milk), $this->lotSum($this->milk));
    }

    public function test_sales_fall_back_to_expired_lots_when_fresh_stock_runs_out_and_never_error_on_oversell(): void
    {
        $this->addLot('LEWAT', 100, now()->subDay()->toDateString());
        $this->addLot('BAIK', 50, now()->addDays(20)->toDateString());

        $this->sell(120);                                     // 50 baik + 70 dari yang kedaluwarsa
        $this->assertEquals(30, OutletStockLot::where('lot_no', 'LEWAT')->value('qty_remaining'));
        $this->assertEquals(0, OutletStockLot::where('lot_no', 'BAIK')->value('qty_remaining'));

        $this->sell(100);                                     // melebihi stok → stok negatif seperti perilaku lama, tanpa error
        $this->assertEquals(-70, $this->stock($this->milk));
        $this->assertEquals(0, $this->lotSum($this->milk));
    }

    // ---- Stock Kecil -------------------------------------------------------

    private function posPost(string $uri, array $data)
    {
        DeviceProvisioning::firstOrCreate(['device_token' => 'tok-o'], ['outlet_id' => $this->outlet->id, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        return $this->actingAs($this->kasir)->post($uri.'?device_token=tok-o', $data);
    }

    /** Belanja bahan lewat Pengeluaran (pengganti "Stock Kecil"): nota + foto barang wajib, stok ikut bertambah. */
    private function buy(array $items, int $nominal = 50000)
    {
        Storage::fake('local');
        Shift::firstOrCreate(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'status' => 'berjalan'], ['modal_awal' => 100000, 'opened_at' => now()]);

        return $this->posPost('/pos/dashboard/purchases', [
            'items' => $items,
            'nominal' => $nominal,
            'photo_nota' => UploadedFile::fake()->image('nota.jpg'),
            'photo_goods' => UploadedFile::fake()->image('barang.jpg'),
        ]);
    }

    public function test_purchase_rejects_a_past_expiry_and_records_a_supplied_future_date(): void
    {
        $this->milk->update(['outlet_purchasable' => true]);

        $this->buy([['ingredient_id' => $this->milk->id, 'qty' => 500, 'expiry_date' => now()->subDay()->toDateString()]])->assertSessionHasErrors('purchase');
        $this->assertSame(0, OutletStockLot::count());
        $this->assertSame(0, Expense::count(), 'gagal = tidak ada pengeluaran maupun stok yang tercatat');

        $expiry = now()->addDays(12)->toDateString();
        $this->buy([['ingredient_id' => $this->milk->id, 'qty' => 500, 'expiry_date' => $expiry]])->assertSessionHasNoErrors();

        $lot = OutletStockLot::first();
        $this->assertSame('manual', $lot->source);
        $this->assertSame($expiry, $lot->expiry_date->toDateString());
        $this->assertEquals(500, $this->stock($this->milk));
    }

    public function test_purchase_without_expiry_date_uses_existing_shelf_life_default(): void
    {
        $this->buy([['ingredient_id' => $this->milk->id, 'qty' => 500]])->assertSessionHasNoErrors();

        $lot = OutletStockLot::firstOrFail();
        $this->assertSame(now()->addDays(30)->toDateString(), $lot->expiry_date->toDateString());
    }

    public function test_purchase_of_untracked_items_adds_stock_without_a_lot(): void
    {
        $this->cup->update(['outlet_purchasable' => true]);

        $this->buy([['ingredient_id' => $this->cup->id, 'qty' => 40]])->assertSessionHasNoErrors();

        $this->assertEquals(40, $this->stock($this->cup));
        $this->assertSame(0, OutletStockLot::count());
    }

    // ---- closing stock -----------------------------------------------------

    public function test_stock_count_adjustment_keeps_lots_in_sync(): void
    {
        $this->addLot('LEWAT', 100, now()->subDay()->toDateString());
        $this->addLot('BAIK', 200, now()->addDays(20)->toDateString());

        $this->assertEquals(-60, $this->lots()->setStock($this->outlet->id, $this->milk->id, 240));
        $this->assertEquals(40, OutletStockLot::where('lot_no', 'LEWAT')->value('qty_remaining'));       // hitungan fisik mengurangi yang tertua dulu
        $this->assertEquals(200, OutletStockLot::where('lot_no', 'BAIK')->value('qty_remaining'));

        $this->lots()->setStock($this->outlet->id, $this->milk->id, 300);                                   // selisih lebih
        $this->assertEquals(300, $this->stock($this->milk));
        $this->assertEquals(300, $this->lotSum($this->milk));
        $this->assertDatabaseHas('outlet_stock_lots', ['source' => 'rekonsiliasi', 'qty_remaining' => 60]);

        $this->lots()->setStock($this->outlet->id, $this->cup->id, 25);                                     // item tanpa kedaluwarsa
        $this->assertEquals(25, $this->stock($this->cup));
    }

    public function test_untracked_legacy_stock_is_reconciled_into_a_lot_when_stock_changes(): void
    {
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 80]);   // stok lama tanpa lot

        $this->addLot('BARU', 20, now()->addDays(5)->toDateString());

        $this->assertEquals(100, $this->stock($this->milk));
        $this->assertEquals(100, $this->lotSum($this->milk));
        $this->assertDatabaseHas('outlet_stock_lots', ['lot_no' => 'REKONSILIASI', 'qty_remaining' => 80]);
    }

    public function test_closing_stock_form_lists_only_registered_ingredients_with_the_outlet_brand(): void
    {
        $outletBrand = Brand::create(['name' => 'Brand Outlet', 'is_active' => true]);
        $otherBrand = Brand::create(['name' => 'Brand Lain', 'is_active' => true]);
        $this->outlet->update(['brand_id' => $outletBrand->id]);
        $this->milk->update(['brand_id' => $outletBrand->id]);
        $this->cup->update(['brand_id' => $outletBrand->id]);
        $otherBrandIngredient = Ingredient::create([
            'brand_id' => $otherBrand->id,
            'code' => 'RM-OAT',
            'name' => 'Oat milk',
            'unit' => 'unit',
        ]);

        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->cup->id, 'current_stock' => 10]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $otherBrandIngredient->id, 'current_stock' => 10]);

        $ids = OutletStockScope::ingredients($this->outlet->id)->pluck('id')->all();

        $this->assertSame([$this->cup->id], $ids);
    }

    // ---- buang -------------------------------------------------------------

    public function test_discard_records_waste_and_enforces_the_expiry_reason_rule(): void
    {
        $expired = $this->addLot('LEWAT', 100, now()->subDays(2)->toDateString());
        $fresh = $this->addLot('BAIK', 100, now()->addDays(20)->toDateString());

        $m = $this->lots()->discard($expired, 60, 'kedaluwarsa', null, $this->kasir);

        $this->assertSame('buang', $m->type);
        $this->assertEquals(-60, $m->qty);
        $this->assertEquals(40, $expired->fresh()->qty_remaining);
        $this->assertEquals(140, $this->stock($this->milk));
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.discarded']);

        foreach ([
            fn () => $this->lots()->discard($fresh, 10, 'kedaluwarsa', null, $this->kasir),
            fn () => $this->lots()->discard($fresh, 10, 'lainnya', ' ', $this->kasir),
            fn () => $this->lots()->discard($fresh, 999, 'rusak', null, $this->kasir),
            fn () => $this->lots()->discard($fresh, 0, 'rusak', null, $this->kasir),
        ] as $i => $bad) {
            try {
                $bad();
                $this->fail("Kasus {$i} harus ditolak");
            } catch (RuntimeException) {
            }
        }
        $this->assertEquals(140, $this->stock($this->milk));
    }

    public function test_kasir_discards_only_lots_of_their_own_outlet_via_pos(): void
    {
        $mine = $this->addLot('LEWAT', 100, now()->subDay()->toDateString());
        $theirs = $this->addLot('LEWAT-B', 100, now()->subDay()->toDateString(), $this->other);
        $route = fn (OutletStockLot $l) => '/pos/dashboard/outlet-lots/'.$l->id.'/discard';

        $this->posPost($route($theirs), ['qty' => 10, 'reason' => 'kedaluwarsa'])->assertForbidden();
        $this->assertEquals(100, $theirs->fresh()->qty_remaining);

        $this->posPost($route($mine), ['qty' => 30, 'reason' => 'kedaluwarsa'])->assertSessionHasNoErrors();
        $this->assertEquals(70, $mine->fresh()->qty_remaining);

        $this->posPost($route($mine), ['qty' => 10, 'reason' => 'lainnya'])->assertSessionHasErrors('lot');          // keterangan wajib
        $this->posPost($route($mine), ['qty' => 999, 'reason' => 'rusak'])->assertSessionHasErrors('lot');
        $this->posPost($route($mine), ['qty' => 0, 'reason' => 'rusak'])->assertSessionHasErrors('qty');
        $this->assertEquals(70, $mine->fresh()->qty_remaining);
    }

    // ---- retur -------------------------------------------------------------

    public function test_expired_reason_return_takes_expired_lots_out_of_the_outlet_first(): void
    {
        $this->addLot('BAIK', 100, now()->addDays(20)->toDateString());
        $this->addLot('LEWAT', 100, now()->subDay()->toDateString());
        $svc = app(ReturnRequestService::class);
        $r = $svc->submit($this->outlet, $this->kasir, 'barang_rusak', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 60, 'reason' => 'kedaluwarsa']], ['returns/a.png']);

        $svc->approve($r, $this->admin);

        $this->assertEquals(40, OutletStockLot::where('lot_no', 'LEWAT')->value('qty_remaining'));
        $this->assertEquals(100, OutletStockLot::where('lot_no', 'BAIK')->value('qty_remaining'));
        $this->assertEquals(140, $this->stock($this->milk));
    }

    // ---- rebuild -----------------------------------------------------------

    public function test_rebuild_all_restores_lots_from_history_with_newest_receipts_remaining(): void
    {
        $wh = app(WarehouseLotService::class);
        $wh->receive($this->produksi->id, $this->milk->id, 1000, 'W1', 'koreksi', now()->addDays(30));
        $first = $this->deliver([$this->milk->id => 200], []);
        $second = $this->deliver([$this->milk->id => 150], []);
        IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->update(['current_stock' => 220]);   // 130 terpakai dari 350
        OutletStockLot::query()->delete();

        $created = $this->lots()->rebuildAll();

        $this->assertGreaterThan(0, $created);
        $this->assertEquals(220, $this->lotSum($this->milk));
        $lots = OutletStockLot::orderBy('id')->get();
        $this->assertEquals(150, $lots->firstWhere('delivery_invoice_id', $second->id)->qty_remaining);   // penerimaan terbaru utuh
        $this->assertEquals(70, $lots->firstWhere('delivery_invoice_id', $first->id)->qty_remaining);     // yang lama habis duluan

        $this->artisan('scm:rebuild-outlet-lots')->assertSuccessful();
        $this->assertEquals(220, $this->lotSum($this->milk));
    }

    // ---- peringatan & telusur ---------------------------------------------

    public function test_regional_and_management_do_not_get_outlet_expiry_alerts(): void
    {
        $regional = $this->companyUser('spv_regional', $this->penjualan);
        UserOutletRole::create(['user_id' => $regional->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => true]);
        $this->addLot('LEWAT', 100, now()->subDay()->toDateString());
        $this->addLot('SEGERA', 50, now()->addDays(3)->toDateString());
        $this->addLot('JAUH', 50, now()->addDays(40)->toDateString());
        $this->addLot('LEWAT-B', 70, now()->subDays(2)->toDateString(), $this->other);      // di luar region

        $svc = app(TaskInboxService::class);
        $mine = array_column($svc->forUser($regional)['alerts'], 'key');
        $all = array_column($svc->forUser($this->admin)['alerts'], 'key');

        $this->assertNotContains('alert_kedaluwarsa_outlet', $mine);
        $this->assertNotContains('alert_kedaluwarsa_outlet', $all);
    }

    public function test_trace_follows_a_warehouse_lot_to_outlets_remaining_stock_and_discards(): void
    {
        app(WarehouseLotService::class)->receive($this->produksi->id, $this->milk->id, 600, 'TRACE-1', 'koreksi', now()->addDays(30));
        $this->deliver([$this->milk->id => 400], []);
        $this->lots()->decrease($this->outlet->id, $this->milk->id, 150);                         // terjual
        $outletLot = OutletStockLot::first();
        $this->lots()->discard($outletLot, 20, 'rusak', null, $this->kasir);
        $whLot = WarehouseStockLot::where('lot_no', 'TRACE-1')->first();
        app(WarehouseStockService::class)->discardLot($whLot, 10, 'rusak', null, $this->spv);

        $r = app(LotTraceService::class)->search('trace-1')[0];

        $this->assertEquals(600, $r['received']);
        $this->assertEquals(400, $r['packedTotal']);
        $this->assertEquals(190, $r['warehouseRemaining']);                                       // 600 − 400 dikemas − 10 dibuang
        $this->assertEquals(230, $r['outletRemaining']);                                           // 400 − 150 − 20
        $this->assertEquals(10, $r['discardedWarehouse']);
        $this->assertEquals(20, $r['discardedOutlets']);
        $this->assertSame('Outlet A', $r['outlets'][0]['outlet']);
        $this->assertEquals(400, $r['outlets'][0]['packed']);
    }

    public function test_trace_search_accepts_qr_content_and_ignores_short_terms(): void
    {
        $this->assertSame('BATCH-20261003-AB12', LotTraceService::normalize('CBMS|LOT|BATCH-20261003-AB12|RM-DAI-001|2027-01-01'));
        $this->assertSame([], app(LotTraceService::class)->search('ab'));
    }

    public function test_trace_page_is_visible_to_production_and_management_and_searches_lots(): void
    {
        app(WarehouseLotService::class)->receive($this->produksi->id, $this->milk->id, 80, 'LOT-CARI', 'koreksi', now()->addDays(9));

        $this->actingAs($this->spv);
        $this->assertTrue(TelusurLot::canAccess());
        Livewire::test(TelusurLot::class)->set('search', 'LOT-CARI')->assertSee('LOT-CARI')->assertSee('Susu');

        $this->actingAs($this->admin);
        $this->assertTrue(TelusurLot::canAccess());

        $this->actingAs($this->companyUser('spv_packing', Company::where('code', 'PACKING')->first()));
        $this->assertFalse(TelusurLot::canAccess());
    }
}
