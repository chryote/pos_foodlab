<?php

namespace Tests\Feature;

use App\Filament\Resources\Ingredients\Pages\EditIngredient;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\ProductionSetting;
use App\Models\PurchaseOrder;
use App\Models\Shift;
use App\Models\User;
use App\Services\Dsh\ProductionReportService;
use App\Services\Keu\KeuReportService;
use App\Services\Pos\DeliveryInvoiceService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\ShipmentService;
use App\Services\Scm\WarehouseLotService;
use App\Services\Scm\WarehouseStockService;
use App\Support\QcChecklist;
use Database\Seeders\ItemMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Fase 3C: harga serah antar PT tingkat 1 — snapshot di PO/invoice, nota kredit, nilai susut, laporan keuangan. */
class Fase3HargaTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;

    private Company $produksi;

    private Outlet $outlet;

    private User $spv;

    private User $admin;

    private Ingredient $milk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet A']);
        $this->spv = $this->user('spv_produksi', $this->produksi);
        $this->admin = $this->user('admin_pusat', $holding);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'unit', 'cost_per_unit' => 10, 'transfer_price' => 12]);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function po(float $qty, string $source = 'manual', ?float $price = null): PurchaseOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => $source, 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty] + ($price !== null ? ['unit_price' => $price] : []));

        return $po->fresh('items');
    }

    /** PO → produksi → packing → QC lolos → kirim → tiba → invoice outlet (qty_real) → return [po, invoice]. */
    private function deliver(PurchaseOrder $po, float $qtyReal): array
    {
        $prod = app(ProductionBatchService::class);
        $batch = $prod->start($po, $this->spv);
        $qty = (float) $po->items->first()->qty_disetujui;
        $prod->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => $qty]]);
        $packSvc = app(PackingOrderService::class);
        $packing = $packSvc->start($batch->fresh(), $this->spv);
        $packSvc->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => $qty]]);
        $packSvc->qc($packing->fresh(), $this->spv, true, null, null, ['qc/a.png'], QcChecklist::allChecked());
        $shipment = app(ShipmentService::class)->dispatch($packing->fresh(), $this->spv, 'JNE');
        app(ShipmentService::class)->markDelivered($shipment);

        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'shipment_id' => $shipment->id, 'invoice_no' => 'SJ-'.uniqid(), 'tanggal' => today(), 'status' => 'menunggu_approval']);
        DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $this->milk->id, 'qty_kirim' => $qty, 'qty_real' => $qtyReal, 'qty_posted' => $qtyReal]);

        return [$po, $invoice->fresh('items')];
    }

    // ---- snapshot harga ---------------------------------------------------

    public function test_po_item_locks_the_transfer_price_at_creation(): void
    {
        $po = $this->po(100);
        $this->assertEquals(12, $po->items->first()->unit_price);

        $this->milk->update(['transfer_price' => 20]);                     // harga naik setelah PO dibuat

        $this->assertEquals(12, $po->fresh('items')->items->first()->unit_price);
        $this->assertEquals(1200, $po->estimatedValue());
        $this->assertEquals(20, $this->po(10)->items->first()->unit_price);   // PO baru memakai harga baru
    }

    public function test_invoice_price_follows_the_po_even_if_master_price_changed_later(): void
    {
        [, $invoice] = $this->deliver($this->po(200), 190);
        $this->milk->update(['transfer_price' => 50]);

        $item = $invoice->items->first();
        $this->assertEquals(12, $item->unit_price);                         // harga PO, bukan harga baru
        $this->assertEquals(190 * 12, $item->subtotal());                   // ditagih sebesar yang DITERIMA outlet
        $this->assertEquals(2280, $invoice->total());
    }

    public function test_manual_invoice_without_shipment_uses_current_transfer_price(): void
    {
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'invoice_no' => 'SJ-M', 'tanggal' => today(), 'status' => 'menunggu_approval']);
        DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $this->milk->id, 'qty_kirim' => 10, 'qty_real' => 10]);

        $this->assertEquals(12, $invoice->fresh('items')->items->first()->unit_price);
        $this->assertEquals(120, $invoice->fresh('items')->total());
    }

    public function test_replacement_po_for_a_damaged_return_is_billed_zero_end_to_end(): void
    {
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 500]);
        $svc = app(ReturnRequestService::class);
        $return = $svc->submit($this->outlet, $kasir, 'barang_rusak', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 40, 'reason' => 'rusak']], ['returns/a.png']);
        $svc->approve($return, $this->admin);
        $done = $svc->decideDamaged($return->fresh(), $this->spv, 'ganti_baru');

        $replacement = $done->replacementPo;
        $this->assertEquals(0, $replacement->items->first()->unit_price);

        [, $invoice] = $this->deliver($replacement->fresh('items'), 40);
        $this->assertEquals(0, $invoice->items->first()->unit_price);
        $this->assertEquals(0, $invoice->total());
    }

    public function test_backorder_keeps_the_original_po_price(): void
    {
        $original = $this->po(300, 'manual', 15);                          // harga kesepakatan 15, bukan harga master 12
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($original, $this->spv);
        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 250]], 'kendala_alat');

        $backorder = PurchaseOrder::where('source', 'susulan')->first();
        $this->assertEquals(15, $backorder->items->first()->unit_price);
    }

    // ---- nota kredit ------------------------------------------------------

    public function test_credit_decision_locks_value_from_the_linked_invoice_price(): void
    {
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        [, $invoice] = $this->deliver($this->po(100), 100);                 // harga di invoice 12
        $this->milk->update(['transfer_price' => 99]);                      // harga master berubah
        $svc = app(ReturnRequestService::class);
        $return = $svc->submit($this->outlet, $kasir, 'barang_rusak', $invoice->id, null, [['ingredient_id' => $this->milk->id, 'qty' => 30, 'reason' => 'kemasan_bocor']], ['returns/a.png']);
        $svc->approve($return, $this->admin);

        $done = $svc->decideDamaged($return->fresh(), $this->spv, 'kredit', [], null);

        $this->assertEquals(12, $done->items->first()->unit_price);
        $this->assertEquals(360, $done->creditValue());                     // 30 × 12
        $this->assertSame('selesai', $done->status);
    }

    public function test_credit_value_is_zero_for_replace_reject_and_surplus(): void
    {
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 500]);
        $svc = app(ReturnRequestService::class);

        foreach (['ganti_baru', 'tolak_klaim'] as $decision) {
            $r = $svc->submit($this->outlet, $kasir, 'barang_rusak', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 10, 'reason' => 'rusak']], ['returns/a.png']);
            $svc->approve($r, $this->admin);
            $done = $svc->decideDamaged($r->fresh(), $this->spv, $decision, [], 'Tidak valid');
            $this->assertEquals(0, $done->creditValue(), $decision);
            $this->assertNull($done->items->first()->unit_price);
        }

        $surplus = $svc->submit($this->outlet, $kasir, 'kelebihan_stok', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 5]]);
        $this->assertEquals(0, $surplus->creditValue());
    }

    // ---- laporan keuangan & produksi --------------------------------------

    public function test_outlet_cogs_uses_transfer_price_and_falls_back_to_production_cost(): void
    {
        $cat = ProductCategory::create(['name' => 'Kopi']);
        $product = Product::create(['category_id' => $cat->id, 'name' => 'Kopi Susu', 'price' => 10000]);
        ProductIngredient::create(['product_id' => $product->id, 'ingredient_id' => $this->milk->id, 'qty_per_unit' => 100]);
        $shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->admin->id, 'modal_awal' => 0, 'opened_at' => now(), 'status' => 'berjalan']);
        $order = Order::create(['outlet_id' => $this->outlet->id, 'shift_id' => $shift->id, 'kasir_id' => $this->admin->id, 'invoice_no' => 'INV-1', 'queue_no' => 1, 'total' => 10000, 'payment_method' => 'tunai', 'status' => 'diambil']);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'qty' => 2, 'price' => 10000]);

        $svc = app(KeuReportService::class);
        $month = now()->format('Y-m');

        $this->assertEquals(2 * 100 * 12, $svc->buildForCompany($this->penjualan, $month)['cogs']);   // harga serah 12
        $this->milk->update(['transfer_price' => 0]);
        $this->assertEquals(2 * 100 * 10, $svc->buildForCompany($this->penjualan, $month)['cogs']);   // jatuh ke biaya produksi 10
    }

    public function test_internal_delivery_value_is_informational_and_not_double_counted(): void
    {
        [, $invoice] = $this->deliver($this->po(100), 100);
        app(DeliveryInvoiceService::class)->approve($invoice->load('items'), $this->admin);
        $svc = app(KeuReportService::class);
        $month = now()->format('Y-m');

        $produksi = $svc->buildForCompany($this->produksi, $month);
        $penjualan = $svc->buildForCompany($this->penjualan, $month);
        $consolidated = $svc->buildConsolidated($month);

        $this->assertEquals(1200, $produksi['internalValue']);
        $this->assertEquals(1200, $penjualan['internalValue']);
        $this->assertEquals(1200, $produksi['revenue']);                   // PT Produksi mencatat pengiriman sebagai pendapatannya
        $this->assertEquals(1200, $consolidated['eliminasiInternal']);     // ...tetapi dieliminasi di konsolidasi
        $this->assertEquals(100 * 10, $produksi['cogs']);                  // HPP produksi = jumlah x biaya produksi bahan (10)
        $this->assertEquals($penjualan['revenue'], $consolidated['totalRevenue']);   // konsolidasi bebas hitung ganda
    }

    public function test_production_report_values_shipments_losses_and_credit_notes(): void
    {
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        ProductionSetting::create(['ingredient_id' => $this->milk->id, 'target_daily_qty' => 10, 'min_stock_qty' => 5]);
        [, $invoice] = $this->deliver($this->po(100), 100);
        app(DeliveryInvoiceService::class)->approve($invoice->load('items'), $this->admin);          // 100 × 12 = 1.200 terkirim

        $svc = app(ReturnRequestService::class);
        $r = $svc->submit($this->outlet, $kasir, 'barang_rusak', $invoice->id, null, [['ingredient_id' => $this->milk->id, 'qty' => 20, 'reason' => 'rusak']], ['returns/a.png']);
        $svc->approve($r, $this->admin);
        $svc->decideDamaged($r->fresh(), $this->spv, 'kredit');                                      // 20 × 12 = 240 kredit

        $lot = app(WarehouseLotService::class)->receive($this->produksi->id, $this->milk->id, 50, 'LOT', 'koreksi', now()->subDay());
        app(WarehouseStockService::class)->discardLot($lot, 50, 'kedaluwarsa', null, $this->spv);   // 50 × biaya 10 = 500 susut

        [$from, $to] = ProductionReportService::range('7_hari');
        $k = app(ProductionReportService::class)->build($from, $to)['kpi'];

        $this->assertEquals(1200, $k['nilaiPengiriman']);
        $this->assertEquals(240, $k['nilaiKredit']);
        $this->assertEquals(500, $k['nilaiSusut']);
    }

    // ---- master item ------------------------------------------------------

    public function test_item_master_seeder_sets_transfer_price_above_cost_for_new_items_only(): void
    {
        $this->seed(ItemMasterSeeder::class);
        $classic = Ingredient::where('code', 'RM-COF-002')->first();
        $this->assertEquals(1500, $classic->cost_per_unit);
        $this->assertEquals(1800, $classic->transfer_price);                 // biaya + 20%

        $classic->update(['transfer_price' => 600]);
        $this->seed(ItemMasterSeeder::class);
        $this->assertEquals(600, $classic->fresh()->transfer_price);        // perubahan admin tidak tertimpa
    }

    public function test_master_item_form_saves_changes_and_logs_the_change(): void
    {
        $this->actingAs($this->spv);

        Livewire::test(EditIngredient::class, ['record' => $this->milk->getRouteKey()])
            ->fillForm(['cost_group' => 'biaya_operasional'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('biaya_operasional', $this->milk->fresh()->cost_group);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.item_updated']);
    }
}
