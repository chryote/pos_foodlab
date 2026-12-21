<?php

namespace Tests\Feature;

use App\Filament\Pages\PerhitunganLaba;
use App\Models\ClosingStock;
use App\Models\ClosingStockItem;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\User;
use App\Services\Keu\ProfitCalculationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class PerhitunganLabaTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $produksi;

    private Company $penjualan;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outletA = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Alpha']);
        $this->outletB = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Beta']);
        $this->kasir = User::create(['name' => 'Kasir Satu', 'username' => 'kasir1', 'password' => 'secret', 'is_active' => true]);
    }

    private function userWithRole(string $role, ?Company $company = null): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $u->id,
            'company_id' => ($company ?? $this->holding)->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $u;
    }

    public function test_navigation_is_under_kas_dan_keuangan_for_management_only(): void
    {
        $this->assertSame('Kas & Keuangan', PerhitunganLaba::getNavigationGroup());
        $this->assertSame('Perhitungan Laba', PerhitunganLaba::getNavigationLabel());

        foreach (['admin_pusat', 'manajer_holding', 'owner'] as $role) {
            $this->actingAs($this->userWithRole($role));
            $this->assertTrue(PerhitunganLaba::canAccess(), $role);
            $this->assertTrue(PerhitunganLaba::shouldRegisterNavigation(), $role);
        }

        foreach ([
            ['spv_produksi', $this->produksi],
            ['spv_regional', $this->penjualan],
        ] as [$role, $company]) {
            $this->actingAs($this->userWithRole($role, $company));
            $this->assertFalse(PerhitunganLaba::canAccess(), $role);
            $this->assertFalse(PerhitunganLaba::shouldRegisterNavigation(), $role);
        }
    }

    public function test_calculates_closed_shifts_with_per_item_hpp_and_closing_summary_operational_cost(): void
    {
        $cat = ProductCategory::create(['name' => 'Kopi']);

        // HPP ingredients: kopi pakai transfer_price (2000), cup pakai fallback cost_per_unit (500)
        $kopi = Ingredient::create([
            'code' => 'RM-COF-001', 'name' => 'Kopi Bubuk', 'category' => 'Bahan baku',
            'cost_group' => 'hpp', 'unit' => 'unit', 'cost_per_unit' => 1500, 'transfer_price' => 2000,
        ]);
        $cup = Ingredient::create([
            'code' => 'PK-CUP-012', 'name' => 'Cup 12 oz', 'category' => 'Kemasan',
            'cost_group' => 'hpp', 'unit' => 'unit', 'cost_per_unit' => 500, 'transfer_price' => 0,
        ]);
        // Biaya Operasional ingredients (1 unit = 1 pack isi 250 item — tidak dihitung per transaksi, hanya dari Rugi closing stock)
        $sedotan = Ingredient::create([
            'code' => 'PK-STR-001', 'name' => 'Sedotan', 'category' => 'Kemasan',
            'cost_group' => 'biaya_operasional', 'unit' => 'unit', 'cost_per_unit' => 10000, 'transfer_price' => 12000,
        ]);
        $tisu = Ingredient::create([
            'code' => 'PK-NAP-001', 'name' => 'Tisu', 'category' => 'Operasional',
            'cost_group' => 'biaya_operasional', 'unit' => 'unit', 'cost_per_unit' => 5000, 'transfer_price' => 0,
        ]);

        // Menu 1: Kopi Hitam (Harga 10.000, HPP/cup = 2000 + 500 = 2500; Sedotan di resep TIDAK dihitung per transaksi)
        $kopiHitam = Product::create(['category_id' => $cat->id, 'name' => 'Kopi Hitam', 'price' => 10000, 'is_active' => true]);
        ProductIngredient::create(['product_id' => $kopiHitam->id, 'ingredient_id' => $kopi->id, 'qty_per_unit' => 1]);
        ProductIngredient::create(['product_id' => $kopiHitam->id, 'ingredient_id' => $cup->id, 'qty_per_unit' => 1]);
        ProductIngredient::create(['product_id' => $kopiHitam->id, 'ingredient_id' => $sedotan->id, 'qty_per_unit' => 1]);

        // Menu 2: Es Kopi (Harga 15.000, HPP/cup = 2*2000 + 500 = 4500)
        $esKopi = Product::create(['category_id' => $cat->id, 'name' => 'Es Kopi', 'price' => 15000, 'is_active' => true]);
        ProductIngredient::create(['product_id' => $esKopi->id, 'ingredient_id' => $kopi->id, 'qty_per_unit' => 2]);
        ProductIngredient::create(['product_id' => $esKopi->id, 'ingredient_id' => $cup->id, 'qty_per_unit' => 1]);
        ProductIngredient::create(['product_id' => $esKopi->id, 'ingredient_id' => $tisu->id, 'qty_per_unit' => 1]);

        $day1 = now()->subDays(2);
        $day2 = now()->subDay();

        // Day 1 - Outlet A (ditutup): 2 Kopi Hitam tunai + 1 Kopi Hitam kupon + 1 Es Kopi dibatalkan
        // Closing Stock Outlet A: Sedotan stok_sistem 10 -> stok_real 9 (Rugi 1 -> 1 * 12000 = 12000), Kopi (HPP, tidak masuk Biaya Operasional) rugi 1
        $shiftA1 = Shift::create([
            'outlet_id' => $this->outletA->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 200000,
            'opened_at' => $day1->copy()->setTime(8, 0), 'closed_at' => $day1->copy()->setTime(21, 0), 'status' => 'ditutup',
        ]);
        $ordA1 = Order::create([
            'outlet_id' => $this->outletA->id, 'shift_id' => $shiftA1->id, 'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-A1-1', 'queue_no' => 1, 'total' => 20000, 'payment_method' => 'tunai', 'status' => 'diambil',
            'created_at' => $day1->copy()->setTime(10, 0),
        ]);
        OrderItem::create(['order_id' => $ordA1->id, 'product_id' => $kopiHitam->id, 'qty' => 2, 'price' => 10000]);

        $ordA1Kupon = Order::create([
            'outlet_id' => $this->outletA->id, 'shift_id' => $shiftA1->id, 'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-A1-2', 'queue_no' => 2, 'total' => 10000, 'payment_method' => 'kupon', 'status' => 'diambil',
            'created_at' => $day1->copy()->setTime(11, 0),
        ]);
        OrderItem::create(['order_id' => $ordA1Kupon->id, 'product_id' => $kopiHitam->id, 'qty' => 1, 'price' => 10000]);

        $ordA1Cancel = Order::create([
            'outlet_id' => $this->outletA->id, 'shift_id' => $shiftA1->id, 'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-A1-3', 'queue_no' => 3, 'total' => 15000, 'payment_method' => 'tunai', 'status' => 'dibatalkan',
            'created_at' => $day1->copy()->setTime(12, 0),
        ]);
        OrderItem::create(['order_id' => $ordA1Cancel->id, 'product_id' => $esKopi->id, 'qty' => 1, 'price' => 15000]);

        $csA1 = ClosingStock::create([
            'outlet_id' => $this->outletA->id, 'shift_id' => $shiftA1->id, 'tanggal' => $day1->toDateString(),
            'has_kerugian' => true, 'kerugian_nilai' => 11500, 'created_at' => $day1->copy()->setTime(20, 55),
        ]);
        ClosingStockItem::create(['closing_stock_id' => $csA1->id, 'ingredient_id' => $sedotan->id, 'stok_awal' => 10, 'penjualan' => 0, 'stok_sistem' => 10, 'stok_real' => 9, 'selisih' => -1]);
        ClosingStockItem::create(['closing_stock_id' => $csA1->id, 'ingredient_id' => $kopi->id, 'stok_awal' => 20, 'penjualan' => 3, 'stok_sistem' => 17, 'stok_real' => 16, 'selisih' => -1]);

        // Day 1 - Outlet B (ditutup): 2 Es Kopi tunai, Tisu selisih +1 (bukan rugi, tidak dihitung biaya operasional)
        $shiftB1 = Shift::create([
            'outlet_id' => $this->outletB->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 200000,
            'opened_at' => $day1->copy()->setTime(8, 0), 'closed_at' => $day1->copy()->setTime(21, 15), 'status' => 'ditutup',
        ]);
        $ordB1 = Order::create([
            'outlet_id' => $this->outletB->id, 'shift_id' => $shiftB1->id, 'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-B1-1', 'queue_no' => 1, 'total' => 30000, 'payment_method' => 'tunai', 'status' => 'diambil',
            'created_at' => $day1->copy()->setTime(13, 0),
        ]);
        OrderItem::create(['order_id' => $ordB1->id, 'product_id' => $esKopi->id, 'qty' => 2, 'price' => 15000]);

        $csB1 = ClosingStock::create([
            'outlet_id' => $this->outletB->id, 'shift_id' => $shiftB1->id, 'tanggal' => $day1->toDateString(),
            'has_kerugian' => false, 'kerugian_nilai' => 0, 'created_at' => $day1->copy()->setTime(21, 10),
        ]);
        ClosingStockItem::create(['closing_stock_id' => $csB1->id, 'ingredient_id' => $tisu->id, 'stok_awal' => 5, 'penjualan' => 0, 'stok_sistem' => 5, 'stok_real' => 6, 'selisih' => 1]);

        // Day 2 - Outlet A (ditutup): 2 Es Kopi tunai + Tisu rugi 1 (1 * 5000 = 5000)
        $shiftA2 = Shift::create([
            'outlet_id' => $this->outletA->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 200000,
            'opened_at' => $day2->copy()->setTime(8, 0), 'closed_at' => $day2->copy()->setTime(21, 0), 'status' => 'ditutup',
        ]);
        $ordA2 = Order::create([
            'outlet_id' => $this->outletA->id, 'shift_id' => $shiftA2->id, 'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-A2-1', 'queue_no' => 1, 'total' => 30000, 'payment_method' => 'tunai', 'status' => 'diambil',
            'created_at' => $day2->copy()->setTime(14, 0),
        ]);
        OrderItem::create(['order_id' => $ordA2->id, 'product_id' => $esKopi->id, 'qty' => 2, 'price' => 15000]);

        $csA2 = ClosingStock::create([
            'outlet_id' => $this->outletA->id, 'shift_id' => $shiftA2->id, 'tanggal' => $day2->toDateString(),
            'has_kerugian' => true, 'kerugian_nilai' => 5000, 'created_at' => $day2->copy()->setTime(20, 55),
        ]);
        ClosingStockItem::create(['closing_stock_id' => $csA2->id, 'ingredient_id' => $tisu->id, 'stok_awal' => 4, 'penjualan' => 0, 'stok_sistem' => 4, 'stok_real' => 3, 'selisih' => -1]);

        // Open shift hari ini: TIDAK boleh masuk hitungan (termasuk closing stock-nya jika ada)
        $openShift = Shift::create([
            'outlet_id' => $this->outletA->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 200000,
            'opened_at' => now()->setTime(8, 0), 'status' => 'berjalan',
        ]);
        $openOrd = Order::create([
            'outlet_id' => $this->outletA->id, 'shift_id' => $openShift->id, 'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-OPEN-1', 'queue_no' => 1, 'total' => 99000, 'payment_method' => 'tunai', 'status' => 'diambil',
            'created_at' => now(),
        ]);
        OrderItem::create(['order_id' => $openOrd->id, 'product_id' => $kopiHitam->id, 'qty' => 10, 'price' => 9900]);

        [$from, $to] = ProfitCalculationService::range('30_hari');
        $report = app(ProfitCalculationService::class)->build($from, $to);

        // Day 1: Outlet A (jual 20.000, HPP 3*2500=7.500, Margin 12.500, Ops closing sedotan 1*12.000=12.000, Laba 500)
        //        + Outlet B (jual 30.000, HPP 2*4500=9.000, Margin 21.000, Ops 0, Laba 21.000)
        // Day 1 total: Jual 50.000, HPP 16.500, Margin 33.500, Ops 12.000, Laba 21.500
        // Day 2: Outlet A (jual 30.000, HPP 2*4500=9.000, Margin 21.000, Ops closing tisu 1*5.000=5.000, Laba 16.000)
        // Grand Total: Jual 80.000, HPP 25.500, Margin 54.500, Ops 17.000, Laba 37.500
        $this->assertSame(2, $report['totals']['days_count']);
        $this->assertSame(3, $report['totals']['shift_count']);
        $this->assertSame(7, $report['totals']['qty']);
        $this->assertSame(1, $report['totals']['kupon_qty']);
        $this->assertEquals(80000.0, $report['totals']['harga_jual']);
        $this->assertEquals(25500.0, $report['totals']['hpp']);
        $this->assertEquals(54500.0, $report['totals']['margin']);
        $this->assertEquals(17000.0, $report['totals']['biaya_operasional']);
        $this->assertEquals(37500.0, $report['totals']['laba_bersih']);

        // Urutan tanggal terbaru dulu (Day 2, lalu Day 1)
        $this->assertSame($day2->toDateString(), $report['days'][0]['date']);
        $this->assertSame($day1->toDateString(), $report['days'][1]['date']);

        $d1 = $report['days'][1];
        $this->assertEquals(50000.0, $d1['harga_jual']);
        $this->assertEquals(16500.0, $d1['hpp']);
        $this->assertEquals(33500.0, $d1['margin']);
        $this->assertEquals(12000.0, $d1['biaya_operasional']);
        $this->assertEquals(21500.0, $d1['laba_bersih']);

        // Rincian per outlet dan per item pada Day 1
        $this->assertCount(2, $d1['outlets']);
        $alpha = $d1['outlets'][0];
        $this->assertSame('Outlet Alpha', $alpha['outlet_name']);
        $this->assertEquals(20000.0, $alpha['harga_jual']);
        $this->assertEquals(7500.0, $alpha['hpp']);
        $this->assertEquals(12500.0, $alpha['margin']);
        $this->assertEquals(12000.0, $alpha['biaya_operasional']);
        $this->assertEquals(500.0, $alpha['laba_bersih']);
        $this->assertSame('Kopi Hitam', $alpha['items'][0]['product_name']);
        $this->assertEquals(10000.0, $alpha['items'][0]['harga_menu']);
        $this->assertSame('Sedotan', $alpha['operational_items'][0]['ingredient_name']);
        $this->assertEquals(1.0, $alpha['operational_items'][0]['rugi_qty']);
        $this->assertEquals(12000.0, $alpha['operational_items'][0]['biaya_operasional']);

        // Uji UI Livewire: ringkasan total + baris harian + klik hari mengungkap per item per outlet + closing operational cost
        $this->actingAs($this->userWithRole('admin_pusat'));

        Livewire::test(PerhitunganLaba::class)
            ->assertSuccessful()
            ->assertSee('Rp80.000')
            ->assertSee('Rp25.500')
            ->assertSee('Rp54.500')
            ->assertSee('Rp17.000')
            ->assertSee('Rp37.500')
            ->assertDontSee('Kopi Hitam')
            ->call('toggleDay', $day1->toDateString())
            ->assertSee('Outlet Alpha')
            ->assertSee('Outlet Beta')
            ->assertSee('Kopi Hitam')
            ->assertSee('Sedotan')
            ->assertSee('Rp12.000')
            ->assertSee('Rp500')
            ->set('outletId', (string) $this->outletB->id)
            ->assertSee('Rp30.000')
            ->assertDontSee('Rp80.000')
            ->callAction('unduhExcel')
            ->assertFileDownloaded();

        $this->assertDatabaseHas('activity_logs', ['action' => 'export.table']);
    }
}
