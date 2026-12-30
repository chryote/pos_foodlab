<?php

namespace Tests\Feature;

use App\Filament\Resources\Coupons\CouponResource;
use App\Filament\Resources\Coupons\Pages\ListCoupons;
use App\Http\Controllers\Pos\Concerns\ComputesShiftSummary;
use App\Models\CancellationRequest;
use App\Models\CashHandover;
use App\Models\ClosingStock;
use App\Models\ClosingStockItem;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\DeviceProvisioning;
use App\Models\Employee;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductIngredient;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserOutletRole;
use App\Services\Dsh\RegionReportService;
use App\Services\Dsh\SalesAnalyticsService;
use App\Services\Dsh\TaskInboxService;
use App\Services\Kas\CashHandoverService;
use App\Services\Keu\KeuReportService;
use App\Services\Pos\CouponService;
use App\Support\OutletStockScope;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Audit POS Kasir 2026-10-04: kupon (WA gateway), pembatalan (hijau/ditolak, blokir tutup shift), antrian per outlet,
 * kas SPV vs sistem, kerugian stok closing stock, serta pengecualian kupon dari pendapatan.
 */
class PosAuditTest extends TestCase
{
    use RefreshDatabase;

    private Company $penjualan;

    private Company $holding;

    private Outlet $outlet;

    private Outlet $other;

    private User $kasir;

    private User $admin;

    private Shift $shift;

    private Product $product;

    private string $token = 'tok-audit';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Storage::fake('public');
        Storage::fake('local');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
        $this->penjualan = Company::create(['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan']);
        $this->outlet = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Kotabaru']);
        $this->other = Outlet::create(['company_id' => $this->penjualan->id, 'name' => 'Terban']);
        $this->kasir = User::create(['name' => 'Kasir', 'username' => 'kasir', 'password' => 'secret']);
        UserOutletRole::create(['user_id' => $this->kasir->id, 'outlet_id' => $this->outlet->id, 'role' => 'kasir', 'is_active' => true]);
        DeviceProvisioning::create(['outlet_id' => $this->outlet->id, 'device_token' => $this->token, 'provisioned_by' => $this->kasir->id, 'provisioned_at' => now(), 'status' => 'aktif']);
        $this->shift = Shift::create(['outlet_id' => $this->outlet->id, 'kasir_id' => $this->kasir->id, 'modal_awal' => 100000, 'opened_at' => now(), 'status' => 'berjalan']);
        $this->product = Product::create(['category_id' => ProductCategory::create(['name' => 'Kopi'])->id, 'name' => 'Kopi Hitam', 'price' => 8000, 'is_active' => true]);

