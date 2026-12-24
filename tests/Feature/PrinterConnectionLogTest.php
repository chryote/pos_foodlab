<?php

namespace Tests\Feature;

use App\Filament\Resources\PrinterConnectionLogs\PrinterConnectionLogResource;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\PrinterConnectionLog;
use App\Models\User;
use App\Models\UserOutletRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PrinterConnectionLogTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Outlet $outlet;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->company = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->company->id, 'name' => 'Caturtunggal']);
        $this->kasir = User::create(['name' => 'Kasir Uji', 'username' => 'kasir_printer', 'password' => 'secret']);
        UserOutletRole::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'role' => 'kasir',
            'is_active' => true,
        ]);
    }

    private function companyUser(string $role): User
    {
        $user = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_guest_cannot_post_printer_connection_log(): void
    {
        $this->postJson(route('pos.printer-logs.store'), [
            'mode' => 'bluetooth',
            'operation' => 'test_print',
            'error_message' => 'GATT disconnected',
        ])->assertStatus(302);
    }

    public function test_authenticated_kasir_stores_printer_diagnostics_with_handshake_and_device_metrics(): void
    {
        Log::shouldReceive('channel')
            ->once()
            ->with('printer')
            ->andReturnSelf();
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'Printer connection/print failed'
                    && $context['mode'] === 'bluetooth'
                    && $context['operation'] === 'test_print'
                    && $context['printer_name'] === 'RPP02N'
                    && $context['bytes_sent'] === 40
                    && $context['bytes_total'] === 420;
            });

        $response = $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->postJson(route('pos.printer-logs.store'), [
                'mode' => 'bluetooth',
                'operation' => 'test_print',
                'printer_name' => 'RPP02N',
                'error_name' => 'Error',
                'error_message' => 'Koneksi Bluetooth ke printer terputus (GATT disconnected).',
                'duration_ms' => 1840,
                'bytes_total' => 420,
                'bytes_sent' => 40,
                'device_info' => [
                    'userAgent' => 'Mozilla/5.0 (Linux; Android 14; SM-X200) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                    'platform' => 'Android',
                    'isSecureContext' => true,
                    'bluetoothSupported' => true,
                    'bluetoothPermission' => 'granted',
                ],
                'handshake' => [
                    ['tMs' => 2, 'step' => 'gatt_connect', 'status' => 'start', 'detail' => ['attempt' => 1]],
                    ['tMs' => 410, 'step' => 'gatt_connect', 'status' => 'ok', 'detail' => ['attempt' => 1]],
                    ['tMs' => 580, 'step' => 'characteristic_selected', 'status' => 'ok', 'detail' => ['charUuid' => '00002af1-0000-1000-8000-00805f9b34fb']],
                    ['tMs' => 1835, 'step' => 'write_error', 'status' => 'error', 'detail' => ['bytesSent' => 40]],
                ],
                'metrics' => [
                    'connectAttempts' => 1,
                    'writeAttempts' => 1,
                    'chunkSize' => 20,
                    'chunksSent' => 2,
                    'rawErrorName' => 'NetworkError',
                    'rawErrorMessage' => 'GATT Server is disconnected.',
                ],
            ]);

        $response->assertCreated()->assertJson(['ok' => true]);

        $log = PrinterConnectionLog::firstOrFail();
        $this->assertSame($this->outlet->id, $log->outlet_id);
        $this->assertSame($this->kasir->id, $log->user_id);
        $this->assertSame('bluetooth', $log->mode);
        $this->assertSame('test_print', $log->operation);
        $this->assertSame('RPP02N', $log->printer_name);
        $this->assertSame('Android 14 (SM-X200) · Chrome 131.0.0.0', $log->device_label);
        $this->assertSame(1840, $log->duration_ms);
        $this->assertSame(420, $log->bytes_total);
        $this->assertSame(40, $log->bytes_sent);
        $this->assertCount(4, $log->handshake);
        $this->assertSame('NetworkError', $log->metrics['rawErrorName']);

        $activity = ActivityLog::where('action', 'pos.printer_failed')->firstOrFail();
        $this->assertSame($log->id, $activity->properties['printer_log_id']);
        $this->assertStringContainsString('Uji Cetak', $activity->description);
        $this->assertStringContainsString('RPP02N', $activity->description);
    }

    public function test_printer_log_validates_payload(): void
    {
        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->postJson(route('pos.printer-logs.store'), [
                'mode' => 'wifi',
                'operation' => 'unknown',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mode', 'operation', 'error_message']);
    }

    public function test_printer_connection_log_resource_is_read_only_and_scoped_to_management(): void
    {
        $this->assertSame('Sistem', PrinterConnectionLogResource::getNavigationGroup());

        foreach (['admin_pusat', 'manajer_holding', 'owner'] as $role) {
            $this->actingAs($this->companyUser($role));
            $this->assertTrue(PrinterConnectionLogResource::canViewAny(), $role);
        }

        foreach (['spv_produksi', 'spv_packing', 'spv_pengiriman', 'spv_regional'] as $role) {
            $this->actingAs($this->companyUser($role));
            $this->assertFalse(PrinterConnectionLogResource::canViewAny(), $role);
        }

        $this->actingAs($this->companyUser('admin_pusat'));
        $record = PrinterConnectionLog::create([
            'mode' => 'bluetooth',
            'operation' => 'pair',
            'error_message' => 'GATT disconnected',
            'created_at' => now(),
        ]);

        $this->assertFalse(PrinterConnectionLogResource::canCreate());
        $this->assertFalse(PrinterConnectionLogResource::canEdit($record));
        $this->assertFalse(PrinterConnectionLogResource::canDelete($record));
    }
}
