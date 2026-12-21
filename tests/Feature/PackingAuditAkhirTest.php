<?php

namespace Tests\Feature;

use App\Filament\Resources\PackingOrders\Pages\ListPackingOrders;
use App\Filament\Resources\ReceivingClaims\Pages\ListReceivingClaims;
use App\Filament\Resources\ReceivingClaims\ReceivingClaimResource;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\PurchaseOrder;
use App\Models\ReceivingClaim;
use App\Models\User;
use App\Services\Dsh\ScmInsightsService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ShipmentService;
use App\Support\Documents;
use App\Support\QcChecklist;
use App\Support\QcPhotos;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Audit akhir Packing 2026-10-04: bukti Packing terlihat Admin/Produksi, tarik paket lolos QC kembali ke QC,
 * foto QC privat + dikompres, tagihan selisih terlihat PT penanggung, daftar Packing tanpa N+1.
 */
class PackingAuditAkhirTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Outlet $outlet;

    private User $spv;

    private User $packer;

    private User $shipper;

    private User $admin;

    private Ingredient $milk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('public');
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $packing = Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing']);
        $pengiriman = Company::create(['name' => 'PT Pengiriman', 'code' => 'PENGIRIMAN', 'type' => 'pengiriman']);
        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A', 'address' => 'Jl. Contoh 1']);
        $this->spv = $this->user('spv_produksi', $produksi);
        $this->packer = $this->user('spv_packing', $packing);
        $this->shipper = $this->user('spv_pengiriman', $pengiriman);
        $this->admin = $this->user('admin_pusat', $this->holding);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30, 'transfer_price' => 10]);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function packed(): PackingOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => 100, 'qty_disetujui' => 100, 'unit_price' => 10]);

        $svc = app(ProductionBatchService::class);
        $batch = $svc->start($po->fresh(), $this->spv);
        $batch = $svc->finish($batch, [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 100, 'expiry_date' => now()->addDays(60)->toDateString()]]);
        $pack = $batch->fresh()->packingOrder;
        app(PackingOrderService::class)->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]], $this->packer);

        return $pack->fresh();
    }

    private function pass(PackingOrder $pack): PackingOrder
    {
        return app(PackingOrderService::class)->qc($pack->fresh(), $this->packer, true, null, null, ['qc/a.jpg'], QcChecklist::allChecked(), 'Mudah pecah');
    }

    private function claim(string $responsible, string $no): ReceivingClaim
    {
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'invoice_no' => $no, 'tanggal' => now()->toDateString(), 'status' => 'disetujui']);

        return ReceivingClaim::create([
            'delivery_invoice_id' => $invoice->id, 'responsible' => $responsible,
            'company_id' => Company::where('type', $responsible)->value('id'), 'amount' => 50000, 'status' => 'ditagihkan', 'created_by' => $this->admin->id,
        ]);
    }

    // ---- Tarik kembali ke QC ----

    public function test_recalling_a_passed_package_returns_it_to_the_qc_queue_without_touching_stock(): void
    {
        $pack = $this->pass($this->packed());
        $po = $pack->productionBatch->purchaseOrder;
        $this->assertSame('dikemas', $po->fresh()->status);
        $stock = (float) DB::table('warehouse_stock_lots')->sum('qty_remaining');

        $recalled = app(PackingOrderService::class)->recall($pack, $this->packer, 'label_salah', null);

        $this->assertSame('dikemas', $recalled->status);
        $this->assertNull($recalled->qc_passed_at);
        $this->assertNull($recalled->handover_note);
        $this->assertNull($recalled->qc_checklist);
        $this->assertStringContainsString('Label / tanggal salah', (string) $recalled->qc_note);
        $this->assertSame('diproses_produksi', $po->fresh()->status);
        $this->assertSame($stock, (float) DB::table('warehouse_stock_lots')->sum('qty_remaining'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'packing.recalled']);

        // QC ulang berjalan normal (wajib bukti lagi)
        $this->assertSame('qc_lolos', $this->pass($recalled)->status);
        $this->assertSame('dikemas', $po->fresh()->status);
    }

    public function test_recall_is_refused_after_shipping_picks_the_package_or_with_bad_reason(): void
    {
        $pack = $this->pass($this->packed());
        $svc = app(PackingOrderService::class);

        foreach ([['nonsense', null], ['lainnya', '  ']] as [$reason, $note]) {
            try {
                $svc->recall($pack, $this->packer, $reason, $note);
                $this->fail('harus ditolak');
            } catch (RuntimeException $e) {
                $this->assertSame('qc_lolos', $pack->fresh()->status);
            }
        }

        app(ShipmentService::class)->dispatch($pack->fresh(), $this->shipper, 'JNE');

        $this->expectException(RuntimeException::class);
        $svc->recall($pack->fresh(), $this->packer, 'label_salah');
    }

    public function test_recall_button_only_on_passed_packages_in_the_table(): void
    {
        $pack = $this->packed();
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)->assertActionHidden(TestAction::make('recall')->table($pack));

        $this->pass($pack);

        Livewire::test(ListPackingOrders::class)
            ->assertActionVisible(TestAction::make('recall')->table($pack))
            ->callAction(TestAction::make('recall')->table($pack), ['reason' => 'kemasan_rusak'])
            ->assertHasNoActionErrors();

        $this->assertSame('dikemas', $pack->fresh()->status);
    }

    // ---- Foto privat + kompres ----

    public function test_qc_photos_are_compressed_to_jpeg_and_deleted_on_rejection(): void
    {
        $big = imagecreatetruecolor(3200, 2400);
        ob_start();
        imagepng($big);
        Storage::disk('local')->put('qc/besar.png', (string) ob_get_clean());

        $out = QcPhotos::compress(['qc/besar.png']);

        $this->assertSame(['qc/besar.jpg'], $out);
        Storage::disk('local')->assertMissing('qc/besar.png');
        [$w, $h] = getimagesizefromstring(Storage::disk('local')->get('qc/besar.jpg'));
        $this->assertSame(1600, $w);
        $this->assertSame(1200, $h);

        QcPhotos::delete($out);
        Storage::disk('local')->assertMissing('qc/besar.jpg');
    }

    public function test_qc_photo_url_is_signed_for_private_disk_and_falls_back_to_legacy_public(): void
    {
        $this->assertNull(QcPhotos::url('qc/tidak-ada.jpg'));
        $this->assertNull(QcPhotos::url(null));

        Storage::disk('local')->put('qc/baru.jpg', 'x');
        $url = QcPhotos::url('qc/baru.jpg');
        $this->assertStringContainsString('expiration=', (string) $url);   // disk asli menambah signature= (diuji di browser)
        $this->assertStringNotContainsString('/storage/qc/baru.jpg', (string) $url);

        Storage::disk('public')->put('qc/lama.jpg', 'x');
        $this->assertStringContainsString('/storage/qc/lama.jpg', (string) QcPhotos::url('qc/lama.jpg'));
    }

    // ---- Bukti Packing terlihat Admin & Produksi ----

    public function test_evidence_partial_shows_packing_proof_for_shipped_invoice_and_notes_manual_input(): void
    {
        $pack = $this->pass($this->packed());
        Storage::disk('local')->put('qc/a.jpg', 'x');
        $shipment = app(ShipmentService::class)->dispatch($pack->fresh(), $this->shipper, 'JNE');
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'shipment_id' => $shipment->id, 'invoice_no' => 'SJ-1', 'tanggal' => now()->toDateString(), 'status' => 'menunggu_approval']);

        $html = view('filament.partials.packing-evidence', ['invoice' => $invoice->fresh()])->render();
        $this->assertStringContainsString('Bukti dari Packing', $html);
        $this->assertStringContainsString('JNE', $html);
        $this->assertStringContainsString('Mudah pecah', $html);
        $this->assertStringContainsString('Susu', $html);
        $this->assertStringContainsString('expiration=', $html);                // foto lewat tautan sementara (bukan /storage publik)

        $manual = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'invoice_no' => 'SJ-2', 'tanggal' => now()->toDateString(), 'status' => 'menunggu_approval']);
        $this->assertStringContainsString('tanpa pengiriman', view('filament.partials.packing-evidence', ['invoice' => $manual])->render());
    }

    // ---- Tagihan selisih terlihat PT penanggung ----

    public function test_pt_supervisors_see_only_claims_charged_to_their_company_read_only(): void
    {
        $forPacking = $this->claim('packing', 'SJ-P');
        $forShipping = $this->claim('pengiriman', 'SJ-S');
        $forOutlet = $this->claim('outlet', 'SJ-O');

        $this->actingAs($this->packer);
        $this->assertTrue(ReceivingClaimResource::canViewAny());
        $this->assertTrue(ReceivingClaimResource::shouldRegisterNavigation());
        $this->assertSame([$forPacking->id], ReceivingClaimResource::getEloquentQuery()->pluck('id')->all());
        $this->assertTrue($this->packer->can('view', $forPacking));
        $this->assertFalse($this->packer->can('view', $forShipping));
        $this->assertFalse($this->packer->can('update', $forPacking));
        $this->assertFalse(ReceivingClaimResource::canGloballySearch());
        Livewire::test(ListReceivingClaims::class)
            ->assertCanSeeTableRecords([$forPacking])
            ->assertCanNotSeeTableRecords([$forShipping, $forOutlet])
            ->assertActionHidden(TestAction::make('settle')->table($forPacking))
            ->assertActionVisible(TestAction::make('detail')->table($forPacking));

        $this->actingAs($this->shipper);
        $this->assertSame([$forShipping->id], ReceivingClaimResource::getEloquentQuery()->pluck('id')->all());

        $this->actingAs($this->admin);
        $this->assertCount(3, ReceivingClaimResource::getEloquentQuery()->get());
        Livewire::test(ListReceivingClaims::class)->assertActionVisible(TestAction::make('settle')->table($forPacking));

        $this->actingAs($this->spv);
        $this->assertFalse(ReceivingClaimResource::canViewAny());
        $this->assertFalse(ReceivingClaimResource::shouldRegisterNavigation());
    }

    public function test_bell_shows_open_claims_to_the_charged_pt_only(): void
    {
        $this->claim('packing', 'SJ-P');
        $inbox = app(TaskInboxService::class);

        $keys = fn (User $u) => collect($inbox->forUser($u)['tasks'])->pluck('key')->all();
        $this->assertContains('claim_pt_packing', $keys($this->packer));
        $this->assertNotContains('claim_pt_pengiriman', $keys($this->shipper));
        $this->assertNotContains('claim_pt_packing', $keys($this->shipper));
    }

    // ---- N+1 daftar Packing ----

    public function test_packing_list_query_count_does_not_grow_with_rows(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->packed();
        }

        $this->actingAs($this->packer);
        DB::enableQueryLog();
        Livewire::test(ListPackingOrders::class)->assertSuccessful();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(60, $queries, "daftar Packing memakai {$queries} query untuk 6 baris");
    }

    // ---- Filter cepat, info pengambilan, kartu dasbor ----

    public function test_quick_filters_separate_waiting_from_picked_up_and_the_card_matches_the_table(): void
    {
        $waiting = $this->pass($this->packed());
        $picked = $this->pass($this->packed());
        app(ShipmentService::class)->dispatch($picked->fresh(), $this->shipper, 'JNE');
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)
            ->filterTable('menunggu_diambil', true)
            ->assertCanSeeTableRecords([$waiting])
            ->assertCanNotSeeTableRecords([$picked]);

        Livewire::test(ListPackingOrders::class)
            ->filterTable('sudah_diambil', true)
            ->assertCanSeeTableRecords([$picked])
            ->assertCanNotSeeTableRecords([$waiting]);

        $q = app(ScmInsightsService::class)->packingQueue();
        $this->assertSame(1, $q['diserahkan7']);
        Livewire::test(ListPackingOrders::class)->filterTable('diserahkan_7_hari', true)->assertCanSeeTableRecords([$picked])->assertCanNotSeeTableRecords([$waiting]);
        $this->assertSame(1, $q['siapSerah']);                                   // sama dengan baris filter "Menunggu diambil"
        $this->assertSame('shipper', $picked->fresh()->shipment->shippedBy->name === 'spv_pengiriman' ? 'shipper' : 'x');
    }

    public function test_dashboard_widgets_with_custom_views_actually_poll(): void
    {
        foreach (glob(resource_path('views/filament/widgets/*-widget.blade.php')) as $file) {
            $src = file_get_contents($file);

            if (str_contains($src, 'x-filament-widgets::widget') && ! str_contains($file, 'quick-actions') && ! str_contains($file, 'order-masuk-need')) {
                $this->assertStringContainsString('wire:poll', $src, basename($file).' tidak punya wire:poll — angkanya tidak akan menyegar sendiri');
            }
        }
    }

    // ---- Jumlah kardus, tambah bukti, riwayat Tarik ke QC ----

    public function test_box_count_is_saved_at_qc_pass_and_validated(): void
    {
        $svc = app(PackingOrderService::class);
        $pack = $this->packed();

        foreach ([0, 31] as $bad) {
            try {
                $svc->qc($pack->fresh(), $this->packer, true, null, null, ['qc/a.jpg'], QcChecklist::allChecked(), null, $bad);
                $this->fail('harus ditolak');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Jumlah kardus', $e->getMessage());
                $this->assertSame('dikemas', $pack->fresh()->status);
            }
        }

        $passed = $svc->qc($pack->fresh(), $this->packer, true, null, null, ['qc/a.jpg'], QcChecklist::allChecked(), null, 3);
        $this->assertSame(3, $passed->box_count);

        $html = view('filament.partials.packing-evidence', ['invoice' => DeliveryInvoice::create([
            'outlet_id' => $this->outlet->id, 'shipment_id' => app(ShipmentService::class)->dispatch($passed->fresh(), $this->shipper, 'JNE')->id,
            'invoice_no' => 'SJ-K', 'tanggal' => now()->toDateString(), 'status' => 'menunggu_approval',
        ])->fresh()])->render();
        $this->assertStringContainsString('Jumlah kardus', $html);
    }

    public function test_adding_evidence_only_appends_and_is_blocked_after_pickup(): void
    {
        $pack = $this->pass($this->packed());
        $svc = app(PackingOrderService::class);
        $before = $pack->qc_photo_paths;

        $this->expectFailureMessage(fn () => $svc->addEvidence($pack->fresh(), $this->packer, [], '  '), 'minimal satu foto');

        $after = $svc->addEvidence($pack->fresh(), $this->packer, ['qc/tambahan.jpg'], 'Foto sisi kiri');
        $after = $svc->addEvidence($after, $this->packer, [], 'Segel diperkuat');

        $this->assertSame($before, $after->qc_photo_paths);                    // bukti lama tidak berubah
        $this->assertCount(2, $after->qc_addenda);
        $this->assertSame(['qc/tambahan.jpg'], $after->qc_addenda[0]['photos']);
        $this->assertSame($this->packer->id, $after->qc_addenda[1]['by']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'packing.evidence_added']);

        $this->expectFailureMessage(fn () => $svc->addEvidence($after, $this->packer, ['qc/1.jpg', 'qc/2.jpg', 'qc/3.jpg', 'qc/4.jpg'], null), 'Maksimal');

        app(ShipmentService::class)->dispatch($after->fresh(), $this->shipper, 'JNE');
        $this->expectFailureMessage(fn () => $svc->addEvidence($after->fresh(), $this->packer, [], 'terlambat'), 'tidak lagi berstatus lolos QC');
    }

    public function test_recall_keeps_the_cancelled_pass_in_history_with_its_photos_and_addenda(): void
    {
        $svc = app(PackingOrderService::class);
        $pack = $svc->qc($this->packed()->fresh(), $this->packer, true, null, null, ['qc/lama.jpg'], QcChecklist::allChecked(), null, 2);
        $pack = $svc->addEvidence($pack, $this->packer, ['qc/tambahan.jpg'], 'koreksi');

        $recalled = $svc->recall($pack, $this->packer, 'label_salah', 'cetak ulang');

        $this->assertNull($recalled->qc_addenda);
        $this->assertCount(1, $recalled->qc_history);
        $h = $recalled->qc_history[0];
        $this->assertSame('label_salah', $h['reason']);
        $this->assertSame(2, $h['box_count']);
        $this->assertEqualsCanonicalizing(['qc/lama.jpg', 'qc/tambahan.jpg'], $h['photos']);

        // QC ulang menimpa foto aktif, tapi riwayat tetap ada dan tampil
        $again = $svc->qc($recalled, $this->packer, true, null, null, ['qc/baru.jpg'], QcChecklist::allChecked(), null, 4);
        $this->assertSame(['qc/baru.jpg'], $again->qc_photo_paths);
        $this->assertCount(1, $again->qc_history);
        $this->assertStringContainsString('Riwayat: QC lolos yang dibatalkan', view('filament.partials.qc-history', ['pack' => $again])->render());
    }

    private function expectFailureMessage(callable $fn, string $contains): void
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }

        $this->fail("Harus ditolak: {$contains}");
    }

    public function test_add_evidence_button_only_for_passed_unpicked_packages(): void
    {
        $pack = $this->packed();
        $this->actingAs($this->packer);

        Livewire::test(ListPackingOrders::class)->assertActionHidden(TestAction::make('addEvidence')->table($pack));

        $this->pass($pack);

        Livewire::test(ListPackingOrders::class)
            ->assertActionVisible(TestAction::make('addEvidence')->table($pack))
            ->callAction(TestAction::make('addEvidence')->table($pack), ['note' => 'Segel diperkuat'])
            ->assertHasNoActionErrors();

        $this->assertCount(1, $pack->fresh()->qc_addenda);

        app(ShipmentService::class)->dispatch($pack->fresh(), $this->shipper, 'JNE');
        Livewire::test(ListPackingOrders::class)->assertActionHidden(TestAction::make('addEvidence')->table($pack));
    }

    // ---- Cetak (tab baru) vs Unduh (file) ----

    private function provision(User $user): string
    {
        $company = Company::find(DB::table('user_company_roles')->where('user_id', $user->id)->value('company_id'));
        $token = 'tok-'.$company->id;
        DeviceProvisioning::firstOrCreate(['device_token' => $token], ['company_id' => $company->id, 'provisioned_by' => $user->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        return $token;
    }

    public function test_print_route_opens_the_pdf_inline_for_authorized_users_only(): void
    {
        $pack = $this->pass($this->packed());
        $tokenPacker = $this->provision($this->packer);
        $url = fn (string $doc, ?PackingOrder $rec, array $extra = []) => Documents::printUrl($doc, $rec, $extra);

        $res = $this->actingAs($this->packer)->get($url('packing_list', $pack, ['device_token' => $tokenPacker]));
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline;', (string) $res->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $res->streamedContent());

        // label dengan parameter dus; parameter diubah tanpa tanda tangan baru ditolak
        $this->actingAs($this->packer)->get($url('package_labels', $pack, ['boxes' => 2, 'device_token' => $tokenPacker]))->assertOk();
        $tampered = str_replace('boxes=2', 'boxes=9', $url('package_labels', $pack, ['boxes' => 2, 'device_token' => $tokenPacker]));
        $this->actingAs($this->packer)->get($tampered)->assertForbidden();

        // tanpa tanda tangan
        $this->actingAs($this->packer)->get('/admin/dokumen/packing_list?id='.$pack->id.'&device_token='.$tokenPacker)->assertForbidden();

        // tanda tangan benar tetapi peran tidak berhak atas dokumen Packing
        $tokenShip = $this->provision($this->shipper);
        $this->flushSession();                       // pindah pengguna: sesi sebelumnya (hash kata sandi) tidak boleh terbawa
        $this->actingAs($this->shipper)->get($url('packing_list', $pack, ['device_token' => $tokenShip]))->assertForbidden();
        $this->actingAs($this->shipper)->get($url('financial_report', null, ['period' => '2026-10', 'device_token' => $tokenShip]))->assertForbidden();

        // dokumen tak dikenal / data tak ada
        $this->flushSession();
        $this->actingAs($this->packer)->get($url('rahasia', null, ['device_token' => $tokenPacker]))->assertNotFound();
        $this->actingAs($this->packer)->get(Documents::printUrl('packing_list', (new PackingOrder)->forceFill(['id' => 99999]), ['device_token' => $tokenPacker]))->assertNotFound();

        // belum login → tidak ada PDF
        $this->flushSession();
        auth()->logout();
        $this->get($url('packing_list', $pack, ['device_token' => $tokenPacker]))->assertRedirect();
    }

    public function test_reports_print_with_valid_parameters_and_reject_bad_ones(): void
    {
        $token = $this->provision($this->admin);

        $this->actingAs($this->admin)->get(Documents::printUrl('financial_report', null, ['period' => '2026-10', 'device_token' => $token]))->assertOk();
        $this->actingAs($this->admin)->get(Documents::printUrl('production_report', null, ['from' => '2026-10-01', 'to' => '2026-10-04', 'device_token' => $token]))->assertOk();
        $this->actingAs($this->admin)->get(Documents::printUrl('financial_report', null, ['period' => 'abc', 'device_token' => $token]))->assertStatus(422);
    }

    public function test_download_mode_still_sends_an_attachment(): void
    {
        $pack = $this->pass($this->packed());
        $response = Documents::render('pick_list', $pack, [], false);

        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_every_document_has_a_print_and_a_download_button(): void
    {
        $pack = $this->packed();
        $this->actingAs($this->packer);

        $page = Livewire::test(ListPackingOrders::class);
        foreach (['printPickList', 'downloadPickList', 'printPackingList', 'downloadPackingList'] as $name) {
            $page->assertActionExists(TestAction::make($name)->table($pack));
        }
    }
}
