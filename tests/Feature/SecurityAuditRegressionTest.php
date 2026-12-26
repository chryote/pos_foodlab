<?php

namespace Tests\Feature;

use App\Filament\Pages\PantauStok;
use App\Filament\Resources\CancellationRequests\Pages\ListCancellationRequests;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Feedbacks\Pages\ListFeedbacks;
use App\Filament\Resources\Outlets\Pages\ListOutlets;
use App\Filament\Support\TableExporter;
use App\Models\CancellationRequest;
use App\Models\Company;
use App\Models\Feedback;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutletRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Security audit hardening & regression tests across auth, /pos, /admin, and stock.
 */
class SecurityAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    private Company $produksi;

    private Company $penjualan;

    private Outlet $outlet;

    private User $admin;

    private User $manager;

    private User $owner;

    private User $spvProduksi;

    private User $kasir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('local');
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding', 'is_active' => true]);
        $this->produksi = Company::create(['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi', 'is_active' => true]);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan', 'is_active' => true]);

        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru', 'modal_awal' => 100000, 'is_active' => true]);
        $this->outlet->setOutletPin('123456');

        $this->admin = $this->makeCompanyUser('admin.sec', 'admin_pusat', $this->holding);
        $this->manager = $this->makeCompanyUser('manager.sec', 'manajer_holding', $this->holding);
        $this->owner = $this->makeCompanyUser('owner.sec', 'owner', $this->holding);
        $this->spvProduksi = $this->makeCompanyUser('spvprod.sec', 'spv_produksi', $this->produksi);

        $this->kasir = User::create(['name' => 'Kasir Sec', 'username' => 'kasir.sec', 'password' => 'SecretPass#1', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
    }

    private function makeCompanyUser(string $username, string $role, Company $company): User
    {
        $user = User::create(['name' => ucfirst($username), 'username' => $username, 'password' => 'SecretPass#1', 'is_active' => true]);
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

    public function test_untrusted_x_forwarded_for_spoofing_cannot_bypass_login_rate_limiter(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
                ->withHeaders(['X-Forwarded-For' => '203.0.113.'.($i + 1)])
                ->post('/staff/login/credential', [
                    'username' => 'admin.sec',
                    'password' => 'wrong-pass',
                ])
                ->assertSessionHasErrors('password');
        }

        // Even with a different spoofed X-Forwarded-For and the right password, lockout holds
        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.250'])
            ->post('/staff/login/credential', [
                'username' => 'admin.sec',
                'password' => 'SecretPass#1',
            ]);

        $response->assertSessionHasErrors('password');
        $this->assertStringContainsString('Terlalu banyak percobaan', session('errors')->first('password'));
        $this->assertGuest();
    }

    public function test_global_identifier_throttle_locks_pos_pin_across_rotating_trusted_proxy_ips(): void
    {
        $sessionData = [
            'pos_outlet_id' => $this->outlet->id,
            'pos_login.role' => 'kasir',
            'pos_login.credential_verified_at' => now()->toIso8601String(),
        ];

        for ($i = 0; $i < 15; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
                ->withHeaders(['X-Forwarded-For' => '198.51.100.'.($i + 10)])
                ->withSession($sessionData)
                ->post('/pos/login/pin', ['pin' => '000000'])
                ->assertSessionHasErrors('pin');
        }

        // 16th attempt from another forwarded IP with the REAL PIN is still locked out
        $response = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.200'])
            ->withSession($sessionData)
            ->post('/pos/login/pin', ['pin' => '123456']);

        $response->assertSessionHasErrors('pin');
        $this->assertStringContainsString('Terlalu banyak percobaan', session('errors')->first('pin'));
    }

    public function test_pos_attendance_requires_pos_auth_and_rejects_backoffice_or_pending_checklist_users(): void
    {
        // Unauthenticated -> redirected to pos login
        $this->post(route('pos.attendance.store'), ['kasir_id' => $this->kasir->id])
            ->assertRedirect(route('pos.login'));

        // Back-office user (no kasir/barista role) -> logged out and redirected
        $this->actingAs($this->spvProduksi)
            ->post(route('pos.attendance.store'), ['kasir_id' => $this->kasir->id])
            ->assertRedirect(route('pos.login'));
        $this->assertGuest();

        // Kasir still stuck on pending_checklist -> redirected back to login
        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id, 'pos_login.pending_checklist' => true])
            ->post(route('pos.attendance.store'), ['kasir_id' => $this->kasir->id])
            ->assertRedirect(route('pos.login'));
        $this->assertDatabaseCount('attendance_logs', 0);
    }

    public function test_resolve_for_pos_aborts_403_instead_of_falling_back_to_first_outlet(): void
    {
        $req = Request::create('/pos/test', 'GET');
        $req->setLaravelSession(app('session.store'));

        $this->expectException(HttpException::class);

        try {
            Outlet::resolveForPos($req);
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            throw $e;
        }
    }

    public function test_pos_and_staff_shared_credential_logins_regenerate_session_id(): void
    {
        $this->outlet->update(['shared_username' => 'kotabaru.pos', 'shared_password' => 'StrongPass#99']);
        $this->penjualan->update(['shared_username' => 'penjualan.staff', 'shared_password' => 'StrongStaff#99']);

        $this->get('/pos/login')->assertOk();
        $beforePos = session()->getId();
        $this->post('/pos/login/credential', ['username' => 'kotabaru.pos', 'password' => 'StrongPass#99'])
            ->assertRedirect(route('pos.login'));
        $this->assertNotSame($beforePos, session()->getId());

        $this->get('/staff/login')->assertOk();
        $beforeStaff = session()->getId();
        $this->post('/staff/login/credential', ['username' => 'penjualan.staff', 'password' => 'StrongStaff#99'])
            ->assertRedirect(route('staff.login'));
        $this->assertNotSame($beforeStaff, session()->getId());
    }

    public function test_production_environment_disables_staff_face_bypass_and_hides_preview(): void
    {
        config(['review.demo_face_bypass' => true]);
        $this->app['env'] = 'production';

        $this->get('/preview')->assertNotFound();

        $this->withSession(['_token' => 'prod-csrf'])
            ->post('/staff/login/credential', [
                '_token' => 'prod-csrf',
                'username' => 'spvprod.sec',
                'password' => 'SecretPass#1',
            ])->assertRedirect(route('staff.login'));

        // Must NOT auto-login; must stop at face step with guest state
        $this->assertGuest();
        $this->assertSame($this->spvProduksi->id, session('staff_login.user_id'));
    }

    public function test_shared_credential_rotation_generates_strong_non_numeric_password(): void
    {
        $password = $this->outlet->rotateSharedCredential('kotabaru.pos');

        $this->assertGreaterThanOrEqual(12, strlen($password));
        $this->assertMatchesRegularExpression('/[A-Za-z]/', $password);
        $this->assertMatchesRegularExpression('/#/', $password);
        $this->assertMatchesRegularExpression('/\d/', $password);
    }

    public function test_read_only_management_and_non_admins_cannot_invoke_privileged_filament_actions(): void
    {
        $shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);
        $order = Order::create([
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
            'kasir_id' => $this->kasir->id,
            'invoice_no' => 'INV-SEC-001',
            'queue_no' => 1,
            'total' => 15000,
            'payment_method' => 'tunai',
            'status' => 'diproses',
            'created_at' => now(),
        ]);
        $cancellation = CancellationRequest::create([
            'order_id' => $order->id,
            'requested_by' => $this->kasir->id,
            'status' => 'menunggu',
            'requested_at' => now(),
        ]);
        $feedback = Feedback::create([
            'user_id' => $this->spvProduksi->id,
            'category' => 'saran',
            'priority' => 'sedang',
            'message' => 'Test feedback',
            'status' => 'baru',
        ]);
        $milk = Ingredient::create(['code' => 'RM-SEC-001', 'name' => 'Susu Sec', 'category' => 'Bahan baku', 'unit' => 'ml', 'cost_per_unit' => 10, 'is_active' => true]);

        foreach ([$this->manager, $this->owner] as $readOnlyUser) {
            $this->actingAs($readOnlyUser);

            Livewire::test(ListOutlets::class)
                ->assertActionHidden(TestAction::make('rotatePin')->table($this->outlet))
                ->assertActionHidden(TestAction::make('rotateSharedCredential')->table($this->outlet))
                ->assertActionHidden(TestAction::make('toggleActive')->table($this->outlet))
                ->call('mountAction', 'rotatePin', [], ['table' => true, 'recordKey' => (string) $this->outlet->getKey()])
                ->assertSet('mountedActions', [])
                ->call('mountAction', 'toggleActive', [], ['table' => true, 'recordKey' => (string) $this->outlet->getKey()])
                ->assertSet('mountedActions', []);

            Livewire::test(ListCompanies::class)
                ->assertActionHidden(TestAction::make('rotateSharedCredential')->table($this->penjualan))
                ->assertActionHidden(TestAction::make('toggleActive')->table($this->penjualan))
                ->call('mountAction', 'toggleActive', [], ['table' => true, 'recordKey' => (string) $this->penjualan->getKey()])
                ->assertSet('mountedActions', []);

            Livewire::test(ListCancellationRequests::class)
                ->assertActionHidden(TestAction::make('approve')->table($cancellation))
                ->assertActionHidden(TestAction::make('reject')->table($cancellation))
                ->call('mountAction', 'approve', [], ['table' => true, 'recordKey' => (string) $cancellation->getKey()])
                ->assertSet('mountedActions', []);

            Livewire::test(PantauStok::class)
                ->assertActionHidden('inputStok')
                ->call('mountAction', 'inputStok')
                ->assertSet('mountedActions', []);
        }

        // Non-admin user on Feedback cannot update feedback status
        $this->actingAs($this->spvProduksi);
        Livewire::test(ListFeedbacks::class)
            ->assertActionHidden(TestAction::make('updateStatus')->table($feedback))
            ->call('mountAction', 'updateStatus', [], ['table' => true, 'recordKey' => (string) $feedback->getKey()])
            ->assertSet('mountedActions', []);

        $this->assertSame('menunggu', $cancellation->fresh()->status);
        $this->assertSame('baru', $feedback->fresh()->status);
        $this->assertTrue((bool) $this->outlet->fresh()->is_active);
        $this->assertDatabaseCount('ingredient_stocks', 0);
    }

    public function test_table_exporter_neutralizes_formula_injection_while_preserving_numbers(): void
    {
        ob_start();
        TableExporter::write('csv', ['=HEADER', 'Nama', 'Nilai', 'Negatif'], collect([
            ['=CMD|calc!A0', '+SUM(1,2)', 150000, -250],
            ['-1+1', '@IMPORT', "\tPAYLOAD", "\rINJECT"],
        ]));
        $csv = ob_get_clean();

        $this->assertStringContainsString("'=HEADER", $csv);
        $this->assertStringContainsString("'=CMD|calc!A0", $csv);
        $this->assertStringContainsString("'+SUM(1,2)", $csv);
        $this->assertStringContainsString("'-1+1", $csv);
        $this->assertStringContainsString("'@IMPORT", $csv);
        $this->assertStringContainsString("'\tPAYLOAD", $csv);
        $this->assertStringContainsString("'\rINJECT", $csv);
        $this->assertStringContainsString(',150000,-250', $csv);
    }

    public function test_admin_stock_management_and_pos_checkout_and_offline_sync_work_without_regression(): void
    {
        $cat = ProductCategory::create(['name' => 'Kopi']);
        $coffee = Product::create(['category_id' => $cat->id, 'name' => 'Latte', 'price' => 20000, 'is_active' => true]);
        $milk = Ingredient::create([
            'code' => 'RM-DAI-099',
            'name' => 'Susu Segar',
            'category' => 'Bahan baku',
            'unit' => 'ml',
            'cost_per_unit' => 20,
            'track_expiry' => true,
            'shelf_life_days' => 14,
            'is_active' => true,
        ]);
        ProductIngredient::create(['product_id' => $coffee->id, 'ingredient_id' => $milk->id, 'qty_per_unit' => 150]);

        // 1. /admin: Admin Pusat inputs initial stock via PantauStok
        $this->actingAs($this->admin);
        Livewire::test(PantauStok::class)
            ->callAction('inputStok', [
                'outlet_id' => $this->outlet->id,
                'ingredient_id' => $milk->id,
                'mode' => 'add',
                'qty' => 500,
                'lot_no' => 'LOT-INIT',
                'expiry_date' => now()->addDays(10)->toDateString(),
                'reason' => 'stok_awal',
            ])
            ->assertHasNoActionErrors();

        $this->assertEquals(500.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->value('current_stock'));
        $this->assertEquals(500.0, (float) OutletStockLot::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->sum('qty_remaining'));

        // 2. /pos: Cashier opens shift via POS & sells 2 lattes (-300 ml)
        $shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);

        config(['pos.out_of_stock_mode' => 'block']);
        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post('/pos/orders', [
                'items' => [['product_id' => $coffee->id, 'qty' => 2]],
                'payment_method' => 'tunai',
                'tunai_dibayar' => 50000,
            ])
            ->assertRedirect(route('pos.home'))
            ->assertSessionHasNoErrors();

        $this->assertEquals(200.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->value('current_stock'));

        // Selling 2 more lattes (needs 300 ml > 200 ml) is blocked in block mode
        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post('/pos/orders', [
                'items' => [['product_id' => $coffee->id, 'qty' => 2]],
                'payment_method' => 'tunai',
                'tunai_dibayar' => 50000,
            ])
            ->assertSessionHasErrors('items');
        $this->assertEquals(200.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->value('current_stock'));

        // 3. /pos/orders/sync: Rejects malformed client_invoice_no & clamps ancient created_at (>72h)
        $syncResp = $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->postJson('/pos/orders/sync', [
                'orders' => [
                    [
                        'idempotency_key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                        'client_invoice_no' => 'BAD INVOICE / #1',
                        'created_at' => now()->subDays(15)->toIso8601String(),
                        'items' => [['product_id' => $coffee->id, 'qty' => 1]],
                        'payment_method' => 'qris',
                    ],
                ],
            ]);

        $syncResp->assertOk()->assertJsonPath('results.0.status', 'synced');
        $syncedInvoice = $syncResp->json('results.0.receipt.invoiceNo');
        $this->assertStringStartsWith('OFF-', $syncedInvoice);
        $this->assertNotSame('BAD INVOICE / #1', $syncedInvoice);
        $syncedOrder = Order::where('invoice_no', $syncedInvoice)->firstOrFail();
        $this->assertTrue($syncedOrder->created_at->greaterThan(now()->subMinutes(5)));
        $this->assertEquals(50.0, (float) IngredientStock::where('outlet_id', $this->outlet->id)->where('ingredient_id', $milk->id)->value('current_stock'));

        // 4. /pos/attendance: Authenticated POS cashier can still check in barista
        $barista = User::create(['name' => 'Barista Sec', 'username' => 'barista.sec', 'password' => 'SecretPass#1', 'is_active' => true]);
        UserOutletRole::create(['user_id' => $barista->id, 'outlet_id' => $this->outlet->id, 'role' => 'barista', 'is_active' => true]);

        $this->actingAs($this->kasir)
            ->withSession(['pos_outlet_id' => $this->outlet->id])
            ->post(route('pos.attendance.store'), [
                'kasir_id' => $barista->id,
                'photo' => UploadedFile::fake()->image('barista.png'),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('attendance_logs', [
            'user_id' => $barista->id,
            'outlet_id' => $this->outlet->id,
            'shift_id' => $shift->id,
        ]);
    }
}
