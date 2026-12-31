<?php

namespace Tests\Feature;

use App\Filament\Pages\OutletStockAdjustment;
use App\Filament\Pages\PantauStok;
use App\Filament\Resources\StockCorrectionRequests\Pages\ListStockCorrectionRequests;
use App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource;
use App\Filament\Widgets\AdminWorkListWidget;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\StockCorrectionRequest;
use App\Models\StockThreshold;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Dsh\TaskInboxService;
use App\Services\Pos\StockCorrectionService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class StockCorrectionApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $holdingUser;

    private User $owner;

    private User $spvProduksi;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding', 'is_active' => true]);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan', 'is_active' => true]);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Pusat', 'is_active' => true]);

        $this->admin = $this->companyUser('admin.kor', 'admin_pusat', $this->holding);
        $this->holdingUser = $this->companyUser('holding.kor', 'manajer_holding', $this->holding);
        $this->owner = $this->companyUser('owner.kor', 'owner', $this->holding);

        $produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi', 'is_active' => true]);
        $this->spvProduksi = $this->companyUser('spv.kor', 'spv_produksi', $produksi);

        $this->kasir = User::create(['name' => 'Kasir Kor', 'username' => 'kasir.kor', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
    }

    private function companyUser(string $username, string $role, Company $company): User
    {
        $user = User::create(['name' => ucfirst($username), 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_admin_stock_correction_waits_for_holding_approval_before_affecting_system_and_pos(): void
    {
        $category = ProductCategory::create(['name' => 'Kopi']);
        $latte = Product::create(['category_id' => $category->id, 'name' => 'Latte', 'price' => 25000, 'is_active' => true]);
        $milk = Ingredient::create([
            'code' => 'RM-KOR-001',
            'name' => 'Susu Segar',
            'category' => 'Bahan baku',
            'unit' => 'ml',
            'cost_per_unit' => 20,
            'track_expiry' => true,
            'is_active' => true,
        ]);
        ProductIngredient::create(['product_id' => $latte->id, 'ingredient_id' => $milk->id, 'qty_per_unit' => 150]);

        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $milk->id, 'current_stock' => 500]);
        OutletStockLot::create([
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $milk->id,
            'lot_no' => 'LOT-AWAL',
            'source' => 'stok_awal',
            'expiry_date' => now()->addDays(15)->toDateString(),
            'qty_received' => 500,
            'qty_remaining' => 500,
            'received_at' => now()->subDay(),
        ]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $milk->id, 'min_qty' => 100, 'par_qty' => 1000]);
        Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        // Admin submits a physical stock correction down to 100 ml
        $this->actingAs($this->admin);
        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outlet->id)
            ->set('stockFormData.mode', 'set')
            ->set('stockFormData.reason', 'stock_opname')
            ->set('stockFormData.note', 'Opname pagi')
            ->set("rows.{$milk->id}.qty", '100')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(PantauStok::getUrl());

        // Double check: system stock, lots, and stock_movements are UNCHANGED before approval
        $this->assertEquals(500.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->value('current_stock'));
        $this->assertEquals(500.0, (float) OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->sum('qty_remaining'));
        $this->assertDatabaseCount('stock_movements', 0);

        $request = StockCorrectionRequest::with('items')->firstOrFail();
        $this->assertSame('menunggu', $request->status);
        $this->assertSame($this->admin->id, $request->requested_by);
        $this->assertCount(1, $request->items);
        $this->assertEquals(500.0, (float) $request->items[0]->expected_current_stock);
        $this->assertEquals(100.0, (float) $request->items[0]->counted_qty);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.stock_correction_requested', 'user_id' => $this->admin->id]);

        // TaskInbox & AdminWorkListWidget surface the pending request to Holding, not Admin Pusat
        $holdingInbox = app(TaskInboxService::class)->forUser($this->holdingUser);
        $this->assertContains('stock_correction_approval', array_column($holdingInbox['tasks'], 'key'));
        $adminInbox = app(TaskInboxService::class)->forUser($this->admin);
        $this->assertNotContains('stock_correction_approval', array_column($adminInbox['tasks'], 'key'));

        $this->actingAs($this->holdingUser);
        $workItems = Livewire::test(AdminWorkListWidget::class)->instance()->getItems();
        $this->assertTrue($workItems->contains('key', 'stock_correction_approval'));

        // POS still sees 500 ml (not 100 ml): selling 2 lattes (300 ml) succeeds before approval
        config(['pos.out_of_stock_mode' => 'block']);
        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post('/pos/orders', [
                'items' => [['product_id' => $latte->id, 'qty' => 2]],
                'payment_method' => 'tunai',
                'tunai_dibayar' => 60000,
            ])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasNoErrors();

        $this->assertEquals(200.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->value('current_stock'));

        // Holding approves via Filament table action (even though live stock drifted from 500 -> 200 due to POS sale)
        $this->actingAs($this->holdingUser);
        Livewire::test(ListStockCorrectionRequests::class)
            ->assertCanSeeTableRecords([$request])
            ->callAction(TestAction::make('approve')->table($request), data: [
                'review_note' => 'Disetujui sesuai berita acara opname',
            ])
            ->assertHasNoActionErrors();

        // Now stock correction takes effect system-wide: live stock is set to counted_qty (100 ml, delta -100)
        $request->refresh();
        $this->assertSame('disetujui', $request->status);
        $this->assertSame($this->holdingUser->id, $request->reviewed_by);
        $this->assertNotNull($request->reviewed_at);
        $this->assertSame('Disetujui sesuai berita acara opname', $request->review_note);

        $this->assertEquals(100.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->value('current_stock'));
        $this->assertEquals(100.0, (float) OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->sum('qty_remaining'));
        $this->assertDatabaseHas('stock_movements', [
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $milk->id,
            'type' => 'penyesuaian_admin',
            'qty' => -100,
            'ref_type' => 'admin_adjustment',
            'ref_id' => $this->admin->id,
        ]);
        $this->assertEquals(-100.0, (float) $request->items()->first()->applied_delta);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.stock_correction_approved', 'user_id' => $this->holdingUser->id]);

        // POS now sees only 100 ml, so selling 1 latte (150 ml) is blocked
        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post('/pos/orders', [
                'items' => [['product_id' => $latte->id, 'qty' => 1]],
                'payment_method' => 'tunai',
                'tunai_dibayar' => 30000,
            ])
            ->assertSessionHasErrors('items');
    }

    public function test_rejected_stock_correction_never_affects_stock_and_requires_reason(): void
    {
        $sugar = Ingredient::create([
            'code' => 'RM-KOR-002',
            'name' => 'Gula Aren',
            'category' => 'Bahan baku',
            'unit' => 'ml',
            'cost_per_unit' => 15,
            'is_active' => true,
        ]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $sugar->id, 'current_stock' => 400]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $sugar->id, 'min_qty' => 50, 'par_qty' => 500]);

        $this->actingAs($this->admin);
        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outlet->id)
            ->set('stockFormData.mode', 'set')
            ->set("rows.{$sugar->id}.qty", '250')
            ->call('save')
            ->assertHasNoErrors();

        $request = StockCorrectionRequest::firstOrFail();

        $this->actingAs($this->holdingUser);
        Livewire::test(ListStockCorrectionRequests::class)
            ->callAction(TestAction::make('reject')->table($request), data: ['review_note' => ''])
            ->assertHasActionErrors(['review_note']);

        $this->assertSame('menunggu', $request->fresh()->status);

        Livewire::test(ListStockCorrectionRequests::class)
            ->callAction(TestAction::make('reject')->table($request), data: ['review_note' => 'Hitung ulang dengan kasir'])
            ->assertHasNoActionErrors();

        $request->refresh();
        $this->assertSame('ditolak', $request->status);
        $this->assertSame($this->holdingUser->id, $request->reviewed_by);
        $this->assertSame('Hitung ulang dengan kasir', $request->review_note);
        $this->assertEquals(400.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $sugar->id)->value('current_stock'));
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.stock_correction_rejected', 'user_id' => $this->holdingUser->id]);
    }

    public function test_holding_direct_stock_correction_takes_effect_immediately(): void
    {
        $coffee = Ingredient::create([
            'code' => 'RM-KOR-003',
            'name' => 'Espresso Blend',
            'category' => 'Bahan baku',
            'unit' => 'gram',
            'cost_per_unit' => 200,
            'is_active' => true,
        ]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $coffee->id, 'current_stock' => 1000]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $coffee->id, 'min_qty' => 200, 'par_qty' => 1500]);

        $this->actingAs($this->holdingUser);
        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outlet->id)
            ->set('stockFormData.mode', 'set')
            ->set('stockFormData.note', 'Koreksi langsung Holding')
            ->set("rows.{$coffee->id}.qty", '850')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(PantauStok::getUrl());

        $this->assertDatabaseCount('stock_correction_requests', 0);
        $this->assertEquals(850.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $coffee->id)->value('current_stock'));
        $this->assertDatabaseHas('stock_movements', [
            'outlet_id' => $this->outlet->id,
            'ingredient_id' => $coffee->id,
            'type' => 'penyesuaian_admin',
            'qty' => -150,
            'ref_id' => $this->holdingUser->id,
        ]);
    }

    public function test_admin_add_mode_and_invoice_scoped_correction_and_permissions(): void
    {
        $cup = Ingredient::create([
            'code' => 'PK-KOR-004',
            'name' => 'Cup 16oz',
            'category' => 'Kemasan',
            'unit' => 'unit',
            'cost_per_unit' => 500,
            'is_active' => true,
        ]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $cup->id, 'current_stock' => 100]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $cup->id, 'min_qty' => 20, 'par_qty' => 200]);

        // 1. Admin mode = add takes effect immediately without approval
        $this->actingAs($this->admin);
        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outlet->id)
            ->set('stockFormData.mode', 'add')
            ->set('stockFormData.reason', 'stok_awal')
            ->set("rows.{$cup->id}.qty", '50')
            ->set("rows.{$cup->id}.unit_price", '500')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals(150.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $cup->id)->value('current_stock'));
        $this->assertDatabaseCount('stock_correction_requests', 0);

        // 2. Invoice-scoped correction by Admin also requires Holding approval
        $invoice = DeliveryInvoice::create([
            'outlet_id' => $this->outlet->id,
            'invoice_no' => 'SJ-KOR-001',
            'tanggal' => today(),
            'status' => 'disetujui',
            'stock_posted_at' => now(),
        ]);
        DeliveryInvoiceItem::create([
            'delivery_invoice_id' => $invoice->id,
            'ingredient_id' => $cup->id,
            'qty_kirim' => 50,
            'qty_real' => 50,
            'qty_posted' => 50,
            'unit_price' => 500,
        ]);

        Livewire::withQueryParams([
            'outlet_id' => $this->outlet->id,
            'mode' => 'set',
            'reason' => 'stock_opname',
            'invoice_id' => $invoice->id,
        ])->test(OutletStockAdjustment::class)
            ->set("rows.{$cup->id}.qty", '140')
            ->call('save')
            ->assertHasNoErrors();

        $request = StockCorrectionRequest::firstOrFail();
        $this->assertSame($invoice->id, $request->delivery_invoice_id);
        $this->assertEquals(150.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $cup->id)->value('current_stock'));

        // 3. Only Holding can approve/reject; Admin and Owner cannot
        foreach ([$this->admin, $this->owner] as $nonHolding) {
            $this->actingAs($nonHolding);
            $this->assertTrue(StockCorrectionRequestResource::canViewAny());
            Livewire::test(ListStockCorrectionRequests::class)
                ->assertActionHidden(TestAction::make('approve')->table($request))
                ->assertActionHidden(TestAction::make('reject')->table($request))
                ->call('mountAction', 'approve', [], ['table' => true, 'recordKey' => (string) $request->getKey()])
                ->assertSet('mountedActions', []);

            try {
                app(StockCorrectionService::class)->approve($request, $nonHolding);
                $this->fail('Should reject non-holding approver');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Holding', $e->getMessage());
            }
        }

        // SPV Produksi cannot view the resource at all
        $this->actingAs($this->spvProduksi);
        $this->assertFalse(StockCorrectionRequestResource::canViewAny());
        $this->assertFalse(StockCorrectionRequestResource::shouldRegisterNavigation());

        // 4. Holding approves invoice-scoped correction and cannot approve twice
        app(StockCorrectionService::class)->approve($request, $this->holdingUser);
        $this->assertEquals(140.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $cup->id)->value('current_stock'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sudah diproses');
        app(StockCorrectionService::class)->approve($request->fresh(), $this->holdingUser);
    }
}
