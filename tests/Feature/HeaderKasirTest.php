<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Support\OutletInitials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Header kasir: inisial outlet, dan ringkasan shift (modal awal dsb.) yang dipindah dari header ke Dashboard Kasir.
 */
class HeaderKasirTest extends TestCase
{
    use RefreshDatabase;

    public function test_initials_follow_the_naming_rule_and_stay_unique_for_the_six_outlets(): void
    {
        $this->assertSame('CT', OutletInitials::for('Caturtunggal'));
        $this->assertSame('KS', OutletInitials::for('Kotabaru Selatan'));
        $this->assertSame('?', OutletInitials::for('   '));

        $all = array_map(fn ($n) => OutletInitials::for($n), ['Kotabaru', 'Terban', 'Demangan', 'Caturtunggal', 'Condongcatur', 'Maguwoharjo']);
        $this->assertSame($all, array_unique($all), 'inisial keenam outlet tidak boleh kembar');
    }

    public function test_dashboard_carries_the_shift_summary_and_transaction_page_carries_initials(): void
    {
        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $outlet = Outlet::create(['company_id' => $company->id, 'name' => 'Caturtunggal']);
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => 'tok', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $shift = Shift::create(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 300000, 'opened_at' => now(), 'status' => 'berjalan']);
        foreach ([[1, 'tunai', 'diproses', 20000], [2, 'kupon', 'siap', 15000], [3, 'tunai', 'dibatalkan', 99000]] as [$no, $method, $status, $total]) {
            Order::create(['outlet_id' => $outlet->id, 'shift_id' => $shift->id, 'kasir_id' => $kasir->id, 'invoice_no' => "INV-H-$no", 'queue_no' => $no, 'total' => $total, 'payment_method' => $method, 'status' => $status]);
        }

        $home = $this->actingAs($kasir)->get('/pos?device_token=tok')->viewData('page')['props'];
        $this->assertSame('CT', $home['outlet']['initials']);

        $info = $this->actingAs($kasir)->get('/pos/dashboard?device_token=tok')->viewData('page')['props']['shiftInfo'];
        $this->assertEquals(300000, $info['modalAwal']);
        $this->assertSame(2, $info['jumlahTransaksi'], 'pesanan dibatalkan tidak dihitung');
        $this->assertEquals(20000, $info['totalPenjualan'], 'kupon bukan penjualan');
        $this->assertSame(1, $info['kuponCount']);
    }

    public function test_dashboard_has_no_shift_summary_without_a_running_shift(): void
    {
        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $outlet = Outlet::create(['company_id' => $company->id, 'name' => 'Terban']);
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => 'tok', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->assertNull($this->actingAs($kasir)->get('/pos/dashboard?device_token=tok')->viewData('page')['props']['shiftInfo']);
    }
}
