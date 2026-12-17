<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Pos\DailyCredentialGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Login terbuka masa review (`REVIEW_OPEN_LOGIN`): halaman login bisa dibuka tanpa `?device_token=`; PT ditentukan dari akun
 * staf, outlet dari username kredensial harian / akun SPV. Tanpa flag (atau di production) gerbang token tetap ketat (404).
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
        config(['review.demo_face_bypass' => false, 'review.open_login' => true]);

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->outletA = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Kotabaru', 'address' => 'A']);
        $this->outletB = Outlet::create(['company_id' => $penjualan->id, 'name' => 'Terban', 'address' => 'B']);

        $this->admin = $this->makeUser('admin', 'admin_pusat', $this->holding);
        foreach ([[$this->holding, 'tok-holding'], [$this->produksi, 'tok-produksi']] as [$company, $token]) {
            DeviceProvisioning::create(['company_id' => $company->id, 'device_token' => $token, 'provisioned_by' => $this->admin->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        }
        foreach ([[$this->outletA, 'tok-a'], [$this->outletB, 'tok-b']] as [$outlet, $token]) {
            DeviceProvisioning::create(['outlet_id' => $outlet->id, 'device_token' => $token, 'provisioned_by' => $this->admin->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        }
    }

    private function makeUser(string $username, string $role, Company $company): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'Rahasia#123', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function outletRole(User $u, Outlet $o, string $role): void
    {
        DB::table('user_outlet_roles')->insert(['user_id' => $u->id, 'outlet_id' => $o->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---- gerbang tetap ketat bila tidak aktif ----

    public function test_gate_stays_closed_without_the_flag_or_in_production(): void
    {
        config(['review.open_login' => false]);
        foreach (['/staff/login', '/pos/login', '/admin'] as $url) {
            $this->get($url)->assertNotFound();
        }

        config(['review.open_login' => true]);
        $this->app['env'] = 'production';
        foreach (['/staff/login', '/pos/login', '/admin'] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_login_pages_open_without_a_token_but_other_pos_pages_stay_gated(): void
    {
        $this->get('/staff/login')->assertOk()->assertInertia(fn (Assert $p) => $p->where('step', 'credential')->where('company.name', 'CBMS'));
        $this->get('/pos/login')->assertOk()->assertInertia(fn (Assert $p) => $p->where('step', 'credential')->where('outlet.id', null)->where('kasirs', []));
        $this->get('/admin')->assertRedirect(route('staff.login'));

        $this->get('/pos')->assertNotFound();
        $this->get('/pos/dashboard')->assertNotFound();
        $this->get('/pos/spv')->assertNotFound();
    }

    // ---- staf: PT ditentukan dari akun ----

    public function test_staff_login_without_token_picks_the_company_from_the_account_and_sets_its_cookie(): void
    {
        $response = $this->post('/staff/login/credential', ['username' => 'admin', 'password' => 'Rahasia#123']);

        $response->assertRedirect();
        $this->assertAuthenticatedAs($this->admin);
        $response->assertCookie('company_device_token', 'tok-holding');
    }

    public function test_a_cookie_from_another_company_is_replaced_by_the_account_company(): void
    {
        $spv = $this->makeUser('spvproduksi', 'spv_produksi', $this->produksi);
        config(['review.demo_face_bypass' => true]);       // SPV Produksi demo tanpa wajah

        $response = $this->withCookie('company_device_token', 'tok-holding')
            ->post('/staff/login/credential', ['username' => 'spvproduksi', 'password' => 'Rahasia#123']);

        $this->assertAuthenticatedAs($spv);
        $response->assertCookie('company_device_token', 'tok-produksi');
    }

    public function test_face_step_still_applies_and_survives_the_redirect_with_the_new_cookie(): void
    {
        $this->makeUser('spvproduksi', 'spv_produksi', $this->produksi);   // flag demo mati → wajib wajah

        $response = $this->post('/staff/login/credential', ['username' => 'spvproduksi', 'password' => 'Rahasia#123']);
        $response->assertRedirect(route('staff.login'));
        $this->assertGuest();
        $response->assertCookie('company_device_token', 'tok-produksi');

        $this->withSession(session()->all())->withCookie('company_device_token', 'tok-produksi')->get('/staff/login')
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

    // ---- kasir / SPV: outlet ditentukan dari username ----

    public function test_daily_credential_username_resolves_the_outlet_without_a_token(): void
    {
        ['credential' => $cred, 'password' => $pass] = app(DailyCredentialGenerator::class)->generateFor($this->outletB);
        $this->assertSame('terban-'.now()->format('md'), $cred->username);

        $response = $this->post('/pos/login/credential', ['username' => $cred->username, 'password' => $pass]);

        $response->assertRedirect(route('pos.login'));
        $response->assertCookie('device_token', 'tok-b');
        $this->assertSame('kasir', session('pos_login.role'));

        $this->withSession(session()->all())->withCookie('device_token', 'tok-b')->get('/pos/login')
            ->assertInertia(fn (Assert $p) => $p->where('outlet.name', 'Terban')->where('step', 'select'));
    }

    public function test_a_cookie_from_another_outlet_is_switched_by_the_credential(): void
    {
        ['credential' => $cred, 'password' => $pass] = app(DailyCredentialGenerator::class)->generateFor($this->outletB);

        $response = $this->withCookie('device_token', 'tok-a')
            ->post('/pos/login/credential', ['username' => $cred->username, 'password' => $pass]);

        $response->assertCookie('device_token', 'tok-b');
        $this->assertSame('kasir', session('pos_login.role'));
    }

    public function test_pos_front_door_spv_goes_to_their_region_and_only_test_accounts_skip_the_face(): void
    {
        config(['review.demo_face_bypass' => true]);
        $real = $this->makeUser('spv1', 'spv_regional', $this->holding);
        $test = $this->makeUser('tes.spv', 'spv_regional', $this->holding);
        $this->outletRole($real, $this->outletA, 'spv_regional');
        $this->outletRole($test, $this->outletB, 'spv_regional');

        // spv1 (akun sebenarnya): outlet wilayahnya terdeteksi, tetapi langkah wajah tetap wajib
        $r1 = $this->post('/pos/login/credential', ['username' => 'spv1', 'password' => 'Rahasia#123']);
        $r1->assertCookie('device_token', 'tok-a');
        $this->assertSame('spv', session('pos_login.role'));
        $this->assertNull(session('spv_session.active'));

        // tes.spv (akun uji): langsung aktif tanpa wajah di outlet Wilayah 2
        $this->flushSession();
        $r2 = $this->post('/pos/login/credential', ['username' => 'tes.spv', 'password' => 'Rahasia#123']);
        $r2->assertCookie('device_token', 'tok-b');
        $this->assertTrue((bool) session('spv_session.active'));
    }

    public function test_bad_pos_credentials_without_a_token_are_rejected(): void
    {
        $this->post('/pos/login/credential', ['username' => 'kotabaru-0000', 'password' => '123456'])->assertSessionHasErrors('password');
        $this->assertNull(session('pos_login.role'));
    }
}
