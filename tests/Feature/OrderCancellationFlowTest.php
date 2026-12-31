<?php

namespace Tests\Feature;

use App\Filament\Resources\CancellationRequests\CancellationRequestResource;
use App\Filament\Resources\CancellationRequests\Pages\ListCancellationRequests;
use App\Filament\Widgets\AdminWorkListWidget;
use App\Models\CancellationRequest;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\DeviceProvisioning;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Dsh\TaskInboxService;
use App\Services\Pos\CouponService;
use App\Services\Pos\OrderCancellationService;
use App\Services\Pos\SpvPanelData;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class OrderCancellationFlowTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $manager;

    private User $owner;

    private User $spv;

    private User $kasir;

    private Shift $shift;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);

        $this->admin = $this->companyUser('admin', 'admin_pusat', $this->holding);
        $this->manager = $this->companyUser('manajer', 'manajer_holding', $this->holding);
        $this->owner = $this->companyUser('owner', 'owner', $this->holding);
        $this->spv = $this->companyUser('spv1', 'spv_regional', $this->penjualan);
        UserOutletRole::create(['user_id' => $this->spv->id, 'outlet_id' => $this->outlet->id, 'role' => 'spv_regional', 'is_active' => true]);

        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => 'tok', 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 300000, 'opened_at' => now(), 'status' => 'berjalan']);
    }

    private function companyUser(string $username, string $role, Company $company): User
    {
        $user = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function makeOrder(string $status = 'diproses'): Order
    {
        $this->seq++;

        return Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $this->shift->id,
            'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-TEST-'.$this->seq,
            'queue_no' => $this->seq,
            'total' => 25000,
            'payment_method' => 'tunai',
            'status' => $status,
            'created_at' => now(),
        ]);
    }

    public function test_spv_cancellation_approval_is_deprecated_and_removed_from_spv_panel(): void
    {
        $order = $this->makeOrder('diproses');
        $cr = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $this->kasir->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);

        $panel = app(SpvPanelData::class)->build($this->outlet);
        $this->assertArrayNotHasKey('pendingCancellations', $panel);

        $this->actingAs($this->spv)
            ->withSession(['pos_outlet_id' => $this->outlet->id, 'spv_session' => ['user_id' => $this->spv->id, 'active' => true]])
            ->post("/pos/antrian/cancellation-requests/{$cr->id}/approve")
            ->assertNotFound();

        $this->actingAs($this->spv)
            ->withSession(['pos_outlet_id' => $this->outlet->id, 'spv_session' => ['user_id' => $this->spv->id, 'active' => true]])
            ->post("/pos/antrian/cancellation-requests/{$cr->id}/reject")
            ->assertNotFound();

        $this->assertSame('menunggu', $cr->fresh()->status);
        $this->assertSame('diproses', $order->fresh()->status);
    }

    public function test_cashier_can_request_cancellation_only_for_active_orders_and_cannot_advance_pending_order(): void
    {
        $active = $this->makeOrder('diproses');
        $ready = $this->makeOrder('siap');
        $done = $this->makeOrder('diambil');
        $cancelled = $this->makeOrder('dibatalkan');

        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$active->id}/cancel?device_token=tok", ['note' => 'Salah input menu'])
            ->assertSessionHas('success');

        $cr = CancellationRequest::where('order_id', $active->id)->firstOrFail();
        $this->assertSame('menunggu', $cr->status);
        $this->assertSame('Salah input menu', $cr->note);
        $this->assertDatabaseHas('activity_logs', ['action' => 'pos.cancellation_requested', 'subject_id' => $cr->id]);

        // Duplicate pending request is rejected.
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$active->id}/cancel?device_token=tok")
            ->assertSessionHasErrors('cancel');

        // Active order with pending cancellation cannot be moved to siap.
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$active->id}/siap?device_token=tok")
            ->assertSessionHasErrors('cancel');
        $this->assertSame('diproses', $active->fresh()->status);

        // Siap order can be requested.
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$ready->id}/cancel?device_token=tok")
            ->assertSessionHas('success');

        // Completed / already cancelled orders cannot be requested.
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$done->id}/cancel?device_token=tok")
            ->assertSessionHasErrors('cancel');
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$cancelled->id}/cancel?device_token=tok")
            ->assertSessionHasErrors('cancel');
    }

    public function test_resource_is_under_sistem_and_scoped_to_management_with_read_only_for_manager_and_owner(): void
    {
        $this->assertSame('Sistem', CancellationRequestResource::getNavigationGroup());

        foreach ([$this->admin, $this->manager, $this->owner] as $user) {
            $this->actingAs($user);
            $this->assertTrue(CancellationRequestResource::shouldRegisterNavigation(), $user->username);
            $this->assertTrue(CancellationRequestResource::canViewAny(), $user->username);
            $this->assertFalse(CancellationRequestResource::canCreate(), $user->username);
        }

        $this->actingAs($this->spv);
        $this->assertFalse(CancellationRequestResource::shouldRegisterNavigation());
        $this->assertFalse(CancellationRequestResource::canViewAny());

        $order = $this->makeOrder('diproses');
        $cr = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $this->kasir->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);

        $this->actingAs($this->manager);
        Livewire::test(ListCancellationRequests::class)
            ->assertCanSeeTableRecords([$cr])
            ->assertActionVisible('cancelOrder')
            ->assertTableActionVisible('approve', $cr)
            ->assertTableActionVisible('reject', $cr);

        foreach ([$this->owner] as $readOnlyUser) {
            $this->actingAs($readOnlyUser);
            Livewire::test(ListCancellationRequests::class)
                ->assertCanSeeTableRecords([$cr])
                ->assertActionHidden('cancelOrder')
                ->assertTableActionHidden('approve', $cr)
                ->assertTableActionHidden('reject', $cr);
        }
    }

    public function test_admin_can_approve_and_reject_cancellation_requests_with_mandatory_reason_and_cashier_sees_decision(): void
    {
        $o1 = $this->makeOrder('diproses');
        $o2 = $this->makeOrder('siap');

        $cr1 = CancellationRequest::create([
            'order_id' => $o1->id,
            'requested_by' => $this->kasir->id,
            'note' => 'Pelanggan ganti pesanan',
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);
        $cr2 = CancellationRequest::create([
            'order_id' => $o2->id,
            'requested_by' => $this->kasir->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);

        $this->actingAs($this->admin);
        $this->assertSame('2', CancellationRequestResource::getNavigationBadge());

        // Task inbox & admin work list reflect pending cancellations.
        $inbox = app(TaskInboxService::class)->forUser($this->admin);
        $this->assertContains('cancellation_approval', array_column($inbox['tasks'], 'key'));
        $workItems = Livewire::test(AdminWorkListWidget::class)->instance()->getItems()->keyBy('key');
        $this->assertTrue($workItems->has('cancellation_approval'));

        // Reason is mandatory for both approve and reject.
        Livewire::test(ListCancellationRequests::class)
            ->callAction(TestAction::make('approve')->table($cr1), ['decision_note' => ''])
            ->assertHasActionErrors(['decision_note']);
        $this->assertSame('menunggu', $cr1->fresh()->status);

        Livewire::test(ListCancellationRequests::class)
            ->callAction(TestAction::make('reject')->table($cr2), ['decision_note' => ''])
            ->assertHasActionErrors(['decision_note']);
        $this->assertSame('menunggu', $cr2->fresh()->status);

        // Approve cr1.
        Livewire::test(ListCancellationRequests::class)
            ->callAction(TestAction::make('approve')->table($cr1), ['decision_note' => 'Disetujui sesuai konfirmasi kasir'])
            ->assertHasNoActionErrors();

        $cr1->refresh();
        $this->assertSame('disetujui', $cr1->status);
        $this->assertSame($this->admin->id, $cr1->approved_by);
        $this->assertSame('Disetujui sesuai konfirmasi kasir', $cr1->decision_note);
        $this->assertNotNull($cr1->resolved_at);
        $this->assertSame('dibatalkan', $o1->fresh()->status);
        $this->assertDatabaseHas('activity_logs', ['action' => 'pos.cancellation_approved', 'subject_id' => $cr1->id]);

        // Reject cr2.
        Livewire::test(ListCancellationRequests::class)
            ->callAction(TestAction::make('reject')->table($cr2), ['decision_note' => 'Minuman sudah selesai dibuat'])
            ->assertHasNoActionErrors();

        $cr2->refresh();
        $this->assertSame('ditolak', $cr2->status);
        $this->assertSame($this->admin->id, $cr2->approved_by);
        $this->assertSame('Minuman sudah selesai dibuat', $cr2->decision_note);
        $this->assertSame('siap', $o2->fresh()->status);
        $this->assertDatabaseHas('activity_logs', ['action' => 'pos.cancellation_rejected', 'subject_id' => $cr2->id]);

        $this->assertNull(CancellationRequestResource::getNavigationBadge());

        // Cashier sees both decisions along with admin's decisionNote until acknowledged.
        $page = $this->actingAs($this->kasir)->get('/pos/antrian?device_token=tok');
        $decisions = collect($page->viewData('page')['props']['decisions'])->keyBy('id');
        $this->assertSame('Disetujui sesuai konfirmasi kasir', $decisions[$cr1->id]['decisionNote']);
        $this->assertSame('Minuman sudah selesai dibuat', $decisions[$cr2->id]['decisionNote']);
    }

    public function test_admin_can_cancel_only_active_orders_directly_with_mandatory_reason(): void
    {
        $active = $this->makeOrder('diproses');
        $done = $this->makeOrder('diambil');

        $this->actingAs($this->admin);

        Livewire::test(ListCancellationRequests::class)
            ->callAction('cancelOrder', [
                'order_id' => $active->id,
                'decision_note' => '   ',
            ])
            ->assertHasActionErrors(['decision_note']);

        Livewire::test(ListCancellationRequests::class)
            ->callAction('cancelOrder', [
                'order_id' => $active->id,
                'decision_note' => 'Pesanan ganda dari kasir',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('dibatalkan', $active->fresh()->status);
        $this->assertDatabaseHas('cancellation_requests', [
            'order_id' => $active->id,
            'status' => 'disetujui',
            'approved_by' => $this->admin->id,
            'decision_note' => 'Pesanan ganda dari kasir',
        ]);

        // Service prevents cancelling non-active orders (e.g. diambil).
        $this->expectException(RuntimeException::class);
        app(OrderCancellationService::class)->cancelOrderDirectly($done, $this->admin, 'Tidak boleh');
    }

    public function test_approving_or_cancelling_coupon_order_restores_coupon_usage_quantity(): void
    {
        $couponService = app(CouponService::class);
        $cancellationService = app(OrderCancellationService::class);

        // Kupon kuota 2x: dipakai pada 2 pesanan hingga kuota habis ('terpakai').
        $coupon = Coupon::create([
            'code' => 'REST2222',
            'status' => 'aktif',
            'usage_limit' => 2,
            'used_count' => 0,
            'expires_on' => now()->addDays(10)->toDateString(),
            'created_by' => $this->admin->id,
        ]);

        $order1 = $this->makeOrder('diproses');
        $order1->update(['payment_method' => 'kupon']);
        $couponService->redeem('REST2222', $order1, 1);

        $order2 = $this->makeOrder('siap');
        $order2->update(['payment_method' => 'kupon']);
        $couponService->redeem('REST2222', $order2, 1);

        $coupon->refresh();
        $this->assertSame('terpakai', $coupon->status);
        $this->assertSame(2, $coupon->used_count);

        // Pengajuan pembatalan oleh kasir belum mengembalikan kuota sebelum disetujui admin.
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$order1->id}/cancel?device_token=tok", ['note' => 'Salah menu'])
            ->assertSessionHas('success');
        $cr = CancellationRequest::where('order_id', $order1->id)->firstOrFail();

        $this->assertSame(2, $coupon->fresh()->used_count);
        $this->assertSame('terpakai', $coupon->fresh()->status);

        // Penolakan oleh admin juga tidak mengembalikan kuota kupon.
        $this->actingAs($this->admin);
        Livewire::test(ListCancellationRequests::class)
            ->callAction(TestAction::make('reject')->table($cr), ['decision_note' => 'Pesanan tetap diproses'])
            ->assertHasNoActionErrors();

        $this->assertSame(2, $coupon->fresh()->used_count);
        $this->assertSame('terpakai', $coupon->fresh()->status);

        // Ajukan ulang untuk order1 lalu setujui pembatalannya oleh Admin Pusat -> kuota kembali 1/2 ('aktif').
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$order1->id}/cancel?device_token=tok", ['note' => 'Pembeli batal'])
            ->assertSessionHas('success');
        $crApproved = CancellationRequest::where('order_id', $order1->id)->where('status', 'menunggu')->firstOrFail();

        $this->actingAs($this->admin);
        Livewire::test(ListCancellationRequests::class)
            ->callAction(TestAction::make('approve')->table($crApproved), ['decision_note' => 'Disetujui'])
            ->assertHasNoActionErrors();

        $coupon->refresh();
        $this->assertSame('dibatalkan', $order1->fresh()->status);
        $this->assertSame('aktif', $coupon->status);
        $this->assertSame(1, $coupon->used_count);
        $this->assertSame($order2->id, $coupon->order_id);

        // Pembatalan langsung oleh admin pada order2 mengembalikan sisa kuota menjadi 0/2 ('aktif').
        Livewire::test(ListCancellationRequests::class)
            ->callAction('cancelOrder', [
                'order_id' => $order2->id,
                'decision_note' => 'Dibatalkan langsung oleh admin',
            ])
            ->assertHasNoActionErrors();

        $coupon->refresh();
        $this->assertSame('dibatalkan', $order2->fresh()->status);
        $this->assertSame('aktif', $coupon->status);
        $this->assertSame(0, $coupon->used_count);
        $this->assertNull($coupon->order_id);
        $this->assertNull($coupon->used_outlet_id);
        $this->assertNull($coupon->used_at);

        // Kupon yang sudah dipulihkan bisa dipakai kembali.
        $order3 = $this->makeOrder('diproses');
        $order3->update(['payment_method' => 'kupon']);
        $couponService->redeem('REST2222', $order3, 1);
        $this->assertSame(1, $coupon->fresh()->used_count);

        // Jika kupon sendiri dibatalkan Admin Pusat, pembatalan order tidak mengaktifkannya kembali.
        $couponService->cancel($coupon->fresh(), $this->admin);
        $cancellationService->cancelOrderDirectly($order3, $this->admin, 'Batal setelah kupon dimatikan');
        $this->assertSame('dibatalkan', $coupon->fresh()->status);
        $this->assertSame(0, $coupon->fresh()->used_count);
    }

    public function test_closing_stock_auto_approves_pending_and_subsequent_cancellation_requests_with_admin_notes(): void
    {
        $ingredient = Ingredient::create(['name' => 'Kopi Bubuk', 'unit' => 'gram', 'cost_per_unit' => 100]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $ingredient->id, 'current_stock' => 500]);

        $coupon = Coupon::create([
            'code' => 'AUTO2222',
            'status' => 'aktif',
            'usage_limit' => 1,
            'used_count' => 0,
            'expires_on' => now()->addDays(10)->toDateString(),
            'created_by' => $this->admin->id,
        ]);

        // Pesanan kupon diajukan pembatalan sebelum Closing Stock selesai.
        $pendingOrder = $this->makeOrder('diproses');
        $pendingOrder->update(['payment_method' => 'kupon']);
        app(CouponService::class)->redeem('AUTO2222', $pendingOrder, 1);

        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$pendingOrder->id}/cancel?device_token=tok", ['note' => 'Pelanggan berubah pikiran'])
            ->assertSessionHas('success');
        $pendingCr = CancellationRequest::where('order_id', $pendingOrder->id)->firstOrFail();
        $this->assertSame('menunggu', $pendingCr->status);
        $this->assertSame('terpakai', $coupon->fresh()->status);

        // Karyawan outlet menyelesaikan Closing Stock -> pengajuan menunggu otomatis disetujui & kupon pulih.
        $this->actingAs($this->kasir)
            ->post('/pos/closing-stock?device_token=tok', [
                'items' => [
                    ['ingredient_id' => $ingredient->id, 'stok_real' => 500],
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $pendingCr->refresh();
        $this->assertSame('disetujui', $pendingCr->status);
        $this->assertNull($pendingCr->approved_by);
        $this->assertSame(OrderCancellationService::AUTO_APPROVE_NOTE, $pendingCr->decision_note);
        $this->assertNotNull($pendingCr->resolved_at);
        $this->assertSame('dibatalkan', $pendingOrder->fresh()->status);
        $this->assertSame('aktif', $coupon->fresh()->status);
        $this->assertSame(0, $coupon->fresh()->used_count);

        // Pengajuan baru setelah Closing Stock selesai langsung disetujui otomatis juga.
        $afterOrder = $this->makeOrder('siap');
        $this->actingAs($this->kasir)
            ->post("/pos/antrian/{$afterOrder->id}/cancel?device_token=tok", ['note' => 'Salah buat setelah closing'])
            ->assertSessionHas('success');
        $afterCr = CancellationRequest::where('order_id', $afterOrder->id)->firstOrFail();
        $this->assertSame('disetujui', $afterCr->status);
        $this->assertNull($afterCr->approved_by);
        $this->assertSame(OrderCancellationService::AUTO_APPROVE_NOTE, $afterCr->decision_note);
        $this->assertSame('dibatalkan', $afterOrder->fresh()->status);

        // Dashboard Admin menampilkan catatan otomatis & tidak menghitungnya sebagai menunggu persetujuan.
        $this->actingAs($this->admin);
        $this->assertNull(CancellationRequestResource::getNavigationBadge());
        Livewire::test(ListCancellationRequests::class)
            ->assertCanSeeTableRecords([$pendingCr, $afterCr])
            ->assertSee('Sistem (Otomatis)')
            ->assertSee(OrderCancellationService::AUTO_APPROVE_NOTE);
    }
}
