<?php

namespace Tests\Feature;

use App\Filament\Resources\OutletOfflineIncidents\Pages\ListOutletOfflineIncidents;
use App\Filament\Widgets\OfflineOutletDetectorWidget;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\OutletOfflineIncident;
use App\Models\OutletPosStatus;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Pos\OutletConnectivityService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class OfflineOutletDetectorTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outletOnline;

    private Outlet $outletOffline;

    private User $kasirOnline;

    private User $kasirOffline;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('local');
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outletOnline = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Alpha', 'is_active' => true]);
        $this->outletOffline = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Beta', 'is_active' => true]);

        $this->kasirOnline = User::create(['name' => 'Kasir Alpha', 'username' => 'kasir_a', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasirOnline->id, 'outlet_id' => $this->outletOnline->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outletOnline->id, 'device_token' => 'tok-a', 'provisioned_by' => $this->kasirOnline->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->kasirOffline = User::create(['name' => 'Kasir Beta', 'username' => 'kasir_b', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasirOffline->id, 'outlet_id' => $this->outletOffline->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outletOffline->id, 'device_token' => 'tok-b', 'provisioned_by' => $this->kasirOffline->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->admin = User::create(['name' => 'Admin Pusat', 'username' => 'admin_det', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Shift::create(['outlet_id' => $this->outletOnline->id, 'kasir_id' => $this->kasirOnline->id, 'modal_awal' => 100000, 'opened_at' => now()->subHour(), 'status' => 'berjalan']);
        Shift::create(['outlet_id' => $this->outletOffline->id, 'kasir_id' => $this->kasirOffline->id, 'modal_awal' => 100000, 'opened_at' => now()->subHour(), 'status' => 'berjalan']);

        $cat = ProductCategory::create(['name' => 'Kopi']);
        $this->product = Product::create(['category_id' => $cat->id, 'name' => 'Es Kopi', 'price' => 15000, 'is_active' => true]);
        $milk = Ingredient::create([
            'code' => 'RM-DAI-001', 'name' => 'Susu', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 10, 'transfer_price' => 12,
            'track_expiry' => false, 'outlet_purchasable' => true, 'is_active' => true,
        ]);
        ProductIngredient::create(['product_id' => $this->product->id, 'ingredient_id' => $milk->id, 'qty_per_unit' => 100]);
        IngredientStock::create(['outlet_id' => $this->outletOnline->id, 'ingredient_id' => $milk->id, 'current_stock' => 500]);
        IngredientStock::create(['outlet_id' => $this->outletOffline->id, 'ingredient_id' => $milk->id, 'current_stock' => 50]);
    }

    public function test_pos_requests_record_heartbeat_and_stale_heartbeat_is_detected_as_offline(): void
    {
        $this->actingAs($this->kasirOnline)
            ->withSession(['pos_outlet_id' => $this->outletOnline->id])
            ->withHeaders(['X-Pos-Pending-Count' => '0'])
            ->get('/pos')
            ->assertOk();

        OutletPosStatus::create([
            'outlet_id' => $this->outletOffline->id,
            'kasir_id' => $this->kasirOffline->id,
            'last_seen_at' => now()->subMinutes(4),
            'last_online_at' => now()->subMinutes(4),
            'pending_offline_count' => 0,
            'failed_offline_count' => 0,
        ]);

        $snapshot = app(OutletConnectivityService::class)->snapshot(null, 45);

        $this->assertSame(1, $snapshot['summary']['online_count']);
        $this->assertSame(1, $snapshot['summary']['offline_count']);

        $byId = collect($snapshot['outlets'])->keyBy('outlet_id');
        $this->assertSame('online', $byId[$this->outletOnline->id]['state']);
        $this->assertSame('offline', $byId[$this->outletOffline->id]['state']);
        $this->assertSame('critical', $byId[$this->outletOffline->id]['severity']);
        $this->assertStringContainsString('Heartbeat terhenti', $byId[$this->outletOffline->id]['diagnostics'][0]);
    }

    public function test_back_online_and_sync_outcome_create_structured_incidents_and_reset_pending_count(): void
    {
        $startedAt = now()->subMinutes(3)->toIso8601String();

        $this->actingAs($this->kasirOffline)
            ->withSession(['pos_outlet_id' => $this->outletOffline->id])
            ->postJson('/pos/connectivity', [
                'event' => 'back_online',
                'started_at' => $startedAt,
                'pending_count' => 2,
                'client_info' => ['isAndroidPos' => true, 'swControlled' => true],
            ])
            ->assertOk();

        $this->actingAs($this->kasirOffline)
            ->withSession(['pos_outlet_id' => $this->outletOffline->id])
            ->postJson('/pos/orders/sync', [
                'offline_started_at' => $startedAt,
                'remaining_pending_count' => 0,
                'client_info' => ['isAndroidPos' => true, 'swControlled' => true],
                'orders' => [
                    [
                        'idempotency_key' => '11111111-1111-4111-8111-111111111111',
                        'client_invoice_no' => 'OFF-20261226-02-0001',
                        'local_queue_no' => 1,
                        'created_at' => now()->subMinutes(2)->toIso8601String(),
                        'items' => [['product_id' => $this->product->id, 'qty' => 2]],
                        'payment_method' => 'tunai',
                        'tunai_dibayar' => 30000,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');

        $status = OutletPosStatus::where('outlet_id', $this->outletOffline->id)->firstOrFail();
        $this->assertSame(0, $status->pending_offline_count);
        $this->assertSame(0, $status->failed_offline_count);
        $this->assertNotNull($status->last_synced_at);
        $this->assertTrue((bool) ($status->client_info['isAndroidPos'] ?? false));

        $this->assertSame(2, OutletOfflineIncident::where('outlet_id', $this->outletOffline->id)->count());
        $syncIncident = OutletOfflineIncident::where('outlet_id', $this->outletOffline->id)
            ->where('event_type', 'sync_warning')
            ->firstOrFail();

        $this->assertSame(1, $syncIncident->synced_orders_count);
        $this->assertSame(1, $syncIncident->warnings_count);
        $this->assertGreaterThanOrEqual(170, $syncIncident->duration_seconds);
        $this->assertContains('OFF-20261226-02-0001', $syncIncident->details['invoice_nos']);
    }

    public function test_admin_widget_resource_json_endpoint_and_artisan_command_work(): void
    {
        OutletPosStatus::create([
            'outlet_id' => $this->outletOnline->id,
            'kasir_id' => $this->kasirOnline->id,
            'last_seen_at' => now(),
            'last_online_at' => now(),
            'pending_offline_count' => 0,
            'failed_offline_count' => 0,
        ]);

        OutletPosStatus::create([
            'outlet_id' => $this->outletOffline->id,
            'kasir_id' => $this->kasirOffline->id,
            'last_seen_at' => now()->subMinutes(5),
            'pending_offline_count' => 3,
            'failed_offline_count' => 1,
            'last_error' => 'Menu tidak ditemukan',
        ]);

        OutletOfflineIncident::create([
            'outlet_id' => $this->outletOffline->id,
            'user_id' => $this->kasirOffline->id,
            'event_type' => 'sync_failed',
            'started_at' => now()->subMinutes(10),
            'duration_seconds' => 300,
            'offline_orders_count' => 3,
            'synced_orders_count' => 2,
            'failed_orders_count' => 1,
            'warnings_count' => 0,
            'details' => ['failed_errors' => [['error' => 'Menu tidak ditemukan']]],
            'created_at' => now(),
        ]);

        // Non-management cannot access admin JSON endpoint
        $this->actingAs($this->kasirOnline)->getJson('/admin/offline-detector.json')->assertForbidden();

        // Management gets full structured JSON (clear session so AuthenticateSession doesn't keep kasir's password_hash)
        $this->flushSession();
        $this->actingAs($this->admin)
            ->getJson('/admin/offline-detector.json')
            ->assertOk()
            ->assertJsonPath('summary.total_pending_orders', 3)
            ->assertJsonPath('summary.total_failed_orders', 1)
            ->assertJsonPath('outlets.0.outlet_name', 'Outlet Beta')
            ->assertJsonPath('outlets.0.state', 'pending_sync');

        $this->actingAs($this->admin);
        Livewire::test(OfflineOutletDetectorWidget::class)
            ->assertSee('Detektor Outlet Offline')
            ->assertSee('Outlet Beta')
            ->assertSee('Gagal Sync (1)');

        Livewire::test(ListOutletOfflineIncidents::class)
            ->assertSee('Outlet Beta')
            ->assertSee('Sinkronisasi Gagal Sebagian/Penuh');

        $exitCode = Artisan::call('pos:offline-status', ['--json' => true]);
        $this->assertSame(0, $exitCode);
        $cliPayload = json_decode(Artisan::output(), true);
        $this->assertSame(3, $cliPayload['summary']['total_pending_orders']);
        $this->assertSame('Outlet Beta', $cliPayload['outlets'][0]['outlet_name']);
    }
}
