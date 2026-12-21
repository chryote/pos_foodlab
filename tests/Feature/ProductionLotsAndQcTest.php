<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLot;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\WarehouseLotService;
use App\Services\Scm\WarehouseStockService;
use App\Support\QcChecklist;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** Tahap 1 SPV Produksi (2026-10-03): lot + kedaluwarsa + FEFO, batal batch, QC gagal & tindak lanjut. */
class ProductionLotsAndQcTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;

    private Outlet $outlet;

    private User $spv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'A']);
        $this->spv = User::create(['name' => 'SPV', 'username' => 'spv', 'password' => 'secret']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function milk(array $extra = []): Ingredient
    {
        return Ingredient::create(['name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30] + $extra);
    }

    private function approvedPo(Ingredient $ing, float $qty): PurchaseOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'menunggu_approval_spv', 'source' => 'manual']);
        $po->items()->create(['ingredient_id' => $ing->id, 'qty_diminta' => $qty]);
        app(PurchaseOrderService::class)->approve($po->fresh('items'), [], $this->spv);

        return $po->fresh();
    }

    /** Produksi selesai (opsional dengan kedaluwarsa eksplisit) → packing order menunggu. */
    private function produce(Ingredient $ing, float $qty, ?string $expiry = null, ?PurchaseOrder $po = null): array
    {
        $po ??= $this->approvedPo($ing, $qty);
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po->fresh(), $this->spv);
        $svc->finish($batch, [['ingredient_id' => $ing->id, 'qty_dihasilkan' => $qty, 'expiry_date' => $expiry]]);
        $packing = app(PackingOrderService::class)->start($batch->fresh(), $this->spv);

        return [$po, $batch->fresh(), $packing];
    }

    private function stock(Ingredient $ing): float
    {
        return (float) WarehouseStock::where('ingredient_id', $ing->id)->value('current_stock');
    }

    private function lotSum(Ingredient $ing): float
    {
        return (float) WarehouseStockLot::where('ingredient_id', $ing->id)->sum('qty_remaining');
    }

    // ---- lot & kedaluwarsa ------------------------------------------------

    public function test_finish_creates_lot_with_default_expiry_from_shelf_life_and_records_plan(): void
    {
        Carbon::setTestNow('2026-10-03 09:00:00');
        $milk = $this->milk();
        [, $batch] = $this->produce($milk, 800);

        $lot = WarehouseStockLot::where('ingredient_id', $milk->id)->first();
        $this->assertSame($batch->batch_no, $lot->lot_no);
        $this->assertSame('2026-11-02', $lot->expiry_date->toDateString());   // +30 hari
        $this->assertEquals(800, $lot->qty_remaining);

        $item = $batch->items()->first();
        $this->assertEquals(800, $item->qty_rencana);
        $this->assertSame('2026-11-02', $item->expiry_date->toDateString());
    }

    public function test_item_without_expiry_tracking_gets_lot_without_expiry_and_past_date_is_rejected(): void
    {
        $cup = Ingredient::create(['name' => 'Cup', 'unit' => 'unit']);
        [, $batch] = $this->produce($cup, 100);
        $this->assertNull(WarehouseStockLot::where('ingredient_id', $cup->id)->value('expiry_date'));

        $milk = $this->milk();
        $po = $this->approvedPo($milk, 50);
        $b = app(ProductionBatchService::class)->start($po, $this->spv);

        $this->expectException(RuntimeException::class);
        app(ProductionBatchService::class)->finish($b, [['ingredient_id' => $milk->id, 'qty_dihasilkan' => 50, 'expiry_date' => now()->subDay()->toDateString()]]);
    }

    public function test_packing_takes_earliest_expiry_lot_first_fefo_and_records_lots(): void
    {
        $milk = $this->milk();
        $lots = app(WarehouseLotService::class);
        $lots->receive($this->produksi->id, $milk->id, 500, 'LOT-LAMA', 'koreksi', now()->addDays(60));      // habis belakangan
        $lots->receive($this->produksi->id, $milk->id, 300, 'LOT-CEPAT', 'koreksi', now()->addDays(10));     // kedaluwarsa lebih cepat
        [, , $packing] = $this->produce($milk, 400, now()->addDays(90)->toDateString());                      // PO 400, lot baru paling lama

        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $milk->id, 'qty_dikemas' => 400]]);

        $this->assertEquals(0, WarehouseStockLot::where('lot_no', 'LOT-CEPAT')->value('qty_remaining'));     // 300 habis dulu
        $this->assertEquals(400, WarehouseStockLot::where('lot_no', 'LOT-LAMA')->value('qty_remaining'));    // sisa 100 dari lot berikutnya
        $this->assertEquals(400, WarehouseStockLot::whereNotIn('lot_no', ['LOT-LAMA', 'LOT-CEPAT'])->value('qty_remaining'));
        $this->assertEquals(800, $this->stock($milk));
        $this->assertEquals($this->stock($milk), $this->lotSum($milk));

        $item = $packing->fresh()->items()->first();
        $this->assertCount(2, $item->lots);
        $this->assertSame(now()->addDays(10)->toDateString(), $item->load('lots')->earliestExpiry()->toDateString());
    }

    public function test_stock_adjustment_keeps_lots_in_sync(): void
    {
        $milk = $this->milk();
        $this->produce($milk, 500, now()->addDays(20)->toDateString());

        // 500 ini dicadangkan batch yang belum dikemas → turun di bawahnya wajib dikonfirmasi (lihat ProduksiPerbaikanTest).
        app(WarehouseStockService::class)->adjust($milk, 430, 'rusak_susut', 'Bocor', $this->spv, null, true);
        $this->assertEquals(430, $this->stock($milk));
        $this->assertEquals(430, $this->lotSum($milk));

        app(WarehouseStockService::class)->adjust($milk, 600, 'stock_opname', null, $this->spv);
        $this->assertEquals(600, $this->lotSum($milk));
        $this->assertDatabaseHas('warehouse_stock_lots', ['ingredient_id' => $milk->id, 'source' => 'koreksi', 'qty_remaining' => 170]);
    }

    public function test_untracked_stock_row_is_reconciled_into_a_lot_when_packing(): void
    {
        $milk = $this->milk();
        WarehouseStock::create(['company_id' => $this->produksi->id, 'ingredient_id' => $milk->id, 'current_stock' => 100]);   // stok lama tanpa lot
        $this->produce($milk, 120);

        $packing = PackingOrder::first();
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $milk->id, 'qty_dikemas' => 120]]);

        $this->assertEquals(100, $this->stock($milk));
        $this->assertEquals(100, $this->lotSum($milk));   // stok lama tanpa lot tetap sinkron dengan jumlah lot
    }

    // ---- batal batch ------------------------------------------------------

    public function test_cancelling_a_running_batch_returns_po_to_order_masuk_and_allows_restart(): void
    {
        $milk = $this->milk();
        $po = $this->approvedPo($milk, 200);
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po, $this->spv);
        $this->assertSame('diproses_produksi', $po->fresh()->status);

        $svc->cancel($batch, $this->spv, 'kendala_alat', null);

        $this->assertSame('dibatalkan', $batch->fresh()->status);
        $this->assertSame('disetujui_spv', $po->fresh()->status);
        $this->assertFalse($po->fresh()->productionBatch()->exists());   // batch gugur tidak dihitung aktif
        $this->assertDatabaseHas('activity_logs', ['action' => 'production.cancelled']);

        $again = $svc->start($po->fresh(), $this->spv);                 // bisa dimulai lagi
        $this->assertSame('diproses', $again->status);
    }

    public function test_cancel_requires_valid_reason_and_only_running_batches(): void
    {
        $milk = $this->milk();
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($this->approvedPo($milk, 100), $this->spv);

        try {
            $svc->cancel($batch, $this->spv, 'lainnya', '  ');
            $this->fail('Alasan "Lainnya" tanpa keterangan harus ditolak.');
        } catch (RuntimeException) {
            $this->assertSame('diproses', $batch->fresh()->status);
        }

        $svc->finish($batch, [['ingredient_id' => $milk->id, 'qty_dihasilkan' => 100]]);
        $this->expectException(RuntimeException::class);
        $svc->cancel($batch->fresh(), $this->spv, 'salah_mulai', null);
    }

    // ---- QC gagal ---------------------------------------------------------

    private function packedBatch(Ingredient $ing, float $qty, ?PurchaseOrder $po = null): array
    {
        [$po, $batch, $packing] = $this->produce($ing, $qty, null, $po);
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $ing->id, 'qty_dikemas' => $qty]]);

        return [$po, $batch, $packing->fresh()];
    }

    public function test_qc_fail_requires_a_reason_and_records_it(): void
    {
        [, , $packing] = $this->packedBatch($this->milk(), 100);
        $svc = app(PackingOrderService::class);

        try {
            $svc->qc($packing, $this->spv, false, 'catatan', null, ['qc/a.png']);
            $this->fail('QC gagal tanpa alasan harus ditolak.');
        } catch (RuntimeException) {
            $this->assertSame('dikemas', $packing->fresh()->status);
        }

        $svc->qc($packing, $this->spv, false, null, 'label_salah', ['qc/a.png']);
        $this->assertSame('qc_gagal', $packing->fresh()->status);
        $this->assertSame('label_salah', $packing->fresh()->qc_fail_reason);
        $this->assertNotNull($packing->fresh()->qc_failed_at);
    }

    public function test_repack_does_not_touch_stock_and_is_limited_to_two_times(): void
    {
        $milk = $this->milk();
        [, , $packing] = $this->packedBatch($milk, 100);
        $svc = app(PackingOrderService::class);
        $stockBefore = $this->stock($milk);

        foreach ([1, 2] as $n) {
            $svc->qc($packing->fresh(), $this->spv, false, null, 'kemasan_rusak', ['qc/a.png']);
            $svc->repack($packing->fresh(), $this->spv, 'Ganti kemasan');
            $this->assertSame('dikemas', $packing->fresh()->status);
            $this->assertSame($n, $packing->fresh()->repack_count);
        }

        $this->assertEquals($stockBefore, $this->stock($milk));      // tidak dipotong lagi

        $svc->qc($packing->fresh(), $this->spv, false, null, 'kemasan_rusak', ['qc/a.png']);
        $this->expectException(RuntimeException::class);
        $svc->repack($packing->fresh(), $this->spv);                 // ke-3 ditolak
    }

    public function test_repacked_package_can_pass_qc_and_moves_po_forward(): void
    {
        [$po, , $packing] = $this->packedBatch($this->milk(), 100);
        $svc = app(PackingOrderService::class);

        $svc->qc($packing, $this->spv, false, null, 'jumlah_tidak_sesuai', ['qc/a.png']);
        $svc->repack($packing->fresh(), $this->spv);
        $svc->qc($packing->fresh(), $this->spv, true, null, null, ['qc/a.png'], QcChecklist::allChecked());

        $this->assertSame('qc_lolos', $packing->fresh()->status);
        $this->assertSame('dikemas', $po->fresh()->status);
    }

    public function test_destroy_sends_po_back_to_order_masuk_as_rework_and_new_batch_can_be_started(): void
    {
        $milk = $this->milk();
        [$po, $batch, $packing] = $this->packedBatch($milk, 100);
        $svc = app(PackingOrderService::class);
        $svc->qc($packing, $this->spv, false, null, 'produk_cacat', ['qc/a.png']);

        $stockBefore = $this->stock($milk);
        $svc->destroy($packing->fresh(), $this->spv, 'Dimusnahkan di gudang');

        $this->assertSame('dimusnahkan', $packing->fresh()->status);
        $this->assertSame('dimusnahkan', $batch->fresh()->status);
        $this->assertSame('disetujui_spv', $po->fresh()->status);
        $this->assertTrue($po->fresh()->isRework());
        $this->assertEquals($stockBefore, $this->stock($milk));

        $new = app(ProductionBatchService::class)->start($po->fresh(), $this->spv);   // tanpa approval ulang
        $this->assertSame('diproses', $new->status);
        $this->assertSame(2, ProductionBatch::where('purchase_order_id', $po->id)->count());
    }

    public function test_destroy_requires_a_note_and_a_failed_package(): void
    {
        [, , $packing] = $this->packedBatch($this->milk(), 100);
        $svc = app(PackingOrderService::class);

        try {
            $svc->destroy($packing, $this->spv, 'x');       // belum QC gagal
            $this->fail('Hanya paket QC gagal yang bisa dimusnahkan.');
        } catch (RuntimeException) {
        }

        $svc->qc($packing, $this->spv, false, null, 'produk_cacat', ['qc/a.png']);
        $this->expectException(RuntimeException::class);
        $svc->destroy($packing->fresh(), $this->spv, '   ');
    }
}
