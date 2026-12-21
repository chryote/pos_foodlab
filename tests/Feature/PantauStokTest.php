<?php

namespace Tests\Feature;

use App\Filament\Pages\PantauStok;
use App\Models\ClosingStock;
use App\Models\ClosingStockItem;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\ProductionSetting;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\StockThreshold;
use App\Models\User;
use App\Models\WarehouseStock;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class PantauStokTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $produksi;

    private Company $penjualan;

    private Outlet $outletA;

    private Outlet $outletB;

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
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $u->id, 'company_id' => $company->id, 'role' => $role,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $u;
    }

    public function test_navigation_is_under_master_data_and_restricted_to_management_roles(): void
    {
        $this->assertSame('Master Data', PantauStok::getNavigationGroup());

        foreach (['admin_pusat', 'manajer_holding', 'owner'] as $role) {
            $this->actingAs($this->user($role, $this->holding));
            $this->assertTrue(PantauStok::canAccess(), $role);
            $this->assertTrue(PantauStok::shouldRegisterNavigation(), $role);
        }

        foreach ([
            ['spv_produksi', $this->produksi],
            ['spv_regional', $this->penjualan],
        ] as [$role, $company]) {
            $this->actingAs($this->user($role, $company));
            $this->assertFalse(PantauStok::canAccess(), $role);
            $this->assertFalse(PantauStok::shouldRegisterNavigation(), $role);
        }
    }

    public function test_consolidated_stock_tabs_show_outlet_stocks_movements_lots_warehouse_and_closing(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $kasir = User::create(['name' => 'Kasir Satu', 'username' => 'kasir1', 'password' => 'secret', 'is_active' => true]);

        $milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu UHT', 'category' => 'Bahan baku', 'unit' => 'unit', 'cost_per_unit' => 20, 'track_expiry' => true, 'is_active' => true]);
        $cup = Ingredient::create(['code' => 'PK-CUP-012', 'name' => 'Cup 12 oz', 'category' => 'Kemasan', 'unit' => 'unit', 'cost_per_unit' => 500, 'track_expiry' => false, 'is_active' => true]);

        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'current_stock' => 250]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $cup->id, 'current_stock' => 0]);

        StockThreshold::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'min_qty' => 500, 'par_qty' => 2000]);
        StockThreshold::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $cup->id, 'min_qty' => 50, 'par_qty' => 200]);

        OutletStockLot::create([
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'lot_no' => 'LOT-SUSU-1',
            'source' => 'pengiriman', 'expiry_date' => now()->addDays(2)->toDateString(),
            'qty_received' => 1000, 'qty_remaining' => 250, 'received_at' => now()->subDay(),
        ]);

        $shift = Shift::create(['outlet_id' => $this->outletA->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'ditutup', 'closed_at' => now()]);
        $order = Order::create(['outlet_id' => $this->outletA->id, 'shift_id' => $shift->id, 'kasir_id' => $kasir->id, 'invoice_no' => 'INV-TEST-001', 'queue_no' => 1, 'total' => 16000, 'payment_method' => 'tunai', 'status' => 'diambil', 'created_at' => now()]);

        StockMovement::create([
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'type' => 'keluar_penjualan',
            'qty' => -120, 'ref_type' => 'orders', 'ref_id' => $order->id, 'created_at' => now(),
        ]);

        WarehouseStock::create(['company_id' => $this->produksi->id, 'ingredient_id' => $milk->id, 'current_stock' => 5000]);
        ProductionSetting::create(['ingredient_id' => $milk->id, 'min_stock_qty' => 1000, 'target_daily_qty' => 2000]);

        $closing = ClosingStock::create(['outlet_id' => $this->outletA->id, 'shift_id' => $shift->id, 'tanggal' => today(), 'has_kerugian' => true, 'kerugian_nilai' => 4000, 'created_at' => now()]);
        ClosingStockItem::create(['closing_stock_id' => $closing->id, 'ingredient_id' => $milk->id, 'stok_sistem' => 450, 'stok_real' => 250, 'selisih' => -200]);

        $this->actingAs($admin);

        $component = Livewire::test(PantauStok::class)
            ->assertSuccessful()
            ->assertSee('Outlet Alpha')
            ->assertSee('Susu UHT')
            ->assertSee('Outlet Beta')
            ->assertSee('Cup 12 oz')
            ->set('outletId', (string) $this->outletA->id)
            ->assertSee('Susu UHT')
            ->assertDontSee('Cup 12 oz');

        $component->set('outletId', '')
            ->set('tab', 'mutasi')
            ->assertSee('Penjualan Kasir')
            ->assertSee('INV-TEST-001');

        $component->set('tab', 'lot_outlet')
            ->assertSee('LOT-SUSU-1');

        $component->set('tab', 'stok_gudang')
            ->assertSee('Susu UHT')
            ->assertSee('5.000');

        $component->set('tab', 'closing')
            ->assertSee('Kasir Satu')
            ->assertSee('Rp4.000')
            ->assertSee('-200');

        $component->callAction('unduhExcel');
        $this->assertDatabaseHas('activity_logs', ['action' => 'export.table']);
    }

    public function test_admin_pusat_can_input_initial_stock_and_adjust_outlet_stock(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $syrup = Ingredient::create([
            'code' => 'RM-SYR-001', 'name' => 'Sirup Caramel', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 30, 'track_expiry' => true, 'is_active' => true,
        ]);
        $expiry = now()->addDays(30)->toDateString();

        $this->actingAs($admin);

        // 1. Input stok awal untuk outlet yang belum punya baris ingredient_stocks
        Livewire::test(PantauStok::class)
            ->callAction('inputStok', data: [
                'outlet_id' => $this->outletA->id,
                'ingredient_id' => $syrup->id,
                'mode' => 'add',
                'qty' => 1500,
                'lot_no' => 'AWAL-01',
                'expiry_date' => $expiry,
                'reason' => 'stok_awal',
                'note' => 'Stok pembukaan outlet',
            ])
            ->assertHasNoActionErrors();

        $this->assertEquals(1500.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $syrup->id)->value('current_stock'));
        $this->assertDatabaseHas('outlet_stock_lots', [
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $syrup->id,
            'lot_no' => 'AWAL-01', 'source' => 'stok_awal', 'qty_remaining' => 1500,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $syrup->id,
            'type' => 'masuk_manual', 'qty' => 1500, 'ref_type' => 'admin_adjustment',
        ]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.stock_adjusted', 'user_id' => $admin->id]);

        // 2. Koreksi stok turun via openAdjust (mode = set)
        Livewire::test(PantauStok::class)
            ->call('openAdjust', $this->outletA->id, $syrup->id)
            ->set('mountedActions.0.data.qty', 1100)
            ->set('mountedActions.0.data.reason', 'stock_opname')
            ->set('mountedActions.0.data.note', 'Opname mingguan')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertEquals(1100.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $syrup->id)->value('current_stock'));
        $this->assertEquals(1100.0, (float) OutletStockLot::where('outlet_id', $this->outletA->id)->where('ingredient_id', $syrup->id)->sum('qty_remaining'));
        $this->assertDatabaseHas('stock_movements', [
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $syrup->id,
            'type' => 'penyesuaian_admin', 'qty' => -400,
        ]);

        // Tab mutasi menampilkan Penyesuaian Admin + referensi admin
        Livewire::test(PantauStok::class)
            ->set('tab', 'mutasi')
            ->assertSee('Penyesuaian Admin')
            ->assertSee('Admin: admin_pusat');
    }

    public function test_admin_stock_input_validates_expiry_note_and_restricts_read_only_management(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $manager = $this->user('manajer_holding', $this->holding);
        $milk = Ingredient::create([
            'code' => 'RM-DAI-009', 'name' => 'Susu Segar', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 25, 'track_expiry' => true, 'is_active' => true,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'current_stock' => 200]);

        $this->actingAs($admin);

        // Wajib tanggal kedaluwarsa saat menambah bahan track_expiry tanpa shelf_life_days
        Livewire::test(PantauStok::class)
            ->callAction('inputStok', data: [
                'outlet_id' => $this->outletA->id,
                'ingredient_id' => $milk->id,
                'mode' => 'add',
                'qty' => 500,
                'expiry_date' => null,
                'reason' => 'stok_awal',
            ])
            ->assertHasActionErrors(['expiry_date']);

        // Wajib keterangan saat alasan = lainnya
        Livewire::test(PantauStok::class)
            ->callAction('inputStok', data: [
                'outlet_id' => $this->outletA->id,
                'ingredient_id' => $milk->id,
                'mode' => 'add',
                'qty' => 500,
                'expiry_date' => now()->addDays(7)->toDateString(),
                'reason' => 'lainnya',
                'note' => '',
            ])
            ->assertHasActionErrors(['note']);

        // Manajer Holding & Owner tetap read-only (tidak melihat tombol & ditolak 403)
        $this->actingAs($manager);
        Livewire::test(PantauStok::class)
            ->assertActionHidden('inputStok')
            ->assertDontSee('Koreksi')
            ->call('openAdjust', $this->outletA->id, $milk->id)
            ->assertForbidden();
    }
}
