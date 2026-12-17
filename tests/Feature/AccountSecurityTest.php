<?php

namespace Tests\Feature;

use App\Http\Middleware\PanelSessionGuard;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Keamanan akun: pembatas login, batas waktu tidak aktif panel, akun nonaktif, zona waktu. */
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->company = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->user = User::create(['name' => 'Budi', 'username' => 'budi', 'password' => 'RahasiaBudi#1', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DeviceProvisioning::create(['company_id' => $this->company->id, 'device_token' => 'tok', 'provisioned_by' => $this->user->id, 'provisioned_at' => now(), 'status' => 'aktif']);
    }

    private function loginAttempt(string $password)
    {
        return $this->post('/staff/login/credential?device_token=tok', ['username' => 'budi', 'password' => $password]);
    }

    // ---- Pembatas login -------------------------------------------------

    public function test_login_is_locked_after_five_failed_attempts_even_with_the_right_password(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->loginAttempt('salah')->assertSessionHasErrors('password');
        }

        $response = $this->loginAttempt('RahasiaBudi#1');       // password benar, tapi sudah terkunci

        $response->assertSessionHasErrors('password');
        $this->assertStringContainsString('Terlalu banyak percobaan', session('errors')->first('password'));
        $this->assertGuest();
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.locked']);
    }

    public function test_successful_login_clears_the_failure_counter(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->loginAttempt('salah');
        }

        $this->loginAttempt('RahasiaBudi#1');                    // berhasil → hitungan dihapus

        for ($i = 0; $i < 4; $i++) {
            $this->loginAttempt('salah');
        }
        $this->loginAttempt('RahasiaBudi#1')->assertSessionHasNoErrors();   // belum terkunci lagi
    }

    public function test_lockout_is_per_username_so_other_accounts_are_not_affected(): void
    {
        $other = User::create(['name' => 'Siti', 'username' => 'siti', 'password' => 'SitiPass#99', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $other->id, 'company_id' => $this->company->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        for ($i = 0; $i < 6; $i++) {
            $this->loginAttempt('salah');
        }

        $this->post('/staff/login/credential?device_token=tok', ['username' => 'siti', 'password' => 'SitiPass#99'])
            ->assertSessionHasNoErrors();
    }

    public function test_deactivated_account_cannot_log_in(): void
    {
        $this->user->update(['is_active' => false]);

        $this->loginAttempt('RahasiaBudi#1')->assertSessionHasErrors('password');
        $this->assertGuest();
    }

    // ---- Batas waktu tidak aktif ----------------------------------------

    public function test_panel_session_expires_after_the_idle_limit(): void
    {
        config(['panel.idle_minutes' => 60]);

        $this->actingAs($this->user)
            ->withSession(['panel_last_activity' => now()->subMinutes(61)->timestamp])
            ->get('/admin?device_token=tok')
            ->assertRedirect(route('staff.login'));

        $this->assertGuest();
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.timeout']);
    }

    public function test_panel_session_stays_alive_within_the_idle_limit_and_refreshes_activity(): void
    {
        config(['panel.idle_minutes' => 60]);
        $old = now()->subMinutes(30)->timestamp;

        $this->actingAs($this->user)
            ->withSession(['panel_last_activity' => $old])
            ->get('/admin?device_token=tok')
            ->assertOk();

        $this->assertGreaterThan($old, session('panel_last_activity'));
    }

    public function test_livewire_polling_does_not_count_as_user_activity(): void
    {
        // wire:poll mengirim hanya $refresh tanpa perubahan data — bukan aktivitas pengguna.
        $this->assertTrue(PanelSessionGuard::componentsArePollOnly([['calls' => [['method' => '$refresh']], 'updates' => []]]));
        $this->assertTrue(PanelSessionGuard::componentsArePollOnly([['calls' => [['method' => '$refresh']]], ['calls' => [['method' => '$refresh']]]]));

        // Aksi pengguna (klik, ketik di kolom pencarian/filter) — aktivitas.
        $this->assertFalse(PanelSessionGuard::componentsArePollOnly([['calls' => [['method' => 'markRead']]]]));
        $this->assertFalse(PanelSessionGuard::componentsArePollOnly([['calls' => [], 'updates' => ['tableSearch' => 'abc']]]));
        $this->assertFalse(PanelSessionGuard::componentsArePollOnly([['calls' => [['method' => '$refresh']]], ['calls' => [['method' => 'markRead']]]]));
        $this->assertFalse(PanelSessionGuard::componentsArePollOnly([]));
    }

    public function test_deactivating_an_account_ends_its_active_panel_session_immediately(): void
    {
        $this->actingAs($this->user)->get('/admin?device_token=tok')->assertOk();

        $this->user->update(['is_active' => false]);

        $this->actingAs($this->user->fresh())
            ->get('/admin?device_token=tok')
            ->assertRedirect(route('staff.login'));
    }

    // ---- Zona waktu -----------------------------------------------------

    public function test_application_and_database_use_the_same_wib_time(): void
    {
        $this->assertSame('Asia/Jakarta', config('app.timezone'));
        $this->assertSame('+07:00', config('database.connections.mysql.timezone'));

        $php = now()->format('Y-m-d H:i');
        $mysql = DB::selectOne('select date_format(now(), "%Y-%m-%d %H:%i") as t')->t;

        $this->assertEqualsWithDelta(strtotime($php), strtotime($mysql), 60);   // selisih ≤ 1 menit (bukan 7 jam)
    }

    public function test_activity_log_timestamp_is_in_wib(): void
    {
        \App\Services\ActivityLogger::log('test.action', 'x');

        $stored = DB::table('activity_logs')->value('created_at');

        $this->assertEqualsWithDelta(strtotime(now()->format('Y-m-d H:i:s')), strtotime($stored), 5);
    }
}
