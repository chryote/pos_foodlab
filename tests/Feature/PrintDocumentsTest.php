<?php

namespace Tests\Feature;

use App\Filament\Pages\LaporanProduksi;
use App\Filament\Resources\PackingOrders\Pages\ListPackingOrders;
use App\Filament\Resources\ProductionBatches\Pages\ListProductionBatches;
use App\Filament\Resources\ReturnRequests\Pages\ListReturnRequests;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Models\WarehouseStockLot;
use App\Models\WarehouseStockMovement;
use App\Services\Pdf\DocumentPdf;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\WarehouseLotService;
use App\Services\Scm\WarehouseStockService;
use App\Support\Qr;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Cetak produksi A4: SPP, label lot (QR), packing list, berita acara, laporan, nota retur. */
class PrintDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;
    private Outlet $outlet;
    private User $spv;
    private User $spvPacking;
    private Ingredient $milk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $packing = Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A']);
        $this->spv = $this->user('spv_produksi', $this->produksi);
        $this->spvPacking = $this->user('spv_packing', $packing);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'category' => 'Bahan baku', 'unit' => 'ml', 'track_expiry' => true, 'shelf_life_days' => 30]);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    /** Isi PDF dari StreamedResponse. */
    private function pdfBytes($response): string
    {
        ob_start();
        $response->sendContent();

        return ob_get_clean();
    }

    private function assertPdf($response): void
    {
        $bytes = $this->pdfBytes($response);
        $this->assertStringStartsWith('%PDF', $bytes);
        $this->assertGreaterThan(1500, strlen($bytes));
    }

    private function finishedBatch(float $qty = 300)
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty]);
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po->fresh(), $this->spv);
        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => $qty]]);

        return $batch->fresh();
    }

    private function packedFailed()
    {
        $batch = $this->finishedBatch(200);
        $packing = app(PackingOrderService::class)->start($batch, $this->spvPacking);
        app(PackingOrderService::class)->pack($packing, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 200]]);
        app(PackingOrderService::class)->qc($packing->fresh(), $this->spvPacking, false, 'Segel bocor', 'kemasan_rusak', ['qc/a.png']);

        return $packing->fresh();
    }

    public function test_qr_helper_returns_a_png_data_uri(): void
    {
        $uri = Qr::dataUri('CBMS|LOT|BATCH-1|RM-DAI-001|2027-01-01');

        $this->assertStringStartsWith('data:image/png;base64,', $uri);
        $this->assertGreaterThan(200, strlen($uri));
    }

    public function test_all_production_documents_render_as_pdf(): void
    {
        $this->actingAs($this->spv);
        $pdf = app(DocumentPdf::class);
        $batch = $this->finishedBatch();
        $stockBatch = app(ProductionBatchService::class)->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 50]]);

        $this->assertPdf($pdf->productionOrder($batch));
        $this->assertPdf($pdf->productionOrder($stockBatch));                        // produksi stok: tanpa PO
        $this->assertPdf($pdf->lotLabels($batch, 5));

        $packing = $this->packedFailed();
        $this->assertPdf($pdf->packingList($packing));
        app(PackingOrderService::class)->destroy($packing, $this->spvPacking, 'Dimusnahkan di gudang');
        $this->assertPdf($pdf->packingDestruction($packing->fresh()));

        $lot = WarehouseStockLot::where('ingredient_id', $this->milk->id)->orderBy('id')->first();
        app(WarehouseLotService::class)->receive($this->produksi->id, $this->milk->id, 40, 'LOT-X', 'koreksi', now()->subDay());
        $expired = WarehouseStockLot::where('lot_no', 'LOT-X')->first();
        $movement = app(WarehouseStockService::class)->discardLot($expired, 40, 'kedaluwarsa', null, $this->spv);
        $this->assertPdf($pdf->lotDiscard($movement));

        [$from, $to] = \App\Services\Dsh\ProductionReportService::range('30_hari');
        $this->assertPdf($pdf->productionReport($from, $to));
    }

    public function test_return_note_renders_for_both_return_types(): void
    {
        $this->actingAs($this->spv);
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 500]);
        $svc = app(ReturnRequestService::class);

        $rusak = $svc->submit($this->outlet, $kasir, 'barang_rusak', null, 'Bocor', [['ingredient_id' => $this->milk->id, 'qty' => 20, 'reason' => 'kemasan_bocor']], ['returns/a.png']);
        $kelebihan = $svc->submit($this->outlet, $kasir, 'kelebihan_stok', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 50]]);

        $this->assertPdf(app(DocumentPdf::class)->returnNote($rusak));
        $this->assertPdf(app(DocumentPdf::class)->returnNote($kelebihan));
    }

    public function test_print_actions_trigger_downloads_for_the_right_roles(): void
    {
        $batch = $this->finishedBatch();
        $this->actingAs($this->spv);

        Livewire::test(ListProductionBatches::class)
            ->callAction(TestAction::make('downloadSpp')->table($batch))
            ->assertFileDownloaded();
        Livewire::test(ListProductionBatches::class)
            ->callAction(TestAction::make('downloadLabels')->table($batch), ['copies' => 4])
            ->assertFileDownloaded();

        $packing = $this->packedFailed();
        $this->actingAs($this->spvPacking);
        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('downloadPackingList')->table($packing))
            ->assertFileDownloaded()
            ->assertTableActionHidden('printDestruction', $packing);                 // belum dimusnahkan

        $this->actingAs($this->spv);
        Livewire::test(LaporanProduksi::class)
            ->callAction('unduhPdf')
            ->assertFileDownloaded();
    }

    public function test_lot_labels_action_is_hidden_for_unfinished_and_from_stock_batches(): void
    {
        $running = app(ProductionBatchService::class)->startStock($this->spv, [['ingredient_id' => $this->milk->id, 'qty' => 10]]);
        $this->actingAs($this->spv);

        Livewire::test(ListProductionBatches::class)
            ->assertTableActionHidden('downloadLabels', $running)                       // belum selesai
            ->assertTableActionVisible('downloadSpp', $running);                        // SPP boleh sejak batch mulai
    }

    public function test_return_note_action_is_available_to_regional_spv(): void
    {
        $penjualan = Company::where('type', 'penjualan')->first();
        $regional = $this->user('spv_regional', $penjualan);
        UserOutletRole::create(['user_id' => $regional->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => true]);
        $kasir = User::create(['name' => 'Kasir', 'username' => 'kasir2', 'password' => 'secret']);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 100]);
        $return = app(ReturnRequestService::class)->submit($this->outlet, $kasir, 'kelebihan_stok', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 10]]);
        $this->actingAs($regional);

        Livewire::test(ListReturnRequests::class)
            ->callAction(TestAction::make('downloadNote')->table($return))
            ->assertFileDownloaded();
    }
}
