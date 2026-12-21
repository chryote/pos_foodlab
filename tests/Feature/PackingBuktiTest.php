<?php

namespace Tests\Feature;

use App\Filament\Pages\LaporanPacking;
use App\Filament\Resources\PackingOrders\PackingOrderResource;
use App\Filament\Resources\PackingOrders\Pages\ListPackingOrders;
use App\Filament\Resources\PackingOrders\Schemas\PackingOrderInfolist;
use App\Filament\Resources\ReceivingClaims\ReceivingClaimResource;
use App\Filament\Resources\ReturnRequests\ReturnRequestResource;
use App\Filament\Resources\Shipments\Pages\ViewShipment;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\PurchaseOrder;
use App\Models\ReceivingClaim;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Models\WarehouseStockLot;
use App\Services\Dsh\PackingReportService;
use App\Services\Dsh\ProductionReportService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ShipmentService;
use App\Services\Scm\WarehouseLotService;
use App\Support\ImageThumb;
use App\Support\QcChecklist;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Packing 2026-10-04: bukti QC (daftar periksa + foto wajib), daftar ambil FEFO, label paket, catatan serah terima,
 * bukti di dokumen, pencarian header, dan Laporan Packing.
 */
class PackingBuktiTest extends TestCase
{
    use RefreshDatabase;

    private Company $produksi;

    private Company $holding;

    private Outlet $outlet;

    private User $spv;

    private User $packer;

    private User $admin;

    private Ingredient $milk;

