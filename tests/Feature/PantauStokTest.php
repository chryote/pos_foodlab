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
use App\Services\Stk\InventoryLedgerService;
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
            ->assertDontSee('Lot & Kedaluwarsa')
            ->assertDontSee('Stok Gudang Pusat')
            ->assertSee('Outlet Alpha')
            ->assertSee('Susu UHT')
            ->assertSee('Outlet Beta')
            ->assertSee('Cup 12 oz')
            ->set('outletId', (string) $this->outletA->id)
            ->assertSee('Susu UHT')
            ->assertDontSee('Cup 12 oz')
            ->set('outletId', '')
            ->set('category', 'Kemasan')
            ->assertSee('Cup 12 oz')
            ->assertDontSee('Susu UHT')
            ->set('category', '')
            ->set('status', 'habis')
            ->assertSee('Cup 12 oz')
            ->assertDontSee('Susu UHT')
            ->set('status', 'menipis')
            ->assertSee('Susu UHT')
            ->assertDontSee('Cup 12 oz')
            ->set('status', 'semua')
            ->set('search', 'RM-DAI-001')
            ->assertSee('Susu UHT')
            ->assertDontSee('Cup 12 oz')
            ->call('resetFilters')
            ->assertSee('Susu UHT')
            ->assertSee('Cup 12 oz');

        // Hidden tabs fall back to stok_outlet
        $component->set('tab', 'lot_outlet')
            ->assertSet('tab', 'stok_outlet')
            ->assertDontSee('LOT-SUSU-1');

        $component->set('tab', 'stok_gudang')
            ->assertSet('tab', 'stok_outlet')
            ->assertDontSee('Stok gudang PT Produksi');

        // Tab mutasi + filters (outlet, movementType, search by code, date range)
        StockMovement::create([
            'outlet_id' => $this->outletB->id, 'ingredient_id' => $cup->id, 'type' => 'masuk_manual',
            'qty' => 100, 'ref_type' => 'admin_adjustment', 'ref_id' => $admin->id, 'created_at' => now()->subDays(5),
        ]);

        $component->set('tab', 'mutasi')
            ->assertSee('Penjualan Kasir')
            ->assertSee('INV-TEST-001')
            ->set('search', 'PK-CUP-012')
            ->assertSee('Cup 12 oz')
            ->assertDontSee('INV-TEST-001')
            ->set('search', '')
            ->set('movementType', 'keluar_penjualan')
            ->assertSee('INV-TEST-001')
            ->assertDontSee('Cup 12 oz')
            ->set('movementType', '')
            ->set('from', now()->subDay()->toDateString())
            ->set('to', now()->toDateString())
            ->assertSee('INV-TEST-001')
            ->assertDontSee('Cup 12 oz')
            ->call('resetFilters');

        // Tab closing + filters (outlet, onlyLoss, date range)
        $shiftB = Shift::create(['outlet_id' => $this->outletB->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now()->subDays(3), 'status' => 'ditutup', 'closed_at' => now()->subDays(3)]);
        ClosingStock::create(['outlet_id' => $this->outletB->id, 'shift_id' => $shiftB->id, 'tanggal' => today()->subDays(3), 'has_kerugian' => false, 'kerugian_nilai' => 0, 'created_at' => now()->subDays(3)]);

        $component->set('tab', 'closing')
            ->assertSee('Riwayat closing stock outlet (2 shift)')
            ->assertSee('Kasir Satu')
            ->assertSee('Rp4.000')
            ->assertSee('-200')
            ->assertSee('Sesuai sistem')
            ->set('onlyLoss', true)
            ->assertSee('Riwayat closing stock outlet (1 shift)')
            ->assertSee('Selisih kurang Rp4.000')
            ->assertDontSee('Sesuai sistem')
            ->set('onlyLoss', false)
            ->set('outletId', (string) $this->outletB->id)
            ->assertSee('Riwayat closing stock outlet (1 shift)')
            ->assertSee('Sesuai sistem')
            ->assertDontSee('Selisih kurang Rp4.000');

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
                'total_price' => 45000,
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
            'type' => 'masuk_manual', 'qty' => 1500, 'unit_cost' => 30, 'total_cost' => 45000, 'ref_type' => 'admin_adjustment',
        ]);
        $ledgerRow = app(InventoryLedgerService::class)->rows([
            'outlet_id' => $this->outletA->id,
            'ingredient_id' => $syrup->id,
        ])->firstWhere('incoming_unit', 1500);
        $this->assertEquals(30, $ledgerRow['incoming_price']);
        $this->assertEquals(45000, $ledgerRow['incoming_total']);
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

    public function test_admin_stock_quantity_accepts_integers_and_rejects_decimals_in_both_modes(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $ingredient = Ingredient::create([
            'code' => 'RM-INT-001', 'name' => 'Bubuk Cokelat', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 30, 'track_expiry' => false, 'is_active' => true,
        ]);

        $this->actingAs($admin);

        foreach ([
            ['mode' => 'add', 'reason' => 'stok_awal'],
            ['mode' => 'set', 'reason' => 'stock_opname'],
        ] as $case) {
            $baseData = [
                'outlet_id' => $this->outletA->id,
                'ingredient_id' => $ingredient->id,
                'mode' => $case['mode'],
                'reason' => $case['reason'],
            ];

            $invalidQty = $baseData + ['qty' => 100.5];
            $validData = $baseData + ['qty' => 100];

            if ($case['mode'] === 'add') {
                $invalidQty['total_price'] = 2500;
                $validData['total_price'] = 2500;
            }

            Livewire::test(PantauStok::class)
                ->callAction('inputStok', data: $invalidQty)
                ->assertHasActionErrors(['qty']);

            Livewire::test(PantauStok::class)
                ->callAction('inputStok', data: $validData)
                ->assertHasNoActionErrors();
        }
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

        Livewire::test(PantauStok::class)
            ->callAction('inputStok', data: [
                'outlet_id' => $this->outletA->id,
                'ingredient_id' => $milk->id,
                'mode' => 'add',
                'qty' => 500,
                'expiry_date' => now()->addDays(7)->toDateString(),
                'reason' => 'stok_awal',
            ])
            ->assertHasActionErrors(['total_price']);

        // Wajib tanggal kedaluwarsa saat menambah bahan track_expiry tanpa shelf_life_days
        Livewire::test(PantauStok::class)
            ->callAction('inputStok', data: [
                'outlet_id' => $this->outletA->id,
                'ingredient_id' => $milk->id,
                'mode' => 'add',
                'qty' => 500,
                'total_price' => 10000,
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
                'total_price' => 10000,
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

    public function test_all_three_tabs_paginate_and_reset_page_on_filter_change(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $kasir = User::create(['name' => 'Kasir Paginate', 'username' => 'kasir_pg', 'password' => 'secret', 'is_active' => true]);

        for ($i = 1; $i <= 18; $i++) {
            $code = sprintf('RM-PG-%03d', $i);
            $name = sprintf('Bahan Paginate %02d', $i);
            $ing = Ingredient::create(['code' => $code, 'name' => $name, 'category' => 'Bahan baku', 'unit' => 'unit', 'cost_per_unit' => 10, 'is_active' => true]);
            IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $ing->id, 'current_stock' => 100]);
            StockMovement::create([
                'outlet_id' => $this->outletA->id, 'ingredient_id' => $ing->id, 'type' => 'masuk_manual',
                'qty' => 10, 'ref_type' => 'admin_adjustment', 'ref_id' => $admin->id, 'created_at' => now()->subMinutes(20 - $i),
            ]);

            $shift = Shift::create(['outlet_id' => $this->outletA->id, 'kasir_id' => $kasir->id, 'modal_awal' => 100000, 'opened_at' => now()->subMinutes(20 - $i), 'status' => 'ditutup', 'closed_at' => now()->subMinutes(20 - $i)]);
            ClosingStock::create(['outlet_id' => $this->outletA->id, 'shift_id' => $shift->id, 'tanggal' => today(), 'has_kerugian' => $i === 1, 'kerugian_nilai' => $i === 1 ? 500 : 0, 'created_at' => now()->subMinutes(20 - $i)]);
        }

        $this->actingAs($admin);

        // 18 rows with perPage = 15 -> page 1 shows items 01..15, page 2 shows items 16..18
        $component = Livewire::test(PantauStok::class)
            ->set('perPage', 15)
            ->assertSee('Ketersediaan stok per outlet (18 baris)')
            ->assertSee('Bahan Paginate 01')
            ->assertDontSee('Bahan Paginate 18')
            ->call('gotoPage', 2, 'stokPage')
            ->assertSee('Bahan Paginate 18')
            ->assertDontSee('Bahan Paginate 01')
            // Changing filter resets page back to 1 so matching rows aren't hidden on page 2
            ->set('search', 'Bahan Paginate 01')
            ->assertSee('Bahan Paginate 01')
            ->call('resetFilters');

        // Mutasi tab pagination
        $component->set('tab', 'mutasi')
            ->assertSee('Riwayat mutasi stok outlet (18 catatan)')
            ->assertSee('Bahan Paginate 18')
            ->assertDontSee('Bahan Paginate 01')
            ->call('gotoPage', 2, 'mutasiPage')
            ->assertSee('Bahan Paginate 01')
            ->assertDontSee('Bahan Paginate 18');

        // Closing tab pagination
        $component->set('tab', 'closing')
            ->assertSee('Riwayat closing stock outlet (18 shift)')
            ->assertDontSee('Selisih kurang Rp500')
            ->call('gotoPage', 2, 'closingPage')
            ->assertSee('Selisih kurang Rp500');
    }
}
