<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\MenuSchedule;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OfflineOrderSyncTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $kasir;

    private User $admin;

    private Shift $shift;

    private Product $product;

    private Ingredient $milk;

    private string $token = 'tok-offline';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('local');
        Storage::fake('public');

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Offline']);

        $this->kasir = User::create(['name' => 'Kasir Offline', 'username' => 'kasir_off', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->admin = User::create(['name' => 'Admin', 'username' => 'admin_off', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now()->subHours(2), 'status' => 'berjalan']);
        $cat = ProductCategory::create(['name' => 'Kopi']);
        $this->product = Product::create(['category_id' => $cat->id, 'name' => 'Es Kopi', 'price' => 15000, 'is_active' => true]);

        $this->milk = Ingredient::create([
            'code' => 'RM-DAI-001', 'name' => 'Susu', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 10, 'transfer_price' => 12,
            'track_expiry' => true, 'shelf_life_days' => 14, 'outlet_purchasable' => true, 'is_active' => true,
        ]);
        ProductIngredient::create(['product_id' => $this->product->id, 'ingredient_id' => $this->milk->id, 'qty_per_unit' => 100]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 250]);
        OutletStockLot::create([
            'outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id,
            'lot_no' => 'LOT-1', 'source' => 'stok_awal',
            'expiry_date' => now()->addDays(10)->toDateString(),
            'qty_received' => 250, 'qty_remaining' => 250, 'received_at' => now(),
        ]);
    }

    private function url(string $path): string
    {
        return $path.'?device_token='.$this->token;
    }

    public function test_pos_home_provides_offline_snapshot_props(): void
    {
        Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $this->shift->id,
            'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-20261226-01-0004',
            'queue_no' => 4,
            'total' => 15000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);

        $props = $this->actingAs($this->kasir)->get($this->url('/pos'))->viewData('page')['props'];

        $this->assertSame(4, $props['maxQueueNoToday']);
        $this->assertEquals(250.0, $props['ingredientStocks'][$this->milk->id]);
        $this->assertSame([['ingredientId' => $this->milk->id, 'qty' => 100]], array_map(
            fn (array $line): array => ['ingredientId' => $line['ingredientId'], 'qty' => (int) $line['qty']],
            $props['recipes'][$this->product->id]
        ));
    }

    public function test_sync_records_offline_tunai_and_qris_orders_preserving_timestamp_and_client_invoice(): void
    {
        $t1 = now()->subMinutes(20)->toIso8601String();
        $t2 = now()->subMinutes(10)->toIso8601String();

        $response = $this->actingAs($this->kasir)->postJson($this->url('/pos/orders/sync'), [
            'orders' => [
                [
                    'idempotency_key' => '11111111-1111-4111-8111-111111111111',
                    'client_invoice_no' => 'OFF-20261226-01-0001',
                    'local_queue_no' => 1,
                    'created_at' => $t1,
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'tunai',
                    'tunai_dibayar' => 20000,
                ],
                [
                    'idempotency_key' => '22222222-2222-4222-8222-222222222222',
                    'client_invoice_no' => 'OFF-20261226-01-0002',
                    'local_queue_no' => 2,
                    'created_at' => $t2,
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'qris',
                    'payment_detail' => 'QRIS lain-lain',
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.receipt.invoiceNo', 'OFF-20261226-01-0001')
            ->assertJsonPath('results.0.receipt.kembalian', 5000)
            ->assertJsonPath('results.1.status', 'synced')
            ->assertJsonPath('results.1.receipt.invoiceNo', 'OFF-20261226-01-0002')
            ->assertJsonPath('results.1.receipt.paymentDetail', 'QRIS lain-lain')
            ->assertJsonPath('maxQueueNoToday', 2);

        $this->assertSame(2, Order::count());
        $this->assertSame(2, Payment::count());
        $this->assertEquals(50.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->value('current_stock'));
    }

    public function test_sync_allows_negative_stock_and_logs_warning_when_stock_ran_out_offline(): void
    {
        config(['pos.out_of_stock_mode' => 'block']);

        // 4 cups require 400 milk, but only 250 is available -> should still record and go to -150 with warning
        $response = $this->actingAs($this->kasir)->postJson($this->url('/pos/orders/sync'), [
            'orders' => [
                [
                    'idempotency_key' => '33333333-3333-4333-8333-333333333333',
                    'client_invoice_no' => 'OFF-20261226-01-0001',
                    'local_queue_no' => 1,
                    'created_at' => now()->subMinutes(5)->toIso8601String(),
                    'items' => [['product_id' => $this->product->id, 'qty' => 4]],
                    'payment_method' => 'tunai',
                    'tunai_dibayar' => 60000,
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'synced');

        $warnings = $response->json('results.0.warnings');
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('Stok bahan tidak cukup', $warnings[0]);

        $this->assertSame(1, Order::count());
        $this->assertEquals(-150.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->value('current_stock'));
        $this->assertTrue(ActivityLog::where('action', 'pos.offline_sync_warning')->exists());
    }

    public function test_sync_redeems_valid_coupon_and_still_records_order_with_warning_for_invalid_coupon(): void
    {
        $validCoupon = Coupon::create([
            'code' => 'OFFVAL12',
            'status' => 'aktif',
            'usage_limit' => 1,
            'used_count' => 0,
            'expires_on' => now()->addDays(5)->toDateString(),
            'created_by' => $this->admin->id,
        ]);

        $response = $this->actingAs($this->kasir)->postJson($this->url('/pos/orders/sync'), [
            'orders' => [
                [
                    'idempotency_key' => '44444444-4444-4444-8444-444444444444',
                    'client_invoice_no' => 'OFF-20261226-01-0001',
                    'local_queue_no' => 1,
                    'created_at' => now()->subMinutes(15)->toIso8601String(),
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'kupon',
                    'coupon_code' => 'KPN-OFFV-AL12',
                ],
                [
                    'idempotency_key' => '55555555-5555-4555-8555-555555555555',
                    'client_invoice_no' => 'OFF-20261226-01-0002',
                    'local_queue_no' => 2,
                    'created_at' => now()->subMinutes(5)->toIso8601String(),
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'kupon',
                    'coupon_code' => 'KPN-TIDAK-ADA',
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.warnings', [])
            ->assertJsonPath('results.1.status', 'synced');

        $this->assertSame('terpakai', $validCoupon->fresh()->status);
        $this->assertSame(1, $validCoupon->fresh()->used_count);

        $invalidWarnings = $response->json('results.1.warnings');
        $this->assertNotEmpty($invalidWarnings);
        $this->assertStringContainsString('gagal divalidasi', $invalidWarnings[0]);

        $secondOrder = Order::where('invoice_no', 'OFF-20261226-01-0002')->firstOrFail();
        $this->assertNull($secondOrder->coupon_id);
        $this->assertStringContainsString('Kupon offline bermasalah', (string) $secondOrder->payment->detail);
    }

    public function test_sync_records_out_of_schedule_and_inactive_product_with_warnings(): void
    {
        // Window is far away from now so product is out of schedule
        $outsideHour = now()->timezone('Asia/Jakarta')->addHours(4)->format('H:i');
        $untilHour = now()->timezone('Asia/Jakarta')->addHours(5)->format('H:i');

        MenuSchedule::create([
            'product_id' => $this->product->id,
            'available_from' => $outsideHour,
            'available_until' => $untilHour,
            'days_of_week' => [],
            'is_active' => true,
        ]);

        $this->product->update(['is_active' => false]);

        $response = $this->actingAs($this->kasir)->postJson($this->url('/pos/orders/sync'), [
            'orders' => [
                [
                    'idempotency_key' => '66666666-6666-4666-8666-666666666666',
                    'client_invoice_no' => 'OFF-20261226-01-0001',
                    'local_queue_no' => 1,
                    'created_at' => now()->subMinute()->toIso8601String(),
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'tunai',
                    'tunai_dibayar' => 15000,
                ],
            ],
        ]);

        $response->assertOk()->assertJsonPath('results.0.status', 'synced');
        $warnings = implode(' ', $response->json('results.0.warnings'));
        $this->assertStringContainsString('nonaktif', $warnings);
        $this->assertStringContainsString('Jam Tersedia', $warnings);
        $this->assertSame(1, Order::count());
    }

    public function test_sync_deduplicates_online_order_whose_response_dropped_and_avoids_invoice_collision(): void
    {
        $key = '77777777-7777-4777-8777-777777777777';

        // Simulate online order that succeeded on server while client thought it timed out
        $this->actingAs($this->kasir)->post($this->url('/pos/orders'), [
            'idempotency_key' => $key,
            'items' => [['product_id' => $this->product->id, 'qty' => 1]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 20000,
        ])->assertRedirect(route('pos.home'));

        $existingInvoice = Order::firstOrFail()->invoice_no;

        // Sync sends the same idempotency_key plus a second order whose client_invoice_no happens to collide
        $response = $this->actingAs($this->kasir)->postJson($this->url('/pos/orders/sync'), [
            'orders' => [
                [
                    'idempotency_key' => $key,
                    'client_invoice_no' => 'OFF-20261226-01-0001',
                    'local_queue_no' => 1,
                    'created_at' => now()->toIso8601String(),
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'tunai',
                    'tunai_dibayar' => 20000,
                ],
                [
                    'idempotency_key' => '88888888-8888-4888-8888-888888888888',
                    'client_invoice_no' => $existingInvoice,
                    'local_queue_no' => 2,
                    'created_at' => now()->toIso8601String(),
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'tunai',
                    'tunai_dibayar' => 15000,
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'duplicate')
            ->assertJsonPath('results.0.receipt.invoiceNo', $existingInvoice)
            ->assertJsonPath('results.1.status', 'synced');

        $this->assertNotSame($existingInvoice, $response->json('results.1.receipt.invoiceNo'));
        $this->assertSame(2, Order::count());
        $this->assertEquals(50.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->value('current_stock'));
    }

    public function test_sync_handles_missing_product_cleanly_without_aborting_other_orders_in_batch(): void
    {
        $response = $this->actingAs($this->kasir)->postJson($this->url('/pos/orders/sync'), [
            'orders' => [
                [
                    'idempotency_key' => '99999999-9999-4999-8999-999999999991',
                    'client_invoice_no' => 'OFF-20261226-01-0001',
                    'local_queue_no' => 1,
                    'created_at' => now()->toIso8601String(),
                    'items' => [['product_id' => 999999, 'qty' => 1]],
                    'payment_method' => 'tunai',
                    'tunai_dibayar' => 15000,
                ],
                [
                    'idempotency_key' => '99999999-9999-4999-8999-999999999992',
                    'client_invoice_no' => 'OFF-20261226-01-0002',
                    'local_queue_no' => 2,
                    'created_at' => now()->toIso8601String(),
                    'items' => [['product_id' => $this->product->id, 'qty' => 1]],
                    'payment_method' => 'tunai',
                    'tunai_dibayar' => 15000,
                ],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.1.status', 'synced');

        $this->assertSame(1, Order::count());
    }
}
