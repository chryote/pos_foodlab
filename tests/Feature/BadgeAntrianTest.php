<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Order;
use App\Models\Outlet;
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
}
