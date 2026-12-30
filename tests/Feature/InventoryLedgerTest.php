<?php

namespace Tests\Feature;

use App\Filament\Pages\BukuBesarPersediaan;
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
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class InventoryLedgerTest extends TestCase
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
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->retail = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->retail->id, 'name' => 'Outlet Alpha']);
        $this->ingredient = Ingredient::create([
            'code' => 'RM-LEDGER-001',
            'name' => 'Biji Kopi',
            'category' => 'Bahan baku',
            'unit' => 'gram',
            'cost_per_unit' => 0,
            'is_active' => true,
        ]);
    }

    public function test_running_average_cost_uses_invoice_price_and_values_manual_and_outgoing_movements(): void
    {
        $firstReceipt = $this->receiveInvoice(4, 10);
        $this->recordMovement('masuk_manual', 2, 'admin_adjustment', 91);
        $outgoing = $this->recordMovement('keluar_penjualan', -1, 'orders', 92);
        $lastReceipt = $this->receiveInvoice(3, 20);

        $this->assertEquals(10, (float) $firstReceipt->unit_cost);
        $this->assertEquals(40, (float) $firstReceipt->total_cost);
        $this->assertEquals(10, (float) $outgoing->unit_cost);
        $this->assertEquals(10, (float) $outgoing->total_cost);

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $lastRow = $rows->firstWhere('id', $lastReceipt->id);

        $this->assertEquals(8, $lastRow['balance_unit']);
        $this->assertEquals(13.75, $lastRow['balance_price']);
        $this->assertEquals(110, $lastRow['balance_total']);
        $this->assertEquals(60, $lastRow['incoming_total']);
    }

    public function test_unpriced_movements_keep_price_and_value_empty_until_a_costed_receipt(): void
    {
        $manual = $this->recordMovement('masuk_manual', 3, 'admin_adjustment', 91);

        $row = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id])->first();

        $this->assertNull($manual->unit_cost);
        $this->assertNull($row['incoming_price']);
        $this->assertNull($row['balance_price']);
        $this->assertNull($row['balance_total']);
        $this->assertEquals(3, $row['balance_unit']);
    }

    public function test_new_price_establishes_cost_baseline_for_sales_refunds_returns_and_losses(): void
    {
        $this->receiveInvoice(10, 1000);
        $newPriceReceipt = $this->recordMovement('masuk_manual', 1, 'admin_adjustment', 91, 5000, 5000);
        $cashier = User::create(['name' => 'Kasir Rebaseline', 'username' => 'kasir-rebaseline', 'password' => 'secret', 'is_active' => true]);
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $cashier->id,
            'modal_awal' => 100000,
            'opened_at' => now(),
            'status' => 'ditutup',
        ]);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $cashier->id,
            'invoice_no' => 'INV-REBASELINE-01',
            'queue_no' => 1,
            'total' => 10000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);
        $sale = $this->recordMovement('keluar_penjualan', -1, 'orders', $order->id);
        $cancellation = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $cashier->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);
        $admin = $this->user('admin_pusat', $this->holding);

        app(OrderCancellationService::class)->approve($cancellation, $admin, 'Refund disetujui');

        $return = $this->recordMovement('keluar_retur_kelebihan', -1, 'return_requests', 904);
        $loss = $this->recordMovement('buang', -1, 'outlet_stock_lots', 905);
        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $receiptRow = $rows->firstWhere('id', $newPriceReceipt->id);
        $saleRow = $rows->firstWhere('id', $sale->id);
        $refundRow = $rows->firstWhere('description', 'Refund');
        $returnRow = $rows->firstWhere('id', $return->id);
        $lossRow = $rows->firstWhere('id', $loss->id);

        $this->assertEquals(5000, $receiptRow['incoming_total']);
        $this->assertEquals(11, $receiptRow['balance_unit']);
        $this->assertEquals(15000, $receiptRow['balance_total']);
        $this->assertEquals(1363.6364, $receiptRow['balance_price']);
        $this->assertSame('Rp1.363,64', BukuBesarPersediaan::formatPrice($receiptRow['balance_price']));
        $this->assertEquals(1363.6364, $saleRow['outgoing_price']);
        $this->assertEquals(1363.64, $saleRow['outgoing_total']);
        $this->assertEquals(1363.6364, $refundRow['incoming_price']);
        $this->assertEquals(1363.64, $refundRow['incoming_total']);
        $this->assertEquals(1363.6364, $returnRow['outgoing_price']);
        $this->assertEquals(1363.64, $returnRow['outgoing_total']);
        $this->assertEquals(1363.636, $lossRow['outgoing_price']);
        $this->assertEquals(1363.64, $lossRow['outgoing_total']);
        $this->assertEquals(9, $lossRow['balance_unit']);
        $this->assertEquals(12272.72, $lossRow['balance_total']);
    }

    public function test_movement_references_cover_closing_admin_excess_and_refund_without_double_counting(): void
    {
        $cashierRevision = $this->recordMovement('penyesuaian_closing', 2, 'closing_stocks', 901);
        $closingLoss = $this->recordMovement('penyesuaian_closing', -1, 'closing_stocks', 902);
        $adminCorrection = $this->recordMovement('penyesuaian_admin', 1, 'admin_adjustment', 91);

        $cashier = User::create(['name' => 'Kasir Refund', 'username' => 'kasir-refund', 'password' => 'secret', 'is_active' => true]);
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $cashier->id,
            'modal_awal' => 100000,
            'opened_at' => now(),
            'status' => 'ditutup',
        ]);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $cashier->id,
            'invoice_no' => 'INV-REFUND-01',
            'queue_no' => 1,
            'total' => 10000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);
        $originalSale = $this->recordMovement('keluar_penjualan', -2, 'orders', $order->id);
        $cancellation = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $cashier->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);
        $admin = $this->user('admin_pusat', $this->holding);

        app(OrderCancellationService::class)->approve($cancellation, $admin, 'Refund disetujui');

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $adminRow = $rows->firstWhere('id', $adminCorrection->id);
        $revisionRow = $rows->firstWhere('id', $cashierRevision->id);
        $lossRow = $rows->firstWhere('id', $closingLoss->id);
        $saleRow = $rows->firstWhere('id', $originalSale->id);
        $refundRows = $rows->where('description', 'Refund');

        $this->assertSame('Lebih', $adminRow['description']);
        $this->assertEquals(1, $adminRow['incoming_unit']);
        $this->assertSame('Revisi Kasir', $revisionRow['description']);
        $this->assertSame('Hilang/Rugi', $lossRow['description']);
        $this->assertCount(1, $refundRows);
        $this->assertSame('INV-REFUND-01', $saleRow['reference']);
        $this->assertSame('Penjualan', $saleRow['description']);
        $this->assertEquals(2, $saleRow['outgoing_unit']);
        $this->assertSame('INV-REFUND-01', $refundRows->first()['reference']);
        $this->assertEquals(2, $refundRows->first()['incoming_unit']);
        $this->assertNull($refundRows->first()['outgoing_unit']);
        $this->assertEquals(2, (float) IngredientStock::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('ingredient_id', $this->ingredient->id)
            ->value('current_stock'));
    }

    public function test_approved_refund_restores_cost_after_sale_depletes_stock_to_zero(): void
    {
        $this->receiveInvoice(2, 100);

        $cashier = User::create(['name' => 'Kasir Refund HPP', 'username' => 'kasir-refund-hpp', 'password' => 'secret', 'is_active' => true]);
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $cashier->id,
            'modal_awal' => 100000,
            'opened_at' => now(),
            'status' => 'ditutup',
        ]);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $cashier->id,
            'invoice_no' => 'INV-REFUND-HPP-01',
            'queue_no' => 1,
            'total' => 10000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);
        $originalSale = $this->recordMovement('keluar_penjualan', -2, 'orders', $order->id);
        $cancellation = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $cashier->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);
        $admin = $this->user('admin_pusat', $this->holding);

        app(OrderCancellationService::class)->approve($cancellation, $admin, 'Refund disetujui');

        $laterSale = $this->recordMovement('keluar_penjualan', -1, 'orders', 903);
        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $refundRow = $rows->firstWhere('description', 'Refund');
        $laterSaleRow = $rows->firstWhere('id', $laterSale->id);

        $this->assertEquals(100, $refundRow['incoming_price']);
        $this->assertEquals(200, $refundRow['incoming_total']);
        $this->assertEquals(100, $laterSaleRow['outgoing_price']);
        $this->assertEquals(100, $laterSaleRow['outgoing_total']);
        $this->assertEquals(1, $laterSaleRow['balance_unit']);
        $this->assertEquals(100, $laterSaleRow['balance_total']);
        $this->assertEquals(1, (float) IngredientStock::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('ingredient_id', $this->ingredient->id)
            ->value('current_stock'));
        $this->assertEquals(100, (float) $originalSale->fresh()->unit_cost);
    }

    public function test_dedicated_page_is_restricted_to_management_and_displays_grouped_columns(): void
    {
        $this->receiveInvoice(2, 15.5);
        $admin = $this->user('admin_pusat', $this->holding);

        $this->assertSame('Master Data', BukuBesarPersediaan::getNavigationGroup());
        $this->actingAs(User::create([
            'name' => 'Kasir Tanpa Akses',
            'username' => 'kasir-tanpa-akses',
            'password' => 'secret',
            'is_active' => true,
        ]));
        $this->assertFalse(BukuBesarPersediaan::canAccess());

        $this->actingAs($admin);

        Livewire::test(BukuBesarPersediaan::class)
            ->assertSuccessful()
            ->assertSee('Buku Besar Persediaan')
            ->assertSee('Tanggal')
            ->assertDontSee('>Outlet</th>', false)
            ->assertDontSee('Semua outlet')
            ->assertDontSee('Referensi')
            ->assertSee('Keterangan')
            ->assertSee('Datang')
            ->assertSee('Keluar')
            ->assertSee('Sisa')
            ->assertSee('Harga')
            ->assertSee('Total')
            ->assertSee('Rp15,5')
            ->assertSee('Rp31')
            ->assertDontSee(',00')
            ->assertSee('Pilih bahan')
            ->assertSee('RM-LEDGER-001 — Biji Kopi');
    }

    public function test_ledger_groups_each_ingredient_and_multiselect_filters_visible_sections(): void
    {
        $this->receiveInvoice(2, 15);
        $tea = Ingredient::create([
            'code' => 'RM-LEDGER-002',
            'name' => 'Teh',
            'category' => 'Bahan baku',
            'unit' => 'gram',
            'cost_per_unit' => 0,
            'is_active' => true,
        ]);
        $teaMovement = $this->recordMovement('masuk_manual', 1, 'admin_adjustment', 92, 20, 20, $tea);
        $admin = $this->user('admin_pusat', $this->holding);

        $component = Livewire::actingAs($admin)->test(BukuBesarPersediaan::class)
            ->assertSee('RM-LEDGER-001 — Biji Kopi')
            ->assertSee('RM-LEDGER-002 — Teh')
            ->set('filterData.ingredientIds', [$tea->id]);

        $groupedEntries = $component->instance()->entriesByIngredient();

        $this->assertSame([$tea->id], $groupedEntries->keys()->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([$teaMovement->id], $groupedEntries->first()->pluck('id')->all());
        $component
            ->assertSee('RM-LEDGER-002 — Teh')
            ->assertDontSee('INV-');
    }

    public function test_ledger_sort_filter_orders_movements_newest_or_oldest_first(): void
    {
        $firstMovement = $this->recordMovement('masuk_manual', 1, 'admin_adjustment', 91, 10, 10);
        $secondMovement = $this->recordMovement('masuk_manual', 1, 'admin_adjustment', 91, 10, 10);
        StockMovement::whereKey($firstMovement->id)->update(['created_at' => now()->subMinute()]);
        StockMovement::whereKey($secondMovement->id)->update(['created_at' => now()]);
        $admin = $this->user('admin_pusat', $this->holding);

        $component = Livewire::actingAs($admin)->test(BukuBesarPersediaan::class)
            ->assertSet('sortDirection', 'desc');
        $descendingEntries = $component->instance()->entriesByIngredient()->first();
        $this->assertSame([$secondMovement->id, $firstMovement->id], $descendingEntries->pluck('id')->all());

        $ascendingEntries = $component->set('sortDirection', 'asc')->instance()->entriesByIngredient()->first();
        $this->assertSame([$firstMovement->id, $secondMovement->id], $ascendingEntries->pluck('id')->all());

        $component->set('sortDirection', 'invalid');
        $invalidEntries = $component->instance()->entriesByIngredient()->first();
        $this->assertSame([$secondMovement->id, $firstMovement->id], $invalidEntries->pluck('id')->all());
    }

    public function test_ledger_outlet_tabs_default_to_oldest_outlet_and_filter_by_selected_outlet(): void
    {
        $this->receiveInvoice(2, 15);
        $laterOutlet = Outlet::create(['company_id' => $this->retail->id, 'name' => 'Outlet Beta']);
        $laterMovement = $this->recordMovement('masuk_manual', 1, 'admin_adjustment', 92, 20, 20, $this->ingredient, $laterOutlet);
        $admin = $this->user('admin_pusat', $this->holding);

        $component = Livewire::actingAs($admin)->test(BukuBesarPersediaan::class)
            ->assertSet('outletId', $this->outlet->id)
            ->assertSee('Outlet Alpha')
            ->assertSee('Outlet Beta')
            ->assertDontSee('Semua outlet');

        $defaultEntries = $component->instance()->entriesByIngredient()->first();
        $this->assertSame([$this->outlet->name], $defaultEntries->pluck('outlet')->unique()->all());

        $selectedEntries = $component->set('outletId', $laterOutlet->id)->instance()->entriesByIngredient();
        $this->assertSame([$laterMovement->id], $selectedEntries->first()->pluck('id')->all());
    }

    public function test_stock_depletion_to_zero_resets_inventory_value_before_next_receipt(): void
    {
        $this->receiveInvoice(2, 100);
        $sale = $this->recordMovement('keluar_penjualan', -2, 'orders', 950);
        $newReceipt = $this->receiveInvoice(4, 250);

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $saleRow = $rows->firstWhere('id', $sale->id);
        $newReceiptRow = $rows->firstWhere('id', $newReceipt->id);

        $this->assertEquals(0, $saleRow['balance_unit']);
        $this->assertNull($saleRow['balance_price']);
        $this->assertNull($saleRow['balance_total']);
        $this->assertEquals(4, $newReceiptRow['balance_unit']);
        $this->assertEquals(250, $newReceiptRow['balance_price']);
        $this->assertEquals(1000, $newReceiptRow['balance_total']);
    }

    public function test_refund_after_intervening_price_hike_keeps_original_sale_cost_and_blends_balance(): void
    {
        $this->receiveInvoice(4, 100);
        $cashier = User::create(['name' => 'Kasir Hike', 'username' => 'kasir-hike', 'password' => 'secret', 'is_active' => true]);
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $cashier->id,
            'modal_awal' => 100000,
            'opened_at' => now(),
            'status' => 'ditutup',
        ]);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $cashier->id,
            'invoice_no' => 'INV-HIKE-01',
            'queue_no' => 1,
            'total' => 10000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);
        $this->recordMovement('keluar_penjualan', -2, 'orders', $order->id);
        $this->receiveInvoice(2, 200);

        $cancellation = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $cashier->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);
        $admin = $this->user('admin_pusat', $this->holding);
        app(OrderCancellationService::class)->approve($cancellation, $admin, 'Refund disetujui');

        $rows = app(InventoryLedgerService::class)->rows(['ingredient_id' => $this->ingredient->id]);
        $refundRow = $rows->firstWhere('description', 'Refund');

        $this->assertEquals(100, $refundRow['incoming_price']);
        $this->assertEquals(200, $refundRow['incoming_total']);
        $this->assertEquals(6, $refundRow['balance_unit']);
        $this->assertEquals(800, $refundRow['balance_total']);
        $this->assertEquals(133.3333, $refundRow['balance_price']);
    }

    public function test_multi_item_expense_purchase_keeps_movements_unpriced_and_in_order_offline_sync_uses_moving_average(): void
    {
        Storage::fake('local');
        $kasir = User::create(['name' => 'Kasir Multi', 'username' => 'kasir-multi', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => 'tok-reg', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now()->subHour(), 'status' => 'berjalan']);

        $this->ingredient->update(['outlet_purchasable' => true]);
        $milk = Ingredient::create([
            'code' => 'RM-LEDGER-MILK',
            'name' => 'Susu Segar',
            'category' => 'Bahan baku',
            'unit' => 'ml',
            'cost_per_unit' => 0,
            'outlet_purchasable' => true,
            'is_active' => true,
        ]);

        $expense = app(ExpenseService::class)->recordPurchase(
            $this->outlet,
            $kasir,
            $shift,
            30000,
            [
                ['ingredient_id' => $this->ingredient->id, 'qty' => 2],
                ['ingredient_id' => $milk->id, 'qty' => 3],
            ],
            'Belanja dua bahan',
            'nota.jpg',
            'barang.jpg',
        );

        $expenseMovements = StockMovement::query()->where('ref_type', 'expenses')->where('ref_id', $expense->id)->get();
        $this->assertCount(2, $expenseMovements);
        $this->assertTrue($expenseMovements->every(fn (StockMovement $m): bool => $m->unit_cost === null && $m->total_cost === null));

        // Reset stock to a clean valued state and test normal in-order offline sync
        $this->receiveInvoice(5, 100);
        $cat = ProductCategory::create(['name' => 'Kopi']);
        $product = Product::create(['category_id' => $cat->id, 'name' => 'Espresso', 'price' => 12000, 'is_active' => true]);
        ProductIngredient::create(['product_id' => $product->id, 'ingredient_id' => $this->ingredient->id, 'qty_per_unit' => 2]);

        $result = app(OfflineOrderSyncService::class)->syncOne(
            $this->outlet,
            $kasir,
            [
                'idempotency_key' => 'off-in-order-1',
                'items' => [['product_id' => $product->id, 'qty' => 1]],
                'payment_method' => 'tunai',
                'tunai_dibayar' => 12000,
                'created_at' => now()->toIso8601String(),
            ],
        );

        $this->assertSame('synced', $result['status']);
        $syncedOrderId = Order::where('invoice_no', $result['receipt']['invoiceNo'])->value('id');
        $syncMovement = StockMovement::query()
            ->where('ref_type', 'orders')
            ->where('ref_id', $syncedOrderId)
            ->where('ingredient_id', $this->ingredient->id)
            ->firstOrFail();

        // 2 unpriced units + 5 units @ 100 = 500 / 7 = 71.4286
        $this->assertEquals(71.4286, (float) $syncMovement->unit_cost);
        $this->assertEquals(142.86, (float) $syncMovement->total_cost);
    }

    private function recordMovement(
        string $type,
        float $quantity,
        string $refType,
        int $refId,
        ?float $unitCost = null,
        ?float $totalCost = null,
        ?Ingredient $ingredient = null,
        ?Outlet $outlet = null,
    ): StockMovement {
        $ingredient ??= $this->ingredient;
        $outlet ??= $this->outlet;
        $stock = IngredientStock::firstOrCreate([
            'outlet_id' => $outlet->id,
            'ingredient_id' => $ingredient->id,
        ], ['current_stock' => 0]);
        $stock->increment('current_stock', $quantity);

        return app(InventoryLedgerService::class)->recordMovement([
            'outlet_id' => $outlet->id,
            'ingredient_id' => $ingredient->id,
            'type' => $type,
            'qty' => $quantity,
            'unit_cost' => $unitCost,
            'total_cost' => $totalCost,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'created_at' => now(),
        ]);
    }

    private function receiveInvoice(float $quantity, float $unitPrice): StockMovement
    {
        $invoice = DeliveryInvoice::create([
            'outlet_id' => $this->outlet->id,
            'invoice_no' => 'INV-'.uniqid(),
            'tanggal' => today(),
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

        return app(InventoryLedgerService::class)->recordMovement([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $this->ingredient->id,
            'type' => 'masuk_invoice',
            'qty' => $quantity,
            'ref_type' => 'delivery_invoices',
            'ref_id' => $invoice->id,
            'created_at' => now(),
        ]);
    }

    private function user(string $role, Company $company): User
    {
        $user = User::create([
            'name' => 'Admin Pusat',
            'username' => 'admin-pusat-ledger',
            'password' => 'secret',
            'is_active' => true,
        ]);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
