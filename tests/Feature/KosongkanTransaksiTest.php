<?php

namespace Tests\Feature;

use App\Console\Commands\KosongkanTransaksi;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\PurchaseOrder;
use App\Models\Shift;
use App\Models\StockThreshold;
use App\Models\User;
use App\Services\Pos\DeliveryInvoiceService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ShipmentService;
use App\Support\QcChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `data:kosongkan-transaksi` (2026-10-05): kosongkan SEMUA transaksi, pertahankan master + konfigurasi + stok
 * (saldo & lot), tanpa membuat data yatim; dry-run bawaan; jaga production; opsi stok.
 */
class KosongkanTransaksiTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private User $spv;

    private User $kasir;

    private Ingredient $milk;

    private Ingredient $cup;

    private Ingredient $sugar;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        Company::create(['name' => 'PT Pengiriman', 'code' => 'PENGIRIMAN', 'type' => 'pengiriman']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A']);
        $this->spv = User::create(['name' => 'SPV', 'username' => 'spv', 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $this->spv->id, 'company_id' => $produksi->id, 'role' => 'spv_produksi', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30, 'transfer_price' => 10, 'min_stock_qty' => 3000, 'max_stock_qty' => 8000]);
        $this->cup = Ingredient::create(['code' => 'PK-CUP-016', 'name' => 'Cup', 'unit' => 'unit', 'transfer_price' => 500, 'min_stock_qty' => 500, 'max_stock_qty' => 1000]);
        $this->sugar = Ingredient::create(['code' => 'RM-GLA-001', 'name' => 'Gula', 'unit' => 'unit', 'transfer_price' => 5, 'min_stock_qty' => 100, 'max_stock_qty' => 200]);
    }

    /** Alur penuh lewat service asli: PO → batch → packing → QC → kirim → tiba → invoice diterima kasir (+ penjualan & shift). */
    private function seedFullFlow(): void
    {
        $ordered = [$this->milk->id => 1000, $this->cup->id => 200];
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-T1', 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        foreach ($ordered as $id => $qty) {
            $po->items()->create(['ingredient_id' => $id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty, 'unit_price' => 10]);
        }

        $prod = app(ProductionBatchService::class);
        $batch = $prod->start($po->fresh(), $this->spv);
        $prod->finish($batch, collect($ordered)->map(fn ($q, $id) => ['ingredient_id' => $id, 'qty_dihasilkan' => $q])->values()->all());
        $pack = app(PackingOrderService::class);
        $packing = $pack->start($batch->fresh(), $this->spv);
        $pack->pack($packing, collect($ordered)->map(fn ($q, $id) => ['ingredient_id' => $id, 'qty_dikemas' => $q])->values()->all());
        $pack->qc($packing->fresh(), $this->spv, true, null, null, ['qc/a.png'], QcChecklist::allChecked());
        $shipment = app(ShipmentService::class)->dispatch($packing->fresh(), $this->spv, 'JNE');
        app(ShipmentService::class)->markDelivered($shipment);

        $items = collect($ordered)->map(fn ($q, $id) => ['ingredient_id' => $id, 'qty_real' => $q, 'variance_reason' => null])->values()->all();
        app(DeliveryInvoiceService::class)->submit($this->outlet, $this->kasir, 'SJ-T1', $shipment->fresh()->id, $items, [], null);

        $shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 300000, 'opened_at' => now(), 'status' => 'berjalan']);
        Order::create(['outlet_id' => $this->outlet->id, 'shift_id' => $shift->id, 'kasir_id' => $this->kasir->id, 'invoice_no' => 'INV-T-1', 'queue_no' => 1, 'total' => 12000, 'payment_method' => 'tunai', 'status' => 'diproses']);

        // gula: stok manual di atas minimum; susu & cup di bawah minimum.
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->sugar->id, 'current_stock' => 5000]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'min_qty' => 3000, 'par_qty' => 8000]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->cup->id, 'min_qty' => 500, 'par_qty' => 1000]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->sugar->id, 'min_qty' => 100, 'par_qty' => 200]);
    }

    private function rows(string $t): int
    {
        return DB::table($t)->count();
    }

    /** @return array<string,int> */
    private function counts(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn ($t) => [$t => $this->rows($t)])->all();
    }

    /** Baris anak yang FK-nya menunjuk baris induk yang tidak ada. */
    private function orphans(): array
    {
        $out = [];
        $fks = DB::select('select table_name t, column_name c, referenced_table_name rt, referenced_column_name rc from information_schema.key_column_usage where table_schema = database() and referenced_table_name is not null');
        foreach ($fks as $fk) {
            $n = DB::selectOne("select count(*) n from `{$fk->t}` a left join `{$fk->rt}` b on a.`{$fk->c}` = b.`{$fk->rc}` where a.`{$fk->c}` is not null and b.`{$fk->rc}` is null")->n;
            if ($n > 0) {
                $out[] = "{$fk->t}.{$fk->c} -> {$fk->rt} ({$n})";
            }
        }

        return $out;
    }

    public function test_dry_run_changes_nothing_and_says_so(): void
    {
        $this->seedFullFlow();
        $before = $this->counts(array_merge(KosongkanTransaksi::CLEAR, KosongkanTransaksi::STOCK));

        $this->artisan('data:kosongkan-transaksi')->expectsOutputToContain('dry-run')->assertExitCode(0);

        $this->assertSame($before, $this->counts(array_keys($before)));
        $this->assertGreaterThan(0, $this->rows('purchase_orders'));
    }

    public function test_force_clears_every_transaction_and_keeps_master_config_and_stock_intact(): void
    {
        $this->seedFullFlow();

        $transactional = array_values(array_filter(KosongkanTransaksi::CLEAR, fn ($t) => Schema::hasTable($t)));
        foreach (['purchase_orders', 'production_batches', 'packing_orders', 'shipments', 'delivery_invoices', 'orders', 'shifts', 'stock_movements', 'warehouse_stock_movements'] as $t) {
            $this->assertGreaterThan(0, $this->rows($t), "fixture harus mengisi $t");
        }
        $kept = ['users', 'outlets', 'companies', 'ingredients', 'stock_thresholds', 'user_company_roles'];
        $keptBefore = $this->counts($kept);
        $stockBefore = $this->counts(KosongkanTransaksi::STOCK);
        $balanceBefore = [(float) DB::table('ingredient_stocks')->sum('current_stock'), (float) DB::table('warehouse_stocks')->sum('current_stock')];
        $lotsBefore = [(float) DB::table('outlet_stock_lots')->sum('qty_remaining'), (float) DB::table('warehouse_stock_lots')->sum('qty_remaining')];
        $this->assertGreaterThan(0, $stockBefore['outlet_stock_lots']);
        $this->assertGreaterThan(0, $stockBefore['warehouse_stock_lots']);

        $this->artisan('data:kosongkan-transaksi', ['--force' => true])->assertExitCode(0);

        foreach ($transactional as $t) {
            $this->assertSame(0, $this->rows($t), "$t harus kosong");
        }
        $this->assertSame($keptBefore, $this->counts($kept), 'master & konfigurasi tidak boleh berubah');
        $this->assertSame($stockBefore, $this->counts(KosongkanTransaksi::STOCK), 'baris stok tidak boleh berubah');
        $this->assertEquals($balanceBefore, [(float) DB::table('ingredient_stocks')->sum('current_stock'), (float) DB::table('warehouse_stocks')->sum('current_stock')]);
        $this->assertEquals($lotsBefore, [(float) DB::table('outlet_stock_lots')->sum('qty_remaining'), (float) DB::table('warehouse_stock_lots')->sum('qty_remaining')]);
        $this->assertSame(0, DB::table('outlet_stock_lots')->whereNotNull('delivery_invoice_id')->count(), 'lot tidak boleh menunjuk invoice yang dihapus');
        $this->assertSame(0, DB::table('warehouse_stock_lots')->whereNotNull('production_batch_id')->count(), 'lot tidak boleh menunjuk batch yang dihapus');
        $this->assertSame([], $this->orphans(), 'tidak boleh ada data yatim (FK menunjuk baris yang tidak ada)');
    }

    public function test_photos_of_deleted_documents_are_removed_but_client_feedback_files_stay(): void
    {
        Storage::disk('local')->put('qc/a.jpg', 'x');
        Storage::disk('local')->put('shipments/b.jpg', 'x');
        Storage::disk('local')->put('expenses/c.jpg', 'x');
        Storage::disk('local')->put('masukan/keep.png', 'x');
        Storage::disk('public')->put('receiving/d.png', 'x');
        Storage::disk('public')->put('returns/e.png', 'x');

        $this->artisan('data:kosongkan-transaksi', ['--force' => true])->assertExitCode(0);

        foreach (['qc/a.jpg', 'shipments/b.jpg', 'expenses/c.jpg'] as $f) {
            Storage::disk('local')->assertMissing($f);
        }
        foreach (['receiving/d.png', 'returns/e.png'] as $f) {
            Storage::disk('public')->assertMissing($f);
        }
        Storage::disk('local')->assertExists('masukan/keep.png');
    }

    public function test_top_up_raises_only_below_minimum_stock_to_par_with_matching_lots(): void
    {
        $this->seedFullFlow();
        $sugarBefore = (float) IngredientStock::where('ingredient_id', $this->sugar->id)->value('current_stock');

        $this->artisan('data:kosongkan-transaksi', ['--force' => true, '--naikkan-stok-ke-par' => true])->assertExitCode(0);

        $stock = fn (Ingredient $i) => (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $i->id)->value('current_stock');
        $this->assertSame(8000.0, $stock($this->milk), 'susu (di bawah minimum) naik ke par');
        $this->assertSame(1000.0, $stock($this->cup), 'cup (di bawah minimum) naik ke par');
        $this->assertSame($sugarBefore, $stock($this->sugar), 'gula (di atas minimum) tidak disentuh');

        // bahan berkedaluwarsa: saldo harus sama dengan jumlah lot, lot baru bersumber stok_awal berkedaluwarsa
        $this->assertSame(8000.0, (float) OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->milk->id)->sum('qty_remaining'));
        $lot = OutletStockLot::where('ingredient_id', $this->milk->id)->where('source', 'stok_awal')->first();
        $this->assertNotNull($lot);
        $this->assertSame('STOK-AWAL', $lot->lot_no);
        $this->assertNotNull($lot->expiry_date);
        $this->assertSame(0, OutletStockLot::where('ingredient_id', $this->cup->id)->count(), 'cup tidak berkedaluwarsa: tanpa lot');
        $this->assertSame(0, $this->rows('stock_movements'), 'riwayat mutasi tetap kosong');
        $this->assertSame([], $this->orphans());
    }

    public function test_including_stock_also_empties_balances_and_lots_but_keeps_thresholds(): void
    {
        $this->seedFullFlow();

        $this->artisan('data:kosongkan-transaksi', ['--force' => true, '--termasuk-stok' => true])->assertExitCode(0);

        foreach (KosongkanTransaksi::STOCK as $t) {
            $this->assertSame(0, $this->rows($t), "$t harus kosong dengan --termasuk-stok");
        }
        $this->assertSame(3, $this->rows('stock_thresholds'));
        $this->assertSame([], $this->orphans());
    }

    public function test_refuses_in_production_without_explicit_permission(): void
    {
        $this->seedFullFlow();
        app()->detectEnvironment(fn () => 'production');

        $this->artisan('data:kosongkan-transaksi', ['--force' => true])->expectsOutputToContain('Ditolak')->assertExitCode(1);

        $this->assertGreaterThan(0, $this->rows('purchase_orders'), 'tidak boleh ada yang terhapus');
    }
}