    private Ingredient $cup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('public');
        Storage::fake('local');   // foto QC di disk privat
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $packing = Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $pengiriman = Company::create(['name' => 'PT Pengiriman', 'code' => 'PENGIRIMAN', 'type' => 'pengiriman']);
        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A', 'address' => 'Jl. Contoh 1']);
        $this->spv = $this->user('spv_produksi', $this->produksi);
        $this->packer = $this->user('spv_packing', $packing);
        $this->admin = $this->user('admin_pusat', $this->holding);
        $this->shipper = $this->user('spv_pengiriman', $pengiriman);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30, 'transfer_price' => 10]);
        $this->cup = Ingredient::create(['code' => 'PK-CUP-016', 'name' => 'Cup', 'unit' => 'unit', 'transfer_price' => 500]);
    }

    private User $shipper;

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function packing(): PackingOrderService
    {
        return app(PackingOrderService::class);
    }

    /** PO → batch selesai → paket menunggu (otomatis). */
    private function waiting(array $ordered): PackingOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);

        foreach ($ordered as $id => $qty) {
            $po->items()->create(['ingredient_id' => $id, 'qty_diminta' => $qty, 'qty_disetujui' => $qty, 'unit_price' => 10]);
        }

        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po->fresh(), $this->spv);
        $batch = $svc->finish($batch, collect($ordered)->map(fn ($q, $id) => ['ingredient_id' => $id, 'qty_dihasilkan' => $q, 'expiry_date' => now()->addDays(60)->toDateString()])->values()->all());

        return $batch->fresh()->packingOrder;
    }

    private function packed(array $ordered): PackingOrder
    {
        $pack = $this->waiting($ordered);
        $this->packing()->pack($pack, collect($ordered)->map(fn ($q, $id) => ['ingredient_id' => $id, 'qty_dikemas' => $q])->values()->all(), $this->packer);

        return $pack->fresh();
    }

    private function pass(PackingOrder $pack, array $photos = ['qc/a.png'], ?string $handover = null): PackingOrder
    {
        return $this->packing()->qc($pack->fresh(), $this->packer, true, null, null, $photos, QcChecklist::allChecked(), $handover);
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

    // ---- aturan bukti QC (service) --------------------------------------------

    public function test_qc_pass_needs_a_photo_and_every_checklist_point(): void
    {
        $pack = $this->packed([$this->milk->id => 100]);

        $this->expectFailure(fn () => $this->packing()->qc($pack, $this->packer, true, null, null, [], QcChecklist::allChecked()), 'Foto bukti QC wajib');
        $this->expectFailure(fn () => $this->packing()->qc($pack, $this->packer, true, null, null, ['qc/a.png'], []), 'daftar periksa');
        $this->expectFailure(fn () => $this->packing()->qc($pack, $this->packer, true, null, null, ['qc/a.png'], array_slice(QcChecklist::allChecked(), 0, 2)), 'daftar periksa');
        $this->expectFailure(fn () => $this->packing()->qc($pack, $this->packer, true, null, null, ['a', 'b', 'c', 'd'], QcChecklist::allChecked()), 'maksimal 3');
        $this->assertSame('dikemas', $pack->fresh()->status);                                                   // semua penolakan tidak mengubah apa pun

        $passed = $this->pass($pack, ['qc/p1.png', 'qc/p2.png'], '  Mudah pecah, 3 kardus  ');

        $this->assertSame('qc_lolos', $passed->status);
        $this->assertSame(['qc/p1.png', 'qc/p2.png'], $passed->qc_photo_paths);
        $this->assertSame(QcChecklist::allChecked(), $passed->qc_checklist);
        $this->assertSame('Mudah pecah, 3 kardus', $passed->handover_note);
    }

    public function test_qc_fail_needs_a_photo_and_keeps_it_after_repack_and_a_later_pass(): void
    {
        $pack = $this->packed([$this->milk->id => 100]);

        $this->expectFailure(fn () => $this->packing()->qc($pack, $this->packer, false, null, 'kemasan_rusak', []), 'Foto bukti QC wajib');
        $this->expectFailure(fn () => $this->packing()->qc($pack, $this->packer, false, null, null, ['qc/gagal.png']), 'Alasan QC gagal wajib');

        $failed = $this->packing()->qc($pack->fresh(), $this->packer, false, 'Segel sobek', 'kemasan_rusak', ['qc/gagal.png']);
        $this->assertSame(['qc/gagal.png'], $failed->qc_photo_paths);
        $this->assertSame(['qc/gagal.png'], $failed->qc_fail_photo_paths);
        $this->assertNull($failed->handover_note);                                                              // catatan serah terima hanya untuk yang lolos

        $this->packing()->repack($failed, $this->packer);
        $passed = $this->pass($failed->fresh(), ['qc/lolos.png'], 'Hati-hati');

        $this->assertSame(['qc/lolos.png'], $passed->qc_photo_paths);                                           // foto keputusan terakhir
        $this->assertSame(['qc/gagal.png'], $passed->qc_fail_photo_paths);                                      // foto kegagalan tetap tersimpan sebagai bukti
    }

    public function test_the_qc_pass_modal_enforces_the_checklist_and_uploads_photos(): void
    {
        $pack = $this->packed([$this->milk->id => 100]);
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('qcPass')->table($pack), ['checklist' => [], 'photos' => []])
            ->assertHasActionErrors(['checklist', 'photos']);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('qcPass')->table($pack), ['checklist' => array_slice(QcChecklist::allChecked(), 0, 3), 'photos' => [UploadedFile::fake()->image('p.jpg')]])
            ->assertHasActionErrors(['checklist']);
        $this->assertSame('dikemas', $pack->fresh()->status);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('qcPass')->table($pack), [
                'checklist' => QcChecklist::allChecked(),
                'photos' => [UploadedFile::fake()->image('p1.jpg'), UploadedFile::fake()->image('p2.jpg')],
                'note' => 'Rapi',
                'handover_note' => 'Simpan dingin',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $pack->refresh();
        $this->assertSame('qc_lolos', $pack->status);
        $this->assertCount(2, $pack->qc_photo_paths);
        Storage::disk('local')->assertExists($pack->qc_photo_paths[0]);       // privat, bukan disk publik
        Storage::disk('public')->assertMissing($pack->qc_photo_paths[0]);
        $this->assertSame('Simpan dingin', $pack->handover_note);
        $this->assertSame($this->packer->id, $pack->qc_by);
    }

    // ---- daftar ambil FEFO ------------------------------------------------------

    public function test_preview_takes_the_earliest_expiry_first_skips_expired_and_changes_nothing(): void
    {
        $lots = app(WarehouseLotService::class);
        $lots->receive($this->produksi->id, $this->milk->id, 100, 'LOT-LAMA', 'koreksi', now()->addDays(90));
        $lots->receive($this->produksi->id, $this->milk->id, 60, 'LOT-CEPAT', 'koreksi', now()->addDays(10));
        $lots->receive($this->produksi->id, $this->milk->id, 500, 'LOT-LEWAT', 'koreksi', now()->subDays(2));
        $before = WarehouseStockLot::pluck('qty_remaining', 'lot_no')->all();

        $preview = $lots->previewConsume($this->produksi->id, $this->milk->id, 130);

        $this->assertSame(['LOT-CEPAT', 'LOT-LAMA'], array_column($preview['rows'], 'lot_no'));                // kedaluwarsa terdekat dulu, yang lewat dilewati
        $this->assertEquals([60, 70], array_column($preview['rows'], 'qty'));
        $this->assertSame(0.0, $preview['short']);
        $this->assertEquals(30, $lots->previewConsume($this->produksi->id, $this->milk->id, 190)['short']);   // stok layak 160 saja
        $this->assertEquals($before, WarehouseStockLot::pluck('qty_remaining', 'lot_no')->all());              // pratinjau tidak mengubah stok
    }

    public function test_pick_list_uses_the_packable_quantity_and_the_detail_previews_the_lots(): void
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-PL', 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => 100, 'qty_disetujui' => 100, 'unit_price' => 10]);
        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po->fresh(), $this->spv);
        $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 60, 'expiry_date' => now()->addDays(40)->toDateString()]], 'bahan_kurang', false);   // PO 100, hasil 60
        $pack = $batch->fresh()->packingOrder;

        $rows = $this->packing()->pickList($pack);

        $this->assertCount(1, $rows);
        $this->assertEquals(60, $rows[0]['qty']);                                                               // terkecil dari hasil batch dan PO
        $this->assertSame(0.0, $rows[0]['short']);
        $this->assertNotEmpty($rows[0]['lots']);

        $toPack = PackingOrderInfolist::toPack($pack);
        $this->assertStringContainsString('(rencana ambil)', $toPack[0]['lots']);
        $this->assertStringContainsString($rows[0]['lots'][0]['lot_no'], $toPack[0]['lots']);
    }

    public function test_pick_list_action_is_only_for_waiting_packages_and_renders(): void
    {
        $waiting = $this->waiting([$this->milk->id => 100]);
        $packed = $this->packed([$this->milk->id => 50]);
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->assertTableActionVisible('printPickList', $waiting)
            ->assertTableActionHidden('printPickList', $packed)
            ->callAction(TestAction::make('printPickList')->table($waiting))
            ->assertHasNoActionErrors();

        $html = view('pdf.pick-list', ['packing' => $waiting->load('productionBatch.purchaseOrder.outlet'), 'rows' => $this->packing()->pickList($waiting)])->render();
        $this->assertStringContainsString('Daftar Ambil', $html);
        $this->assertStringContainsString('Susu', $html);
    }

    // ---- label paket & catatan serah terima ------------------------------------------

    public function test_package_labels_need_items_and_render_one_label_per_box(): void
    {
        $waiting = $this->waiting([$this->milk->id => 100]);
        $packed = $this->packed([$this->milk->id => 50]);
        $this->pass($packed, ['qc/a.png'], 'Mudah pecah');
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->assertTableActionHidden('printLabels', $waiting)                                                  // belum ada isi paket
            ->assertTableActionVisible('printLabels', $packed)
            ->callAction(TestAction::make('printLabels')->table($packed), ['boxes' => 0])
            ->assertHasActionErrors(['boxes']);

        Livewire::test(ListPackingOrders::class)
            ->callAction(TestAction::make('printLabels')->table($packed), ['boxes' => 3])
            ->assertHasNoActionErrors();

        $packed = $packed->fresh('items', 'productionBatch.purchaseOrder.outlet');
        $labels = collect([1, 2, 3])->map(fn ($n) => ['no' => $n, 'qr' => 'data:image/png;base64,AAAA'])->all();
        $html = view('pdf.package-labels', [
            'batch' => $packed->productionBatch, 'po' => $packed->productionBatch->purchaseOrder, 'outlet' => $this->outlet, 'labels' => $labels, 'boxes' => 3,
            'itemCount' => $packed->items->count(), 'note' => $packed->handover_note, 'packedAt' => '04 Okt 2026',
        ])->render();

        $this->assertSame(3, substr_count($html, 'class="label"'));
        $this->assertStringContainsString('Outlet A', $html);
        $this->assertStringContainsString('1 / 3', $html);
        $this->assertStringContainsString('Mudah pecah', $html);
    }

    public function test_shipping_sees_the_handover_note_and_the_qc_photos(): void
    {
        $pack = $this->packed([$this->milk->id => 100]);
        Storage::disk('public')->put('qc/kondisi.jpg', UploadedFile::fake()->image('kondisi.jpg')->getContent());
        $this->pass($pack, ['qc/kondisi.jpg'], 'Simpan dingin, 2 kardus');
        $shipment = app(ShipmentService::class)->dispatch($pack->fresh(), $this->shipper, 'JNE');
        $this->actingAs($this->shipper);

        Livewire::test(ViewShipment::class, ['record' => $shipment->getKey()])
            ->assertSee('Simpan dingin, 2 kardus')
            ->assertSee('Foto paket saat QC');

    }

    // ---- bukti di dokumen ----------------------------------------------------------

    public function test_packing_list_shows_the_qc_evidence(): void
    {
        $pack = $this->packed([$this->milk->id => 100]);
        Storage::disk('public')->put('qc/foto.jpg', UploadedFile::fake()->image('foto.jpg', 400, 300)->getContent());
        $this->pass($pack, ['qc/foto.jpg'], 'Mudah pecah');
        $pack = $pack->fresh()->load('productionBatch.purchaseOrder.outlet', 'productionBatch.purchaseOrder.items', 'productionBatch.items.ingredient', 'items.ingredient', 'items.lots.lot', 'qcBy', 'packedBy');

        $html = view('pdf.packing-list', ['packing' => $pack])->render();

        $this->assertStringContainsString('Bukti QC', $html);
        $this->assertStringContainsString('Kemasan utuh, tidak bocor, segel rapat', $html);
        $this->assertStringContainsString('Mudah pecah', $html);
        $this->assertStringContainsString('data:image/jpeg;base64,', $html);                                    // foto tersemat sebagai thumbnail
    }

    public function test_destruction_report_includes_the_failure_photos(): void
    {
        $pack = $this->packed([$this->milk->id => 100]);
        Storage::disk('public')->put('qc/rusak.jpg', UploadedFile::fake()->image('rusak.jpg', 400, 300)->getContent());
        $this->packing()->qc($pack, $this->packer, false, null, 'produk_cacat', ['qc/rusak.jpg']);
        $this->packing()->destroy($pack->fresh(), $this->packer, 'Dibuang');
        $pack = $pack->fresh()->load('productionBatch.purchaseOrder.outlet', 'items.ingredient', 'dispositionBy', 'qcBy');

        $html = view('pdf.destruction-report', ['kind' => 'paket', 'packing' => $pack])->render();

        $this->assertStringContainsString('Foto bukti QC gagal', $html);
        $this->assertStringContainsString('data:image/jpeg;base64,', $html);
    }

    public function test_image_thumb_returns_a_small_data_uri_or_null(): void
    {
        Storage::disk('public')->put('qc/besar.jpg', UploadedFile::fake()->image('besar.jpg', 1600, 1200)->getContent());

        $uri = ImageThumb::dataUri('qc/besar.jpg', 200);

        $this->assertStringStartsWith('data:image/jpeg;base64,', $uri);
        [$w, $h] = getimagesizefromstring(base64_decode(substr($uri, strlen('data:image/jpeg;base64,'))));
        $this->assertSame(200, max($w, $h));
        $this->assertNull(ImageThumb::dataUri('qc/tidak-ada.jpg'));
        $this->assertNull(ImageThumb::dataUri(null));
        $this->assertCount(1, ImageThumb::many(['qc/besar.jpg', 'qc/tidak-ada.jpg']));
    }

    // ---- pencarian header ---------------------------------------------------------------

    /** Hasil pencarian header yang SEBENARNYA (menghormati hak akses peran): [kategori => jumlah hasil]. */
    private function headerSearch(string $term): array
    {
        $results = Filament::getGlobalSearchProvider()->getResults($term);

        return $results ? collect($results->getCategories())->map(fn ($c) => count($c))->all() : [];
    }

    public function test_header_search_finds_packages_and_shipments_by_batch_po_and_outlet(): void
    {
        $pack = $this->packed([$this->milk->id => 100]);
        $this->pass($pack);
        app(ShipmentService::class)->dispatch($pack->fresh(), $this->shipper, 'JNE');
        $batchNo = $pack->productionBatch->batch_no;
        $poNo = $pack->productionBatch->purchaseOrder->po_no;

        $this->actingAs($this->packer);
        foreach ([$batchNo, $poNo, 'Outlet A'] as $term) {
            $this->assertSame(1, $this->headerSearch($term)['Packing Order'] ?? 0, "cari '{$term}'");
        }
        $this->assertArrayNotHasKey('Packing Order', $this->headerSearch('tidak-ada-yang-cocok'));

        $detail = PackingOrderResource::getGlobalSearchResults($batchNo)->first();
        $this->assertSame($batchNo, (string) $detail->title);
        $this->assertSame('Outlet A', $detail->details['Outlet']);
        $this->assertSame('Diserahkan ke Pengiriman', $detail->details['Status']);

        $this->actingAs($this->shipper);
        foreach ([$batchNo, 'Outlet A', 'JNE'] as $term) {
            $this->assertSame(1, $this->headerSearch($term)['Pengiriman'] ?? 0, "pengiriman '{$term}'");
        }
        $this->assertArrayNotHasKey('Packing Order', $this->headerSearch($batchNo));                           // hasil mengikuti hak akses peran
        $this->assertSame('Dalam perjalanan', ShipmentResource::getGlobalSearchResults($batchNo)->first()->details['Status']);

        $this->actingAs($this->admin);
        $this->assertArrayNotHasKey('Packing Order', $this->headerSearch($batchNo));
        $this->assertArrayNotHasKey('Pengiriman', $this->headerSearch($batchNo));
    }

    public function test_returns_and_claims_are_globally_searchable_with_sensible_results(): void
    {
        $this->assertContains('outlet.name', ReturnRequestResource::getGloballySearchableAttributes());
        $this->assertContains('items.ingredient.name', ReturnRequestResource::getGloballySearchableAttributes());
        $this->assertContains('deliveryInvoice.invoice_no', ReceivingClaimResource::getGloballySearchableAttributes());

        $claim = (new ReceivingClaim(['amount' => 30240, 'status' => 'ditagihkan', 'delivery_invoice_id' => 77]))
            ->setRelation('deliveryInvoice', new DeliveryInvoice(['invoice_no' => 'SJ-9']));

        $this->assertSame('Tagihan SJ-9', ReceivingClaimResource::getGlobalSearchResultTitle($claim));
        $this->assertSame('Rp30.240', ReceivingClaimResource::getGlobalSearchResultDetails($claim)['Nilai']);
        $this->assertStringEndsWith('/delivery-invoices/77', ReceivingClaimResource::getGlobalSearchResultUrl($claim));

        $return = (new ReturnRequest(['type' => 'barang_rusak', 'status' => 'disetujui_spv']))->forceFill(['id' => 12]);
        $this->assertSame('Retur #00012', ReturnRequestResource::getGlobalSearchResultTitle($return));
        $this->assertSame('Barang rusak', ReturnRequestResource::getGlobalSearchResultDetails($return)['Jenis']);
    }

    // ---- Laporan Packing -------------------------------------------------------------------

    public function test_packing_report_summarizes_quality_speed_and_shortfalls(): void
    {
        // A: kemas penuh + QC lolos; B: kemas kurang (+PO susulan) + QC gagal + kemas ulang; C: QC gagal + dimusnahkan
        $a = $this->packed([$this->milk->id => 100]);
        $this->travel(30)->minutes();
        $this->pass($a);

        $b = $this->waiting([$this->milk->id => 100]);
        $this->packing()->pack($b, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 90]], $this->packer, 'barang_rusak');
        $this->packing()->qc($b->fresh(), $this->packer, false, null, 'kemasan_rusak', ['qc/b.png']);
        $this->packing()->repack($b->fresh(), $this->packer);

        $c = $this->packed([$this->milk->id => 40]);
        $this->packing()->qc($c, $this->packer, false, null, 'produk_cacat', ['qc/c.png']);
        $this->packing()->destroy($c->fresh(), $this->packer, 'Dibuang');

        $this->waiting([$this->milk->id => 10]);                                                                // 1 paket masih menunggu
        [$from, $to] = ProductionReportService::range('7_hari');
        $r = app(PackingReportService::class)->build($from, $to);
        $k = $r['kpi'];

        $this->assertSame(3, $k['dikemas']);
        $this->assertSame(1, $k['qcLolos']);
        $this->assertSame(2, $k['qcGagal']);
        $this->assertSame(3, $k['qcDiperiksa']);
        $this->assertSame(66.7, $k['qcGagalPct']);
        $this->assertSame(1, $k['kemasUlang']);
        $this->assertSame(1, $k['dimusnahkan']);
        $this->assertSame(1, $k['kemasKurang']);
        $this->assertSame(1, $k['poSusulan']);
        $this->assertSame(2, $k['antreanSekarang']);                                                           // 1 menunggu dikemas + B (dikemas ulang, menunggu QC)
        $this->assertSame(['Kemasan rusak / bocor' => 1, 'Produk cacat / tidak layak' => 1], collect($r['failReasons'])->pluck('count', 'label')->all());
        $this->assertSame(['Sebagian barang rusak / tidak layak kemas' => 1], collect($r['shortReasons'])->pluck('count', 'label')->all());
        $this->assertSame(3, collect($r['daily'])->sum('count'));
        $this->assertNotNull($k['avgDikemasKeQc']);
    }

    public function test_packing_report_page_is_for_packing_and_management_only(): void
    {
        $this->waiting([$this->milk->id => 10]);

        $this->actingAs($this->packer);
        $this->assertTrue(LaporanPacking::canAccess());
        $this->assertSame('Laporan', LaporanPacking::getNavigationGroup());
        Livewire::test(LaporanPacking::class)->assertOk()->assertSee('Paket dikemas')->assertSee('Antrean sekarang');

        $this->actingAs($this->admin);
        $this->assertTrue(LaporanPacking::canAccess());                                                         // admin pusat termasuk manajemen
        $this->assertSame('Pantau SCM', LaporanPacking::getNavigationGroup());

        $this->actingAs($this->spv);
        $this->assertFalse(LaporanPacking::canAccess());
    }
}
