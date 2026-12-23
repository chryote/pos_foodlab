<?php

namespace Tests\Feature;

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\CreateCompany;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Outlets\OutletResource;
use App\Filament\Resources\Outlets\Pages\CreateOutlet;
use App\Filament\Resources\Outlets\Pages\EditOutlet;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class OutletAndCompanyResourceTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->admin = $this->makeUser('admin', 'admin_pusat', $this->holding);
    }

    private function makeUser(string $username, string $role, Company $company): User
    {
        $u = User::create(['name' => $username, 'username' => $username, 'password' => 'Rahasia#123', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $u->id,
            'company_id' => $company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $u;
    }

    public function test_resources_are_grouped_under_sistem_and_scoped_by_role(): void
    {
        $this->assertSame('Sistem', OutletResource::getNavigationGroup());
        $this->assertSame('Sistem', CompanyResource::getNavigationGroup());

        $this->actingAs($this->admin);
        $this->assertTrue(OutletResource::canViewAny());
        $this->assertTrue(OutletResource::canCreate());
        $this->assertTrue(CompanyResource::canViewAny());
        $this->assertTrue(CompanyResource::canCreate());

        $manager = $this->makeUser('manajer', 'manajer_holding', $this->holding);
        $this->actingAs($manager);
        $this->assertTrue(OutletResource::canViewAny());
        $this->assertFalse(OutletResource::canCreate());
        $this->assertFalse(OutletResource::canEdit(new Outlet));
        $this->assertTrue(CompanyResource::canViewAny());
        $this->assertFalse(CompanyResource::canCreate());
        $this->assertFalse(CompanyResource::canEdit(new Company));

        $spv = $this->makeUser('spvp', 'spv_produksi', $this->holding);
        $this->actingAs($spv);
        $this->assertFalse(OutletResource::canViewAny());
        $this->assertFalse(CompanyResource::canViewAny());
    }

    public function test_admin_can_create_edit_and_toggle_outlet(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateOutlet::class)
            ->fillForm([
                'company_id' => $this->penjualan->id,
                'name' => 'Gejayan',
                'address' => 'Jl. Affandi No. 10',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $outlet = Outlet::where('name', 'Gejayan')->firstOrFail();
        $this->assertSame('Jl. Affandi No. 10', $outlet->address);
        $this->assertTrue($outlet->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.created', 'subject_id' => $outlet->id]);

        Livewire::test(CreateOutlet::class)
            ->fillForm([
                'company_id' => $this->penjualan->id,
                'name' => 'Gejayan',
                'address' => 'Duplikat',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['name' => 'unique']);

        Livewire::test(EditOutlet::class, ['record' => $outlet->getRouteKey()])
            ->fillForm(['name' => 'Gejayan Baru', 'address' => 'Jl. Affandi No. 12'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Gejayan Baru', $outlet->fresh()->name);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.updated', 'subject_id' => $outlet->id]);

        Livewire::test(ListOutlets::class)
            ->assertCanSeeTableRecords([$outlet->fresh()])
            ->callTableAction('toggleActive', $outlet->fresh())
            ->assertHasNoTableActionErrors();

        $this->assertFalse($outlet->fresh()->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.deactivated', 'subject_id' => $outlet->id]);
    }

    public function test_admin_can_create_edit_and_toggle_company(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateCompany::class)
            ->fillForm([
                'code' => 'produksi_2',
                'name' => 'PT Produksi Barat',
                'type' => 'produksi',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $company = Company::where('code', 'PRODUKSI_2')->firstOrFail();
        $this->assertSame('PT Produksi Barat', $company->name);
        $this->assertSame('produksi', $company->type);
        $this->assertDatabaseHas('activity_logs', ['action' => 'company.created', 'subject_id' => $company->id]);

        Livewire::test(CreateCompany::class)
            ->fillForm([
                'code' => 'HOLDING',
                'name' => 'Duplikat',
                'type' => 'holding',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['code' => 'unique']);

        Livewire::test(EditCompany::class, ['record' => $company->getRouteKey()])
            ->fillForm(['name' => 'PT Produksi Barat Jaya'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('PT Produksi Barat Jaya', $company->fresh()->name);
        $this->assertDatabaseHas('activity_logs', ['action' => 'company.updated', 'subject_id' => $company->id]);

        Livewire::test(ListCompanies::class)
            ->assertCanSeeTableRecords([$company->fresh()])
            ->callTableAction('toggleActive', $company->fresh())
            ->assertHasNoTableActionErrors();

        $this->assertFalse($company->fresh()->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'company.deactivated', 'subject_id' => $company->id]);
    }

    public function test_admin_can_set_keep_clear_and_rotate_shared_credentials_for_outlets_and_companies(): void
    {
        $this->actingAs($this->admin);

        // Outlet: create with shared credentials
        Livewire::test(CreateOutlet::class)
            ->fillForm([
                'company_id' => $this->penjualan->id,
                'name' => 'Seturan',
                'address' => 'Jl. Seturan',
                'is_active' => true,
                'shared_username' => 'seturan.pos',
                'shared_password' => 'Kasir#2026',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $outlet = Outlet::where('name', 'Seturan')->firstOrFail();
        $this->assertSame('seturan.pos', $outlet->shared_username);
        $this->assertTrue(Hash::check('Kasir#2026', $outlet->shared_password));
        $this->assertSame('Kasir#2026', $outlet->shared_password_plain);

        Livewire::test(ListOutlets::class)
            ->assertCanSeeTableRecords([$outlet])
            ->assertSee('seturan.pos')
            ->assertSee('Kasir#2026');

        // Edit without changing password keeps existing hash & encrypted password
        Livewire::test(EditOutlet::class, ['record' => $outlet->getRouteKey()])
            ->fillForm(['address' => 'Jl. Seturan Raya', 'shared_password' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('Kasir#2026', $outlet->fresh()->shared_password));
        $this->assertSame('Kasir#2026', $outlet->fresh()->shared_password_plain);

        // Rotate via table action
        Livewire::test(ListOutlets::class)
            ->callTableAction('rotateSharedCredential', $outlet->fresh())
            ->assertHasNoTableActionErrors();

        $this->assertFalse(Hash::check('Kasir#2026', $outlet->fresh()->shared_password));
        $this->assertNotNull($outlet->fresh()->shared_password_plain);
        $this->assertTrue(Hash::check($outlet->fresh()->shared_password_plain, $outlet->fresh()->shared_password));
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.shared_credential_rotated', 'subject_id' => $outlet->id]);

        // Clearing shared_username clears shared_password & encrypted password too
        Livewire::test(EditOutlet::class, ['record' => $outlet->getRouteKey()])
            ->fillForm(['shared_username' => '', 'shared_password' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($outlet->fresh()->shared_username);
        $this->assertNull($outlet->fresh()->shared_password);
        $this->assertNull($outlet->fresh()->shared_password_plain);

        // Company: set shared credentials & rotate via table action
        Livewire::test(EditCompany::class, ['record' => $this->penjualan->getRouteKey()])
            ->fillForm(['shared_username' => 'penjualan.staff', 'shared_password' => 'Staff#2026'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('penjualan.staff', $this->penjualan->fresh()->shared_username);
        $this->assertTrue(Hash::check('Staff#2026', $this->penjualan->fresh()->shared_password));

        Livewire::test(ListCompanies::class)
            ->callTableAction('rotateSharedCredential', $this->penjualan->fresh())
            ->assertHasNoTableActionErrors();

        $this->assertFalse(Hash::check('Staff#2026', $this->penjualan->fresh()->shared_password));
        $this->assertDatabaseHas('activity_logs', ['action' => 'company.shared_credential_rotated', 'subject_id' => $this->penjualan->id]);
    }
}
