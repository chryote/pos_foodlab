<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layar TV antrian (publik): outlet ditentukan lewat ?outlet=ID, cookie perangkat, atau halaman pilih outlet —
 * tidak boleh diam-diam menampilkan outlet pertama (antrian outlet lain tampak "tidak ter-update").
 */
class TvBoardTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $a;

    private Outlet $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->a = Outlet::create(['company_id' => $company->id, 'name' => 'Kotabaru']);
        $this->b = Outlet::create(['company_id' => $company->id, 'name' => 'Terban']);
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        DeviceProvisioning::create(['outlet_id' => $this->b->id, 'device_token' => 'tok-b', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        foreach ([[$this->a, 1, 'diproses'], [$this->b, 7, 'diproses'], [$this->b, 8, 'siap'], [$this->b, 9, 'diambil']] as [$outlet, $no, $status]) {
            $shift = Shift::firstOrCreate(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'status' => 'berjalan'], ['modal_awal' => 1, 'opened_at' => now()]);
            Order::create(['outlet_id' => $outlet->id, 'shift_id' => $shift->id, 'kasir_id' => $kasir->id, 'invoice_no' => "INV-$outlet->id-$no", 'queue_no' => $no, 'total' => 10000, 'payment_method' => 'tunai', 'status' => $status, 'created_at' => now()]);
        }
    }

    private function props($response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    public function test_outlet_query_shows_only_that_outlets_live_queue(): void
    {
        $props = $this->props($this->get('/pos/tv-board?outlet='.$this->b->id));

        $this->assertSame('Terban', $props['outlet']['name']);
        $this->assertSame([7], collect($props['diproses'])->pluck('queueNo')->all());
        $this->assertSame([8], collect($props['siap'])->pluck('queueNo')->all());   // yang sudah diambil tidak tampil
        $this->assertArrayHasKey('items', $props['siap'][0], 'ringkasan menu ikut tampil di layar TV');

        $this->assertSame([1], collect($this->props($this->get('/pos/tv-board?outlet='.$this->a->id))['diproses'])->pluck('queueNo')->all());
    }

    public function test_without_outlet_or_device_the_board_asks_which_outlet_instead_of_showing_the_first_one(): void
    {
        $props = $this->props($this->get('/pos/tv-board'));

        $this->assertNull($props['outlet']);
        $this->assertSame(['Kotabaru', 'Terban'], collect($props['outlets'])->pluck('name')->all());
        $this->assertSame([], $props['diproses']);
    }

    public function test_an_active_pos_session_opens_its_own_outlet(): void
    {
        $props = $this->props($this->withSession(['pos_outlet_id' => $this->b->id])->get('/pos/tv-board'));

        $this->assertSame('Terban', $props['outlet']['name']);
        $this->assertSame([7], collect($props['diproses'])->pluck('queueNo')->all());
    }
}
