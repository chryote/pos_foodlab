<?php

namespace Tests\Feature;

use App\Filament\Resources\MenuSchedules\MenuScheduleResource;
use App\Filament\Resources\MenuSchedules\Pages\CreateMenuSchedule;
use App\Filament\Resources\MenuSchedules\Pages\EditMenuSchedule;
use App\Filament\Resources\MenuSchedules\Pages\ListMenuSchedules;
use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\MenuSchedule;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Carbon\Carbon;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

class MenuScheduleTest extends TestCase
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

    private Product $cappucino;

    private Product $latte;

    private string $tokenA = 'tok-menu-a';

    private string $tokenB = 'tok-menu-b';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['pos.out_of_stock_mode' => 'block']);

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outletA = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);
        $this->outletB = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Terban']);

        $this->admin = $this->companyUser('admin', 'admin_pusat');
        $this->manager = $this->companyUser('manajer', 'manajer_holding');
        $this->owner = $this->companyUser('owner', 'owner');

        $this->kasirA = User::create(['name' => 'Kasir A', 'username' => 'kasira', 'password' => 'secret', 'is_active' => true]);
        $this->kasirB = User::create(['name' => 'Kasir B', 'username' => 'kasirb', 'password' => 'secret', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasirA->id, 'outlet_id' => $this->outletA->id, 'role' => 'kasir', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasirB->id, 'outlet_id' => $this->outletB->id, 'role' => 'kasir', 'is_active' => true]);

        DeviceProvisioning::create(['outlet_id' => $this->outletA->id, 'device_token' => $this->tokenA, 'provisioned_by' => $this->kasirA->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        DeviceProvisioning::create(['outlet_id' => $this->outletB->id, 'device_token' => $this->tokenB, 'provisioned_by' => $this->kasirB->id, 'provisioned_at' => now(), 'status' => 'aktif']);

        Shift::create(['outlet_id' => $this->outletA->id, 'kasir_id' => $this->kasirA->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);
        Shift::create(['outlet_id' => $this->outletB->id, 'kasir_id' => $this->kasirB->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        $category = ProductCategory::create(['name' => 'Kopi']);
        $this->cappucino = Product::create(['category_id' => $category->id, 'name' => 'Cappucino', 'price' => 22000, 'is_active' => true]);
        $this->latte = Product::create(['category_id' => $category->id, 'name' => 'Latte', 'price' => 20000, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function companyUser(string $username, string $role): User
    {
        $user = User::create(['name' => $username, 'username' => $username, 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert([
            'user_id' => $user->id,
            'company_id' => $this->holding->id,
            'role' => $role,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function placeOrder(User $kasir, string $token, Product $product)
    {
        return $this->actingAs($kasir)->post('/pos/orders?device_token='.$token, [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 50000,
        ]);
    }

    public function test_navigation_and_crud_permissions_are_enforced(): void
    {
        $this->assertSame('Master Data', MenuScheduleResource::getNavigationGroup());
        $this->assertSame('Menu Berjangka', MenuScheduleResource::getNavigationLabel());

        $this->actingAs($this->admin);
        $this->assertTrue(MenuScheduleResource::shouldRegisterNavigation());
        $this->assertTrue(MenuScheduleResource::canViewAny());
        $this->assertTrue(MenuScheduleResource::canCreate());
        $this->assertTrue(MenuScheduleResource::canEdit(new MenuSchedule));
        $this->assertTrue(MenuScheduleResource::canDelete(new MenuSchedule));

        $this->actingAs($this->manager);
        $this->assertTrue(MenuScheduleResource::shouldRegisterNavigation());
        $this->assertTrue(MenuScheduleResource::canViewAny());
        $this->assertTrue(MenuScheduleResource::canCreate());
        $this->assertTrue(MenuScheduleResource::canEdit(new MenuSchedule));
        $this->assertTrue(MenuScheduleResource::canDelete(new MenuSchedule));

        foreach ([$this->owner] as $viewer) {
            $this->actingAs($viewer);
            $this->assertTrue(MenuScheduleResource::shouldRegisterNavigation());
            $this->assertTrue(MenuScheduleResource::canViewAny());
            $this->assertFalse(MenuScheduleResource::canCreate());
            $this->assertFalse(MenuScheduleResource::canEdit(new MenuSchedule));
            $this->assertFalse(MenuScheduleResource::canDelete(new MenuSchedule));
        }

        $this->actingAs($this->companyUser('spv_prod', 'spv_produksi'));
        $this->assertFalse(MenuScheduleResource::shouldRegisterNavigation());
        $this->assertFalse(MenuScheduleResource::canViewAny());
    }

    public function test_admin_can_create_edit_and_delete_menu_berjangka_and_active_menu_is_not_listed_again(): void
    {
        $this->actingAs($this->admin);

        // Create schedule: Cappucino available 06:00 - 15:00 WIB everyday
        Livewire::test(CreateMenuSchedule::class)
            ->fillForm([
                'product_id' => $this->cappucino->id,
                'available_from' => '06:00',
                'available_until' => '15:00',
                'days_of_week' => [],
                'note' => 'Menu pagi & siang',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $schedule = MenuSchedule::where('product_id', $this->cappucino->id)->firstOrFail();
        $this->assertSame('06:00 - 15:00 WIB', $schedule->windowLabel());
        $this->assertSame('Setiap hari', $schedule->daysLabel());
        $this->assertTrue($schedule->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.menu_schedule_created']);

        // Cappucino already has an active restriction -> NOT listed again on Create form, while Latte IS listed
        $createComponent = Livewire::test(CreateMenuSchedule::class);
        $createOptions = $createComponent->instance()->form->getFlatFields()['product_id']->getOptions();
        $this->assertArrayNotHasKey($this->cappucino->id, $createOptions);
        $this->assertArrayHasKey($this->latte->id, $createOptions);

        // Direct submission of a duplicate active restriction for Cappucino is rejected
        Livewire::test(CreateMenuSchedule::class)
            ->fillForm([
                'product_id' => $this->cappucino->id,
                'available_from' => '08:00',
                'available_until' => '12:00',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['product_id']);

        // Same start and end time is rejected
        Livewire::test(CreateMenuSchedule::class)
            ->fillForm([
                'product_id' => $this->latte->id,
                'available_from' => '15:00',
                'available_until' => '15:00',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['available_until']);

        // Edit existing active schedule: its own product remains selectable and updates cleanly
        $editComponent = Livewire::test(EditMenuSchedule::class, ['record' => $schedule->getRouteKey()]);
        $editOptions = $editComponent->instance()->form->getFlatFields()['product_id']->getOptions();
        $this->assertArrayHasKey($this->cappucino->id, $editOptions);

        $editComponent
            ->fillForm([
                'available_from' => '07:00',
                'available_until' => '14:00',
                'days_of_week' => [6, 7],
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $schedule->refresh();
        $this->assertSame('07:00 - 14:00 WIB', $schedule->windowLabel());
        $this->assertSame('Sab, Min', $schedule->daysLabel());
        $this->assertFalse($schedule->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.menu_schedule_updated']);

        // Even when deactivated, Cappucino still has a Menu Berjangka record -> NOT listed on Create form
        $createAfterDisable = Livewire::test(CreateMenuSchedule::class);
        $optionsAfterDisable = $createAfterDisable->instance()->form->getFlatFields()['product_id']->getOptions();
        $this->assertArrayNotHasKey($this->cappucino->id, $optionsAfterDisable);
        $this->assertArrayHasKey($this->latte->id, $optionsAfterDisable);

        // Delete from list table -> Cappucino becomes selectable again
        Livewire::test(ListMenuSchedules::class)
            ->assertCanSeeTableRecords([$schedule])
            ->callAction(TestAction::make('delete')->table($schedule));

        $this->assertDatabaseMissing('menu_schedules', ['id' => $schedule->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.menu_schedule_deleted']);

        $createAfterDelete = Livewire::test(CreateMenuSchedule::class);
        $optionsAfterDelete = $createAfterDelete->instance()->form->getFlatFields()['product_id']->getOptions();
        $this->assertArrayHasKey($this->cappucino->id, $optionsAfterDelete);
    }

    public function test_global_jam_tersedia_allows_within_window_and_blocks_outside_across_all_outlets(): void
    {
        MenuSchedule::create([
            'product_id' => $this->cappucino->id,
            'available_from' => '06:00:00',
            'available_until' => '15:00:00',
            'days_of_week' => null,
            'note' => 'Menu pagi & siang',
            'is_active' => true,
        ]);

        // Inside Jam Tersedia (14:59 WIB): Cappucino is available and purchasable on Outlet A
        Carbon::setTestNow(Carbon::create(2026, 12, 24, 14, 59, 0, 'Asia/Jakarta'));

        $this->actingAs($this->kasirA)
            ->get('/pos?device_token='.$this->tokenA)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.products', function ($products): bool {
                    $byName = collect($products)->keyBy('name');

                    return $byName['Cappucino']['scheduledUnavailable'] === false
                        && $byName['Latte']['scheduledUnavailable'] === false
                        && count($byName['Cappucino']['availableSchedules']) === 1
                        && $byName['Cappucino']['availableSchedules'][0]['from'] === '06:00'
                        && $byName['Cappucino']['availableSchedules'][0]['until'] === '15:00';
                }));

        $this->placeOrder($this->kasirA, $this->tokenA, $this->cappucino)->assertSessionHasNoErrors();
        $this->assertSame(1, Order::count());

        // Outside Jam Tersedia (15:00 WIB and 05:59 WIB): Cappucino becomes Habis on ALL outlets (A and B), even if stockMode = warn
        config(['pos.out_of_stock_mode' => 'warn']);

        foreach ([
            Carbon::create(2026, 12, 24, 15, 0, 0, 'Asia/Jakarta'),
            Carbon::create(2026, 12, 25, 5, 59, 0, 'Asia/Jakarta'),
        ] as $outsideTime) {
            Carbon::setTestNow($outsideTime);

            foreach ([[$this->kasirA, $this->tokenA], [$this->kasirB, $this->tokenB]] as [$kasir, $token]) {
                $this->actingAs($kasir)
                    ->get('/pos?device_token='.$token)
                    ->assertOk()
                    ->assertInertia(fn (Assert $page) => $page
                        ->where('categories.0.products', function ($products): bool {
                            $byName = collect($products)->keyBy('name');

                            return $byName['Cappucino']['scheduledUnavailable'] === true
                                && $byName['Latte']['scheduledUnavailable'] === false;
                        }));

                $this->placeOrder($kasir, $token, $this->cappucino)
                    ->assertSessionHasErrors('items');
            }
        }

        // Latte (without restriction) can still be purchased at 15:00 WIB
        Carbon::setTestNow(Carbon::create(2026, 12, 24, 15, 0, 0, 'Asia/Jakarta'));
        $this->placeOrder($this->kasirB, $this->tokenB, $this->latte)->assertSessionHasNoErrors();
        $this->assertSame(2, Order::count());
    }

    public function test_overnight_window_day_filter_and_inactive_toggle(): void
    {
        // Available 08:00 - 14:00 only on Saturday (6) and Sunday (7)
        $weekendWindow = MenuSchedule::create([
            'product_id' => $this->cappucino->id,
            'available_from' => '08:00:00',
            'available_until' => '14:00:00',
            'days_of_week' => [6, 7],
            'is_active' => true,
        ]);

        // Thursday 2026-12-24 at 10:00 -> not weekend -> unavailable (Habis)
        $this->assertTrue($weekendWindow->isUnavailableAt(Carbon::create(2026, 12, 24, 10, 0, 0, 'Asia/Jakarta')));
        // Saturday 2026-12-26 at 08:00 -> available
        $this->assertFalse($weekendWindow->isUnavailableAt(Carbon::create(2026, 12, 26, 8, 0, 0, 'Asia/Jakarta')));
        // Saturday 2026-12-26 at 13:59 -> available
        $this->assertFalse($weekendWindow->isUnavailableAt(Carbon::create(2026, 12, 26, 13, 59, 0, 'Asia/Jakarta')));
        // Saturday 2026-12-26 at 14:00 -> unavailable (Habis)
        $this->assertTrue($weekendWindow->isUnavailableAt(Carbon::create(2026, 12, 26, 14, 0, 0, 'Asia/Jakarta')));

        // Inactive rule -> always available
        $weekendWindow->update(['is_active' => false]);
        $this->assertFalse($weekendWindow->isUnavailableAt(Carbon::create(2026, 12, 24, 10, 0, 0, 'Asia/Jakarta')));

        // Overnight available window 18:00 - 02:00 every day
        $overnight = MenuSchedule::create([
            'product_id' => $this->latte->id,
            'available_from' => '18:00:00',
            'available_until' => '02:00:00',
            'days_of_week' => null,
            'is_active' => true,
        ]);

        $this->assertFalse($overnight->isUnavailableAt(Carbon::create(2026, 12, 24, 18, 0, 0, 'Asia/Jakarta')));
        $this->assertFalse($overnight->isUnavailableAt(Carbon::create(2026, 12, 25, 1, 30, 0, 'Asia/Jakarta')));
        $this->assertTrue($overnight->isUnavailableAt(Carbon::create(2026, 12, 25, 2, 0, 0, 'Asia/Jakarta')));
        $this->assertTrue($overnight->isUnavailableAt(Carbon::create(2026, 12, 25, 12, 0, 0, 'Asia/Jakarta')));
    }
}
