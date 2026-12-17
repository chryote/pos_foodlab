<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Coupon;
use App\Models\Feedback;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PayrollPeriod;
use App\Models\PurchaseOrder;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DevelopmentSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_database_seeder_works_on_fresh_database_and_is_idempotent(): void
    {
        config(['seeding.scale' => 0]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(5, Company::count());
        $this->assertSame(1, Outlet::count());
        $this->assertSame(42, DB::table('ingredients')->count());
        $this->assertSame(20, DB::table('products')->count());

        $admin = User::where('username', 'admin')->firstOrFail();
        $spv = User::where('username', 'spv1')->firstOrFail();
        $panel = Filament::getPanel('admin');

        $this->assertTrue($admin->canAccessPanel($panel));
        $this->assertTrue($spv->canAccessPanel($panel));
        $this->assertDatabaseHas('companies', ['code' => 'HOLDING', 'shared_username' => 'holding.staff']);
    }

    public function test_development_seeder_scales_dummy_data_with_integer_factor_and_resets_cleanly(): void
    {
        app(DevelopmentSeeder::class)->withScale(1)->run();

        $scale1Outlets = Outlet::count();
        $scale1Orders = Order::count();
        $scale1Coupons = Coupon::count();
        $scale1Feedback = Feedback::count();
        $scale1Payroll = PayrollPeriod::count();

        $this->assertSame(6, $scale1Outlets);
        $this->assertGreaterThan(100, $scale1Orders);
        $this->assertSame(10, $scale1Coupons);
        $this->assertSame(5, $scale1Feedback);
        $this->assertGreaterThan(0, PurchaseOrder::count());
        $this->assertGreaterThan(0, $scale1Payroll);

        $this->artisan('dev:seed', ['scale' => 2, '--force' => true])->assertExitCode(0);

        $scale2Outlets = Outlet::count();
        $scale2Orders = Order::count();
        $scale2Coupons = Coupon::count();
        $scale2Feedback = Feedback::count();
        $scale2Payroll = PayrollPeriod::count();

        $this->assertSame(7, $scale2Outlets);
        $this->assertGreaterThan($scale1Orders, $scale2Orders);
        $this->assertSame(20, $scale2Coupons);
        $this->assertSame(10, $scale2Feedback);
        $this->assertGreaterThanOrEqual($scale1Payroll, $scale2Payroll);
        $this->assertDatabaseHas('outlets', ['name' => 'Outlet Dev 1', 'shared_username' => 'dev1.pos']);

        // Scaling back down resets extra dev outlets/users cleanly.
        app(DevelopmentSeeder::class)->resetDummyState();

        $this->assertSame(6, Outlet::count());
        $this->assertDatabaseMissing('outlets', ['name' => 'Outlet Dev 1']);
        $this->assertSame(0, User::where('username', 'like', 'dev.%')->count());
        $this->assertSame(0, Order::count());
    }

    public function test_dev_seed_command_refuses_in_production_and_rejects_non_positive_scale(): void
    {
        $this->artisan('dev:seed', ['scale' => 0, '--force' => true])
            ->expectsOutputToContain('Scale harus berupa bilangan bulat >= 1')
            ->assertExitCode(1);

        app()->detectEnvironment(fn () => 'production');

        $this->artisan('dev:seed', ['scale' => 1, '--force' => true])
            ->expectsOutputToContain('Ditolak')
            ->assertExitCode(1);
    }
}
