<?php

namespace Tests\Feature;

use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\ActivityLog;
use App\Models\AttendanceLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDailyPin;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Sdm\EmployeePinService;
use App\Support\PrivateFileUrl;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

class EmployeeDailyPinTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $kasir;

    private Employee $kasirEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        config(['review.demo_face_bypass' => false]);

        Storage::fake('local');
        Storage::fake('public');
        PrivateFileUrl::install();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Kotabaru',
            'shared_username' => 'kotabaru.pos',
            'shared_password' => 'Booth#123',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin Pusat',
            'username' => 'admin.pusat',
            'password' => 'secret',
            'is_active' => true,
        ]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $this->holding->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->kasir = User::create([
            'name' => 'Kasir Pagi',
            'username' => 'kasir.pagi',
            'password' => 'secret',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'role' => 'kasir',
            'is_active' => true,
        ]);
        $this->kasirEmployee = Employee::create([
            'user_id' => $this->kasir->id,
            'company_id' => $this->penjualan->id,
            'employment_type' => 'paruh_waktu',
            'base_salary' => 1800000,
            'joined_at' => now()->subMonths(3)->toDateString(),
            'status' => 'aktif',
        ]);
    }

    public function test_daily_command_generates_pins_for_active_employees_and_logs_creation(): void
    {
        $inactiveUser = User::create(['name' => 'Nonaktif', 'username' => 'nonaktif', 'password' => 'secret', 'is_active' => true]);
        Employee::create([
            'user_id' => $inactiveUser->id,
            'company_id' => $this->penjualan->id,
            'employment_type' => 'tetap',
            'base_salary' => 2000000,
            'joined_at' => now()->subYear()->toDateString(),
            'status' => 'nonaktif',
        ]);

        $this->artisan('pos:generate-employee-pins')
            ->expectsOutputToContain('1 pegawai')
            ->assertSuccessful();

        $pinRecord = EmployeeDailyPin::where('employee_id', $this->kasirEmployee->id)->firstOrFail();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pinRecord->pin);
        $this->assertTrue(Hash::check($pinRecord->pin, $pinRecord->pin_hash));
        $this->assertNull($pinRecord->generated_by);
        $this->assertSame(0, EmployeeDailyPin::where('user_id', $inactiveUser->id)->count());

        $log = ActivityLog::where('action', 'attendance.pin_generated')->firstOrFail();
        $this->assertNull($log->user_id);
        $this->assertStringContainsString($this->kasir->name, $log->description);
        $this->assertStringNotContainsString($pinRecord->pin, $log->description);
        $this->assertSame('scheduler', $log->properties['source']);

        // Running again without --force skips existing today's PIN.
        $originalPin = $pinRecord->pin;
        $this->artisan('pos:generate-employee-pins')
            ->expectsOutputToContain('0 pegawai (dilewati: 1)')
            ->assertSuccessful();
        $this->assertSame($originalPin, $pinRecord->fresh()->pin);

        // Running with --force rotates today's PIN.
        $this->artisan('pos:generate-employee-pins --force')
            ->expectsOutputToContain('1 pegawai (dilewati: 0)')
            ->assertSuccessful();
        $this->assertSame(2, ActivityLog::where('action', 'attendance.pin_generated')->count());
    }

    public function test_admin_can_generate_pin_on_demand_at_admin_employees_and_view_audit_log(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$this->kasirEmployee])
            ->callAction(TestAction::make('generatePin')->table($this->kasirEmployee))
            ->assertHasNoActionErrors();

        $pinRecord = EmployeeDailyPin::where('employee_id', $this->kasirEmployee->id)->firstOrFail();
        $this->assertSame($this->admin->id, $pinRecord->generated_by);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pinRecord->pin);

        $creationLog = ActivityLog::where('action', 'attendance.pin_generated')->firstOrFail();
        $this->assertSame($this->admin->id, $creationLog->user_id);
        $this->assertSame('manual', $creationLog->properties['source']);
        $this->assertStringContainsString($this->kasir->name, $creationLog->description);
        $this->assertStringNotContainsString($pinRecord->pin, $creationLog->description);

        // Admin can also generate for all active employees via header action.
        Livewire::test(ListEmployees::class)
            ->callAction('generateAllPins', data: ['overwrite' => true])
            ->assertHasNoActionErrors();

        $this->assertSame(2, ActivityLog::where('action', 'attendance.pin_generated')->count());

        // Activity logs table shows the audit entries.
        Livewire::test(ListActivityLogs::class)
            ->assertCanSeeTableRecords(ActivityLog::all());
    }

    public function test_kasir_must_input_valid_pin_before_taking_attendance_photo_and_submissions_are_audited(): void
    {
        ['pin' => $pin] = app(EmployeePinService::class)->generateFor($this->kasirEmployee, $this->admin, 'manual');

        // Step 1: outlet credential
        $this->post('/pos/login/credential', [
            'username' => 'kotabaru.pos',
            'password' => 'Booth#123',
        ])->assertRedirect(route('pos.login'));

        // Step 2: pick kasir -> advances to 'pin' (not 'face')
        $this->withSession(session()->all())
            ->post('/pos/login/kasir', ['kasir_id' => $this->kasir->id])
            ->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $page) => $page->where('step', 'pin')->where('selectedKasir.id', $this->kasir->id));

        // Cannot bypass PIN and post attendance photo directly
        $this->withSession(session()->all())
            ->post('/pos/login/face', [
                'photo' => UploadedFile::fake()->image('checkin.png', 640, 480),
            ])
            ->assertForbidden();
        $this->assertSame(0, AttendanceLog::count());

        // Wrong PIN is rejected and audited as attendance.pin_failed
        $wrongPin = $pin === '111111' ? '222222' : '111111';
        $this->withSession(session()->all())
            ->post('/pos/login/pin', ['pin' => $wrongPin])
            ->assertSessionHasErrors('pin');

        $this->assertNull(session('pos_login.pin_verified_at'));
        $failedLog = ActivityLog::where('action', 'attendance.pin_failed')->firstOrFail();
        $this->assertSame($this->kasir->id, $failedLog->user_id);
        $this->assertSame('invalid_pin', $failedLog->properties['reason']);

        // Correct PIN passes, advances to 'face', and audits attendance.pin_submitted
        $this->withSession(session()->all())
            ->post('/pos/login/pin', ['pin' => $pin])
            ->assertRedirect(route('pos.login'))
            ->assertSessionHasNoErrors();

        $this->assertNotNull(session('pos_login.pin_verified_at'));
        $submittedLog = ActivityLog::where('action', 'attendance.pin_submitted')->firstOrFail();
        $this->assertSame($this->kasir->id, $submittedLog->user_id);
        $this->assertSame($this->outlet->id, $submittedLog->properties['outlet_id']);
        $this->assertStringNotContainsString($pin, $submittedLog->description);

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $page) => $page->where('step', 'face'));

        // Now taking attendance photo succeeds
        $this->withSession(session()->all())
            ->post('/pos/login/face', [
                'photo' => UploadedFile::fake()->image('checkin.png', 640, 480),
            ])
            ->assertRedirect(route('pos.login'));

        $this->assertSame(1, AttendanceLog::where('user_id', $this->kasir->id)->count());
        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $page) => $page->where('step', 'checklist'));
    }

    public function test_spv_front_door_login_also_requires_pin_before_attendance_photo(): void
    {
        $spv = User::create([
            'name' => 'SPV Regional 1',
            'username' => 'spv.satu',
            'password' => 'Rahasia#123',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $spv->id,
            'outlet_id' => $this->outlet->id,
            'role' => 'spv_regional',
            'is_active' => true,
        ]);
        $spvEmployee = Employee::create([
            'user_id' => $spv->id,
            'company_id' => $this->penjualan->id,
            'employment_type' => 'tetap',
            'base_salary' => 6500000,
            'joined_at' => now()->subYear()->toDateString(),
            'status' => 'aktif',
        ]);

        ['pin' => $pin] = app(EmployeePinService::class)->generateFor($spvEmployee, $this->admin, 'manual');

        $this->post('/pos/login/credential', [
            'username' => 'spv.satu',
            'password' => 'Rahasia#123',
        ])->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $page) => $page->where('step', 'pin')->where('role', 'spv'));

        $this->withSession(session()->all())
            ->post('/pos/login/face', ['photo' => UploadedFile::fake()->image('spv.png')])
            ->assertForbidden();

        $this->withSession(session()->all())
            ->post('/pos/login/pin', ['pin' => $pin])
            ->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $page) => $page->where('step', 'face'));

        $this->withSession(session()->all())
            ->post('/pos/login/face', ['photo' => UploadedFile::fake()->image('spv.png')])
            ->assertRedirect(route('pos.spv.dashboard'));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $spv->id,
            'action' => 'attendance.pin_submitted',
        ]);
        $this->assertDatabaseHas('attendance_logs', [
            'user_id' => $spv->id,
            'outlet_id' => $this->outlet->id,
        ]);
    }

    public function test_pin_submission_is_rate_limited_after_five_failed_attempts(): void
    {
        ['pin' => $pin] = app(EmployeePinService::class)->generateFor($this->kasirEmployee, $this->admin, 'manual');
        $wrongPin = $pin === '111111' ? '222222' : '111111';

        $session = [
            'pos_outlet_id' => $this->outlet->id,
            'pos_login.role' => 'kasir',
            'pos_login.kasir_id' => $this->kasir->id,
            'pos_login.credential_verified_at' => now()->toIso8601String(),
        ];

        for ($i = 0; $i < 5; $i++) {
            $this->withSession($session)
                ->post('/pos/login/pin', ['pin' => $wrongPin])
                ->assertSessionHasErrors('pin');
        }

        // Even the correct PIN is blocked once locked out.
        $this->withSession($session)
            ->post('/pos/login/pin', ['pin' => $pin])
            ->assertSessionHasErrors('pin');

        $this->assertNull(session('pos_login.pin_verified_at'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.locked']);
    }

    public function test_admin_can_generate_pin_from_akun_pengguna_even_without_employee_row(): void
    {
        $outletOnlyKasir = User::create([
            'name' => 'Kasir Baru',
            'username' => 'kasir.baru',
            'password' => 'secret',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $outletOnlyKasir->id,
            'outlet_id' => $this->outlet->id,
            'role' => 'kasir',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$this->kasir, $outletOnlyKasir])
            ->callAction(TestAction::make('generatePin')->table($outletOnlyKasir))
            ->assertHasNoActionErrors();

        $pinRecord = EmployeeDailyPin::where('user_id', $outletOnlyKasir->id)->firstOrFail();
        $this->assertNull($pinRecord->employee_id);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pinRecord->pin);

        // Header action generates PIN for both employees and outlet-only users.
        Livewire::test(ListUsers::class)
            ->callAction('generateAllPins', data: ['overwrite' => false])
            ->assertHasNoActionErrors();

        $this->assertNotNull(EmployeeDailyPin::where('user_id', $this->kasir->id)->first());

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $this->admin->id,
            'action' => 'attendance.pin_generated',
        ]);
    }

    public function test_pos_login_selector_marks_only_today_attendance_for_the_current_outlet(): void
    {
        $otherKasir = User::create([
            'name' => 'Kasir Sore',
            'username' => 'kasir.sore',
            'password' => 'secret',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $otherKasir->id,
            'outlet_id' => $this->outlet->id,
            'role' => 'kasir',
            'is_active' => true,
        ]);

        AttendanceLog::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now(),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        AttendanceLog::create([
            'user_id' => $otherKasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subDay(),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $this->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get('/pos/login')
            ->assertInertia(fn (Assert $page) => $page
                ->where('kasirs.0.id', $this->kasir->id)
                ->where('kasirs.0.checkedIn', true)
                ->where('kasirs.1.id', $otherKasir->id)
                ->where('kasirs.1.checkedIn', false));
    }

    public function test_login_photo_step_does_not_create_a_duplicate_attendance_log(): void
    {
        AttendanceLog::create([
            'user_id' => $this->kasir->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now(),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $this->withSession([
            'pos_outlet_id' => $this->outlet->id,
            'pos_login.role' => 'kasir',
            'pos_login.kasir_id' => $this->kasir->id,
            'pos_login.credential_verified_at' => now()->toIso8601String(),
            'pos_login.pin_verified_at' => now()->toIso8601String(),
        ])->post('/pos/login/face', [
            'photo' => UploadedFile::fake()->image('duplicate-checkin.png'),
        ])->assertRedirect(route('pos.login'));

        $this->assertSame(1, AttendanceLog::where('user_id', $this->kasir->id)->count());
        $this->assertNotNull(session('pos_login.face_verified_at'));
    }

    public function test_pos_can_check_in_another_active_kasir_once_with_pin_and_photo(): void
    {
        $otherKasir = User::create([
            'name' => 'Kasir Sore',
            'username' => 'kasir.sore',
            'password' => 'secret',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $otherKasir->id,
            'outlet_id' => $this->outlet->id,
            'role' => 'kasir',
            'is_active' => true,
        ]);
        $employee = Employee::create([
            'user_id' => $otherKasir->id,
            'company_id' => $this->penjualan->id,
            'employment_type' => 'paruh_waktu',
            'base_salary' => 1800000,
            'joined_at' => now()->subMonths(3)->toDateString(),
            'status' => 'aktif',
        ]);
        ['pin' => $pin] = app(EmployeePinService::class)->generateFor($employee);

        $payload = [
            'kasir_id' => $otherKasir->id,
            'pin' => $pin,
            'photo' => UploadedFile::fake()->image('other-checkin.png'),
        ];

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get('/pos')
            ->assertInertia(fn (Assert $page) => $page
                ->where('attendanceKasirs.0.id', $otherKasir->id)
                ->where('attendanceKasirs.0.checkedIn', false));

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->from('/pos')
            ->post('/pos/attendance', $payload)
            ->assertRedirect('/pos')
            ->assertSessionHas('success');

        $log = AttendanceLog::where('user_id', $otherKasir->id)->firstOrFail();
        $this->assertSame($this->outlet->id, $log->outlet_id);
        $this->assertSame('photo', $log->method);
        Storage::disk('local')->assertExists($log->photo_path);

        $this->get('/pos')
            ->assertInertia(fn (Assert $page) => $page
                ->where('attendanceKasirs.0.id', $otherKasir->id)
                ->where('attendanceKasirs.0.checkedIn', true));

        $this->from('/pos')
            ->post('/pos/attendance', [
                'kasir_id' => $otherKasir->id,
                'pin' => $pin,
                'photo' => UploadedFile::fake()->image('duplicate-checkin.png'),
            ])
            ->assertSessionHasErrors('kasir_id');

        $this->assertSame(1, AttendanceLog::where('user_id', $otherKasir->id)->count());
    }

    public function test_pos_attendance_action_rejects_a_kasir_from_another_outlet(): void
    {
        $otherOutlet = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Outlet Lain',
            'is_active' => true,
        ]);
        $otherKasir = User::create([
            'name' => 'Kasir Outlet Lain',
            'username' => 'kasir.lain',
            'password' => 'secret',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $otherKasir->id,
            'outlet_id' => $otherOutlet->id,
            'role' => 'kasir',
            'is_active' => true,
        ]);

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->from('/pos')
            ->post('/pos/attendance', [
                'kasir_id' => $otherKasir->id,
                'pin' => '123456',
                'photo' => UploadedFile::fake()->image('other-outlet.png'),
            ])
            ->assertSessionHasErrors('kasir_id');

        $this->assertDatabaseMissing('attendance_logs', ['user_id' => $otherKasir->id]);
    }
}
