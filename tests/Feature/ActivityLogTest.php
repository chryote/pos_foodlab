<?php

namespace Tests\Feature;

use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\WarehouseStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Log aktivitas (audit trail): tercatat dari Service, read-only, hanya dilihat manajemen. */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
    }

    private function user(string $role): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $this->produksi->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    public function test_approving_a_po_records_who_did_what(): void
    {
        $outlet = Outlet::create(['company_id' => $this->produksi->id, 'name' => 'A']);
        $spv = $this->user('spv_regional');
        $po = PurchaseOrder::create(['outlet_id' => $outlet->id, 'po_no' => 'PO-1', 'status' => 'menunggu_approval_spv', 'source' => 'manual']);

        $ingredient = \App\Models\Ingredient::create(['code' => 'RM-T-1', 'name' => 'Bahan uji', 'unit' => 'pcs']);
        $po->items()->create(['ingredient_id' => $ingredient->id, 'qty_diminta' => 10]);   // PO kosong tidak bisa disetujui

        app(PurchaseOrderService::class)->approve($po->load('items'), [], $spv);

        $log = ActivityLog::where('action', 'po.approved')->firstOrFail();
        $this->assertSame($spv->id, $log->user_id);
        $this->assertStringContainsString('PO-1', $log->description);
        $this->assertSame($po->id, $log->subject_id);
        $this->assertSame('po', $log->group);
    }

    public function test_failed_business_action_leaves_no_log(): void
    {
        $outlet = Outlet::create(['company_id' => $this->produksi->id, 'name' => 'A']);
        $po = PurchaseOrder::create(['outlet_id' => $outlet->id, 'po_no' => 'PO-1', 'status' => 'disetujui_spv', 'source' => 'manual']);

        try {
            app(PurchaseOrderService::class)->approve($po->load('items'), [], $this->user('spv_regional'));
        } catch (\RuntimeException) {
        }

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_stock_adjustment_is_logged_with_before_after_properties(): void
    {
        $ing = Ingredient::create(['name' => 'Kopi', 'unit' => 'gram']);
        DB::table('warehouse_stocks')->insert(['company_id' => $this->produksi->id, 'ingredient_id' => $ing->id, 'current_stock' => 1000]);

        app(WarehouseStockService::class)->adjust($ing, 900, 'rusak_susut', 'Tumpah', $this->user('spv_produksi'));

        $log = ActivityLog::where('action', 'stock.adjusted')->firstOrFail();
        $this->assertSame(-100.0, (float) $log->properties['selisih']);
        $this->assertSame(900.0, (float) $log->properties['stok_fisik']);
        $this->assertStringContainsString('Kopi', $log->description);
    }

    public function test_logger_never_breaks_the_business_action_when_writing_fails(): void
    {
        // Pelaku tidak ada di DB → foreign key gagal; pencatatan harus menelan error, bukan melempar.
        $ghost = new User(['name' => 'x']);
        $ghost->id = 999999;

        ActivityLogger::log('test.action', 'Uji', null, [], $ghost);

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertTrue(true);
    }

    public function test_logger_without_login_records_null_actor(): void
    {
        ActivityLogger::log('auth.failed', 'Percobaan login gagal');

        $this->assertNull(ActivityLog::first()->user_id);
    }

    public function test_only_management_can_view_the_log_and_nobody_can_modify_it(): void
    {
        foreach (['admin_pusat', 'manajer_holding', 'owner'] as $role) {
            $this->actingAs($this->user($role));
            $this->assertTrue(ActivityLogResource::canViewAny(), $role);
        }

        foreach (['spv_produksi', 'spv_packing', 'spv_pengiriman', 'spv_regional'] as $role) {
            $this->actingAs($this->user($role));
            $this->assertFalse(ActivityLogResource::canViewAny(), $role);
        }

        $this->actingAs($this->user('admin_pusat'));
        ActivityLogger::log('test.action', 'x');
        $log = ActivityLog::first();
        $this->assertFalse(ActivityLogResource::canCreate());
        $this->assertFalse(ActivityLogResource::canEdit($log));
        $this->assertFalse(ActivityLogResource::canDelete($log));
    }
}
