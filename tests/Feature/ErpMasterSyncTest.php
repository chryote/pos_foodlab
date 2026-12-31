<?php

namespace Tests\Feature;

use App\Filament\Resources\Brands\BrandResource;
use App\Filament\Resources\Brands\Pages\ListBrands;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Outlets\OutletResource;
use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Filament\Resources\PayrollPeriods\PayrollPeriodResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AttendanceLog;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Outlet;
use App\Models\PosChecklistItem;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Database\Seeders\CompanyStructureSeeder;
use Database\Seeders\PilotOutletSeeder;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ErpMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        config()->set('erp_sync.secret', 'shared-sync-secret');
        config()->set('erp_sync.url', 'http://localhost:8000');

        $company = Company::create(['name' => 'PT Utama', 'code' => 'UTAMA', 'type' => 'Utama']);
        $this->admin = User::create([
            'name' => 'Admin Pusat',
            'username' => 'admin',
            'password' => 'Rahasia#123',
            'is_active' => true,
        ]);
        DB::table('user_company_roles')->insert([
            'user_id' => $this->admin->id,
            'company_id' => $company->id,
            'role' => 'admin_pusat',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSigned(array $payload)
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'shared-sync-secret');

        return $this->withHeaders([
            'X-Pos-Sync-Timestamp' => $timestamp,
            'X-Pos-Sync-Signature' => $signature,
        ])->postJson('/api/erp-sync/master-data', $payload);
    }

    public function test_erp_sync_endpoint_validates_hmac_signature(): void
    {
        $this->postJson('/api/erp-sync/master-data', ['companies' => []])->assertStatus(401);

        $this->withHeaders([
            'X-Pos-Sync-Timestamp' => (string) now()->timestamp,
            'X-Pos-Sync-Signature' => 'invalid-signature',
        ])->postJson('/api/erp-sync/master-data', ['companies' => []])->assertStatus(401);
    }

    public function test_erp_sync_upserts_companies_outlets_and_employees_while_preserving_pos_only_outlet_settings(): void
    {
        $cashier = User::create([
            'name' => 'Kasir Satu',
            'username' => 'kasir.satu',
            'email' => 'kasir.satu@foodlab.test',
            'password' => 'Rahasia#123',
            'is_active' => true,
        ]);

        // 1. Initial sync from ERP creates Company, Outlet, and Employees (one matched by email, one without User)
        $this->postSigned([
            'companies' => [
                [
                    'erp_id' => 101,
                    'name' => 'PT. Slaras Nusa Foodlab',
                    'series' => 1,
                    'code' => 'SLARAS_S1_101',
                    'type' => 'Utama',
                    'is_active' => true,
                ],
                [
                    'erp_id' => 102,
                    'name' => 'PT. Bahan Baku Nusantara',
                    'series' => 1,
                    'code' => 'BAHAN_S1_102',
                    'type' => 'Bahan',
                    'is_active' => true,
                ],
            ],
            'outlets' => [
                [
                    'erp_id' => 201,
                    'company_erp_id' => 101,
                    'code' => 'OUT-001',
                    'name' => 'Outlet Kotabaru',
                    'address' => 'Jl. Suroto No. 1',
                    'is_active' => true,
                ],
            ],
            'employees' => [
                [
                    'erp_id' => 301,
                    'company_erp_id' => 101,
                    'name' => 'Kasir Satu ERP',
                    'jenis_kelamin' => 'L',
                    'no_hp' => '08123456789',
                    'email' => 'kasir.satu@foodlab.test',
                    'employment_type' => 'tetap',
                    'base_salary' => 3500000,
                    'joined_at' => '2026-01-10',
                    'status' => 'aktif',
                ],
                [
                    'erp_id' => 302,
                    'company_erp_id' => 102,
                    'name' => 'Pegawai Tanpa Akun POS',
                    'jenis_kelamin' => 'P',
                    'no_hp' => '08987654321',
                    'email' => 'nonpos@foodlab.test',
                    'employment_type' => 'paruh_waktu',
                    'base_salary' => 0,
                    'joined_at' => '2026-02-15',
                    'status' => 'aktif',
                ],
            ],
        ])->assertOk()->assertJsonPath('synced.outlets', 1);

        $company = Company::where('erp_id', 101)->firstOrFail();
        $outlet = Outlet::where('erp_id', 201)->firstOrFail();
        $empWithUser = Employee::where('erp_id', 301)->firstOrFail();
        $empNoUser = Employee::where('erp_id', 302)->firstOrFail();

        $this->assertSame('Utama', $company->type);
        $this->assertSame($company->id, $outlet->company_id);
        $this->assertSame('OUT-001', $outlet->code);
        $this->assertSame($cashier->id, $empWithUser->user_id);
        $this->assertNull($empNoUser->user_id);
        $this->assertSame('Pegawai Tanpa Akun POS', $empNoUser->display_name);

        // 2. Configure POS-only settings on the synced Outlet inside POS
        $outlet->update([
            'modal_awal' => 500000,
            'shared_username' => 'kotabaru.pos',
            'shared_password' => 'Kasir#2026',
        ]);
        $outlet->setOutletPin('123456');

        // 3. Subsequent ERP update changes name/address/is_active, and MUST preserve POS-only settings
        $this->postSigned([
            'companies' => [
                [
                    'erp_id' => 101,
                    'name' => 'PT. Slaras Nusa Foodlab Tbk',
                    'series' => 1,
                    'code' => 'SLARAS_S1_101',
                    'type' => 'Utama',
                    'is_active' => true,
                ],
            ],
            'outlets' => [
                [
                    'erp_id' => 201,
                    'company_erp_id' => 101,
                    'code' => 'OUT-001',
                    'name' => 'Outlet Kotabaru Baru',
                    'address' => 'Jl. Suroto No. 99',
                    'is_active' => false,
                ],
            ],
            'employees' => [
                [
                    'erp_id' => 302,
                    'company_erp_id' => 102,
                    'name' => 'Pegawai Nonaktif ERP',
                    'status' => 'nonaktif',
                    'ended_at' => '2026-12-28',
                ],
            ],
        ])->assertOk();

        $freshOutlet = $outlet->fresh();
        $this->assertSame('Outlet Kotabaru Baru', $freshOutlet->name);
        $this->assertSame('Jl. Suroto No. 99', $freshOutlet->address);
        $this->assertFalse($freshOutlet->is_active);
        $this->assertEquals(500000, (float) $freshOutlet->modal_awal);
        $this->assertSame('kotabaru.pos', $freshOutlet->shared_username);
        $this->assertTrue(Hash::check('Kasir#2026', $freshOutlet->shared_password));
        $this->assertTrue($freshOutlet->verifyOutletPin('123456'));

        $this->assertSame('nonaktif', $empNoUser->fresh()->status);
        $this->assertSame('Pegawai Nonaktif ERP', $empNoUser->fresh()->display_name);
    }

    public function test_artisan_command_pulls_master_data_snapshot_from_erp(): void
    {
        $payload = [
            'companies' => [
                ['erp_id' => 501, 'name' => 'PT. Pull Test', 'series' => 1, 'code' => 'PULL_501', 'type' => 'Utama', 'is_active' => true],
            ],
            'outlets' => [
                ['erp_id' => 601, 'company_erp_id' => 501, 'code' => 'PL-01', 'name' => 'Outlet Pull', 'address' => 'Jl. Pull', 'is_active' => true],
            ],
            'employees' => [
                ['erp_id' => 701, 'company_erp_id' => 501, 'name' => 'Pegawai Pull', 'status' => 'aktif'],
            ],
        ];

        Http::fake([
            'http://localhost:8000/api/v1/pos-sync/master-data' => Http::response(['data' => $payload], 200),
        ]);

        $this->artisan('erp:sync-master-data')->assertSuccessful();

        $this->assertDatabaseHas('companies', ['erp_id' => 501, 'name' => 'PT. Pull Test']);
        $this->assertDatabaseHas('outlets', ['erp_id' => 601, 'name' => 'Outlet Pull']);
        $this->assertDatabaseHas('employees', ['erp_id' => 701, 'name' => 'Pegawai Pull']);
    }

    public function test_pos_payroll_is_deactivated_and_master_resources_are_read_only_except_pos_outlet_settings(): void
    {
        $this->actingAs($this->admin);

        // Payroll is deactivated
        $this->assertFalse(PayrollPeriodResource::shouldRegisterNavigation());
        $this->assertFalse(PayrollPeriodResource::canViewAny());

        // Company and Employee are strictly read-only
        $this->assertFalse(CompanyResource::canCreate());
        $this->assertFalse(CompanyResource::canEdit(new Company));
        $this->assertFalse(CompanyResource::canDelete(new Company));

        $this->assertFalse(EmployeeResource::canCreate());
        $this->assertFalse(EmployeeResource::canEdit(new Employee));
        $this->assertFalse(EmployeeResource::canDelete(new Employee));
        $this->assertSame([], EmployeeResource::getRelations());

        // Outlet cannot be created or deleted, only POS-only settings can be edited
        $this->assertFalse(OutletResource::canCreate());
        $this->assertTrue(OutletResource::canEdit(new Outlet));
        $this->assertFalse(OutletResource::canDelete(new Outlet));

        $company = Company::where('code', 'UTAMA')->firstOrFail();
        $outlet = Outlet::create([
            'erp_id' => 888,
            'company_id' => $company->id,
            'name' => 'Outlet Terkunci',
            'address' => 'Alamat ERP',
            'is_active' => true,
        ]);

        Livewire::test(EditOutlet::class, ['record' => $outlet->getRouteKey()])
            ->fillForm([
                'name' => 'Coba Ubah Nama',
                'address' => 'Coba Ubah Alamat',
                'is_active' => false,
                'modal_awal' => 275000,
                'shared_username' => 'terkunci.pos',
                'shared_password' => 'PosOnly#99',
                'outlet_pin' => '654321',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $outlet->fresh();
        // ERP-owned fields unchanged
        $this->assertSame('Outlet Terkunci', $fresh->name);
        $this->assertSame('Alamat ERP', $fresh->address);
        $this->assertTrue($fresh->is_active);
        // POS-only settings updated
        $this->assertEquals(275000, (float) $fresh->modal_awal);
        $this->assertSame('terkunci.pos', $fresh->shared_username);
        $this->assertTrue(Hash::check('PosOnly#99', $fresh->shared_password));
        $this->assertTrue($fresh->verifyOutletPin('654321'));

        // List pages render synced data cleanly (including employees without user_id)
        $emp = Employee::create([
            'erp_id' => 999,
            'company_id' => $company->id,
            'name' => 'Staf ERP Saja',
            'employment_type' => 'tetap',
            'status' => 'aktif',
        ]);

        Livewire::test(ListCompanies::class)->assertCanSeeTableRecords([$company]);
        Livewire::test(ListOutlets::class)->assertCanSeeTableRecords([$fresh]);
        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$emp])
            ->assertSee('Staf ERP Saja')
            ->searchTable('Staf ERP')
            ->assertCanSeeTableRecords([$emp])
            ->sortTable('display_name')
            ->assertTableActionHidden('daftarWajah', $emp);
        Livewire::test(ViewEmployee::class, ['record' => $emp->getRouteKey()])
            ->assertSee('Staf ERP Saja');
    }

    public function test_employee_email_collision_with_local_unlinked_employee_does_not_fail_on_unique_user_id(): void
    {
        $company = Company::create(['erp_id' => 110, 'name' => 'PT Utama Sync', 'code' => 'UTAMA_110', 'type' => 'Utama']);
        $user = User::create([
            'name' => 'Budi Lokal',
            'username' => 'budi.lokal',
            'email' => 'budi@foodlab.test',
            'password' => 'Rahasia#123',
            'is_active' => true,
        ]);

        // Existing local employee without erp_id holds user_id (different email)
        $localEmp = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'name' => 'Budi Lokal',
            'email' => 'budi.old@foodlab.test',
            'employment_type' => 'tetap',
            'status' => 'aktif',
        ]);

        // New ERP employee whose email matches user.email while user is already linked to another Employee row
        $this->postSigned([
            'employees' => [
                [
                    'erp_id' => 401,
                    'company_erp_id' => 110,
                    'name' => 'Budi ERP Baru',
                    'email' => 'budi@foodlab.test',
                    'employment_type' => 'tetap',
                    'status' => 'aktif',
                ],
            ],
        ])->assertOk();

        $erpEmp = Employee::where('erp_id', 401)->firstOrFail();
        $this->assertSame($user->id, $localEmp->fresh()->user_id);
        $this->assertNull($erpEmp->user_id);
        $this->assertSame('Budi ERP Baru', $erpEmp->display_name);
    }

    public function test_pos_attendance_and_shift_flow_works_with_erp_synced_company_outlet_and_employee(): void
    {
        Storage::fake('local');

        $kasir = User::create([
            'name' => 'Kasir Sync',
            'username' => 'kasir.sync',
            'email' => 'kasir.sync@foodlab.test',
            'password' => 'Rahasia#123',
            'is_active' => true,
        ]);

        $this->postSigned([
            'companies' => [
                ['erp_id' => 150, 'name' => 'PT Utama POS', 'code' => 'UTAMA_150', 'type' => 'Utama', 'is_active' => true],
            ],
            'outlets' => [
                ['erp_id' => 250, 'company_erp_id' => 150, 'code' => 'OUT-250', 'name' => 'Outlet Sync POS', 'address' => 'Jl. Sync', 'is_active' => true],
            ],
            'employees' => [
                ['erp_id' => 350, 'company_erp_id' => 150, 'name' => 'Kasir Sync', 'email' => 'kasir.sync@foodlab.test', 'status' => 'aktif'],
            ],
        ])->assertOk();

        $outlet = Outlet::where('erp_id', 250)->firstOrFail();
        $outlet->update([
            'shared_username' => 'sync.pos',
            'shared_password' => 'Kasir#2026',
        ]);
        $outlet->setOutletPin('123456');

        UserOutletRole::create([
            'user_id' => $kasir->id,
            'outlet_id' => $outlet->id,
            'role' => 'kasir',
            'is_active' => true,
        ]);

        // Full POS login + photo attendance + shift open
        $this->post('/pos/login/credential', ['username' => 'sync.pos', 'password' => 'Kasir#2026'])->assertRedirect(route('pos.login'));
        $this->post('/pos/login/pin', ['pin' => '123456'])->assertRedirect(route('pos.login'));
        $this->post('/pos/login/face', [
            'user_id' => $kasir->id,
            'photo' => UploadedFile::fake()->image('kasir.jpg', 320, 240),
        ])->assertRedirect(route('pos.login'));
        $this->post('/pos/login/attendance-done')->assertRedirect(route('pos.login'));
        $this->post('/pos/login/kasir', ['kasir_id' => $kasir->id])->assertRedirect(route('pos.login'));
        $this->post('/pos/login/checklist', ['items' => PosChecklistItem::activeKeys()])->assertRedirect(route('pos.home'));

        $this->actingAs($kasir)
            ->post('/pos/shift', ['modal_awal' => 300000])
            ->assertRedirect();

        $this->assertDatabaseHas('attendance_logs', ['user_id' => $kasir->id, 'outlet_id' => $outlet->id]);
        $this->assertDatabaseHas('shifts', ['outlet_id' => $outlet->id, 'kasir_id' => $kasir->id, 'status' => 'berjalan']);
        $this->assertEquals(300000, (float) $outlet->fresh()->modal_awal);

        // Subsequent ERP sync update preserves modal_awal, PIN, shared credentials, attendance, and shift
        $this->postSigned([
            'outlets' => [
                ['erp_id' => 250, 'company_erp_id' => 150, 'code' => 'OUT-250', 'name' => 'Outlet Sync POS v2', 'address' => 'Jl. Sync Baru', 'is_active' => true],
            ],
        ])->assertOk();

        $freshOutlet = $outlet->fresh();
        $this->assertSame('Outlet Sync POS v2', $freshOutlet->name);
        $this->assertEquals(300000, (float) $freshOutlet->modal_awal);
        $this->assertTrue($freshOutlet->verifyOutletPin('123456'));
        $this->assertSame('sync.pos', $freshOutlet->shared_username);
        $this->assertSame(1, AttendanceLog::where('outlet_id', $outlet->id)->count());
        $this->assertSame(1, Shift::where('outlet_id', $outlet->id)->count());
    }

    public function test_erp_sync_handles_soft_deleted_duplicate_names_and_rejects_expired_signatures(): void
    {
        Company::create(['erp_id' => 160, 'name' => 'PT Multi Outlet', 'code' => 'MULTI_160', 'type' => 'Utama']);

        $this->postSigned([
            'outlets' => [
                ['erp_id' => 261, 'company_erp_id' => 160, 'name' => 'Outlet Sama', 'is_active' => false],
                ['erp_id' => 262, 'company_erp_id' => 160, 'name' => 'Outlet Sama', 'is_active' => true],
            ],
        ])->assertOk();

        $inactive = Outlet::where('erp_id', 261)->firstOrFail();
        $active = Outlet::where('erp_id', 262)->firstOrFail();
        $this->assertFalse($inactive->is_active);
        $this->assertTrue($active->is_active);

        $inactive->update(['shared_username' => 'inactive.pos', 'shared_password' => 'Pass#123']);
        $this->post('/pos/login/credential', ['username' => 'inactive.pos', 'password' => 'Pass#123'])
            ->assertSessionHasErrors('password');

        // Expired timestamp rejected with 401
        $body = json_encode(['companies' => []], JSON_THROW_ON_ERROR);
        $expiredTs = (string) (now()->timestamp - 600);
        $sig = hash_hmac('sha256', $expiredTs.'.'.$body, 'shared-sync-secret');
        $this->withHeaders([
            'X-Pos-Sync-Timestamp' => $expiredTs,
            'X-Pos-Sync-Signature' => $sig,
        ])->postJson('/api/erp-sync/master-data', ['companies' => []])->assertStatus(401);
    }

    public function test_blank_slate_seeded_pos_sync_with_deactivate_unlinked_mirrors_erp_source_of_truth(): void
    {
        $this->seed(PilotOutletSeeder::class);
        $this->seed(CompanyStructureSeeder::class);

        $snapshot = [
            'companies' => [
                ['erp_id' => 1, 'name' => 'PT. Slaras Nusa Foodlab', 'series' => 1, 'code' => 'SLARAS_S1_1', 'type' => 'Utama', 'is_active' => true],
                ['erp_id' => 2, 'name' => 'PT. Slaras Bahan', 'series' => 1, 'code' => 'BAHAN_S1_2', 'type' => 'Bahan', 'is_active' => true],
            ],
            'outlets' => [
                ['erp_id' => 10, 'company_erp_id' => 1, 'code' => 'OUT-01', 'name' => 'Outlet Utama ERP', 'address' => 'Jl. ERP 1', 'is_active' => true],
                ['erp_id' => 11, 'company_erp_id' => 1, 'code' => 'OUT-02', 'name' => 'Outlet Nonaktif ERP', 'address' => 'Jl. ERP 2', 'is_active' => false],
            ],
            'employees' => [
                ['erp_id' => 100, 'company_erp_id' => 1, 'name' => 'Pegawai ERP 1', 'email' => 'pegawai1@foodlab.test', 'status' => 'aktif'],
                ['erp_id' => 101, 'company_erp_id' => 2, 'name' => 'Pegawai ERP 2', 'email' => 'pegawai2@foodlab.test', 'status' => 'nonaktif', 'ended_at' => '2026-12-28'],
            ],
        ];

        Http::fake([
            'http://localhost:8000/api/v1/pos-sync/master-data' => Http::response(['data' => $snapshot], 200),
        ]);

        $this->artisan('erp:sync-master-data', ['--deactivate-unlinked' => true])->assertSuccessful();

        $this->assertSame([1, 2], Company::where('is_active', true)->orderBy('erp_id')->pluck('erp_id')->all());
        $this->assertSame([10], Outlet::where('is_active', true)->orderBy('erp_id')->pluck('erp_id')->all());
        $this->assertSame([100], Employee::where('status', 'aktif')->orderBy('erp_id')->pluck('erp_id')->all());
        $this->assertSame(0, Company::whereNull('erp_id')->where('is_active', true)->count());
        $this->assertSame(0, Outlet::whereNull('erp_id')->where('is_active', true)->count());

        $scheduled = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'erp:sync-master-data'));

        $this->assertNotNull($scheduled);
    }

    public function test_outlet_area_city_and_outlet_employee_auto_user_and_attendance_sync_work_end_to_end(): void
    {
        $this->actingAs($this->admin);

        // 1. Sync outlet with area + city_id + city_name, and outlet employee without existing User
        $this->postSigned([
            'companies' => [
                ['erp_id' => 701, 'name' => 'PT. Outlet Sync', 'series' => 1, 'code' => 'OS_701', 'type' => 'Utama', 'is_active' => true],
            ],
            'outlets' => [
                [
                    'erp_id' => 801,
                    'company_erp_id' => 701,
                    'code' => 'YK-01',
                    'name' => 'Outlet Malioboro',
                    'address' => 'Jl. Malioboro',
                    'area' => 'DIY Selatan',
                    'city_id' => 3471,
                    'city_name' => 'Kota Yogyakarta',
                    'is_active' => true,
                ],
            ],
            'employees' => [
                [
                    'erp_id' => 901,
                    'company_erp_id' => 701,
                    'employee_type' => 'outlet',
                    'name' => 'Rina Crew Outlet',
                    'email' => 'rina.crew@foodlab.test',
                    'photo_url' => 'http://localhost:8080/storage/employees/pas_foto/rina.jpg',
                    'employment_type' => 'paruh_waktu',
                    'employment_status_name' => 'Pegawai Harian',
                    'daily_payroll_amount' => 115000,
                    'base_salary' => 115000,
                    'status' => 'aktif',
                ],
            ],
        ])->assertOk();

        $outlet = Outlet::where('erp_id', 801)->firstOrFail();
        $this->assertSame('DIY Selatan', $outlet->area);
        $this->assertSame(3471, $outlet->city_id);
        $this->assertSame('Kota Yogyakarta', $outlet->city_name);

        $emp = Employee::where('erp_id', 901)->firstOrFail();
        $this->assertSame('outlet', $emp->employee_type);
        $this->assertSame('Pegawai Harian', $emp->employment_status_name);
        $this->assertEquals(115000, (float) $emp->daily_payroll_amount);
        $this->assertNotNull($emp->user_id);

        $autoUser = User::findOrFail($emp->user_id);
        $this->assertSame('Rina Crew Outlet', $autoUser->name);

        // 2. /admin/employees shows "Pegawai Harian" and "Nominal Payroll Harian"
        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$emp])
            ->assertSee('Pegawai Harian')
            ->assertSee('Nominal Payroll Harian')
            ->assertSee('115.000');

        // 3. /admin/akun-pengguna shows auto-generated outlet employee with area, kota, foto, outlet picker, and confirmation save
        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$autoUser])
            ->assertSee('Rina Crew Outlet')
            ->assertSee('http://localhost:8080/storage/employees/pas_foto/rina.jpg')
            ->set("selectedOutlets.{$autoUser->id}", (string) $outlet->id)
            ->set("selectedShifts.{$autoUser->id}", '1')
            ->assertSee('DIY Selatan')
            ->assertSee('Kota Yogyakarta')
            ->callTableAction('saveOutlet', $autoUser)
            ->assertNotified();

        $this->assertDatabaseHas('user_outlet_roles', [
            'user_id' => $autoUser->id,
            'outlet_id' => $outlet->id,
            'role' => 'kasir',
            'shift' => 1,
            'is_active' => 1,
        ]);

        // 4. Attendance logs export endpoint & push command
        $log = AttendanceLog::create([
            'user_id' => $autoUser->id,
            'outlet_id' => $outlet->id,
            'verified_at' => now()->setTime(8, 0),
            'checked_out_at' => now()->setTime(16, 0),
            'method' => 'photo',
            'verification_status' => 'sesuai',
        ]);

        $body = json_encode([
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
        ], JSON_THROW_ON_ERROR);
        $ts = (string) now()->timestamp;
        $sig = hash_hmac('sha256', $ts.'.'.$body, 'shared-sync-secret');

        $this->withHeaders([
            'X-Pos-Sync-Timestamp' => $ts,
            'X-Pos-Sync-Signature' => $sig,
        ])->postJson('/api/erp-sync/attendance', [
            'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(),
        ])->assertOk()
            ->assertJsonCount(1, 'data.attendances')
            ->assertJsonPath('data.attendances.0.pos_attendance_log_id', $log->id)
            ->assertJsonPath('data.attendances.0.employee_erp_id', 901)
            ->assertJsonPath('data.attendances.0.outlet_erp_id', 801);

        config()->set('erp_sync.enabled', true);
        Http::fake([
            'http://localhost:8000/api/v1/pos-sync/attendance' => Http::response(['status' => 'ok', 'synced' => 1], 200),
        ]);

        $this->artisan('erp:sync-attendance', ['--days' => 1])
            ->expectsOutputToContain('Berhasil mengirim 1 catatan absensi')
            ->assertSuccessful();

        Http::assertSent(fn ($req): bool => $req->url() === 'http://localhost:8000/api/v1/pos-sync/attendance');
    }

    public function test_brands_are_synced_read_only_from_erp_and_linked_to_outlets(): void
    {
        $this->actingAs($this->admin);

        $this->assertFalse(BrandResource::canCreate());
        $this->assertFalse(BrandResource::canEdit(new Brand));
        $this->assertFalse(BrandResource::canDelete(new Brand));
        $this->assertTrue(BrandResource::canViewAny());

        $this->postSigned([
            'companies' => [
                ['erp_id' => 910, 'name' => 'PT. Brand Sync', 'series' => 1, 'code' => 'BS_910', 'type' => 'Utama', 'is_active' => true],
            ],
            'brands' => [
                ['erp_id' => 51, 'name' => 'Ossitea', 'is_active' => true],
                ['erp_id' => 52, 'name' => 'Kopiko', 'is_active' => true],
            ],
            'outlets' => [
                [
                    'erp_id' => 951,
                    'company_erp_id' => 910,
                    'brand_erp_id' => 51,
                    'code' => 'OS-01',
                    'name' => 'Outlet Ossitea Jogja',
                    'is_active' => true,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('synced.brands', 2)
            ->assertJsonPath('synced.outlets', 1);

        $ossitea = Brand::where('erp_id', 51)->firstOrFail();
        $kopiko = Brand::where('erp_id', 52)->firstOrFail();
        $outlet = Outlet::where('erp_id', 951)->firstOrFail();

        $this->assertSame('Ossitea', $ossitea->name);
        $this->assertSame($ossitea->id, $outlet->brand_id);

        Livewire::test(ListBrands::class)
            ->assertCanSeeTableRecords([$ossitea, $kopiko])
            ->assertSee('Ossitea')
            ->assertSee('Kopiko');

        Livewire::test(ListOutlets::class)
            ->assertCanSeeTableRecords([$outlet])
            ->assertSee('Ossitea');

        // Update brand name and switch outlet brand via subsequent ERP sync
        $this->postSigned([
            'brands' => [
                ['erp_id' => 51, 'name' => 'Ossitea Indonesia', 'is_active' => true],
                ['erp_id' => 52, 'name' => 'Kopiko', 'is_active' => false],
            ],
            'outlets' => [
                [
                    'erp_id' => 951,
                    'company_erp_id' => 910,
                    'brand_erp_id' => 52,
                    'code' => 'OS-01',
                    'name' => 'Outlet Ossitea Jogja',
                    'is_active' => true,
                ],
            ],
        ])->assertOk();

        $this->assertSame('Ossitea Indonesia', $ossitea->fresh()->name);
        $this->assertFalse($kopiko->fresh()->is_active);
        $this->assertSame($kopiko->id, $outlet->fresh()->brand_id);
    }
}
