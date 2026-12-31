<?php

namespace Tests\Feature;

use App\Filament\Resources\Ingredients\IngredientResource;
use App\Filament\Resources\Ingredients\Pages\CreateIngredient;
use App\Filament\Resources\Ingredients\Pages\EditIngredient;
use App\Filament\Resources\Ingredients\Pages\ListIngredients;
use App\Filament\Resources\Ingredients\Schemas\IngredientForm;
use App\Models\Brand;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Database\Seeders\ItemMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Master item bisnis kopi (2026-10-02): seeder dari CSV riset klien, Stock Kecil, menu Master Item. */
class ItemMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
    }

    private function companyUser(string $role, string $type = 'produksi'): User
    {
        $company = Company::firstOrCreate(['code' => strtoupper($type)], ['name' => 'PT '.$type, 'type' => $type]);
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    public function test_seeder_loads_all_42_items_from_csv_with_flags_and_is_idempotent(): void
    {
        $this->seed(ItemMasterSeeder::class);
        $this->seed(ItemMasterSeeder::class);

        $this->assertSame(42, Ingredient::count());

        $classic = Ingredient::where('code', 'RM-COF-002')->first();
        $this->assertSame('NESCAFÉ Classic 120 g', $classic->name);   // BOM tidak merusak kolom pertama
        $this->assertSame('unit', $classic->unit);
        $this->assertTrue($classic->track_batch);
        $this->assertTrue($classic->track_expiry);
        $this->assertEquals(36, $classic->purchase_conversion);

        $sachet = Ingredient::where('code', 'RM-COF-001')->first();
        $this->assertSame('unit', $sachet->unit);
        $this->assertEquals(600, $sachet->purchase_conversion);
        $this->assertFalse($sachet->needs_confirmation);             // tanda * di CSV dipakai sebagai asumsi demo
        $this->assertStringContainsString('asumsi standar demo', $sachet->notes);

        // semua item punya kemasan standar sementara — tidak ada yang tertahan konfirmasi
        $this->assertSame(0, Ingredient::where('needs_confirmation', true)->orWhereNull('purchase_conversion')->count());
        $this->assertEquals(100, Ingredient::where('code', 'RM-DAI-001')->value('purchase_conversion'));
        $this->assertEquals(50, Ingredient::where('code', 'PK-CUP-016')->value('purchase_conversion'));

        // gula pasir: tanpa batch tapi kedaluwarsa dicatat
        $sugar = Ingredient::where('code', 'RM-SUG-001')->first();
        $this->assertFalse($sugar->track_batch);
        $this->assertTrue($sugar->track_expiry);

        // seluruh item dibakukan ke satuan unit
        $this->assertSame(0, Ingredient::where('unit', '!=', 'unit')->count());
        $this->assertSame(['unit' => 'unit'], IngredientForm::UNITS);
        $this->assertSame('unit', Ingredient::where('code', 'RM-CRM-002')->value('unit'));
        $this->assertSame('unit', Ingredient::where('code', 'RM-TOP-001')->value('unit'));

        // kemasan tidak melacak batch/kedaluwarsa
        $cup = Ingredient::where('code', 'PK-CUP-016')->first();
        $this->assertFalse($cup->track_batch);
        $this->assertFalse($cup->track_expiry);
        $this->assertNull($cup->shelf_life_days);
    }

    public function test_reseeding_does_not_overwrite_admin_changes_to_shelf_life_and_purchasable(): void
    {
        $this->seed(ItemMasterSeeder::class);
        Ingredient::where('code', 'RM-DAI-001')->update([
            'shelf_life_days' => 90,
            'outlet_purchasable' => true,
            'min_stock_qty' => 50,
            'max_stock_qty' => 200,
        ]);

        $this->seed(ItemMasterSeeder::class);

        $milk = Ingredient::where('code', 'RM-DAI-001')->first();
        $this->assertSame(90, $milk->shelf_life_days);
        $this->assertTrue($milk->outlet_purchasable);
        $this->assertSame('50.0000', $milk->min_stock_qty);
        $this->assertSame('200.0000', $milk->max_stock_qty);
    }

    public function test_reseeding_keeps_pack_size_confirmed_by_admin(): void
    {
        $this->seed(ItemMasterSeeder::class);
        Ingredient::where('code', 'RM-DAI-001')->update(['purchase_conversion' => 10000, 'notes' => 'Dikonfirmasi klien']);

        $this->seed(ItemMasterSeeder::class);

        $milk = Ingredient::where('code', 'RM-DAI-001')->first();
        $this->assertEquals(10000, $milk->purchase_conversion);
        $this->assertSame('Dikonfirmasi klien', $milk->notes);
    }

    public function test_purchase_accepts_only_outlet_purchasable_items(): void
    {
        Storage::fake('local');
        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'A']);
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir-a', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => 'tok-a', 'provisioned_by' => $kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        Shift::create(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        $ice = Ingredient::create(['name' => 'Es batu', 'unit' => 'unit', 'outlet_purchasable' => true]);
        $milk = Ingredient::create(['name' => 'Susu', 'unit' => 'unit', 'outlet_purchasable' => false]);

        $buy = fn (int $id, int $qty) => $this->actingAs($kasir)->post('/pos/dashboard/purchases?device_token=tok-a', [
            'items' => [['ingredient_id' => $id, 'qty' => $qty]], 'nominal' => 20000,
            'photo_nota' => UploadedFile::fake()->image('nota.jpg'), 'photo_goods' => UploadedFile::fake()->image('barang.jpg'),
        ]);

        $buy($milk->id, 500)->assertSessionHasErrors('purchase');
        $this->assertDatabaseCount('stock_movements', 0);

        $buy($ice->id, 2000)->assertSessionHasNoErrors();
        $this->assertEquals(2000, IngredientStock::where('ingredient_id', $ice->id)->value('current_stock'));
    }

    public function test_master_item_menu_is_visible_to_admin_pusat_and_spv_produksi_only(): void
    {
        $this->actingAs($this->companyUser('spv_produksi'));
        $this->assertTrue(IngredientResource::canViewAny());

        $this->actingAs($this->companyUser('admin_pusat', 'holding'));
        $this->assertTrue(IngredientResource::canViewAny());

        $this->actingAs($this->companyUser('spv_packing', 'packing'));
        $this->assertFalse(IngredientResource::canViewAny());
        $this->assertFalse(IngredientResource::canCreate());
    }

    public function test_spv_produksi_can_list_and_edit_item_and_edit_is_logged(): void
    {
        $ossitea = Brand::create(['erp_id' => 1, 'name' => 'Ossitea', 'is_active' => true]);
        $kopiko = Brand::create(['erp_id' => 2, 'name' => 'Kopiko', 'is_active' => true]);

        $this->seed(ItemMasterSeeder::class);
        $item = Ingredient::where('code', 'RM-DAI-001')->first();
        $napkin = Ingredient::where('code', 'PK-NAP-001')->first();
        $this->assertSame('hpp', $item->cost_group);
        $this->assertSame('hpp', Ingredient::where('code', 'PK-CUP-016')->value('cost_group'));
        $this->assertSame('biaya_operasional', $napkin->cost_group);
        $this->assertSame('biaya_operasional', Ingredient::where('code', 'RM-WAT-001')->value('cost_group'));
        $this->assertSame('biaya_operasional', Ingredient::where('code', 'PK-STR-001')->value('cost_group'));
        $this->assertSame('biaya_operasional', Ingredient::where('code', 'PK-BAG-001')->value('cost_group'));
        $this->actingAs($this->companyUser('spv_produksi'));

        Livewire::test(ListIngredients::class)
            ->assertCanSeeTableRecords([$item, $napkin])
            ->assertTableColumnHidden('track_batch')
            ->assertTableColumnHidden('track_expiry')
            ->assertTableColumnHidden('shelf_life_days')
            ->filterTable('cost_group', 'biaya_operasional')
            ->assertCanSeeTableRecords([$napkin])
            ->assertCanNotSeeTableRecords([$item]);

        Livewire::test(EditIngredient::class, ['record' => $item->getRouteKey()])
            ->assertFormFieldIsVisible('brand_id')
            ->assertFormFieldIsVisible('cost_group')
            ->assertFormFieldIsVisible('outlet_purchasable')
            ->assertFormFieldIsHidden('unit')
            ->assertFormFieldIsHidden('shelf_life_days')
            ->assertFormFieldIsHidden('transfer_price')
            ->assertFormFieldIsVisible('min_stock_qty')
            ->assertFormFieldIsVisible('max_stock_qty')
            ->fillForm([
                'brand_id' => $ossitea->id,
                'name' => 'Susu UHT Full Cream',
                'item_form' => 'Kotak 1L',
                'cost_group' => 'biaya_operasional',
                'outlet_purchasable' => true,
                'min_stock_qty' => 10.25,
                'max_stock_qty' => 100,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(IngredientResource::getUrl('index'));

        $item->refresh();
        $this->assertSame($ossitea->id, $item->brand_id);
        $this->assertSame('Susu UHT Full Cream', $item->name);
        $this->assertSame('Kotak 1L', $item->item_form);
        $this->assertSame('biaya_operasional', $item->cost_group);
        $this->assertTrue($item->outlet_purchasable);
        $this->assertSame('10.2500', $item->min_stock_qty);
        $this->assertSame('100.0000', $item->max_stock_qty);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.item_updated']);

        Livewire::test(EditIngredient::class, ['record' => $item->getRouteKey()])
            ->fillForm(['min_stock_qty' => 120, 'max_stock_qty' => 100])
            ->call('save')
            ->assertHasFormErrors(['max_stock_qty']);

        Livewire::test(EditIngredient::class, ['record' => $item->getRouteKey()])
            ->fillForm(['min_stock_qty' => 20, 'max_stock_qty' => null])
            ->call('save')
            ->assertHasFormErrors(['max_stock_qty']);

        Livewire::test(EditIngredient::class, ['record' => $item->getRouteKey()])
            ->fillForm(['min_stock_qty' => null, 'max_stock_qty' => 20])
            ->call('save')
            ->assertHasFormErrors(['min_stock_qty']);

        Livewire::test(CreateIngredient::class)
            ->fillForm([
                'code' => 'OP-ELC-000',
                'name' => 'Tanpa Brand',
                'category' => 'Operasional',
                'cost_group' => 'biaya_operasional',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['brand_id']);

        Livewire::test(CreateIngredient::class)
            ->fillForm([
                'brand_id' => $kopiko->id,
                'code' => 'OP-ELC-001',
                'name' => 'Token Listrik',
                'category' => 'Operasional',
                'cost_group' => 'biaya_operasional',
                'item_form' => 'Voucher',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect(IngredientResource::getUrl('index'));

        $created = Ingredient::where('code', 'OP-ELC-001')->firstOrFail();
        $this->assertSame($kopiko->id, $created->brand_id);
        $this->assertSame('unit', $created->unit);
        $this->assertSame('biaya_operasional', $created->cost_group);

        $this->seed(ItemMasterSeeder::class);
        $this->assertSame('biaya_operasional', $item->fresh()->cost_group);
    }
}
