<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use App\Support\DemoOutlets;
use App\Support\ReviewBypass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 6 outlet demo dalam 2 wilayah: halaman Ringkasan Modul `/` menampilkan Wilayah 1 (wajah sungguhan) dan — hanya saat bypass
 * review menyala dan bukan production — Wilayah 2 (mode demo tanpa wajah). Penataan outlet/akun lewat `DemoOutlets::ensure()`.
 */
class OverviewTestAccountsTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $admin = User::create(['name' => 'Admin', 'username' => 'admin', 'password' => 'secret', 'is_active' => true]);

        // tiga outlet "lama" (nama alamat jalan) + akun lama
        foreach (['Jl. Merdeka No. 12', 'Jl. Sudirman No. 45', 'Jl. Diponegoro No. 8'] as $name) {
            $o = Outlet::create(['company_id' => $this->penjualan->id, 'name' => $name, 'address' => $name]);
            DeviceProvisioning::create(['outlet_id' => $o->id, 'device_token' => 'tok'.$o->id, 'provisioned_by' => $admin->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        }

        $spv1 = User::create(['name' => 'SPV 1', 'username' => 'spv1', 'password' => 'secret', 'is_active' => true]);
        $tesSpv = User::create(['name' => 'Tes SPV', 'username' => 'tes.spv', 'password' => 'secret', 'is_active' => true]);
        $tesKasir = User::create(['name' => 'Tes Kasir', 'username' => 'tes.kasir', 'password' => 'secret', 'is_active' => true]);

        foreach (Outlet::all() as $o) {
            foreach ([$spv1, $tesSpv] as $spv) {
                DB::table('user_outlet_roles')->insert(['user_id' => $spv->id, 'outlet_id' => $o->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('user_outlet_roles')->insert(['user_id' => $tesKasir->id, 'outlet_id' => $o->id, 'role' => 'kasir', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);   // akun lama: harus dipensiunkan oleh ensure()
        }
    }

    public function test_ensure_renames_old_outlets_creates_region_two_and_splits_roles_by_region(): void
    {
        $originalIds = Outlet::orderBy('id')->pluck('id')->all();
        $outlets = DemoOutlets::ensure();

        $this->assertSame(['Kotabaru', 'Terban', 'Demangan', 'Caturtunggal', 'Condongcatur', 'Maguwoharjo'], $outlets->pluck('name')->all());
        $this->assertSame($originalIds, $outlets->take(3)->pluck('id')->all());                          // outlet lama dipertahankan (riwayat tidak yatim)
        $this->assertSame('Desa Caturtunggal, Kec. Depok, Kab. Sleman', $outlets[3]->address);

        foreach ($outlets as $o) {
            $this->assertTrue(DeviceProvisioning::where('outlet_id', $o->id)->where('status', 'aktif')->exists(), "perangkat {$o->name}");
        }

        $ids = fn (string $username) => DB::table('user_outlet_roles')->join('users', 'users.id', '=', 'user_outlet_roles.user_id')
            ->where('users.username', $username)->pluck('outlet_id')->sort()->values()->all();

        $region1 = $outlets->take(3)->pluck('id')->all();
        $region2 = $outlets->slice(3)->pluck('id')->values()->all();

        $this->assertSame($region1, $ids('spv1'));                                                      // SPV Wilayah 1 hanya Wilayah 1
        $this->assertSame($region2, $ids('tes.spv'));                                                   // SPV demo hanya Wilayah 2
        $this->assertSame([], $ids('tes.kasir'), 'akun tes.kasir lama dilepas dari semua outlet');
        $this->assertFalse(User::where('username', 'tes.kasir')->first()->is_active);

        // kasir demo Wilayah 2: 3 per outlet, aktif, punya data karyawan
        foreach ([3, 4, 5] as $idx) {
            $kasirs = User::where('username', 'like', 'w2.kasir'.($idx + 1).'%')->get();
            $this->assertCount(3, $kasirs);
            $this->assertSame(3, DB::table('user_outlet_roles')->where('outlet_id', $outlets[$idx]->id)->where('role', 'kasir')->whereIn('user_id', $kasirs->pluck('id'))->count());
        }

        // idempotent
        DemoOutlets::ensure();
        $this->assertSame(6, Outlet::count());
        $this->assertSame(9, User::where('username', 'like', 'w2.kasir%')->count());
    }

    public function test_face_bypass_covers_region_two_accounts_only_when_review_mode_is_on(): void
    {
        config(['review.demo_face_bypass' => true]);

        foreach (['tes.spv', 'w2.kasir41', 'w2.kasir63'] as $username) {
            $this->assertTrue(ReviewBypass::allows(new User(['username' => $username])), $username);
        }
        foreach (['tes.kasir', 'spv1', 'rangga', 'dm.kasir11', 'admin'] as $username) {
            $this->assertFalse(ReviewBypass::allows(new User(['username' => $username])), $username);
        }

        config(['review.demo_face_bypass' => false]);
        $this->assertFalse(ReviewBypass::allows(new User(['username' => 'w2.kasir41'])));
    }

    public function test_overview_shows_two_regions_with_outlet_names_and_daily_username_by_name(): void
    {
        DemoOutlets::ensure();
        config(['review.demo_face_bypass' => true]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Wilayah 1 — Kec. Gondokusuman')
            ->assertSee('Wilayah 2 — Kec. Depok (Sleman)')
            ->assertSee('Kasir POS — Kotabaru')
            ->assertSee('Kasir POS — Maguwoharjo')
            ->assertSee('kotabaru-'.now()->format('md'))
            ->assertSee('caturtunggal-'.now()->format('md'))
            ->assertSee('spv1')
            ->assertSee('tes.spv')
            ->assertDontSee('Jl. Merdeka');
    }

    public function test_overview_password_never_goes_stale_after_the_daily_credential_is_rotated(): void
    {
        DemoOutlets::ensure();
        config(['review.demo_face_bypass' => true]);
        $outlet = Outlet::where('name', 'Caturtunggal')->first();

        $shown = function () use ($outlet): string {
            $this->get('/')->assertOk();

            return \Illuminate\Support\Facades\Cache::get('erp-overview.kasir-credential.'.$outlet->id.'.'.now()->toDateString())['password'];
        };
        $valid = fn (string $password) => \Illuminate\Support\Facades\Hash::check(
            $password,
            \App\Models\DailyCredential::where('outlet_id', $outlet->id)->where('valid_date', now()->toDateString())->value('password_hash')
        );

        $first = $shown();
        $this->assertTrue($valid($first));
        $this->assertSame($first, $shown(), 'selama kredensial tidak berubah, password yang tampil tetap sama');

        // Dirotasi (mis. `pos:generate-daily-credential`): halaman harus ikut menampilkan password yang baru.
        $this->travel(5)->seconds();
        $this->artisan('pos:generate-daily-credential '.$outlet->id)->assertSuccessful();
        $second = $shown();
        $this->assertTrue($valid($second), 'password yang tampil harus masih berlaku');
        $this->assertFalse($valid($first) && $first !== $second);
    }

    public function test_holding_section_has_manager_then_admin_followed_by_the_three_pt_supervisors_and_no_direct_login_box(): void
    {
        DemoOutlets::ensure();

        $this->get('/')->assertOk()->assertSeeInOrder([
            'Holding', 'Manajer Holding / Owner', 'Admin Pusat',
            'Perusahaan Afiliasi', 'SPV Produksi', 'SPV Packing', 'SPV Pengiriman',
            'Wilayah 1',
        ], false);
        $this->get('/')->assertDontSee('Login langsung')->assertDontSee('Pimpinan');
    }

    public function test_every_module_card_is_collapsible_and_starts_closed_with_open_close_all_buttons(): void
    {
        DemoOutlets::ensure();
        config(['review.demo_face_bypass' => true]);

        $html = $this->get('/')->assertOk()->getContent();

        preg_match_all('/<details [^>]*data-module[^>]*>/', $html, $cards);
        $this->assertGreaterThanOrEqual(12, count($cards[0]));                         // 5 pusat + 2 SPV Regional + 6 kasir = 13
        foreach ($cards[0] as $tag) {
            $this->assertSame(0, preg_match('/\sopen[\s>=]/', $tag), 'kartu harus tertutup di awal');
        }

        $this->assertSame(count($cards[0]), substr_count($html, '<summary'));
        $this->assertStringContainsString('data-toggle-all="open"', $html);
        $this->assertStringContainsString('data-toggle-all="close"', $html);
        $this->assertStringContainsString('Buka semua', $html);
    }

    public function test_region_two_is_hidden_without_review_mode_or_in_production(): void
    {
        DemoOutlets::ensure();

        config(['review.demo_face_bypass' => false]);
        $this->get('/')->assertOk()->assertSee('Wilayah 1')->assertDontSee('Wilayah 2')->assertDontSee('tes.spv')->assertDontSee('Caturtunggal');

        config(['review.demo_face_bypass' => true]);
        $this->app['env'] = 'production';
        $this->get('/')->assertOk()->assertDontSee('Wilayah 2')->assertDontSee('tes.spv');
    }
}
