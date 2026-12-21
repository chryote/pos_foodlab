<?php

namespace Tests\Feature;

use App\Filament\Pages\PantauScm;
use App\Filament\Resources\DeliveryInvoices\Pages\ListDeliveryInvoices;
use App\Filament\Resources\DeliveryInvoices\Pages\ViewDeliveryInvoice;
use App\Filament\Resources\DeliveryInvoices\Tables\DeliveryInvoicesTable;
use App\Filament\Resources\ReceivingClaims\Pages\ListReceivingClaims;
use App\Filament\Resources\ReceivingClaims\ReceivingClaimResource;
use App\Filament\Support\BatchStage;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Dsh\PoTimelineService;
use App\Services\Dsh\ProductionReportService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Pos\DeliveryInvoiceService;
use App\Services\Pos\OutletLotService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\ShipmentService;
use App\Support\PoStatus;
use App\Support\QcChecklist;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Alur penerimaan barang di outlet (2026-10-03): status PO tiba → diterima_outlet → diterima, persetujuan
 * berdasarkan PENGECUALIAN (sah otomatis tanpa selisih; kurang → stok naik sesuai yang ada + Pusat menetapkan
 * penanggung; lebih → bagian lebih ditahan; manual → menunggu Pusat), cek ulang, lini masa, dan label.
 */
class PenerimaanBarangTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;

    private Company $holding;

    private Outlet $outlet;

    private User $spv;

    private User $admin;

    private User $kasir;

    private Ingredient $milk;

    private Ingredient $cup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        Company::create(['name' => 'PT Pengiriman', 'code' => 'PENGIRIMAN', 'type' => 'pengiriman']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A']);
        $this->spv = $this->companyUser('spv_produksi', $this->produksi);
        $this->admin = $this->companyUser('admin_pusat', $this->holding);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30, 'transfer_price' => 10]);
        $this->cup = Ingredient::create(['code' => 'PK-CUP-016', 'name' => 'Cup', 'unit' => 'unit', 'transfer_price' => 500]);
    }

    private function companyUser(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function svc(): DeliveryInvoiceService
    {
        return app(DeliveryInvoiceService::class);
    }

    /**
     * PO → batch → paket → QC lolos → dikirim → tiba. Kembali [po, shipment].
     *
     * @return array{0: PurchaseOrder, 1: Shipment}
     */
    private function arrived(array $ordered): array
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);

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

        return [$po->fresh(), $shipment->fresh()];
    }

    private function receive(Shipment $shipment, array $real, array $reasons = [], array $photos = [], ?string $note = null, string $no = 'SJ-1'): DeliveryInvoice
    {
        $items = collect($real)->map(fn ($q, $id) => ['ingredient_id' => $id, 'qty_real' => $q, 'variance_reason' => $reasons[$id] ?? null])->values()->all();

        return $this->svc()->submit($this->outlet, $this->kasir, $no, $shipment->id, $items, $photos, $note);
    }

    private function stock(Ingredient $i): float
    {
        return (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $i->id)->value('current_stock');
    }

    private function lotSum(Ingredient $i): float
    {
        return (float) OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $i->id)->sum('qty_remaining');
    }

    private function expectFailure(callable $fn, string $contains): void
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }

        $this->fail("Harus ditolak dengan pesan berisi: {$contains}");
    }

    // ---- status PO sepanjang jalur ---------------------------------------

    public function test_po_status_moves_dikirim_then_tiba_and_qc_pass_time_is_recorded(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 100]);

        $this->assertSame('tiba', $po->status);
        $this->assertSame('terkirim', $shipment->status);
        $this->assertNotNull($shipment->packingOrder->qc_passed_at);
    }

    // ---- tanpa selisih: sah otomatis --------------------------------------

    public function test_exact_receipt_is_valid_automatically_and_posts_stock_immediately(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400, $this->cup->id => 50]);

        $invoice = $this->receive($shipment, [$this->milk->id => 400, $this->cup->id => 50]);

        $this->assertSame('disetujui', $invoice->status);
        $this->assertSame('otomatis', $invoice->validation);
        $this->assertNull($invoice->approved_by);
        $this->assertSame('diterima', $po->fresh()->status);
        $this->assertEquals(400, $this->stock($this->milk));
        $this->assertEquals(400, $this->lotSum($this->milk));                                                   // item berkedaluwarsa → lot bertanggal
        $this->assertEquals(50, $this->stock($this->cup));
        $this->assertEquals(400, $invoice->items->firstWhere('ingredient_id', $this->milk->id)->qty_posted);
        $this->assertNotNull($invoice->stock_posted_at);
        $this->assertNotNull(OutletStockLot::where('ingredient_id', $this->milk->id)->whereNotNull('expiry_date')->first());
        $this->assertNotNull(ActivityLog::where('action', 'invoice.auto_validated')->first());
    }

    public function test_tolerance_setting_lets_small_differences_pass_without_review(): void
    {
        config(['penerimaan.tolerance' => 5]);
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);

        $invoice = $this->receive($shipment, [$this->milk->id => 397]);                                         // kurang 3 ≤ toleransi 5

        $this->assertSame('otomatis', $invoice->validation);
        $this->assertSame('diterima', $po->fresh()->status);
        $this->assertEquals(397, $this->stock($this->milk));
    }

    // ---- kurang -----------------------------------------------------------

    public function test_shortage_posts_what_arrived_and_waits_for_pusat_to_assign_responsibility(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);

        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'hilang_di_jalan'], ['receiving/a.png']);

        $this->assertSame('menunggu_approval', $invoice->status);
        $this->assertNull($invoice->validation);
        $this->assertSame('diterima_outlet', $po->fresh()->status);
        $this->assertEquals(380, $this->stock($this->milk));                                                    // stok mengikuti kenyataan fisik
        $this->assertTrue($invoice->hasShortage());

        $this->expectFailure(fn () => $this->svc()->approve($invoice->fresh('items'), $this->admin), 'penanggung');
        $this->expectFailure(fn () => $this->svc()->approve($invoice->fresh('items'), $this->admin, 'ngawur'), 'penanggung');

        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'pengiriman', 'Dicatat sebagai susut pengiriman');

        $invoice->refresh();
        $this->assertSame('disetujui', $invoice->status);
        $this->assertSame('pusat', $invoice->validation);
        $this->assertSame('pengiriman', $invoice->responsible);
        $this->assertSame($this->admin->id, $invoice->approved_by);
        $this->assertSame('diterima', $po->fresh()->status);
        $this->assertEquals(380, $this->stock($this->milk));                                                    // validasi tidak menambah stok lagi
        $this->assertEquals(380, $this->lotSum($this->milk));
        $this->assertSame(1, StockMovement::where('ref_type', 'delivery_invoices')->where('ref_id', $invoice->id)->count());
    }

    public function test_variance_needs_a_reason_a_photo_and_a_note_for_other(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);

        $this->expectFailure(fn () => $this->receive($shipment, [$this->milk->id => 380], [], ['receiving/a.png']), 'alasan selisih');
        $this->expectFailure(fn () => $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak']), 'foto bukti');
        $this->expectFailure(fn () => $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'lainnya'], ['receiving/a.png']), 'Catatan wajib');
        $this->expectFailure(fn () => $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['a', 'b', 'c', 'd']), 'maksimal');

        $this->assertSame(0, DeliveryInvoice::count());
        $this->assertEquals(0, $this->stock($this->milk));

        $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'lainnya'], ['receiving/a.png'], 'Kardus basah');   // lengkap → diterima
        $this->assertSame(1, DeliveryInvoice::count());
    }

    public function test_an_ingredient_left_out_counts_as_not_received_and_foreign_ingredients_are_refused(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400, $this->cup->id => 50]);
        $other = Ingredient::create(['name' => 'Gula', 'unit' => 'unit']);

        $this->expectFailure(fn () => $this->svc()->submit($this->outlet, $this->kasir, 'SJ-X', $shipment->id, [['ingredient_id' => $other->id, 'qty_real' => 5]]), 'tidak termasuk isi pengiriman');
        $this->expectFailure(fn () => $this->svc()->submit($this->outlet, $this->kasir, 'SJ-X', $shipment->id, [['ingredient_id' => $this->milk->id, 'qty_real' => 400]]), 'alasan selisih');   // cup tak disebut = 0

        $invoice = $this->svc()->submit($this->outlet, $this->kasir, 'SJ-X', $shipment->id, [
            ['ingredient_id' => $this->milk->id, 'qty_real' => 400],
            ['ingredient_id' => $this->cup->id, 'qty_real' => 0, 'variance_reason' => 'hilang_di_jalan'],
        ], ['receiving/a.png']);

        $this->assertSame('menunggu_approval', $invoice->status);
        $this->assertEquals(0, $this->stock($this->cup));
        $this->assertEquals(400, $this->stock($this->milk));
    }

    // ---- lebih ------------------------------------------------------------

    public function test_excess_is_received_immediately_and_only_noted(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);

        $invoice = $this->receive($shipment, [$this->milk->id => 420], [$this->milk->id => 'kelebihan_kirim'], ['receiving/a.png']);

        $this->assertSame('disetujui', $invoice->status);
        $this->assertSame('otomatis', $invoice->validation);                                                    // tak ada yang kurang → tak menunggu siapa pun
        $this->assertSame('diterima', $po->fresh()->status);
        $this->assertTrue($invoice->hasExcess());
        $this->assertFalse($invoice->hasShortage());
        $this->assertEquals(420, $this->stock($this->milk));                                                    // stok naik penuh sesuai fisik
        $this->assertEquals(420, $this->lotSum($this->milk));
        $this->assertEquals(420, $invoice->items->first()->qty_posted);
        $this->assertNull($invoice->claim);                                                                     // kelebihan tidak ditagihkan
        $this->assertSame(200.0, $invoice->excessValue());                                                      // 20 × harga serah 10 (info)
        $this->assertNotNull(ActivityLog::where('action', 'invoice.auto_validated')->first());
    }

    public function test_excess_still_needs_a_reason_and_a_photo(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);

        $this->expectFailure(fn () => $this->receive($shipment, [$this->milk->id => 420]), 'alasan selisih');
        $this->expectFailure(fn () => $this->receive($shipment, [$this->milk->id => 420], [$this->milk->id => 'kelebihan_kirim']), 'foto bukti');
        $this->assertSame(0, DeliveryInvoice::count());
    }

    public function test_a_mix_of_shortage_and_excess_waits_for_pusat_but_both_are_in_stock(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400, $this->cup->id => 50]);

        $invoice = $this->receive($shipment, [$this->milk->id => 380, $this->cup->id => 55],
            [$this->milk->id => 'rusak', $this->cup->id => 'kelebihan_kirim'], ['receiving/a.png']);

        $this->assertSame('menunggu_approval', $invoice->status);                                               // karena ada yang kurang
        $this->assertSame('diterima_outlet', $po->fresh()->status);
        $this->assertEquals(380, $this->stock($this->milk));
        $this->assertEquals(55, $this->stock($this->cup));                                                      // kelebihan tidak ditahan

        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'packing');

        $this->assertEquals(55, $this->stock($this->cup));                                                      // validasi tak mengubah stok
        $this->assertEquals(200.0, (float) $invoice->fresh()->claim->amount);                                   // hanya kekurangan yang ditagihkan: 20 × 10
    }

    // ---- input manual -----------------------------------------------------

    public function test_manual_invoice_without_shipment_holds_all_stock_until_pusat_approves(): void
    {
        $invoice = $this->svc()->submit($this->outlet, $this->kasir, 'SJ-MANUAL', null, [['ingredient_id' => $this->cup->id, 'qty_real' => 30]]);

        $this->assertSame('menunggu_approval', $invoice->status);
        $this->assertEquals(0, $this->stock($this->cup));

        $this->svc()->approve($invoice->fresh('items'), $this->admin);

        $this->assertEquals(30, $this->stock($this->cup));
        $this->assertSame('pusat', $invoice->fresh()->validation);
    }

    // ---- cek ulang & koreksi ----------------------------------------------

    public function test_recheck_returns_the_invoice_to_the_cashier_and_a_clean_correction_validates_it_automatically(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'hilang_di_jalan'], ['receiving/a.png']);

        $this->expectFailure(fn () => $this->svc()->requestRecheck($invoice->fresh(), $this->admin, ' '), 'Catatan');
        $this->svc()->requestRecheck($invoice->fresh(), $this->admin, 'Mohon hitung ulang susu');

        $this->assertSame('cek_ulang', $invoice->fresh()->status);
        $this->assertSame('diterima_outlet', $po->fresh()->status);
        $this->expectFailure(fn () => $this->svc()->approve($invoice->fresh('items'), $this->admin, 'packing'), 'cek ulang');

        $corrected = $this->svc()->correct($invoice->fresh(), $this->kasir, [['ingredient_id' => $this->milk->id, 'qty_real' => 400]]);

        $this->assertSame('disetujui', $corrected->status);
        $this->assertSame('otomatis', $corrected->validation);                                                  // kini sesuai kiriman
        $this->assertSame('diterima', $po->fresh()->status);
        $this->assertEquals(400, $this->stock($this->milk));                                                    // hanya +20, tidak 380 + 400
        $this->assertEquals(400, $this->lotSum($this->milk));
        $this->assertEquals(400, $corrected->items->first()->qty_posted);
    }

    public function test_a_correction_that_still_differs_needs_a_reason_again(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'hilang_di_jalan'], ['receiving/a.png']);
        $this->svc()->requestRecheck($invoice->fresh(), $this->admin, 'Cek lagi');

        $this->expectFailure(fn () => $this->svc()->correct($invoice->fresh(), $this->kasir, [['ingredient_id' => $this->milk->id, 'qty_real' => 350]]), 'alasan selisih');   // koreksi yang masih berselisih wajib menyertakan alasan lagi
    }

    public function test_correction_with_new_reason_returns_to_pusat_and_adjusts_stock_by_the_difference(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'hilang_di_jalan'], ['receiving/a.png']);
        $this->svc()->requestRecheck($invoice->fresh(), $this->admin, 'Cek lagi');

        $this->svc()->correct($invoice->fresh(), $this->kasir, [['ingredient_id' => $this->milk->id, 'qty_real' => 350, 'variance_reason' => 'rusak']]);

        $invoice->refresh();
        $this->assertSame('menunggu_approval', $invoice->status);
        $this->assertSame('diterima_outlet', $po->fresh()->status);
        $this->assertEquals(350, $this->stock($this->milk));                                                    // 380 − 30
        $this->assertEquals(350, $this->lotSum($this->milk));
        $this->assertSame(-30.0, (float) StockMovement::where('type', 'koreksi_invoice')->value('qty'));
        $this->assertSame('rusak', $invoice->items->first()->variance_reason);
    }

    public function test_only_a_recheck_invoice_can_be_corrected(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 400]);

        $this->expectFailure(fn () => $this->svc()->correct($invoice->fresh(), $this->kasir, [['ingredient_id' => $this->milk->id, 'qty_real' => 399]]), 'cek ulang');
    }

    // ---- penjagaan --------------------------------------------------------

    public function test_a_shipment_can_only_be_received_once_and_only_after_arrival_by_its_own_outlet(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 100]);
        $this->receive($shipment, [$this->milk->id => 100]);

        $this->expectFailure(fn () => $this->receive($shipment, [$this->milk->id => 100], [], [], null, 'SJ-2'), 'sudah punya invoice');

        $otherOutlet = Outlet::create(['company_id' => $this->outlet->company_id, 'name' => 'Outlet B']);
        [, $second] = $this->arrived([$this->milk->id => 50]);
        $this->expectFailure(fn () => $this->svc()->submit($otherOutlet, $this->kasir, 'SJ-3', $second->id, [['ingredient_id' => $this->milk->id, 'qty_real' => 50]]), 'tidak ditemukan');

        // Barang sudah di tangan kasir walau SPV Pengiriman belum menekan "Konfirmasi Tiba": penerimaan tetap sah dan
        // pengiriman otomatis ditandai tiba (sumber: outlet).
        $second->update(['status' => 'dalam_perjalanan', 'delivered_at' => null]);
        $this->receive($second, [$this->milk->id => 50], [], [], null, 'SJ-4');
        $second->refresh();
        $this->assertSame('terkirim', $second->status);
        $this->assertSame('outlet', $second->delivered_source);
        $this->assertSame($this->kasir->id, $second->delivered_by);
        $this->assertNotNull($second->delivered_at);

        $this->expectException(QueryException::class);                                     // indeks unik: satu pengiriman satu invoice
        DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'shipment_id' => $shipment->id, 'invoice_no' => 'DUP', 'tanggal' => today(), 'status' => 'menunggu_approval']);
    }

    public function test_stock_invariant_holds_after_corrections_and_a_full_lot_rebuild(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);
        $this->svc()->requestRecheck($invoice->fresh(), $this->admin, 'Cek lagi');
        $this->svc()->correct($invoice->fresh(), $this->kasir, [['ingredient_id' => $this->milk->id, 'qty_real' => 350, 'variance_reason' => 'rusak']]);
        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'pengiriman');

        app(OutletLotService::class)->rebuildAll();

        $this->assertEquals(350, $this->stock($this->milk));
        $this->assertEquals(350, $this->lotSum($this->milk));                                                   // rebuild dari qty_posted tetap sinkron
    }

    public function test_damaged_returns_are_limited_to_what_actually_entered_stock(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 420], [$this->milk->id => 'kelebihan_kirim'], ['receiving/a.png']);   // 420 masuk stok
        $svc = app(ReturnRequestService::class);

        $this->expectFailure(fn () => $svc->submit($this->outlet, $this->kasir, 'barang_rusak', $invoice->id, null, [['ingredient_id' => $this->milk->id, 'qty' => 421, 'reason' => 'rusak']], ['returns/a.png']), 'melebihi yang diterima');
        $ok = $svc->submit($this->outlet, $this->kasir, 'barang_rusak', $invoice->id, null, [['ingredient_id' => $this->milk->id, 'qty' => 420, 'reason' => 'rusak']], ['returns/a.png']);
        $this->assertSame('diajukan', $ok->status);

        // invoice manual yang belum divalidasi: belum ada yang masuk stok → belum bisa diretur
        $manual = $this->svc()->submit($this->outlet, $this->kasir, 'SJ-M', null, [['ingredient_id' => $this->cup->id, 'qty_real' => 30]]);
        $this->expectFailure(fn () => $svc->submit($this->outlet, $this->kasir, 'barang_rusak', $manual->id, null, [['ingredient_id' => $this->cup->id, 'qty' => 5, 'reason' => 'rusak']], ['returns/a.png']), 'melebihi yang diterima');
    }

    // ---- lini masa, label, pantau -----------------------------------------

    public function test_timeline_follows_the_po_through_every_stage(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);
        $timeline = app(PoTimelineService::class);
        $state = fn (string $label) => collect($timeline->steps($po->fresh()))->firstWhere('label', $label)['state'];

        $this->assertSame('done', $state('Tiba di outlet'));
        $this->assertSame('current', $state('Diterima outlet (konfirmasi kasir)'));
        $this->assertSame('pending', $state('Divalidasi'));

        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);
        $this->assertSame('done', $state('Diterima outlet (konfirmasi kasir)'));
        $this->assertSame('current', $state('Divalidasi'));

        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'outlet');
        $steps = collect($timeline->steps($po->fresh()));
        $this->assertTrue($steps->every(fn ($s) => $s['state'] === 'done'));
        $this->assertStringContainsString('Penanggung selisih', $steps->firstWhere('label', 'Divalidasi')['note']);
    }

    public function test_timeline_marks_automatic_validation(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 100]);
        $this->receive($shipment, [$this->milk->id => 100]);

        $validated = collect(app(PoTimelineService::class)->steps($po->fresh()))->firstWhere('label', 'Divalidasi');

        $this->assertSame('done', $validated['state']);
        $this->assertSame('Otomatis (tanpa selisih)', $validated['by']);
    }

    public function test_every_po_status_has_a_label_and_color(): void
    {
        $column = DB::selectOne("SHOW COLUMNS FROM purchase_orders WHERE Field = 'status'");
        preg_match_all("/'([^']+)'/", $column->Type, $m);

        foreach ($m[1] as $status) {
            $this->assertArrayHasKey($status, PoStatus::LABELS, "Status PO '{$status}' belum punya label");
            $this->assertArrayHasKey($status, PoStatus::COLORS, "Status PO '{$status}' belum punya warna");
        }
    }

    public function test_batch_stage_and_pipeline_show_the_new_stages(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 100]);
        $batch = ProductionBatch::where('purchase_order_id', $po->id)->first()->fresh();

        $this->assertSame('Tiba di outlet', BatchStage::of($batch)[0]);

        $this->actingAs($this->admin);
        $labels = collect(Livewire::test(PantauScm::class)->instance()->getPipeline())->pluck('count', 'label');
        $this->assertSame(1, $labels['Tiba di outlet, menunggu konfirmasi kasir']);
        $this->assertFalse($labels->has('Menunggu pickup kurir'));

        $invoice = $this->receive($shipment, [$this->milk->id => 90], [$this->milk->id => 'rusak'], ['receiving/a.png']);
        $this->assertSame('Diterima outlet, menunggu validasi Pusat', BatchStage::of($batch->fresh())[0]);
        $this->assertSame(1, collect(Livewire::test(PantauScm::class)->instance()->getPipeline())->pluck('count', 'label')['Diterima outlet, menunggu validasi Pusat (ada selisih)']);

        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'packing');
        $this->assertSame('Diterima & divalidasi Pusat', BatchStage::of($batch->fresh())[0]);
    }

    // ---- layar Admin Pusat -------------------------------------------------

    public function test_admin_screen_requires_a_responsible_party_for_shortages_and_can_request_a_recheck(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);
        $this->actingAs($this->admin);

        Livewire::test(ListDeliveryInvoices::class)
            ->assertCanSeeTableRecords([$invoice])
            ->assertSee('Kurang 1 bahan')
            ->callAction(TestAction::make('approve')->table($invoice), ['responsible' => null])
            ->assertHasActionErrors(['responsible' => 'required']);
        $this->assertSame('menunggu_approval', $invoice->fresh()->status);

        Livewire::test(ListDeliveryInvoices::class)
            ->callAction(TestAction::make('recheck')->table($invoice), ['note' => null])
            ->assertHasActionErrors(['note' => 'required']);

        Livewire::test(ListDeliveryInvoices::class)
            ->callAction(TestAction::make('recheck')->table($invoice), ['note' => 'Hitung ulang ya'])
            ->assertHasNoActionErrors();
        $this->assertSame('cek_ulang', $invoice->fresh()->status);

        Livewire::test(ListDeliveryInvoices::class)
            ->assertTableActionHidden('approve', $invoice->fresh())
            ->assertTableActionHidden('recheck', $invoice->fresh());
    }

    public function test_admin_screen_validates_a_shortage_and_hides_actions_for_automatic_invoices(): void
    {
        [$po, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);
        [, $second] = $this->arrived([$this->cup->id => 10]);
        $auto = $this->receive($second, [$this->cup->id => 10], [], [], null, 'SJ-AUTO');
        $this->actingAs($this->admin);

        Livewire::test(ListDeliveryInvoices::class)
            ->assertTableActionVisible('approve', $invoice)
            ->assertTableActionHidden('approve', $auto)
            ->assertTableActionHidden('recheck', $auto)
            ->callAction(TestAction::make('approve')->table($invoice), ['responsible' => 'packing', 'note' => 'ok'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame('packing', $invoice->fresh()->responsible);
        $this->assertSame('diterima', $po->fresh()->status);
    }

    public function test_invoice_detail_page_shows_variance_reason_photos_and_timeline(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png'], 'Kardus basah');
        $this->actingAs($this->admin);

        Livewire::test(ViewDeliveryInvoice::class, ['record' => $invoice->getKey()])
            ->assertOk()
            ->assertSee('Rusak / pecah / tumpah')
            ->assertSee('Kardus basah')
            ->assertSee('Lini masa PO')
            ->assertSee('Diterima outlet (konfirmasi kasir)');
    }

    // ---- tagihan selisih (nilai kekurangan ditagihkan ke PT penanggung) -------

    private function companyOfType(string $type): Company
    {
        return Company::where('type', $type)->firstOrFail();
    }

    public function test_approving_a_shortage_bills_its_value_to_the_responsible_company(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'hilang_di_jalan'], ['receiving/a.png']);
        $this->assertNull($invoice->claim);                                                                     // belum ada tagihan sebelum Pusat menetapkan penanggung

        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'pengiriman', 'Hilang di jalan');

        $claim = $invoice->fresh()->claim;
        $this->assertSame('ditagihkan', $claim->status);
        $this->assertSame('pengiriman', $claim->responsible);
        $this->assertEquals(200.0, (float) $claim->amount);                                                     // 20 kurang × harga serah 10
        $this->assertSame($this->companyOfType('pengiriman')->id, $claim->company_id);
        $this->assertSame($this->admin->id, $claim->created_by);
    }

    public function test_an_outlet_borne_shortage_is_not_billed_to_anyone(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);

        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'outlet');

        $claim = $invoice->fresh()->claim;
        $this->assertSame('ditanggung_outlet', $claim->status);
        $this->assertSame($this->outlet->company_id, $claim->company_id);
        $this->expectFailure(fn () => $this->svc()->settleClaim($claim, $this->admin), 'tidak perlu ditagihkan');
    }

    public function test_no_claim_when_there_is_no_shortage_or_the_value_is_zero(): void
    {
        [, $a] = $this->arrived([$this->milk->id => 100]);
        $exact = $this->receive($a, [$this->milk->id => 100]);
        $this->assertNull($exact->fresh()->claim);

        $free = Ingredient::create(['name' => 'Gratis', 'unit' => 'unit', 'transfer_price' => 0]);
        [$po, $b] = $this->arrived([$free->id => 10]);
        $po->items()->update(['unit_price' => 0]);                                                              // mis. penggantian retur Rp0
        $short = $this->svc()->submit($this->outlet, $this->kasir, 'SJ-FREE', $b->id, [['ingredient_id' => $free->id, 'qty_real' => 8, 'variance_reason' => 'rusak']], ['receiving/a.png']);
        $this->svc()->approve($short->fresh('items'), $this->admin, 'packing');

        $this->assertNull($short->fresh()->claim);                                                              // nilai Rp0 → tanpa tagihan
        $this->assertSame('packing', $short->fresh()->responsible);
    }

    public function test_settling_a_claim_records_who_and_when_and_cannot_repeat(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);
        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'packing');
        $claim = $invoice->fresh()->claim;

        $settled = $this->svc()->settleClaim($claim, $this->admin, 'Dipotong dari tagihan Oktober');

        $this->assertSame('diselesaikan', $settled->status);
        $this->assertSame($this->admin->id, $settled->settled_by);
        $this->assertNotNull($settled->settled_at);
        $this->assertNotNull(ActivityLog::where('action', 'claim.settled')->first());
        $this->expectFailure(fn () => $this->svc()->settleClaim($settled, $this->admin), 'sudah diselesaikan');
    }

    public function test_claims_screen_is_for_admin_pusat_and_settles_from_the_table(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);
        $this->svc()->approve($invoice->fresh('items'), $this->admin, 'packing');
        $claim = $invoice->fresh()->claim;

        $this->actingAs($this->spv);
        $this->assertFalse(ReceivingClaimResource::canViewAny());

        $this->actingAs($this->admin);
        $this->assertTrue(ReceivingClaimResource::canViewAny());

        Livewire::test(ListReceivingClaims::class)
            ->assertCanSeeTableRecords([$claim])
            ->assertSee('PT Packing')
            ->callAction(TestAction::make('settle')->table($claim), ['note' => 'Lunas'])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame('diselesaikan', $claim->fresh()->status);
        Livewire::test(ListReceivingClaims::class)
            ->assertTableActionHidden('settle', $claim->fresh());
    }

    public function test_admin_validation_summary_mentions_the_billing(): void
    {
        [, $shipment] = $this->arrived([$this->milk->id => 400]);
        $invoice = $this->receive($shipment, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png']);

        $summary = (new \ReflectionMethod(DeliveryInvoicesTable::class, 'varianceSummary'))
            ->invoke(null, $invoice->fresh('items'));

        $this->assertStringContainsString('DITAGIHKAN', $summary);
        $this->assertStringContainsString('Rp200', $summary);                                                   // 20 kurang × 10
        $this->assertStringContainsString('Susu', $summary);
    }

    public function test_production_report_summarizes_claims_per_responsible_and_excess(): void
    {
        [, $a] = $this->arrived([$this->milk->id => 400]);
        $short = $this->receive($a, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png'], null, 'SJ-A');
        $this->svc()->approve($short->fresh('items'), $this->admin, 'pengiriman');

        [, $b] = $this->arrived([$this->cup->id => 50]);
        $this->receive($b, [$this->cup->id => 60], [$this->cup->id => 'kelebihan_kirim'], ['receiving/a.png'], null, 'SJ-B');

        [$from, $to] = ProductionReportService::range('7_hari');
        $r = app(ProductionReportService::class)->build($from, $to)['receiving'];

        $this->assertSame(1, $r['kurangJumlah']);
        $this->assertSame(200.0, $r['kurangNilai']);
        $this->assertSame(200.0, $r['tagihanBukaNilai']);
        $this->assertSame(1, $r['lebihJumlah']);
        $this->assertSame(100.0, $r['lebihNilai']);                                                             // 10 lebih × harga serah 10
        $pengiriman = collect($r['rows'])->firstWhere('label', DeliveryInvoiceService::RESPONSIBLE['pengiriman']);
        $this->assertSame(1, $pengiriman['jumlah']);
        $this->assertSame(200.0, $pengiriman['nilai']);
    }

    public function test_admin_bell_and_pipeline_show_open_claims_and_recent_excess(): void
    {
        [, $a] = $this->arrived([$this->milk->id => 400]);
        $short = $this->receive($a, [$this->milk->id => 380], [$this->milk->id => 'rusak'], ['receiving/a.png'], null, 'SJ-A');
        $this->svc()->approve($short->fresh('items'), $this->admin, 'packing');
        [, $b] = $this->arrived([$this->cup->id => 50]);
        $this->receive($b, [$this->cup->id => 60], [$this->cup->id => 'kelebihan_kirim'], ['receiving/a.png'], null, 'SJ-B');

        $tasks = collect(app(TaskInboxService::class)->forUser($this->admin)['tasks'])->keyBy('key');
        $this->assertSame(1, $tasks['claim_open']['count']);

        $this->actingAs($this->admin);
        $pipeline = collect(Livewire::test(PantauScm::class)->instance()->getPipeline())->pluck('count', 'label');
        $this->assertSame(1, $pipeline['Tagihan selisih belum diselesaikan']);
        $this->assertSame(1, $pipeline['Penerimaan dengan kelebihan barang, 7 hari terakhir (info, sudah diterima)']);
    }
}