        $this->admin = User::create(['name' => 'Admin', 'username' => 'admin', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $this->admin->id, 'company_id' => $this->holding->id, 'role' => 'admin_pusat', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function url(string $path): string
    {
        return $path.'?device_token='.$this->token;
    }

    private function pay(array $extra = [], int $qty = 2)
    {
        return $this->actingAs($this->kasir)->post($this->url('/pos/orders'), array_merge([
            'items' => [['product_id' => $this->product->id, 'qty' => $qty]],
            'payment_method' => 'tunai',
            'tunai_dibayar' => 8000 * $qty,
        ], $extra));
    }

    private function summary(): array
    {
        return (new class
        {
            use ComputesShiftSummary;

            public function run(Shift $s): array
            {
                return $this->shiftSummary($s);
            }
        })->run($this->shift->fresh());
    }

    private function coupon(array $override = []): Coupon
    {
        return Coupon::create(array_merge(['code' => 'ABCD2345', 'status' => 'aktif', 'expires_on' => now()->addDays(10)->toDateString(), 'created_by' => $this->admin->id], $override));
    }

    // ---- Kupon ----

    public function test_coupon_generation_makes_unique_valid_codes_and_validates_limits(): void
    {
        $svc = app(CouponService::class);
        $made = $svc->generate(5, $this->admin, 14, null, '  Kritik saran WA  ', 3, 4);

        $this->assertCount(5, $made);
        $this->assertCount(5, collect($made)->pluck('code')->unique());
        $this->assertMatchesRegularExpression('/^\d{4}$/', $made[0]->code);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $made[0]->displayCode());
        $this->assertSame($made[0]->code, $made[0]->displayCode());
        $this->assertSame(3, $made[0]->usage_limit);
        $this->assertSame(0, $made[0]->used_count);
        $this->assertSame(4, $made[0]->max_items);
        $this->assertSame('Kritik saran WA', $made[0]->note);
        $this->assertTrue($made[0]->expires_on->isSameDay(now()->addDays(14)));
        $this->assertDatabaseHas('activity_logs', ['action' => 'coupon.generated']);

        $custom = $svc->generate(1, $this->admin, 10, null, null, 1, null, false, null, '0425');
        $this->assertSame('0425', $custom[0]->code);
        $this->assertSame('0425', $custom[0]->displayCode());

        $infinite = $svc->generate(1, $this->admin, 10, null, null, null, null);
        $this->assertNull($infinite[0]->usage_limit);
        $this->assertNull($infinite[0]->max_items);

        foreach ([[0, 30, 1, null, null], [101, 30, 1, null, null], [1, 0, 1, null, null], [1, 400, 1, null, null], [1, 30, 0, null, null], [1, 30, 1, 0, null], [1, 30, 1, null, 'ABCD'], [1, 30, 1, null, '123'], [1, 30, 1, null, '12345'], [1, 30, 1, null, '0425']] as [$count, $days, $usageLimit, $maxItems, $customCode]) {
            try {
                $svc->generate($count, $this->admin, $days, null, null, $usageLimit, $maxItems, false, null, $customCode);
                $this->fail('Harus ditolak');
            } catch (RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_coupon_check_rejects_unknown_used_cancelled_expired_and_other_outlet(): void
    {
        $svc = app(CouponService::class);
        $fail = function (string $code, string $contains) use ($svc) {
            try {
                $svc->check($code, $this->outlet->id);
                $this->fail("Harus ditolak: $contains");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($contains, $e->getMessage());
            }
        };

        $fail('9999', 'tidak ditemukan');
        $fail('ABCD', '4 angka');
        $fail('123', '4 angka');
        $this->coupon(['code' => 'USED2222', 'status' => 'terpakai']);
        $this->coupon(['code' => 'CNCL2222', 'status' => 'dibatalkan']);
        $this->coupon(['code' => 'OLD22222', 'expires_on' => now()->subDay()->toDateString()]);
        $this->coupon(['code' => 'OTHR2222', 'outlet_id' => $this->other->id]);
        $fail('USED2222', 'sudah dipakai');
        $fail('CNCL2222', 'dibatalkan');
        $fail('OLD22222', 'kedaluwarsa');
        $fail('OTHR2222', 'outlet lain');

        $this->coupon(['code' => 'GOOD2345']);
        foreach (['GOOD2345', 'good2345', 'KPN-GOOD-2345', 'kpn good 2345'] as $typed) {
            $this->assertSame('GOOD2345', $svc->check($typed, $this->outlet->id)->code, $typed);
        }
    }

    public function test_paying_with_a_coupon_replaces_the_total_and_stays_out_of_cash_and_revenue(): void
    {
        $this->coupon();

        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'KPN-ABCD-2345', 'tunai_dibayar' => null])->assertSessionHasNoErrors();

        $order = Order::first();
        $this->assertSame('kupon', $order->payment_method);
        $this->assertEquals(16000, $order->total);
        $this->assertNull($order->payment->tunai_dibayar);
        $coupon = Coupon::first();
        $this->assertSame('terpakai', $coupon->status);
        $this->assertSame($order->id, $coupon->order_id);
        $this->assertSame($this->outlet->id, $coupon->used_outlet_id);

        // Kas & penjualan tidak memuat kupon; jumlah transaksinya tetap terlihat.
        $s = $this->summary();
        $this->assertEquals(0, $s['tunaiSales']);
        $this->assertEquals(0, $s['totalPenjualan']);
        $this->assertSame(1, $s['kuponCount']);
        $this->assertEquals(100000, $s['kasSistem']);

        // Kupon tidak dipakai dua kali.
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'ABCD2345', 'tunai_dibayar' => null])->assertSessionHasErrors('coupon_code');
        $this->assertSame(1, Order::count());

        // Pendapatan (keuangan, analitik, laporan region) mengecualikan kupon.
        $this->pay();   // satu penjualan tunai 16.000
        $month = now()->format('Y-m');
        $this->assertEquals(16000, app(KeuReportService::class)->buildForCompany($this->penjualan, $month)['revenue']);
        $kpi = app(SalesAnalyticsService::class)->kpi(['period' => 'hari_ini']);
        $this->assertEquals(16000, $kpi['revenue']);
        $this->assertSame(2, $kpi['orders'], 'transaksi kupon tetap dihitung sebagai transaksi');
        $row = app(RegionReportService::class)->build(now()->startOfDay(), now()->endOfDay(), [$this->outlet->id])['rows'][0];
        $this->assertEquals(16000, $row['sales']);
        $this->assertSame(1, $row['coupons']);
        $this->assertSame(2, $row['transactions']);
    }

