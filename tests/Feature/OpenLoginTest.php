<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Pos\DailyCredentialGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Login langsung memakai kredensial username/email + password tanpa device-provisioning (`device_token`):
 * PT ditentukan dari akun staf, outlet dari username kredensial harian atau akun SPV Regional.
 */
class OpenLoginTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $produksi;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        config(['review.demo_face_bypass' => false]);

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->outletA = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Kotabaru', 'address' => 'A']);
        $this->outletB = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Terban', 'address' => 'B']);

        $this->admin = $this->makeUser('admin', 'admin_pusat', $this->holding, 'admin@cbms.test');
    }

    private function makeUser(string $username, string $role, Company $company, ?string $email = null): User
    {
        $u = User::create([
            'name' => $username,
            'username' => $username,
            'email' => $email,
            'password' => 'Rahasia#123',
            'is_active' => true,
        ]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function outletRole(User $u, Outlet $o, string $role): void
    {
        DB::table('user_outlet_roles')->insert(['user_id' => $u->id, 'outlet_id' => $o->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---- halaman login & rute terlindungi tanpa token perangkat ----

    public function test_login_pages_open_without_a_token_even_in_production_and_protected_routes_redirect_to_login(): void
    {
        config(['review.open_login' => false]);
        $this->app['env'] = 'production';

        $this->get('/staff/login')->assertOk()->assertInertia(fn (Assert $p) => $p->where('step', 'credential')->where('company.name', 'CBMS'));
        $this->get('/pos/login')->assertOk()->assertInertia(fn (Assert $p) => $p->where('step', 'credential')->where('outlet.id', null)->where('kasirs', []));
        $this->get('/admin')->assertRedirect(route('staff.login'));

        $this->get('/pos')->assertRedirect(route('pos.login'));
        $this->get('/pos/dashboard')->assertRedirect(route('pos.login'));
        $this->get('/pos/spv')->assertRedirect(route('pos.login'));
    }

    // ---- staf: PT ditentukan dari akun & mendukung username atau email ----

    public function test_staff_login_without_token_works_with_username_or_email(): void
    {
        $response = $this->post('/staff/login/credential', ['username' => 'admin', 'password' => 'Rahasia#123']);

        $response->assertRedirect();
        $this->assertAuthenticatedAs($this->admin);
        $response->assertCookieMissing('company_device_token');

        $this->post('/staff/logout');
        $this->assertGuest();

        $emailResponse = $this->post('/staff/login/credential', ['username' => 'admin@cbms.test', 'password' => 'Rahasia#123']);
        $emailResponse->assertRedirect();
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_face_step_still_applies_and_survives_the_redirect_via_session(): void
    {
        $this->makeUser('spvproduksi', 'spv_produksi', $this->produksi, 'produksi@cbms.test');

        $response = $this->post('/staff/login/credential', ['username' => 'produksi@cbms.test', 'password' => 'Rahasia#123']);
        $response->assertRedirect(route('staff.login'));
        $this->assertGuest();
        $response->assertCookieMissing('company_device_token');

        $this->withSession(session()->all())->get('/staff/login')
            ->assertInertia(fn (Assert $p) => $p->where('step', 'face')->where('company.name', 'PT Produksi'));
    }

    public function test_wrong_credentials_are_rejected_and_lockout_still_works(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/staff/login/credential', ['username' => 'admin', 'password' => 'salah'])->assertSessionHasErrors('password');
        }

        $this->post('/staff/login/credential', ['username' => 'admin', 'password' => 'Rahasia#123'])->assertSessionHasErrors('password');
        $this->assertGuest();
    }

    // ---- kasir / SPV: outlet ditentukan dari username/email & disimpan di sesi ----

    public function test_daily_credential_username_resolves_the_outlet_in_session(): void
    {
        ['credential' => $cred, 'password' => $pass] = app(DailyCredentialGenerator::class)->generateFor($this->outletB);
        $this->assertSame('terban-'.now()->format('md'), $cred->username);

        $response = $this->post('/pos/login/credential', ['username' => $cred->username, 'password' => $pass]);

        $response->assertRedirect(route('pos.login'));
        $response->assertCookieMissing('device_token');
        $this->assertSame('kasir', session('pos_login.role'));
        $this->assertSame($this->outletB->id, session('pos_outlet_id'));

        $this->withSession(session()->all())->get('/pos/login')
            ->assertInertia(fn (Assert $p) => $p->where('outlet.name', 'Terban')->where('step', 'select'));
    }

    public function test_restart_clears_outlet_session_so_another_outlet_credential_can_be_used(): void
    {
        ['credential' => $credA, 'password' => $passA] = app(DailyCredentialGenerator::class)->generateFor($this->outletA);
        ['credential' => $credB, 'password' => $passB] = app(DailyCredentialGenerator::class)->generateFor($this->outletB);

        $this->post('/pos/login/credential', ['username' => $credA->username, 'password' => $passA]);
        $this->assertSame($this->outletA->id, session('pos_outlet_id'));

        $this->post('/pos/login/restart')->assertRedirect(route('pos.login'));
        $this->assertNull(session('pos_outlet_id'));

        $this->post('/pos/login/credential', ['username' => $credB->username, 'password' => $passB]);
        $this->assertSame($this->outletB->id, session('pos_outlet_id'));
        $this->assertSame('kasir', session('pos_login.role'));
    }

    public function test_pos_front_door_spv_accepts_username_or_email_and_only_test_accounts_skip_the_face(): void
    {
        config(['review.demo_face_bypass' => true]);
        $real = $this->makeUser('spv1', 'spv_regional', $this->holding, 'spv1@cbms.test');
        $test = $this->makeUser('tes.spv', 'spv_regional', $this->holding);
        $this->outletRole($real, $this->outletA, 'spv_regional');
        $this->outletRole($test, $this->outletB, 'spv_regional');

        // spv1 (akun sebenarnya, login dengan email): outlet wilayahnya terdeteksi, tetapi langkah wajah tetap wajib
        $r1 = $this->post('/pos/login/credential', ['username' => 'spv1@cbms.test', 'password' => 'Rahasia#123']);
        $r1->assertRedirect(route('pos.login'));
        $this->assertSame($this->outletA->id, session('pos_outlet_id'));
        $this->assertSame('spv', session('pos_login.role'));
        $this->assertNull(session('spv_session.active'));

        // tes.spv (akun uji): langsung aktif tanpa wajah di outlet Wilayah 2
        $this->flushSession();
        $r2 = $this->post('/pos/login/credential', ['username' => 'tes.spv', 'password' => 'Rahasia#123']);
        $r2->assertRedirect(route('pos.spv.dashboard'));
        $this->assertSame($this->outletB->id, session('pos_outlet_id'));
        $this->assertTrue((bool) session('spv_session.active'));
    }

    public function test_spv_overlay_accepts_email_credentials(): void
    {
        $spv = $this->makeUser('spv1', 'spv_regional', $this->holding, 'spv1@cbms.test');
        $this->outletRole($spv, $this->outletA, 'spv_regional');

        $this->withSession(['pos_outlet_id' => $this->outletA->id])
            ->post('/pos/spv/credential', ['username' => 'spv1@cbms.test', 'password' => 'Rahasia#123'])
            ->assertSessionHasNoErrors();

        $this->assertSame($spv->id, session('spv_session.user_id'));
    }

    public function test_bad_pos_credentials_without_a_token_are_rejected(): void
    {
        $this->post('/pos/login/credential', ['username' => 'kotabaru-0000', 'password' => '123456'])->assertSessionHasErrors('password');
        $this->assertNull(session('pos_login.role'));
    }

    public function test_outlet_shared_credential_resolves_outlet_and_advances_to_kasir_select(): void
    {
        $this->outletB->update([
            'shared_username' => 'terban.pos',
            'shared_password' => 'Booth#123',
        ]);

        $response = $this->post('/pos/login/credential', [
            'username' => 'terban.pos',
            'password' => 'Booth#123',
        ]);

        $response->assertRedirect(route('pos.login'));
        $this->assertSame($this->outletB->id, session('pos_outlet_id'));
        $this->assertSame('kasir', session('pos_login.role'));

        $this->withSession(session()->all())->get('/pos/login')
            ->assertInertia(fn (Assert $p) => $p->where('outlet.name', 'Terban')->where('step', 'select'));
    }

    public function test_company_shared_credential_prompts_staff_selection_and_respects_role_face_rules(): void
    {
        $this->produksi->update([
            'shared_username' => 'produksi.staff',
            'shared_password' => 'Prod#2026',
        ]);
        $this->holding->update([
            'shared_username' => 'holding.staff',
            'shared_password' => 'Hold#2026',
        ]);

        $spv = $this->makeUser('spvproduksi', 'spv_produksi', $this->produksi);

        // Login with Produksi shared credential → step = select
        $res = $this->post('/staff/login/credential', [
            'username' => 'produksi.staff',
            'password' => 'Prod#2026',
        ]);
        $res->assertRedirect(route('staff.login'));
        $this->assertSame('shared', session('staff_login.mode'));
        $this->assertSame($this->produksi->id, session('staff_login.company_id'));
        $this->assertGuest();

        $this->withSession(session()->all())->get('/staff/login')
            ->assertInertia(fn (Assert $p) => $p
                ->where('step', 'select')
                ->where('company.name', 'PT Produksi')
                ->has('staffUsers', 1)
                ->where('staffUsers.0.id', $spv->id));

        // Picking a user from another company is forbidden
        $this->withSession(session()->all())
            ->post('/staff/login/user', ['user_id' => $this->admin->id])
            ->assertForbidden();

        // Picking SPV Produksi (face required) → step = face, and backToSelect returns to select
        $this->withSession(session()->all())
            ->post('/staff/login/user', ['user_id' => $spv->id])
            ->assertRedirect(route('staff.login'));

        $this->withSession(session()->all())->get('/staff/login')
            ->assertInertia(fn (Assert $p) => $p->where('step', 'face')->where('canBackToSelect', true));

        $this->withSession(session()->all())
            ->post('/staff/login/back')
            ->assertRedirect(route('staff.login'));

        $this->withSession(session()->all())->get('/staff/login')
            ->assertInertia(fn (Assert $p) => $p->where('step', 'select'));

        // Holding shared credential + picking admin_pusat → logs straight in
        $this->flushSession();
        $this->post('/staff/login/credential', [
            'username' => 'holding.staff',
            'password' => 'Hold#2026',
        ])->assertRedirect(route('staff.login'));

        $this->withSession(session()->all())
            ->post('/staff/login/user', ['user_id' => $this->admin->id])
            ->assertRedirect();

        $this->assertAuthenticatedAs($this->admin);
    }
}
