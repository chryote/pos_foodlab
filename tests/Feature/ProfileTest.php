<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\EditProfile;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** Profil & ubah password, wajib-ganti-password, dan perintah penandanya. */
class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel('admin');

        $this->company = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->user = User::create(['name' => 'Budi', 'username' => 'budi', 'password' => 'LamaPass#1']);
        DB::table('user_company_roles')->insert(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employees')->insert(['user_id' => $this->user->id, 'company_id' => $this->company->id, 'employment_type' => 'tetap', 'base_salary' => 1, 'joined_at' => '2026-01-01', 'status' => 'aktif', 'no_hp' => '081234567890', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_user_can_update_name_phone_and_email_without_touching_username(): void
    {
        $this->actingAs($this->user);

        Livewire::test(EditProfile::class)
            ->fillForm(['name' => 'Budi Santoso', 'no_hp' => '0812-3456-7890', 'email' => 'budi@contoh.test'])
            ->call('save')
            ->assertHasNoFormErrors();

        $user = $this->user->fresh();
        $this->assertSame('Budi Santoso', $user->name);
        $this->assertSame('budi@contoh.test', $user->email);
        $this->assertSame('budi', $user->username);                       // identitas login tidak berubah
        $this->assertSame('0812-3456-7890', $user->employee->no_hp);     // HP tersimpan di data pegawai
        $this->assertDatabaseHas('activity_logs', ['action' => 'profile.updated', 'user_id' => $user->id]);
    }

    public function test_invalid_phone_is_rejected(): void
    {
        $this->actingAs($this->user);

        Livewire::test(EditProfile::class)
            ->fillForm(['no_hp' => 'abc!!'])
            ->call('save')
            ->assertHasFormErrors(['no_hp']);
    }

    public function test_password_change_requires_the_current_password(): void
    {
        $this->actingAs($this->user);

        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'BaruPass#2026', 'passwordConfirmation' => 'BaruPass#2026', 'currentPassword' => 'salah'])
            ->call('save')
            ->assertHasFormErrors(['currentPassword']);

        $this->assertTrue(Hash::check('LamaPass#1', $this->user->fresh()->password));
    }

    public function test_password_change_works_hashes_and_is_logged_without_leaking_the_password(): void
    {
        $this->actingAs($this->user);

        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'BaruPass#2026', 'passwordConfirmation' => 'BaruPass#2026', 'currentPassword' => 'LamaPass#1'])
            ->call('save')
            ->assertHasNoFormErrors();

        $user = $this->user->fresh();
        $this->assertTrue(Hash::check('BaruPass#2026', $user->password));
        $this->assertNotNull($user->password_changed_at);

        $log = ActivityLog::where('action', 'profile.password_changed')->firstOrFail();
        $this->assertStringNotContainsString('BaruPass', json_encode($log->toArray()));
    }

    public function test_demo_password_and_too_short_passwords_are_rejected(): void
    {
        $this->actingAs($this->user);

        foreach (['Demo@2026', 'pendek1'] as $bad) {
            Livewire::test(EditProfile::class)
                ->fillForm(['password' => $bad, 'passwordConfirmation' => $bad, 'currentPassword' => 'LamaPass#1'])
                ->call('save')
                ->assertHasFormErrors(['password']);
        }

        $this->assertTrue(Hash::check('LamaPass#1', $this->user->fresh()->password));
    }

    public function test_forced_change_blocks_saving_without_a_new_password_then_clears_flag(): void
    {
        $this->user->forceFill(['must_change_password' => true])->save();
        $this->actingAs($this->user);

        Livewire::test(EditProfile::class)
            ->fillForm(['name' => 'Budi Baru'])
            ->call('save');

        $this->assertTrue((bool) $this->user->fresh()->must_change_password);
        $this->assertSame('Budi', $this->user->fresh()->name);            // perubahan ditolak seluruhnya

        Livewire::test(EditProfile::class)
            ->fillForm(['password' => 'BaruPass#2026', 'passwordConfirmation' => 'BaruPass#2026', 'currentPassword' => 'LamaPass#1'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse((bool) $this->user->fresh()->must_change_password);
    }

    public function test_user_flagged_for_password_change_is_redirected_to_profile_from_other_panel_pages(): void
    {
        DeviceProvisioning::create(['company_id' => $this->company->id, 'device_token' => 'tok', 'provisioned_by' => $this->user->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $this->user->forceFill(['must_change_password' => true])->save();

        $this->actingAs($this->user)
            ->get('/admin?device_token=tok')
            ->assertRedirect(route('filament.admin.auth.profile'));

        $this->user->forceFill(['must_change_password' => false])->save();

        $this->actingAs($this->user)
            ->get('/admin?device_token=tok')
            ->assertOk();
    }

    public function test_artisan_command_flags_and_clears_users(): void
    {
        $other = User::create(['name' => 'Siti', 'username' => 'siti', 'password' => 'secret']);

        $this->artisan('users:require-password-change', ['username' => ['budi']])->assertSuccessful();
        $this->assertTrue((bool) $this->user->fresh()->must_change_password);
        $this->assertFalse((bool) $other->fresh()->must_change_password);

        $this->artisan('users:require-password-change', ['--all' => true, '--clear' => true])->assertSuccessful();
        $this->assertFalse((bool) $this->user->fresh()->must_change_password);

        $this->artisan('users:require-password-change')->assertFailed();   // tanpa username/--all → ditolak
    }
}

