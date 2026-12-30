<?php

namespace Tests\Feature;

use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);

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
            'employee_type' => 'outlet',
            'employment_type' => 'paruh_waktu',
            'employment_status_name' => 'Pegawai Harian',
            'daily_payroll_amount' => 100000,
            'base_salary' => 100000,
            'joined_at' => now()->subMonths(3)->toDateString(),
            'status' => 'aktif',
        ]);
    }

    public function test_employee_and_user_pin_generation_ui_is_deprecated(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListEmployees::class)
            ->assertCanSeeTableRecords([$this->kasirEmployee])
            ->assertActionDoesNotExist('generateAllPins')
            ->assertTableActionDoesNotExist('generatePin', record: $this->kasirEmployee)
            ->assertTableBulkActionDoesNotExist('generateSelectedPins');

        Livewire::test(ViewEmployee::class, ['record' => $this->kasirEmployee->getRouteKey()])
            ->assertActionDoesNotExist('generatePin');

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$this->kasir])
            ->assertActionDoesNotExist('generateAllPins')
            ->assertTableActionDoesNotExist('generatePin', record: $this->kasir)
            ->assertTableBulkActionDoesNotExist('generateSelectedPins');
    }
}
