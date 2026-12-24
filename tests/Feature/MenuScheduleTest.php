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

        foreach ([$this->manager, $this->owner] as $viewer) {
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

    public function test_admin_can_create_edit_and_delete_menu_berjangka_and_logs_activity(): void
    {
        $this->actingAs($this->admin);

        // Create schedule: Cappucino unavailable starting 15:00 everyday
        Livewire::test(CreateMenuSchedule::class)
            ->fillForm([
                'product_id' => $this->cappucino->id,
                'unavailable_from' => '15:00',
                'unavailable_until' => null,
                'days_of_week' => [],
                'note' => 'Menu pagi & siang',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $schedule = MenuSchedule::where('product_id', $this->cappucino->id)->firstOrFail();
        $this->assertSame('Mulai 15:00 WIB', $schedule->windowLabel());
        $this->assertSame('Setiap hari', $schedule->daysLabel());
        $this->assertTrue($schedule->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.menu_schedule_created']);

        // Same start and end time is rejected
        Livewire::test(CreateMenuSchedule::class)
            ->fillForm([
                'product_id' => $this->latte->id,
                'unavailable_from' => '15:00',
                'unavailable_until' => '15:00',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['unavailable_until']);

        // Edit schedule
        Livewire::test(EditMenuSchedule::class, ['record' => $schedule->getRouteKey()])
            ->fillForm([
                'unavailable_from' => '15:00',
                'unavailable_until' => '18:00',
                'days_of_week' => [6, 7],
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $schedule->refresh();
        $this->assertSame('15:00 - 18:00 WIB', $schedule->windowLabel());
        $this->assertSame('Sab, Min', $schedule->daysLabel());
        $this->assertFalse($schedule->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.menu_schedule_updated']);

        // Delete from list table
        Livewire::test(ListMenuSchedules::class)
            ->assertCanSeeTableRecords([$schedule])
            ->callAction(TestAction::make('delete')->table($schedule));

        $this->assertDatabaseMissing('menu_schedules', ['id' => $schedule->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.menu_schedule_deleted']);
    }

    public function test_global_schedule_marks_menu_unavailable_across_all_outlets_and_blocks_orders(): void
    {
        MenuSchedule::create([
            'product_id' => $this->cappucino->id,
            'unavailable_from' => '15:00:00',
            'unavailable_until' => null,
            'days_of_week' => null,
            'note' => 'Habis mulai sore',
            'is_active' => true,
        ]);

        // Before 15:00 WIB: Cappucino available and purchasable on Outlet A
        Carbon::setTestNow(Carbon::create(2026, 12, 24, 14, 59, 0, 'Asia/Jakarta'));

        $this->actingAs($this->kasirA)
            ->get('/pos?device_token='.$this->tokenA)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.products', function ($products): bool {
                    $byName = collect($products)->keyBy('name');

                    return $byName['Cappucino']['scheduledUnavailable'] === false
                        && $byName['Latte']['scheduledUnavailable'] === false
                        && count($byName['Cappucino']['unavailableSchedules']) === 1
                        && $byName['Cappucino']['unavailableSchedules'][0]['from'] === '15:00';
                }));

        $this->placeOrder($this->kasirA, $this->tokenA, $this->cappucino)->assertSessionHasNoErrors();
        $this->assertSame(1, Order::count());

        // At 15:00 WIB: Cappucino becomes unavailable on ALL outlets (A and B), even if stockMode = warn
        Carbon::setTestNow(Carbon::create(2026, 12, 24, 15, 0, 0, 'Asia/Jakarta'));
        config(['pos.out_of_stock_mode' => 'warn']);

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

        // Latte (unscheduled) can still be purchased at 15:00 WIB
        $this->placeOrder($this->kasirB, $this->tokenB, $this->latte)->assertSessionHasNoErrors();
        $this->assertSame(2, Order::count());
    }

    public function test_optional_end_time_overnight_window_day_filter_and_inactive_toggle(): void
    {
        // Window 15:00 - 18:00 on Saturday (6) and Sunday (7)
        $weekendWindow = MenuSchedule::create([
            'product_id' => $this->cappucino->id,
            'unavailable_from' => '15:00:00',
            'unavailable_until' => '18:00:00',
            'days_of_week' => [6, 7],
            'is_active' => true,
        ]);

        // Thursday 2026-12-24 at 16:00 -> not weekend -> available
        $this->assertFalse($weekendWindow->isActiveAt(Carbon::create(2026, 12, 24, 16, 0, 0, 'Asia/Jakarta')));
        // Saturday 2026-12-26 at 15:00 -> unavailable
        $this->assertTrue($weekendWindow->isActiveAt(Carbon::create(2026, 12, 26, 15, 0, 0, 'Asia/Jakarta')));
        // Saturday 2026-12-26 at 17:59 -> unavailable
        $this->assertTrue($weekendWindow->isActiveAt(Carbon::create(2026, 12, 26, 17, 59, 0, 'Asia/Jakarta')));
        // Saturday 2026-12-26 at 18:00 -> available again
        $this->assertFalse($weekendWindow->isActiveAt(Carbon::create(2026, 12, 26, 18, 0, 0, 'Asia/Jakarta')));

        // Inactive rule -> always available
        $weekendWindow->update(['is_active' => false]);
        $this->assertFalse($weekendWindow->isActiveAt(Carbon::create(2026, 12, 26, 16, 0, 0, 'Asia/Jakarta')));

        // Overnight window 22:00 - 06:00 every day
        $overnight = MenuSchedule::create([
            'product_id' => $this->latte->id,
            'unavailable_from' => '22:00:00',
            'unavailable_until' => '06:00:00',
            'days_of_week' => null,
            'is_active' => true,
        ]);

        $this->assertTrue($overnight->isActiveAt(Carbon::create(2026, 12, 24, 22, 0, 0, 'Asia/Jakarta')));
        $this->assertTrue($overnight->isActiveAt(Carbon::create(2026, 12, 25, 2, 30, 0, 'Asia/Jakarta')));
        $this->assertFalse($overnight->isActiveAt(Carbon::create(2026, 12, 25, 6, 0, 0, 'Asia/Jakarta')));
        $this->assertFalse($overnight->isActiveAt(Carbon::create(2026, 12, 25, 12, 0, 0, 'Asia/Jakarta')));
    }
}
