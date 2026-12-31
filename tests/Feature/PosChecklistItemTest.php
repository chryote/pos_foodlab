<?php

namespace Tests\Feature;

use App\Filament\Resources\PosChecklistItems\Pages\CreatePosChecklistItem;
use App\Filament\Resources\PosChecklistItems\Pages\EditPosChecklistItem;
use App\Filament\Resources\PosChecklistItems\Pages\ListPosChecklistItems;
use App\Filament\Resources\PosChecklistItems\PosChecklistItemResource;
use App\Models\Company;
use App\Models\Outlet;
use App\Models\PosChecklistItem;
use App\Models\Shift;
use App\Models\ShiftChecklist;
use App\Models\User;
use App\Models\UserOutletRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

class PosChecklistItemTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $penjualan;

    private Outlet $outletA;

    private Outlet $outletB;

    private User $admin;

    private User $manager;

    private User $owner;

    private User $kasirA;

    private User $kasirB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outletA = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru', 'modal_awal' => 300000]);
        $this->outletB = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Terban', 'modal_awal' => 250000]);

        $this->admin = $this->companyUser('admin', 'admin_pusat', $this->holding);
        $this->manager = $this->companyUser('manajer', 'manajer_holding', $this->holding);
        $this->owner = $this->companyUser('owner', 'owner', $this->holding);

        $this->kasirA = User::create(['name' => 'Kasir A', 'username' => 'kasira', 'password' => 'secret', 'is_active' => true]);
        $this->kasirB = User::create(['name' => 'Kasir B', 'username' => 'kasirb', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasirA->id, 'outlet_id' => $this->outletA->id, 'role' => 'kasir', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasirB->id, 'outlet_id' => $this->outletB->id, 'role' => 'kasir', 'is_active' => true]);
    }

    private function companyUser(string $username, string $role, Company $company): User
    {
        $user = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function checklistSessionFor(Outlet $outlet, User $kasir): array
    {
        return [
            'pos_outlet_id' => $outlet->id,
            'pos_login.pending_checklist' => true,
            'pos_login.checked_in_staff' => [
                $kasir->id => [
                    'attendance_log_id' => null,
                    'checked_in_at' => now()->toIso8601String(),
                ],
            ],
        ];
    }

    public function test_default_checklist_items_are_seeded_and_crud_permissions_enforced(): void
    {
        $this->assertSame(['meja', 'tv', 'mesin', 'alat'], PosChecklistItem::activeKeys());
        $this->assertSame('Master Data', PosChecklistItemResource::getNavigationGroup());

        $this->actingAs($this->admin);
        $this->assertTrue(PosChecklistItemResource::shouldRegisterNavigation());
        $this->assertTrue(PosChecklistItemResource::canViewAny());
        $this->assertTrue(PosChecklistItemResource::canCreate());
        $this->assertTrue(PosChecklistItemResource::canEdit(new PosChecklistItem));
        $this->assertTrue(PosChecklistItemResource::canDelete(new PosChecklistItem));

        $this->actingAs($this->manager);
        $this->assertTrue(PosChecklistItemResource::shouldRegisterNavigation());
        $this->assertTrue(PosChecklistItemResource::canViewAny());
        $this->assertTrue(PosChecklistItemResource::canCreate());
        $this->assertTrue(PosChecklistItemResource::canEdit(new PosChecklistItem));
        $this->assertTrue(PosChecklistItemResource::canDelete(new PosChecklistItem));

        foreach ([$this->owner] as $viewer) {
            $this->actingAs($viewer);
            $this->assertTrue(PosChecklistItemResource::shouldRegisterNavigation());
            $this->assertTrue(PosChecklistItemResource::canViewAny());
            $this->assertFalse(PosChecklistItemResource::canCreate());
            $this->assertFalse(PosChecklistItemResource::canEdit(new PosChecklistItem));
            $this->assertFalse(PosChecklistItemResource::canDelete(new PosChecklistItem));
        }

        $this->actingAs($this->companyUser('spv_prod', 'spv_produksi', $this->holding));
        $this->assertFalse(PosChecklistItemResource::shouldRegisterNavigation());
        $this->assertFalse(PosChecklistItemResource::canViewAny());
    }

    public function test_admin_can_create_edit_and_delete_pos_checklist_items(): void
    {
        $this->actingAs($this->admin);

        // Create with explicit key
        Livewire::test(CreatePosChecklistItem::class)
            ->fillForm([
                'label' => 'Cek stok es batu & susu',
                'key' => 'stok_es',
                'sort_order' => 5,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = PosChecklistItem::where('key', 'stok_es')->firstOrFail();
        $this->assertSame('Cek stok es batu & susu', $created->label);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.pos_checklist_created']);

        // Create without explicit key auto-generates unique key
        Livewire::test(CreatePosChecklistItem::class)
            ->fillForm([
                'label' => 'Siapkan cup & tutup',
                'sort_order' => 6,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $autoKeyed = PosChecklistItem::where('label', 'Siapkan cup & tutup')->firstOrFail();
        $this->assertSame('siapkan_cup_tutup', $autoKeyed->key);

        // Duplicate key rejected
        Livewire::test(CreatePosChecklistItem::class)
            ->fillForm([
                'label' => 'Duplikat',
                'key' => 'stok_es',
            ])
            ->call('create')
            ->assertHasFormErrors(['key']);

        // Edit label & toggle active
        Livewire::test(EditPosChecklistItem::class, ['record' => $created->getRouteKey()])
            ->fillForm([
                'label' => 'Cek stok es batu, susu, dan sirup',
                'sort_order' => 10,
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $created->refresh();
        $this->assertSame('Cek stok es batu, susu, dan sirup', $created->label);
        $this->assertFalse($created->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.pos_checklist_updated']);

        // Delete from list table
        Livewire::test(ListPosChecklistItems::class)
            ->assertCanSeeTableRecords([$created, $autoKeyed])
            ->callAction(TestAction::make('delete')->table($autoKeyed));

        $this->assertDatabaseMissing('pos_checklist_items', ['id' => $autoKeyed->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.pos_checklist_deleted']);
    }

    public function test_checklist_crud_changes_apply_across_all_outlets_in_pos_login(): void
    {
        $this->actingAs($this->admin);

        // Add an active item and deactivate 'tv'
        Livewire::test(CreatePosChecklistItem::class)
            ->fillForm([
                'label' => 'Pastikan stok gelas cukup',
                'key' => 'gelas',
                'sort_order' => 0,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $tv = PosChecklistItem::where('key', 'tv')->firstOrFail();
        Livewire::test(EditPosChecklistItem::class, ['record' => $tv->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $expectedKeys = ['gelas', 'meja', 'mesin', 'alat'];

        Auth::logout();

        // Both Outlet A and Outlet B receive the updated global checklist in sort_order
        foreach ([[$this->outletA, $this->kasirA], [$this->outletB, $this->kasirB]] as [$outlet, $kasir]) {
            $this->actingAs($kasir)
                ->withSession($this->checklistSessionFor($outlet, $kasir))
                ->get(route('pos.login'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('step', 'checklist')
                    ->where('checklistItems', [
                        ['id' => 'gelas', 'label' => 'Pastikan stok gelas cukup'],
                        ['id' => 'meja', 'label' => 'Bersihkan meja & area booth'],
                        ['id' => 'mesin', 'label' => 'Nyalakan & panaskan mesin kopi'],
                        ['id' => 'alat', 'label' => 'Cek kelengkapan alat kasir (printer, laci kas)'],
                    ]));
        }

        // Submitting old list (missing 'gelas') or inactive item is rejected
        $this->actingAs($this->kasirA)
            ->withSession($this->checklistSessionFor($this->outletA, $this->kasirA))
            ->post(route('pos.login.checklist'), ['items' => ['meja', 'mesin', 'alat']])
            ->assertSessionHasErrors('items');

        $this->actingAs($this->kasirA)
            ->withSession($this->checklistSessionFor($this->outletA, $this->kasirA))
            ->post(route('pos.login.checklist'), ['items' => ['gelas', 'meja', 'tv', 'mesin', 'alat']])
            ->assertSessionHasErrors('items.2');

        // Submitting exact active items opens shift and records ShiftChecklist rows for Outlet B too
        $this->actingAs($this->kasirB)
            ->withSession($this->checklistSessionFor($this->outletB, $this->kasirB))
            ->post(route('pos.login.checklist'), ['items' => $expectedKeys])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasNoErrors();

        $shiftB = Shift::where('outlet_id', $this->outletB->id)->where('kasir_id', $this->kasirB->id)->firstOrFail();
        $this->assertSame($expectedKeys, $shiftB->checklists()->pluck('item_key')->all());
        $this->assertTrue(PosChecklistItem::where('key', 'gelas')->firstOrFail()->isUsedInShifts());

        // Key becomes locked in edit form once referenced in shift_checklists
        $this->assertSame(
            ['gelas', 'meja', 'mesin', 'alat'],
            ShiftChecklist::where('shift_id', $shiftB->id)->pluck('item_key')->all(),
        );
    }

    public function test_pos_login_succeeds_when_all_checklist_items_are_inactive(): void
    {
        PosChecklistItem::query()->update(['is_active' => false]);

        $this->actingAs($this->kasirA)
            ->withSession($this->checklistSessionFor($this->outletA, $this->kasirA))
            ->get(route('pos.login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('step', 'checklist')
                ->where('checklistItems', []));

        $this->actingAs($this->kasirA)
            ->withSession($this->checklistSessionFor($this->outletA, $this->kasirA))
            ->post(route('pos.login.checklist'), ['items' => []])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasNoErrors();

        $shiftA = Shift::where('outlet_id', $this->outletA->id)->where('kasir_id', $this->kasirA->id)->firstOrFail();
        $this->assertCount(0, $shiftA->checklists);
    }
}
