<?php

namespace Tests\Feature;

use App\Models\CancellationRequest;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Kas\ExpenseService;
use App\Services\Pos\OfflineOrderSyncService;
use App\Services\Pos\OrderCancellationService;
use App\Services\Stk\InventoryLedgerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InventoryLedgerEdgeCaseTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $retail;

    private Outlet $outlet;

    private Ingredient $ingredient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->retail = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->retail->id, 'name' => 'Outlet Edge']);
        $this->ingredient = Ingredient::create([
            'code' => 'RM-EDGE-001',
            'name' => 'Kopi Arabika',
            'category' => 'Bahan baku',
            'unit' => 'gram',
            'cost_per_unit' => 0,
            'outlet_purchasable' => true,
            'is_active' => true,
        ]);
    }

    public function test_koreksi_invoice_uses_original_invoice_unit_price(): void
    {
        [$firstInvoice] = $this->receiveInvoice(10, 100);
        $this->receiveInvoice(10, 200);

        $stock = IngredientStock::where('outlet_id', $this->outlet->id)
            ->where('ingredient_id', $this->ingredient->id)
            ->firstOrFail();
        $stock->decrement('current_stock', 2);

        $correction = app(InventoryLedgerService::class)->recordMovement([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->ingredient->id,
            'type' => 'koreksi_invoice',
            'qty' => -2,
            'ref_type' => 'delivery_invoices',
            'ref_id' => $firstInvoice->id,
            'created_at' => now(),
        ]);

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $correctionRow = $rows->firstWhere('id', $correction->id);

        $this->assertEquals(100, (float) $correction->unit_cost);
        $this->assertEquals(200, (float) $correction->total_cost);
        $this->assertEquals(100, $correctionRow['outgoing_price']);
        $this->assertEquals(200, $correctionRow['outgoing_total']);
        $this->assertEquals(18, $correctionRow['balance_unit']);
        $this->assertEquals(2800, $correctionRow['balance_total']);
        $this->assertEquals(155.5556, $correctionRow['balance_price']);
    }

    public function test_partial_cost_order_refund_preserves_known_deducted_cost(): void
    {
        $this->receiveInvoice(2, 100);

        $kasir = User::create(['name' => 'Kasir Partial', 'username' => 'kasir-partial', 'password' => 'secret', 'is_active' => true]);
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $kasir->id,
            'modal_awal' => 100000,
            'opened_at' => now(),
            'status' => 'ditutup',
        ]);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $kasir->id,
            'invoice_no' => 'INV-PARTIAL-01',
            'queue_no' => 1,
            'total' => 20000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);

        $this->recordMovement('keluar_penjualan', -2, 'orders', $order->id);
        $this->recordMovement('keluar_penjualan', -1, 'orders', $order->id);

        $cancellation = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $kasir->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);
        $admin = $this->adminUser();
        app(OrderCancellationService::class)->approve($cancellation, $admin, 'Refund parsial');

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $refundRow = $rows->firstWhere('description', 'Refund');

        $this->assertEquals(3, $refundRow['incoming_unit']);
        $this->assertEquals(200, $refundRow['incoming_total']);
        $this->assertEquals(66.6667, $refundRow['incoming_price']);
        $this->assertEquals(2, $refundRow['balance_unit']);
    }

    public function test_single_item_expense_purchase_passes_cost_from_nominal(): void
    {
        Storage::fake('local');
        $kasir = User::create(['name' => 'Kasir Belanja', 'username' => 'kasir-belanja', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => 'tok-single-exp', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now()->subHour(), 'status' => 'berjalan']);

        $expense = app(ExpenseService::class)->recordPurchase(
            $this->outlet,
            $kasir,
            $shift,
            40000,
            [['ingredient_id' => $this->ingredient->id, 'qty' => 4]],
            'Beli kopi darurat',
            'nota.jpg',
            'barang.jpg',
        );

        $movement = StockMovement::query()
            ->where('ref_type', 'expenses')
            ->where('ref_id', $expense->id)
            ->firstOrFail();

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $row = $rows->firstWhere('id', $movement->id);

        $this->assertEquals(10000, (float) $movement->unit_cost);
        $this->assertEquals(40000, (float) $movement->total_cost);
        $this->assertEquals(10000, $row['incoming_price']);
        $this->assertEquals(40000, $row['incoming_total']);
        $this->assertEquals(4, $row['balance_unit']);
        $this->assertEquals(10000, $row['balance_price']);
        $this->assertEquals(40000, $row['balance_total']);
    }

    public function test_negative_stock_does_not_inflate_unit_price_on_subsequent_valued_receipt(): void
    {
        $this->recordMovement('keluar_penjualan', -2, 'orders', 701);
        [, $receipt] = $this->receiveInvoice(5, 100);
        $laterSale = $this->recordMovement('keluar_penjualan', -1, 'orders', 702);

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $receiptRow = $rows->firstWhere('id', $receipt->id);
        $laterSaleRow = $rows->firstWhere('id', $laterSale->id);

        $this->assertEquals(5, $receiptRow['incoming_unit']);
        $this->assertEquals(100, $receiptRow['incoming_price']);
        $this->assertEquals(500, $receiptRow['incoming_total']);
        $this->assertEquals(3, $receiptRow['balance_unit']);
        $this->assertEquals(100, $receiptRow['balance_price']);
        $this->assertEquals(300, $receiptRow['balance_total']);

        $this->assertEquals(100, (float) $laterSale->fresh()->unit_cost);
        $this->assertEquals(100, $laterSaleRow['outgoing_price']);
        $this->assertEquals(100, $laterSaleRow['outgoing_total']);
        $this->assertEquals(2, $laterSaleRow['balance_unit']);
        $this->assertEquals(100, $laterSaleRow['balance_price']);
        $this->assertEquals(200, $laterSaleRow['balance_total']);
    }

    public function test_out_of_order_offline_order_sync_reconciles_subsequent_derived_snapshots(): void
    {
        $t1 = now()->subHours(3);
        $t2 = now()->subHours(2);
        $t3 = now()->subHour();
        $t4 = now()->subMinutes(10);

        $kasir = User::create(['name' => 'Kasir Sync', 'username' => 'kasir-sync', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => 'tok-sync-edge', 'provisioned_by' => $kasir->id, 'provisioned_at' => now()->subHours(4), 'status' => 'aktif']);
        Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now()->subHours(4), 'status' => 'berjalan']);

        $cat = ProductCategory::create(['name' => 'Kopi']);
        $product = Product::create(['category_id' => $cat->id, 'name' => 'Latte', 'price' => 20000, 'is_active' => true]);
        ProductIngredient::create(['product_id' => $product->id, 'ingredient_id' => $this->ingredient->id, 'qty_per_unit' => 2]);

        $this->receiveInvoice(10, 100, $t1);
        $this->receiveInvoice(10, 200, $t3);
        $laterOnlineSale = $this->recordMovement('keluar_penjualan', -2, 'orders', 801, at: $t4);

        // Before out-of-order offline sync, online sale was snapshotted at 150 (3000 / 20)
        $this->assertEquals(150, (float) $laterOnlineSale->unit_cost);
        $this->assertEquals(300, (float) $laterOnlineSale->total_cost);

        $result = app(OfflineOrderSyncService::class)->syncOne($this->outlet, $kasir, [
            'idempotency_key' => 'off-backdated-1',
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 20000,
            'created_at' => $t2->toIso8601String(),
        ]);

        $this->assertSame('synced', $result['status']);
        $offlineOrderId = Order::where('invoice_no', $result['receipt']['invoiceNo'])->value('id');
        $offlineMovement = StockMovement::query()
            ->where('ref_type', 'orders')
            ->where('ref_id', $offlineOrderId)
            ->where('ingredient_id', $this->ingredient->id)
            ->firstOrFail();

        // Offline sale at t2 happened when balance was 10 @ 100
        $this->assertEquals(100, (float) $offlineMovement->unit_cost);
        $this->assertEquals(200, (float) $offlineMovement->total_cost);

        // Later online sale at t4 must be reconciled to (8*100 + 10*200) / 18 = 155.5556
        $reconciledOnlineSale = $laterOnlineSale->fresh();
        $this->assertEquals(155.5556, (float) $reconciledOnlineSale->unit_cost);
        $this->assertEquals(311.11, (float) $reconciledOnlineSale->total_cost);

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $laterRow = $rows->firstWhere('id', $reconciledOnlineSale->id);

        $this->assertEquals(16, $laterRow['balance_unit']);
        $this->assertEquals(2488.89, $laterRow['balance_total']);
        $this->assertEquals(155.5556, $laterRow['balance_price']);
    }

    private function recordMovement(string $type, float $quantity, string $refType, int $refId, ?Carbon $at = null): StockMovement
    {
        $stock = IngredientStock::firstOrCreate([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->ingredient->id,
        ], ['current_stock' => 0]);
        $stock->increment('current_stock', $quantity);

        return app(InventoryLedgerService::class)->recordMovement([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->ingredient->id,
            'type' => $type,
            'qty' => $quantity,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'created_at' => $at ?? now(),
        ]);
    }

    /** @return array{0:DeliveryInvoice,1:StockMovement} */
    private function receiveInvoice(float $quantity, float $unitPrice, ?Carbon $at = null): array
    {
        $invoice = DeliveryInvoice::create([
            'outlet_id' => $this->outlet->id,
            'invoice_no' => 'INV-'.uniqid(),
            'tanggal' => ($at ?? now())->toDateString(),
            'status' => 'disetujui',
        ]);
        DeliveryInvoiceItem::create([
            'delivery_invoice_id' => $invoice->id,
            'ingredient_id' => $this->ingredient->id,
            'qty_kirim' => $quantity,
            'qty_real' => $quantity,
            'qty_posted' => $quantity,
            'unit_price' => $unitPrice,
        ]);

        $stock = IngredientStock::firstOrCreate([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->ingredient->id,
        ], ['current_stock' => 0]);
        $stock->increment('current_stock', $quantity);

        $movement = app(InventoryLedgerService::class)->recordMovement([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->ingredient->id,
            'type' => 'masuk_invoice',
            'qty' => $quantity,
            'ref_type' => 'delivery_invoices',
            'ref_id' => $invoice->id,
            'created_at' => $at ?? now(),
        ]);

        return [$invoice, $movement];
    }

    private function adminUser(): User
    {
        $user = User::create([
            'name' => 'Admin Edge',
            'username' => 'admin-edge-'.uniqid(),
            'password' => 'secret',
            'is_active' => true,
        ]);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