    public function test_coupon_payment_requires_a_code_and_cash_payment_still_requires_enough_cash(): void
    {
        $this->pay(['payment_method' => 'kupon', 'tunai_dibayar' => null])->assertSessionHasErrors('coupon_code');
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'NOPE2345', 'tunai_dibayar' => null])->assertSessionHasErrors('coupon_code');
        $this->pay(['tunai_dibayar' => 5000])->assertSessionHasErrors('tunai_dibayar');
        $this->pay(['payment_method' => 'transfer'])->assertSessionHasErrors('payment_method');
        $this->assertSame(0, Order::count());
    }

    public function test_coupon_enforces_numeric_or_infinite_usage_quota_and_covered_menu_limit(): void
    {
        $matcha = Product::create(['category_id' => $this->product->category_id, 'name' => 'Matcha Latte', 'price' => 12000, 'is_active' => true]);

        // Kupon kuota 2x, maksimal 4 menu per transaksi.
        $limited = $this->coupon(['code' => 'QUOT2222', 'usage_limit' => 2, 'max_items' => 4]);

        // 5 menu (> 4): ditolak ketat tanpa split payment dan tidak memakan kuota.
        $this->pay([
            'items' => [
                ['product_id' => $this->product->id, 'qty' => 3],
                ['product_id' => $matcha->id, 'qty' => 2],
            ],
            'payment_method' => 'kupon',
            'coupon_code' => 'QUOT2222',
            'tunai_dibayar' => null,
        ])->assertSessionHasErrors('coupon_code');
        $this->assertSame(0, Order::count());
        $this->assertSame(0, $limited->fresh()->used_count);

        // 2 menu (< 4): tetap sah dan dihitung sebagai 1x pemakaian.
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'QUOT2222', 'tunai_dibayar' => null])->assertSessionHasNoErrors();
        $limited->refresh();
        $this->assertSame('aktif', $limited->status);
        $this->assertSame(1, $limited->used_count);

        // Pemakaian ke-2 dengan tepat 4 menu: sah dan menghabiskan kuota kupon.
        $this->pay([
            'items' => [
                ['product_id' => $this->product->id, 'qty' => 2],
                ['product_id' => $matcha->id, 'qty' => 2],
            ],
            'payment_method' => 'kupon',
            'coupon_code' => 'QUOT2222',
            'tunai_dibayar' => null,
        ])->assertSessionHasNoErrors();
        $limited->refresh();
        $this->assertSame('terpakai', $limited->status);
        $this->assertSame(2, $limited->used_count);
        $this->assertSame(2, $limited->orders()->count());

        // Pemakaian ke-3 ditolak karena kuota sudah habis.
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'QUOT2222', 'tunai_dibayar' => null])->assertSessionHasErrors('coupon_code');
        $this->assertSame(2, Order::count());

        // Kupon tak terbatas (usage_limit = null) bisa dipakai berulang sampai kedaluwarsa atau dibatalkan.
        $infinite = $this->coupon(['code' => 'INFN2222', 'usage_limit' => null, 'max_items' => 2]);
        for ($i = 0; $i < 3; $i++) {
            $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'INFN2222', 'tunai_dibayar' => null])->assertSessionHasNoErrors();
        }
        $infinite->refresh();
        $this->assertSame('aktif', $infinite->status);
        $this->assertSame(3, $infinite->used_count);
        $this->assertSame(3, $infinite->orders()->count());

        // Dibatalkan Admin Pusat: tidak bisa dipakai lagi walau tak terbatas.
        app(CouponService::class)->cancel($infinite, $this->admin);
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'INFN2222', 'tunai_dibayar' => null])->assertSessionHasErrors('coupon_code');
    }

    public function test_tutup_shift_summarizes_redeemed_coupon_menu_prices_and_breakdown(): void
    {
        $matcha = Product::create(['category_id' => $this->product->category_id, 'name' => 'Matcha Latte', 'price' => 12000, 'is_active' => true]);
        $this->coupon(['code' => 'KPN11111']);
        $this->coupon(['code' => 'KPN22222']);
        $this->coupon(['code' => 'KPN33333']);

        // Order kupon 1: 2x Kopi Hitam (harga menu 2 x 8.000 = 16.000)
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'KPN11111', 'tunai_dibayar' => null])->assertSessionHasNoErrors();
        $firstCouponOrder = Order::latest('id')->first();

        // Order kupon 2: 1x Kopi Hitam (8.000) + 1x Matcha Latte (12.000) = 20.000
        $this->pay([
            'items' => [
                ['product_id' => $this->product->id, 'qty' => 1],
                ['product_id' => $matcha->id, 'qty' => 1],
            ],
            'payment_method' => 'kupon',
            'coupon_code' => 'KPN22222',
            'tunai_dibayar' => null,
        ])->assertSessionHasNoErrors();
        $secondCouponOrder = Order::latest('id')->first();

        // Order kupon 3 dibatalkan: tidak boleh ikut sum nilai kupon maupun rincian menu
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'KPN33333', 'tunai_dibayar' => null], 1)->assertSessionHasNoErrors();
        Order::latest('id')->first()->update(['status' => 'dibatalkan']);

        // Order tunai biasa: tetap masuk totalPenjualan dan tidak masuk rincian kupon
        $this->pay([], 1)->assertSessionHasNoErrors();

        $this->actingAs($this->kasir)
            ->get($this->url('/pos/tutup-shift'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Pos/TutupShift')
                ->where('shift.kuponSales', 0)
                ->where('shift.kuponCount', 2)
                ->where('shift.kuponNominal', 36000)
                ->where('shift.totalPenjualan', 8000)
                ->where('shift.kuponItems', [
                    [
                        'orderId' => $firstCouponOrder->id,
                        'name' => 'Kopi Hitam ×2',
                        'total' => 16000,
                    ],
                    [
                        'orderId' => $secondCouponOrder->id,
                        'name' => 'Kopi Hitam ×1, Matcha Latte ×1',
                        'total' => 20000,
                    ],
                ]));
    }

    public function test_qris_placeholder_records_order_with_qris_lain_lain_detail_and_excludes_cash_drawer(): void
    {
        $response = $this->pay(['payment_method' => 'qris', 'tunai_dibayar' => null]);
        $response->assertSessionHasNoErrors();

        $order = Order::firstOrFail();
        $this->assertSame('qris', $order->payment_method);
        $this->assertSame('qris', $order->payment->method);
        $this->assertSame('QRIS lain-lain', $order->payment->detail);
        $this->assertEquals(16000, $order->payment->amount);
        $this->assertNull($order->payment->tunai_dibayar);
        $this->assertNull($order->payment->kembalian);

        $receipt = session('receipt');
        $this->assertSame('qris', $receipt['paymentMethod']);
        $this->assertSame('QRIS lain-lain', $receipt['paymentDetail']);

        // QRIS masuk total penjualan dan qrisSales, tetapi tidak masuk kas fisik / setoran tunai.
        $s = $this->summary();
        $this->assertEquals(16000, $s['totalPenjualan']);
        $this->assertEquals(16000, $s['qrisSales']);
        $this->assertEquals(0, $s['tunaiSales']);
        $this->assertEquals(100000, $s['kasSistem']);
        $this->assertEquals(0, $s['setoranSistem']);

        $month = now()->format('Y-m');
        $this->assertEquals(16000, app(KeuReportService::class)->buildForCompany($this->penjualan, $month)['revenue']);
        $this->assertEquals(16000, app(SalesAnalyticsService::class)->kpi(['period' => 'hari_ini'])['revenue']);
    }

    public function test_coupons_page_is_admin_managed_and_visible_to_management(): void
    {
        $officeEmployee = Employee::create([
            'erp_id' => 701,
            'company_id' => $this->penjualan->id,
            'employee_type' => 'office',
            'name' => 'Budi Office ERP',
            'employment_type' => 'tetap',
            'base_salary' => 5000000,
            'joined_at' => now()->subYear()->toDateString(),
            'status' => 'aktif',
        ]);
        $outletEmployee = Employee::create([
            'erp_id' => 702,
            'company_id' => $this->penjualan->id,
            'employee_type' => 'outlet',
            'name' => 'Sari Outlet ERP',
            'employment_type' => 'paruh_waktu',
            'base_salary' => 0,
            'daily_payroll_amount' => 100000,
            'joined_at' => now()->subMonths(2)->toDateString(),
            'status' => 'aktif',
        ]);
        Employee::create([
            'erp_id' => 703,
            'company_id' => $this->penjualan->id,
            'employee_type' => 'office',
            'name' => 'Nonaktif ERP',
            'employment_type' => 'tetap',
            'base_salary' => 4000000,
            'joined_at' => now()->subYear()->toDateString(),
            'status' => 'nonaktif',
        ]);

        $this->actingAs($this->admin);

        // Kode non-4-angka ditolak oleh validasi form.
        Livewire::test(ListCoupons::class)
            ->callAction('generate', ['code' => 'ABCD', 'usage_limit' => 1, 'is_daily' => false, 'days' => 10])
            ->assertHasActionErrors(['code']);

        Livewire::test(ListCoupons::class)
            ->callAction('generate', ['code' => '1122', 'usage_limit' => 5, 'max_items' => 4, 'is_daily' => false, 'days' => 20, 'outlet_id' => $this->outlet->id, 'employee_id' => $officeEmployee->id, 'note' => 'Promo WA'])
            ->assertHasNoActionErrors();
        $this->assertSame(1, Coupon::count());
        $first = Coupon::first();
        $this->assertSame('1122', $first->code);
        $this->assertSame(5, $first->usage_limit);
        $this->assertSame(4, $first->max_items);
        $this->assertFalse($first->is_daily);
        $this->assertSame($officeEmployee->id, $first->employee_id);

        Livewire::test(ListCoupons::class)
            ->callAction('generate', ['code' => '2233', 'usage_limit' => null, 'max_items' => null, 'is_daily' => false, 'days' => 20, 'outlet_id' => null, 'employee_id' => null, 'note' => 'VIP'])
            ->assertHasNoActionErrors();
        $infinite = Coupon::latest('id')->first();
        $this->assertSame('2233', $infinite->code);
        $this->assertNull($infinite->usage_limit);
        $this->assertNull($infinite->max_items);
        $this->assertNull($infinite->employee_id);

        Livewire::test(ListCoupons::class)
            ->callAction('generate', ['code' => '3344', 'usage_limit' => 2, 'max_items' => 3, 'is_daily' => true, 'outlet_id' => null, 'employee_id' => $outletEmployee->id, 'note' => 'Kupon Harian'])
            ->assertHasNoActionErrors();
        $daily = Coupon::latest('id')->first();
        $this->assertSame('3344', $daily->code);
        $this->assertTrue($daily->is_daily);
        $this->assertNull($daily->expires_on);
        $this->assertSame(2, $daily->usage_limit);
        $this->assertSame($outletEmployee->id, $daily->employee_id);

        Livewire::test(ListCoupons::class)->assertCanSeeTableRecords(Coupon::all())
            ->assertDontSee('Jumlah kode kupon')
            ->assertSee('1122')
            ->assertSee('2233')
            ->assertSee('3344')
            ->assertSee('0 / 5')
            ->assertSee('4 menu')
            ->assertSee('0 / ∞')
            ->assertSee('0 / 2 per hari')
            ->assertSee('Tiap Hari')
            ->assertSee('Budi Office ERP')
            ->assertSee('Sari Outlet ERP')
            ->assertSee('Tanpa batas')
            ->mountAction(TestAction::make('detail')->table($daily))
            ->assertMountedActionModalSee('Detail Pemakaian Kupon 3344')
            ->assertMountedActionModalSee('Sari Outlet ERP')
            ->assertMountedActionModalSee('Outlet')
            ->assertMountedActionModalSee('Belum ada riwayat pemakaian untuk kupon ini.')
            ->unmountAction()
            ->callAction(TestAction::make('edit')->table($first), [
                'code' => '1199',
                'usage_limit' => 8,
                'max_items' => 2,
                'is_daily' => false,
                'expires_on' => now()->addDays(25)->toDateString(),
                'outlet_id' => $this->other->id,
                'employee_id' => $outletEmployee->id,
                'is_active' => true,
                'note' => 'Promo Edited',
            ])
            ->assertHasNoActionErrors();

        $first->refresh();
        $this->assertSame('1199', $first->code);
        $this->assertSame(8, $first->usage_limit);
        $this->assertSame(2, $first->max_items);
        $this->assertSame($this->other->id, $first->outlet_id);
        $this->assertSame($outletEmployee->id, $first->employee_id);
        $this->assertSame('Promo Edited', $first->note);

        // Toggle aktif <-> nonaktif pada baris kupon, dan uji blokir saat nonaktif.
        Livewire::test(ListCoupons::class)
            ->call('updateTableColumnState', 'is_active', (string) $daily->id, false);
        $this->assertFalse($daily->fresh()->is_active);
        $this->assertSame('nonaktif', $daily->fresh()->displayStatus());
        $this->assertDatabaseHas('activity_logs', ['action' => 'coupon.toggled']);

        try {
            app(CouponService::class)->check('3344', $this->outlet->id);
            $this->fail('Kupon nonaktif harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nonaktif', $e->getMessage());
        }

        Livewire::test(ListCoupons::class)
            ->call('updateTableColumnState', 'is_active', (string) $daily->id, true);
        $this->assertTrue($daily->fresh()->is_active);
        $this->assertSame('aktif', $daily->fresh()->displayStatus());

        Livewire::test(ListCoupons::class)
            ->callAction(TestAction::make('cancel')->table($first))->assertHasNoActionErrors();
        $this->assertSame('dibatalkan', $first->fresh()->status);
        $this->assertFalse($first->fresh()->is_active);

        $manager = User::create(['name' => 'Manajer', 'username' => 'manajer', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $manager->id, 'company_id' => $this->holding->id, 'role' => 'manajer_holding', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($manager);
        $this->assertTrue(CouponResource::canViewAny());
        Livewire::test(ListCoupons::class)
            ->assertActionHidden('generate')
            ->assertActionHidden(TestAction::make('edit')->table($daily))
            ->assertActionVisible(TestAction::make('detail')->table($daily));

        $spv = User::create(['name' => 'SPV', 'username' => 'spvp', 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $spv->id, 'company_id' => $this->penjualan->id, 'role' => 'spv_regional', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($spv);
        $this->assertFalse(CouponResource::canViewAny());
    }

    public function test_daily_coupon_enforces_daily_quota_and_resets_next_day(): void
    {
        $employee = Employee::create([
            'erp_id' => 704,
            'company_id' => $this->penjualan->id,
            'employee_type' => 'office',
            'name' => 'Rina ERP',
            'employment_type' => 'tetap',
            'base_salary' => 4500000,
            'joined_at' => now()->subYear()->toDateString(),
            'status' => 'aktif',
        ]);

        $daily = app(CouponService::class)->generate(
            1,
            $this->admin,
            null,
            $this->outlet->id,
            'Makan Karyawan',
            2,
            null,
            true,
            $employee->id,
            '4567'
        )[0];

        $this->pay(['payment_method' => 'kupon', 'coupon_code' => $daily->code, 'tunai_dibayar' => null])->assertSessionHasNoErrors();
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => $daily->code, 'tunai_dibayar' => null])->assertSessionHasNoErrors();

        $daily->refresh();
        $this->assertSame('aktif', $daily->status);
        $this->assertSame(2, $daily->used_count);

        // Ke-3 di hari yang sama ditolak.
        $this->pay(['payment_method' => 'kupon', 'coupon_code' => $daily->code, 'tunai_dibayar' => null])->assertSessionHasErrors('coupon_code');
        $this->assertSame(2, Order::count());

        // Hari berikutnya kuota harian ter-reset dan bisa dipakai lagi.
        $this->travel(1)->days();
        try {
            $this->pay(['payment_method' => 'kupon', 'coupon_code' => $daily->code, 'tunai_dibayar' => null])->assertSessionHasNoErrors();
            $this->assertSame(3, Order::count());
            $this->assertSame(3, $daily->fresh()->used_count);
            $this->assertSame(1, $daily->fresh()->dailyUsedCount());

            $this->actingAs($this->admin);
            Livewire::test(ListCoupons::class)
                ->mountAction(TestAction::make('detail')->table($daily))
                ->assertMountedActionModalSee('Riwayat Pemakaian Harian (3 transaksi aktif)')
                ->assertMountedActionModalSee('Rina ERP')
                ->assertMountedActionModalSee('2 / 2')
                ->assertMountedActionModalSee('1 / 2');
        } finally {
            $this->travelBack();
        }
    }

    // ---- Antrian & pembatalan ----

    public function test_queue_actions_are_limited_to_the_devices_own_outlet(): void
    {
        $this->pay();
        $mine = Order::first();
        $foreign = Order::create(['outlet_id' => $this->other->id, 'shift_id' => $this->shift->id, 'kasir_id' => $this->kasir->id, 'invoice_no' => 'INV-X', 'queue_no' => 1, 'total' => 8000, 'payment_method' => 'tunai', 'status' => 'diproses', 'created_at' => now()]);

        $this->actingAs($this->kasir)->post($this->url("/pos/antrian/{$foreign->id}/siap"))->assertNotFound();
        $this->actingAs($this->kasir)->post($this->url("/pos/antrian/{$foreign->id}/cancel"))->assertNotFound();
        $this->assertSame('diproses', $foreign->fresh()->status);

        $this->actingAs($this->kasir)->post($this->url("/pos/antrian/{$mine->id}/siap"))->assertSessionHas('success');
        $this->assertSame('siap', $mine->fresh()->status);
    }

    public function test_cancellation_decisions_show_to_the_cashier_until_acknowledged(): void
    {
        $this->pay();
        $this->pay();
        [$a, $b] = [Order::orderBy('id')->first(), Order::orderByDesc('id')->first()];
        $ra = CancellationRequest::create(['order_id' => $a->id, 'requested_by' => $this->kasir->id, 'status' => 'menunggu', 'requested_at' => now()]);
        $rb = CancellationRequest::create(['order_id' => $b->id, 'requested_by' => $this->kasir->id, 'status' => 'menunggu', 'requested_at' => now()]);

        $this->assertSame(['pending' => 2, 'approved' => 0, 'rejected' => 0], CancellationRequest::badgeFor($this->outlet->id));

        $ra->update(['status' => 'disetujui', 'resolved_at' => now()]);
        $rb->update(['status' => 'ditolak', 'resolved_at' => now()]);
        $this->assertSame(['pending' => 0, 'approved' => 1, 'rejected' => 1], CancellationRequest::badgeFor($this->outlet->id));

        $page = $this->actingAs($this->kasir)->get($this->url('/pos/antrian'));
        $decisions = $page->viewData('page')['props']['decisions'];
        $this->assertSame(['disetujui', 'ditolak'], collect($decisions)->pluck('status')->sort()->values()->all());

        $this->actingAs($this->kasir)->post($this->url('/pos/antrian/decisions/ack'));
        $this->assertSame(['pending' => 0, 'approved' => 0, 'rejected' => 0], CancellationRequest::badgeFor($this->outlet->id));
        $this->assertSame([], $this->actingAs($this->kasir)->get($this->url('/pos/antrian'))->viewData('page')['props']['decisions']);

        // Pembatalan outlet lain tidak muncul di lencana outlet ini.
        $this->assertSame(['pending' => 0, 'approved' => 0, 'rejected' => 0], CancellationRequest::badgeFor($this->other->id));
    }

    // ---- Tutup shift ----

    private function closeShift(float $kasFisik = 116000)
    {
        ClosingStock::create(['outlet_id' => $this->outlet->id, 'shift_id' => $this->shift->id, 'tanggal' => today(), 'has_kerugian' => false, 'created_at' => now()]);

        return $this->actingAs($this->kasir)->post($this->url('/pos/tutup-shift'), ['kas_fisik' => $kasFisik]);
    }

    public function test_shift_can_close_while_a_cancellation_request_is_pending(): void
    {
        $this->pay();
        $order = Order::first();
        CancellationRequest::create(['order_id' => $order->id, 'requested_by' => $this->kasir->id, 'status' => 'menunggu', 'requested_at' => now()]);

        $this->assertSame(1, $this->summary()['pendingCancellations']);
        $this->closeShift()->assertSessionHasNoErrors();
        $this->assertSame('ditutup', $this->shift->fresh()->status);
    }

    // ---- Kas SPV ----

    private function closedShift(float $kasFisik = 116000): Shift
    {
        $this->shift->update(['status' => 'ditutup', 'closed_at' => now(), 'kas_fisik' => $kasFisik, 'selisih' => 0]);

        return $this->shift->fresh();
    }

    public function test_cash_taken_by_spv_is_compared_with_the_system_and_a_difference_needs_a_note(): void
    {
        $shift = $this->closedShift(116000);   // modal 100.000 -> setoran sistem 16.000
        $spv = User::create(['name' => 'SPV', 'username' => 'spv', 'password' => 'secret', 'is_active' => true]);
        $svc = app(CashHandoverService::class);

        try {
            $svc->take($this->outlet, $spv, [$shift->id], 15000);
            $this->fail('Harus ditolak');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('berbeda dari hitungan sistem (Rp16.000)', $e->getMessage());
        }
        $this->assertSame(0, CashHandover::count());

        $handover = $svc->take($this->outlet, $spv, [$shift->id], 15000, '  Uang receh ketinggalan di laci  ');
        $this->assertEquals(16000, $handover->expected_amount);
        $this->assertEquals(15000, $handover->total_kas_fisik);
        $this->assertSame('Uang receh ketinggalan di laci', $handover->taken_note);
    }

    public function test_cash_taken_equal_to_the_system_needs_no_note(): void
    {
        $shift = $this->closedShift(116000);
        $spv = User::create(['name' => 'SPV', 'username' => 'spv', 'password' => 'secret', 'is_active' => true]);

        $handover = app(CashHandoverService::class)->take($this->outlet, $spv, [$shift->id], 16000);
        $this->assertEquals(16000, $handover->expected_amount);
        $this->assertNull($handover->taken_note);
    }

    // ---- Closing stock: kerugian sampai ke Pusat ----

    public function test_closing_stock_loss_is_valued_and_reaches_management_and_the_regional_spv(): void
    {
        $milk = Ingredient::create(['name' => 'Susu', 'unit' => 'unit', 'cost_per_unit' => 10, 'transfer_price' => 12, 'outlet_purchasable' => true]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $milk->id, 'current_stock' => 1000]);
        ProductIngredient::create(['product_id' => $this->product->id, 'ingredient_id' => $milk->id, 'qty_per_unit' => 10]);

        $items = OutletStockScope::ingredients($this->outlet->id)->map(fn ($i) => ['ingredient_id' => $i->id, 'stok_real' => $i->id === $milk->id ? 900 : 0])->values()->all();
        $this->actingAs($this->kasir)->post($this->url('/pos/closing-stock'), ['items' => $items])->assertSessionHas('success', fn ($m) => str_contains($m, 'Rp1.000'));

        $closing = ClosingStock::first();
        $this->assertTrue($closing->has_kerugian);
        $this->assertEquals(1000, $closing->kerugian_nilai, '100 unit x biaya produksi 10');
        $this->assertDatabaseHas('activity_logs', ['action' => 'closing.kerugian']);

        $alert = collect(app(TaskInboxService::class)->forUser($this->admin)['alerts'])->firstWhere('key', 'alert_kerugian_stok');
        $this->assertNotNull($alert);
        $this->assertStringContainsString('Rp1.000', $alert['detail']);

        $row = app(RegionReportService::class)->build(now()->startOfDay(), now()->endOfDay(), [$this->outlet->id])['rows'][0];
        $this->assertEquals(1000, $row['stockLoss']);
    }

    public function test_closing_stock_computes_stok_awal_penjualan_and_stok_akhir_for_current_outlet_only(): void
    {
        $milk = Ingredient::create(['name' => 'Susu', 'unit' => 'unit', 'cost_per_unit' => 10, 'transfer_price' => 12, 'outlet_purchasable' => true]);
        IngredientStock::create(['outlet_id' => $this->outlet->id, 'ingredient_id' => $milk->id, 'current_stock' => 130]);
        IngredientStock::create(['outlet_id' => $this->other->id, 'ingredient_id' => $milk->id, 'current_stock' => 999]);
        ProductIngredient::create(['product_id' => $this->product->id, 'ingredient_id' => $milk->id, 'qty_per_unit' => 1]);

        // Mutasi kemarin (tidak masuk tambahan/penjualan hari ini)
        StockMovement::create([
            'outlet_id' => $this->outlet->id, 'ingredient_id' => $milk->id, 'type' => 'masuk_manual',
            'qty' => 100, 'ref_type' => 'pos_incoming', 'ref_id' => $this->kasir->id, 'created_at' => now()->subDay(),
        ]);
        // Tambahan stok masuk hari ini di outlet aktif (+50) & penjualan hari ini (-20)
        StockMovement::create([
            'outlet_id' => $this->outlet->id, 'ingredient_id' => $milk->id, 'type' => 'masuk_manual',
            'qty' => 50, 'ref_type' => 'pos_incoming', 'ref_id' => $this->kasir->id, 'created_at' => now(),
        ]);
        StockMovement::create([
            'outlet_id' => $this->outlet->id, 'ingredient_id' => $milk->id, 'type' => 'keluar_penjualan',
            'qty' => -20, 'ref_type' => 'orders', 'ref_id' => 1, 'created_at' => now(),
        ]);
        // Mutasi outlet lain hari ini tidak boleh ikut terhitung
        StockMovement::create([
            'outlet_id' => $this->other->id, 'ingredient_id' => $milk->id, 'type' => 'masuk_manual',
            'qty' => 500, 'ref_type' => 'pos_incoming', 'ref_id' => $this->kasir->id, 'created_at' => now(),
        ]);

        $page = $this->actingAs($this->kasir)->get($this->url('/pos/closing-stock'))->viewData('page');
        $this->assertSame('Pos/ClosingStock', $page['component']);

        $row = collect($page['props']['ingredients'])->firstWhere('id', $milk->id);
        $this->assertEquals(100, $row['yesterdayStock']);
        $this->assertEquals(50, $row['addedToday']);
        $this->assertEquals(150, $row['stokAwal']);
        $this->assertEquals(20, $row['penjualan']);
        $this->assertEquals(130, $row['stokAkhir']);

        $items = OutletStockScope::ingredients($this->outlet->id)->map(fn ($i) => ['ingredient_id' => $i->id, 'stok_real' => $i->id === $milk->id ? 120 : 0])->values()->all();
        $this->actingAs($this->kasir)->post($this->url('/pos/closing-stock'), ['items' => $items])->assertSessionHasNoErrors();

        $savedItem = ClosingStockItem::where('ingredient_id', $milk->id)->firstOrFail();
        $this->assertEquals(150, $savedItem->stok_awal);
        $this->assertEquals(20, $savedItem->penjualan);
        $this->assertEquals(130, $savedItem->stok_sistem);
        $this->assertEquals(120, $savedItem->stok_real);
        $this->assertEquals(-10, $savedItem->selisih);

        $donePage = $this->actingAs($this->kasir)->get($this->url('/pos/closing-stock'))->viewData('page');
        $this->assertTrue($donePage['props']['done']);
        $doneRow = collect($donePage['props']['result']['items'])->firstWhere('name', 'Susu');
        $this->assertEquals(150, $doneRow['stokAwal']);
        $this->assertEquals(20, $doneRow['penjualan']);
        $this->assertEquals(130, $doneRow['stokAkhir']);
        $this->assertEquals(120, $doneRow['stokReal']);
        $this->assertEquals(-10, $doneRow['selisih']);
    }

    // ---- Struk ----

    public function test_receipt_includes_the_coupon_and_skipping_the_print_is_logged(): void
    {
        $this->coupon();
        $response = $this->pay(['payment_method' => 'kupon', 'coupon_code' => 'ABCD2345', 'tunai_dibayar' => null]);
        $receipt = $response->getSession()->get('receipt');
        $this->assertSame('KPN-ABCD-2345', $receipt['couponCode']);
        $this->assertSame('kupon', $receipt['paymentMethod']);

        $this->actingAs($this->kasir)->post($this->url('/pos/orders/print-skip'), ['invoice_no' => $receipt['invoiceNo'], 'reason' => 'Printer tidak terhubung'])->assertRedirect();
        $this->assertDatabaseHas('activity_logs', ['action' => 'pos.print_skipped']);
    }
}
