<?php

namespace Tests\Feature;

use App\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use App\Filament\Resources\ReturnRequests\Pages\ListReturnRequests;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLot;
use App\Services\Dsh\ProductionReportService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Scm\ReturnRequestService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Tahap 2: retur per bahan + foto, keputusan SPV Produksi, stok outlet, pemeriksaan sebelum restock. */
class ReturnsTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;

    private Company $produksi;

    private Outlet $outlet;

    private User $kasir;

    private User $regional;

    private User $spvProduksi;

    private User $spvPengiriman;

    private Ingredient $milk;

    private Ingredient $cup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('public');

        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $pengiriman = Company::create(['name' => 'PT Pengiriman', 'code' => 'PENGIRIMAN', 'type' => 'pengiriman']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet A']);

        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);

        $this->regional = $this->companyUser('spv_regional', $this->penjualan);
        UserOutletRole::create(['user_id' => $this->regional->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => true]);
        $this->spvProduksi = $this->companyUser('spv_produksi', $this->produksi);
        $this->spvPengiriman = $this->companyUser('spv_pengiriman', $pengiriman);

        $this->milk = Ingredient::create(['name' => 'Susu', 'unit' => 'unit', 'track_expiry' => true, 'shelf_life_days' => 30]);
        $this->cup = Ingredient::create(['name' => 'Cup', 'unit' => 'unit']);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 1000]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->cup->id, 'current_stock' => 200]);
    }

    private function companyUser(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function svc(): ReturnRequestService
    {
        return app(ReturnRequestService::class);
    }

    private function stock(Ingredient $i): float
    {
        return (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $i->id)->value('current_stock');
    }

    private function damaged(?array $items = null, array $photos = ['returns/a.png']): ReturnRequest
    {
        return $this->svc()->submit($this->outlet, $this->kasir, 'barang_rusak', null, 'Kardus basah',
            $items ?? [['ingredient_id' => $this->milk->id, 'qty' => 100, 'reason' => 'kemasan_bocor'], ['ingredient_id' => $this->cup->id, 'qty' => 20, 'reason' => 'rusak']], $photos);
    }

    private function surplus(?array $items = null): ReturnRequest
    {
        return $this->svc()->submit($this->outlet, $this->kasir, 'kelebihan_stok', null, null,
            $items ?? [['ingredient_id' => $this->milk->id, 'qty' => 300, 'reason' => null], ['ingredient_id' => $this->cup->id, 'qty' => 50, 'reason' => null]]);
    }

    // ---- pengajuan --------------------------------------------------------

    public function test_submit_stores_items_with_reasons_and_photo(): void
    {
        $r = $this->damaged();

        $this->assertSame('diajukan', $r->status);
        $this->assertCount(2, $r->items);
        $this->assertSame('kemasan_bocor', $r->items->firstWhere('ingredient_id', $this->milk->id)->reason);
        $this->assertSame(['returns/a.png'], $r->photo_paths);
        $this->assertStringContainsString('Susu 100 unit', $r->itemsSummary());
    }

    public function test_submit_rejects_invalid_requests(): void
    {
        $cases = [
            'tanpa item' => fn () => $this->svc()->submit($this->outlet, $this->kasir, 'kelebihan_stok', null, null, []),
            'rusak tanpa foto' => fn () => $this->damaged(null, []),
            'rusak tanpa alasan' => fn () => $this->damaged([['ingredient_id' => $this->milk->id, 'qty' => 5, 'reason' => null]]),
            'foto lebih dari 3' => fn () => $this->damaged(null, ['a', 'b', 'c', 'd']),
            'kelebihan melebihi stok outlet' => fn () => $this->surplus([['ingredient_id' => $this->milk->id, 'qty' => 5000, 'reason' => null]]),
            'jenis tidak valid' => fn () => $this->svc()->submit($this->outlet, $this->kasir, 'lain', null, null, [['ingredient_id' => $this->milk->id, 'qty' => 1]]),
        ];

        foreach ($cases as $label => $call) {
            try {
                $call();
                $this->fail("Harus ditolak: {$label}");
            } catch (RuntimeException) {
                $this->assertSame(0, ReturnRequest::count(), $label);
            }
        }
    }

    public function test_damaged_return_linked_to_invoice_is_limited_to_received_quantity(): void
    {
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'invoice_no' => 'SJ-1', 'tanggal' => today(), 'status' => 'disetujui']);
        DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $this->milk->id, 'qty_kirim' => 500, 'qty_real' => 480, 'qty_posted' => 480]);   // sudah masuk stok outlet

        $ok = $this->svc()->submit($this->outlet, $this->kasir, 'barang_rusak', $invoice->id, null, [['ingredient_id' => $this->milk->id, 'qty' => 480, 'reason' => 'rusak']], ['returns/a.png']);
        $this->assertSame('diajukan', $ok->status);

        $this->expectException(RuntimeException::class);
        $this->svc()->submit($this->outlet, $this->kasir, 'barang_rusak', $invoice->id, null, [['ingredient_id' => $this->milk->id, 'qty' => 481, 'reason' => 'rusak']], ['returns/a.png']);
    }

    // ---- stok outlet ------------------------------------------------------

    public function test_regional_approval_writes_off_damaged_items_from_outlet_stock_once(): void
    {
        $r = $this->damaged();

        $this->svc()->approve($r, $this->regional);

        $this->assertEquals(900, $this->stock($this->milk));
        $this->assertEquals(180, $this->stock($this->cup));
        $this->assertDatabaseHas('stock_movements', ['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'type' => 'keluar_retur_rusak', 'qty' => -100, 'ref_type' => 'return_requests', 'ref_id' => $r->id]);
        $this->assertNotNull($r->fresh()->outlet_stock_out_at);

        try {
            $this->svc()->approve($r->fresh(), $this->regional);   // sudah diproses
        } catch (RuntimeException) {
        }
        $this->assertEquals(900, $this->stock($this->milk));      // tidak berkurang ganda
    }

    public function test_write_off_is_capped_at_available_outlet_stock(): void
    {
        $r = $this->damaged([['ingredient_id' => $this->cup->id, 'qty' => 150, 'reason' => 'rusak']]);
        IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $this->cup->id)->update(['current_stock' => 60]);   // sudah terjual sebagian

        $this->svc()->approve($r, $this->regional);

        $this->assertEquals(0, $this->stock($this->cup));          // tidak negatif
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $this->cup->id, 'type' => 'keluar_retur_rusak', 'qty' => -60]);
    }

    public function test_rejection_and_surplus_approval_do_not_touch_outlet_stock(): void
    {
        $this->svc()->reject($this->damaged(), $this->regional, 'Foto kurang jelas');
        $surplus = $this->surplus();
        $this->svc()->approve($surplus, $this->regional);

        $this->assertEquals(1000, $this->stock($this->milk));
        $this->assertNull($surplus->fresh()->outlet_stock_out_at);
    }

    public function test_surplus_leaves_outlet_stock_when_picked_up(): void
    {
        $r = $this->surplus();
        $this->svc()->approve($r, $this->regional);

        $this->svc()->markPickedUp($r->fresh());

        $this->assertEquals(700, $this->stock($this->milk));
        $this->assertEquals(150, $this->stock($this->cup));
        $this->assertDatabaseHas('stock_movements', ['ingredient_id' => $this->milk->id, 'type' => 'keluar_retur_kelebihan', 'qty' => -300]);
        $this->assertSame('diambil_pengiriman', $r->fresh()->status);
    }

    // ---- keputusan barang rusak ------------------------------------------

    private function approvedDamaged(): ReturnRequest
    {
        $r = $this->damaged();
        $this->svc()->approve($r, $this->regional);

        return $r->fresh();
    }

    public function test_replace_decision_creates_priority_po_with_accepted_quantities(): void
    {
        $r = $this->approvedDamaged();
        $milkItem = $r->items->firstWhere('ingredient_id', $this->milk->id);
        $cupItem = $r->items->firstWhere('ingredient_id', $this->cup->id);

        $done = $this->svc()->decideDamaged($r, $this->spvProduksi, 'ganti_baru', [$milkItem->id => 80, $cupItem->id => 20], 'Foto jelas');

        $this->assertSame('selesai', $done->status);
        $this->assertSame('ganti_baru', $done->disposition);
        $po = $done->replacementPo;
        $this->assertSame('retur', $po->source);
        $this->assertSame('disetujui_spv', $po->status);          // langsung masuk Order Masuk, tanpa approval Regional
        $this->assertSame($this->spvProduksi->id, $po->approved_by);
        $this->assertEquals(80, $po->items->firstWhere('ingredient_id', $this->milk->id)->qty_disetujui);
        $this->assertEquals(80, $milkItem->fresh()->qty_diterima);
    }

    public function test_replacement_po_is_listed_first_in_order_masuk_with_priority_tag(): void
    {
        $normal = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-BIASA', 'status' => 'disetujui_spv', 'source' => 'auto', 'approved_at' => now()->subDays(3)]);
        $normal->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => 10, 'qty_disetujui' => 10]);
        $done = $this->svc()->decideDamaged($this->approvedDamaged(), $this->spvProduksi, 'ganti_baru');
        $this->actingAs($this->spvProduksi);

        Livewire::test(ListProductionOrders::class)
            ->assertCanSeeTableRecords([$done->replacementPo, $normal], inOrder: true);

        $inbox = app(TaskInboxService::class)->forUser($this->spvProduksi);
        $this->assertContains('po_retur', array_column($inbox['tasks'], 'key'));
        $this->assertSame(1, collect($inbox['tasks'])->firstWhere('key', 'po_produksi')['count']);   // retur tidak dihitung dua kali
    }

    public function test_credit_decision_records_loss_without_replacement(): void
    {
        $done = $this->svc()->decideDamaged($this->approvedDamaged(), $this->spvProduksi, 'kredit');

        $this->assertSame('selesai', $done->status);
        $this->assertSame('kredit', $done->disposition);
        $this->assertNull($done->replacement_po_id);
        $this->assertSame(0, PurchaseOrder::where('source', 'retur')->count());
    }

    public function test_reject_claim_requires_a_note_and_zeroes_accepted_quantities(): void
    {
        $r = $this->approvedDamaged();

        try {
            $this->svc()->decideDamaged($r, $this->spvProduksi, 'tolak_klaim', [], '  ');
            $this->fail('Alasan wajib');
        } catch (RuntimeException) {
        }

        $done = $this->svc()->decideDamaged($r->fresh(), $this->spvProduksi, 'tolak_klaim', [], 'Tidak ada kerusakan pada foto');
        $this->assertSame('ditolak', $done->status);
        $this->assertSame('tolak_klaim', $done->disposition);
        $this->assertEquals(0, $done->items->sum('qty_diterima'));
        $this->assertSame(0, PurchaseOrder::where('source', 'retur')->count());
    }

    public function test_decision_validates_status_and_quantities(): void
    {
        $fresh = $this->damaged();                                   // belum disetujui Regional
        try {
            $this->svc()->decideDamaged($fresh, $this->spvProduksi, 'kredit');
            $this->fail('Belum disetujui Regional');
        } catch (RuntimeException) {
        }

        $r = $this->approvedDamaged();
        $item = $r->items->first();
        try {
            $this->svc()->decideDamaged($r, $this->spvProduksi, 'ganti_baru', [$item->id => 9999]);
            $this->fail('Melebihi klaim');
        } catch (RuntimeException) {
        }
        try {
            $this->svc()->decideDamaged($r, $this->spvProduksi, 'ganti_baru', $r->items->mapWithKeys(fn ($i) => [$i->id => 0])->all());
            $this->fail('Semua nol harus ditolak');
        } catch (RuntimeException) {
        }

        $this->assertSame('disetujui_spv', $r->fresh()->status);
    }

    // ---- pemeriksaan kelebihan stok --------------------------------------

    private function pickedUpSurplus(): ReturnRequest
    {
        $r = $this->surplus();
        $this->svc()->approve($r, $this->regional);
        $this->svc()->markPickedUp($r->fresh());

        return $r->fresh();
    }

    public function test_inspection_restocks_only_the_fit_quantity_as_a_new_lot(): void
    {
        $r = $this->pickedUpSurplus();
        $milkItem = $r->items->firstWhere('ingredient_id', $this->milk->id);
        $cupItem = $r->items->firstWhere('ingredient_id', $this->cup->id);
        $expiry = now()->addDays(20)->toDateString();

        $done = $this->svc()->inspectSurplus($r, $this->spvProduksi, [
            $milkItem->id => ['qty_layak' => 250, 'expiry_date' => $expiry],
            $cupItem->id => ['qty_layak' => 50],
        ], 'Sebagian kemasan penyok');

        $this->assertSame('selesai', $done->status);
        $this->assertSame('diterima_kembali', $done->disposition);
        $this->assertEquals(250, WarehouseStock::where('ingredient_id', $this->milk->id)->value('current_stock'));   // 50 tidak layak tak masuk
        $lot = WarehouseStockLot::where('ingredient_id', $this->milk->id)->first();
        $this->assertSame('RETUR-'.$r->id, $lot->lot_no);
        $this->assertSame($expiry, $lot->expiry_date->toDateString());
        $this->assertDatabaseHas('warehouse_stock_movements', ['ingredient_id' => $this->milk->id, 'type' => 'retur_masuk', 'qty' => 250, 'ref_id' => $r->id]);
        $this->assertEquals(250, $milkItem->fresh()->qty_diterima);
    }

    public function test_inspection_does_not_require_expiry_and_still_rejects_a_past_date(): void
    {
        $r = $this->pickedUpSurplus();
        $milkItem = $r->items->firstWhere('ingredient_id', $this->milk->id);
        $cupItem = $r->items->firstWhere('ingredient_id', $this->cup->id);

        $done = $this->svc()->inspectSurplus($r, $this->spvProduksi, [
            $milkItem->id => ['qty_layak' => 100],
            $cupItem->id => ['qty_layak' => 0],
        ]);

        $this->assertSame('selesai', $done->status);
        $this->assertNull(WarehouseStockLot::where('ingredient_id', $this->milk->id)->value('expiry_date'));

        $pastDateRequest = $this->pickedUpSurplus();
        $pastDateMilkItem = $pastDateRequest->items->firstWhere('ingredient_id', $this->milk->id);
        $pastDateCupItem = $pastDateRequest->items->firstWhere('ingredient_id', $this->cup->id);

        $this->expectException(RuntimeException::class);
        $this->svc()->inspectSurplus($pastDateRequest, $this->spvProduksi, [
            $pastDateMilkItem->id => ['qty_layak' => 100, 'expiry_date' => now()->subDay()->toDateString()],
            $pastDateCupItem->id => ['qty_layak' => 0],
        ]);
    }

    public function test_inspection_only_after_pickup(): void
    {
        $r = $this->surplus();
        $this->svc()->approve($r, $this->regional);

        $this->expectException(RuntimeException::class);
        $this->svc()->inspectSurplus($r->fresh(), $this->spvProduksi, []);
    }

    public function test_production_report_counts_returns_by_decision(): void
    {
        $this->svc()->decideDamaged($this->approvedDamaged(), $this->spvProduksi, 'ganti_baru');
        $this->svc()->decideDamaged($this->approvedDamaged(), $this->spvProduksi, 'kredit');
        $this->svc()->decideDamaged($this->approvedDamaged(), $this->spvProduksi, 'tolak_klaim', [], 'Tidak valid');
        $this->svc()->reject($this->damaged(), $this->regional, 'Foto kurang jelas');
        $this->svc()->inspectSurplus($this->pickedUpSurplus(), $this->spvProduksi, array_combine(
            ReturnRequest::where('type', 'kelebihan_stok')->first()->items->pluck('id')->all(),
            [['qty_layak' => 10, 'expiry_date' => now()->addDays(10)->toDateString()], ['qty_layak' => 5]],
        ));

        [$from, $to] = ProductionReportService::range('7_hari');
        $k = app(ProductionReportService::class)->build($from, $to)['kpi'];

        $this->assertSame(4, $k['returRusak']);
        $this->assertSame(1, $k['returGanti']);
        $this->assertSame(1, $k['returKredit']);
        $this->assertSame(2, $k['returTolak']);          // tolak klaim PT Produksi + ditolak Regional
        $this->assertSame(1, $k['returKelebihan']);
        $this->assertSame(1, $k['returKembali']);
    }

    // ---- UI panel ---------------------------------------------------------

    public function test_decide_action_in_panel_runs_for_spv_produksi_only(): void
    {
        $r = $this->approvedDamaged();
        $items = $r->items->map(fn ($i) => ['id' => $i->id, 'qty_diakui' => (float) $i->qty])->all();

        $holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->actingAs($this->companyUser('admin_pusat', $holding));
        Livewire::test(ListReturnRequests::class)->assertTableActionHidden('decide', $r);

        $this->actingAs($this->spvProduksi);
        Livewire::test(ListReturnRequests::class)
            ->assertTableActionVisible('decide', $r)
            ->callAction(TestAction::make('decide')->table($r), ['disposition' => 'ganti_baru', 'items' => $items])
            ->assertHasNoActionErrors();

        $this->assertSame('ganti_baru', $r->fresh()->disposition);
        $this->assertNotNull($r->fresh()->replacement_po_id);
    }

    public function test_reject_claim_in_panel_needs_reason(): void
    {
        $r = $this->approvedDamaged();
        $this->actingAs($this->spvProduksi);

        Livewire::test(ListReturnRequests::class)
            ->callAction(TestAction::make('decide')->table($r), ['disposition' => 'tolak_klaim', 'note' => null])
            ->assertHasActionErrors(['note' => 'required']);
    }

    public function test_inspect_action_in_panel_restocks_and_pengiriman_cannot_inspect(): void
    {
        $r = $this->pickedUpSurplus();
        $items = $r->items->map(fn ($i) => [
            'id' => $i->id, 'track_expiry' => (bool) $i->ingredient->track_expiry, 'qty_layak' => (float) $i->qty,
            'expiry_date' => $i->ingredient->track_expiry ? now()->addDays(15)->toDateString() : null,
        ])->all();

        $this->actingAs($this->spvPengiriman);
        Livewire::test(ListReturnRequests::class)->assertTableActionHidden('inspect', $r);

        $this->actingAs($this->spvProduksi);
        Livewire::test(ListReturnRequests::class)
            ->callAction(TestAction::make('inspect')->table($r), ['items' => $items])
            ->assertHasNoActionErrors();

        $this->assertSame('selesai', $r->fresh()->status);
        $this->assertEquals(300, WarehouseStock::where('ingredient_id', $this->milk->id)->value('current_stock'));
    }

    public function test_spv_produksi_sees_surplus_returns_only_after_pickup(): void
    {
        $early = $this->surplus();
        $picked = $this->pickedUpSurplus();
        $this->actingAs($this->spvProduksi);

        Livewire::test(ListReturnRequests::class)
            ->assertCanSeeTableRecords([$picked])
            ->assertCanNotSeeTableRecords([$early]);
    }

    public function test_inbox_has_decide_and_inspect_tasks_for_produksi(): void
    {
        $this->approvedDamaged();
        $this->pickedUpSurplus();

        $keys = array_column(app(TaskInboxService::class)->forUser($this->spvProduksi)['tasks'], 'key');
        $this->assertContains('return_rusak', $keys);
        $this->assertContains('return_inspect', $keys);
    }

    // ---- POS (kasir) ------------------------------------------------------

    private function posPost(array $data)
    {
        DeviceProvisioning::firstOrCreate(['device_token' => 'tok-r'], ['outlet_id' => $this->outlet->id, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        return $this->actingAs($this->kasir)->post('/pos/dashboard/return-requests?device_token=tok-r', $data);
    }

    public function test_kasir_submits_return_with_items_and_photos_from_pos(): void
    {
        $this->posPost([
            'type' => 'barang_rusak',
            'note' => 'Kardus basah',
            'items' => [['ingredient_id' => $this->milk->id, 'qty' => 40, 'reason' => 'kemasan_bocor']],
            'photos' => [UploadedFile::fake()->image('bukti1.jpg'), UploadedFile::fake()->image('bukti2.jpg')],
        ])->assertSessionHasNoErrors();

        $r = ReturnRequest::first();
        $this->assertCount(2, $r->photo_paths);
        Storage::disk('public')->assertExists($r->photo_paths[0]);
        $this->assertEquals(40, $r->items->first()->qty);
    }

    public function test_pos_rejects_damaged_return_without_photo_and_cleans_nothing_up(): void
    {
        $this->posPost([
            'type' => 'barang_rusak',
            'items' => [['ingredient_id' => $this->milk->id, 'qty' => 40, 'reason' => 'rusak']],
        ])->assertSessionHasErrors('retur');

        $this->assertSame(0, ReturnRequest::count());
    }

    public function test_pos_deletes_uploaded_photos_when_the_return_is_refused(): void
    {
        $this->posPost([
            'type' => 'kelebihan_stok',
            'items' => [['ingredient_id' => $this->milk->id, 'qty' => 99999]],      // melebihi stok outlet
            'photos' => [UploadedFile::fake()->image('bukti.jpg')],
        ])->assertSessionHasErrors('retur');

        $this->assertSame(0, ReturnRequest::count());
        $this->assertSame([], Storage::disk('public')->allFiles('returns'));       // tidak ada foto yatim
    }

    public function test_pos_validates_items_and_photo_count(): void
    {
        $this->posPost(['type' => 'kelebihan_stok', 'items' => []])->assertSessionHasErrors('items');
        $this->posPost([
            'type' => 'barang_rusak',
            'items' => [['ingredient_id' => $this->milk->id, 'qty' => 1, 'reason' => 'rusak']],
            'photos' => array_fill(0, 4, UploadedFile::fake()->image('b.jpg')),
        ])->assertSessionHasErrors('photos');
    }
}
