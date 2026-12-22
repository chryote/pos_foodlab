<?php

namespace Tests\Feature;

use App\Filament\Pages\LaporanRegion;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Filament\Resources\ReturnRequests\Pages\ListReturnRequests;
use App\Filament\Widgets\RegionApprovalWidget;
use App\Filament\Widgets\RegionWorkListWidget;
use App\Models\Company;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Models\StockThreshold;
use App\Models\User;
use App\Services\Dsh\RegionReportService;
use App\Services\Scm\PurchaseOrderContext;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Stk\AutoOrderGenerator;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Audit SPV Regional 2026-10-04: alasan wajib (tolak PO/retur, ubah jumlah), PO kosong ditolak, PO yang ditolak
 * tidak dibuat ulang otomatis (cooldown), konteks stok, antrean prioritas, dasbor, dan Laporan Region.
 */
class RegionalAuditTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private Outlet $otherOutlet;

    private User $regional;

    private Ingredient $milk;

    private Ingredient $cup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A', 'address' => 'Jl. A']);
        $this->otherOutlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet Lain', 'address' => 'Jl. B']);
        $this->regional = User::create(['name' => 'SPV Regional', 'username' => 'reg'.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $this->regional->id, 'company_id' => $penjualan->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_outlet_roles')->insert(['user_id' => $this->regional->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'unit', 'transfer_price' => 10]);
        $this->cup = Ingredient::create(['code' => 'PK-CUP-016', 'name' => 'Cup', 'unit' => 'unit', 'transfer_price' => 500]);
    }

    private function po(?Outlet $outlet = null, string $status = 'menunggu_approval_spv'): PurchaseOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => ($outlet ?? $this->outlet)->id, 'po_no' => 'PO-'.uniqid(), 'status' => $status, 'source' => 'auto']);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => 100]);
        $po->items()->create(['ingredient_id' => $this->cup->id, 'qty_diminta' => 20]);

        return $po->fresh('items');
    }

    private function svc(): PurchaseOrderService
    {
        return app(PurchaseOrderService::class);
    }

    private function expectFailure(callable $fn, string $contains): void
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }

        $this->fail("Harus ditolak: {$contains}");
    }

    // ---- aturan keputusan ----

    public function test_approve_rules_all_zero_rejected_and_changes_need_a_reason(): void
    {
        $po = $this->po();
        [$a, $b] = $po->items->all();

        $this->expectFailure(fn () => $this->svc()->approve($po, [['id' => $a->id, 'qty_disetujui' => 0], ['id' => $b->id, 'qty_disetujui' => 0]], $this->regional), 'bernilai 0');
        $this->expectFailure(fn () => $this->svc()->approve($po, [['id' => $a->id, 'qty_disetujui' => 80]], $this->regional), 'Alasan wajib');
        $this->expectFailure(fn () => $this->svc()->approve($po, [['id' => $a->id, 'qty_disetujui' => -1]], $this->regional, 'x'), 'tidak valid');
        $this->assertSame('menunggu_approval_spv', $po->fresh()->status);

        $approved = $this->svc()->approve($po->fresh('items'), [['id' => $a->id, 'qty_disetujui' => 80], ['id' => $b->id, 'qty_disetujui' => 0]], $this->regional, '  Stok gudang outlet masih ada  ');
        $this->assertSame('disetujui_spv', $approved->status);
        $this->assertSame('Stok gudang outlet masih ada', $approved->decision_note);
        $this->assertSame(80.0, (float) $a->fresh()->qty_disetujui);
        $this->assertSame(0.0, (float) $b->fresh()->qty_disetujui);

        // tanpa perubahan → alasan tidak wajib
        $plain = $this->po();
        $this->assertSame('disetujui_spv', $this->svc()->approve($plain, [], $this->regional)->status);
        $this->assertNull($plain->fresh()->decision_note);
    }

    public function test_reject_needs_a_reason_for_orders_and_returns(): void
    {
        $po = $this->po();
        $this->expectFailure(fn () => $this->svc()->reject($po, $this->regional), 'Alasan penolakan wajib');
        $this->expectFailure(fn () => $this->svc()->reject($po, $this->regional, '   '), 'Alasan penolakan wajib');

        $this->svc()->reject($po, $this->regional, 'Stok outlet masih cukup');
        $this->assertSame('ditolak_spv', $po->fresh()->status);
        $this->assertSame('Stok outlet masih cukup', $po->fresh()->decision_note);

        $return = ReturnRequest::create(['requested_by' => $this->regional->id, 'outlet_id' => $this->outlet->id, 'type' => 'barang_rusak', 'status' => 'diajukan']);
        $returns = app(ReturnRequestService::class);
        $this->expectFailure(fn () => $returns->reject($return, $this->regional), 'Alasan penolakan wajib');
        $returns->reject($return, $this->regional, 'Foto tidak jelas');
        $this->assertSame('ditolak', $return->fresh()->status);
        $this->assertSame('Foto tidak jelas', $return->fresh()->decision_note);
    }

    // ---- PO yang ditolak tidak muncul lagi ----

    public function test_a_rejected_auto_order_is_not_recreated_during_the_cooldown(): void
    {
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'min_qty' => 100, 'par_qty' => 500]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 10]);

        $first = app(AutoOrderGenerator::class)->run();
        $this->assertCount(1, $first);
        $po = $first[0]->purchaseOrder;
        $this->assertSame('menunggu_approval_spv', $po->status);

        $this->svc()->reject($po, $this->regional, 'Belum perlu');

        $this->assertCount(0, app(AutoOrderGenerator::class)->run(), 'tidak boleh langsung dibuat ulang');
        $this->assertSame(1, PurchaseOrder::where('outlet_id', $this->outlet->id)->count());

        // Lewat masa tahan → boleh lagi
        $po->update(['approved_at' => now()->subDays(4)]);
        $this->assertCount(1, app(AutoOrderGenerator::class)->run());
        $this->assertSame(2, PurchaseOrder::where('outlet_id', $this->outlet->id)->count());
    }

    public function test_cooldown_can_be_disabled_and_other_outlets_and_items_are_unaffected(): void
    {
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'min_qty' => 100, 'par_qty' => 500]);
        StockThreshold::create(['outlet_id' => $this->otherOutlet->id, 'ingredient_id' => $this->milk->id, 'min_qty' => 100, 'par_qty' => 500]);
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->cup->id, 'min_qty' => 50, 'par_qty' => 200]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 10]);
        IngredientStock::create(['outlet_id' => $this->otherOutlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 10]);

        $rejected = $this->po();                                             // ditolak: susu + cup di Outlet A
        $this->svc()->reject($rejected, $this->regional, 'Belum perlu');

        $created = app(AutoOrderGenerator::class)->run();
        $this->assertCount(1, $created);                                      // hanya susu Outlet Lain; susu & cup Outlet A ditahan
        $this->assertSame($this->otherOutlet->id, $created[0]->purchaseOrder->outlet_id);

        config(['ordering.reject_cooldown_days' => 0]);
        $this->assertGreaterThanOrEqual(1, count(app(AutoOrderGenerator::class)->run()));   // dimatikan → Outlet A dipesan lagi
    }

    // ---- konteks & tampilan ----

    public function test_context_shows_stock_min_par_and_values(): void
    {
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'min_qty' => 100, 'par_qty' => 500]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 40]);
        $po = $this->po();

        $ctx = PurchaseOrderContext::for($po);
        $milk = collect($ctx['items'])->firstWhere('name', 'Susu');
        $cup = collect($ctx['items'])->firstWhere('name', 'Cup');

        $this->assertSame(40.0, $milk['stock']);
        $this->assertSame(100.0, $milk['min']);
        $this->assertSame(500.0, $milk['par']);
        $this->assertSame(1000.0, $milk['value']);                            // 100 × Rp10
        $this->assertNull($cup['min']);
        $this->assertSame(0.0, $cup['stock']);
        $this->assertSame(11000.0, $ctx['total']);                            // 100×10 + 20×500

        $html = view('filament.po.review', ['po' => $po, 'ctx' => $ctx])->render();
        $this->assertStringContainsString('Stok sekarang', $html);
        $this->assertStringContainsString('Rp11.000', $html);
    }

    public function test_orders_table_actions_filters_and_priority(): void
    {
        $old = $this->po();
        $done = $this->po(null, 'disetujui_spv');
        $new = $this->po();
        $foreign = $this->po($this->otherOutlet);
        $this->actingAs($this->regional);

        Livewire::test(ListPurchaseOrders::class)
            ->assertCanSeeTableRecords([$old, $new, $done], inOrder: false)
            ->assertCanNotSeeTableRecords([$foreign])
            ->filterTable('perlu_tindakan', true)
            ->assertCanSeeTableRecords([$old, $new])
            ->assertCanNotSeeTableRecords([$done]);

        // urutan: yang menunggu (terlama dulu) di atas yang sudah diproses
        $ordered = Livewire::test(ListPurchaseOrders::class)->instance()->getTableRecords()->pluck('id')->all();
        $this->assertSame([$old->id, $new->id, $done->id], array_slice($ordered, 0, 3));

        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('reject')->table($old), ['note' => ''])
            ->assertHasActionErrors(['note']);
        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('reject')->table($old), ['note' => 'Stok cukup'])
            ->assertHasNoActionErrors();
        $this->assertSame('ditolak_spv', $old->fresh()->status);

        $items = $new->items;
        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('approve')->table($new), ['items' => [['id' => $items[0]->id, 'qty_disetujui' => 50], ['id' => $items[1]->id, 'qty_disetujui' => 20]], 'note' => ''])
            ->assertNotified();                                               // ditolak service: ubah jumlah tanpa alasan
        $this->assertSame('menunggu_approval_spv', $new->fresh()->status);

        Livewire::test(ListPurchaseOrders::class)
            ->callAction(TestAction::make('approve')->table($new), ['items' => [['id' => $items[0]->id, 'qty_disetujui' => 50], ['id' => $items[1]->id, 'qty_disetujui' => 20]], 'note' => 'Kapasitas gudang'])
            ->assertHasNoActionErrors();
        $this->assertSame('disetujui_spv', $new->fresh()->status);
        $this->assertTrue(PurchaseOrderResource::shouldRegisterNavigation());
        $this->assertNull(PurchaseOrderResource::getNavigationBadge());
    }

    public function test_return_reject_action_requires_a_reason_and_filters_work(): void
    {
        $pending = ReturnRequest::create(['requested_by' => $this->regional->id, 'outlet_id' => $this->outlet->id, 'type' => 'barang_rusak', 'status' => 'diajukan']);
        $done = ReturnRequest::create(['requested_by' => $this->regional->id, 'outlet_id' => $this->outlet->id, 'type' => 'barang_rusak', 'status' => 'selesai']);
        $this->actingAs($this->regional);

        Livewire::test(ListReturnRequests::class)
            ->filterTable('perlu_tindakan', true)
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$done]);

        Livewire::test(ListReturnRequests::class)
            ->callAction(TestAction::make('rejectByRegional')->table($pending), ['note' => ''])
            ->assertHasActionErrors(['note']);
        Livewire::test(ListReturnRequests::class)
            ->callAction(TestAction::make('rejectByRegional')->table($pending), ['note' => 'Foto kurang jelas'])
            ->assertHasNoActionErrors();

        $this->assertSame('ditolak', $pending->fresh()->status);
        $this->assertSame('Foto kurang jelas', $pending->fresh()->decision_note);
    }

    // ---- dasbor & laporan ----

    public function test_dashboard_cards_link_work_list_and_info_counts(): void
    {
        $this->po();
        ReturnRequest::create(['requested_by' => $this->regional->id, 'outlet_id' => $this->outlet->id, 'type' => 'kelebihan_stok', 'status' => 'diajukan']);
        $this->actingAs($this->regional);

        $this->assertTrue(RegionWorkListWidget::canView());
        $items = Livewire::test(RegionWorkListWidget::class)->instance()->getItems();
        $this->assertCount(2, $items);
        $this->assertSame(['po', 'retur'], $items->pluck('kind')->sort()->values()->all());

        $cards = Livewire::test(RegionApprovalWidget::class)->instance()->cards();
        $byLabel = collect($cards)->keyBy('label');
        $this->assertSame(1, $byLabel['Order Bahan Menunggu']['value']);
        $this->assertSame(1, $byLabel['Retur Menunggu']['value']);
        $this->assertArrayNotHasKey('Pembatalan Menunggu', $byLabel->all());
        $this->assertArrayHasKey('Setoran Menunggu Diambil', $byLabel->all());
        foreach (['Order Bahan Menunggu', 'Retur Menunggu', 'Penjualan Hari Ini'] as $label) {
            $this->assertNotEmpty($byLabel[$label]['url'] ?? null, "$label harus bisa diklik");
        }

        $this->assertSame('1', PurchaseOrderResource::getNavigationBadge());
    }

    public function test_region_report_summarizes_only_region_outlets(): void
    {
        foreach ([$this->outlet, $this->otherOutlet] as $o) {
            $shift = Shift::create(['outlet_id' => $o->id, 'kasir_id' => $this->regional->id, 'modal_awal' => 300000, 'opened_at' => now(), 'status' => 'berjalan']);
            Order::unguard();
            Order::create(['kasir_id' => $this->regional->id, 'shift_id' => $shift->id, 'outlet_id' => $o->id, 'queue_no' => 1, 'invoice_no' => 'INV-'.uniqid(), 'total' => 25000, 'status' => 'diambil', 'payment_method' => 'tunai']);
            Order::reguard();
        }
        StockThreshold::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'min_qty' => 100, 'par_qty' => 500]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $this->milk->id, 'current_stock' => 5]);
        $this->po();
        $this->po($this->otherOutlet);

        $report = app(RegionReportService::class)->build(now()->startOfDay(), now()->endOfDay(), $this->regional->regionOutletIds());

        $this->assertCount(1, $report['rows']);
        $row = $report['rows'][0];
        $this->assertSame('Outlet A', $row['outlet']);
        $this->assertSame(25000.0, $row['sales']);
        $this->assertSame(1, $row['transactions']);
        $this->assertSame(1, $row['criticalStock']);
        $this->assertSame(1, $row['poWaiting']);

        $this->actingAs($this->regional);
        $this->assertTrue(LaporanRegion::canAccess());
        Livewire::test(LaporanRegion::class)->assertSuccessful()->assertSee('Outlet A')->assertDontSee('Outlet Lain');
    }
}
