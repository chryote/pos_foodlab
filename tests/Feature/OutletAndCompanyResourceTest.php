<?php

namespace Tests\Feature;

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Outlets\OutletResource;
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

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'Utama']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'Utama']);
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
        $this->assertFalse(OutletResource::canCreate());
        $this->assertTrue(OutletResource::canEdit(new Outlet));
        $this->assertTrue(CompanyResource::canViewAny());
        $this->assertFalse(CompanyResource::canCreate());
        $this->assertFalse(CompanyResource::canEdit(new Company));

        $manager = $this->makeUser('manajer', 'manajer_holding', $this->holding);
        $this->actingAs($manager);
        $this->assertTrue(OutletResource::canViewAny());
        $this->assertFalse(OutletResource::canCreate());
        $this->assertTrue(OutletResource::canEdit(new Outlet));
        $this->assertTrue(CompanyResource::canViewAny());
        $this->assertFalse(CompanyResource::canCreate());
        $this->assertFalse(CompanyResource::canEdit(new Company));

        $owner = $this->makeUser('owner', 'owner', $this->holding);
        $this->actingAs($owner);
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

    public function test_admin_can_edit_pos_only_outlet_settings_without_mutating_erp_fields(): void
    {
        $this->actingAs($this->admin);

        $outlet = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Gejayan',
            'address' => 'Jl. Affandi No. 10',
            'is_active' => true,
        ]);

        Livewire::test(EditOutlet::class, ['record' => $outlet->getRouteKey()])
            ->fillForm([
                'name' => 'Gejayan Baru',
                'address' => 'Jl. Affandi No. 12',
                'modal_awal' => 350000,
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $outlet->fresh();
        $this->assertSame('Gejayan', $fresh->name);
        $this->assertSame('Jl. Affandi No. 10', $fresh->address);
        $this->assertTrue($fresh->is_active);
        $this->assertEquals(350000, (float) $fresh->modal_awal);
        $this->assertDatabaseHas('activity_logs', ['action' => 'outlet.updated', 'subject_id' => $outlet->id]);
    }

    public function test_admin_can_set_keep_clear_and_rotate_shared_credentials_for_outlets_and_companies(): void
    {
        $this->actingAs($this->admin);

        $outlet = Outlet::create([
            'company_id' => $this->penjualan->id,
            'name' => 'Seturan',
            'address' => 'Jl. Seturan',
            'is_active' => true,
            'shared_username' => 'seturan.pos',
            'shared_password' => 'Kasir#2026',
        ]);

        Livewire::test(ListOutlets::class)
            ->assertCanSeeTableRecords([$outlet])
            ->assertSee('seturan.pos')
            ->assertSee('Kasir#2026');

        // Edit without changing password keeps existing hash & encrypted password
        Livewire::test(EditOutlet::class, ['record' => $outlet->getRouteKey()])
            ->fillForm(['modal_awal' => 200000, 'shared_password' => ''])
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

        // Company: rotate shared credentials via table action on read-only CompaniesTable
        Livewire::test(ListCompanies::class)
            ->callTableAction('rotateSharedCredential', $this->penjualan->fresh())
            ->assertHasNoTableActionErrors();

        $this->assertNotNull($this->penjualan->fresh()->shared_password);
        $this->assertDatabaseHas('activity_logs', ['action' => 'company.shared_credential_rotated', 'subject_id' => $this->penjualan->id]);
    }
}
