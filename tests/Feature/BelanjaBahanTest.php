<?php

namespace Tests\Feature;

use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Expense;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\StockThreshold;
use App\Models\User;
use App\Models\UserOutletRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Belanja bahan (2026-10-04): pengeluaran dengan nota + foto barang yang sekaligus menambah stok outlet, Stok Outlet (daftar
 * semua bahan dengan status), dan layar Admin "Pengeluaran Outlet".
 */
class BelanjaBahanTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private Outlet $other;

    private User $kasir;

    private Shift $shift;

    private Ingredient $ice;

    private Ingredient $milk;

    private Ingredient $sugar;

    private string $token = 'tok-beli';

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
        $this->other = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Terban']);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        $this->ice = Ingredient::create(['code' => 'RM-ICE-001', 'name' => 'Es batu', 'category' => 'Bahan baku', 'item_form' => 'Pack', 'unit' => 'unit', 'cost_per_unit' => 3, 'transfer_price' => 3.6, 'outlet_purchasable' => true, 'is_active' => true]);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu UHT', 'category' => 'Bahan baku', 'item_form' => 'Pack', 'unit' => 'unit', 'cost_per_unit' => 18, 'transfer_price' => 21.6, 'outlet_purchasable' => true, 'track_expiry' => true, 'is_active' => true]);
        $this->sugar = Ingredient::create(['code' => 'RM-SUG-001', 'name' => 'Gula pasir', 'category' => 'Bahan baku', 'item_form' => 'Pack', 'unit' => 'unit', 'cost_per_unit' => 17, 'transfer_price' => 20.4, 'outlet_purchasable' => false, 'is_active' => true]);
    }

    private function staff(string $username, string $role, ?Company $company = null): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => ($company ?? $this->holding)->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function buy(array $items, int $nominal = 40000, array $override = [])
    {
        return $this->actingAs($this->kasir)->post('/pos/dashboard/purchases?device_token='.$this->token, array_merge([
            'items' => $items, 'nominal' => $nominal, 'note' => 'Toko A',
            'photo_nota' => UploadedFile::fake()->image('nota.jpg'), 'photo_goods' => UploadedFile::fake()->image('barang.jpg'),
        ], $override));
    }

    private function stock(Ingredient $i): float
    {
        return (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $i->id)->value('current_stock');
    }

    // ---- Belanja bahan ----

    public function test_one_receipt_for_several_ingredients_records_the_expense_and_adds_stock_together(): void
    {
        $expiry = now()->addDays(10)->toDateString();
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 5000], ['ingredient_id' => $this->milk->id, 'qty' => 2000, 'expiry_date' => $expiry]], 60000)
            ->assertSessionHasNoErrors();

        $expense = Expense::first();
        $this->assertSame('belanja_bahan', $expense->category);
        $this->assertEquals(60000, $expense->nominal);
        $this->assertSame($this->shift->id, $expense->shift_id);
        $this->assertCount(2, $expense->items);
        Storage::disk('local')->assertExists($expense->photo_path);
        Storage::disk('local')->assertExists($expense->goods_photo_path);

        $this->assertEquals(5000, $this->stock($this->ice));
        $this->assertEquals(2000, $this->stock($this->milk));
        $this->assertSame($expiry, OutletStockLot::where('ingredient_id', $this->milk->id)->first()->expiry_date->toDateString());
        $this->assertSame(2, StockMovement::where('ref_type', 'expenses')->where('ref_id', $expense->id)->count(), 'stok tertaut ke pengeluaran');
        $this->assertDatabaseHas('activity_logs', ['action' => 'expense.purchase']);

        // Uang keluar dari laci: kas sistem berkurang sebesar total nota.
        $summary = (new class
        {
            use ComputesShiftSummary;

            public function run(Shift $s): array
            {
                return $this->shiftSummary($s);
            }
        })->run($this->shift->fresh());
        $this->assertEquals(60000, $summary['pengeluaran']);
        $this->assertEquals(100000 - 60000, $summary['kasSistem']);
    }

    public function test_receipt_and_goods_photo_and_valid_items_are_mandatory_and_failures_change_nothing(): void
    {
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100]], 10000, ['photo_nota' => null])->assertSessionHasErrors('photo_nota');
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100]], 10000, ['photo_goods' => null])->assertSessionHasErrors('photo_goods');
        $this->buy([], 10000)->assertSessionHasErrors('items');
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 0]], 10000)->assertSessionHasErrors('items.0.qty');
        $this->buy([['ingredient_id' => $this->sugar->id, 'qty' => 100]], 10000)->assertSessionHasErrors('purchase');   // bukan bahan yang boleh dibeli outlet
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100], ['ingredient_id' => $this->ice->id, 'qty' => 50]], 10000)->assertSessionHasErrors('purchase');
        $this->buy([['ingredient_id' => $this->milk->id, 'qty' => 100, 'expiry_date' => now()->subDay()->toDateString()]], 10000)->assertSessionHasErrors('purchase');

        $this->assertSame(0, Expense::count());
        $this->assertSame(0, StockMovement::count());
        $this->assertSame([], Storage::disk('local')->allFiles('expenses'), 'foto dibuang bila gagal');
    }

    public function test_purchase_of_tracked_item_does_not_require_expiry_date(): void
    {
        $this->buy([['ingredient_id' => $this->milk->id, 'qty' => 100]], 10000)->assertSessionHasNoErrors();

        $lot = OutletStockLot::where('outlet_id', $this->outlet->id)
            ->where('ingredient_id', $this->milk->id)
            ->firstOrFail();

        $this->assertNull($lot->expiry_date);
    }

    public function test_purchase_counts_toward_the_per_receipt_and_per_shift_limits(): void
    {
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100]], 150000)->assertSessionHasErrors('purchase');   // > Rp100rb per transaksi
        $this->assertSame(0, Expense::count());

        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100]], 100000)->assertSessionHasNoErrors();
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100]], 100000)->assertSessionHasNoErrors();
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100]], 100000)->assertSessionHasNoErrors();   // total Rp300rb = batas shift
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 100]], 1000)->assertSessionHasErrors('purchase');
        $this->assertSame(3, Expense::count());
        $this->assertEquals(300, $this->stock($this->ice), 'pembelian yang ditolak tidak menambah stok');
    }

    public function test_unusual_unit_price_is_flagged_for_review_but_never_blocked(): void
    {
        // Es batu: harga master Rp3,6/g. 1.000 g seharga Rp8.000 = Rp8/g (2,2x) -> ditandai.
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 1000]], 8000)->assertSessionHasNoErrors();
        $flagged = Expense::latest('id')->first();
        $this->assertStringContainsString('2,2 kali harga master', $flagged->review_flag);

        // Wajar: Rp4/g (1,1x) dan beberapa bahan dengan satu total tidak ditandai.
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 1000]], 4000);
        $this->assertNull(Expense::latest('id')->first()->review_flag);
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 10], ['ingredient_id' => $this->milk->id, 'qty' => 10, 'expiry_date' => now()->addWeek()->toDateString()]], 90000);
        $this->assertNull(Expense::latest('id')->first()->review_flag);
        $this->assertSame(3, Expense::count());
    }

    public function test_other_expenses_cannot_use_purchase_categories_and_need_a_receipt_photo(): void
    {
        $post = fn (string $category, ?UploadedFile $photo = null) => $this->actingAs($this->kasir)->post('/pos/dashboard/expenses?device_token='.$this->token, [
            'category' => $category, 'nominal' => 20000, 'photo' => $photo ?? UploadedFile::fake()->image('nota.jpg'),
        ]);

        foreach (['belanja_bahan', 'es_batu', 'kemasan', 'ngawur'] as $category) {
            $post($category)->assertSessionHasErrors('category');
        }
        $this->actingAs($this->kasir)->post('/pos/dashboard/expenses?device_token='.$this->token, ['category' => 'gas', 'nominal' => 20000])->assertSessionHasErrors('photo');
        $post('gas')->assertSessionHasNoErrors();
        $this->assertSame(1, Expense::count());
        $this->assertSame('gas', Expense::first()->category);
    }

    // ---- Stok Outlet (daftar semua bahan outlet) ----

    public function test_stock_list_shows_every_outlet_ingredient_with_status_group_and_purchase_flag(): void
    {
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->ice->id, 'current_stock' => 0]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 300]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->sugar->id, 'current_stock' => 5000]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'min_qty' => 1000, 'par_qty' => 4000]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->sugar->id, 'min_qty' => 1000, 'par_qty' => 4000]);

        $r = $this->actingAs($this->kasir)->get('/pos/dashboard?device_token='.$this->token);
        $props = $r->viewData('page')['props'];
        $list = collect($props['stockList'])->keyBy('name');

        $this->assertSame('habis', $list['Es batu']['status']);
        $this->assertSame('menipis', $list['Susu UHT']['status']);
        $this->assertSame('aman', $list['Gula pasir']['status']);
        $this->assertSame('Air & es', $list['Es batu']['group']['label']);
        $this->assertTrue($list['Es batu']['purchasable']);
        $this->assertFalse($list['Gula pasir']['purchasable']);
        $this->assertEquals(1000, $list['Susu UHT']['min']);
        $this->assertSame(['belanja_bahan' => 'Belanja bahan'], collect(config('kas.expense_categories'))->only('belanja_bahan')->all());
        $this->assertSame(['gas', 'kebersihan', 'transport', 'lainnya'], collect($props['expenseRules']['categories'])->pluck('key')->all());
    }

    public function test_todays_expense_list_includes_purchased_items_and_the_review_flag(): void
    {
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 1000]], 8000);

        $props = $this->actingAs($this->kasir)->get('/pos/dashboard?device_token='.$this->token)->viewData('page')['props'];
        $row = $props['expenses'][0];

        $this->assertTrue($row['isPurchase']);
        $this->assertTrue($row['flagged']);
        $this->assertTrue($row['hasGoodsPhoto']);
        $this->assertSame('Es batu', $row['items'][0]['name']);
    }

    // ---- Layar Admin "Pengeluaran Outlet" ----

    public function test_expense_screen_is_scoped_by_role_and_marks_purchases_to_review(): void
    {
        $this->buy([['ingredient_id' => $this->ice->id, 'qty' => 1000]], 8000);   // ditandai
        $otherExpense = Expense::create(['outlet_id' => $this->other->id, 'shift_id' => $this->shift->id, 'category' => 'gas', 'nominal' => 20000, 'created_by' => $this->kasir->id, 'created_at' => now()]);
        $mine = Expense::first();

        $admin = $this->staff('admin', 'admin_pusat');
        $this->actingAs($admin);
        $this->assertTrue(ExpenseResource::canViewAny());
        $this->assertFalse(ExpenseResource::canEdit($mine));
        $this->assertSame('1', ExpenseResource::getNavigationBadge());
        Livewire::test(ListExpenses::class)->assertCanSeeTableRecords([$mine, $otherExpense])
            ->filterTable('perlu_ditinjau', true)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$otherExpense]);

        // SPV Regional: hanya outlet wilayahnya.
        $spv = $this->staff('spv', 'spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $this->other->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($spv);
        $this->assertTrue(ExpenseResource::canViewAny());
        Livewire::test(ListExpenses::class)->assertCanSeeTableRecords([$otherExpense])->assertCanNotSeeTableRecords([$mine]);
        $this->assertNull(ExpenseResource::getNavigationBadge());

        // Peran lain: tidak ada akses.
        $this->actingAs($this->staff('spvp', 'spv_produksi', $this->penjualan));
        $this->assertFalse(ExpenseResource::canViewAny());
    }
}
