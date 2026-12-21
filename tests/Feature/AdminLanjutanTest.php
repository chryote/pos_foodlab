<?php

namespace Tests\Feature;

use App\Filament\Resources\Feedbacks\FeedbackResource;
use App\Filament\Resources\Feedbacks\Pages\ListFeedbacks;
use App\Filament\Resources\PayrollPeriods\Pages\ListPayrollPeriods;
use App\Filament\Resources\PayrollPeriods\Pages\ViewPayrollPeriod;
use App\Filament\Resources\PayrollPeriods\RelationManagers\PayslipsRelationManager;
use App\Filament\Widgets\AdminWorkListWidget;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Employee;
use App\Models\Feedback;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Keu\KeuReportService;
use App\Services\Sdm\PayrollService;
use App\Services\Sdm\UserAdministrationService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Audit lanjutan Admin Pusat 2026-10-04: Laporan Keuangan, penugasan SPV Regional, Masukan Pengguna, status gaji "Dibayar".
 */
class AdminLanjutanTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $admin;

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
    }

    private function user(string $username, string $role, ?Company $company = null): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => ($company ?? $this->holding)->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function period(Company $company, string $status, int $monthsAgo = 1, float $gaji = 1000000): PayrollPeriod
    {
        $p = PayrollPeriod::create(['company_id' => $company->id, 'period_month' => now()->subMonths($monthsAgo)->startOfMonth()->toDateString(), 'status' => $status]);
        $staff = $this->user('staf'.$p->id, 'spv_produksi', $company);
        $employee = Employee::create(['user_id' => $staff->id, 'company_id' => $company->id, 'base_salary' => $gaji, 'joined_at' => now()->subYear()->toDateString(), 'employment_type' => 'tetap', 'status' => 'aktif']);
        Payslip::create(['payroll_period_id' => $p->id, 'employee_id' => $employee->id, 'total_shift_hadir' => 20, 'gaji_pokok' => $gaji, 'total_gaji' => $gaji]);

        return $p;
    }

    // ---- Laporan Keuangan ----

    public function test_financial_report_includes_holding_payroll_flags_drafts_and_uses_received_cash(): void
    {
        $month = now()->subMonth()->format('Y-m');
        $this->period($this->holding, 'final', 1, 5000000);
        $this->period($this->penjualan, 'draft', 1, 3000000);
        $spv = $this->user('spv', 'spv_regional', $this->penjualan);
        CashHandover::create(['outlet_id' => $this->outletA->id, 'spv_id' => $spv->id, 'total_kas_fisik' => 2000000, 'received_amount' => 1900000, 'status' => 'lunas',
            'taken_at' => now()->subMonth(), 'deposited_at' => now()->subMonth(), 'confirmed_at' => now()->subMonth()->startOfMonth()->addDays(3), 'confirmed_by' => $this->admin->id]);

        $svc = app(KeuReportService::class);
        $r = $svc->buildConsolidated($month);

        $this->assertSame('PT Holding', $r['perCompany'][0]['companyName'], 'Holding ikut dan tampil pertama');
        $this->assertEquals(8000000, $r['totalPayrollExpenses'], 'gaji Holding ikut sebagai beban grup');
        $this->assertEquals(-8000000, $r['totalNetProfit']);
        $this->assertTrue($r['payrollDraft']);
        $this->assertFalse($svc->buildForCompany($this->holding, $month)['payrollDraft']);
        $this->assertTrue($svc->buildForCompany($this->penjualan, $month)['payrollDraft']);
        $this->assertEquals(1900000, $svc->buildForCompany($this->penjualan, $month)['cashConfirmed'], 'memakai jumlah diterima, bukan yang diambil');
    }

    // ---- Penugasan SPV Regional ----

    public function test_regional_spv_needs_both_panel_role_and_an_outlet(): void
    {
        $svc = app(UserAdministrationService::class);
        $base = ['name' => 'Budi', 'username' => 'budi'];

        $fail = function (array $data, string $contains) use ($svc) {
            try {
                $svc->create($data, $this->admin);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($contains, $e->getMessage());

                return;
            }
            $this->fail("Harus ditolak: $contains");
        };

        $fail($base + ['company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]]], 'minimal satu outlet');
        $fail($base + ['outlet_roles' => [['role' => 'spv_regional', 'outlet_id' => $this->outletA->id]]], 'peran panel');
        $this->assertDatabaseMissing('users', ['username' => 'budi']);

        [$user] = $svc->create($base + [
            'company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]],
            'outlet_roles' => [['role' => 'spv_regional', 'outlet_id' => $this->outletA->id]],
        ], $this->admin);
        $this->assertSame([$this->outletA->id], $user->regionOutletIds()->all());

        // Mengubah peran menjadi setengah jadi ditolak dan tidak mengubah apa pun.
        try {
            $svc->update($user, ['name' => 'Budi', 'username' => 'budi', 'company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]], 'outlet_roles' => []], $this->admin);
            $this->fail('Harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('minimal satu outlet', $e->getMessage());
        }
        $this->assertSame([$this->outletA->id], $user->fresh()->regionOutletIds()->all());
    }

    public function test_dashboard_warns_about_outlets_without_an_active_regional_spv(): void
    {
        $spv = $this->user('spv', 'spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $this->outletA->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin);

        $item = Livewire::test(AdminWorkListWidget::class)->instance()->getItems()->firstWhere('key', 'outlet_tanpa_spv');
        $this->assertNotNull($item);
        $this->assertSame(1, $item['count']);
        $this->assertStringContainsString('Caturtunggal', $item['label']);
        $this->assertStringNotContainsString('Kotabaru', $item['label']);

        $spv->update(['is_active' => false]);
        $this->assertSame(2, UserAdministrationService::outletsWithoutRegional()->count(), 'SPV nonaktif tidak dihitung');
    }

    private function regional(string $username, Outlet ...$outlets): array
    {
        return app(UserAdministrationService::class)->create(
            ['name' => ucfirst($username), 'username' => $username,
                'company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]],
                'outlet_roles' => collect($outlets)->map(fn ($o) => ['role' => 'spv_regional', 'outlet_id' => $o->id])->all()],
            $this->admin,
        );
    }

    public function test_an_outlet_can_have_only_one_active_regional_spv(): void
    {
        $svc = app(UserAdministrationService::class);
        [$first] = $this->regional('wilayah_a', $this->outletA);

        try {
            $this->regional('wilayah_b', $this->outletA, $this->outletB);
            $this->fail('Harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Kotabaru sudah dipegang SPV Regional Wilayah_a', $e->getMessage());
        }
        $this->assertDatabaseMissing('users', ['username' => 'wilayah_b']);

        // Outlet lain boleh; SPV yang sama boleh menyimpan ulang outletnya sendiri.
        [$second] = $this->regional('wilayah_b', $this->outletB);
        $svc->update($first, ['name' => 'Wilayah A', 'username' => 'wilayah_a',
            'company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]],
            'outlet_roles' => [['role' => 'spv_regional', 'outlet_id' => $this->outletA->id]]], $this->admin);

        // Memindahkan outlet: tolak sampai dilepas dari pemegang lama.
        try {
            $svc->update($second, ['name' => 'B', 'username' => 'wilayah_b',
                'company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]],
                'outlet_roles' => [['role' => 'spv_regional', 'outlet_id' => $this->outletA->id]]], $this->admin);
            $this->fail('Harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah dipegang', $e->getMessage());
        }

        // SPV nonaktif tidak memegang outlet; mengaktifkannya kembali ditolak bila outletnya sudah diambil orang lain.
        $svc->setActive($first, false, $this->admin);
        $svc->update($second, ['name' => 'B', 'username' => 'wilayah_b',
            'company_roles' => [['role' => 'spv_regional', 'company_id' => $this->penjualan->id]],
            'outlet_roles' => [['role' => 'spv_regional', 'outlet_id' => $this->outletA->id], ['role' => 'spv_regional', 'outlet_id' => $this->outletB->id]]], $this->admin);
        try {
            $svc->setActive($first->fresh(), true, $this->admin);
            $this->fail('Harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah dipegang', $e->getMessage());
        }
        $this->assertFalse($first->fresh()->is_active);
    }

    // ---- Komponen gaji ----

    public function test_payslip_components_adjust_the_total_only_while_draft_and_survive_regenerate(): void
    {
        $svc = app(PayrollService::class);
        $month = now()->subMonth()->format('Y-m');
        $staff = $this->user('karyawan', 'spv_produksi', $this->penjualan);
        Employee::create(['user_id' => $staff->id, 'company_id' => $this->penjualan->id, 'base_salary' => 3000000, 'joined_at' => now()->subYear()->toDateString(), 'employment_type' => 'tetap', 'status' => 'aktif']);
        $period = $svc->generate($this->penjualan, $month);
        $slip = $period->payslips->first();
        $this->assertEquals(3000000, $slip->total_gaji);

        $slip = $svc->setComponents($slip, [
            ['type' => 'tambah', 'label' => 'Lembur', 'amount' => 250000],
            ['type' => 'tambah', 'label' => 'Bonus', 'amount' => 100000],
            ['type' => 'potong', 'label' => 'Kasbon', 'amount' => 150000],
            ['type' => '', 'label' => '', 'amount' => 0],   // baris kosong diabaikan
        ], $this->admin);
        $this->assertCount(3, $slip->components);
        $this->assertEquals(3200000, $slip->total_gaji);
        $this->assertEquals(3000000, $slip->gaji_pokok);

        // Generate ulang: gaji pokok baru ikut, komponen tetap.
        Employee::where('user_id', $staff->id)->update(['base_salary' => 3500000]);
        $period = $svc->generate($this->penjualan, $month);
        $this->assertEquals(3700000, $period->payslips->first()->total_gaji);
        $this->assertCount(3, $period->payslips->first()->components);

        // Laporan keuangan memakai total baru.
        $this->assertEquals(3700000, app(KeuReportService::class)->buildForCompany($this->penjualan, $month)['payrollExpenses']);

        $fail = function (callable $fn, string $contains) {
            try {
                $fn();
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($contains, $e->getMessage());

                return;
            }
            $this->fail("Harus ditolak: $contains");
        };
        $slip = $period->payslips->first();
        $fail(fn () => $svc->setComponents($slip, [['type' => 'potong', 'label' => 'Terlalu besar', 'amount' => 9000000]], $this->admin), 'negatif');
        $fail(fn () => $svc->setComponents($slip, [['type' => 'tambah', 'label' => 'Nol', 'amount' => -5]], $this->admin), 'lebih dari 0');
        $this->assertEquals(3700000, $slip->fresh()->total_gaji, 'gagal = tidak ada yang berubah');

        $svc->finalize($period);
        $fail(fn () => $svc->setComponents($slip->fresh(), [], $this->admin), 'masih draft');
    }

    public function test_payslip_components_action_is_admin_only_and_shows_on_the_pdf(): void
    {
        $period = $this->period($this->penjualan, 'draft', 1);
        $slip = $period->payslips()->first();
        $this->actingAs($this->admin);

        Livewire::test(PayslipsRelationManager::class, ['ownerRecord' => $period, 'pageClass' => ViewPayrollPeriod::class])
            ->callAction(TestAction::make('komponen')->table($slip), ['components' => [['type' => 'tambah', 'label' => 'Lembur akhir pekan', 'amount' => 200000]]])
            ->assertHasNoActionErrors();

        $this->assertEquals(1200000, $slip->fresh()->total_gaji);
        $html = view('pdf.payslip', ['payslip' => $slip->fresh()->load('components', 'employee.user', 'employee.company', 'payrollPeriod'), 'employee' => $slip->employee, 'period' => now()->subMonth(), 'status' => 'draft', 'idr' => fn ($v) => 'Rp'.number_format((float) $v, 0, ',', '.')])->render();
        $this->assertStringContainsString('Lembur akhir pekan', $html);

        $manager = $this->user('manajer', 'manajer_holding');
        $this->actingAs($manager);
        Livewire::test(PayslipsRelationManager::class, ['ownerRecord' => $period, 'pageClass' => ViewPayrollPeriod::class])
            ->assertActionHidden(TestAction::make('komponen')->table($slip));
    }

    // ---- Konsolidasi: eliminasi penjualan internal ----

    public function test_production_company_books_internal_deliveries_as_revenue_and_the_group_eliminates_them(): void
    {
        $produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $ingredient = Ingredient::create(['name' => 'Susu', 'unit' => 'unit', 'cost_per_unit' => 10, 'transfer_price' => 12]);
        $invoice = DeliveryInvoice::create(['outlet_id' => $this->outletA->id, 'invoice_no' => 'SJ-X', 'tanggal' => now()->toDateString(), 'status' => 'disetujui', 'approved_at' => now()]);
        DeliveryInvoiceItem::create(['delivery_invoice_id' => $invoice->id, 'ingredient_id' => $ingredient->id, 'qty_kirim' => 100, 'qty_real' => 90, 'unit_price' => 12]);

        $svc = app(KeuReportService::class);
        $month = now()->format('Y-m');
        $p = $svc->buildForCompany($produksi, $month);

        $this->assertEquals(1080, $p['revenue'], '90 diterima x harga serah 12');
        $this->assertEquals(900, $p['cogs'], '90 x biaya produksi 10');

        $r = $svc->buildConsolidated($month);
        $this->assertEquals(1080, $r['eliminasiInternal']);
        $this->assertEquals(0, $r['totalRevenue'], 'hanya penjualan ke pelanggan akhir');
        $this->assertEquals(-1080 + 900, $r['totalCogs']);
        $this->assertEquals(round(collect($r['perCompany'])->sum('netProfit'), 2), round($r['totalNetProfit'], 2), 'laba tidak berubah oleh eliminasi');
        $this->assertEquals(180, $r['totalNetProfit'], 'margin produksi 180 tertangkap');
    }

    // ---- Masukan Pengguna ----

    public function test_feedback_is_scoped_to_the_sender_and_open_items_come_first_by_priority(): void
    {
        $other = $this->user('kasir_lain', 'spv_produksi', $this->penjualan);
        $mine = $this->user('pengirim', 'spv_produksi', $this->penjualan);
        $done = Feedback::create(['user_id' => $this->admin->id, 'category' => 'bug', 'priority' => 'tinggi', 'message' => 'Sudah selesai ya', 'status' => 'selesai']);
        $low = Feedback::create(['user_id' => $this->admin->id, 'category' => 'saran', 'priority' => 'rendah', 'message' => 'Prioritas rendah baru', 'status' => 'baru']);
        $high = Feedback::create(['user_id' => $this->admin->id, 'category' => 'bug', 'priority' => 'tinggi', 'message' => 'Prioritas tinggi baru', 'status' => 'baru']);
        $proc = Feedback::create(['user_id' => $this->admin->id, 'category' => 'bug', 'priority' => 'tinggi', 'message' => 'Sedang diproses ya', 'status' => 'diproses']);
        $own = Feedback::create(['user_id' => $mine->id, 'category' => 'saran', 'priority' => 'sedang', 'message' => 'Masukan milik pengirim', 'status' => 'selesai', 'admin_note' => 'Sudah diperbaiki']);

        $this->actingAs($this->admin);
        $this->assertSame('Masukan Pengguna', FeedbackResource::getNavigationLabel());
        $ids = Livewire::test(ListFeedbacks::class)->removeTableFilter('perlu_tindakan')->instance()->getTableRecords()->pluck('id')->all();
        $this->assertSame([$high->id, $low->id, $proc->id, $done->id, $own->id], $ids);
        $open = Livewire::test(ListFeedbacks::class)->instance()->getTableRecords()->pluck('id')->all();
        $this->assertSame([$high->id, $low->id, $proc->id], $open, 'default: baru & diproses');

        $this->actingAs($mine);
        $this->assertTrue(FeedbackResource::canViewAny());
        $this->assertSame('Masukan Saya', FeedbackResource::getNavigationLabel());
        $this->assertNull(FeedbackResource::getNavigationBadge());
        $this->assertSame([$own->id], Livewire::test(ListFeedbacks::class)->removeTableFilter('perlu_tindakan')->instance()->getTableRecords()->pluck('id')->all());

        $this->actingAs($other);
        $this->assertSame([], Livewire::test(ListFeedbacks::class)->removeTableFilter('perlu_tindakan')->instance()->getTableRecords()->pluck('id')->all());
    }

    // ---- Penggajian: Dibayar ----

    public function test_marking_payroll_paid_follows_the_rules_and_locks_the_period(): void
    {
        $svc = app(PayrollService::class);
        $draft = $this->period($this->holding, 'draft', 2);
        $final = $this->period($this->penjualan, 'final', 1);

        $try = function (callable $fn, string $contains) {
            try {
                $fn();
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($contains, $e->getMessage());

                return;
            }
            $this->fail("Harus ditolak: $contains");
        };

        $try(fn () => $svc->markPaid($draft, $this->admin), 'difinalkan dulu');
        $try(fn () => $svc->markPaid($final, $this->admin, now()->addDay()->toDateString()), 'masa depan');
        $this->assertSame('final', $final->fresh()->status);

        $paid = $svc->markPaid($final, $this->admin, now()->subDay()->toDateString(), '  BCA transfer massal ');
        $this->assertSame('dibayar', $paid->status);
        $this->assertSame($this->admin->id, $paid->paid_by);
        $this->assertSame('BCA transfer massal', $paid->payment_note);
        $this->assertTrue($paid->isLocked());
        $this->assertDatabaseHas('activity_logs', ['action' => 'payroll.paid']);

        $try(fn () => $svc->markPaid($paid->fresh(), $this->admin), 'sudah ditandai dibayar');
        $try(fn () => $svc->finalize($paid->fresh()), 'sudah final');
        $try(fn () => $svc->generate($this->penjualan, now()->subMonth()->format('Y-m')), 'tidak bisa digenerate ulang');
    }

    public function test_payroll_table_action_marks_paid_and_inbox_lists_final_unpaid_periods(): void
    {
        $final = $this->period($this->penjualan, 'final', 1);
        $this->actingAs($this->admin);

        $item = Livewire::test(AdminWorkListWidget::class)->instance()->getItems()->firstWhere('key', 'payroll_pay');
        $this->assertSame(1, $item['count']);

        Livewire::test(ListPayrollPeriods::class)
            ->assertTableActionVisible('markPaid', $final)
            ->callAction(TestAction::make('markPaid')->table($final), ['paid_on' => now()->toDateString(), 'payment_note' => 'Transfer'])
            ->assertHasNoActionErrors();

        $this->assertSame('dibayar', $final->fresh()->status);
        Livewire::test(ListPayrollPeriods::class)->assertTableActionHidden('markPaid', $final);
        $this->assertNull(Livewire::test(AdminWorkListWidget::class)->instance()->getItems()->firstWhere('key', 'payroll_pay'));
    }
}
