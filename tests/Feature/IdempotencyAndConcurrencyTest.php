<?php

namespace Tests\Feature;

use App\Models\CashHandover;
use App\Models\ClosingStock;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\DeliveryInvoice;
use App\Models\DeviceProvisioning;
use App\Models\Expense;
use App\Models\IdempotencyKey;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\StockThreshold;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockMovement;
use App\Models\WeatherLog;
use App\Services\Kas\CashHandoverService;
use App\Services\Pos\OutletLotService;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\WarehouseStockService;
use App\Services\Stk\AutoOrderGenerator;
use App\Support\OutletStockScope;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class IdempotencyAndConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $produksi;

    private Company $penjualan;

    private Outlet $outlet;

    private User $kasir;

    private User $admin;

    private Shift $shift;

    private Product $product;

    private Ingredient $milk;

    private Ingredient $ice;

    private string $token = 'tok-idem';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('local');
        Storage::fake('public');

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Test']);

        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir_idem', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->admin = User::create(['name' => 'Admin', 'username' => 'admin_idem', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);
        $cat = ProductCategory::create(['name' => 'Kopi']);
        $this->product = Product::create(['category_id' => $cat->id, 'name' => 'Es Kopi', 'price' => 10000, 'is_active' => true]);

        $this->milk = Ingredient::create([
            'code' => 'RM-DAI-001', 'name' => 'Susu', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 10, 'transfer_price' => 12,
            'track_expiry' => true, 'shelf_life_days' => 14, 'outlet_purchasable' => true, 'is_active' => true,
        ]);
        $this->ice = Ingredient::create([
            'code' => 'RM-ICE-001', 'name' => 'Es Batu', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 2, 'transfer_price' => 3,
            'track_expiry' => false, 'outlet_purchasable' => true, 'is_active' => true,
        ]);
        ProductIngredient::create(['product_id' => $this->product->id, 'ingredient_id' => $this->milk->id, 'qty_per_unit' => 100]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 1000]);
        OutletStockLot::create([
            'outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id,
            'lot_no' => 'LOT-1', 'source' => 'stok_awal',
            'expiry_date' => now()->addDays(10)->toDateString(),
            'qty_received' => 1000, 'qty_remaining' => 1000, 'received_at' => now(),
        ]);
    }

    private function url(string $path): string
    {
        return $path.'?device_token='.$this->token;
    }

    public function test_pos_order_checkout_replays_receipt_with_same_idempotency_key_and_blocks_mismatched_payload(): void
    {
        $coupon = Coupon::create([
            'code' => 'IDEM2345', 'status' => 'aktif', 'usage_limit' => 1, 'used_count' => 0,
            'expires_on' => now()->addDays(5)->toDateString(), 'created_by' => $this->admin->id,
        ]);

        $key = '11111111-1111-4111-8111-111111111111';
        $payload = [
            'idempotency_key' => $key,
            'items' => [['product_id' => $this->product->id, 'qty' => 2]],
            'payment_method' => 'kupon',
            'coupon_code' => 'IDEM2345',
        ];

        $first = $this->actingAs($this->kasir)->post($this->url('/pos/orders'), $payload);
        $first->assertRedirect(route('pos.home'));
        $firstReceipt = $first->getSession()->get('receipt');
        $this->assertNotNull($firstReceipt);

        // Retry after dropped response with the exact same key and payload
        $retry = $this->actingAs($this->kasir)->post($this->url('/pos/orders'), $payload);
        $retry->assertRedirect(route('pos.home'));
        $this->assertSame($firstReceipt['invoiceNo'], $retry->getSession()->get('receipt')['invoiceNo']);

        // Only 1 order, 1 payment, 1 stock deduction (-200 -> 800 remaining), 1 coupon use
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Payment::count());
        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->assertEquals(800.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->value('current_stock'));

        // Reusing the same key for a different payload is rejected
        $this->actingAs($this->kasir)->post($this->url('/pos/orders'), [
            'idempotency_key' => $key,
            'items' => [['product_id' => $this->product->id, 'qty' => 3]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 30000,
        ])->assertSessionHasErrors('items');
        $this->assertSame(1, Order::count());
    }

    public function test_failed_order_does_not_poison_idempotency_key(): void
    {
        $key = '22222222-2222-4222-8222-222222222222';

        // 20 cups need 2000 milk, only 1000 available -> fails and rolls back
        $this->actingAs($this->kasir)->post($this->url('/pos/orders'), [
            'idempotency_key' => $key,
            'items' => [['product_id' => $this->product->id, 'qty' => 20]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 200000,
        ])->assertSessionHasErrors('items');

        $this->assertSame(0, IdempotencyKey::count());

        // Fixing cart to 2 cups with the same key succeeds
        $this->actingAs($this->kasir)->post($this->url('/pos/orders'), [
            'idempotency_key' => $key,
            'items' => [['product_id' => $this->product->id, 'qty' => 2]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 20000,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Order::count());
        $this->assertSame(1, IdempotencyKey::where('status', 'completed')->count());
    }

    public function test_incoming_stock_purchase_and_expense_are_idempotent_and_clean_up_redundant_uploads(): void
    {
        $inKey = '33333333-3333-4333-8333-333333333333';
        $incomingPayload = [
            'idempotency_key' => $inKey,
            'note' => 'Masuk pagi',
            'items' => [['ingredient_id' => $this->ice->id, 'qty' => 50, 'total_price' => 5000]],
        ];

        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), $incomingPayload)->assertSessionHas('success');
        $this->actingAs($this->kasir)->post($this->url('/pos/stok-masuk'), $incomingPayload)->assertSessionHas('success');

        $this->assertEquals(50.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->ice->id)->value('current_stock'));
        $this->assertSame(1, StockMovement::where('ref_type', 'pos_incoming')->count());

        $expKey = '44444444-4444-4444-8444-444444444444';
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/expenses'), [
            'idempotency_key' => $expKey,
            'category' => 'gas',
            'nominal' => 25000,
            'photo' => UploadedFile::fake()->image('nota1.jpg'),
        ])->assertSessionHas('success');
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/expenses'), [
            'idempotency_key' => $expKey,
            'category' => 'gas',
            'nominal' => 25000,
            'photo' => UploadedFile::fake()->image('nota2.jpg'),
        ])->assertSessionHas('success');

        $this->assertSame(1, Expense::where('category', 'gas')->count());
        $this->assertCount(1, Storage::disk('local')->allFiles('expenses'));

        $purKey = '55555555-5555-4555-8555-555555555555';
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/purchases'), [
            'idempotency_key' => $purKey,
            'items' => [['ingredient_id' => $this->ice->id, 'qty' => 20]],
            'nominal' => 15000,
            'photo_nota' => UploadedFile::fake()->image('pnota1.jpg'),
            'photo_goods' => UploadedFile::fake()->image('pgoods1.jpg'),
        ])->assertSessionHas('success');
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/purchases'), [
            'idempotency_key' => $purKey,
            'items' => [['ingredient_id' => $this->ice->id, 'qty' => 20]],
            'nominal' => 15000,
            'photo_nota' => UploadedFile::fake()->image('pnota2.jpg'),
            'photo_goods' => UploadedFile::fake()->image('pgoods2.jpg'),
        ])->assertSessionHas('success');

        $this->assertSame(1, Expense::where('category', 'belanja_bahan')->count());
        $this->assertEquals(70.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->ice->id)->value('current_stock'));
        $this->assertCount(3, Storage::disk('local')->allFiles('expenses')); // 1 gas + 2 purchase photos
    }

    public function test_closing_stock_is_unique_per_shift_and_idempotent_with_same_key(): void
    {
        $items = OutletStockScope::ingredients($this->outlet->id)
            ->map(fn ($i) => ['ingredient_id' => $i->id, 'stok_real' => $i->id === $this->milk->id ? 950 : 0])
            ->values()
            ->all();

        $key = '66666666-6666-4666-8666-666666666666';

        $this->actingAs($this->kasir)->post($this->url('/pos/closing-stock'), [
            'idempotency_key' => $key,
            'items' => $items,
        ])->assertSessionHas('success');

        // Replay with same key returns clean success without duplicating
        $this->actingAs($this->kasir)->post($this->url('/pos/closing-stock'), [
            'idempotency_key' => $key,
            'items' => $items,
        ])->assertSessionHas('success');

        // Different key or no key is rejected cleanly
        $this->actingAs($this->kasir)->post($this->url('/pos/closing-stock'), [
            'items' => $items,
        ])->assertSessionHasErrors('items');

        $this->assertSame(1, ClosingStock::count());
        $this->assertSame(1, StockMovement::where('type', 'penyesuaian_closing')->count());

        // DB unique constraint protects even direct inserts
        $this->expectException(QueryException::class);
        ClosingStock::create(['outlet_id' => $this->outlet->id, 'shift_id' => $this->shift->id, 'tanggal' => today(), 'has_kerugian' => false, 'created_at' => now()]);
    }

    public function test_manual_invoice_return_lot_discard_and_rain_toggle_are_idempotent(): void
    {
        $invKey = '77777777-7777-4777-8777-777777777777';
        $invPayload = [
            'idempotency_key' => $invKey,
            'invoice_no' => 'SJ-MAN-01',
            'items' => [['ingredient_id' => $this->ice->id, 'qty_real' => 30]],
            'photos' => [UploadedFile::fake()->image('inv1.jpg')],
        ];
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/delivery-invoices'), $invPayload)->assertSessionHas('success');
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/delivery-invoices'), [
            ...$invPayload,
            'photos' => [UploadedFile::fake()->image('inv2.jpg')],
        ])->assertSessionHas('success');
        $this->assertSame(1, DeliveryInvoice::count());
        $this->assertCount(1, Storage::disk('public')->allFiles('receiving'));

        $retKey = '88888888-8888-4888-8888-888888888888';
        $retPayload = [
            'idempotency_key' => $retKey,
            'type' => 'barang_rusak',
            'items' => [['ingredient_id' => $this->milk->id, 'qty' => 50, 'reason' => 'rusak']],
            'photos' => [UploadedFile::fake()->image('ret1.jpg')],
        ];
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/return-requests'), $retPayload)->assertSessionHas('success');
        $this->actingAs($this->kasir)->post($this->url('/pos/dashboard/return-requests'), [
            ...$retPayload,
            'photos' => [UploadedFile::fake()->image('ret2.jpg')],
        ])->assertSessionHas('success');
        $this->assertSame(1, ReturnRequest::count());
        $this->assertCount(1, Storage::disk('public')->allFiles('returns'));

        $lot = OutletStockLot::firstOrFail();
        $discKey = '99999999-9999-4999-8999-999999999999';
        $this->actingAs($this->kasir)->post($this->url("/pos/dashboard/outlet-lots/{$lot->id}/discard"), [
            'idempotency_key' => $discKey,
            'qty' => 100,
            'reason' => 'rusak',
        ])->assertSessionHas('success');
        $this->actingAs($this->kasir)->post($this->url("/pos/dashboard/outlet-lots/{$lot->id}/discard"), [
            'idempotency_key' => $discKey,
            'qty' => 100,
            'reason' => 'rusak',
        ])->assertSessionHas('success');
        $this->assertEquals(900.0, (float) $lot->fresh()->qty_remaining);
        $this->assertSame(1, StockMovement::where('type', 'buang')->count());

        $rainKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'), ['idempotency_key' => $rainKey])->assertRedirect(route('pos.cuaca'));
        $this->actingAs($this->kasir)->post($this->url('/pos/cuaca/toggle'), ['idempotency_key' => $rainKey])->assertRedirect(route('pos.cuaca'));
        $this->assertSame(1, WeatherLog::count());
        $this->assertSame('hujan', WeatherLog::first()->status);
    }

    public function test_admin_and_warehouse_stock_adjustments_guard_stale_reads_and_replay_with_idempotency_key(): void
    {
        $outletLots = app(OutletLotService::class);
        $key = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

        $m1 = $outletLots->adminUpdateStock($this->outlet, $this->ice, 'add', 40, 'tambahan_pusat', null, $this->admin, null, null, 0.0, $key, 4000);
        $m2 = $outletLots->adminUpdateStock($this->outlet, $this->ice, 'add', 40, 'tambahan_pusat', null, $this->admin, null, null, 0.0, $key, 4000);
        $this->assertSame($m1->id, $m2->id);
        $this->assertEquals(40.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->ice->id)->value('current_stock'));

        // Stale expectedCurrentStock is rejected
        try {
            $outletLots->adminUpdateStock($this->outlet, $this->ice, 'set', 100, 'stock_opname', null, $this->admin, null, null, 0.0);
            $this->fail('Stale expectedCurrentStock must fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah berubah', $e->getMessage());
        }

        WarehouseStock::create(['company_id' => $this->produksi->id, 'ingredient_id' => $this->ice->id, 'current_stock' => 500]);
        $whSvc = app(WarehouseStockService::class);
        $whKey = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

        $w1 = $whSvc->adjust($this->ice, 450, 'stock_opname', null, $this->admin, null, false, 500.0, $whKey);
        $w2 = $whSvc->adjust($this->ice, 450, 'stock_opname', null, $this->admin, null, false, 500.0, $whKey);
        $this->assertSame($w1->id, $w2->id);
        $this->assertEquals(450.0, (float) WarehouseStock::where('ingredient_id', $this->ice->id)->value('current_stock'));
        $this->assertSame(1, WarehouseStockMovement::count());

        try {
            $whSvc->adjust($this->ice, 400, 'stock_opname', null, $this->admin, null, false, 500.0);
            $this->fail('Stale warehouse expectedCurrentStock must fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah berubah', $e->getMessage());
        }
    }

    public function test_auto_order_generator_and_scm_service_transitions_do_not_duplicate_on_repeated_runs(): void
    {
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->ice->id, 'min_qty' => 50, 'par_qty' => 200]);

        $auto = app(AutoOrderGenerator::class);
        $firstRun = $auto->run();
        $secondRun = $auto->run();

        $this->assertCount(1, $firstRun);
        $this->assertCount(0, $secondRun);
        $this->assertSame(1, PurchaseOrder::where('source', 'auto')->count());

        $po = PurchaseOrder::firstOrFail();
        $poSvc = app(PurchaseOrderService::class);
        $poSvc->approve($po, [], $this->admin);
        try {
            $poSvc->approve($po, [], $this->admin);
            $this->fail('Second approve must fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah tidak menunggu', $e->getMessage());
        }

        // Return request double-decide / double-inspect guards
        $retSvc = app(ReturnRequestService::class);
        $damaged = $retSvc->submit($this->outlet, $this->kasir, 'barang_rusak', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 50, 'reason' => 'rusak']], ['returns/a.png']);
        $retSvc->approve($damaged, $this->admin);
        $retSvc->decideDamaged($damaged->fresh(), $this->admin, 'ganti_baru');
        try {
            $retSvc->decideDamaged($damaged->fresh(), $this->admin, 'ganti_baru');
            $this->fail('Second decideDamaged must fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah diputuskan', $e->getMessage());
        }
        $this->assertSame(1, PurchaseOrder::where('source', 'retur')->count());

        // Cash handover double-confirm guard
        $this->shift->update(['status' => 'ditutup', 'closed_at' => now(), 'kas_fisik' => 100000, 'selisih' => 0]);
        $handover = app(CashHandoverService::class)->take($this->outlet, $this->admin, [$this->shift->id], 0);
        app(CashHandoverService::class)->markDeposited($handover);
        app(CashHandoverService::class)->confirmLunas($handover->fresh(), $this->admin, 0);
        try {
            app(CashHandoverService::class)->confirmLunas($handover->fresh(), $this->admin, 0);
            $this->fail('Second confirmLunas must fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('belum di tahap "disetor"', $e->getMessage());
        }
        $this->assertSame('lunas', CashHandover::first()->status);
    }
}
