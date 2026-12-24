<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lencana jumlah antrian di tombol Antrian (layar Transaksi POS): hanya pesanan `diproses`, hari ini, outlet itu.
 */
class BadgeAntrianTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Outlet $other;

    private User $kasir;

    private Shift $shift;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $company->id, 'name' => 'Caturtunggal']);
        $this->other = Outlet::create(['company_id' => $company->id, 'name' => 'Terban']);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => 'tok', 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 300000, 'opened_at' => now(), 'status' => 'berjalan']);
    }

    private function order(Outlet $outlet, string $status, $createdAt = null): Order
    {
        $this->seq++;

        return Order::create([
            'outlet_id' => $outlet->id, 'shift_id' => $this->shift->id, 'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-B-'.$this->seq, 'queue_no' => $this->seq, 'total' => 10000, 'payment_method' => 'tunai',
            'status' => $status, 'created_at' => $createdAt ?? now(),
        ]);
    }

    private function queueCountOnPage(): int
    {
        return $this->actingAs($this->kasir)->get('/pos?device_token=tok')->viewData('page')['props']['queueCount'];
    }

    public function test_counts_only_orders_still_being_made(): void
    {
        $this->order($this->outlet, 'diproses');
        $this->order($this->outlet, 'diproses');
        $this->order($this->outlet, 'diproses');
        $this->order($this->outlet, 'siap');          // menunggu diambil: bukan antrian pembuatan
        $this->order($this->outlet, 'diambil');
        $this->order($this->outlet, 'dibatalkan');

        $this->assertSame(3, Order::activeQueueCount($this->outlet->id));
        $this->assertSame(3, $this->queueCountOnPage());
    }

    public function test_ignores_other_outlets_and_previous_days(): void
    {
        $this->order($this->outlet, 'diproses');
        $this->order($this->other, 'diproses');
        $this->order($this->other, 'diproses');
        $this->order($this->outlet, 'diproses', now()->subDay());   // sisa kemarin: tidak tampil di halaman Antrian juga

        $this->assertSame(1, Order::activeQueueCount($this->outlet->id));
        $this->assertSame(1, $this->queueCountOnPage());
        $this->assertSame(2, Order::activeQueueCount($this->other->id));
    }

    public function test_count_is_zero_when_queue_is_empty_and_drops_when_order_becomes_ready(): void
    {
        $this->assertSame(0, $this->queueCountOnPage());

        $o = $this->order($this->outlet, 'diproses');
        $this->assertSame(1, $this->queueCountOnPage());

        $o->update(['status' => 'siap']);
        $this->assertSame(0, $this->queueCountOnPage());
    }

    public function test_order_with_pending_cancellation_is_still_counted_until_cancelled(): void
    {
        $o = $this->order($this->outlet, 'diproses');
        $this->assertSame(1, Order::activeQueueCount($this->outlet->id));

        $o->update(['status' => 'dibatalkan']);
        $this->assertSame(0, Order::activeQueueCount($this->outlet->id));
    }

    public function test_queue_history_includes_the_saved_receipt_details(): void
    {
        $order = $this->order($this->outlet, 'diambil');
        $category = ProductCategory::create(['name' => 'Kopi']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Kopi Susu', 'price' => 10000]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'qty' => 1, 'price' => 10000]);
        Payment::create([
            'order_id' => $order->id,
            'method' => 'tunai',
            'amount' => 10000,
            'tunai_dibayar' => 12000,
            'kembalian' => 2000,
            'paid_at' => now(),
        ]);

        $props = $this->actingAs($this->kasir)
            ->get('/pos/antrian?device_token=tok')
            ->assertOk()
            ->viewData('page')['props'];

        $receipt = $props['riwayat'][0]['receipt'];

        $this->assertSame('INV-B-1', $receipt['invoiceNo']);
        $this->assertSame('Kasir', $receipt['kasir']);
        $this->assertSame([['name' => 'Kopi Susu', 'qty' => 1, 'price' => 10000.0]], $receipt['items']);
        $this->assertSame(10000.0, $receipt['total']);
        $this->assertSame(12000.0, $receipt['tunaiDibayar']);
        $this->assertSame(2000.0, $receipt['kembalian']);
        $this->assertArrayHasKey('receiptFormat', $props);
        $this->assertContains($props['printerDefault'], ['preview', 'bluetooth', 'usb', 'browser']);
    }
}
