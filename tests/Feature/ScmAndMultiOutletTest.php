<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseOrder;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Models\WarehouseStock;
use App\Services\Pos\DeliveryInvoiceService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\ShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Menjaga 3 perbaikan alur (2026-10-02): invoice_no unik antar outlet, stok
 * gudang berkurang saat packing, PO berstatus 'dikirim' saat dispatch — plus
 * resolusi outlet per-device untuk POS multi-outlet.
 */
class ScmAndMultiOutletTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;
    private Company $produksi;
    private User $spv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'), 'Test harus memakai DB *_test');

        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->spv = User::create(['name' => 'SPV', 'username' => 'spv', 'password' => 'secret']);
    }

    private function makeOutlet(string $name): Outlet
    {
        return Outlet::create(['company_id' => $this->penjualan->id, 'name' => $name]);
    }

    /** Jalankan PO sampai selesai diproduksi & siap dikemas; kembalikan [po, packingOrder]. */
    private function poReadyToPack(Outlet $outlet, Ingredient $ing, float $qty): array
    {
        $po = PurchaseOrder::create(['outlet_id' => $outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'menunggu_approval_spv', 'source' => 'manual']);
        $po->items()->create(['ingredient_id' => $ing->id, 'qty_diminta' => $qty]);

        app(PurchaseOrderService::class)->approve($po->fresh('items'), [], $this->spv);
        $batch = app(ProductionBatchService::class)->start($po->fresh(), $this->spv);
        app(ProductionBatchService::class)->finish($batch, [['ingredient_id' => $ing->id, 'qty_dihasilkan' => $qty]]);
        $packing = app(PackingOrderService::class)->start($batch->fresh(), $this->spv);

        return [$po, $packing];
    }

    public function test_packing_reduces_produksi_warehouse_stock_and_logs_movement(): void
    {
        $outlet = $this->makeOutlet('A');
        $ing = Ingredient::create(['name' => 'Kopi', 'unit' => 'gram']);
        [, $packing] = $this->poReadyToPack($outlet, $ing, 1000);

        $this->assertEquals(1000, WarehouseStock::where('company_id', $this->produksi->id)->value('current_stock'));

        // kemas 400 dari 1000 hasil produksi → alasan kekurangan wajib (lihat PackingPerbaikanTest)
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $ing->id, 'qty_dikemas' => 400]], null, 'barang_rusak');

        $this->assertEquals(600, WarehouseStock::where('company_id', $this->produksi->id)->value('current_stock'));
        $this->assertDatabaseHas('warehouse_stock_movements', [
            'type' => 'keluar_ke_packing', 'ref_type' => 'packing_orders', 'ref_id' => $packing->id, 'ingredient_id' => $ing->id,
        ]);
    }

    public function test_packing_more_than_warehouse_stock_is_rejected_and_rolled_back(): void
    {
        $outlet = $this->makeOutlet('A');
        $ing = Ingredient::create(['name' => 'Kopi', 'unit' => 'gram']);
        [, $packing] = $this->poReadyToPack($outlet, $ing, 100);
        // stok gudang "hilang" setelah batch selesai (opname, dikonfirmasi) → mengemas harus gagal & dibatalkan seluruhnya
        app(\App\Services\Scm\WarehouseStockService::class)->adjust($ing, 20, 'stock_opname', null, $this->spv, null, true);

        $this->expectException(RuntimeException::class);

        try {
            app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $ing->id, 'qty_dikemas' => 100]]);
        } finally {
            $this->assertEquals(20, WarehouseStock::where('company_id', $this->produksi->id)->value('current_stock'));
            $this->assertSame('menunggu', $packing->fresh()->status);
            $this->assertDatabaseCount('packing_order_items', 0);
        }
    }

    public function test_po_status_goes_dikirim_on_dispatch_then_diterima_on_invoice_approval(): void
    {
        $outlet = $this->makeOutlet('A');
        $ing = Ingredient::create(['name' => 'Kopi', 'unit' => 'gram']);
        [$po, $packing] = $this->poReadyToPack($outlet, $ing, 500);

        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $ing->id, 'qty_dikemas' => 500]]);
        app(PackingOrderService::class)->qc($packing->fresh(), $this->spv, true, null, null, ['qc/a.png'], \App\Support\QcChecklist::allChecked());
        $this->assertSame('dikemas', $po->fresh()->status);

        $shipment = app(ShipmentService::class)->dispatch($packing->fresh(), $this->spv, 'JNE');
        $this->assertSame('dikirim', $po->fresh()->status);

        app(ShipmentService::class)->markDelivered($shipment);
        $this->assertSame('tiba', $po->fresh()->status);                 // barang tiba, menunggu konfirmasi kasir

        $invoice = DeliveryInvoice::create(['outlet_id' => $outlet->id, 'shipment_id' => $shipment->id, 'invoice_no' => 'SJ-1', 'tanggal' => today(), 'status' => 'menunggu_approval']);
        DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $ing->id, 'qty_kirim' => 500, 'qty_real' => 500]);
        app(DeliveryInvoiceService::class)->approve($invoice->load('items'), $this->spv);

        $this->assertSame('diterima', $po->fresh()->status);
    }

    // ---- POS multi-outlet -------------------------------------------------

    private function outletWithKasirAndShift(string $name): array
    {
        $outlet = $this->makeOutlet($name);
        $kasir = User::create(['name' => 'Kasir '.$name, 'username' => 'k'.$outlet->id, 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => 'tok-'.$outlet->id, 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        Shift::create(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        return [$outlet, $kasir, 'tok-'.$outlet->id];
    }

    private function sell(User $kasir, string $token)
    {
        $product = Product::first();

        return $this->actingAs($kasir)->post('/pos/orders?device_token='.$token, [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 50000,
        ]);
    }

    private function seedProduct(): void
    {
        $cat = ProductCategory::create(['name' => 'Kopi']);
        Product::create(['category_id' => $cat->id, 'name' => 'Kopi Hitam', 'price' => 8000, 'is_active' => true]);
    }

    public function test_two_outlets_can_sell_on_same_day_without_invoice_no_collision(): void
    {
        $this->seedProduct();
        [$o1, $k1, $t1] = $this->outletWithKasirAndShift('A');
        [$o2, $k2, $t2] = $this->outletWithKasirAndShift('B');

        $this->sell($k1, $t1)->assertSessionHasNoErrors();
        $this->sell($k2, $t2)->assertSessionHasNoErrors(); // dulu: unique violation orders.invoice_no

        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(2, \App\Models\Order::distinct('invoice_no')->count('invoice_no'));
        $this->assertDatabaseHas('orders', ['outlet_id' => $o1->id, 'queue_no' => 1]);
        $this->assertDatabaseHas('orders', ['outlet_id' => $o2->id, 'queue_no' => 1]);
    }

    public function test_order_is_recorded_in_the_outlet_of_the_device_not_the_first_outlet(): void
    {
        $this->seedProduct();
        $this->outletWithKasirAndShift('A');
        [$o2, $k2, $t2] = $this->outletWithKasirAndShift('B');

        $this->sell($k2, $t2);

        $this->assertDatabaseHas('orders', ['outlet_id' => $o2->id, 'kasir_id' => $k2->id]);
    }

    public function test_kasir_session_from_another_outlet_is_ended_on_wrong_device(): void
    {
        $this->seedProduct();
        [, $k1] = $this->outletWithKasirAndShift('A');
        [, , $t2] = $this->outletWithKasirAndShift('B');

        $this->sell($k1, $t2)->assertRedirect(route('pos.login'));
        $this->assertDatabaseCount('orders', 0);
        $this->assertGuest();
    }

    public function test_company_device_token_cannot_open_pos(): void
    {
        DeviceProvisioning::create(['company_id' => $this->penjualan->id, 'device_token' => 'company-tok', 'provisioned_by' => $this->spv->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->get('/pos/login?device_token=company-tok')->assertNotFound();
    }
}
