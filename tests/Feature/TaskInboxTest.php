<?php

namespace Tests\Feature;

use App\Livewire\TaskBell;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Dsh\TaskInboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Lonceng tugas: tugas per role, batas SLA (terlambat), dan peringatan manajemen. */
class TaskInboxTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Company $produksi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
    }

    private function user(string $role, ?Company $company = null): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret']);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => ($company ?? $this->holding)->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function po(int $outletId, string $status, $createdAt, ?string $no = null): int
    {
        return DB::table('purchase_orders')->insertGetId(['outlet_id' => $outletId, 'po_no' => $no ?? 'PO-'.uniqid(), 'status' => $status, 'source' => 'manual', 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    private function keys(array $items): array
    {
        return array_column($items, 'key');
    }

    public function test_user_without_pending_work_has_empty_inbox(): void
    {
        $r = app(TaskInboxService::class)->forUser($this->user('spv_produksi', $this->produksi));

        $this->assertSame([], $r['tasks']);
        $this->assertSame(0, $r['total']);
        $this->assertSame(0, $r['overdue']);
    }

    public function test_regional_spv_sees_only_pending_po_and_returns_of_own_region(): void
    {
        $mine = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Saya']);
        $other = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Lain']);
        $spv = $this->user('spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $mine->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->po($mine->id, 'menunggu_approval_spv', now()->subHours(2));
        $this->po($mine->id, 'menunggu_approval_spv', now()->subHours(3));
        $this->po($other->id, 'menunggu_approval_spv', now()->subHours(3));   // region lain — tidak dihitung
        $this->po($mine->id, 'disetujui_spv', now());                         // bukan tugas SPV Regional

        $r = app(TaskInboxService::class)->forUser($spv);

        $this->assertSame(['po_approval'], $this->keys($r['tasks']));
        $this->assertSame(2, $r['tasks'][0]['count']);
        $this->assertSame(2, $r['total']);
    }

    public function test_task_becomes_overdue_only_after_its_sla(): void
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'A']);
        $spv = $this->user('spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $outlet->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $id = $this->po($outlet->id, 'menunggu_approval_spv', now()->subHours(23));   // SLA po_approval = 24 jam
        $this->assertFalse(app(TaskInboxService::class)->forUser($spv)['tasks'][0]['overdue']);

        DB::table('purchase_orders')->where('id', $id)->update(['created_at' => now()->subHours(25)]);
        $r = app(TaskInboxService::class)->forUser($spv);

        $this->assertTrue($r['tasks'][0]['overdue']);
        $this->assertSame(1, $r['overdue']);
    }

    public function test_production_spv_gets_po_ready_and_warehouse_alert(): void
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'A']);
        $this->po($outlet->id, 'disetujui_spv', now()->subHours(1));
        $ing = DB::table('ingredients')->insertGetId(['name' => 'Kopi', 'unit' => 'unit', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('production_settings')->insert(['ingredient_id' => $ing, 'target_daily_qty' => 10, 'min_stock_qty' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('warehouse_stocks')->insert(['company_id' => $this->produksi->id, 'ingredient_id' => $ing, 'current_stock' => 5]);   // menipis

        $r = app(TaskInboxService::class)->forUser($this->user('spv_produksi', $this->produksi));

        $this->assertContains('po_produksi', $this->keys($r['tasks']));
        $this->assertSame(['alert_stok_gudang'], $this->keys($r['alerts']));
        $this->assertSame(1, $r['alerts'][0]['count']);
    }

    public function test_management_gets_alerts_but_no_execution_tasks(): void
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'A']);
        $kasir = User::create(['name' => 'k', 'username' => 'k', 'password' => 'secret']);
        // Selisih kas besar (≥ batas konfigurasi) dalam 7 hari terakhir.
        DB::table('shifts')->insert(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 1, 'opened_at' => now()->subDay(), 'closed_at' => now()->subHours(5), 'kas_fisik' => 1, 'selisih' => -75000, 'status' => 'ditutup', 'created_at' => now(), 'updated_at' => now()]);

        foreach (['manajer_holding', 'owner'] as $role) {
            $r = app(TaskInboxService::class)->forUser($this->user($role));

            $this->assertSame([], $r['tasks'], $role);
            $this->assertContains('alert_selisih_kas', $this->keys($r['alerts']), $role);
        }
    }

    public function test_operational_roles_do_not_get_management_alerts(): void
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'A']);
        $kasir = User::create(['name' => 'k', 'username' => 'k', 'password' => 'secret']);
        DB::table('shifts')->insert(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 1, 'opened_at' => now()->subDay(), 'closed_at' => now()->subHours(5), 'kas_fisik' => 1, 'selisih' => -75000, 'status' => 'ditutup', 'created_at' => now(), 'updated_at' => now()]);

        $r = app(TaskInboxService::class)->forUser($this->user('spv_packing', $this->produksi));

        $this->assertNotContains('alert_selisih_kas', $this->keys($r['alerts']));
    }

    public function test_admin_pusat_sees_invoice_and_handover_tasks_and_unfinalized_past_payroll(): void
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'A']);
        DB::table('delivery_invoices')->insert(['outlet_id' => $outlet->id, 'invoice_no' => 'SJ-1', 'tanggal' => today(), 'status' => 'menunggu_approval', 'created_at' => now()->subHours(30), 'updated_at' => now()]);
        $spv = $this->user('spv_regional', $this->penjualan);
        DB::table('cash_handovers')->insert(['outlet_id' => $outlet->id, 'spv_id' => $spv->id, 'total_kas_fisik' => 1000, 'status' => 'disetor', 'taken_at' => now()->subDays(3), 'deposited_at' => now()->subDays(2), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payroll_periods')->insert(['company_id' => $this->penjualan->id, 'period_month' => now()->subMonth()->startOfMonth()->toDateString(), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payroll_periods')->insert(['company_id' => $this->produksi->id, 'period_month' => now()->startOfMonth()->toDateString(), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);   // bulan berjalan — bukan tugas

        $r = app(TaskInboxService::class)->forUser($this->user('admin_pusat'));
        $byKey = collect($r['tasks'])->keyBy('key');

        $this->assertSame(1, $byKey['invoice_approval']['count']);
        $this->assertTrue($byKey['invoice_approval']['overdue']);            // 30 jam > SLA 24 jam
        $this->assertSame(1, $byKey['handover_confirm']['count']);
        $this->assertTrue($byKey['handover_confirm']['overdue']);            // 2 hari > SLA 48 jam
        $this->assertSame(1, $byKey['payroll_finalize']['count']);           // hanya periode yang sudah lewat
    }

    // ---- Tandai sudah dibaca -------------------------------------------------

    /** SPV Regional dengan 1 outlet; mengembalikan [spv, outletId]. */
    private function regionalWithOutlet(): array
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'A'.uniqid()]);
        $spv = $this->user('spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $outlet->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$spv, $outlet->id];
    }

    public function test_marking_a_task_read_clears_the_badge_but_keeps_the_task_listed(): void
    {
        [$spv, $outletId] = $this->regionalWithOutlet();
        $this->po($outletId, 'menunggu_approval_spv', now()->subHours(2));
        $this->po($outletId, 'menunggu_approval_spv', now()->subHours(1));
        $svc = app(TaskInboxService::class);

        $before = $svc->forUser($spv);
        $this->assertSame(2, $before['unread']);
        $this->assertFalse($before['tasks'][0]['read']);

        $this->assertTrue($svc->markRead($spv, 'po_approval'));

        $after = $svc->forUser($spv);
        $this->assertSame(0, $after['unread']);                      // badge hilang
        $this->assertSame(2, $after['total']);                       // tugas tetap ada sampai selesai
        $this->assertTrue($after['tasks'][0]['read']);
        $this->assertSame(['po_approval'], $this->keys($after['tasks']));
    }

    public function test_a_new_task_makes_a_read_item_unread_again(): void
    {
        [$spv, $outletId] = $this->regionalWithOutlet();
        $this->po($outletId, 'menunggu_approval_spv', now()->subHours(2));
        $svc = app(TaskInboxService::class);
        $svc->markRead($spv, 'po_approval');
        $this->assertSame(0, $svc->forUser($spv)['unread']);

        $this->po($outletId, 'menunggu_approval_spv', now());        // ada PO baru

        $r = $svc->forUser($spv);
        $this->assertFalse($r['tasks'][0]['read']);
        $this->assertSame(2, $r['unread']);
    }

    public function test_same_count_but_different_item_is_unread_again(): void
    {
        // 1 PO selesai ditangani + 1 PO baru masuk → jumlah tetap 1, tapi item terbaru berbeda.
        [$spv, $outletId] = $this->regionalWithOutlet();
        $first = $this->po($outletId, 'menunggu_approval_spv', now()->subHours(3));
        $svc = app(TaskInboxService::class);
        $svc->markRead($spv, 'po_approval');

        DB::table('purchase_orders')->where('id', $first)->update(['status' => 'disetujui_spv']);
        $this->po($outletId, 'menunggu_approval_spv', now());

        $r = $svc->forUser($spv);
        $this->assertSame(1, $r['tasks'][0]['count']);
        $this->assertFalse($r['tasks'][0]['read']);
    }

    public function test_a_read_task_that_becomes_overdue_is_unread_again(): void
    {
        [$spv, $outletId] = $this->regionalWithOutlet();
        $id = $this->po($outletId, 'menunggu_approval_spv', now()->subHours(20));    // SLA 24 jam
        $svc = app(TaskInboxService::class);
        $svc->markRead($spv, 'po_approval');
        $this->assertTrue($svc->forUser($spv)['tasks'][0]['read']);

        DB::table('purchase_orders')->where('id', $id)->update(['created_at' => now()->subHours(26)]);   // lewat SLA

        $r = $svc->forUser($spv);
        $this->assertTrue($r['tasks'][0]['overdue']);
        $this->assertFalse($r['tasks'][0]['read']);
        $this->assertSame(1, $r['unread_overdue']);
    }

    public function test_read_state_is_per_user(): void
    {
        [$a, $outletId] = $this->regionalWithOutlet();
        $b = $this->user('spv_regional', $this->penjualan);
        DB::table('user_outlet_roles')->insert(['user_id' => $b->id, 'outlet_id' => $outletId, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->po($outletId, 'menunggu_approval_spv', now()->subHours(2));
        $svc = app(TaskInboxService::class);

        $svc->markRead($a, 'po_approval');

        $this->assertSame(0, $svc->forUser($a)['unread']);
        $this->assertSame(1, $svc->forUser($b)['unread']);           // rekan se-role tidak terpengaruh
    }

    public function test_mark_all_read_covers_tasks_and_alerts(): void
    {
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'A']);
        $kasir = User::create(['name' => 'k', 'username' => 'k', 'password' => 'secret']);
        DB::table('shifts')->insert(['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'modal_awal' => 1, 'opened_at' => now()->subDay(), 'closed_at' => now()->subHours(5), 'kas_fisik' => 1, 'selisih' => -75000, 'status' => 'ditutup', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('delivery_invoices')->insert(['outlet_id' => $outlet->id, 'invoice_no' => 'SJ-1', 'tanggal' => today(), 'status' => 'menunggu_approval', 'created_at' => now()->subHours(2), 'updated_at' => now()]);
        $admin = $this->user('admin_pusat');
        $svc = app(TaskInboxService::class);

        $this->assertGreaterThan(0, $svc->forUser($admin)['unread']);

        $marked = $svc->markAllRead($admin);

        $after = $svc->forUser($admin);
        $this->assertGreaterThanOrEqual(2, $marked);                 // minimal 1 tugas + 1 peringatan
        $this->assertSame(0, $after['unread']);
        $this->assertTrue(collect($after['alerts'])->every(fn ($a) => $a['read']));
    }

    public function test_marking_an_unknown_key_is_ignored(): void
    {
        $this->assertFalse(app(TaskInboxService::class)->markRead($this->user('spv_packing', $this->produksi), 'tidak_ada'));
        $this->assertDatabaseCount('task_reads', 0);
    }

    public function test_bell_component_marks_read_for_the_logged_in_user_only(): void
    {
        [$spv, $outletId] = $this->regionalWithOutlet();
        $this->po($outletId, 'menunggu_approval_spv', now()->subHours(2));
        $this->actingAs($spv);

        Livewire::test(TaskBell::class)
            ->assertSee('Tandai semua dibaca')
            ->call('markRead', 'po_approval')
            ->assertDontSee('Tandai semua dibaca');                  // tidak ada lagi yang belum dibaca

        $this->assertDatabaseHas('task_reads', ['user_id' => $spv->id, 'task_key' => 'po_approval']);
    }

    public function test_age_label_uses_minutes_hours_or_days(): void
    {
        $this->assertSame('5 menit', TaskInboxService::ageLabel(now()->subMinutes(5)));
        $this->assertSame('3 jam', TaskInboxService::ageLabel(now()->subHours(3)));
        $this->assertSame('2 hari', TaskInboxService::ageLabel(now()->subDays(2)->subHour()));
    }
}
