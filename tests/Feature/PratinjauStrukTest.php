<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cara cetak struk bawaan (config/pos.php `printer_default`): 'preview' (tanpa printer) selama masa review, dikirim ke
 * halaman Transaksi sebagai prop `printerDefault`; nilai tak dikenal aman jatuh ke 'preview'.
 */
class PratinjauStrukTest extends TestCase
{
    use RefreshDatabase;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        $company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $outlet = Outlet::create(['company_id' => $company->id, 'name' => 'Caturtunggal', 'address' => 'Jl. Kaliurang No. 1']);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => 'tok', 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
    }

    private function printerDefault(): string
    {
        return $this->actingAs($this->kasir)->get('/pos?device_token=tok')->viewData('page')['props']['printerDefault'];
    }

    public function test_default_is_preview_without_printer(): void
    {
        $this->assertSame('preview', config('pos.printer_default'));
        $this->assertSame('preview', $this->printerDefault());
    }

    public function test_pos_page_provides_outlet_address_for_receipt_printing(): void
    {
        $props = $this->actingAs($this->kasir)->get('/pos?device_token=tok')->viewData('page')['props'];

        $this->assertSame('Jl. Kaliurang No. 1', $props['outlet']['address']);
    }

    public function test_real_printer_modes_can_be_set_for_go_live(): void
    {
        foreach (['bluetooth', 'usb', 'browser'] as $mode) {
            config(['pos.printer_default' => $mode]);
            $this->assertSame($mode, $this->printerDefault());
        }
    }

    public function test_unknown_value_falls_back_to_preview(): void
    {
        config(['pos.printer_default' => 'laser-ajaib']);
        $this->assertSame('preview', $this->printerDefault());
    }
}
