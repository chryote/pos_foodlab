<?php

namespace Tests\Feature;

use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Models\AttendanceLog;
use App\Models\ClosingStock;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\PosChecklistItem;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Pos\ShiftService;
use App\Services\Sdm\UserAdministrationService;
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

class PosOutletPinAndShiftCrewTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $staff1;

    private User $staff2;

    private User $staff3;

    private User $staff4;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        config(['review.demo_face_bypass' => false]);

        Storage::fake('local');
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Kotabaru',
            'modal_awal' => 300000,
            'shared_username' => 'kotabaru.pos',
            'shared_password' => 'Booth#123',
            'is_active' => true,
        ]);
        $this->outlet->setOutletPin('654321');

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

        $this->staff1 = $this->makeOutletStaff('Rangga', 'rangga', 'kasir');
        $this->staff2 = $this->makeOutletStaff('Bima', 'bima', 'barista');
        $this->staff3 = $this->makeOutletStaff('Sari', 'sari', 'kasir');
        $this->staff4 = $this->makeOutletStaff('Dina', 'dina', 'barista');
    }

    private function makeOutletStaff(string $name, string $username, string $role): User
    {
        $user = User::create([
            'name' => $name,
            'username' => $username,
            'password' => 'secret',
            'is_active' => true,
        ]);
        UserOutletRole::create([
            'user_id' => $user->id,
            'outlet_id' => $this->outlet->id,
            'role' => $role,
            'is_active' => true,
        ]);

        return $user;
    }

    public function test_admin_can_set_edit_and_rotate_outlet_pin_in_sistem_outlet(): void
    {
        $this->actingAs($this->admin);

        $demangan = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Demangan',
            'address' => 'Jl. Gejayan',
            'is_active' => true,
        ]);
        $demangan->setOutletPin('112233');
        $this->assertTrue($demangan->verifyOutletPin('112233'));
        $this->assertSame('112233', $demangan->pin);

        // Blank outlet_pin on edit preserves existing PIN
        Livewire::test(EditOutlet::class, ['record' => $demangan->getRouteKey()])
            ->fillForm(['modal_awal' => 150000, 'outlet_pin' => ''])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($demangan->fresh()->verifyOutletPin('112233'));

        // Explicit new outlet_pin updates PIN
        Livewire::test(EditOutlet::class, ['record' => $demangan->getRouteKey()])
            ->fillForm(['outlet_pin' => '445566'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($demangan->fresh()->verifyOutletPin('445566'));

        // Rotate PIN table action
        Livewire::test(ListOutlets::class)
            ->callAction(TestAction::make('rotatePin')->table($demangan))
            ->assertHasNoActionErrors();

        $rotated = $demangan->fresh();
        $this->assertFalse($rotated->verifyOutletPin('445566'));
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $rotated->pin);
        $this->assertTrue(Hash::check($rotated->pin, $rotated->pin_hash));
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.pin_rotated', 'subject_id' => $demangan->id]);
    }

    public function test_admin_can_assign_both_kasir_and_barista_roles_via_user_administration(): void
    {
        [$user] = app(UserAdministrationService::class)->create([
            'name' => 'Barista Baru',
            'username' => 'barista.baru',
            'outlet_roles' => [
                ['role' => 'barista', 'outlet_id' => $this->outlet->id],
            ],
        ], $this->admin);

        $this->assertDatabaseHas('user_outlet_roles', [
            'user_id' => $user->id,
            'outlet_id' => $this->outlet->id,
            'role' => 'barista',
            'is_active' => 1,
        ]);
    }

    public function test_outlet_pin_is_rate_limited_after_five_failed_attempts(): void
    {
        $session = [
            'pos_outlet_id' => $this->outlet->id,
            'pos_login.role' => 'kasir',
            'pos_login.credential_verified_at' => now()->toIso8601String(),
        ];

        for ($i = 0; $i < 5; $i++) {
            $this->withSession($session)
                ->post('/pos/login/pin', ['pin' => '000000'])
                ->assertSessionHasErrors('pin');
        }

        $this->withSession($session)
            ->post('/pos/login/pin', ['pin' => '654321'])
            ->assertSessionHasErrors('pin');

        $this->assertNull(session('pos_login.pin_verified_at'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.locked']);
    }

    public function test_full_expected_login_flow_with_multi_staff_attendance_kasir_barista_and_post_login_checklist(): void
    {
        // Step 1: Username + password -> advances to 'pin'
        $this->post('/pos/login/credential', [
            'username' => 'kotabaru.pos',
            'password' => 'Booth#123',
        ])->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $p) => $p->where('step', 'pin'));

        // Cannot skip outlet PIN to post face attendance
        $this->withSession(session()->all())
            ->post('/pos/login/face', [
                'user_id' => $this->staff1->id,
                'photo' => UploadedFile::fake()->image('skip.png'),
            ])
            ->assertForbidden();

        // Step 2: Outlet PIN -> advances to 'face'
        $this->withSession(session()->all())
            ->post('/pos/login/pin', ['pin' => '654321'])
            ->assertRedirect(route('pos.login'))
            ->assertSessionHasNoErrors();

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $p) => $p->where('step', 'face')->has('staff', 4));

        // Cannot finish attendance with 0 staff checked in
        $this->withSession(session()->all())
            ->post('/pos/login/attendance-done')
            ->assertSessionHasErrors('user_id');

        // Step 3: Face attendance for both Shift 1 staff (staff1 + staff2)
        $this->withSession(session()->all())
            ->post('/pos/login/face', [
                'user_id' => $this->staff1->id,
                'photo' => UploadedFile::fake()->image('staff1.png'),
            ])
            ->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->post('/pos/login/face', [
                'user_id' => $this->staff2->id,
                'photo' => UploadedFile::fake()->image('staff2.png'),
            ])
            ->assertRedirect(route('pos.login'));

        $this->assertSame(2, AttendanceLog::count());

        $this->withSession(session()->all())
            ->post('/pos/login/attendance-done')
            ->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $p) => $p
                ->where('step', 'assign')
                ->has('checkedInStaff', 2));

        // Step 4 -> 5: Set 1 Kasir (staff1), other (staff2) becomes Barista -> Login succeeds
        $this->withSession(session()->all())
            ->post('/pos/login/kasir', ['kasir_id' => $this->staff1->id])
            ->assertRedirect(route('pos.login'))
            ->assertSessionHas('success');

        $this->assertAuthenticatedAs($this->staff1);

        // Must complete Step 6 checklist before accessing /pos
        $this->withSession(session()->all())
            ->get(route('pos.home'))
            ->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->get('/pos/login')
            ->assertInertia(fn (Assert $p) => $p
                ->where('step', 'checklist')
                ->where('selectedKasir.id', $this->staff1->id)
                ->has('baristas', 1)
                ->where('baristas.0.id', $this->staff2->id));

        // Step 6 -> 7: Complete checklist -> opens Shift with Kasir + Barista crew
        $this->withSession(session()->all())
            ->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasNoErrors();

        $shift = Shift::firstOrFail();
        $this->assertSame($this->staff1->id, $shift->kasir_id);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift->id, 'user_id' => $this->staff1->id, 'role' => 'kasir']);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift->id, 'user_id' => $this->staff2->id, 'role' => 'barista']);
        $this->assertSame(2, AttendanceLog::where('shift_id', $shift->id)->count());

        $this->get(route('pos.home'))
            ->assertInertia(fn (Assert $p) => $p
                ->has('shiftCrew', 2)
                ->where('shiftCrew.0.id', $this->staff1->id)
                ->where('shiftCrew.0.checkedIn', true)
                ->where('shiftCrew.0.checkedOut', false)
                ->where('shiftCrew.1.id', $this->staff2->id)
                ->where('shiftCrew.1.checkedIn', true)
                ->where('shiftCrew.1.checkedOut', false));
    }

    public function test_logout_before_shift_close_resumes_checked_in_crew_without_photo_and_reuses_the_shift(): void
    {
        $kasirLog = AttendanceLog::create([
            'user_id' => $this->staff1->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(2),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        $baristaLog = AttendanceLog::create([
            'user_id' => $this->staff2->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(2),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        $shift = app(ShiftService::class)->open($this->outlet, $this->staff1->id, null, [
            ['user_id' => $this->staff1->id, 'role' => 'kasir', 'attendance_log_id' => $kasirLog->id],
            ['user_id' => $this->staff2->id, 'role' => 'barista', 'attendance_log_id' => $baristaLog->id],
        ]);
        $checkedOutLog = AttendanceLog::create([
            'user_id' => $this->staff3->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'verified_at' => now()->subHours(2),
            'checked_out_at' => now()->subMinutes(30),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        app(ShiftService::class)->attachStaffToShift($shift, $this->staff3, $checkedOutLog, 'barista');

        $this->actingAs($this->staff1)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post(route('pos.logout'))
            ->assertRedirect(route('pos.login'));

        $this->assertGuest();
        $this->get(route('pos.login'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('step', 'credential')
                ->has('resumeShiftStaff', 0));
        $this->post('/pos/login/pin', ['pin' => '654321'])->assertForbidden();

        $this->post('/pos/login/credential', [
            'username' => 'kotabaru.pos',
            'password' => 'Booth#123',
        ])->assertRedirect(route('pos.login'));
        $this->post('/pos/login/pin', ['pin' => '654321'])
            ->assertRedirect(route('pos.login'))
            ->assertSessionHasNoErrors();

        $loginPage = $this->get(route('pos.login'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('step', 'assign')
                ->has('checkedInStaff', 2)
                ->where('checkedInStaff.0.checkedIn', true)
                ->where('checkedInStaff.1.checkedIn', true)
                ->has('resumeShiftStaff', 4)
                ->where('resumeShiftKasirId', $this->staff1->id));
        $resumeStaff = collect($loginPage->viewData('page')['props']['resumeShiftStaff'])->keyBy('id');

        $this->assertTrue($resumeStaff[$this->staff1->id]['canSelectKasir']);
        $this->assertTrue($resumeStaff[$this->staff2->id]['canSelectKasir']);
        $this->assertTrue($resumeStaff[$this->staff2->id]['checkedIn']);
        $this->assertTrue($resumeStaff[$this->staff3->id]['checkedOut']);
        $this->assertFalse($resumeStaff[$this->staff3->id]['canSelectKasir']);
        $this->assertFalse($resumeStaff[$this->staff4->id]['checkedIn']);
        $this->assertFalse($resumeStaff[$this->staff4->id]['canSelectKasir']);
        $this->assertSame(3, AttendanceLog::count());

        foreach ([$this->staff3, $this->staff4] as $ineligibleKasir) {
            $this->post('/pos/login/kasir', ['kasir_id' => $ineligibleKasir->id])
                ->assertRedirect(route('pos.login'))
                ->assertSessionHasErrors('kasir_id');
        }

        $this->post('/pos/login/kasir', ['kasir_id' => $this->staff2->id])
            ->assertRedirect(route('pos.login'))
            ->assertSessionHas('success');
        $this->assertAuthenticatedAs($this->staff2);
        $this->get(route('pos.home'))->assertRedirect(route('pos.login'));

        $this->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Shift::where('outlet_id', $this->outlet->id)->count());
        $this->assertSame('berjalan', $shift->fresh()->status);
        $this->assertSame($this->staff2->id, $shift->fresh()->kasir_id);
        $this->assertSame(3, AttendanceLog::count());
        $this->assertDatabaseHas('shift_staff', [
            'shift_id' => $shift->id,
            'user_id' => $this->staff2->id,
            'role' => 'kasir',
            'attendance_log_id' => $baristaLog->id,
        ]);
        $this->assertDatabaseHas('shift_staff', [
            'shift_id' => $shift->id,
            'user_id' => $this->staff1->id,
            'role' => 'barista',
            'attendance_log_id' => $kasirLog->id,
        ]);
    }

    public function test_reopening_running_shift_attaches_all_checked_in_crew_without_replacing_existing_members(): void
    {
        $kasirLog = AttendanceLog::create([
            'user_id' => $this->staff1->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(2),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        $baristaLog1 = AttendanceLog::create([
            'user_id' => $this->staff2->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHour(),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        $baristaLog2 = AttendanceLog::create([
            'user_id' => $this->staff3->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subMinutes(30),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $shiftService = app(ShiftService::class);
        $shift = $shiftService->open($this->outlet, $this->staff1->id, null, [
            ['user_id' => $this->staff1->id, 'role' => 'kasir', 'attendance_log_id' => $kasirLog->id],
        ]);

        $reopenedShift = $shiftService->open($this->outlet, $this->staff1->id, null, [
            ['user_id' => $this->staff1->id, 'role' => 'kasir', 'attendance_log_id' => $kasirLog->id],
            ['user_id' => $this->staff2->id, 'role' => 'barista', 'attendance_log_id' => $baristaLog1->id],
            ['user_id' => $this->staff3->id, 'role' => 'barista', 'attendance_log_id' => $baristaLog2->id],
        ]);

        $this->assertSame($shift->id, $reopenedShift->id);
        $this->assertDatabaseHas('shift_staff', [
            'shift_id' => $shift->id,
            'user_id' => $this->staff1->id,
            'role' => 'kasir',
        ]);
        $this->assertDatabaseHas('shift_staff', [
            'shift_id' => $shift->id,
            'user_id' => $this->staff2->id,
            'role' => 'barista',
            'attendance_log_id' => $baristaLog1->id,
        ]);
        $this->assertDatabaseHas('shift_staff', [
            'shift_id' => $shift->id,
            'user_id' => $this->staff3->id,
            'role' => 'barista',
            'attendance_log_id' => $baristaLog2->id,
        ]);
        $this->assertSame(3, $shift->staff()->count());
        $this->assertSame($shift->id, $baristaLog1->fresh()->shift_id);
        $this->assertSame($shift->id, $baristaLog2->fresh()->shift_id);
    }

    public function test_scanning_employee_with_open_log_on_running_shift_reuses_log_and_resumes_shift(): void
    {
        $kasirLog = AttendanceLog::create([
            'user_id' => $this->staff1->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(2),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        $shift = app(ShiftService::class)->open($this->outlet, $this->staff1->id, null, [
            ['user_id' => $this->staff1->id, 'role' => 'kasir', 'attendance_log_id' => $kasirLog->id],
        ]);
        $existingLog = AttendanceLog::create([
            'user_id' => $this->staff2->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'verified_at' => now()->subHour(),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $this->post('/pos/login/credential', [
            'username' => 'kotabaru.pos',
            'password' => 'Booth#123',
        ])->assertRedirect(route('pos.login'));
        $this->post('/pos/login/pin', ['pin' => '654321'])
            ->assertRedirect(route('pos.login'))
            ->assertSessionHasNoErrors();

        $this->get(route('pos.login'))
            ->assertInertia(fn (Assert $p) => $p->where('step', 'face'));
        $this->post('/pos/login/face', [
            'user_id' => $this->staff2->id,
            'photo' => UploadedFile::fake()->image('existing-active-checkin.png'),
        ])
            ->assertRedirect(route('pos.login'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(2, AttendanceLog::count());
        $this->assertDatabaseHas('shift_staff', [
            'shift_id' => $shift->id,
            'user_id' => $this->staff2->id,
            'role' => 'barista',
            'attendance_log_id' => $existingLog->id,
        ]);

        $this->post('/pos/login/attendance-done')->assertRedirect(route('pos.login'));
        $this->post('/pos/login/kasir', ['kasir_id' => $this->staff2->id])->assertRedirect(route('pos.login'));
        $this->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Shift::where('outlet_id', $this->outlet->id)->count());
        $this->assertSame($this->staff2->id, $shift->fresh()->kasir_id);
        $this->assertSame(2, AttendanceLog::count());
    }

    public function test_pos_can_add_an_already_checked_in_employee_to_the_shift_and_switch_them_to_kasir(): void
    {
        $kasirLog = AttendanceLog::create([
            'user_id' => $this->staff1->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(2),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        $shift = app(ShiftService::class)->open($this->outlet, $this->staff1->id, null, [
            ['user_id' => $this->staff1->id, 'role' => 'kasir', 'attendance_log_id' => $kasirLog->id],
        ]);
        $existingLog = AttendanceLog::create([
            'user_id' => $this->staff2->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHour(),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $page = $this->actingAs($this->staff1)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get(route('pos.home'))
            ->assertOk()
            ->viewData('page')['props'];
        $availableStaff = collect($page['availableStaff'])->firstWhere('id', $this->staff2->id);

        $this->assertNotNull($availableStaff);
        $this->assertTrue($availableStaff['checkedIn']);
        $this->assertSame($existingLog->verified_at->toIso8601String(), $availableStaff['checkedInAt']);

        $this->from(route('pos.home'))
            ->post(route('pos.attendance.store'), ['kasir_id' => $this->staff4->id])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasErrors('photo');

        $this->from(route('pos.home'))
            ->post(route('pos.attendance.store'), ['kasir_id' => $this->staff2->id])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHas('success');

        $this->assertSame(2, AttendanceLog::count());
        $this->assertDatabaseHas('attendance_logs', ['id' => $existingLog->id, 'shift_id' => $shift->id]);
        $this->assertDatabaseHas('shift_staff', [
            'shift_id' => $shift->id,
            'user_id' => $this->staff2->id,
            'role' => 'barista',
            'attendance_log_id' => $existingLog->id,
        ]);

        $this->get(route('pos.home'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('shiftCrew.1.id', $this->staff2->id)
                ->where('shiftCrew.1.checkedIn', true)
                ->where('shiftCrew.1.shiftRole', 'barista'));

        $this->from(route('pos.home'))
            ->post(route('pos.presensi.switch-kasir'), ['kasir_id' => $this->staff2->id])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHas('success');

        $this->assertAuthenticatedAs($this->staff2);
        $this->assertSame($this->staff2->id, $shift->fresh()->kasir_id);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift->id, 'user_id' => $this->staff2->id, 'role' => 'kasir']);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift->id, 'user_id' => $this->staff1->id, 'role' => 'barista']);
    }

    public function test_pos_presensi_menu_lists_kasir_barista_supports_ganti_kasir_and_multi_shift_checkouts(): void
    {
        // Shift 1 opens with staff1 (Kasir) and staff2 (Barista)
        $log1 = AttendanceLog::create([
            'user_id' => $this->staff1->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(5),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);
        $log2 = AttendanceLog::create([
            'user_id' => $this->staff2->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(5),
            'method' => 'photo',
            'verification_status' => 'menunggu',
        ]);

        $shift1 = app(ShiftService::class)->open($this->outlet, $this->staff1->id, null, [
            ['user_id' => $this->staff1->id, 'role' => 'kasir', 'attendance_log_id' => $log1->id],
            ['user_id' => $this->staff2->id, 'role' => 'barista', 'attendance_log_id' => $log2->id],
        ]);

        // Transaksi renders shiftCrew with Kasir and Barista roles
        $this->actingAs($this->staff1)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->get(route('pos.home'))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->has('shiftCrew', 2)
                ->where('shiftCrew.0.id', $this->staff1->id)
                ->where('shiftCrew.0.shiftRole', 'kasir')
                ->where('shiftCrew.1.id', $this->staff2->id)
                ->where('shiftCrew.1.shiftRole', 'barista')
                ->has('availableStaff', 2));

        // Mid-shift Ganti Kasir: staff2 (Barista) becomes Kasir, staff1 becomes Barista
        $this->from(route('pos.home'))
            ->post(route('pos.presensi.switch-kasir'), ['kasir_id' => $this->staff2->id])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHas('success');

        $this->assertAuthenticatedAs($this->staff2);
        $this->assertSame($this->staff2->id, $shift1->fresh()->kasir_id);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift1->id, 'user_id' => $this->staff2->id, 'role' => 'kasir']);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift1->id, 'user_id' => $this->staff1->id, 'role' => 'barista']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'pos.kasir_switched']);

        // Mid-shift check-in without employee PIN adds staff3 as Barista
        $this->from(route('pos.home'))
            ->post(route('pos.attendance.store'), [
                'kasir_id' => $this->staff3->id,
                'photo' => UploadedFile::fake()->image('late-barista.png'),
            ])->assertRedirect(route('pos.home'))->assertSessionHas('success');

        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift1->id, 'user_id' => $this->staff3->id, 'role' => 'barista']);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift1->id, 'user_id' => $this->staff2->id, 'role' => 'kasir']);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift1->id, 'user_id' => $this->staff1->id, 'role' => 'barista']);
        $this->assertSame(1, DB::table('shift_staff')->where('shift_id', $shift1->id)->where('role', 'kasir')->count());

        $this->get(route('pos.home'))
            ->assertInertia(fn (Assert $p) => $p
                ->has('shiftCrew', 3)
                ->where('shiftCrew.0.id', $this->staff2->id)
                ->where('shiftCrew.0.shiftRole', 'kasir')
                ->where('shiftCrew.1.id', $this->staff1->id)
                ->where('shiftCrew.1.shiftRole', 'barista')
                ->where('shiftCrew.2.id', $this->staff3->id)
                ->where('shiftCrew.2.shiftRole', 'barista'));

        // Cannot check out while Shift 1 is still open (berjalan)
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff1->id,
                'shift_id' => $shift1->id,
                'photo' => UploadedFile::fake()->image('early-out1.png'),
            ])->assertSessionHasErrors('kasir_id');

        // Wajib Closing Stock + Closing Kas on Shift 1 close
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000, 'modal_berikutnya' => 300000])
            ->assertSessionHasErrors('kas_fisik');

        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift1->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000, 'modal_berikutnya' => 300000])
            ->assertSessionHasNoErrors();
        $this->assertSame('ditutup', $shift1->fresh()->status);

        // After Shift 1 is closed, staff1, staff2, and staff3 can submit checkout photos
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff1->id,
                'shift_id' => $shift1->id,
                'photo' => UploadedFile::fake()->image('out1.png'),
            ])->assertRedirect(route('pos.tutup-shift'))->assertSessionHasNoErrors();

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff2->id,
                'shift_id' => $shift1->id,
                'photo' => UploadedFile::fake()->image('out2.png'),
            ])->assertRedirect(route('pos.tutup-shift'))->assertSessionHasNoErrors();

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff3->id,
                'shift_id' => $shift1->id,
                'photo' => UploadedFile::fake()->image('out3-s1.png'),
            ])->assertRedirect(route('pos.tutup-shift'))->assertSessionHasNoErrors();

        $this->assertNotNull($log1->fresh()->checked_out_at);
        $this->assertNotNull($log2->fresh()->checked_out_at);

        // Mulai Shift Baru -> Shift 2 requires Outlet PIN + face check-in for 2 people (staff3 + staff4)
        $this->post(route('pos.switch-kasir'))->assertRedirect(route('pos.login'));
        $this->assertGuest();

        $this->withSession(session()->all())
            ->post('/pos/login/pin', ['pin' => '654321'])
            ->assertRedirect(route('pos.login'));

        $this->withSession(session()->all())
            ->post('/pos/login/face', ['user_id' => $this->staff3->id, 'photo' => UploadedFile::fake()->image('s3.png')]);
        $this->withSession(session()->all())
            ->post('/pos/login/face', ['user_id' => $this->staff4->id, 'photo' => UploadedFile::fake()->image('s4.png')]);
        $this->withSession(session()->all())
            ->post('/pos/login/attendance-done');
        $this->withSession(session()->all())
            ->post('/pos/login/kasir', ['kasir_id' => $this->staff3->id]);
        $this->withSession(session()->all())
            ->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()])
            ->assertRedirect(route('pos.home'));

        $shift2 = Shift::where('id', '!=', $shift1->id)->firstOrFail();
        $this->assertSame($this->staff3->id, $shift2->kasir_id);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift2->id, 'user_id' => $this->staff3->id, 'role' => 'kasir']);
        $this->assertDatabaseHas('shift_staff', ['shift_id' => $shift2->id, 'user_id' => $this->staff4->id, 'role' => 'barista']);

        // Close Shift 2 before checking out Shift 2 staff
        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift2->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);
        $this->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000, 'modal_berikutnya' => 300000])
            ->assertSessionHasNoErrors();

        // Both Shift 2 employees check out too (including late-barista from Shift 1 checking in again for Shift 2!)
        $this->post(route('pos.attendance.checkout'), ['kasir_id' => $this->staff3->id, 'shift_id' => $shift2->id, 'photo' => UploadedFile::fake()->image('out3.png')])->assertSessionHasNoErrors();
        $this->post(route('pos.attendance.checkout'), ['kasir_id' => $this->staff4->id, 'shift_id' => $shift2->id, 'photo' => UploadedFile::fake()->image('out4.png')])->assertSessionHasNoErrors();
        $this->assertSame(5, AttendanceLog::where('outlet_id', $this->outlet->id)->whereNotNull('checked_out_at')->count());
        $this->assertSame(2, AttendanceLog::where('user_id', $this->staff3->id)->whereNotNull('checked_out_at')->count());
    }

    public function test_reusing_same_kasir_and_barista_on_same_day_auto_closes_shift_logs_and_prevents_stale_checkout_status(): void
    {
        // Earlier unlinked shift attendance already checked out on the same day
        AttendanceLog::create([
            'user_id' => $this->staff1->id,
            'outlet_id' => $this->outlet->id,
            'verified_at' => now()->subHours(3),
            'checked_out_at' => now()->subHours(2),
            'method' => 'photo',
            'checkout_photo_path' => 'attendance/earlier-out.jpg',
            'verification_status' => 'menunggu',
        ]);

        // Shift 1 login with staff1 (Kasir) + staff2 (Barista)
        $this->post('/pos/login/credential', ['username' => 'kotabaru.pos', 'password' => 'Booth#123']);
        $this->withSession(session()->all())->post('/pos/login/pin', ['pin' => '654321']);
        $this->withSession(session()->all())->post('/pos/login/face', ['user_id' => $this->staff1->id, 'photo' => UploadedFile::fake()->image('s1-k.png')]);
        $this->withSession(session()->all())->post('/pos/login/face', ['user_id' => $this->staff2->id, 'photo' => UploadedFile::fake()->image('s1-b.png')]);
        $this->withSession(session()->all())->post('/pos/login/attendance-done');
        $this->withSession(session()->all())->post('/pos/login/kasir', ['kasir_id' => $this->staff1->id]);
        $this->withSession(session()->all())->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()]);

        $shift1 = Shift::latest('id')->firstOrFail();

        // Transaksi & TutupShift must show checkedOut = false (not the earlier 10:20 checkout!)
        $this->get(route('pos.home'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('shiftCrew.0.id', $this->staff1->id)
                ->where('shiftCrew.0.checkedOut', false)
                ->where('shiftCrew.1.id', $this->staff2->id)
                ->where('shiftCrew.1.checkedOut', false));

        // Closing Shift 1 without manual photo check-out auto-closes both attendance logs (nothing left hanging)
        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift1->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000, 'modal_berikutnya' => 300000])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, AttendanceLog::where('outlet_id', $this->outlet->id)->whereNull('checked_out_at')->count());

        // Crew can still attach their checkout photo on the closed shift summary screen
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff2->id,
                'shift_id' => $shift1->id,
                'photo' => UploadedFile::fake()->image('late-photo-s1.png'),
            ])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHasNoErrors();

        // Starting Shift 2 on the same day with the exact same staff1 & staff2 works cleanly
        $this->post(route('pos.switch-kasir'))->assertRedirect(route('pos.login'));
        $this->withSession(session()->all())->post('/pos/login/pin', ['pin' => '654321']);
        $this->withSession(session()->all())->post('/pos/login/face', ['user_id' => $this->staff1->id, 'photo' => UploadedFile::fake()->image('s2-k.png')])->assertSessionHasNoErrors();
        $this->withSession(session()->all())->post('/pos/login/face', ['user_id' => $this->staff2->id, 'photo' => UploadedFile::fake()->image('s2-b.png')])->assertSessionHasNoErrors();
        $this->withSession(session()->all())->post('/pos/login/attendance-done');
        $this->withSession(session()->all())->post('/pos/login/kasir', ['kasir_id' => $this->staff2->id]);
        $this->withSession(session()->all())->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()])->assertRedirect(route('pos.home'));

        $shift2 = Shift::where('id', '!=', $shift1->id)->firstOrFail();
        $this->get(route('pos.home'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('shiftCrew.0.id', $this->staff2->id)
                ->where('shiftCrew.0.shiftRole', 'kasir')
                ->where('shiftCrew.0.checkedOut', false)
                ->where('shiftCrew.1.id', $this->staff1->id)
                ->where('shiftCrew.1.shiftRole', 'barista')
                ->where('shiftCrew.1.checkedOut', false));

        // Cannot check out while Shift 2 is still running
        $this->post(route('pos.attendance.checkout'), ['kasir_id' => $this->staff1->id, 'shift_id' => $shift2->id, 'photo' => UploadedFile::fake()->image('s2-early.png')])
            ->assertSessionHasErrors('kasir_id');

        // Close Shift 2, then both staff1 and staff2 can submit checkout photos
        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift2->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);
        $this->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000, 'modal_berikutnya' => 300000])
            ->assertSessionHasNoErrors();

        $this->post(route('pos.attendance.checkout'), ['kasir_id' => $this->staff1->id, 'shift_id' => $shift2->id, 'photo' => UploadedFile::fake()->image('s2-out1.png')])->assertSessionHasNoErrors();
        $this->post(route('pos.attendance.checkout'), ['kasir_id' => $this->staff2->id, 'shift_id' => $shift2->id, 'photo' => UploadedFile::fake()->image('s2-out2.png')])->assertSessionHasNoErrors();
        $this->assertSame(0, AttendanceLog::where('outlet_id', $this->outlet->id)->whereNull('checked_out_at')->count());
    }

    public function test_shift_1_can_close_and_checkout_without_closing_stock_while_shift_2_must_submit_closing_stock_first(): void
    {
        UserOutletRole::where('user_id', $this->staff1->id)
            ->where('outlet_id', $this->outlet->id)
            ->update(['shift' => 1]);
        UserOutletRole::where('user_id', $this->staff2->id)
            ->where('outlet_id', $this->outlet->id)
            ->update(['shift' => 2]);

        // Shift 1 user logs in
        $this->post('/pos/login/credential', ['username' => 'kotabaru.pos', 'password' => 'Booth#123']);
        $this->withSession(session()->all())->post('/pos/login/pin', ['pin' => '654321']);
        $this->withSession(session()->all())->post('/pos/login/face', ['user_id' => $this->staff1->id, 'photo' => UploadedFile::fake()->image('s1.png')]);
        $this->withSession(session()->all())->post('/pos/login/attendance-done');
        $this->withSession(session()->all())->post('/pos/login/kasir', ['kasir_id' => $this->staff1->id]);
        $this->withSession(session()->all())->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()])->assertRedirect(route('pos.home'));

        $shift1 = Shift::latest('id')->firstOrFail();

        $this->get(route('pos.home'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('kasirShift', 1)
                ->where('requiresClosingStock', false)
                ->where('shiftCrew.0.shift', 1)
                ->where('shiftCrew.0.shiftLabel', 'Shift 1'));

        $this->get(route('pos.tutup-shift'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('kasirShift', 1)
                ->where('requiresClosingStock', false)
                ->where('closingStockDone', false));

        // Shift 1 closes shift WITHOUT Closing Stock, then checks out attendance
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHasNoErrors();

        $this->assertSame('ditutup', $shift1->fresh()->status);
        $this->assertDatabaseMissing('closing_stocks', ['shift_id' => $shift1->id]);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff1->id,
                'shift_id' => $shift1->id,
                'photo' => UploadedFile::fake()->image('s1-out.png'),
            ])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHasNoErrors();

        // Switch to Shift 2 user
        $this->post(route('pos.switch-kasir'))->assertRedirect(route('pos.login'));
        $this->withSession(session()->all())->post('/pos/login/pin', ['pin' => '654321']);
        $this->withSession(session()->all())->post('/pos/login/face', ['user_id' => $this->staff2->id, 'photo' => UploadedFile::fake()->image('s2.png')]);
        $this->withSession(session()->all())->post('/pos/login/attendance-done');
        $this->withSession(session()->all())->post('/pos/login/kasir', ['kasir_id' => $this->staff2->id]);
        $this->withSession(session()->all())->post(route('pos.login.checklist'), ['items' => PosChecklistItem::activeKeys()])->assertRedirect(route('pos.home'));

        $shift2 = Shift::where('id', '!=', $shift1->id)->firstOrFail();

        $this->get(route('pos.tutup-shift'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('kasirShift', 2)
                ->where('requiresClosingStock', true)
                ->where('closingStockDone', false));

        // Shift 2 CANNOT close shift or check out attendance without Closing Stock
        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000])
            ->assertSessionHasErrors('kas_fisik');

        $this->assertSame('berjalan', $shift2->fresh()->status);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff2->id,
                'shift_id' => $shift2->id,
                'photo' => UploadedFile::fake()->image('s2-early-out.png'),
            ])
            ->assertSessionHasErrors('kasir_id');

        // After Shift 2 completes Closing Stock, Shift 2 can close shift and check out attendance
        ClosingStock::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift2->id,
            'tanggal' => today(),
            'has_kerugian' => false,
            'created_at' => now(),
        ]);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.tutup-shift.store'), ['kas_fisik' => 300000])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHasNoErrors();

        $this->assertSame('ditutup', $shift2->fresh()->status);

        $this->from(route('pos.tutup-shift'))
            ->post(route('pos.attendance.checkout'), [
                'kasir_id' => $this->staff2->id,
                'shift_id' => $shift2->id,
                'photo' => UploadedFile::fake()->image('s2-out.png'),
            ])
            ->assertRedirect(route('pos.tutup-shift'))
            ->assertSessionHasNoErrors();
    }
}
