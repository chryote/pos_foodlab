<?php

namespace Tests\Feature;

use App\Filament\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Resources\CashHandovers\Pages\ListCashHandovers;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Resources\ReturnRequests\Pages\ListReturnRequests;
use App\Filament\Resources\ReturnRequests\ReturnRequestResource;
use App\Filament\Widgets\AdminWorkListWidget;
use App\Filament\Widgets\QuickActionsWidget;
use App\Filament\Widgets\RegionApprovalWidget;
use App\Filament\Widgets\RegionWorkListWidget;
use App\Models\CashHandover;
use App\Models\ClosingStock;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Dsh\TaskInboxService;
use App\Services\Sdm\UserAdministrationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DeprecateSpvRegionalTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $kasir;

    private User $admin;

    private User $spvLegacy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru', 'modal_awal' => 100000]);

        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret', 'is_active' => true]);
        $this->admin = User::create(['name' => 'Admin Pusat', 'username' => 'admin', 'password' => 'secret', 'is_active' => true]);
        $this->spvLegacy = User::create(['name' => 'SPV Legacy', 'username' => 'spv.legacy', 'password' => 'Rahasia#123', 'is_active' => true]);

        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->spvLegacy->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => true]);

        DB::table('user_company_roles')->insert([
            ['user_id' => $this->admin->id, 'company_id' => $this->holding->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->spvLegacy->id, 'company_id' => $this->penjualan->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function test_closing_shift_sends_setoran_straight_to_admin_dashboard_for_confirmation(): void
    {
        $shift = Shift::create([
            'outlet_id' => $this->outlet->id,
            'kasir_id' => $this->kasir->id,
            'modal_awal' => 100000,
            'opened_at' => now()->subHours(4),
            'status' => 'berjalan',
        ]);

        Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-DEP-1',
            'queue_no' => 1,
            'total' => 240000,
            'payment_method' => 'tunai',
            'status' => 'diambil',
        ]);

        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post(route('pos.tutup-shift.store'), [
                'kas_fisik' => 340000,
                'modal_berikutnya' => 100000,
            ])
            ->assertSessionHasNoErrors();

        $handover = CashHandover::firstOrFail();
        $this->assertNull($handover->spv_id);
        $this->assertSame('disetor', $handover->status);
        $this->assertEquals(240000, (float) $handover->total_kas_fisik);
        $this->assertEquals(240000, (float) $handover->expected_amount);
        $this->assertTrue($handover->shifts()->whereKey($shift->id)->exists());

        $this->actingAs($this->admin);

        $this->assertSame('1', CashHandoverResource::getNavigationBadge());
        $workItems = Livewire::test(AdminWorkListWidget::class)->instance()->getItems();
        $this->assertNotNull($workItems->firstWhere('key', 'handover_confirm'));
        $this->assertNull($workItems->firstWhere('key', 'outlet_tanpa_spv'));

        Livewire::test(ListCashHandovers::class)
            ->assertCanSeeTableRecords([$handover])
            ->callTableAction('confirmLunas', $handover, data: [
                'received' => 240000,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('lunas', $handover->fresh()->status);
        $this->assertSame($this->admin->id, $handover->fresh()->confirmed_by);
    }

    public function test_admin_pusat_receives_and_approves_purchase_orders_and_returns(): void
    {
        $ingredient = Ingredient::create(['code' => 'ING-DEP', 'name' => 'Gula Aren', 'unit' => 'gram', 'is_active' => true]);

        $po = PurchaseOrder::create([
            'po_no' => 'PO-DEP-001',
            'outlet_id' => $this->outlet->id,
            'source' => 'auto',
            'status' => 'menunggu_approval_spv',
        ]);
        $po->items()->create([
            'ingredient_id' => $ingredient->id,
            'qty_diminta' => 500,
            'unit_price' => 100,
        ]);

        $return = ReturnRequest::create([
            'outlet_id' => $this->outlet->id,
            'type' => 'kelebihan_stok',
            'status' => 'diajukan',
            'requested_by' => $this->kasir->id,
        ]);
        $return->items()->create([
            'ingredient_id' => $ingredient->id,
            'qty' => 100,
        ]);

        $this->actingAs($this->admin);

        $this->assertTrue(PurchaseOrderResource::canViewAny());
        $this->assertTrue(PurchaseOrderResource::shouldRegisterNavigation());
        $this->assertTrue(ReturnRequestResource::canViewAny());
        $this->assertTrue(ReturnRequestResource::shouldRegisterNavigation());
        $this->assertSame('1', PurchaseOrderResource::getNavigationBadge());
        $this->assertSame('1', ReturnRequestResource::getNavigationBadge());

        $inbox = app(TaskInboxService::class)->forUser($this->admin);
        $this->assertNotNull(collect($inbox['tasks'])->firstWhere('key', 'po_approval'));
        $this->assertNotNull(collect($inbox['tasks'])->firstWhere('key', 'return_approval'));

        $actions = collect(Livewire::test(QuickActionsWidget::class)->instance()->getActions())->pluck('label');
        $this->assertTrue($actions->contains('Setoran Kas'));
        $this->assertTrue($actions->contains('Order Bahan'));
        $this->assertTrue($actions->contains('Retur'));

        Livewire::test(ListPurchaseOrders::class)
            ->assertCanSeeTableRecords([$po])
            ->callTableAction('approve', $po, data: [
                'items' => [['id' => $po->items()->first()->id, 'qty_disetujui' => 500]],
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('disetujui_spv', $po->fresh()->status);
        $this->assertSame($this->admin->id, $po->fresh()->approved_by);

        Livewire::test(ListReturnRequests::class)
            ->assertCanSeeTableRecords([$return])
            ->callTableAction('approveByRegional', $return)
            ->assertHasNoTableActionErrors();

        $this->assertSame('disetujui_spv', $return->fresh()->status);
        $this->assertSame($this->admin->id, $return->fresh()->approved_by);
    }

    public function test_spv_regional_login_panel_widgets_and_assignment_are_disabled(): void
    {
        $this->post('/pos/login/credential', [
            'username' => 'spv.legacy',
            'password' => 'Rahasia#123',
        ])->assertSessionHasErrors('password');
        $this->assertNull(session('pos_login.role'));

        $this->post('/staff/login/credential', [
            'username' => 'spv.legacy',
            'password' => 'Rahasia#123',
        ])->assertSessionHasErrors('password');
        $this->assertGuest();

        $this->get('/pos/spv')->assertNotFound();
        $this->post('/pos/spv/credential', ['username' => 'spv.legacy', 'password' => 'Rahasia#123'])->assertNotFound();

        $this->actingAs($this->spvLegacy);
        $this->assertFalse(RegionApprovalWidget::canView());
        $this->assertFalse(RegionWorkListWidget::canView());
        $this->assertFalse(PurchaseOrderResource::canViewAny());
        $this->assertFalse(ReturnRequestResource::canViewAny());

        $this->assertArrayNotHasKey('spv_regional', UserAdministrationService::COMPANY_ROLES);
        $this->assertArrayNotHasKey('spv_regional', UserAdministrationService::OUTLET_ROLES);

        $this->expectException(RuntimeException::class);
        app(UserAdministrationService::class)->create([
            'name' => 'New SPV',
            'username' => 'new.spv',
            'company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]],
            'outlet_roles' => [],
        ], $this->admin);
    }
}
