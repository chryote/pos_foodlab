<?php

namespace Tests\Feature;

use App\Filament\Pages\OutletStockAdjustment;
use App\Filament\Pages\PantauStok;
use App\Filament\Pages\StockAlertSettings;
use App\Models\Brand;
use App\Models\ClosingStock;
use App\Models\ClosingStockItem;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletRestockOrder;
use App\Models\OutletStockLot;
use App\Models\ProductionSetting;
use App\Models\Shift;
use App\Models\StockCorrectionRequest;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\Dsh\ConsolidatedStockService;
use App\Services\Pos\StockCorrectionService;
use App\Services\Stk\InventoryLedgerService;
use App\Support\Documents;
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
        $this->assertSame('Stok Outlet', PantauStok::getNavigationLabel());

        foreach (['admin_pusat', 'manajer_holding', 'owner'] as $role) {
            $this->actingAs($this->user($role, $this->holding));
            $this->assertTrue(PantauStok::canAccess(), $role);
            $this->assertTrue(PantauStok::shouldRegisterNavigation(), $role);
            $this->assertTrue(StockAlertSettings::canAccess(), $role);
        }

        foreach ([
            ['spv_produksi', $this->produksi],
            ['spv_regional', $this->penjualan],
        ] as [$role, $company]) {
            $this->actingAs($this->user($role, $company));
            $this->assertFalse(PantauStok::canAccess(), $role);
            $this->assertFalse(PantauStok::shouldRegisterNavigation(), $role);
            $this->assertFalse(StockAlertSettings::canAccess(), $role);
        }

        $this->actingAs($this->user('admin_pusat', $this->holding));
        $this->get(StockAlertSettings::getUrl())
            ->assertOk()
            ->assertSee('Minta izin notifikasi')
            ->assertSee('Aktifkan suara alert stok');
    }

    public function test_consolidated_stock_tabs_show_outlet_stocks_movements_lots_warehouse_and_closing(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $kasir = User::create(['name' => 'Kasir Satu', 'username' => 'kasir1', 'password' => 'secret', 'is_active' => true]);

        $milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu UHT', 'category' => 'Bahan baku', 'unit' => 'unit', 'cost_per_unit' => 20, 'track_expiry' => true, 'is_active' => true, 'min_stock_qty' => 500, 'max_stock_qty' => 2000]);
        $cup = Ingredient::create(['code' => 'PK-CUP-012', 'name' => 'Cup 12 oz', 'category' => 'Kemasan', 'unit' => 'unit', 'cost_per_unit' => 500, 'track_expiry' => false, 'is_active' => true, 'min_stock_qty' => 50, 'max_stock_qty' => 200]);

        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'current_stock' => 250]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $cup->id, 'current_stock' => 0]);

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
            ->set('perPage', 100)
            ->assertSuccessful()
            ->assertDontSee('Lot & Kedaluwarsa')
            ->assertDontSee('Lot outlet kedaluwarsa')
            ->assertDontSee('Lot gudang segera ED')
            ->assertDontSee('Segera / lewat ED')
            ->assertDontSee('Stok Gudang Pusat')
            ->assertSee('Stok outlet habis')
            ->assertSee('Stok outlet menipis')
            ->assertSee('Kerugian closing (30 hari)')
            ->assertDontSee('Stok gudang kosong')
            ->assertSee('Outlet Alpha')
            ->assertSee('Susu UHT')
            ->assertSee('Outlet Beta')
            ->assertSet('stockOutletId', (string) $this->outletA->id)
            ->assertDontSee('Cup 12 oz')
            ->set('stockOutletId', (string) $this->outletB->id)
            ->assertSee('Cup 12 oz')
            ->assertDontSee('Susu UHT')
            ->set('category', 'Kemasan')
            ->assertSee('Cup 12 oz')
            ->set('category', '')
            ->set('status', 'habis')
            ->assertSee('Cup 12 oz')
            ->assertDontSee('Susu UHT')
            ->set('stockOutletId', (string) $this->outletA->id)
            ->set('status', 'menipis')
            ->assertSee('Susu UHT')
            ->assertDontSee('Cup 12 oz')
            ->set('status', 'semua')
            ->set('search', 'RM-DAI-001')
            ->assertSee('Susu UHT')
            ->assertDontSee('Cup 12 oz')
            ->call('resetFilters')
            ->assertSee('Susu UHT')
            ->assertDontSee('Cup 12 oz');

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

    public function test_outlet_stock_rows_require_a_registered_item_with_matching_brand(): void
    {
        $brandA = Brand::create(['name' => 'Brand Outlet A', 'is_active' => true]);
        $brandB = Brand::create(['name' => 'Brand Outlet B', 'is_active' => true]);
        $this->outletA->update(['brand_id' => $brandA->id]);
        $this->outletB->update(['brand_id' => $brandB->id]);

        $registeredA = Ingredient::create([
            'brand_id' => $brandA->id,
            'code' => 'BR-A-01',
            'name' => 'Item Terdaftar A',
            'unit' => 'unit',
            'is_active' => true,
        ]);
        $registeredB = Ingredient::create([
            'brand_id' => $brandB->id,
            'code' => 'BR-B-01',
            'name' => 'Item Terdaftar B',
            'unit' => 'unit',
            'is_active' => true,
        ]);
        $thresholdOnly = Ingredient::create([
            'brand_id' => $brandA->id,
            'code' => 'BR-A-02',
            'name' => 'Item Belum Terdaftar',
            'unit' => 'unit',
            'is_active' => true,
            'min_stock_qty' => 1,
            'max_stock_qty' => 10,
        ]);

        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $registeredA->id, 'current_stock' => 5]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $registeredB->id, 'current_stock' => 5]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $registeredB->id, 'current_stock' => 5]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $registeredA->id, 'current_stock' => 5]);

        $service = app(ConsolidatedStockService::class);

        $this->assertSame(
            [$registeredA->id],
            $service->outletStocks(['outlet_id' => $this->outletA->id])->pluck('ingredient_id')->all(),
        );
        $this->assertSame(
            [$registeredB->id],
            $service->outletStocks(['outlet_id' => $this->outletB->id])->pluck('ingredient_id')->all(),
        );
        $this->assertNotContains(
            $thresholdOnly->id,
            $service->outletStocks(['outlet_id' => $this->outletA->id])->pluck('ingredient_id')->all(),
        );
    }

    public function test_admin_pusat_can_input_initial_stock_and_adjust_outlet_stock(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $syrup = Ingredient::create([
            'code' => 'RM-SYR-001', 'name' => 'Sirup Caramel', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 30, 'track_expiry' => true, 'is_active' => true, 'min_stock_qty' => 500, 'max_stock_qty' => 2000,
        ]);
        $expiry = now()->addDays(30)->toDateString();

        $this->actingAs($admin);

        $input = Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->set('stockFormData.invoice_code', 'INVADD20261230')
            ->assertSee('Outlet Alpha')
            ->call('addIngredient', $syrup->id)
            ->assertSee('Sirup Caramel')
            ->set("rows.{$syrup->id}.qty", '1500')
            ->set("rows.{$syrup->id}.unit_price", '30')
            ->set("rows.{$syrup->id}.lot_no", 'AWAL-01')
            ->set("rows.{$syrup->id}.expiry_date", $expiry);

        $this->assertCount(1, $input->get('rows'));
        $this->assertCount(0, $input->instance()->availableIngredients());

        $input->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(PantauStok::getUrl());

        $this->assertEquals(1500.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $syrup->id)->value('current_stock'));
        $this->assertSame('500.0000', $syrup->fresh()->min_stock_qty);
        $this->assertSame('2000.0000', $syrup->fresh()->max_stock_qty);
        $this->assertDatabaseMissing('stock_thresholds', ['ingredient_id' => $syrup->id]);
        $this->assertDatabaseHas('outlet_stock_lots', [
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $syrup->id,
            'lot_no' => 'AWAL-01', 'source' => 'stok_awal', 'qty_remaining' => 1500,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $syrup->id,
            'type' => 'masuk_manual', 'qty' => 1500, 'unit_cost' => 30, 'total_cost' => 45000, 'ref_type' => 'admin_adjustment',
            'invoice_code' => 'INVADD20261230',
        ]);
        $ledgerRow = app(InventoryLedgerService::class)->rows([
            'outlet_id' => $this->outletA->id,
            'ingredient_id' => $syrup->id,
        ])->firstWhere('incoming_unit', 1500);
        $this->assertEquals(30, $ledgerRow['incoming_price']);
        $this->assertEquals(45000, $ledgerRow['incoming_total']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.stock_adjusted', 'user_id' => $admin->id]);

        $correction = Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->set('stockFormData.mode', 'set')
            ->set('stockFormData.invoice_code', 'INVKOREKSI01');

        $this->assertSame('1500', $correction->get("rows.{$syrup->id}.qty"));

        $correction
            ->set("rows.{$syrup->id}.qty", '1100')
            ->set('stockFormData.note', 'Opname mingguan')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(PantauStok::getUrl());

        // Koreksi admin belum berlaku sebelum disetujui Manajer Holding; batas min/max tetap global.
        $this->assertEquals(1500.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $syrup->id)->value('current_stock'));
        $this->assertSame('500.0000', $syrup->fresh()->min_stock_qty);
        $this->assertSame('2000.0000', $syrup->fresh()->max_stock_qty);
        $this->assertDatabaseMissing('stock_thresholds', ['ingredient_id' => $syrup->id]);
        $this->assertDatabaseHas('stock_correction_requests', [
            'outlet_id' => $this->outletA->id,
            'requested_by' => $admin->id,
            'status' => 'menunggu',
            'invoice_code' => 'INVKOREKSI01',
        ]);
        $this->assertDatabaseMissing('stock_movements', [
            'outlet_id' => $this->outletA->id,
            'ingredient_id' => $syrup->id,
            'type' => 'penyesuaian_admin',
        ]);

        // Disetujui oleh Manajer Holding → barulah stok, lot, dan mutasi berubah.
        $holding = $this->user('manajer_holding', $this->holding);
        $correctionRequest = StockCorrectionRequest::latest('id')->firstOrFail();
        app(StockCorrectionService::class)->approve($correctionRequest, $holding, 'Sesuai opname');

        $this->assertEquals(1100.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $syrup->id)->value('current_stock'));
        $this->assertEquals(1100.0, (float) OutletStockLot::where('outlet_id', $this->outletA->id)->where('ingredient_id', $syrup->id)->sum('qty_remaining'));
        $this->assertDatabaseHas('stock_movements', [
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $syrup->id,
            'type' => 'penyesuaian_admin', 'qty' => -400,
            'invoice_code' => 'INVKOREKSI01',
        ]);

        // Tab stok_outlet hanya menampilkan kolom ringkas; tab mutasi menampilkan + memfilter invoice_code.
        $this->actingAs($admin);
        Livewire::test(PantauStok::class)
            ->assertDontSee('INVKOREKSI01')
            ->set('tab', 'mutasi')
            ->assertSee('Penyesuaian Admin')
            ->assertSee('Admin: admin_pusat')
            ->assertSee('INVADD20261230')
            ->assertSee('INVKOREKSI01')
            ->set('search', 'INVADD20261230')
            ->assertSee('INVADD20261230')
            ->assertDontSee('INVKOREKSI01');
    }

    public function test_invoice_outlet_lists_posted_invoices_and_scopes_correction_to_invoice_items(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $invoiceTime = now()->startOfDay()->setTime(13, 34);
        $milk = Ingredient::create([
            'code' => 'RM-DAI-INV', 'name' => 'Susu Invoice', 'category' => 'Bahan baku',
            'unit' => 'ml', 'cost_per_unit' => 100, 'is_active' => true, 'min_stock_qty' => 20, 'max_stock_qty' => 100,
        ]);
        $cup = Ingredient::create([
            'code' => 'PK-CUP-INV', 'name' => 'Cup di invoice lain', 'category' => 'Kemasan',
            'unit' => 'unit', 'cost_per_unit' => 50, 'is_active' => true, 'min_stock_qty' => 10, 'max_stock_qty' => 100,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'current_stock' => 80]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $cup->id, 'current_stock' => 12]);

        $postedInvoice = DeliveryInvoice::create([
            'outlet_id' => $this->outletA->id,
            'invoice_no' => 'SJ-POSTED-001',
            'tanggal' => today(),
            'status' => 'disetujui',
            'stock_posted_at' => $invoiceTime,
        ]);
        DeliveryInvoiceItem::create([
            'delivery_invoice_id' => $postedInvoice->id,
            'ingredient_id' => $milk->id,
            'qty_kirim' => 100,
            'qty_real' => 100,
            'qty_posted' => 100,
            'unit_price' => 25,
        ]);
        $pendingInvoice = DeliveryInvoice::create([
            'outlet_id' => $this->outletA->id,
            'invoice_no' => 'SJ-PENDING-001',
            'tanggal' => today(),
            'status' => 'menunggu_approval',
        ]);
        DeliveryInvoiceItem::create([
            'delivery_invoice_id' => $pendingInvoice->id,
            'ingredient_id' => $cup->id,
            'qty_kirim' => 10,
            'qty_real' => 10,
        ]);
        $unpostedInvoice = DeliveryInvoice::create([
            'outlet_id' => $this->outletA->id,
            'invoice_no' => 'SJ-UNPOSTED-001',
            'tanggal' => today(),
            'status' => 'disetujui',
        ]);
        DeliveryInvoiceItem::create([
            'delivery_invoice_id' => $unpostedInvoice->id,
            'ingredient_id' => $cup->id,
            'qty_kirim' => 10,
            'qty_real' => 10,
        ]);
        StockMovement::create([
            'outlet_id' => $this->outletA->id,
            'ingredient_id' => $cup->id,
            'type' => 'masuk_manual',
            'qty' => 12,
            'unit_cost' => 50,
            'total_cost' => 600,
            'ref_type' => 'admin_adjustment',
            'ref_id' => $admin->id,
            'invoice_code' => 'INV00001',
            'created_at' => $invoiceTime,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $cup->id, 'current_stock' => 6]);
        StockMovement::create([
            'outlet_id' => $this->outletB->id,
            'ingredient_id' => $cup->id,
            'type' => 'masuk_manual',
            'qty' => 6,
            'ref_type' => 'admin_adjustment',
            'ref_id' => $admin->id,
            'invoice_code' => 'INV-BETA-002',
            'created_at' => $invoiceTime->copy()->subMinute(),
        ]);

        $this->actingAs($admin);

        $invoiceTab = Livewire::test(PantauStok::class)
            ->assertSet('invoiceOutletId', (string) $this->outletA->id)
            ->set('tab', 'invoice_outlet')
            ->assertSee('Invoice Outlet')
            ->assertSee('Invoice SJ-POSTED-001')
            ->assertSee('Invoice INV00001')
            ->assertSeeHtml('title="Invoice SJ-POSTED-001"')
            ->assertSeeHtml('line-clamp-2')
            ->assertSeeHtml('fi-section-header-after-ctn')
            ->assertSee('Jumlah')
            ->assertSee('Per Unit')
            ->assertDontSee('Jumlah Invoice')
            ->assertSee('13:34')
            ->assertSee('Susu Invoice')
            ->assertSee('Cup di invoice lain')
            ->assertSee('100 ml')
            ->assertSee('Rp25')
            ->assertSee('Rp2.500')
            ->assertSee('12')
            ->assertDontSee('12 unit')
            ->assertDontSee('10 unit')
            ->assertDontSee('100 unit')
            ->assertSee('Rp600')
            ->assertDontSee('80 ml')
            ->assertDontSee('SJ-PENDING-001')
            ->assertDontSee('SJ-UNPOSTED-001')
            ->assertSeeHtml('href="'.e(OutletStockAdjustment::getUrl([
                'outlet_id' => $this->outletA->id,
                'mode' => 'set',
                'reason' => 'stock_opname',
                'invoice_id' => $postedInvoice->id,
            ])).'"');
        $invoiceTab->assertSee('Outlet Beta')
            ->set('invoiceOutletId', (string) $this->outletB->id)
            ->assertSee('Invoice INV-BETA-002')
            ->assertSee('13:33')
            ->assertDontSee('Invoice INV00001');
        $this->get(OutletStockAdjustment::getUrl(['invoice_id' => $pendingInvoice->id]))
            ->assertNotFound();

        $correction = Livewire::withQueryParams([
            'outlet_id' => $this->outletA->id,
            'mode' => 'set',
            'reason' => 'stock_opname',
            'invoice_id' => $postedInvoice->id,
        ])->test(OutletStockAdjustment::class)
            ->assertSet('stockFormData.mode', 'set')
            ->assertSet('stockFormData.reason', 'stock_opname')
            ->assertSet('stockFormData.outlet_id', (string) $this->outletA->id)
            ->assertSee('Susu Invoice')
            ->assertDontSee('Cup di invoice lain')
            ->assertDontSee('Tambah bahan / item');

        $correction
            ->set("rows.{$cup->id}", [
                'ingredient_id' => $cup->id,
                'name' => 'Cup di invoice lain',
                'code' => 'PK-CUP-INV',
                'category' => 'Kemasan',
                'unit' => 'unit',
                'track_expiry' => false,
                'current_stock' => 12,
                'qty' => '1',
                'min_qty' => '0',
                'par_qty' => '1',
                'unit_price' => '50',
                'lot_no' => '',
                'expiry_date' => '',
            ])
            ->call('save')
            ->assertHasErrors(["rows.{$cup->id}.ingredient_id"]);

        $manualInvoiceCorrection = Livewire::withQueryParams([
            'outlet_id' => $this->outletA->id,
            'mode' => 'set',
            'reason' => 'stock_opname',
            'invoice_code' => 'INV00001',
        ])->test(OutletStockAdjustment::class)
            ->assertSet('stockFormData.mode', 'set')
            ->assertSee('Cup di invoice lain')
            ->assertDontSee('Susu Invoice')
            ->assertDontSee('Tambah bahan / item');

        $manualInvoiceCorrection
            ->set("rows.{$milk->id}", [
                'ingredient_id' => $milk->id,
                'name' => 'Susu Invoice',
                'code' => 'RM-DAI-INV',
                'category' => 'Bahan baku',
                'unit' => 'ml',
                'track_expiry' => false,
                'current_stock' => 80,
                'qty' => '1',
                'min_qty' => '0',
                'par_qty' => '1',
                'unit_price' => '100',
                'lot_no' => '',
                'expiry_date' => '',
            ])
            ->call('save')
            ->assertHasErrors(["rows.{$milk->id}.ingredient_id"]);
    }

    public function test_stock_limits_are_shared_and_cannot_be_changed_in_stock_adjustment(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $ingredient = Ingredient::create([
            'code' => 'RM-THR-001', 'name' => 'Biji Kopi', 'category' => 'Bahan baku',
            'unit' => 'kg', 'cost_per_unit' => 100, 'is_active' => true, 'min_stock_qty' => 10.25, 'max_stock_qty' => 100,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $ingredient->id, 'current_stock' => 80]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $ingredient->id, 'current_stock' => 5]);

        $this->actingAs($admin);

        $defaults = Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id);
        $this->assertSame(10.25, (float) $defaults->get("rows.{$ingredient->id}.min_qty"));
        $this->assertSame(100.0, (float) $defaults->get("rows.{$ingredient->id}.par_qty"));
        $this->assertSame('10.25', $defaults->get("rows.{$ingredient->id}.min_qty"));
        $this->assertSame('100', $defaults->get("rows.{$ingredient->id}.par_qty"));
        $defaults->set('stockFormData.mode', 'add')
            ->set('stockFormData.mode', 'set');
        $this->assertSame(10.25, (float) $defaults->get("rows.{$ingredient->id}.min_qty"));
        $this->assertSame(100.0, (float) $defaults->get("rows.{$ingredient->id}.par_qty"));

        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->set('stockFormData.mode', 'set')
            ->set("rows.{$ingredient->id}.min_qty", '20')
            ->set("rows.{$ingredient->id}.par_qty", '120')
            ->set("rows.{$ingredient->id}.qty", '81')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(PantauStok::getUrl());

        $this->assertSame(80.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $ingredient->id)->value('current_stock'));
        $this->assertSame('10.2500', $ingredient->fresh()->min_stock_qty);
        $this->assertSame('100.0000', $ingredient->fresh()->max_stock_qty);
        $this->assertDatabaseMissing('stock_thresholds', ['ingredient_id' => $ingredient->id]);
        $this->assertDatabaseHas('stock_correction_requests', [
            'outlet_id' => $this->outletA->id,
            'requested_by' => $admin->id,
            'status' => 'menunggu',
        ]);

        $holding = $this->user('manajer_holding', $this->holding);
        $correctionRequest = StockCorrectionRequest::latest('id')->firstOrFail();
        app(StockCorrectionService::class)->approve($correctionRequest, $holding);
        $this->assertSame(81.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $ingredient->id)->value('current_stock'));
        $this->assertSame('10.2500', $ingredient->fresh()->min_stock_qty);
        $this->assertSame('100.0000', $ingredient->fresh()->max_stock_qty);

        $outletB = Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletB->id);
        $this->assertSame('10.25', $outletB->get("rows.{$ingredient->id}.min_qty"));
        $this->assertSame('100', $outletB->get("rows.{$ingredient->id}.par_qty"));

        $unconfigured = Ingredient::create([
            'code' => 'RM-THR-002', 'name' => 'Cokelat Bubuk', 'category' => 'Bahan baku',
            'unit' => 'kg', 'cost_per_unit' => 80, 'is_active' => true,
        ]);

        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->call('addIngredient', $unconfigured->id)
            ->set("rows.{$unconfigured->id}.qty", '5')
            ->set("rows.{$unconfigured->id}.unit_price", '80')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(5.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $unconfigured->id)->value('current_stock'));
    }

    public function test_stock_threshold_command_updates_global_item_limits(): void
    {
        $ingredient = Ingredient::create([
            'code' => 'RM-THR-CLI', 'name' => 'Teh Hitam', 'category' => 'Bahan baku',
            'unit' => 'unit', 'is_active' => true,
        ]);

        $this->artisan('stk:set-threshold', [
            'ingredient' => $ingredient->id,
            'min' => 10,
            'max' => 100,
        ])->assertExitCode(0);

        $this->assertSame('10.0000', $ingredient->fresh()->min_stock_qty);
        $this->assertSame('100.0000', $ingredient->fresh()->max_stock_qty);
        $this->assertDatabaseMissing('stock_thresholds', ['ingredient_id' => $ingredient->id]);

        $this->artisan('stk:set-threshold', [
            'ingredient' => $ingredient->id,
            'min' => 100,
            'max' => 100,
        ])->assertExitCode(1);

        $this->assertSame('10.0000', $ingredient->fresh()->min_stock_qty);
        $this->assertSame('100.0000', $ingredient->fresh()->max_stock_qty);
    }

    public function test_stock_alerts_include_explicit_low_and_empty_statuses_and_ignore_inactive_items(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $lowStock = Ingredient::create([
            'code' => 'RM-ALERT-LOW', 'name' => 'Susu Menipis', 'category' => 'Bahan baku',
            'unit' => 'liter', 'cost_per_unit' => 20, 'is_active' => true, 'min_stock_qty' => 5, 'max_stock_qty' => 10,
        ]);
        $emptyStock = Ingredient::create([
            'code' => 'RM-ALERT-EMPTY', 'name' => 'Sirup Habis', 'category' => 'Bahan baku',
            'unit' => 'botol', 'cost_per_unit' => 30, 'is_active' => true,
        ]);
        $inactiveStock = Ingredient::create([
            'code' => 'RM-ALERT-INACTIVE', 'name' => 'Item Nonaktif', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 10, 'is_active' => false,
        ]);
        $inactiveOutletStock = Ingredient::create([
            'code' => 'RM-ALERT-OUTLET', 'name' => 'Item Outlet Nonaktif', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 10, 'is_active' => true,
        ]);

        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $lowStock->id, 'current_stock' => 2]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $emptyStock->id, 'current_stock' => 0]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $inactiveStock->id, 'current_stock' => 0]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $inactiveOutletStock->id, 'current_stock' => 0]);
        $this->outletB->update(['is_active' => false]);

        $this->actingAs($admin);

        $alerts = Livewire::test(PantauStok::class)->instance()->getLowStockAlerts();

        $this->assertSame(['habis', 'menipis'], array_column($alerts, 'status'));
        $this->assertSame($emptyStock->id, $alerts[0]['ingredient_id']);
        $this->assertNull($alerts[0]['minimum']);
        $this->assertSame($lowStock->id, $alerts[1]['ingredient_id']);
        $this->assertSame(5.0, $alerts[1]['minimum']);
    }

    public function test_low_stock_restock_creates_printable_invoice_without_updating_inventory(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $ingredient = Ingredient::create([
            'code' => 'RM-RESTOCK-01', 'name' => 'Kopi Arabika', 'category' => 'Bahan baku',
            'unit' => 'kg', 'cost_per_unit' => 25, 'is_active' => true, 'min_stock_qty' => 50, 'max_stock_qty' => 100,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $ingredient->id, 'current_stock' => 25]);
        IngredientStock::create(['outlet_id' => $this->outletB->id, 'ingredient_id' => $ingredient->id, 'current_stock' => 100]);
        StockMovement::create([
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $ingredient->id, 'type' => 'masuk_manual',
            'qty' => 10, 'unit_cost' => 15, 'total_cost' => 150, 'ref_type' => 'admin_adjustment',
            'ref_id' => 1, 'created_at' => now()->subDay(),
        ]);
        StockMovement::create([
            'outlet_id' => $this->outletA->id, 'ingredient_id' => $ingredient->id, 'type' => 'masuk_manual',
            'qty' => 15, 'unit_cost' => 20, 'total_cost' => 300, 'ref_type' => 'admin_adjustment',
            'ref_id' => 1, 'created_at' => now()->subHour(),
        ]);
        $unitIngredient = Ingredient::create([
            'code' => 'PK-CUP-RESTOCK', 'name' => 'Cup 10oz', 'category' => 'Kemasan',
            'unit' => 'unit', 'cost_per_unit' => 50, 'is_active' => true, 'min_stock_qty' => 20, 'max_stock_qty' => 100,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $unitIngredient->id, 'current_stock' => 100]);

        $this->actingAs($admin);

        $component = Livewire::test(PantauStok::class)
            ->assertSet('stockOutletId', (string) $this->outletA->id)
            ->assertSee('Bahan')
            ->assertSee('Kode')
            ->assertSee('Kategori')
            ->assertSee('Stok')
            ->assertSee('Min')
            ->assertSee('Max')
            ->assertSee('Order')
            ->assertSee('Status')
            ->assertSee('Kopi Arabika')
            ->assertSee('Cup 10oz')
            ->assertDontSee('100 unit')
            ->assertDontSee('20 unit')
            ->assertSeeHtml('aria-label="Pilih Kopi Arabika untuk re-stok"')
            ->assertSeeHtml('fi-checkbox-input')
            ->assertSeeHtml('aria-label="Jumlah order Kopi Arabika"')
            ->assertSeeHtml('ml-auto w-20')
            ->assertSeeHtml('value="75"');
        $component->assertDontSee('Print order &amp; invoice');
        $component->assertSeeHtmlInOrder([
            'aria-label="Jumlah order Kopi Arabika"',
            'value="75"',
            'disabled',
        ]);

        $this->assertCount(1, $component->instance()->getLowStockAlerts());
        $movementCount = StockMovement::query()->count();

        $component->call('checkLowStock')
            ->assertDispatched('stock-alerts-checked')
            ->call('toggleRestockItem', $ingredient->id)
            ->assertSet("restockQuantities.{$ingredient->id}", 75)
            ->call('openRestockConfirmation')
            ->assertDispatched('open-modal')
            ->assertSee('Tidak')
            ->assertSee('Ya, buat PDF')
            ->assertSee('Stok outlet tidak akan berubah.');

        $this->assertSame(25.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $ingredient->id)->value('current_stock'));
        $this->assertCount(1, $component->instance()->getLowStockAlerts());

        $component->call('confirmRestock')
            ->assertHasNoErrors();

        $order = OutletRestockOrder::query()->with('items')->sole();
        $printUrl = Documents::printUrl('outlet_restock', $order);
        $component->assertRedirect($printUrl);

        $this->assertSame(25.0, (float) IngredientStock::where('outlet_id', $this->outletA->id)->where('ingredient_id', $ingredient->id)->value('current_stock'));
        $this->assertCount(1, $component->instance()->getLowStockAlerts());
        $this->assertSame($movementCount, StockMovement::query()->count());
        $this->assertSame('INV', substr($order->invoice_code, 0, 3));
        $this->assertDatabaseHas('outlet_restock_order_items', [
            'outlet_restock_order_id' => $order->id,
            'ingredient_id' => $ingredient->id,
            'qty' => 75,
            'unit_price' => 20,
            'subtotal' => 1500,
        ]);
        $this->assertDatabaseMissing('stock_movements', [
            'outlet_id' => $this->outletA->id,
            'ingredient_id' => $ingredient->id,
            'invoice_code' => $order->invoice_code,
        ]);

        $this->get($printUrl)
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        Livewire::test(PantauStok::class)
            ->assertSee($order->invoice_code)
            ->assertSeeHtml('href="'.e($printUrl).'"')
            ->assertSee('Print');

        Livewire::test(OutletStockAdjustment::class)
            ->assertDontSee('Print order &amp; invoice');

        $html = view('pdf.outlet-restock', [
            'outlet' => $this->outletA,
            'companyName' => $this->penjualan->name,
            'invoiceCode' => $order->invoice_code,
            'issuedAt' => $order->created_at,
            'items' => $order->items->map(fn ($item): array => [
                'ingredient_code' => $item->ingredient_code,
                'ingredient_name' => $item->ingredient_name,
                'unit' => $item->unit,
                'qty' => (float) $item->qty,
                'unit_price' => (float) $item->unit_price,
                'total' => (float) $item->subtotal,
            ]),
            'total' => $order->total(),
        ])->render();
        $this->assertStringContainsString('PT Penjualan', $html);
        $this->assertStringNotContainsString('Penerima (Outlet)', $html);
    }

    public function test_adjustment_page_loads_active_outlet_rows_filters_selected_items_and_calculates_total(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $milk = Ingredient::create([
            'code' => 'RM-DAI-010', 'name' => 'Susu UHT Aktif', 'category' => 'Bahan baku',
            'unit' => 'ml', 'cost_per_unit' => 125, 'is_active' => true,
        ]);
        $inactive = Ingredient::create([
            'code' => 'RM-OLD-010', 'name' => 'Bahan Nonaktif', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 10, 'is_active' => false,
        ]);
        $newItem = Ingredient::create([
            'code' => 'PK-CUP-010', 'name' => 'Cup Baru', 'category' => 'Kemasan',
            'unit' => 'unit', 'cost_per_unit' => 50, 'is_active' => true,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'current_stock' => 8]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $inactive->id, 'current_stock' => 20]);
        StockMovement::create([
            'outlet_id' => $this->outletA->id,
            'ingredient_id' => $milk->id,
            'type' => 'masuk_manual',
            'qty' => 8,
            'unit_cost' => 80,
            'total_cost' => 640,
            'ref_type' => 'admin_adjustment',
            'ref_id' => $admin->id,
            'created_at' => now(),
        ]);

        $this->actingAs($admin);

        Livewire::test(PantauStok::class)
            ->set('stockOutletId', (string) $this->outletB->id)
            ->assertSeeHtml('href="'.e(OutletStockAdjustment::getUrl([
                'outlet_id' => $this->outletB->id,
                'mode' => 'add',
                'reason' => 'stok_awal',
            ])).'"');

        Livewire::withQueryParams([
            'outlet_id' => $this->outletB->id,
            'mode' => 'add',
            'reason' => 'stok_awal',
        ])->test(OutletStockAdjustment::class)
            ->assertSet('stockFormData.outlet_id', (string) $this->outletB->id);

        $this->get(OutletStockAdjustment::getUrl(['outlet_id' => $this->outletA->id]))
            ->assertOk()
            ->assertSee('Susu UHT Aktif')
            ->assertSee('input-koreksi-stok-outlet')
            ->assertSeeHtml('href="'.e(PantauStok::getUrl()).'"')
            ->assertSee('Stok Outlet');

        $this->get(PantauStok::getUrl())
            ->assertOk()
            ->assertSee(OutletStockAdjustment::getUrl(), false)
            ->assertSeeHtml('href="'.e(OutletStockAdjustment::getUrl([
                'outlet_id' => $this->outletA->id,
                'mode' => 'add',
                'reason' => 'stok_awal',
            ])).'"')
            ->assertSeeHtmlInOrder([
                'aria-label="Pilih Susu UHT Aktif untuk re-stok"',
                'Isi Min dan Max di Master Item terlebih dahulu.',
                'disabled',
            ]);

        Livewire::withQueryParams([
            'outlet_id' => $this->outletA->id,
            'mode' => 'add',
            'reason' => 'stok_awal',
        ])->test(OutletStockAdjustment::class)
            ->assertSet('stockFormData.outlet_id', (string) $this->outletA->id)
            ->assertSet('stockFormData.mode', 'add')
            ->assertSet('stockFormData.reason', 'stok_awal')
            ->assertSet('stockFormData.invoice_code', '');

        $component = Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->assertSee('Susu UHT Aktif')
            ->assertDontSee('Bahan Nonaktif');

        $this->assertCount(1, $component->get('rows'));
        $this->assertSame(8.0, (float) $component->get("rows.{$milk->id}.current_stock"));
        $this->assertSame('0', $component->get("rows.{$milk->id}.qty"));
        $this->assertSame('80', $component->get("rows.{$milk->id}.unit_price"));
        $this->assertSame([$newItem->id], $component->instance()->availableIngredients()->modelKeys());
        $this->assertSame([$newItem->id => 'PK-CUP-010 — Cup Baru (unit)'], $component->instance()->availableIngredientOptions());
        $ingredientSelect = $component->instance()->getSchema('ingredientPickerForm')->getComponents()[0];
        $this->assertTrue($ingredientSelect->isPreloaded());
        $this->assertSame([$newItem->id => 'PK-CUP-010 — Cup Baru (unit)'], $ingredientSelect->getOptions());

        $correction = Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->set('stockFormData.mode', 'set')
            ->assertSeeHtml('value="8"')
            ->assertSeeHtml('class="fi-input-wrp-label"')
            ->assertSeeHtml('id="stock-price-'.$milk->id.'"');
        $correction->assertDontSeeHtml('id="stock-min-'.$milk->id.'"')
            ->assertDontSeeHtml('id="stock-max-'.$milk->id.'"')
            ->assertDontSee('Tanggal kedaluwarsa');

        $this->assertSame('8', $correction->get("rows.{$milk->id}.qty"));
        $this->assertSame('80', $correction->get("rows.{$milk->id}.unit_price"));

        $component
            ->set("rows.{$milk->id}.qty", '2')
            ->set("rows.{$milk->id}.unit_price", '80')
            ->assertSee('Rp160')
            ->set('ingredientPickerData.ingredient_id', (string) $newItem->id)
            ->assertSet('ingredientPickerData.ingredient_id', null);

        $this->assertCount(2, $component->get('rows'));
        $this->assertCount(0, $component->instance()->availableIngredients());
        $this->assertSame([], $component->instance()->availableIngredientOptions());
        $ingredientSelect = $component->instance()->getSchema('ingredientPickerForm')->getComponents()[0];
        $this->assertSame([], $ingredientSelect->getOptions());
        $this->assertSame('Tidak ada bahan/item aktif yang tersedia untuk ditambahkan.', $ingredientSelect->getNoOptionsMessage());
        $this->assertSame('0', $component->get("rows.{$newItem->id}.qty"));
        $this->assertSame('50', $component->get("rows.{$newItem->id}.unit_price"));
        $component->assertDontSee('Jumlah yang ditambahkan Susu UHT Aktif')
            ->assertDontSee('Harga per unit Susu UHT Aktif');
        $component->assertSeeHtml('id="stock-qty-'.$newItem->id.'"')
            ->assertSeeHtml('fi-input-wrp-suffix fi-input-wrp-suffix-has-label');
    }

    public function test_adjustment_ingredient_picker_only_returns_active_ingredients_for_outlet_brand(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $outletBrand = Brand::create(['name' => 'Brand Outlet', 'is_active' => true]);
        $otherBrand = Brand::create(['name' => 'Brand Lain', 'is_active' => true]);
        $this->outletA->update(['brand_id' => $outletBrand->id]);

        $ownedIngredient = Ingredient::create([
            'brand_id' => $outletBrand->id,
            'code' => 'OWN-001',
            'name' => 'Bahan Brand Outlet',
            'category' => 'Bahan baku',
            'unit' => 'unit',
            'cost_per_unit' => 100,
            'is_active' => true,
        ]);
        $otherBrandIngredient = Ingredient::create([
            'brand_id' => $otherBrand->id,
            'code' => 'OTHER-001',
            'name' => 'Bahan Brand Lain',
            'category' => 'Bahan baku',
            'unit' => 'unit',
            'cost_per_unit' => 100,
            'is_active' => true,
        ]);
        Ingredient::create([
            'code' => 'INACTIVE-001',
            'name' => 'Bahan Nonaktif',
            'category' => 'Bahan baku',
            'unit' => 'unit',
            'cost_per_unit' => 100,
            'is_active' => false,
        ]);

        $this->actingAs($admin);

        $component = Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id);

        $this->assertSame(
            [$ownedIngredient->id],
            $component->instance()->availableIngredients()->modelKeys(),
        );
        $this->assertSame(
            [$ownedIngredient->id => 'OWN-001 — Bahan Brand Outlet (unit)'],
            $component->instance()->availableIngredientOptions(),
        );
        $this->assertSame(
            [],
            $component->instance()->availableIngredients('OTHER-001')->modelKeys(),
        );

        $component
            ->call('addIngredient', $otherBrandIngredient->id)
            ->assertHasErrors(['ingredientPickerData.ingredient_id']);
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
            'add',
            'set',
        ] as $case) {
            $invalidQuantity = $case === 'set' ? '50.5' : '100.5';
            $validQuantity = $case === 'set' ? '50' : '100';

            $invalid = Livewire::test(OutletStockAdjustment::class)
                ->set('stockFormData.outlet_id', (string) $this->outletA->id)
                ->call('addIngredient', $ingredient->id)
                ->set('stockFormData.mode', $case)
                ->set("rows.{$ingredient->id}.qty", $invalidQuantity)
                ->set("rows.{$ingredient->id}.unit_price", '25');

            $invalid->call('save')->assertHasErrors(["rows.{$ingredient->id}.qty"]);

            $valid = Livewire::test(OutletStockAdjustment::class)
                ->set('stockFormData.outlet_id', (string) $this->outletA->id)
                ->call('addIngredient', $ingredient->id)
                ->set('stockFormData.mode', $case)
                ->set("rows.{$ingredient->id}.qty", $validQuantity)
                ->set("rows.{$ingredient->id}.unit_price", '25');

            $valid->call('save')
                ->assertHasNoErrors()
                ->assertRedirect(PantauStok::getUrl());
        }
    }

    public function test_admin_stock_input_saves_without_expiry_and_restricts_read_only_management(): void
    {
        $admin = $this->user('admin_pusat', $this->holding);
        $manager = $this->user('manajer_holding', $this->holding);
        $owner = $this->user('owner', $this->holding);
        $milk = Ingredient::create([
            'code' => 'RM-DAI-009', 'name' => 'Susu Segar', 'category' => 'Bahan baku',
            'unit' => 'unit', 'cost_per_unit' => 25, 'track_expiry' => true, 'is_active' => true,
        ]);
        IngredientStock::create(['outlet_id' => $this->outletA->id, 'ingredient_id' => $milk->id, 'current_stock' => 200]);

        $this->actingAs($admin);

        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->call('addIngredient', $milk->id)
            ->set("rows.{$milk->id}.qty", '500')
            ->set("rows.{$milk->id}.unit_price", null)
            ->call('save')
            ->assertHasErrors(["rows.{$milk->id}.unit_price"]);

        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->call('addIngredient', $milk->id)
            ->set("rows.{$milk->id}.qty", '500')
            ->set("rows.{$milk->id}.unit_price", '25')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(OutletStockLot::where('outlet_id', $this->outletA->id)
            ->where('ingredient_id', $milk->id)
            ->latest('id')
            ->value('expiry_date'));

        // Wajib keterangan saat alasan = lainnya
        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->call('addIngredient', $milk->id)
            ->set("rows.{$milk->id}.qty", '500')
            ->set("rows.{$milk->id}.unit_price", '25')
            ->set("rows.{$milk->id}.expiry_date", now()->addDays(7)->toDateString())
            ->set('stockFormData.reason', 'lainnya')
            ->set('stockFormData.note', '')
            ->call('save')
            ->assertHasErrors(['stockFormData.note']);

        // Kode invoice harus alfanumerik (huruf dan angka saja)
        Livewire::test(OutletStockAdjustment::class)
            ->set('stockFormData.outlet_id', (string) $this->outletA->id)
            ->call('addIngredient', $milk->id)
            ->set('stockFormData.invoice_code', 'INV-001')
            ->set("rows.{$milk->id}.qty", '500')
            ->set("rows.{$milk->id}.unit_price", '25')
            ->set("rows.{$milk->id}.expiry_date", now()->addDays(7)->toDateString())
            ->call('save')
            ->assertHasErrors(['stockFormData.invoice_code']);

        // Manajer Holding memiliki akses setara Admin Pusat; Owner tetap read-only (tidak melihat tombol & ditolak 403).
        $this->actingAs($manager);
        Livewire::test(PantauStok::class)
            ->assertActionVisible('inputStok');
        Livewire::test(OutletStockAdjustment::class)->assertOk();

        $this->actingAs($owner);
        Livewire::test(PantauStok::class)
            ->assertActionHidden('inputStok')
            ->assertDontSee('Koreksi');

        Livewire::test(OutletStockAdjustment::class)->assertForbidden();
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
            ->assertSee('Ketersediaan stok Outlet Alpha (18 bahan)')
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
