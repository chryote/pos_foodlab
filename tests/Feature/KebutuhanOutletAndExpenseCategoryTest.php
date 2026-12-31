<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpenseCategories\ExpenseCategoryResource;
use App\Filament\Resources\ExpenseCategories\Pages\CreateExpenseCategory;
use App\Filament\Resources\ExpenseCategories\Pages\EditExpenseCategory;
use App\Filament\Resources\ExpenseCategories\Pages\ListExpenseCategories;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\OutletNeeds\OutletNeedResource;
use App\Filament\Resources\OutletNeeds\Pages\CreateOutletNeed;
use App\Filament\Resources\OutletNeeds\Pages\EditOutletNeed;
use App\Filament\Resources\OutletNeeds\Pages\ListOutletNeeds;
use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\OutletNeed;
use App\Models\OutletStockLot;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Keu\KeuReportService;
use App\Services\Pos\SpvPanelData;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class KebutuhanOutletAndExpenseCategoryTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $manager;

    private User $owner;

    private User $kasir;

    private Shift $shift;

    private string $token = 'tok-kebutuhan';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('local');
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);

        $this->admin = $this->companyUser('admin', 'admin_pusat', $this->holding);
        $this->manager = $this->companyUser('manajer', 'manajer_holding', $this->holding);
        $this->owner = $this->companyUser('owner', 'owner', $this->holding);

        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);
    }

    private function companyUser(string $username, string $role, Company $company): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $u->id,
            'company_id' => $company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $u;
    }

    public function test_expense_category_crud_permissions_and_deletion_guard(): void
    {
        $this->actingAs($this->admin);
        $this->assertTrue(ExpenseCategoryResource::canViewAny());
        $this->assertTrue(ExpenseCategoryResource::canCreate());

        Livewire::test(CreateExpenseCategory::class)
            ->fillForm([
                'name' => 'Peralatan Outlet',
                'key' => 'peralatan_outlet',
                'sort_order' => 5,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect(ExpenseCategoryResource::getUrl('index'));

        $created = ExpenseCategory::where('key', 'peralatan_outlet')->firstOrFail();
        $this->assertSame('Peralatan Outlet', $created->name);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.expense_category_created']);

        // Reserved key 'belanja_bahan' rejected.
        Livewire::test(CreateExpenseCategory::class)
            ->fillForm([
                'name' => 'Belanja Bahan Duplicate',
                'key' => 'belanja_bahan',
            ])
            ->call('create')
            ->assertHasFormErrors(['key']);

        Livewire::test(EditExpenseCategory::class, ['record' => $created->getRouteKey()])
            ->fillForm(['name' => 'Alat & Perlengkapan'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(ExpenseCategoryResource::getUrl('index'));

        $this->assertSame('Alat & Perlengkapan', $created->fresh()->name);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.expense_category_updated']);

        // Unused category can be deleted.
        Livewire::test(ListExpenseCategories::class)
            ->assertCanSeeTableRecords([$created])
            ->callAction(TestAction::make('delete')->table($created));
        $this->assertDatabaseMissing('expense_categories', ['id' => $created->id]);

        // Category already used by an expense cannot be deleted.
        $gas = ExpenseCategory::where('key', 'gas')->firstOrFail();
        Expense::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $this->shift->id,
            'category' => 'gas',
            'nominal' => 25000,
            'created_by' => $this->kasir->id,
            'created_at' => now(),
        ]);
        $this->assertFalse(ExpenseCategoryResource::canDelete($gas));

        $this->actingAs($this->manager);
        $this->assertTrue(ExpenseCategoryResource::canViewAny());
        $this->assertTrue(ExpenseCategoryResource::canCreate());
        $this->assertTrue(ExpenseCategoryResource::canEdit($gas));

        // Owner can view only; SPV Produksi cannot view.
        foreach ([$this->owner] as $viewer) {
            $this->actingAs($viewer);
            $this->assertTrue(ExpenseCategoryResource::canViewAny());
            $this->assertFalse(ExpenseCategoryResource::canCreate());
            $this->assertFalse(ExpenseCategoryResource::canEdit($gas));
        }

        $this->actingAs($this->companyUser('spv_prod', 'spv_produksi', $this->holding));
        $this->assertFalse(ExpenseCategoryResource::canViewAny());
    }

    public function test_outlet_need_crud_permissions_and_deletion_guard(): void
    {
        $category = ExpenseCategory::create(['key' => 'peralatan', 'name' => 'Peralatan', 'is_active' => true, 'sort_order' => 5]);

        $this->actingAs($this->admin);
        $this->assertTrue(OutletNeedResource::canViewAny());
        $this->assertTrue(OutletNeedResource::canCreate());

        Livewire::test(CreateOutletNeed::class)
            ->fillForm([
                'name' => 'Gunting',
                'unit' => 'pcs',
                'expense_category_id' => $category->id,
                'sort_order' => 1,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect(OutletNeedResource::getUrl('index'));

        $gunting = OutletNeed::where('name', 'Gunting')->firstOrFail();
        $this->assertSame('pcs', $gunting->unit);
        $this->assertSame($category->id, $gunting->expense_category_id);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.outlet_need_created']);

        // Category linked to an outlet need cannot be deleted.
        $this->assertFalse(ExpenseCategoryResource::canDelete($category));

        Livewire::test(EditOutletNeed::class, ['record' => $gunting->getRouteKey()])
            ->fillForm(['name' => 'Gunting Dapur', 'unit' => 'buah'])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(OutletNeedResource::getUrl('index'));

        $this->assertSame('Gunting Dapur', $gunting->fresh()->name);
        $this->assertSame('buah', $gunting->fresh()->unit);

        Livewire::test(ListOutletNeeds::class)
            ->assertCanSeeTableRecords([$gunting])
            ->callAction(TestAction::make('delete')->table($gunting));
        $this->assertDatabaseMissing('outlet_needs', ['id' => $gunting->id]);

        $this->actingAs($this->manager);
        $this->assertTrue(OutletNeedResource::canViewAny());
        $this->assertTrue(OutletNeedResource::canCreate());

        foreach ([$this->owner] as $viewer) {
            $this->actingAs($viewer);
            $this->assertTrue(OutletNeedResource::canViewAny());
            $this->assertFalse(OutletNeedResource::canCreate());
        }

        $this->actingAs($this->companyUser('spv_prod2', 'spv_produksi', $this->holding));
        $this->assertFalse(OutletNeedResource::canViewAny());
    }

    public function test_pos_records_custom_category_and_non_stock_outlet_need_without_touching_inventory(): void
    {
        $category = ExpenseCategory::create(['key' => 'peralatan', 'name' => 'Peralatan Outlet', 'is_active' => true, 'sort_order' => 5]);
        $inactiveCat = ExpenseCategory::create(['key' => 'nonaktif_cat', 'name' => 'Kategori Nonaktif', 'is_active' => false, 'sort_order' => 6]);
        $gunting = OutletNeed::create(['name' => 'Gunting', 'unit' => 'pcs', 'expense_category_id' => $category->id, 'is_active' => true, 'sort_order' => 1]);
        $inactiveNeed = OutletNeed::create(['name' => 'Item Nonaktif', 'unit' => 'pcs', 'is_active' => false, 'sort_order' => 2]);

        // Dashboard props include active category and active outlet need only.
        $props = $this->actingAs($this->kasir)->get('/pos/dashboard?device_token='.$this->token)->viewData('page')['props'];
        $catKeys = collect($props['expenseRules']['categories'])->pluck('key')->all();
        $this->assertContains('peralatan', $catKeys);
        $this->assertNotContains('nonaktif_cat', $catKeys);
        $this->assertSame(['Gunting'], collect($props['outletNeeds'])->pluck('name')->all());
        $this->assertSame('peralatan', $props['outletNeeds'][0]['defaultCategoryKey']);

        // Inactive category and inactive outlet need are rejected.
        $this->actingAs($this->kasir)->post('/pos/dashboard/expenses?device_token='.$this->token, [
            'category' => $inactiveCat->key,
            'nominal' => 15000,
            'photo' => UploadedFile::fake()->image('nota1.jpg'),
        ])->assertSessionHasErrors('category');

        $this->actingAs($this->kasir)->post('/pos/dashboard/expenses?device_token='.$this->token, [
            'category' => 'peralatan',
            'needs' => [['outlet_need_id' => $inactiveNeed->id, 'qty' => 1]],
            'nominal' => 15000,
            'photo' => UploadedFile::fake()->image('nota2.jpg'),
        ])->assertSessionHasErrors('nominal');

        // Record non-stock outlet need ("Gunting" x2) using custom category.
        $this->actingAs($this->kasir)->post('/pos/dashboard/expenses?device_token='.$this->token, [
            'category' => 'peralatan',
            'needs' => [['outlet_need_id' => $gunting->id, 'qty' => 2]],
            'nominal' => 25000,
            'note' => 'Beli di toko sebelah',
            'photo' => UploadedFile::fake()->image('nota-gunting.jpg'),
        ])->assertSessionHasNoErrors();

        $expense = Expense::firstOrFail();
        $this->assertSame('peralatan', $expense->category);
        $this->assertEquals(25000, $expense->nominal);
        $this->assertDatabaseHas('expense_outlet_needs', [
            'expense_id' => $expense->id,
            'outlet_need_id' => $gunting->id,
            'qty' => 2,
        ]);

        // Zero inventory / stock side effects.
        $this->assertSame(0, IngredientStock::count());
        $this->assertSame(0, OutletStockLot::count());
        $this->assertSame(0, StockMovement::count());

        // Shift summary deducts expense; KeuReportService includes it as operational expense.
        $summary = (new class
        {
            use ComputesShiftSummary;

            public function run(Shift $s): array
            {
                return $this->shiftSummary($s);
            }
        })->run($this->shift->fresh());
        $this->assertEquals(25000, $summary['pengeluaran']);
        $this->assertEquals(75000, $summary['kasSistem']);

        $report = app(KeuReportService::class)->buildForCompany($this->penjualan, now()->format('Y-m'));
        $this->assertEquals(25000, $report['operationalExpenses']);

        // Dashboard today's expenses & Admin Pengeluaran Outlet table show custom label and Gunting detail.
        $afterProps = $this->actingAs($this->kasir)->get('/pos/dashboard?device_token='.$this->token)->viewData('page')['props'];
        $row = $afterProps['expenses'][0];
        $this->assertSame('Peralatan Outlet', $row['category']);
        $this->assertSame('Gunting', $row['needs'][0]['name']);
        $this->assertEquals(2, $row['needs'][0]['qty']);

        $this->actingAs($this->admin);
        Livewire::test(ListExpenses::class)
            ->assertCanSeeTableRecords([$expense])
            ->assertSee('Peralatan Outlet')
            ->assertSee('Gunting 2 pcs');

        // Used outlet need cannot be deleted.
        $this->assertFalse(OutletNeedResource::canDelete($gunting));

        // Closed shift SPV panel uses DB category label and includes need detail.
        $this->shift->update(['status' => 'ditutup', 'closed_at' => now(), 'kas_fisik' => 75000]);
        $panel = app(SpvPanelData::class)->build($this->outlet);
        $spvExpense = $panel['closedShiftsAwaitingHandover']->first()['expenses']->first();
        $this->assertSame('Peralatan Outlet', $spvExpense['category']);
        $this->assertSame('Gunting 2 pcs', $spvExpense['needs']);
    }
}
