<?php

namespace Tests\Feature;

use App\Filament\Pages\BahanMentah;
use App\Filament\Pages\LaporanKeuangan;
use App\Filament\Pages\LaporanRegion;
use App\Filament\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Resources\CashHandovers\Pages\ListCashHandovers;
use App\Filament\Resources\CashHandovers\Pages\ViewCashHandover;
use App\Filament\Resources\Coupons\CouponResource;
use App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Ingredients\IngredientResource;
use App\Filament\Resources\PayrollPeriods\Pages\ListPayrollPeriods;
use App\Filament\Resources\ReceivingClaims\ReceivingClaimResource;
use App\Filament\Widgets\AdminWorkListWidget;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\Feedback;
use App\Models\Outlet;
use App\Models\PayrollPeriod;
use App\Models\ReceivingClaim;
use App\Models\Shift;
use App\Models\User;
use App\Services\Kas\CashHandoverService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Audit Admin Pusat 2026-10-04: konfirmasi setoran dengan jumlah diterima/selisih/bukti, daftar kerja di dasbor,
 * antrean prioritas, penataan menu, dan Laporan Region untuk manajemen.
 */
class AdminPusatAuditTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $admin;

    private User $manager;

    private User $spvA;

    private User $spvB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outletA = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru', 'address' => 'A']);
        $this->outletB = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Caturtunggal', 'address' => 'B']);

        $this->admin = $this->user('admin', 'admin_pusat');
        $this->manager = $this->user('manajer', 'manajer_holding');
        $this->spvA = $this->user('spv_a', 'spv_regional', $this->penjualan);
        $this->spvB = $this->user('spv_b', 'spv_regional', $this->penjualan);
        $this->outletRole($this->spvA, $this->outletA);
        $this->outletRole($this->spvB, $this->outletB);
    }

    private function user(string $username, string $role, ?Company $company = null): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => ($company ?? $this->holding)->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function outletRole(User $u, Outlet $o): void
    {
        DB::table('user_outlet_roles')->insert(['user_id' => $u->id, 'outlet_id' => $o->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function handover(string $status = 'disetor', float $total = 2000000, ?Outlet $outlet = null, ?\DateTimeInterface $depositedAt = null): CashHandover
    {
        return CashHandover::create([
            'outlet_id' => ($outlet ?? $this->outletA)->id, 'spv_id' => $this->spvA->id, 'total_kas_fisik' => $total, 'status' => $status,
            'taken_at' => now()->subDays(2), 'deposited_at' => $status === 'diambil' ? null : ($depositedAt ?? now()->subDay()),
        ]);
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

    // ---- Setoran Kas ----

    public function test_confirming_a_deposit_records_received_amount_variance_and_requires_a_note_when_it_differs(): void
    {
        $svc = app(CashHandoverService::class);
        $h = $this->handover();

        $this->expectFailure(fn () => $svc->confirmLunas($h, $this->admin, 1900000), 'catatan alasan wajib');
        $this->expectFailure(fn () => $svc->confirmLunas($h, $this->admin, 1900000, '   '), 'catatan alasan wajib');
        $this->expectFailure(fn () => $svc->confirmLunas($h, $this->admin, -5, 'x'), 'negatif');
        $this->assertSame('disetor', $h->fresh()->status);

        $done = $svc->confirmLunas($h, $this->admin, 1900000, '  Uang kurang saat dihitung bank  ', 'setoran/bukti.jpg');
        $this->assertSame('lunas', $done->status);
        $this->assertSame(1900000.0, (float) $done->received_amount);
        $this->assertSame(-100000.0, $done->variance());
        $this->assertSame('Uang kurang saat dihitung bank', $done->variance_note);
        $this->assertSame('setoran/bukti.jpg', $done->proof_path);
        $this->assertDatabaseHas('activity_logs', ['action' => 'cash.confirmed']);

        $this->expectFailure(fn () => $svc->confirmLunas($done->fresh(), $this->admin), 'belum di tahap "disetor"');
    }

    public function test_confirming_without_amounts_defaults_to_the_taken_amount_with_no_variance(): void
    {
        $done = app(CashHandoverService::class)->confirmLunas($this->handover('disetor', 1500000), $this->admin);

        $this->assertSame(1500000.0, (float) $done->received_amount);
        $this->assertSame(0.0, $done->variance());
        $this->assertNull($done->variance_note);
    }

    public function test_cash_table_action_enforces_the_note_and_orders_pending_deposits_first(): void
    {
        $old = $this->handover('disetor', 1000000, null, now()->subDays(3));
        $new = $this->handover('disetor', 2000000, null, now()->subDay());
        $taken = $this->handover('diambil');
        $done = $this->handover('lunas');
        $done->update(['confirmed_by' => $this->admin->id, 'confirmed_at' => now(), 'received_amount' => 2000000]);
        $this->actingAs($this->admin);

        $ordered = Livewire::test(ListCashHandovers::class)->instance()->getTableRecords()->pluck('id')->all();
        $this->assertSame([$old->id, $new->id, $taken->id, $done->id], $ordered);

        Livewire::test(ListCashHandovers::class)
            ->filterTable('perlu_tindakan', true)
            ->assertCanSeeTableRecords([$old, $new])
            ->assertCanNotSeeTableRecords([$taken, $done]);

        Livewire::test(ListCashHandovers::class)
            ->callAction(TestAction::make('confirmLunas')->table($old), ['received' => 900000, 'note' => ''])
            ->assertHasActionErrors(['note']);
        $this->assertSame('disetor', $old->fresh()->status);

        Livewire::test(ListCashHandovers::class)
            ->callAction(TestAction::make('confirmLunas')->table($old), ['received' => 900000, 'note' => 'Kurang 100 ribu'])
            ->assertHasNoActionErrors();
        $this->assertSame('lunas', $old->fresh()->status);
        $this->assertSame(-100000.0, $old->fresh()->variance());

        Livewire::test(ListCashHandovers::class)
            ->callAction(TestAction::make('confirmLunas')->table($new), ['received' => 2000000])
            ->assertHasNoActionErrors();
        $this->assertSame('lunas', $new->fresh()->status);
    }

    public function test_deposit_detail_shows_variance_note_and_the_shift_breakdown(): void
    {
        $h = $this->handover('disetor', 2331000);
        $shift = Shift::create(['outlet_id' => $this->outletA->id, 'kasir_id' => $this->spvA->id, 'modal_awal' => 300000, 'opened_at' => now()->subDays(3), 'closed_at' => now()->subDays(2), 'kas_fisik' => 2631000, 'selisih' => 0, 'status' => 'ditutup']);
        $h->shifts()->attach($shift->id);
        app(CashHandoverService::class)->confirmLunas($h, $this->admin, 2300000, 'Selisih dihitung bank');
        $this->actingAs($this->admin);

        Livewire::test(ViewCashHandover::class, ['record' => $h->getRouteKey()])
            ->assertSee('Rincian shift yang diambil')
            ->assertSee('Rp2.631.000')            // kas fisik shift
            ->assertSee('Rp2.331.000')            // setoran = fisik - modal
            ->assertSee('Selisih dihitung bank')
            ->assertSee('(kurang)');
    }

    // ---- Dasbor & menu ----

    public function test_admin_dashboard_work_list_shows_pending_work_most_overdue_first_with_filtered_links(): void
    {
        $this->handover('disetor', 1000000, null, now()->subDays(5));
        DeliveryInvoice::create(['outlet_id' => $this->outletA->id, 'invoice_no' => 'SJ-1', 'tanggal' => now()->toDateString(), 'status' => 'menunggu_approval']);
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outletA->id, 'invoice_no' => 'SJ-2', 'tanggal' => now()->toDateString(), 'status' => 'disetujui']);
        ReceivingClaim::create(['delivery_invoice_id' => $invoice->id, 'responsible' => 'packing', 'amount' => 50000, 'status' => 'ditagihkan', 'created_by' => $this->admin->id]);
        PayrollPeriod::create(['company_id' => $this->penjualan->id, 'period_month' => now()->subMonths(2)->startOfMonth()->toDateString(), 'status' => 'draft']);
        Feedback::create(['message' => 'Tombol lambat', 'category' => 'bug', 'status' => 'baru']);

        $this->actingAs($this->admin);
        $this->assertTrue(AdminWorkListWidget::canView());

        $items = Livewire::test(AdminWorkListWidget::class)->instance()->getItems();
        $byKey = $items->keyBy('key');

        foreach (['invoice_approval', 'handover_confirm', 'claim_open', 'payroll_finalize', 'feedback_baru'] as $key) {
            $this->assertTrue($byKey->has($key), "$key harus tampil");
        }

        $this->assertStringContainsString('filters[status][value]=menunggu_approval', $byKey['invoice_approval']['link']);
        $this->assertStringContainsString('filters[perlu_tindakan][isActive]=true', $byKey['handover_confirm']['link']);
        $this->assertStringContainsString('filters[status][value]=ditagihkan', $byKey['claim_open']['link']);
        $this->assertTrue($items->first()['overdue'], 'yang lewat batas ada di atas');

        $this->actingAs($this->manager);
        $this->assertFalse(AdminWorkListWidget::canView());
    }

    public function test_menu_is_tidied_up_for_admin(): void
    {
        $this->actingAs($this->admin);

        $this->assertFalse(BahanMentah::shouldRegisterNavigation(), 'halaman "Segera" tidak tampil di menu');
        $this->assertSame('Setoran Kas', CashHandoverResource::getNavigationLabel());
        $this->assertSame('Master Data', IngredientResource::getNavigationGroup());

        $this->handover('disetor');
        $this->handover('disetor');
        $this->assertSame('2', CashHandoverResource::getNavigationBadge());

        $owner = $this->user('owner_nav', 'owner');
        foreach ([$this->admin, $this->manager, $owner] as $user) {
            $this->actingAs($user);
            foreach ([LaporanKeuangan::class, CashHandoverResource::class, DeliveryInvoiceResource::class, ReceivingClaimResource::class] as $hiddenItem) {
                $this->assertFalse($hiddenItem::shouldRegisterNavigation(), $user->username.' hidden '.$hiddenItem);
            }
            $this->assertTrue(ExpenseResource::shouldRegisterNavigation(), $user->username.' keeps Pengeluaran Outlet');
            $this->assertTrue(CouponResource::shouldRegisterNavigation(), $user->username.' shows Kupon');
            $this->assertSame('Master Data', CouponResource::getNavigationGroup());
        }
    }

    public function test_payroll_table_puts_unfinished_periods_first_and_filters_them(): void
    {
        $final = PayrollPeriod::create(['company_id' => $this->penjualan->id, 'period_month' => now()->subMonths(1)->startOfMonth()->toDateString(), 'status' => 'final']);
        $draft = PayrollPeriod::create(['company_id' => $this->holding->id, 'period_month' => now()->subMonths(3)->startOfMonth()->toDateString(), 'status' => 'draft']);
        $this->actingAs($this->admin);

        $paid = PayrollPeriod::create(['company_id' => $this->holding->id, 'period_month' => now()->subMonths(5)->startOfMonth()->toDateString(), 'status' => 'dibayar']);

        $ordered = Livewire::test(ListPayrollPeriods::class)->instance()->getTableRecords()->pluck('id')->all();
        $this->assertSame([$draft->id, $final->id, $paid->id], $ordered);

        Livewire::test(ListPayrollPeriods::class)
            ->filterTable('perlu_tindakan', true)
            ->assertCanSeeTableRecords([$draft, $final])
            ->assertCanNotSeeTableRecords([$paid]);
    }

    // ---- Laporan Region untuk manajemen ----

    public function test_region_report_is_open_to_management_with_a_region_filter_and_unchanged_for_spv_regional(): void
    {
        $this->actingAs($this->admin);
        $this->assertTrue(LaporanRegion::canAccess());
        Livewire::test(LaporanRegion::class)->assertSuccessful()->assertSee('Kotabaru')->assertSee('Caturtunggal')->assertSee('Semua wilayah');

        $options = Livewire::test(LaporanRegion::class)->instance()->wilayahOptions();
        $this->assertCount(2, $options);

        Livewire::test(LaporanRegion::class)->set('wilayah', (string) $this->spvB->id)
            ->assertSee('Caturtunggal')->assertDontSee('Kotabaru');
        Livewire::test(LaporanRegion::class)->set('wilayah', '')->assertSee('Kotabaru')->assertSee('Caturtunggal');

        $this->actingAs($this->manager);
        $this->assertTrue(LaporanRegion::canAccess());

        $this->actingAs($this->spvA);
        $this->assertTrue(LaporanRegion::canAccess());
        Livewire::test(LaporanRegion::class)->set('wilayah', (string) $this->spvB->id)   // diabaikan: SPV hanya wilayahnya
            ->assertSee('Kotabaru')->assertDontSee('Caturtunggal');
    }
}
