<?php

namespace Tests\Feature;

use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Brand;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Document;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Pos\StockDeductionService;
use App\Support\PrivateFileUrl;
use Database\Seeders\RecipeDummySeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Menu & Resep (2026-10-04): menu awal dari master item, layar Admin "Menu & Resep", dan pengaman stok di kasir
 * (menu yang bahannya tidak cukup tidak bisa dijual — config pos.out_of_stock_mode = block).
 */
class MenuResepTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $kasir;

    private string $token = 'tok-menu';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['pos.out_of_stock_mode' => 'block']);

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);
        $this->admin = $this->user('admin', 'admin_pusat');
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);
    }

    private function user(string $username, string $role): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $this->holding->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function ingredient(string $name, float $cost = 10, string $unit = 'unit', ?int $brandId = null): Ingredient
    {
        return Ingredient::create(['brand_id' => $brandId, 'code' => 'T-'.strtoupper(substr(md5($name), 0, 6)), 'name' => $name, 'category' => 'bahan', 'item_form' => 'curah', 'unit' => $unit, 'cost_per_unit' => $cost, 'transfer_price' => 0, 'is_active' => true]);
    }

    /** Menu uji dengan resep [bahan => takaran]; stok outlet diisi [bahan => stok]. */
    private function menu(string $name, float $price, array $recipe, array $stock = [], ?int $brandId = null): Product
    {
        $product = Product::create(['brand_id' => $brandId, 'category_id' => ProductCategory::firstOrCreate(['name' => 'Kopi'])->id, 'name' => $name, 'price' => $price, 'is_active' => true]);
        foreach ($recipe as $ingredientName => $qty) {
            $ing = Ingredient::where('name', $ingredientName)->first() ?? $this->ingredient($ingredientName, 10, 'unit', $brandId);
            ProductIngredient::create(['product_id' => $product->id, 'ingredient_id' => $ing->id, 'qty_per_unit' => $qty]);
        }
        foreach ($stock as $ingredientName => $qty) {
            IngredientStock::updateOrCreate(['outlet_id' => $this->outlet->id, 'ingredient_id' => Ingredient::where('name', $ingredientName)->value('id')], ['current_stock' => $qty]);
        }

        return $product;
    }

    private function order(array $items)
    {
        return $this->actingAs($this->kasir)->post('/pos/orders?device_token='.$this->token, [
            'items' => $items, 'payment_method' => 'tunai', 'tunai_dibayar' => 500000,
        ]);
    }

    private function stockOf(string $ingredient): float
    {
        return (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', Ingredient::where('name', $ingredient)->value('id'))->value('current_stock');
    }

    // ---- Menu awal ----

    public function test_seeded_menu_uses_the_ingredient_master_and_every_price_covers_its_cost(): void
    {
        $this->seed(RecipeDummySeeder::class);

        $menus = Product::with('ingredients.ingredient')->get();
        $this->assertCount(20, $menus);
        $this->assertSame(35, ProductIngredient::distinct()->count('ingredient_id'), 'memakai 35 dari 42 bahan master');

        foreach ($menus as $p) {
            $this->assertGreaterThan(0, $p->ingredients->count(), "{$p->name} punya resep");
            $this->assertGreaterThanOrEqual(config('menu.min_margin'), $p->marginPercent(), "{$p->name} margin {$p->marginPercent()}%");
            $this->assertTrue($p->is_active);
        }

        // Idempoten: dijalankan lagi tidak menggandakan menu maupun baris resep.
        $lines = ProductIngredient::count();
        $this->seed(RecipeDummySeeder::class);
        $this->assertSame(20, Product::count());
        $this->assertSame($lines, ProductIngredient::count());
    }

    public function test_recipe_cost_and_margin_use_the_transfer_price_and_fall_back_to_production_cost(): void
    {
        $milk = $this->ingredient('Susu', 10);
        $milk->update(['transfer_price' => 12]);
        $this->ingredient('Kopi', 100)->update(['transfer_price' => 0]);
        $p = $this->menu('Latte Uji', 10000, ['Susu' => 100, 'Kopi' => 10]);

        $this->assertEquals(100 * 12 + 10 * 100, $p->recipeCost());
        $this->assertEquals(78.0, $p->marginPercent());
    }

    // ---- Layar Menu & Resep ----

    public function test_admin_creates_and_edits_a_menu_with_its_recipe_and_it_is_logged(): void
    {
        $brand = Brand::create(['erp_id' => 1, 'name' => 'Kopiko', 'is_active' => true]);
        $milk = $this->ingredient('Susu', 20, 'unit', $brand->id);
        $coffee = $this->ingredient('Kopi', 100, 'unit', $brand->id);
        $category = ProductCategory::create(['name' => 'Kopi']);
        $this->actingAs($this->admin);

        Livewire::test(CreateProduct::class)
            ->fillForm(['brand_id' => $brand->id, 'name' => 'Latte Uji', 'category_id' => $category->id, 'price' => 20000, 'is_active' => true,
                'ingredients' => [['ingredient_id' => $milk->id, 'qty_per_unit' => 120], ['ingredient_id' => $coffee->id, 'qty_per_unit' => 8]]])
            ->call('create')->assertHasNoFormErrors();

        $product = Product::where('name', 'Latte Uji')->first();
        $this->assertSame($brand->id, $product->brand_id);
        $this->assertCount(2, $product->ingredients);
        $this->assertDatabaseHas('activity_logs', ['action' => 'menu.created']);

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['price' => 22000])->call('save')->assertHasNoFormErrors();
        $this->assertEquals(22000, $product->fresh()->price);
        $this->assertDatabaseHas('activity_logs', ['action' => 'menu.updated']);
    }

    public function test_admin_can_upload_replace_and_remove_menu_photo_and_pos_displays_it_via_document_service(): void
    {
        Storage::fake('local');
        PrivateFileUrl::install();

        $brand = Brand::create(['erp_id' => 1, 'name' => 'Ossitea', 'is_active' => true]);
        $milk = $this->ingredient('Susu', 20, 'unit', $brand->id);
        $category = ProductCategory::create(['name' => 'Kopi']);
        $this->menu('Tanpa Foto', 10000, ['Susu' => 50], [], $brand->id);

        $this->actingAs($this->admin);

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'brand_id' => $brand->id,
                'name' => 'Matcha Foto',
                'category_id' => $category->id,
                'price' => 18000,
                'is_active' => true,
                'photo_path' => UploadedFile::fake()->image('matcha.png', 800, 600),
                'ingredients' => [['ingredient_id' => $milk->id, 'qty_per_unit' => 100]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::where('name', 'Matcha Foto')->firstOrFail();
        $this->outlet->update(['brand_id' => $brand->id]);
        $this->assertNotNull($product->photo_path);
        $this->assertStringEndsWith('.jpg', $product->photo_path);
        Storage::disk('local')->assertExists($product->photo_path);

        $this->assertDatabaseHas('documents', [
            'documentable_type' => Product::class,
            'documentable_id' => $product->id,
            'collection' => 'products',
            'path' => $product->photo_path,
        ]);

        // POS menu menerima imageUrl dari DocumentService yang dapat diakses kasir.
        $props = $this->actingAs($this->kasir)->get('/pos?device_token='.$this->token)->viewData('page')['props'];
        $listed = collect($props['categories'])->flatMap(fn ($c) => $c['products'])->keyBy('name');
        $this->assertNull($listed['Tanpa Foto']['imageUrl']);
        $this->assertNotNull($listed['Matcha Foto']['imageUrl']);
        $this->assertStringContainsString('/foto?', $listed['Matcha Foto']['imageUrl']);
        $this->actingAs($this->kasir)->get($listed['Matcha Foto']['imageUrl'])->assertOk();

        // Ganti foto: foto lama & catatan Document lama terhapus, foto baru tersimpan.
        $oldPath = $product->photo_path;
        $this->actingAs($this->admin);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->set('data.photo_path', [])
            ->fillForm(['photo_path' => [UploadedFile::fake()->image('matcha-baru.png', 800, 600)]])
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertNotSame($oldPath, $product->photo_path);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($product->photo_path);
        $this->assertSame(1, Document::where('documentable_type', Product::class)->where('documentable_id', $product->id)->count());

        // Hapus foto: photo_path menjadi null, file & catatan Document ikut terhapus.
        $replacedPath = $product->photo_path;
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->set('data.photo_path', null)
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertNull($product->photo_path);
        Storage::disk('local')->assertMissing($replacedPath);
        $this->assertSame(0, Document::where('documentable_type', Product::class)->where('documentable_id', $product->id)->count());

        $propsAfterRemove = $this->actingAs($this->kasir)->get('/pos?device_token='.$this->token)->viewData('page')['props'];
        $listedAfterRemove = collect($propsAfterRemove['categories'])->flatMap(fn ($c) => $c['products'])->keyBy('name');
        $this->assertNull($listedAfterRemove['Matcha Foto']['imageUrl']);
    }

    public function test_a_menu_needs_at_least_one_recipe_line_and_a_unique_name(): void
    {
        $brand = Brand::create(['erp_id' => 1, 'name' => 'Ossitea', 'is_active' => true]);
        $category = ProductCategory::create(['name' => 'Kopi']);
        $this->menu('Sudah Ada', 10000, ['Susu' => 10], [], $brand->id);
        $this->actingAs($this->admin);

        Livewire::test(CreateProduct::class)
            ->fillForm(['brand_id' => $brand->id, 'name' => 'Tanpa Resep', 'category_id' => $category->id, 'price' => 10000, 'ingredients' => []])
            ->call('create')->assertHasFormErrors(['ingredients']);

        Livewire::test(CreateProduct::class)
            ->fillForm(['brand_id' => $brand->id, 'name' => 'Sudah Ada', 'category_id' => $category->id, 'price' => 10000, 'ingredients' => [['ingredient_id' => Ingredient::first()->id, 'qty_per_unit' => 5]]])
            ->call('create')->assertHasFormErrors(['name']);
        $this->assertSame(0, Product::where('name', 'Tanpa Resep')->count());
    }

    public function test_menu_screen_is_editable_by_admin_viewable_by_management_and_closed_to_others(): void
    {
        $product = $this->menu('Latte Uji', 10000, ['Susu' => 100]);

        $this->actingAs($this->admin);
        $this->assertTrue(ProductResource::canCreate());
        $this->assertTrue(ProductResource::canEdit($product));
        $this->assertFalse(ProductResource::canDelete($product), 'menu tidak dihapus (riwayat penjualan), cukup nonaktifkan');

        $manager = $this->user('manajer', 'manajer_holding');
        $this->actingAs($manager);
        $this->assertTrue(ProductResource::canViewAny());
        $this->assertTrue(ProductResource::canCreate());
        $this->assertTrue(ProductResource::canEdit($product));
        Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$product])->assertTableActionVisible('edit', $product);

        $owner = $this->user('owner', 'owner');
        $this->actingAs($owner);
        $this->assertTrue(ProductResource::canViewAny());
        $this->assertFalse(ProductResource::canCreate());
        $this->assertFalse(ProductResource::canEdit($product));
        Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$product])->assertTableActionHidden('edit', $product);

        $spv = $this->user('spvp', 'spv_produksi');
        DB::table('user_company_roles')->where('user_id', $spv->id)->update(['company_id' => $this->penjualan->id]);
        $this->actingAs($spv);
        $this->assertFalse(ProductResource::canViewAny());
    }

    public function test_low_margin_filter_lists_only_menus_that_barely_cover_their_cost(): void
    {
        $this->ingredient('Mahal', 100);
        $thin = $this->menu('Tipis', 10000, ['Mahal' => 70]);        // biaya 7.000 -> margin 30%
        $healthy = $this->menu('Sehat', 10000, ['Mahal' => 30]);     // biaya 3.000 -> margin 70%
        $this->actingAs($this->admin);

        Livewire::test(ListProducts::class)->filterTable('margin_rendah', true)
            ->assertCanSeeTableRecords([$thin])->assertCanNotSeeTableRecords([$healthy]);
    }

    // ---- Pengaman stok di kasir ----

    public function test_availability_reports_portions_and_the_limiting_ingredient(): void
    {
        $a = $this->menu('Latte', 10000, ['Susu' => 120, 'Kopi' => 8], ['Susu' => 500, 'Kopi' => 100]);   // susu: 4 porsi, kopi: 12 porsi
        $b = $this->menu('Habis', 10000, ['Susu' => 120, 'Gula' => 10], ['Gula' => 5]);                    // gula 5 < 10 -> 0 porsi
        $c = Product::create(['category_id' => $a->category_id, 'name' => 'Tanpa Resep', 'price' => 5000, 'is_active' => true]);

        $r = app(StockDeductionService::class)->availability($this->outlet->id);

        $this->assertSame(4, $r[$a->id]['portions']);
        $this->assertNull($r[$a->id]['shortage']);
        $this->assertSame(0, $r[$b->id]['portions']);
        $this->assertSame('Gula', $r[$b->id]['shortage']);
        $this->assertArrayNotHasKey($c->id, $r, 'menu tanpa resep tidak punya batas');

        $props = $this->actingAs($this->kasir)->get('/pos?device_token='.$this->token)->viewData('page')['props'];
        $this->assertSame('block', $props['stockMode']);
        // Jam di header kasir disinkronkan ke waktu server (bukan jam tablet): selisih dengan "sekarang" kecil.
        $this->assertEqualsWithDelta(now()->getTimestampMs(), $props['serverNow'], 60000);
        $listed = collect($props['categories'])->flatMap(fn ($c) => $c['products'])->keyBy('name');
        $this->assertSame(4, $listed['Latte']['portions']);
        $this->assertSame(0, $listed['Habis']['portions']);
        $this->assertNull($listed['Tanpa Resep']['portions']);
    }

    public function test_an_order_beyond_the_stock_is_rejected_whole_and_changes_nothing(): void
    {
        $latte = $this->menu('Latte', 10000, ['Susu' => 120], ['Susu' => 300]);       // 2 porsi
        $mocha = $this->menu('Mocha', 12000, ['Susu' => 100], []);                    // pakai susu yang sama

        // Dua menu berbagi susu: 1 Latte (120) + 2 Mocha (200) = 320 > 300 -> ditolak walau tiap menu sendiri cukup.
        $this->order([['product_id' => $latte->id, 'qty' => 1], ['product_id' => $mocha->id, 'qty' => 2]])->assertSessionHasErrors('items');
        $message = session('errors')->first('items');
        $this->assertStringContainsString('Susu (butuh 320 unit, tersedia 300 unit)', $message);

        $this->assertSame(0, Order::count());
        $this->assertSame(300.0, $this->stockOf('Susu'));

        // Cukup: 1 Latte + 1 Mocha = 220 <= 300 -> jalan dan stok berkurang.
        $this->order([['product_id' => $latte->id, 'qty' => 1], ['product_id' => $mocha->id, 'qty' => 1]])->assertSessionHasNoErrors();
        $this->assertSame(1, Order::count());
        $this->assertSame(80.0, $this->stockOf('Susu'));

        // Sisa 80 < 100/120: kini keduanya habis.
        $this->order([['product_id' => $mocha->id, 'qty' => 1]])->assertSessionHasErrors('items');
        $this->assertSame(1, Order::count());
    }

    public function test_warn_mode_still_sells_when_stock_is_short(): void
    {
        config(['pos.out_of_stock_mode' => 'warn']);
        $latte = $this->menu('Latte', 10000, ['Susu' => 120], ['Susu' => 100]);

        $this->order([['product_id' => $latte->id, 'qty' => 1]])->assertSessionHasNoErrors();

        $this->assertSame(1, Order::count());
        $this->assertSame(-20.0, $this->stockOf('Susu'), 'mode peringatan: stok boleh minus');
    }

    public function test_a_deactivated_menu_cannot_be_sold_even_with_a_forged_request(): void
    {
        $latte = $this->menu('Latte', 10000, ['Susu' => 120], ['Susu' => 1000]);
        $latte->update(['is_active' => false]);

        $this->order([['product_id' => $latte->id, 'qty' => 1]])->assertSessionHasErrors(['items' => 'Ada menu yang sudah tidak aktif. Muat ulang halaman kasir.']);
        $this->assertSame(0, Order::count());
    }

    public function test_resep_can_only_pick_items_with_the_same_brand_and_kasir_only_sees_outlet_brand_menus(): void
    {
        $ossitea = Brand::create(['erp_id' => 1, 'name' => 'Ossitea', 'is_active' => true]);
        $kopiko = Brand::create(['erp_id' => 2, 'name' => 'Kopiko', 'is_active' => true]);

        $teaLeaf = $this->ingredient('Daun Teh Ossitea', 20, 'unit', $ossitea->id);
        $coffeeBean = $this->ingredient('Biji Kopi Kopiko', 30, 'unit', $kopiko->id);
        $catTea = ProductCategory::create(['name' => 'Teh']);

        $this->actingAs($this->admin);

        // Creating a recipe without brand_id fails validation
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Menu Tanpa Brand',
                'category_id' => $catTea->id,
                'price' => 15000,
                'is_active' => true,
                'ingredients' => [['ingredient_id' => $teaLeaf->id, 'qty_per_unit' => 1]],
            ])
            ->call('create')
            ->assertHasFormErrors(['brand_id']);

        // Creating an Ossitea recipe with a Kopiko item fails validation
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'brand_id' => $ossitea->id,
                'name' => 'Ossitea Salah Bahan',
                'category_id' => $catTea->id,
                'price' => 15000,
                'is_active' => true,
                'ingredients' => [['ingredient_id' => $coffeeBean->id, 'qty_per_unit' => 1]],
            ])
            ->call('create')
            ->assertHasFormErrors();

        $this->assertSame(0, Product::where('name', 'Ossitea Salah Bahan')->count());

        // Creating an Ossitea recipe with an Ossitea item succeeds
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'brand_id' => $ossitea->id,
                'name' => 'Ossitea Original',
                'category_id' => $catTea->id,
                'price' => 15000,
                'is_active' => true,
                'ingredients' => [['ingredient_id' => $teaLeaf->id, 'qty_per_unit' => 1]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $ossiteaMenu = Product::where('name', 'Ossitea Original')->firstOrFail();

        // Editing an existing unbranded menu without ingredients to assign brand + matching ingredient succeeds
        $legacyMenu = Product::create([
            'category_id' => $catTea->id,
            'name' => 'Milktea Legacy',
            'price' => 10000,
            'is_active' => true,
        ]);

        Livewire::test(EditProduct::class, ['record' => $legacyMenu->getRouteKey()])
            ->fillForm([
                'brand_id' => $ossitea->id,
                'ingredients' => [['ingredient_id' => $teaLeaf->id, 'qty_per_unit' => 1]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $legacyMenu->refresh();
        $this->assertSame($ossitea->id, $legacyMenu->brand_id);
        $this->assertSame([$teaLeaf->id], $legacyMenu->ingredients()->pluck('ingredient_id')->all());

        // Switching an existing menu's brand + ingredient also saves cleanly
        Livewire::test(EditProduct::class, ['record' => $legacyMenu->getRouteKey()])
            ->fillForm([
                'brand_id' => $kopiko->id,
                'ingredients' => [['ingredient_id' => $coffeeBean->id, 'qty_per_unit' => 2]],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $legacyMenu->refresh();
        $this->assertSame($kopiko->id, $legacyMenu->brand_id);
        $this->assertSame([$coffeeBean->id], $legacyMenu->ingredients()->pluck('ingredient_id')->all());

        $legacyMenu->delete();

        $kopikoMenu = $this->menu('Kopiko Espresso', 18000, ['Biji Kopi Kopiko' => 1], ['Biji Kopi Kopiko' => 50], $kopiko->id);

        // Unbranded outlet sees neither Ossitea nor Kopiko menu
        $propsUnbranded = $this->actingAs($this->kasir)->get('/pos?device_token='.$this->token)->viewData('page')['props'];
        $namesUnbranded = collect($propsUnbranded['categories'])->flatMap(fn ($c) => $c['products'])->pluck('name')->all();
        $this->assertNotContains('Ossitea Original', $namesUnbranded);
        $this->assertNotContains('Kopiko Espresso', $namesUnbranded);

        // Configure outlet to Ossitea: kasir only sees Ossitea menu and cannot order Kopiko menu
        $this->outlet->update(['brand_id' => $ossitea->id]);
        IngredientStock::updateOrCreate(['outlet_id' => $this->outlet->id, 'ingredient_id' => $teaLeaf->id], ['current_stock' => 50]);

        $propsOssitea = $this->actingAs($this->kasir)->get('/pos?device_token='.$this->token)->viewData('page')['props'];
        $namesOssitea = collect($propsOssitea['categories'])->flatMap(fn ($c) => $c['products'])->pluck('name')->all();
        $this->assertSame(['Ossitea Original'], $namesOssitea);

        $this->order([['product_id' => $kopikoMenu->id, 'qty' => 1]])
            ->assertSessionHasErrors(['items' => 'Ada menu yang tidak sesuai dengan brand outlet.']);

        $this->order([['product_id' => $ossiteaMenu->id, 'qty' => 1]])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Order::count());
    }
}
