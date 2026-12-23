<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Support\ReviewBypass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Akun uji tanpa verifikasi wajah (kasir w2.* / tes.spv) — hanya bila flag review aktif, dan hanya untuk akun terdaftar. */
class ReviewBypassTest extends TestCase
{
    use RefreshDatabase;

    private Outlet $outlet;

    private string $token = 'tok-bypass';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->outlet = Outlet::create(['company_id' => $penjualan->id, 'name' => 'A']);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir('pembuat')->id, 'provisioned_at' => now(), 'status' => 'aktif']);
    }

    private function kasir(string $username): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $u->id, 'outlet_id' => $this->outlet?->id ?? 1, 'role' => 'kasir', 'is_active' => true]);

        return $u;
    }

    private function pick(User $kasir)
    {
        return $this->withSession([
            'pos_outlet_id' => $this->outlet->id,
            'pos_login.role' => 'kasir',
            'pos_login.credential_verified_at' => now()->toIso8601String(),
            'pos_login.pin_verified_at' => now()->toIso8601String(),
        ])->post('/pos/login/face?device_token='.$this->token, ['user_id' => $kasir->id]);
    }

    public function test_listed_test_account_skips_the_face_step_when_flag_is_on(): void
    {
        config(['review.demo_face_bypass' => true]);
        $kasir = $this->kasir('w2.kasir41');

        $this->pick($kasir)->assertRedirect(route('pos.login'))->assertSessionHasNoErrors();

        $this->assertArrayHasKey($kasir->id, session('pos_login.checked_in_staff'));
        $this->assertDatabaseCount('attendance_logs', 0);       // tidak mencatat absensi palsu
    }

    public function test_regular_kasir_still_needs_face_even_with_flag_on(): void
    {
        config(['review.demo_face_bypass' => true]);

        $this->pick($this->kasir('kasir.biasa'))->assertSessionHasErrors('photo');

        $this->assertNull(session('pos_login.checked_in_staff'));
    }

    public function test_listed_test_account_is_not_bypassed_when_flag_is_off(): void
    {
        config(['review.demo_face_bypass' => false]);

        $this->pick($this->kasir('w2.kasir41'))->assertSessionHasErrors('photo');

        $this->assertNull(session('pos_login.checked_in_staff'));
        $this->assertFalse(ReviewBypass::allows(User::where('username', 'w2.kasir41')->first()));
    }

    public function test_bypass_is_never_allowed_in_production(): void
    {
        config(['review.demo_face_bypass' => true]);
        $this->app['env'] = 'production';

        $this->assertFalse(ReviewBypass::allows($this->kasir('w2.kasir41')));
    }

    public function test_review_accounts_command_creates_the_accounts_idempotently_retires_tes_kasir_and_can_deactivate(): void
    {
        // Akun lama tes.kasir (sebelum ada kasir w2.*) harus dipensiunkan, bukan dibuat ulang.
        $legacy = $this->kasir('tes.kasir');

        $this->artisan('review:test-accounts')->assertSuccessful();
        $this->artisan('review:test-accounts')->assertSuccessful();

        $spv = User::where('username', 'tes.spv')->first();
        $this->assertSame(1, User::where('username', 'tes.spv')->count());
        $this->assertTrue($spv->is_active);
        $this->assertFalse((bool) $spv->must_change_password);
        $this->assertDatabaseHas('user_company_roles', ['user_id' => $spv->id, 'role' => 'spv_regional', 'is_active' => 1]);
        $this->assertFalse($legacy->fresh()->is_active);
        $this->assertSame(0, DB::table('user_outlet_roles')->where('user_id', $legacy->id)->count());

        // Penempatan per wilayah: tes.spv hanya di 3 outlet Wilayah 2 (Depok), bukan di outlet lain.
        $region2 = Outlet::whereIn('name', ['Caturtunggal', 'Condongcatur', 'Maguwoharjo'])->pluck('id')->sort()->values()->all();
        $this->assertCount(3, $region2);
        $this->assertSame($region2, DB::table('user_outlet_roles')->where('user_id', $spv->id)->where('role', 'spv_regional')->pluck('outlet_id')->sort()->values()->all());

        // Kasir demo Wilayah 2 ikut dibuat dan ikut dinonaktifkan.
        $this->assertSame(9, User::where('username', 'like', 'w2.kasir%')->where('is_active', true)->count());

        $this->artisan('review:test-accounts --deactivate')->assertSuccessful();
        $this->assertFalse($spv->fresh()->is_active);
        $this->assertSame(0, User::where('username', 'like', 'w2.kasir%')->where('is_active', true)->count());
    }
}
