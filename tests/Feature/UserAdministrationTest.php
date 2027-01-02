<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Sdm\UserAdministrationService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Administrasi akun oleh Admin Pusat: buat, ubah peran, aktif/nonaktif, reset password, beserta pengamannya. */
class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $produksi;

    private Company $penjualan;

    private User $admin;

    private UserAdministrationService $svc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel('admin');

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);

        $this->admin = $this->makeAdmin('admin');
        $this->svc = app(UserAdministrationService::class);
    }

    private function makeAdmin(string $username): User
    {
        $u = User::create(['name' => ucfirst($username), 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $this->holding->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function newUserData(array $override = []): array
    {
        return array_merge([
            'name' => 'Siti Aminah',
            'username' => 'siti.aminah',
            'email' => null,
            'company_roles' => [['role' => 'spv_produksi', 'company_id' => $this->produksi->id]],
            'outlet_roles' => [],
        ], $override);
    }

    public function test_create_makes_account_with_roles_hashed_temporary_password_and_forced_change(): void
    {
        [$user, $password] = $this->svc->create($this->newUserData(), $this->admin);

        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertTrue((bool) $user->fresh()->must_change_password);
        $this->assertTrue((bool) $user->fresh()->is_active);
        $this->assertDatabaseHas('user_company_roles', ['user_id' => $user->id, 'role' => 'spv_produksi', 'company_id' => $this->produksi->id]);
        $this->assertGreaterThanOrEqual(8, strlen($password));

        $log = ActivityLog::where('action', 'user.created')->firstOrFail();
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertStringNotContainsString($password, json_encode($log->toArray()));   // password tidak bocor ke log
    }

    public function test_temporary_passwords_are_random(): void
    {
        $this->assertNotSame($this->svc->generatePassword(), $this->svc->generatePassword());
    }

    public function test_create_rejects_duplicate_invalid_username_missing_roles_and_wrong_company_type(): void
    {
        $this->svc->create($this->newUserData(), $this->admin);

        foreach ([
            [['username' => 'SITI.AMINAH'], 'sudah dipakai'],                                                         // dobel (case-insensitive)
            [['username' => 'siti aminah'], 'hanya boleh huruf kecil'],                                               // spasi
            [['username' => 'ab'], 'hanya boleh huruf kecil'],                                                        // terlalu pendek
            [['username' => 'baru.user', 'company_roles' => [], 'outlet_roles' => []], 'minimal satu peran'],         // tanpa peran
            [['username' => 'baru.user', 'company_roles' => [['role' => 'spv_produksi', 'company_id' => $this->holding->id]]], 'hanya bisa ditempatkan'],   // peran di PT salah
            [['username' => 'baru.user', 'company_roles' => [['role' => 'dewa', 'company_id' => $this->holding->id]]], 'tidak valid'],
        ] as [$override, $message]) {
            try {
                $this->svc->create($this->newUserData($override), $this->admin);
                $this->fail('Seharusnya ditolak: '.json_encode($override));
            } catch (RuntimeException $e) {
                $this->assertStringContainsStringIgnoringCase($message, $e->getMessage());
            }
        }

        $this->assertSame(1, User::where('username', '!=', 'admin')->count());      // tidak ada akun setengah jadi
    }

    public function test_update_changes_data_and_syncs_roles_with_before_after_in_the_log(): void
    {
        [$user] = $this->svc->create($this->newUserData(), $this->admin);
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Merdeka']);

        $this->svc->update($user, $this->newUserData([
            'name' => 'Siti A.',
            'username' => 'siti.a',
            'company_roles' => [['role' => 'spv_packing', 'company_id' => Company::create(['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing'])->id]],
            'outlet_roles' => [['role' => 'kasir', 'outlet_id' => $outlet->id]],
        ]), $this->admin);

        $user = $user->fresh();
        $this->assertSame('siti.a', $user->username);
        $this->assertDatabaseMissing('user_company_roles', ['user_id' => $user->id, 'role' => 'spv_produksi']);
        $this->assertDatabaseHas('user_company_roles', ['user_id' => $user->id, 'role' => 'spv_packing']);
        $this->assertDatabaseHas('user_outlet_roles', ['user_id' => $user->id, 'role' => 'kasir', 'outlet_id' => $outlet->id]);

        $props = ActivityLog::where('action', 'user.updated')->firstOrFail()->properties;
        $this->assertStringContainsString('SPV Produksi', json_encode($props['peran_sebelum']));
        $this->assertStringContainsString('SPV Packing', json_encode($props['peran_sesudah']));
    }

    public function test_cannot_remove_the_last_active_admin_pusat_role_or_deactivate_them(): void
    {
        // Mengubah satu-satunya admin menjadi bukan admin → ditolak dan dibatalkan.
        try {
            $this->svc->update($this->admin, $this->newUserData([
                'name' => 'Admin', 'username' => 'admin',
                'company_roles' => [['role' => 'owner', 'company_id' => $this->holding->id]],
            ]), $this->admin);
            $this->fail('Seharusnya ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Admin Pusat', $e->getMessage());
        }
        $this->assertDatabaseHas('user_company_roles', ['user_id' => $this->admin->id, 'role' => 'admin_pusat']);   // rollback

        // Admin kedua → barulah admin pertama boleh dinonaktifkan oleh admin kedua.
        $second = $this->makeAdmin('admin2');
        $this->svc->setActive($this->admin, false, $second);
        $this->assertFalse((bool) $this->admin->fresh()->is_active);

        // ...tetapi admin terakhir yang tersisa tidak boleh dinonaktifkan siapa pun.
        $third = User::create(['name' => 'Op', 'username' => 'op', 'password' => 'secret', 'is_active' => true]);
        try {
            $this->svc->setActive($second, false, $third);
            $this->fail('Seharusnya ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Admin Pusat', $e->getMessage());
        }
        $this->assertTrue((bool) $second->fresh()->is_active);
    }

    public function test_cannot_deactivate_own_account(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('akun Anda sendiri');

        $this->svc->setActive($this->admin, false, $this->admin);
    }

    public function test_deactivate_and_reactivate_are_logged(): void
    {
        [$user] = $this->svc->create($this->newUserData(), $this->admin);

        $this->svc->setActive($user, false, $this->admin);
        $this->assertFalse((bool) $user->fresh()->is_active);

        $this->svc->setActive($user, true, $this->admin);
        $this->assertTrue((bool) $user->fresh()->is_active);

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.deactivated']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.activated']);
    }

    public function test_reset_password_invalidates_the_old_one_and_forces_change(): void
    {
        [$user, $first] = $this->svc->create($this->newUserData(), $this->admin);
        $user->forceFill(['must_change_password' => false])->save();

        $new = $this->svc->resetPassword($user, $this->admin);

        $user = $user->fresh();
        $this->assertFalse(Hash::check($first, $user->password));
        $this->assertTrue(Hash::check($new, $user->password));
        $this->assertTrue((bool) $user->must_change_password);
        $this->assertNull($user->password_changed_at);
        $this->assertStringNotContainsString($new, json_encode(ActivityLog::where('action', 'user.password_reset')->firstOrFail()->toArray()));
    }

    public function test_only_admin_pusat_can_open_user_administration(): void
    {
        $this->actingAs($this->admin);
        $this->assertTrue(UserResource::canViewAny());
        $this->assertTrue(UserResource::canCreate());
        $this->assertFalse(UserResource::canDelete($this->admin));      // akun tidak dihapus

        foreach (['manajer_holding' => $this->holding] as $role => $company) {
            $u = User::create(['name' => $role, 'username' => $role, 'password' => 'secret', 'is_active' => true]);
            DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

            $this->actingAs($u);
            $this->assertTrue(UserResource::canViewAny(), $role);
            $this->assertTrue(UserResource::canCreate(), $role);
        }

        foreach (['owner' => $this->holding, 'spv_produksi' => $this->produksi] as $role => $company) {
            $u = User::create(['name' => $role, 'username' => $role, 'password' => 'secret', 'is_active' => true]);
            DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $company->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

            $this->actingAs($u);
            $this->assertFalse(UserResource::canViewAny(), $role);
            $this->assertFalse(UserResource::canCreate(), $role);
        }
    }

    public function test_filament_form_creates_an_account_end_to_end(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Budi Packing',
                'username' => 'budi.packing',
                'company_roles' => [['role' => 'spv_produksi', 'company_id' => $this->produksi->id]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::where('username', 'budi.packing')->firstOrFail();
        $this->assertTrue((bool) $created->must_change_password);
        $this->assertDatabaseHas('user_company_roles', ['user_id' => $created->id, 'role' => 'spv_produksi']);
    }

    public function test_filament_form_rejects_bad_username_format(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'X', 'username' => 'Nama Dengan Spasi', 'company_roles' => [['role' => 'spv_produksi', 'company_id' => $this->produksi->id]]])
            ->call('create')
            ->assertHasFormErrors(['username']);
    }

    public function test_list_renders_outlet_employee_accounts_with_area_kota_photo_and_outlet_picker(): void
    {
        $this->actingAs($this->admin);
        config()->set('erp_sync.url', 'http://localhost:8000');
        config()->set('erp_sync.photo_url', 'http://localhost:8080');

        $outlet = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Merdeka',
            'area' => 'Jawa Barat',
            'city_name' => 'Kota Bandung',
            'is_active' => true,
        ]);

        $outletUser = User::create([
            'name' => 'Crew Merdeka',
            'username' => 'crew.merdeka',
            'password' => '123456789',
            'is_active' => true,
        ]);
        Employee::create([
            'erp_id' => 9001,
            'user_id' => $outletUser->id,
            'company_id' => $this->penjualan->id,
            'employee_type' => 'outlet',
            'name' => 'Crew Merdeka',
            'photo_url' => 'http://localhost:8000/storage/employees/pas_foto/crew.jpg',
            'employment_type' => 'paruh_waktu',
            'employment_status_name' => 'Pegawai Harian',
            'daily_payroll_amount' => 110000,
            'base_salary' => 110000,
            'joined_at' => now()->toDateString(),
            'status' => 'aktif',
        ]);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$outletUser])
            ->assertCanNotSeeTableRecords([$this->admin])
            ->assertDontSee("/admin/akun-pengguna/{$outletUser->id}/edit")
            ->assertSee('No')
            ->assertSee('Nama')
            ->assertSee('Area')
            ->assertSee('Kota')
            ->assertSee('Foto')
            ->assertSee('Outlet')
            ->assertSee('Crew Merdeka')
            ->assertSee('http://localhost:8080/storage/employees/pas_foto/crew.jpg')
            ->assertDontSee('http://localhost:8000/storage/employees/pas_foto/crew.jpg')
            ->set("selectedOutlets.{$outletUser->id}", (string) $outlet->id)
            ->set("selectedShifts.{$outletUser->id}", '2')
            ->assertSee('Jawa Barat')
            ->assertSee('Kota Bandung')
            ->callTableAction('saveOutlet', $outletUser)
            ->assertNotified();

        $this->assertDatabaseHas('user_outlet_roles', [
            'user_id' => $outletUser->id,
            'outlet_id' => $outlet->id,
            'role' => 'kasir',
            'shift' => 2,
            'is_active' => 1,
        ]);
    }

    public function test_list_resolves_relative_employee_photo_paths_with_the_photo_base_url(): void
    {
        $this->actingAs($this->admin);
        config()->set('erp_sync.url', 'http://localhost:8000');
        config()->set('erp_sync.photo_url', 'http://localhost:8080');

        $user = User::create([
            'name' => 'Crew Foto',
            'username' => 'crew.foto',
            'password' => '123456789',
            'is_active' => true,
        ]);
        Employee::create([
            'erp_id' => 9002,
            'user_id' => $user->id,
            'company_id' => $this->penjualan->id,
            'employee_type' => 'outlet',
            'name' => 'Crew Foto',
            'photo_url' => '/storage/employees/pas_foto/crew.jpg',
            'employment_type' => 'paruh_waktu',
            'employment_status_name' => 'Pegawai Harian',
            'daily_payroll_amount' => 110000,
            'base_salary' => 110000,
            'joined_at' => now()->toDateString(),
            'status' => 'aktif',
        ]);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$user])
            ->assertSee('http://localhost:8080/storage/employees/pas_foto/crew.jpg')
            ->assertDontSee('http://localhost:8000/storage/employees/pas_foto/crew.jpg');
    }

    public function test_admin_can_assign_and_update_outlet_shift_1_and_2_on_akun_pengguna(): void
    {
        $this->actingAs($this->admin);
        $outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Gejayan']);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Kasir Pagi',
                'username' => 'kasir.shift1',
                'outlet_roles' => [
                    ['role' => 'kasir', 'outlet_id' => $outlet->id, 'shift' => 1],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::where('username', 'kasir.shift1')->firstOrFail();
        $this->assertDatabaseHas('user_outlet_roles', [
            'user_id' => $created->id,
            'outlet_id' => $outlet->id,
            'role' => 'kasir',
            'shift' => 1,
        ]);

        Livewire::test(EditUser::class, ['record' => $created->getRouteKey()])
            ->fillForm([
                'outlet_roles' => [
                    ['role' => 'barista', 'outlet_id' => $outlet->id, 'shift' => 2],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('user_outlet_roles', [
            'user_id' => $created->id,
            'outlet_id' => $outlet->id,
            'role' => 'barista',
            'shift' => 2,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tidak valid');

        $this->svc->create($this->newUserData([
            'username' => 'kasir.badshift',
            'company_roles' => [],
            'outlet_roles' => [['role' => 'kasir', 'outlet_id' => $outlet->id, 'shift' => 3]],
        ]), $this->admin);
    }
}
