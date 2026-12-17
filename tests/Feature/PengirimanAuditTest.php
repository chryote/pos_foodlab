<?php

namespace Tests\Feature;

use App\Filament\Pages\LaporanPengiriman;
use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Filament\Resources\Shipments\Pages\ViewShipment;
use App\Filament\Widgets\ShippingQueueWidget;
use App\Filament\Widgets\ShippingWorkListWidget;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Dsh\ShippingReportService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\ShipmentService;
use App\Support\Documents;
use App\Support\QcChecklist;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Audit SPV Pengiriman 2026-10-04: mulai kirim banyak paket + ekspedisi/resi, Tolak Paket (kembali ke Packing),
 * Lapor Kendala, konfirmasi tiba dengan bukti, surat jalan, laporan, dasbor, dan akses.
 */
class PengirimanAuditTest extends TestCase
{
    use RefreshDatabase;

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
        $holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Outlet A', 'address' => 'Jl. Contoh 1']);
        $this->spv = $this->user('spv_produksi', $produksi);
        $this->packer = $this->user('spv_packing', $packing);
        $this->shipper = $this->user('spv_pengiriman', $pengiriman);
        $this->admin = $this->user('admin_pusat', $holding);
        $this->milk = Ingredient::create(['code' => 'RM-DAI-001', 'name' => 'Susu', 'unit' => 'ml', 'track_expiry' => true, 'shelf_life_days' => 30, 'transfer_price' => 10]);
    }

    private function user(string $role, Company $company): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function provision(User $user): string
    {
        $companyId = DB::table('user_company_roles')->where('user_id', $user->id)->value('company_id');
        $token = 'tok-'.$companyId;
        DeviceProvisioning::firstOrCreate(['device_token' => $token], ['company_id' => $companyId, 'provisioned_by' => $user->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        return $token;
    }

    /** Paket lolos QC (qc_lolos) dengan jumlah kardus. */
    private function ready(int $boxes = 2): PackingOrder
    {
        $po = PurchaseOrder::create(['outlet_id' => $this->outlet->id, 'po_no' => 'PO-'.uniqid(), 'status' => 'disetujui_spv', 'source' => 'manual', 'approved_at' => now()]);
        $po->items()->create(['ingredient_id' => $this->milk->id, 'qty_diminta' => 100, 'qty_disetujui' => 100, 'unit_price' => 10]);

        $svc = app(ProductionBatchService::class);
        $batch = $svc->finish($svc->start($po->fresh(), $this->spv), [['ingredient_id' => $this->milk->id, 'qty_dihasilkan' => 100, 'expiry_date' => now()->addDays(60)->toDateString()]]);
        $pack = $batch->fresh()->packingOrder;
        $packing = app(PackingOrderService::class);
        $packing->pack($pack, [['ingredient_id' => $this->milk->id, 'qty_dikemas' => 100]], $this->packer);

        return $packing->qc($pack->fresh(), $this->packer, true, null, null, ['qc/a.jpg'], QcChecklist::allChecked(), 'Mudah pecah', $boxes);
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

    // ---- Mulai Pengiriman (banyak paket, ekspedisi, resi, kardus) ----

    public function test_dispatching_several_packages_at_once_records_vendor_resi_and_boxes(): void
    {
        $a = $this->ready(2);
        $b = $this->ready(5);
        $c = $this->ready(1);
        app(ShipmentService::class)->dispatch($c, $this->shipper, 'JNE');          // sudah diambil lebih dulu

        $result = app(ShipmentService::class)->dispatchMany([$a->id, $b->id, $c->id, $a->id], $this->shipper, '  Lalamove ', 'B 1234 XY');

        $this->assertCount(2, $result['shipments']);                                // duplikat id diabaikan, yang sudah diambil gagal sendiri
        $this->assertArrayHasKey($c->id, $result['failed']);
        $shipA = $a->fresh()->shipment;
        $this->assertSame('Lalamove', $shipA->vendor_logistik);
        $this->assertSame('B 1234 XY', $shipA->tracking_no);
        $this->assertSame(2, $shipA->boxes_picked);
        $this->assertSame(5, $b->fresh()->shipment->boxes_picked);
        $this->assertSame('dikirim', $a->productionBatch->purchaseOrder->fresh()->status);
    }

    // ---- Tolak Paket ----

    public function test_rejecting_a_package_returns_it_to_packing_qc_with_history(): void
    {
        $pack = $this->ready(3);
        $svc = app(ShipmentService::class);

        $this->expectFailure(fn () => $svc->reject($pack, $this->shipper, 'ngawur'), 'Alasan penolakan');
        $this->expectFailure(fn () => $svc->reject($pack, $this->shipper, 'lainnya', '  '), 'Catatan wajib');

        $svc->reject($pack->fresh(), $this->shipper, 'kardus_tidak_sesuai', 'Tertulis 3, fisik 2');

        $fresh = $pack->fresh();
        $this->assertSame('dikemas', $fresh->status);                              // kembali ke antrean QC Packing
        $this->assertSame('diproses_produksi', $fresh->productionBatch->purchaseOrder->status);
        $this->assertNull($fresh->shipment);
        $this->assertSame('ditolak_pengiriman', $fresh->qc_history[0]['reason']);
        $this->assertStringContainsString('Tertulis 3, fisik 2', (string) $fresh->qc_history[0]['note']);
        $this->assertSame($this->shipper->id, $fresh->qc_history[0]['by']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'shipment.rejected']);

        // sudah diambil → tidak bisa ditolak
        $other = $this->ready();
        $svc->dispatch($other, $this->shipper, 'JNE');
        $this->expectFailure(fn () => $svc->reject($other->fresh(), $this->shipper, 'label_salah'), 'tidak lagi berstatus lolos QC');
    }

    // ---- Lapor Kendala ----

    public function test_incident_reports_are_validated_and_append_only(): void
    {
        $shipment = app(ShipmentService::class)->dispatch($this->ready(), $this->shipper, 'JNE');
        $svc = app(ShipmentService::class);

        $this->expectFailure(fn () => $svc->reportIncident($shipment, $this->shipper, 'aneh', 'x'), 'Jenis kendala');
        $this->expectFailure(fn () => $svc->reportIncident($shipment, $this->shipper, 'ditunda', '  '), 'Keterangan');
        $this->expectFailure(fn () => $svc->reportIncident($shipment, $this->shipper, 'rusak', 'Penyok'), 'Foto bukti wajib');
        $this->expectFailure(fn () => $svc->reportIncident($shipment, $this->shipper, 'rusak', 'Penyok', ['shipments/1.jpg', 'shipments/2.jpg', 'shipments/3.jpg', 'shipments/4.jpg']), 'maksimal');

        $svc->reportIncident($shipment, $this->shipper, 'ditunda', 'Macet banjir');
        $svc->reportIncident($shipment, $this->shipper, 'rusak', 'Kardus penyok', ['shipments/a.jpg']);

        $this->assertCount(2, $shipment->incidents);
        $this->assertDatabaseHas('activity_logs', ['action' => 'shipment.incident']);

        // setelah invoice penerimaan ada, kendala dilaporkan lewat Pusat
        DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'shipment_id' => $shipment->id, 'invoice_no' => 'SJ-1', 'tanggal' => today(), 'status' => 'menunggu_approval']);
        $shipment->update(['status' => 'terkirim']);
        $this->expectFailure(fn () => $svc->reportIncident($shipment->fresh(), $this->shipper, 'hilang', 'x'), 'sudah punya invoice');
    }

    public function test_incidents_and_delivery_proof_show_in_the_admin_evidence(): void
    {
        $svc = app(ShipmentService::class);
        $shipment = $svc->dispatch($this->ready(), $this->shipper, 'JNE', 'RESI-9');
        $svc->reportIncident($shipment, $this->shipper, 'ditunda', 'Macet banjir');
        $svc->markDelivered($shipment->fresh(), $this->shipper, 'Diterima Bu Sari', ['shipments/tiba.jpg']);
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outlet->id, 'shipment_id' => $shipment->id, 'invoice_no' => 'SJ-2', 'tanggal' => today(), 'status' => 'menunggu_approval']);

        $html = view('filament.partials.packing-evidence', ['invoice' => $invoice->fresh()])->render();
        $this->assertStringContainsString('Kendala pengiriman dilaporkan', $html);
        $this->assertStringContainsString('Macet banjir', $html);
        $this->assertStringContainsString('Diterima Bu Sari', $html);
        $this->assertStringContainsString('RESI-9', $html);
        $this->assertStringContainsString('Kardus diambil kurir', $html);
    }

    // ---- Konfirmasi tiba ----

    public function test_marking_delivered_records_who_when_note_and_source(): void
    {
        $shipment = app(ShipmentService::class)->dispatch($this->ready(), $this->shipper, 'JNE');
        $delivered = app(ShipmentService::class)->markDelivered($shipment, $this->shipper, ' Diterima satpam ', ['shipments/t.jpg']);

        $this->assertSame('terkirim', $delivered->status);
        $this->assertSame($this->shipper->id, $delivered->delivered_by);
        $this->assertSame('spv_pengiriman', $delivered->delivered_source);
        $this->assertSame('Diterima satpam', $delivered->delivered_note);
        $this->assertSame(['shipments/t.jpg'], $delivered->delivered_photo_paths);
        $this->assertSame('tiba', $delivered->packingOrder->productionBatch->purchaseOrder->fresh()->status);

        $this->expectFailure(fn () => app(ShipmentService::class)->markDelivered($delivered->fresh()), 'bukan sedang dalam perjalanan');
    }

    // ---- Tampilan: aksi, filter, surat jalan, laporan, dasbor, akses ----

    public function test_list_actions_start_many_reject_and_filters_work_for_spv_pengiriman(): void
    {
        $a = $this->ready(2);
        $b = $this->ready(4);
        $c = $this->ready(1);
        $this->actingAs($this->shipper);

        Livewire::test(ListShipments::class)
            ->callAction('start', ['packages' => [$a->id, $b->id], 'vendor' => 'JNE Trucking', 'tracking_no' => 'R-1', 'boxes_checked' => true])
            ->assertHasNoActionErrors();
        $this->assertSame('handover_pengiriman', $a->fresh()->status);
        $this->assertSame('JNE Trucking', $b->fresh()->shipment->vendor_logistik);

        Livewire::test(ListShipments::class)
            ->callAction('start', ['packages' => [$c->id], 'vendor' => '__lainnya', 'vendor_other' => 'Ekspedisi Baru', 'boxes_checked' => true]);
        $this->assertSame('Ekspedisi Baru', $c->fresh()->shipment->vendor_logistik);

        Livewire::test(ListShipments::class)
            ->callAction('start', ['packages' => [], 'vendor' => 'JNE Trucking', 'boxes_checked' => true])
            ->assertHasActionErrors(['packages']);
        Livewire::test(ListShipments::class)
            ->callAction('start', ['packages' => [$a->id], 'vendor' => 'JNE Trucking', 'boxes_checked' => false])
            ->assertHasActionErrors(['boxes_checked']);

        $d = $this->ready(3);
        Livewire::test(ListShipments::class)
            ->callAction('rejectPackage', ['package' => $d->id, 'reason' => 'label_salah'])
            ->assertHasNoActionErrors();
        $this->assertSame('dikemas', $d->fresh()->status);

        $late = $a->fresh()->shipment;
        $late->update(['shipped_at' => now()->subHours(60)]);
        app(ShipmentService::class)->reportIncident($b->fresh()->shipment, $this->shipper, 'ditunda', 'Macet');

        Livewire::test(ListShipments::class)
            ->assertCanSeeTableRecords(Shipment::all())
            ->filterTable('terlambat', true)->assertCanSeeTableRecords([$late])->assertCanNotSeeTableRecords([$b->fresh()->shipment])
            ->resetTableFilters()
            ->filterTable('ada_kendala', true)->assertCanSeeTableRecords([$b->fresh()->shipment])->assertCanNotSeeTableRecords([$late]);

        $this->assertTrue($late->fresh()->isLate());
    }

    public function test_view_page_has_the_same_actions_and_deliver_records_the_proof(): void
    {
        $shipment = app(ShipmentService::class)->dispatch($this->ready(), $this->shipper, 'JNE');
        $this->actingAs($this->shipper);

        Livewire::test(ViewShipment::class, ['record' => $shipment->getRouteKey()])
            ->assertActionVisible('deliver')
            ->assertActionVisible('incident')
            ->callAction('incident', ['type' => 'ditunda', 'note' => 'Macet'])
            ->assertHasNoActionErrors()
            ->callAction('deliver', ['note' => 'Diterima kasir'])
            ->assertHasNoActionErrors();

        $shipment->refresh();
        $this->assertSame('terkirim', $shipment->status);
        $this->assertSame('Diterima kasir', $shipment->delivered_note);
        $this->assertCount(1, $shipment->incidents);
    }

    public function test_delivery_note_prints_for_spv_pengiriman_only_and_lists_the_package(): void
    {
        $shipment = app(ShipmentService::class)->dispatch($this->ready(4), $this->shipper, 'JNE', 'RESI-7');
        $tokenShip = $this->provision($this->shipper);

        $res = $this->actingAs($this->shipper)->get(Documents::printUrl('delivery_note', $shipment, ['device_token' => $tokenShip]));
        $res->assertOk();
        $this->assertStringStartsWith('inline;', (string) $res->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $res->streamedContent());

        $html = view('pdf.delivery-note', ['shipment' => $shipment->fresh(), 'qr' => 'data:image/png;base64,AA=='])->render();
        $this->assertStringContainsString('RESI-7', $html);
        $this->assertStringContainsString('Susu', $html);
        $this->assertStringContainsString('Mudah pecah', $html);
        $this->assertStringContainsString('Diterima outlet', $html);

        $tokenPack = $this->provision($this->packer);
        $this->flushSession();
        $this->actingAs($this->packer)->get(Documents::printUrl('delivery_note', $shipment, ['device_token' => $tokenPack]))->assertForbidden();
    }

    public function test_shipping_report_and_its_access(): void
    {
        $svc = app(ShipmentService::class);
        $fast = $svc->dispatch($this->ready(), $this->shipper, 'JNE');
        $svc->markDelivered($fast->fresh(), $this->shipper);
        $slow = $svc->dispatch($this->ready(), $this->shipper, 'JNE');
        $slow->update(['shipped_at' => now()->subHours(72)]);
        $svc->reportIncident($slow, $this->shipper, 'ditunda', 'Macet');
        $svc->reject($this->ready(), $this->shipper, 'label_salah');
        $viaOutlet = $svc->dispatch($this->ready(), $this->shipper, 'Lalamove');
        $svc->markDelivered($viaOutlet->fresh(), $this->shipper, null, [], 'outlet');

        $report = app(ShippingReportService::class)->build(now()->subDays(7)->startOfDay(), now()->endOfDay());
        $k = $report['kpi'];

        $this->assertSame(3, $k['dikirim']);
        $this->assertSame(2, $k['tiba']);
        $this->assertSame(1, $k['terlambat']);                                     // yang masih di jalan > 48 jam
        $this->assertSame(1, $k['kendala']);
        $this->assertSame(1, $k['ditolak']);
        $this->assertSame(1, $k['tibaOlehOutlet']);
        $this->assertSame(1, $k['tibaOlehSpv']);
        $this->assertSame(1, $k['lewatBatasSekarang']);
        $this->assertSame('JNE', $report['perVendor'][0]['vendor']);
        $this->assertSame(2, $report['perVendor'][0]['count']);

        $this->actingAs($this->shipper);
        $this->assertTrue(LaporanPengiriman::canAccess());
        $this->actingAs($this->admin);
        $this->assertTrue(LaporanPengiriman::canAccess());
        $this->actingAs($this->packer);
        $this->assertFalse(LaporanPengiriman::canAccess());
        $this->actingAs($this->shipper);
        Livewire::test(LaporanPengiriman::class)->assertSuccessful();
    }

    public function test_dashboard_cards_link_and_work_list_orders_late_first(): void
    {
        $svc = app(ShipmentService::class);
        $ready = $this->ready();
        $road = $svc->dispatch($this->ready(), $this->shipper, 'JNE');
        $late = $svc->dispatch($this->ready(), $this->shipper, 'JNE');
        $late->update(['shipped_at' => now()->subHours(60)]);

        $this->actingAs($this->shipper);
        $this->assertTrue(ShippingWorkListWidget::canView());
        $this->assertTrue(ShippingQueueWidget::canView());

        $items = Livewire::test(ShippingWorkListWidget::class)->instance()->getItems();
        $this->assertCount(3, $items);
        $this->assertTrue($items->first()['late']);
        $this->assertSame('jalan', $items->first()['kind']);
        $this->assertSame(1, $items->where('kind', 'siap')->count());

        $cards = Livewire::test(ShippingQueueWidget::class)->instance()->cards();
        foreach ($cards as $card) {
            $this->assertNotEmpty($card['url'] ?? null, $card['label'].' harus bisa diklik');
        }

        $this->actingAs($this->packer);
        $this->assertFalse(ShippingWorkListWidget::canView());
    }
}
