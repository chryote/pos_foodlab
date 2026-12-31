<?php

namespace Tests\Feature;

use App\Filament\Resources\AttendanceLogs\AttendanceLogResource;
use App\Filament\Resources\AttendanceLogs\Pages\ListAttendanceLogs;
use App\Models\AttendanceLog;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\Document;
use App\Models\Employee;
use App\Models\FaceEnrollment;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Sdm\PayrollService;
use App\Support\PrivateFileUrl;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AbsensiTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $kasir;

    private string $token = 'tok-absensi';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));

        Storage::fake('local');
        Storage::fake('public');
        PrivateFileUrl::install();

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Outlet Sudirman']);

        $this->admin = User::create(['name' => 'Admin Pusat', 'username' => 'admin.pusat', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->kasir = User::create(['name' => 'Kasir Pagi', 'username' => 'kasir.pagi', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);

        DeviceProvisioning::create([
            'outlet_id' => $this->outlet->id,
            'device_token' => $this->token,
            'provisioned_by' => $this->admin->id,
            'provisioned_at' => now(),
            'status' => 'aktif',
        ]);
    }

    public function test_kasir_can_check_in_with_photo_without_face_detection_model(): void
    {
        $response = $this->withSession([
            'pos_outlet_id' => $this->outlet->id,
            'pos_login.role' => 'kasir',
            'pos_login.credential_verified_at' => now()->toIso8601String(),
            'pos_login.pin_verified_at' => now()->toIso8601String(),
        ])->post('/pos/login/face?device_token='.$this->token, [
            'user_id' => $this->kasir->id,
            'photo' => UploadedFile::fake()->image('checkin.png', 640, 480),
        ]);

        $response->assertRedirect(route('pos.login'));
        $this->assertArrayHasKey($this->kasir->id, session('pos_login.checked_in_staff'));

        $log = AttendanceLog::where('user_id', $this->kasir->id)->firstOrFail();
        $this->assertSame('photo', $log->method);
        $this->assertSame('menunggu', $log->verification_status);
        $this->assertSame($this->outlet->id, $log->outlet_id);
        $this->assertStringEndsWith('.jpg', (string) $log->photo_path);
        Storage::disk('local')->assertExists($log->photo_path);

        $doc = Document::where('documentable_type', AttendanceLog::class)->where('documentable_id', $log->id)->firstOrFail();
        $this->assertSame($log->photo_path, $doc->path);
        $this->assertStringContainsString('/foto?', (string) $log->photoUrl());
    }

    public function test_pos_spv_can_check_in_with_photo_at_another_outlet(): void
    {
        $otherOutlet = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Outlet Sudirman 2',
        ]);
        $spv = User::create([
            'name' => 'SPV Regional',
            'username' => 'spv.regional',
            'password' => 'secret',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $spv->id,
            'outlet_id' => $otherOutlet->id,
            'role' => 'spv_regional',
            'is_active' => true,
        ]);

        $response = $this->withSession([
            'pos_outlet_id' => $otherOutlet->id,
            'pos_login.role' => 'spv',
            'pos_login.spv_user_id' => $spv->id,
            'pos_login.credential_verified_at' => now()->toIso8601String(),
        ])->post('/pos/login/face', [
            'photo' => UploadedFile::fake()->image('spv-checkin.png', 640, 480),
        ]);

        $response->assertRedirect(route('pos.spv.dashboard'));
        $this->assertTrue(session('spv_session.active'));

        $log = AttendanceLog::where('user_id', $spv->id)->firstOrFail();
        $this->assertSame($otherOutlet->id, $log->outlet_id);
        $this->assertSame('photo', $log->method);
        $this->assertStringEndsWith('.jpg', (string) $log->photo_path);
        Storage::disk('local')->assertExists($log->photo_path);
    }

    public function test_staff_and_spv_can_check_in_with_photo(): void
    {
        $produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi']);
        $staff = User::create(['name' => 'SPV Produksi', 'username' => 'spv.prod', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $staff->id,
            'company_id' => $produksi->id,
            'role' => 'spv_produksi',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withSession([
            'staff_login.user_id' => $staff->id,
            'staff_login.company_id' => $produksi->id,
            'staff_login.credential_verified_at' => now()->toIso8601String(),
        ])->post('/staff/login/face', [
            'photo' => UploadedFile::fake()->image('staff.jpg'),
        ])->assertRedirect(route('filament.admin.pages.dashboard'));

        $log = AttendanceLog::where('user_id', $staff->id)->firstOrFail();
        $this->assertSame($produksi->id, $log->company_id);
        $this->assertSame('photo', $log->method);
        Storage::disk('local')->assertExists($log->photo_path);
    }

    public function test_absensi_menu_is_under_sdm_and_restricted_to_admin_pusat(): void
    {
        $this->assertSame('SDM', AttendanceLogResource::getNavigationGroup());
        $this->assertSame('Absensi', AttendanceLogResource::getNavigationLabel());

        $this->actingAs($this->admin);
        $this->assertTrue(AttendanceLogResource::shouldRegisterNavigation());
        $this->assertTrue(AttendanceLogResource::canViewAny());
        $this->assertFalse(AttendanceLogResource::canCreate());

        foreach (['manajer_holding'] as $role) {
            $u = User::create(['name' => $role, 'username' => $role, 'password' => 'secret', 'is_active' => true]);
            DB::table('user_company_roles')->insert([
                'user_id' => $u->id,
                'company_id' => $this->holding->id,
                'role' => $role,
                'is_active' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->actingAs($u);
            $this->assertTrue(AttendanceLogResource::shouldRegisterNavigation(), $role);
            $this->assertTrue(AttendanceLogResource::canViewAny(), $role);
        }

        foreach (['owner', 'spv_produksi'] as $role) {
            $u = User::create(['name' => $role, 'username' => $role, 'password' => 'secret', 'is_active' => true]);
            DB::table('user_company_roles')->insert([
                'user_id' => $u->id,
                'company_id' => $this->holding->id,
                'role' => $role,
                'is_active' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->actingAs($u);
            $this->assertFalse(AttendanceLogResource::shouldRegisterNavigation(), $role);
            $this->assertFalse(AttendanceLogResource::canViewAny(), $role);
        }
    }

    public function test_admin_can_compare_photos_and_approve_or_flag_attendance_in_absensi_menu(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);

        // Admin mendaftarkan foto referensi di Akun Pengguna (Daftar Wajah)
        $this->post(route('pos.dev.enroll-face.store'), [
            'user_id' => $this->kasir->id,
            'photo' => UploadedFile::fake()->image('referensi.jpg'),
        ])->assertSessionHas('success');

        $enrollment = FaceEnrollment::where('user_id', $this->kasir->id)->firstOrFail();

        // Kasir check-in dengan foto
        Storage::disk('local')->put('attendance/checkin-1.jpg', 'img1');
        Storage::disk('local')->put('attendance/checkin-2.jpg', 'img2');

        $validLog = AttendanceLog::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now(),
            'method' => 'photo',
            'photo_path' => 'attendance/checkin-1.jpg',
            'verification_status' => 'menunggu',
        ]);

        $flaggedLog = AttendanceLog::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subDay(),
            'method' => 'photo',
            'photo_path' => 'attendance/checkin-2.jpg',
            'verification_status' => 'menunggu',
        ]);

        Document::create([
            'disk' => 'public',
            'path' => 'attendance/unrelated.jpg',
            'original_name' => 'unrelated.jpg',
            'visibility' => 'public',
            'collection' => 'attendance',
            'documentable_type' => $validLog->getMorphClass(),
            'documentable_id' => $validLog->id,
        ]);
        Document::create([
            'disk' => 'local',
            'path' => 'attendance/checkin-1.jpg',
            'original_name' => 'checkin-1.jpg',
            'visibility' => 'private',
            'collection' => 'attendance',
            'documentable_type' => $validLog->getMorphClass(),
            'documentable_id' => $validLog->id,
        ]);

        $this->assertSame('2', AttendanceLogResource::getNavigationBadge());

        // Admin memeriksa dan menandai Sesuai / Tidak Sesuai di menu Absensi
        Livewire::test(ListAttendanceLogs::class)
            ->assertCanSeeTableRecords([$validLog, $flaggedLog])
            ->assertSee('attendance%2Fcheckin-1.jpg', false)
            ->callAction(TestAction::make('approve')->table($validLog))
            ->callAction(TestAction::make('flag')->table($flaggedLog), data: ['review_note' => 'Foto tidak menunjukkan wajah pegawai'])
            ->assertHasNoFormErrors();

        $validLog->refresh();
        $flaggedLog->refresh();

        $this->assertSame('sesuai', $validLog->verification_status);
        $this->assertSame($this->admin->id, $validLog->verified_by);
        $this->assertNotNull($validLog->reviewed_at);

        $this->assertSame('tidak_sesuai', $flaggedLog->verification_status);
        $this->assertSame('Foto tidak menunjukkan wajah pegawai', $flaggedLog->review_note);
        $this->assertNull(AttendanceLogResource::getNavigationBadge());

        // Payroll tidak menghitung absensi yang ditandai tidak_sesuai
        $employee = Employee::create([
            'user_id' => $this->kasir->id,
            'company_id' => $this->penjualan->id,
            'base_salary' => 2500000,
            'joined_at' => now()->subMonths(6)->toDateString(),
            'employment_type' => 'tetap',
            'status' => 'aktif',
        ]);

        $dates = app(PayrollService::class)->hadirDates($employee, now()->subDays(5), now()->endOfDay());
        $this->assertSame([now()->toDateString()], $dates);
    }
}
