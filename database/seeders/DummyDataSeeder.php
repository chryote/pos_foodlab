<?php

namespace Database\Seeders;

use App\Filament\Resources\ProductionOrders\Tables\ProductionOrdersTable;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\DeliveryInvoice;
use App\Models\Feedback;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\ProductionBatch;
use App\Models\ProductionSetting;
use App\Models\PurchaseOrder;
use App\Models\ReceivingClaim;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Kas\CashHandoverService;
use App\Services\Pos\DeliveryInvoiceService;
use App\Services\Pos\OutletLotService;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\ShipmentService;
use App\Services\Scm\WarehouseLotService;
use App\Services\Scm\WarehouseStockService;
use App\Services\Sdm\PayrollService;
use App\Services\Stk\AutoOrderGenerator;
use App\Support\DemoOutlets;
use App\Support\QcChecklist;
use App\Support\QcPhotos;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Data dummy terukur berbasis faktor pengali integer (`scale >= 1`).
 *
 * Dua lapis:
 *  1. Volume riwayat (shift, order, order_items, payments, pengeluaran, closing stock, absensi)
 *     di-insert per batch — cepat untuk mengisi grafik dan analitik multi-bulan.
 *  2. Semua alur bisnis yang punya Service (auto-order PO, approval SPV, produksi, packing, QC,
 *     pengiriman, insiden, invoice, retur, setoran kas, penggajian) dijalankan lewat Service asli
 *     dengan `Carbon::setTestNow()` ke tanggal historis yang berujung pada hari ini.
 */
class DummyDataSeeder extends Seeder
{
    private const QC_REASONS = [
        'kemasan_rusak' => 'Segel kemasan bocor pada sebagian item',
        'label_salah' => 'Tanggal produksi pada label salah cetak',
        'jumlah_tidak_sesuai' => 'Isi kemasan kurang dari yang tertera',
        'produk_cacat' => 'Sebagian produk menggumpal',
    ];

    private const RETURN_REASONS = ['rusak', 'kemasan_bocor', 'kedaluwarsa', 'tidak_sesuai'];

    private int $scale = 1;

    private Carbon $startDate;

    private Carbon $endDate;

    private Carbon $realNow;

    private int $totalDays = 30;

    /** @var array<int, array{at: Carbon, fn: \Closure}> */
    private array $events = [];

    /** @var list<int> */
    private array $scheduledPos = [];

    /** @var array<int, array<int, float>> */
    private array $stock = [];

    /** @var array<int, array<int, float>> */
    private array $recipes = [];

    /** @var array<int, array{price: float, weight: int, name: string}> */
    private array $products = [];

    /** @var array<int, float> */
    private array $ingredientCosts = [];

    /** @var array<int, int> */
    private array $purchasableIngredients = [];

    /** @var array<int, array{code: string, mult: float, kasirs: list<int>, idx: int, region: int, start: string}> */
    private array $outletMeta = [];

    /** @var array<int, array<int, float>> */
    private array $expected = [];

    /** @var array<int, bool> */
    private array $rain = [];

    /** @var array{orders: int, cancel: int, po: int, coupons: int, expenses: int, feedback: int} */
    private array $stats = [
        'orders' => 0,
        'cancel' => 0,
        'po' => 0,
        'coupons' => 0,
        'expenses' => 0,
        'feedback' => 0,
    ];

    private int $rejectedPos = 0;

    private bool $rebuild = false;

    private int $qcFailSeq = 0;

    private int $stockBatchSeq = 0;

    /** @var array<int, User> */
    private array $regionSpv = [];

    private User $admin;

    private User $spvProduksi;

    private User $spvPacking;

    private User $spvPengiriman;

    /** Set integer scale multiplier (>= 1) to generate proportionally more dummy data. */
    public function withScale(int $scale): static
    {
        $this->scale = max(1, $scale);

        return $this;
    }

    /** Dipakai `dev:seed` / `dummy:rebuild`: lewati guard "sudah di-seed" dan jalankan ulang data transaksi. */
    public function rebuild(): static
    {
        $this->rebuild = true;

        return $this;
    }

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Ditolak: DummyDataSeeder tidak boleh dijalankan di production.');

            return;
        }

        if ($this->scale <= 1) {
            $configured = (int) config('seeding.scale', 1);
            if ($configured > 1) {
                $this->scale = $configured;
            }
        }

        $guardName = config('demo_outlets.outlets')[1]['name'];

        if (! $this->rebuild && Outlet::where('name', $guardName)->exists() && DB::table('orders')->count() > 5) {
            $this->command?->error('Data dummy sudah pernah di-seed. Gunakan `php artisan dev:seed` atau `DevelopmentSeeder` untuk rebuild.');

            return;
        }

        $this->realNow = Carbon::now();
        $this->endDate = $this->realNow->copy()->startOfDay();
        $this->totalDays = 30 * $this->scale;
        $this->startDate = $this->endDate->copy()->subDays($this->totalDays - 1);

        mt_srand(20260802 + $this->scale);

        try {
            $this->command?->info("1/7 Master data & outlet (scale={$this->scale}, {$this->totalDays} hari: {$this->startDate->toDateString()} s/d {$this->endDate->toDateString()})...");
            $this->seedMaster();
            $this->command?->info('2/7 Kupon promosi...');
            $this->seedCoupons();
            $this->command?->info("3/7 Simulasi {$this->totalDays} hari (penjualan, stok, SCM, kas)...");
            $this->simulate();
            $this->command?->info('4/7 Target produksi, stok gudang, retur, penerimaan & lot outlet...');
            $this->seedProductionSettingsAndWarehouse();
            $this->seedReturnFixtures();
            $this->seedReceivingFixtures();
            $this->settleOldClaims();
            $this->seedOutletLots();
            $this->command?->info('5/7 Penggajian & komponen slip...');
            $this->seedPayroll();
            $this->command?->info('6/7 Masukan review...');
            $this->seedFeedback();
        } finally {
            Carbon::setTestNow();
        }

        $this->report();
    }

    // ------------------------------------------------------------------
    // MASTER DATA
    // ------------------------------------------------------------------

    private function seedMaster(): void
    {
        $this->call([
            PilotOutletSeeder::class,
            CompanyStructureSeeder::class,
            ProductCatalogSeeder::class,
            RecipeDummySeeder::class,
        ]);

        $penjualan = Company::where('code', 'PENJUALAN')->firstOrFail();

        $this->admin = User::where('username', 'admin')->firstOrFail();
        $this->spvProduksi = User::where('username', 'spvproduksi')->firstOrFail();
        $this->spvPacking = User::where('username', 'spvpacking')->firstOrFail();
        $this->spvPengiriman = User::where('username', 'spvpengiriman')->firstOrFail();

        if (! User::where('username', 'tes.spv')->exists()) {
            Artisan::call('review:test-accounts');
        }

        $outlets = DemoOutlets::ensure()->all();
        $cfg = config('demo_outlets.outlets');

        // Pastikan role company untuk SPV Regional juga lengkap.
        $this->call(CompanyStructureSeeder::class);

        foreach (config('demo_outlets.regions') as $region => $rc) {
            $this->regionSpv[$region] = User::where('username', $rc['spv'])->firstOrFail();
        }

        $kasirNames = [
            1 => ['Siti Aminah', 'Budi Santoso', 'Rina Wijaya'],
            2 => ['Agus Prasetyo', 'Lestari Dewi', 'Hendra Kurniawan'],
        ];

        foreach ($outlets as $i => $outlet) {
            $this->ensureOutletSharedCredential($outlet);

            if (in_array($i, [1, 2], true)) {
                foreach ($kasirNames[$i] as $n => $name) {
                    $u = User::firstOrCreate(
                        ['username' => 'dm.kasir'.$i.($n + 1)],
                        ['name' => $name, 'password' => DemoOutlets::PASSWORD, 'is_active' => true]
                    );
                    DB::table('user_outlet_roles')->updateOrInsert(
                        ['user_id' => $u->id, 'outlet_id' => $outlet->id, 'role' => 'kasir'],
                        ['is_active' => 1, 'created_at' => now(), 'updated_at' => now()]
                    );
                    $this->ensureEmployee($u, $penjualan->id, 'paruh_waktu', 1800000 + 100000 * $n);
                }
            }

            $kasirs = match (true) {
                $i === 0 => User::whereIn('username', ['rangga', 'dewi', 'yusuf'])->pluck('id')->all(),
                $i <= 2 => User::where('username', 'like', 'dm.kasir'.$i.'%')->orderBy('username')->pluck('id')->all(),
                default => User::where('username', 'like', 'w2.kasir'.($i + 1).'%')->orderBy('username')->pluck('id')->all(),
            };

            $days = $cfg[$i]['days'];
            $scaledSubDays = $days ? ($days * $this->scale) - 1 : $this->totalDays - 1;
            $start = $this->endDate->copy()->subDays(min($this->totalDays - 1, $scaledSubDays))->toDateString();

            $this->outletMeta[$outlet->id] = [
                'code' => $cfg[$i]['code'],
                'mult' => (float) $cfg[$i]['mult'],
                'kasirs' => $kasirs,
                'idx' => $i,
                'region' => (int) $cfg[$i]['region'],
                'start' => $start,
            ];
        }

        // Tambah outlet ekstra saat scale > 1 untuk menguji paginasi, filter multi-outlet, dan volume lebih besar.
        $extraOutletCount = max(0, $this->scale - 1);
        for ($e = 1; $e <= $extraOutletCount; $e++) {
            $region = ($e % 2 === 1) ? 1 : 2;
            $spv = $this->regionSpv[$region];
            $outlet = Outlet::firstOrCreate(
                ['company_id' => $penjualan->id, 'name' => "Outlet Dev {$e}"],
                [
                    'address' => "Jl. Pengembangan No. {$e}, Yogyakarta",
                    'is_active' => true,
                    'shared_username' => "dev{$e}.pos",
                    'shared_password' => DemoOutlets::PASSWORD,
                ]
            );
            $this->ensureOutletSharedCredential($outlet, "dev{$e}.pos");

            DB::table('user_outlet_roles')->updateOrInsert(
                ['user_id' => $spv->id, 'outlet_id' => $outlet->id, 'role' => 'spv_regional'],
                ['is_active' => 1, 'created_at' => now(), 'updated_at' => now()]
            );

            $kasirs = [];
            for ($k = 1; $k <= 2; $k++) {
                $username = "dev.kasir{$e}{$k}";
                $u = User::firstOrCreate(
                    ['username' => $username],
                    ['name' => "Kasir Dev {$e}-{$k}", 'password' => DemoOutlets::PASSWORD, 'is_active' => true]
                );
                DB::table('user_outlet_roles')->updateOrInsert(
                    ['user_id' => $u->id, 'outlet_id' => $outlet->id, 'role' => 'kasir'],
                    ['is_active' => 1, 'created_at' => now(), 'updated_at' => now()]
                );
                $this->ensureEmployee($u, $penjualan->id, 'paruh_waktu', 1850000 + 50000 * $k);
                $kasirs[] = $u->id;
            }

            $this->outletMeta[$outlet->id] = [
                'code' => 'D'.$e,
                'mult' => 0.85 + (($e % 3) * 0.15),
                'kasirs' => $kasirs,
                'idx' => 5 + $e,
                'region' => $region,
                'start' => $this->endDate->copy()->subDays(min($this->totalDays - 1, 20 * $this->scale - 1))->toDateString(),
            ];
            $outlets[] = $outlet;
        }

        // Staf per PT (non-kasir)
        $staff = [
            'HOLDING' => [['Maya Kusuma', 'P', 5200000], ['Dimas Pratama', 'L', 5200000]],
            'PRODUKSI' => [['Joko Susilo', 'L', 3800000], ['Sri Handayani', 'P', 3800000], ['Eko Saputra', 'L', 3600000], ['Wati Lestari', 'P', 3600000], ['Anto Wibowo', 'L', 3500000]],
            'PACKING' => [['Nur Hidayah', 'P', 3500000], ['Rudi Hartono', 'L', 3500000], ['Fitri Ani', 'P', 3400000]],
            'PENGIRIMAN' => [['Slamet Riyadi', 'L', 3700000], ['Bambang Irawan', 'L', 3700000], ['Taufik Hidayat', 'L', 3600000], ['Yoga Pratama', 'L', 3600000]],
        ];
        $n = 0;
        foreach ($staff as $code => $people) {
            $company = Company::where('code', $code)->firstOrFail();
            foreach ($people as [$name, $jk, $salary]) {
                $u = User::firstOrCreate(
                    ['username' => 'dm.staf'.(++$n)],
                    ['name' => $name, 'password' => DemoOutlets::PASSWORD, 'is_active' => true]
                );
                $this->ensureEmployee($u, $company->id, 'tetap', $salary, $jk);
            }
        }

        // Staf ekstra saat scale > 1
        if ($this->scale > 1) {
            $extraStaffPerCompany = ($this->scale - 1) * 2;
            $devSeq = 0;
            foreach (['HOLDING' => 5000000, 'PRODUKSI' => 3600000, 'PACKING' => 3450000, 'PENGIRIMAN' => 3650000] as $code => $salary) {
                $company = Company::where('code', $code)->firstOrFail();
                for ($s = 1; $s <= $extraStaffPerCompany; $s++) {
                    $devSeq++;
                    $u = User::firstOrCreate(
                        ['username' => "dev.staf{$devSeq}"],
                        ['name' => "Staf Dev {$code} {$s}", 'password' => DemoOutlets::PASSWORD, 'is_active' => true]
                    );
                    $this->ensureEmployee($u, $company->id, 'tetap', $salary + ($s * 100000), $devSeq % 2 ? 'L' : 'P');
                }
            }
        }

        // Karyawan untuk user utama yang sudah ada
        $existing = [
            'rangga' => ['PENJUALAN', 'paruh_waktu', 1800000, 'L'],
            'dewi' => ['PENJUALAN', 'paruh_waktu', 1900000, 'P'],
            'yusuf' => ['PENJUALAN', 'paruh_waktu', 1800000, 'L'],
            'spv1' => ['PENJUALAN', 'tetap', 6500000, 'L'],
            'tes.spv' => ['PENJUALAN', 'tetap', 6500000, 'P'],
            'admin' => ['HOLDING', 'tetap', 6000000, 'P'],
            'spvproduksi' => ['PRODUKSI', 'tetap', 6200000, 'L'],
            'spvpacking' => ['PACKING', 'tetap', 6000000, 'P'],
            'spvpengiriman' => ['PENGIRIMAN', 'tetap', 6000000, 'L'],
            'manajerholding' => ['HOLDING', 'tetap', 9000000, 'L'],
            'owner' => ['HOLDING', 'tetap', 15000000, 'L'],
        ];
        foreach ($existing as $username => [$code, $type, $salary, $jk]) {
            $u = User::where('username', $username)->first();
            if ($u) {
                $this->ensureEmployee($u, Company::where('code', $code)->value('id'), $type, $salary, $jk);
            }
        }

        // Cache resep, harga & bobot popularitas
        $weights = [
            'Kopi Susu Gula Aren' => 30,
            'Kopi Susu Original' => 14,
            'Kopi Hitam' => 8,
            'Cappuccino' => 10,
            'Americano' => 7,
            'Teh Manis' => 7,
            'Teh Tarik' => 5,
            'Coklat Susu' => 6,
            'Matcha Latte' => 5,
        ];
        foreach (DB::table('products')->where('is_active', true)->get() as $p) {
            $this->products[$p->id] = ['price' => (float) $p->price, 'weight' => $weights[$p->name] ?? 4, 'name' => $p->name];
        }
        foreach (DB::table('product_ingredients')->get() as $r) {
            $this->recipes[$r->product_id][$r->ingredient_id] = (float) $r->qty_per_unit;
        }
        foreach (Ingredient::all(['id', 'cost_per_unit', 'outlet_purchasable', 'is_active']) as $ing) {
            $this->ingredientCosts[$ing->id] = (float) $ing->cost_per_unit;
            if ($ing->is_active && $ing->outlet_purchasable) {
                $this->purchasableIngredients[] = $ing->id;
            }
        }

        // Ekspektasi konsumsi per hari, threshold, & stok awal
        $totalW = max(1, array_sum(array_column($this->products, 'weight')));
        $perProduct = [];
        foreach ($this->products as $id => $p) {
            $perProduct[$id] = ($p['weight'] / $totalW) * 1.7 * 1.25;
        }
        $ingredientIds = Ingredient::pluck('id')->all();

        $thresholdRows = [];
        $initMoveRows = [];

        foreach ($outlets as $outlet) {
            $avgOrders = 52 * $this->outletMeta[$outlet->id]['mult'];
            $initAt = Carbon::parse($this->outletMeta[$outlet->id]['start'])->subDay()->setTime(7, 0)->toDateTimeString();

            foreach ($ingredientIds as $iid) {
                $perOrder = 0;
                foreach ($this->recipes as $pid => $r) {
                    $perOrder += ($r[$iid] ?? 0) * ($perProduct[$pid] ?? 0);
                }
                $perDay = $avgOrders * $perOrder;
                $this->expected[$outlet->id][$iid] = $perDay;
                if ($perDay <= 0) {
                    continue;
                }

                $thresholdRows[] = [
                    'outlet_id' => $outlet->id,
                    'ingredient_id' => $iid,
                    'min_qty' => ceil($perDay * 9),
                    'par_qty' => ceil($perDay * 18),
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $init = ceil($perDay * 16);
                $this->stock[$outlet->id][$iid] = $init;

                $initMoveRows[] = [
                    'outlet_id' => $outlet->id,
                    'ingredient_id' => $iid,
                    'type' => 'masuk_manual',
                    'qty' => $init,
                    'ref_type' => 'dummy_seed',
                    'ref_id' => 0,
                    'created_at' => $initAt,
                ];
            }

            $this->persistOutletStock($outlet->id);
        }

        if ($thresholdRows) {
            DB::table('stock_thresholds')->upsert($thresholdRows, ['outlet_id', 'ingredient_id'], ['min_qty', 'par_qty', 'updated_at']);
        }
        foreach (array_chunk($initMoveRows, 500) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }
    }

    private function ensureOutletSharedCredential(Outlet $outlet, ?string $preferredUsername = null): void
    {
        if ($outlet->shared_username !== null) {
            return;
        }

        $base = $preferredUsername ?? Str::slug($outlet->name, '').'.pos';
        $username = $base;
        $suffix = 1;

        while (Outlet::where('shared_username', $username)->where('id', '!=', $outlet->id)->exists()) {
            $username = Str::beforeLast($base, '.pos').($suffix++).'.pos';
        }

        $outlet->update([
            'shared_username' => $username,
            'shared_password' => DemoOutlets::PASSWORD,
        ]);
    }

    private function ensureEmployee(User $u, int $companyId, string $type, float $salary, ?string $jk = null): void
    {
        if (DB::table('employees')->where('user_id', $u->id)->exists()) {
            return;
        }

        DB::table('employees')->insert([
            'user_id' => $u->id,
            'company_id' => $companyId,
            'jenis_kelamin' => $jk ?? (mt_rand(0, 1) ? 'L' : 'P'),
            'no_hp' => '08'.mt_rand(11, 99).mt_rand(1000000, 9999999),
            'email' => null,
            'employment_type' => $type,
            'base_salary' => $salary,
            'joined_at' => $this->startDate->copy()->subDays(mt_rand(15, 180))->toDateString(),
            'status' => 'aktif',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function spvFor(int $outletId): User
    {
        return $this->regionSpv[$this->outletMeta[$outletId]['region']];
    }

    private function persistOutletStock(int $outletId): void
    {
        $rows = [];
        foreach ($this->stock[$outletId] ?? [] as $ingId => $qty) {
            $rows[] = [
                'outlet_id' => $outletId,
                'ingredient_id' => $ingId,
                'current_stock' => round($qty, 4),
            ];
        }

        if ($rows !== []) {
            DB::table('ingredient_stocks')->upsert($rows, ['outlet_id', 'ingredient_id'], ['current_stock']);
        }
    }

    // ------------------------------------------------------------------
    // KUPON PROMOSI
    // ------------------------------------------------------------------

    private function seedCoupons(): void
    {
        $outletIds = array_keys($this->outletMeta);
        $total = 10 * $this->scale;
        $notes = [
            'Kompensasi antrean lama via WhatsApp',
            'Voucher promo pelanggan setia',
            'Hadiah kritik & saran pelanggan',
            'Promo pembukaan booth baru',
        ];

        for ($i = 1; $i <= $total; $i++) {
            $status = match (true) {
                $i % 10 === 0 => 'dibatalkan',
                default => 'aktif',
            };
            $expiresOn = ($i % 7 === 0)
                ? $this->endDate->copy()->subDays(mt_rand(1, 5))->toDateString()
                : $this->endDate->copy()->addDays(mt_rand(10, 45))->toDateString();

            Coupon::create([
                'code' => strtoupper(substr(md5('DEV-KPN-'.$this->scale.'-'.$i), 0, 8)),
                'status' => $status,
                'usage_limit' => $i % 5 === 0 ? null : ($i % 3 === 0 ? 3 : 1),
                'used_count' => 0,
                'max_items' => $i % 4 === 0 ? 4 : null,
                'expires_on' => $expiresOn,
                'outlet_id' => ($i % 3 === 0) ? $outletIds[$i % count($outletIds)] : null,
                'note' => $notes[$i % count($notes)],
                'created_by' => $this->admin->id,
                'created_at' => $this->startDate->copy()->addDays(mt_rand(0, max(1, $this->totalDays - 2))),
                'updated_at' => now(),
            ]);
            $this->stats['coupons']++;
        }
    }

    // ------------------------------------------------------------------
    // SIMULASI HARIAN
    // ------------------------------------------------------------------

    private function simulate(): void
    {
        $i = 0;
        $stockInterval = max(4, 9 - min($this->scale, 4));
        $progressInterval = max(10, intdiv($this->totalDays, 6));

        foreach (CarbonPeriod::create($this->startDate, $this->endDate) as $day) {
            $i++;
            $day = Carbon::instance($day)->startOfDay();
            $isToday = $day->isSameDay($this->realNow);

            $this->runEventsFor($day, $isToday ? $this->realNow : null);

            DB::transaction(function () use ($day, $i, $isToday) {
                foreach (array_keys($this->outletMeta) as $outletId) {
                    if ($day->toDateString() < $this->outletMeta[$outletId]['start']) {
                        continue;
                    }

                    $this->simulateOutletDay($outletId, $day, $i / $this->totalDays, $isToday);
                }

                if (! $isToday || $this->realNow->hour >= 8) {
                    $this->simulateStaffAttendance($day);
                }
            });

            if (! $isToday) {
                Carbon::setTestNow($day->copy()->setTime(21, 30));
                (new AutoOrderGenerator)->run();
                $this->scheduleNewPos($day);
                $this->scheduleHandovers($day);
                if ($i % $stockInterval === 4 % $stockInterval) {
                    $this->scheduleStockBatch($day);
                }
            }

            if ($i % $progressInterval === 0 || $i === $this->totalDays) {
                $this->command?->line("   hari ke-{$i}/{$this->totalDays} selesai ({$day->toDateString()})");
            }
        }
    }

    private function simulateOutletDay(int $outletId, Carbon $day, float $progress, bool $isToday): void
    {
        $meta = &$this->outletMeta[$outletId];
        $isWeekend = $day->isWeekend();
        $kasirId = $meta['kasirs'][($day->dayOfYear + $meta['idx']) % count($meta['kasirs'])];

        if ($isToday && $this->realNow->hour < 8) {
            return;
        }

        // Cuaca (Markov sederhana)
        $wasRain = $this->rain[$outletId] ?? false;
        $rain = mt_rand(1, 100) <= ($wasRain ? 45 : 18);
        $this->rain[$outletId] = $rain;
        if ($rain && ! $isToday) {
            $start = $day->copy()->setTime(mt_rand(11, 15), mt_rand(0, 59));
            DB::table('weather_logs')->insert([
                ['outlet_id' => $outletId, 'status' => 'hujan', 'changed_by' => $kasirId, 'changed_at' => $start],
                ['outlet_id' => $outletId, 'status' => 'normal', 'changed_by' => $kasirId, 'changed_at' => $start->copy()->addHours(mt_rand(2, 4))],
            ]);
        }

        // Jumlah order (hari ini diskalakan sesuai jam berjalan)
        $base = 42 * $meta['mult'] * (1 + 0.15 * $progress) * ($isWeekend ? 1.4 : 1) * ($rain ? 0.8 : 1);
        $n = max(12, (int) round($base * (0.88 + mt_rand(0, 24) / 100)));

        if ($isToday) {
            $elapsedFraction = min(1.0, max(0.15, ($this->realNow->hour - 7) / 13));
            $n = max(4, (int) round($n * $elapsedFraction));
        }

        // Shift
        $modal = [300000, 400000, 500000][mt_rand(0, 2)];
        $opened = $day->copy()->setTime(7, mt_rand(45, 59), mt_rand(0, 59));
        $shiftId = DB::table('shifts')->insertGetId([
            'outlet_id' => $outletId,
            'kasir_id' => $kasirId,
            'modal_awal' => $modal,
            'opened_at' => $opened,
            'status' => 'berjalan',
            'created_at' => $opened,
            'updated_at' => $opened,
        ]);
        DB::table('shift_checklists')->insert(array_map(
            fn ($k) => ['shift_id' => $shiftId, 'item_key' => $k, 'checked_at' => $opened],
            ['meja', 'tv', 'mesin', 'alat']
        ));
        DB::table('attendance_logs')->insert([
            'user_id' => $kasirId,
            'outlet_id' => $outletId,
            'company_id' => null,
            'verified_at' => $opened->copy()->subMinutes(mt_rand(5, 15)),
            'method' => 'face_recognition',
        ]);

        // Waktu order terurut
        $maxOrderTs = $isToday ? $this->realNow->copy()->subMinutes(2) : $day->copy()->setTime(20, 45);
        $times = [];
        for ($k = 0; $k < $n; $k++) {
            $r = mt_rand(1, 100);
            $hour = $r <= 25 ? mt_rand(8, 10) : ($r <= 50 ? mt_rand(12, 14) : ($r <= 80 ? mt_rand(16, 19) : mt_rand(8, 20)));
            $candidate = $day->copy()->setTime($hour, mt_rand(0, 59), mt_rand(0, 59));
            if ($isToday && $candidate->gt($maxOrderTs)) {
                $spanSeconds = max(60, $opened->diffInSeconds($maxOrderTs));
                $candidate = $opened->copy()->addSeconds(mt_rand(30, $spanSeconds));
            }
            $times[] = $candidate;
        }
        usort($times, fn ($a, $b) => $a <=> $b);

        $queue = DB::table('orders')->where('outlet_id', $outletId)->whereDate('created_at', $day)->count();
        $tunaiTotal = 0.0;
        $itemsRows = [];
        $payRows = [];
        $moveRows = [];
        $cancelRows = [];

        $availableCoupons = ! $isToday ? Coupon::where('status', 'aktif')
            ->whereNull('max_items')
            ->where('expires_on', '>=', $day->toDateString())
            ->where(fn ($q) => $q->whereNull('outlet_id')->orWhere('outlet_id', $outletId))
            ->where(fn ($q) => $q->whereNull('usage_limit')->orWhereColumn('used_count', '<', 'usage_limit'))
            ->limit(1)
            ->get() : collect();

        foreach ($times as $idx => $t) {
            $queue++;
            [$lines, $total] = $this->randomCart();
            $status = 'diambil';
            $cancelStatus = null;
            $paymentMethod = 'tunai';
            $redeemedCoupon = null;

            if ($idx === 0 && $availableCoupons->isNotEmpty() && mt_rand(1, 100) <= 15) {
                $redeemedCoupon = $availableCoupons->shift();
                $paymentMethod = 'kupon';
            } else {
                $roll = mt_rand(1, 1000);
                if ($roll <= 15) {
                    $status = 'dibatalkan';
                    $cancelStatus = 'disetujui';
                } elseif ($roll <= 20) {
                    $cancelStatus = 'ditolak';
                }
            }

            $invoiceNo = $outletId === 1
                ? 'INV-'.$day->format('Ymd').'-'.str_pad((string) $queue, 4, '0', STR_PAD_LEFT)
                : 'INV-'.$day->format('Ymd').'-'.$meta['code'].str_pad((string) $queue, 4, '0', STR_PAD_LEFT);

            $orderId = DB::table('orders')->insertGetId([
                'outlet_id' => $outletId,
                'shift_id' => $shiftId,
                'kasir_id' => $kasirId,
                'invoice_no' => $invoiceNo,
                'queue_no' => $queue,
                'total' => $total,
                'payment_method' => $paymentMethod,
                'coupon_id' => $redeemedCoupon?->id,
                'status' => $status,
                'created_at' => $t,
            ]);

            foreach ($lines as [$pid, $qty]) {
                $itemsRows[] = [
                    'order_id' => $orderId,
                    'product_id' => $pid,
                    'qty' => $qty,
                    'price' => $this->products[$pid]['price'],
                ];
                foreach ($this->recipes[$pid] ?? [] as $iid => $per) {
                    $qtyUsed = $per * $qty;
                    $this->stock[$outletId][$iid] = ($this->stock[$outletId][$iid] ?? 0) - $qtyUsed;
                    $moveRows[] = [
                        'outlet_id' => $outletId,
                        'ingredient_id' => $iid,
                        'type' => 'keluar_penjualan',
                        'qty' => -$qtyUsed,
                        'ref_type' => 'orders',
                        'ref_id' => $orderId,
                        'created_at' => $t,
                    ];
                }
            }

            if ($paymentMethod === 'kupon' && $redeemedCoupon) {
                $payRows[] = [
                    'order_id' => $orderId,
                    'method' => 'kupon',
                    'amount' => $total,
                    'tunai_dibayar' => 0,
                    'kembalian' => 0,
                    'status' => 'berhasil',
                    'paid_at' => $t,
                ];
                $nextUsed = $redeemedCoupon->used_count + 1;
                $exhausted = $redeemedCoupon->usage_limit !== null && $nextUsed >= $redeemedCoupon->usage_limit;
                $redeemedCoupon->update([
                    'status' => $exhausted ? 'terpakai' : 'aktif',
                    'used_count' => $nextUsed,
                    'order_id' => $orderId,
                    'used_outlet_id' => $outletId,
                    'used_at' => $t,
                ]);
            } else {
                $paid = (int) (ceil($total / 5000) * 5000);
                if (mt_rand(1, 100) <= 25) {
                    $paid = (int) (ceil($total / 50000) * 50000);
                }
                $payRows[] = [
                    'order_id' => $orderId,
                    'method' => 'tunai',
                    'amount' => $total,
                    'tunai_dibayar' => $paid,
                    'kembalian' => $paid - $total,
                    'status' => 'berhasil',
                    'paid_at' => $t,
                ];
                if ($status !== 'dibatalkan') {
                    $tunaiTotal += $total;
                }
            }

            if ($cancelStatus) {
                $cancelRows[] = [
                    'order_id' => $orderId,
                    'requested_by' => $kasirId,
                    'status' => $cancelStatus,
                    'approved_by' => $this->spvFor($outletId)->id,
                    'requested_at' => $t->copy()->addMinutes(3),
                    'resolved_at' => $t->copy()->addMinutes(mt_rand(8, 25)),
                    'acknowledged_at' => $isToday ? null : $t->copy()->addMinutes(30),
                ];
                $this->stats['cancel']++;
            }
            $this->stats['orders']++;
        }

        foreach (array_chunk($itemsRows, 500) as $c) {
            DB::table('order_items')->insert($c);
        }
        foreach (array_chunk($payRows, 500) as $c) {
            DB::table('payments')->insert($c);
        }
        foreach (array_chunk($moveRows, 500) as $c) {
            DB::table('stock_movements')->insert($c);
        }
        if ($cancelRows) {
            DB::table('cancellation_requests')->insert($cancelRows);
        }

        // Pengeluaran kas (termasuk belanja_bahan sesekali)
        $expenseNotes = [
            ['Beli es batu', 'es_batu'],
            ['Galon air minum', 'lainnya'],
            ['Plastik & sedotan', 'kemasan'],
            ['Tisu & sabun', 'kebersihan'],
            ['Gas LPG', 'gas'],
            ['Parkir/ongkir bahan', 'transport'],
        ];
        $expenseTotal = 0.0;
        $expensePhoto = $this->dummyExpensePhoto();
        $expenseCount = $isToday ? mt_rand(0, 1) : mt_rand(0, 2);

        for ($e = $expenseCount; $e > 0; $e--) {
            $expenseAt = $isToday
                ? $opened->copy()->addMinutes(mt_rand(15, max(20, $opened->diffInMinutes($maxOrderTs))))
                : $day->copy()->setTime(mt_rand(9, 18), mt_rand(0, 59));

            if ($this->purchasableIngredients !== [] && mt_rand(1, 100) <= 18) {
                $iid = $this->purchasableIngredients[mt_rand(0, count($this->purchasableIngredients) - 1)];
                $qty = (float) mt_rand(10, 40);
                $nominal = mt_rand(4, 15) * 5000;
                $expenseId = DB::table('expenses')->insertGetId([
                    'outlet_id' => $outletId,
                    'shift_id' => $shiftId,
                    'category' => 'belanja_bahan',
                    'nominal' => $nominal,
                    'note' => 'Belanja bahan darurat outlet',
                    'photo_path' => $expensePhoto,
                    'goods_photo_path' => $expensePhoto,
                    'created_by' => $kasirId,
                    'created_at' => $expenseAt,
                ]);
                DB::table('expense_items')->insert([
                    'expense_id' => $expenseId,
                    'ingredient_id' => $iid,
                    'qty' => $qty,
                    'expiry_date' => null,
                ]);
                $this->stock[$outletId][$iid] = ($this->stock[$outletId][$iid] ?? 0) + $qty;
                DB::table('stock_movements')->insert([
                    'outlet_id' => $outletId,
                    'ingredient_id' => $iid,
                    'type' => 'masuk_manual',
                    'qty' => $qty,
                    'ref_type' => 'expenses',
                    'ref_id' => $expenseId,
                    'note' => 'Belanja bahan kasir',
                    'created_at' => $expenseAt,
                ]);
            } else {
                [$noteText, $cat] = $expenseNotes[mt_rand(0, 5)];
                $nominal = mt_rand(3, 20) * 5000;
                DB::table('expenses')->insert([
                    'outlet_id' => $outletId,
                    'shift_id' => $shiftId,
                    'category' => $cat,
                    'nominal' => $nominal,
                    'note' => $noteText,
                    'photo_path' => $expensePhoto,
                    'created_by' => $kasirId,
                    'created_at' => $expenseAt,
                ]);
            }

            $expenseTotal += $nominal;
            $this->stats['expenses']++;
        }

        if ($isToday) {
            foreach (array_keys($this->stock[$outletId]) as $iid) {
                $this->stock[$outletId][$iid] = max(0, $this->stock[$outletId][$iid]);
            }
            $this->persistOutletStock($outletId);

            return;
        }

        // Closing stock (rata-rata selisih kecil; 30% hari ada sedikit kerugian)
        $closeAt = $day->copy()->setTime(20, 55);
        $closingId = DB::table('closing_stocks')->insertGetId([
            'outlet_id' => $outletId,
            'shift_id' => $shiftId,
            'tanggal' => $day->toDateString(),
            'has_kerugian' => 0,
            'kerugian_nilai' => 0,
            'created_at' => $closeAt,
        ]);
        $kerugian = false;
        $kerugianNilai = 0.0;
        $shortage = mt_rand(1, 100) <= 30;
        $itemRows = [];
        $closingMoves = [];

        foreach ($this->stock[$outletId] as $iid => $sistem) {
            $sistem = max(0, $sistem);
            $real = $sistem;
            if ($shortage && mt_rand(1, 100) <= 40) {
                $real = round($sistem * (1 - mt_rand(1, 4) / 100));
            } elseif (mt_rand(1, 100) <= 5) {
                $real = round($sistem * (1 + mt_rand(1, 2) / 100));
            }
            $sel = round($real - $sistem, 4);
            if ($sel < 0) {
                $kerugian = true;
                $kerugianNilai += abs($sel) * ($this->ingredientCosts[$iid] ?? 0);
            }
            $itemRows[] = [
                'closing_stock_id' => $closingId,
                'ingredient_id' => $iid,
                'stok_sistem' => $sistem,
                'stok_real' => $real,
                'selisih' => $sel,
            ];
            if ($sel != 0) {
                $closingMoves[] = [
                    'outlet_id' => $outletId,
                    'ingredient_id' => $iid,
                    'type' => 'penyesuaian_closing',
                    'qty' => $sel,
                    'ref_type' => 'closing_stocks',
                    'ref_id' => $closingId,
                    'created_at' => $closeAt,
                ];
            }
            $this->stock[$outletId][$iid] = $real;
        }

        $this->persistOutletStock($outletId);

        if ($itemRows) {
            DB::table('closing_stock_items')->insert($itemRows);
        }
        if ($closingMoves) {
            DB::table('stock_movements')->insert($closingMoves);
        }
        DB::table('closing_stocks')->where('id', $closingId)->update([
            'has_kerugian' => $kerugian ? 1 : 0,
            'kerugian_nilai' => round($kerugianNilai, 2),
        ]);

        // Tutup shift
        $kasSistem = $modal + $tunaiTotal - $expenseTotal;
        $selisih = mt_rand(1, 100) <= 82 ? 0 : (mt_rand(0, 1) ? -1 : 1) * mt_rand(1, 10) * 1000;
        DB::table('shifts')->where('id', $shiftId)->update([
            'kas_fisik' => $kasSistem + $selisih,
            'selisih' => $selisih,
            'closed_at' => $day->copy()->setTime(21, mt_rand(0, 15)),
            'status' => 'ditutup',
            'updated_at' => $day->copy()->setTime(21, 10),
        ]);
    }

    /** @return array{0: list<array{0: int, 1: int}>, 1: float} */
    private function randomCart(): array
    {
        $r = mt_rand(1, 100);
        $lines = $r <= 55 ? 1 : ($r <= 85 ? 2 : 3);
        $ids = array_keys($this->products);
        $weights = array_column($this->products, 'weight');
        $cart = [];
        $total = 0.0;

        for ($l = 0; $l < $lines; $l++) {
            $pid = $this->weightedPick($ids, $weights);
            $q = mt_rand(1, 100);
            $qty = $q <= 80 ? 1 : ($q <= 97 ? 2 : 3);
            $cart[$pid] = ($cart[$pid] ?? 0) + $qty;
        }

        $out = [];
        foreach ($cart as $pid => $qty) {
            $out[] = [$pid, $qty];
            $total += $this->products[$pid]['price'] * $qty;
        }

        return [$out, $total];
    }

    /** @param list<int> $ids @param list<int> $weights */
    private function weightedPick(array $ids, array $weights): int
    {
        $r = mt_rand(1, max(1, array_sum($weights)));
        foreach ($weights as $k => $w) {
            if (($r -= $w) <= 0) {
                return $ids[$k];
            }
        }

        return $ids[0];
    }

    private function simulateStaffAttendance(Carbon $day): void
    {
        if ($day->isSunday()) {
            return;
        }

        $rows = [];
        $employees = DB::table('employees')
            ->join('companies', 'companies.id', '=', 'employees.company_id')
            ->where('companies.code', '!=', 'PENJUALAN')
            ->get(['employees.user_id', 'employees.company_id']);

        foreach ($employees as $e) {
            if (mt_rand(1, 100) <= 93) {
                $rows[] = [
                    'user_id' => $e->user_id,
                    'outlet_id' => null,
                    'company_id' => $e->company_id,
                    'verified_at' => $day->copy()->setTime(7, mt_rand(30, 59), mt_rand(0, 59)),
                    'method' => 'face_recognition',
                ];
            }
        }

        if ($rows) {
            DB::table('attendance_logs')->insert($rows);
        }
    }

    // ------------------------------------------------------------------
    // EVENT ALUR BISNIS (lewat Service asli, di-time-travel)
    // ------------------------------------------------------------------

    private function at(Carbon $date, int $hour, \Closure $fn): void
    {
        $this->events[] = ['at' => $date->copy()->setTime($hour, mt_rand(0, 40)), 'fn' => $fn];
    }

    private function runEventsFor(Carbon $day, ?Carbon $cutoff = null): void
    {
        $due = array_filter($this->events, function ($e) use ($day, $cutoff) {
            if (! $e['at']->isSameDay($day)) {
                return false;
            }

            return $cutoff === null || $e['at']->lte($cutoff);
        });
        usort($due, fn ($a, $b) => $a['at'] <=> $b['at']);

        foreach ($due as $e) {
            Carbon::setTestNow($e['at']);
            ($e['fn'])();
        }

        $this->events = array_values(array_filter(
            $this->events,
            fn ($e) => ! $e['at']->isSameDay($day) && $e['at'] > $day
        ));
    }

    private function scheduleNewPos(Carbon $day): void
    {
        $pos = PurchaseOrder::where('status', 'menunggu_approval_spv')
            ->whereNotIn('id', $this->scheduledPos)
            ->get();
        $qcFailStart = $this->endDate->copy()->subDays(13);

        foreach ($pos as $po) {
            $this->scheduledPos[] = $po->id;
            $this->stats['po']++;
            $outletId = $po->outlet_id;
            $poId = $po->id;
            $reject = $this->rejectedPos === 0 && $this->stats['po'] === 3;
            $qcFail = $day->gte($qcFailStart) && $this->outletMeta[$outletId]['idx'] === 2;
            $d = $day->copy();

            if ($reject) {
                $this->rejectedPos++;
                $this->at(
                    $d->copy()->addDay(),
                    10,
                    fn () => app(PurchaseOrderService::class)->reject(
                        PurchaseOrder::find($poId),
                        $this->spvFor($outletId),
                        'Stok outlet masih cukup, order belum diperlukan'
                    )
                );

                continue;
            }

            $this->at($d->copy()->addDay(), 10, function () use ($poId, $outletId) {
                $po = PurchaseOrder::with('items')->find($poId);
                $rev = [];
                foreach ($po->items as $it) {
                    if (mt_rand(1, 100) <= 15) {
                        $rev[] = ['id' => $it->id, 'qty_disetujui' => round($it->qty_diminta * 0.9)];
                    }
                }
                app(PurchaseOrderService::class)->approve(
                    $po,
                    $rev,
                    $this->spvFor($outletId),
                    $rev ? 'Disesuaikan dengan stok gudang' : null
                );
            });

            $mode = 'pass';
            if ($qcFail) {
                $this->qcFailSeq++;
                $mode = [1 => 'repack', 2 => 'destroy', 3 => 'repack', 4 => 'stuck'][$this->qcFailSeq] ?? 'repack';
            }

            $this->scheduleFlow($poId, $outletId, $d, 2, $mode, $this->stats['po'] === 4);
        }
    }

    /**
     * Rantai produksi -> packing -> QC -> (kemas ulang/musnahkan) -> kirim -> invoice.
     *
     * @param  string  $mode  pass|repack|destroy|stuck
     */
    private function scheduleFlow(int $poId, int $outletId, Carbon $d, int $o, string $mode, bool $cancelFirst = false): void
    {
        $prod = fn () => app(ProductionBatchService::class);
        $pack = fn () => app(PackingOrderService::class);

        if ($cancelFirst) {
            $this->at($d->copy()->addDays($o), 8, fn () => $prod()->start(PurchaseOrder::find($poId), $this->spvProduksi));
            $this->at($d->copy()->addDays($o), 11, fn () => $prod()->cancel(
                PurchaseOrder::find($poId)->productionBatch,
                $this->spvProduksi,
                'kendala_alat',
                'Mesin pengaduk bermasalah, menunggu teknisi'
            ));
            $o++;
        }

        $this->at($d->copy()->addDays($o), 8, function () use ($poId, $prod) {
            $po = PurchaseOrder::with('items.ingredient')->find($poId);
            if (mt_rand(1, 100) <= 12 && ProductionOrdersTable::stockEnough($po)) {
                $prod()->fulfillFromStock($po, $this->spvProduksi);
            } else {
                $prod()->start($po, $this->spvProduksi);
            }
        });

        $this->at($d->copy()->addDays($o + 1), 15, function () use ($poId, $outletId, $prod) {
            $po = PurchaseOrder::with('items')->find($poId);
            $batch = $po->productionBatch;
            if ($batch->kind === 'dari_stok') {
                return;
            }
            $short = mt_rand(1, 100) <= 6;
            $prod()->finish(
                $batch,
                $po->items->map(fn ($i) => [
                    'ingredient_id' => $i->ingredient_id,
                    'qty_dihasilkan' => round((float) ($i->qty_disetujui ?? $i->qty_diminta) * ($short ? 0.97 : 1)),
                ])->all(),
                $short ? 'kendala_alat' : null,
                true,
                $short ? 'Mesin pengaduk melambat' : null
            );

            $backorder = PurchaseOrder::where('parent_po_id', $poId)->whereDoesntHave('productionBatch')->latest('id')->first();
            if ($backorder && ! in_array($backorder->id, $this->scheduledPos, true)) {
                $this->scheduledPos[] = $backorder->id;
                $this->scheduleFlow($backorder->id, $outletId, now()->copy()->startOfDay(), 1, 'pass');
            }
        });

        $this->at($d->copy()->addDays($o + 1), 16, fn () => $pack()->start(PurchaseOrder::find($poId)->productionBatch, $this->spvPacking));
        $this->at($d->copy()->addDays($o + 2), 9, function () use ($poId, $pack) {
            $batch = PurchaseOrder::find($poId)->productionBatch->load('items');
            $pack()->pack(
                $batch->packingOrder,
                $batch->items->map(fn ($i) => [
                    'ingredient_id' => $i->ingredient_id,
                    'qty_dikemas' => (float) $i->qty_dihasilkan,
                ])->all(),
                $this->spvPacking
            );
        });

        if ($mode === 'pass') {
            $this->at($d->copy()->addDays($o + 2), 11, fn () => $pack()->qc(
                PurchaseOrder::find($poId)->productionBatch->packingOrder,
                $this->spvPacking,
                true,
                'Kemasan & jumlah sesuai',
                null,
                [$this->dummyQcPhoto()],
                QcChecklist::allChecked(),
                null,
                mt_rand(1, 3)
            ));
            $this->scheduleShipping($poId, $outletId, $d, $o + 2, 14);

            return;
        }

        $reasonKey = array_keys(self::QC_REASONS)[$this->qcFailSeq % 4];
        $this->at($d->copy()->addDays($o + 2), 11, fn () => $pack()->qc(
            PurchaseOrder::find($poId)->productionBatch->packingOrder,
            $this->spvPacking,
            false,
            self::QC_REASONS[$reasonKey],
            $reasonKey,
            [$this->dummyQcPhoto()]
        ));

        if ($mode === 'repack') {
            $this->at($d->copy()->addDays($o + 3), 9, fn () => $pack()->repack(
                PurchaseOrder::find($poId)->productionBatch->packingOrder,
                $this->spvPacking,
                'Kemasan diganti dan segel dicek ulang'
            ));
            $this->at($d->copy()->addDays($o + 3), 13, fn () => $pack()->qc(
                PurchaseOrder::find($poId)->productionBatch->packingOrder,
                $this->spvPacking,
                true,
                'Lolos setelah dikemas ulang',
                null,
                [$this->dummyQcPhoto()],
                QcChecklist::allChecked(),
                null,
                mt_rand(1, 3)
            ));
            $this->scheduleShipping($poId, $outletId, $d, $o + 3, 15);
        } elseif ($mode === 'destroy') {
            $this->at($d->copy()->addDays($o + 3), 9, fn () => $pack()->destroy(
                PurchaseOrder::find($poId)->productionBatch->packingOrder,
                $this->spvPacking,
                'Dimusnahkan, produksi ulang dijadwalkan'
            ));
            $this->scheduleFlow($poId, $outletId, $d, $o + 4, 'pass');
        }
    }

    /** Produksi stok (di luar pesanan): tiga bahan bergantian, kebutuhan sekitar 3 hari seluruh outlet. */
    private function scheduleStockBatch(Carbon $day): void
    {
        $demand = [];
        foreach ($this->expected as $row) {
            foreach ($row as $iid => $qty) {
                $demand[$iid] = ($demand[$iid] ?? 0) + $qty;
            }
        }
        $pool = array_keys(array_filter($demand, fn ($q) => $q > 0));
        sort($pool);

        if (count($pool) < 3) {
            return;
        }

        $plan = [];
        for ($k = 0; $k < 3; $k++) {
            $iid = $pool[($this->stockBatchSeq * 3 + $k) % count($pool)];
            $plan[] = ['ingredient_id' => $iid, 'qty' => (float) ceil($demand[$iid] * 3)];
        }
        $this->stockBatchSeq++;

        $batchId = null;
        $this->at($day->copy()->addDay(), 9, function () use ($plan, &$batchId) {
            $batchId = app(ProductionBatchService::class)->startStock($this->spvProduksi, $plan)->id;
        });
        $this->at($day->copy()->addDays(2), 10, function () use ($plan, &$batchId) {
            if ($batchId) {
                app(ProductionBatchService::class)->finish(
                    ProductionBatch::find($batchId),
                    array_map(fn ($p) => ['ingredient_id' => $p['ingredient_id'], 'qty_dihasilkan' => $p['qty']], $plan)
                );
            }
        });
    }

    private function scheduleShipping(int $poId, int $outletId, Carbon $d, int $base, int $dispatchHour): void
    {
        $vendors = ['JNE Trucking', 'SiCepat Cargo', 'Kurir Internal', 'Lalamove'];
        $vendor = $vendors[mt_rand(0, 3)];
        $trackingNo = 'TRK-'.$d->format('md').'-'.str_pad((string) $poId, 4, '0', STR_PAD_LEFT);

        $this->at($d->copy()->addDays($base), $dispatchHour, function () use ($poId, $vendor, $trackingNo) {
            $shipment = app(ShipmentService::class)->dispatch(
                PurchaseOrder::find($poId)->productionBatch->packingOrder,
                $this->spvPengiriman,
                $vendor,
                $trackingNo
            );
            if (mt_rand(1, 100) <= 10) {
                app(ShipmentService::class)->reportIncident(
                    $shipment,
                    $this->spvPengiriman,
                    'ditunda',
                    'Kurir tertahan hujan deras di rute pengiriman'
                );
            }
        });

        $this->at($d->copy()->addDays($base + 1), 11, fn () => app(ShipmentService::class)->markDelivered(
            PurchaseOrder::find($poId)->productionBatch->packingOrder->shipment,
            $this->spvPengiriman,
            'Paket diserahkan ke kasir outlet',
            [$this->dummyReceivingPhoto()],
            'spv_pengiriman'
        ));

        $this->at($d->copy()->addDays($base + 1), 12, function () use ($poId, $outletId) {
            $po = PurchaseOrder::find($poId);
            $packing = $po->productionBatch->packingOrder->load('items');
            $shipment = $packing->shipment;
            $kasir = User::find($this->outletMeta[$outletId]['kasirs'][0]);
            $outlet = Outlet::find($outletId);

            $short = false;
            $items = [];
            foreach ($packing->items as $it) {
                $kirim = (float) $it->qty_dikemas;
                $real = $kirim;
                $reason = null;
                $roll = mt_rand(1, 100);
                if ($roll <= 12 && round($kirim * 0.97) < $kirim) {
                    $real = round($kirim * 0.97);
                    $reason = 'hilang_di_jalan';
                    $short = true;
                } elseif ($roll <= 15 && round($kirim * 1.02) > $kirim) {
                    $real = round($kirim * 1.02);
                    $reason = 'kelebihan_kirim';
                }
                $items[] = ['ingredient_id' => $it->ingredient_id, 'qty_real' => $real, 'variance_reason' => $reason];
            }

            $hasVariance = collect($items)->contains(fn ($i) => $i['variance_reason']);
            $invoice = app(DeliveryInvoiceService::class)->submit(
                $outlet,
                $kasir,
                'SJ-'.now()->format('Ymd').'-'.$this->outletMeta[$outletId]['code'].str_pad((string) $po->id, 3, '0', STR_PAD_LEFT),
                $shipment->id,
                $items,
                $hasVariance ? [$this->dummyReceivingPhoto()] : [],
                $hasVariance ? 'Dihitung ulang di outlet, selisih sudah dicek.' : null
            );
            $this->syncStock($outletId, collect($items)->pluck('ingredient_id')->all());

            if ($short) {
                $this->scheduleReturn($outletId, $invoice->id, 'barang_rusak');
            } elseif (mt_rand(1, 100) <= 8) {
                $this->scheduleReturn($outletId, $invoice->id, 'kelebihan_stok');
            }
        });

        $this->at($d->copy()->addDays($base + 2), 10, function () use ($poId) {
            $inv = DeliveryInvoice::where('shipment_id', PurchaseOrder::find($poId)->productionBatch->packingOrder->shipment->id)->first();
            if ($inv && $inv->status === 'menunggu_approval') {
                app(DeliveryInvoiceService::class)->approve(
                    $inv->load('items'),
                    $this->admin,
                    $inv->hasShortage() ? ['packing', 'pengiriman', 'pengiriman', 'outlet'][mt_rand(0, 3)] : null,
                    $inv->hasShortage() ? 'Selisih dicatat sebagai susut pengiriman.' : null
                );
            }
            if ($inv) {
                foreach ($inv->items as $it) {
                    $this->stock[$inv->outlet_id][$it->ingredient_id] = (float) DB::table('ingredient_stocks')
                        ->where('outlet_id', $inv->outlet_id)
                        ->where('ingredient_id', $it->ingredient_id)
                        ->value('current_stock');
                }
            }
        });
    }

    private function dummyReturnPhoto(): string
    {
        return $this->ensureDummyImage('public', 'returns/dummy-foto-retur.png', [226, 232, 240], [148, 163, 184], [51, 65, 85], 'FOTO BUKTI (DUMMY)');
    }

    private function dummyQcPhoto(): string
    {
        return $this->ensureDummyImage(QcPhotos::DISK, 'qc/dummy-foto-qc.png', [220, 252, 231], [34, 197, 94], [20, 83, 45], 'FOTO QC (DUMMY)');
    }

    private function dummyReceivingPhoto(): string
    {
        return $this->ensureDummyImage('public', 'receiving/dummy-foto-selisih.png', [254, 243, 199], [217, 119, 6], [120, 53, 15], 'FOTO SELISIH (DUMMY)');
    }

    private function dummyExpensePhoto(): string
    {
        return $this->ensureDummyImage('public', 'expenses/dummy-nota.png', [241, 245, 249], [100, 116, 139], [30, 41, 59], 'NOTA KAS (DUMMY)');
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $bg
     * @param  array{0: int, 1: int, 2: int}  $box
     * @param  array{0: int, 1: int, 2: int}  $fg
     */
    private function ensureDummyImage(string $diskName, string $path, array $bg, array $box, array $fg, string $label): string
    {
        $disk = Storage::disk($diskName);

        if (! $disk->exists($path)) {
            $img = imagecreatetruecolor(320, 240);
            imagefill($img, 0, 0, imagecolorallocate($img, $bg[0], $bg[1], $bg[2]));
            imagefilledrectangle($img, 60, 70, 260, 190, imagecolorallocate($img, $box[0], $box[1], $box[2]));
            imagestring($img, 5, 70, 20, $label, imagecolorallocate($img, $fg[0], $fg[1], $fg[2]));
            ob_start();
            imagepng($img);
            $disk->put($path, ob_get_clean());
        }

        return $path;
    }

    /** @param list<int> $ingredientIds */
    private function syncStock(int $outletId, array $ingredientIds): void
    {
        foreach ($ingredientIds as $iid) {
            $this->stock[$outletId][$iid] = (float) DB::table('ingredient_stocks')
                ->where('outlet_id', $outletId)
                ->where('ingredient_id', $iid)
                ->value('current_stock');
        }
    }

    /** @return list<array{ingredient_id: int, qty: int, reason: ?string}> */
    private function returnItems(int $outletId, ?int $invoiceId, string $type): array
    {
        if ($type === 'barang_rusak' && $invoiceId) {
            return DB::table('delivery_invoice_items')
                ->where('delivery_invoice_id', $invoiceId)
                ->orderBy('id')
                ->limit(2)
                ->get()
                ->map(fn ($it) => [
                    'ingredient_id' => $it->ingredient_id,
                    'qty' => max(1, (int) round($it->qty_real * 0.06)),
                    'reason' => self::RETURN_REASONS[mt_rand(0, 3)],
                ])
                ->all();
        }

        return DB::table('ingredient_stocks')
            ->where('outlet_id', $outletId)
            ->where('current_stock', '>', 100)
            ->orderByDesc('current_stock')
            ->limit(2)
            ->get()
            ->map(fn ($st) => [
                'ingredient_id' => $st->ingredient_id,
                'qty' => max(1, (int) floor($st->current_stock * 0.1)),
                'reason' => null,
            ])
            ->all();
    }

    private function scheduleReturn(int $outletId, int $invoiceId, string $type): void
    {
        $kasir = $this->outletMeta[$outletId]['kasirs'][0];
        $base = now()->copy()->startOfDay();
        $rid = null;
        $note = $type === 'barang_rusak' ? 'Sebagian kemasan rusak/bocor saat diterima' : 'Stok kelebihan, melebihi kapasitas penyimpanan';
        $svc = fn () => app(ReturnRequestService::class);

        $this->at($base->copy()->addDay(), 9, function () use (&$rid, $outletId, $kasir, $type, $invoiceId, $note, $svc) {
            $items = $this->returnItems($outletId, $invoiceId, $type);
            if ($items === []) {
                return;
            }
            $photos = ($type === 'barang_rusak' || mt_rand(1, 100) <= 40) ? [$this->dummyReturnPhoto()] : [];
            $rid = $svc()->submit(
                Outlet::find($outletId),
                User::find($kasir),
                $type,
                $type === 'barang_rusak' ? $invoiceId : null,
                $note,
                $items,
                $photos
            )->id;
        });

        $this->at($base->copy()->addDays(2), 10, function () use (&$rid, $outletId, $svc) {
            if (! $rid) {
                return;
            }
            $r = ReturnRequest::with('items')->find($rid);
            if (mt_rand(1, 100) <= 15) {
                $svc()->reject($r, $this->spvFor($outletId), 'Foto bukti kurang jelas, mohon ajukan ulang');

                return;
            }
            $svc()->approve($r, $this->spvFor($outletId));
            $this->syncStock($outletId, $r->items->pluck('ingredient_id')->all());
        });

        $this->at($base->copy()->addDays(3), 10, function () use (&$rid, $outletId, $svc) {
            $r = $rid ? ReturnRequest::with('items')->find($rid) : null;
            if ($r && $r->status === 'disetujui_spv' && $r->type === 'kelebihan_stok') {
                $svc()->markPickedUp($r);
                $this->syncStock($outletId, $r->items->pluck('ingredient_id')->all());
            }
        });

        $this->at($base->copy()->addDays(4), 10, function () use (&$rid, $outletId, $svc) {
            $r = $rid ? ReturnRequest::with('items.ingredient')->find($rid) : null;
            if (! $r) {
                return;
            }

            if ($r->type === 'barang_rusak' && $r->status === 'disetujui_spv') {
                $roll = mt_rand(1, 100);
                $disposition = $roll <= 55 ? 'ganti_baru' : ($roll <= 80 ? 'kredit' : 'tolak_klaim');
                $done = $svc()->decideDamaged(
                    $r,
                    $this->spvProduksi,
                    $disposition,
                    [],
                    $disposition === 'tolak_klaim' ? 'Foto tidak menunjukkan kerusakan' : null
                );
                if ($done->replacementPo) {
                    $this->scheduleFlow($done->replacement_po_id, $outletId, now()->copy()->startOfDay(), 1, 'pass');
                }
            } elseif ($r->type === 'kelebihan_stok' && $r->status === 'diambil_pengiriman') {
                $inspection = [];
                foreach ($r->items as $item) {
                    $ing = $item->ingredient;
                    $inspection[$item->id] = [
                        'qty_layak' => mt_rand(1, 100) <= 25 ? floor($item->qty * 0.8) : (float) $item->qty,
                        'expiry_date' => $ing->track_expiry ? now()->copy()->addDays(max(7, intdiv((int) $ing->shelf_life_days, 3)))->toDateString() : null,
                    ];
                }
                $svc()->inspectSurplus($r, $this->spvProduksi, $inspection, null);
            }
        });
    }

    private function seedReturnFixtures(): void
    {
        Carbon::setTestNow($this->fixtureTimestamp(17));
        $svc = app(ReturnRequestService::class);
        $outlets = array_keys($this->outletMeta);
        $photo = $this->dummyReturnPhoto();

        $plan = [
            [$outlets[0] ?? null, 'barang_rusak', 'submit'],
            [$outlets[1] ?? null, 'barang_rusak', 'approve'],
            [$outlets[2] ?? null, 'kelebihan_stok', 'pickup'],
            [$outlets[3] ?? null, 'barang_rusak', 'submit'],
        ];

        foreach ($plan as [$outletId, $type, $stage]) {
            if (! $outletId) {
                continue;
            }
            $kasir = User::find($this->outletMeta[$outletId]['kasirs'][0]);
            $invoiceId = DB::table('delivery_invoices')
                ->where('outlet_id', $outletId)
                ->where('status', 'disetujui')
                ->orderByDesc('id')
                ->value('id');
            $items = $this->returnItems($outletId, $invoiceId, $type);
            if ($items === []) {
                continue;
            }

            $note = $type === 'barang_rusak' ? 'Kardus basah, sebagian kemasan sobek saat diterima' : 'Stok berlebih menjelang akhir pekan';
            $r = $svc->submit(
                Outlet::find($outletId),
                $kasir,
                $type,
                $type === 'barang_rusak' ? $invoiceId : null,
                $note,
                $items,
                $type === 'barang_rusak' ? [$photo] : []
            );

            if ($stage !== 'submit') {
                $svc->approve($r, $this->spvFor($outletId));
            }
            if ($stage === 'pickup') {
                $svc->markPickedUp($r->fresh());
            }
            $this->syncStock($outletId, array_column($items, 'ingredient_id'));
        }

        $suggest = app(ProductionBatchService::class)->stockSuggestions();
        if ($suggest !== []) {
            app(ProductionBatchService::class)->startStock(
                $this->spvProduksi,
                array_map(fn ($r) => ['ingredient_id' => $r['ingredient_id'], 'qty' => $r['qty']], array_slice($suggest, 0, 3))
            );
        }
    }

    private function scheduleHandovers(Carbon $day): void
    {
        if ($day->dayOfYear % 2 !== 0) {
            return;
        }

        foreach (array_keys($this->outletMeta) as $outletId) {
            $this->at($day->copy()->addDay(), 8, function () use ($outletId) {
                $shifts = Shift::where('outlet_id', $outletId)
                    ->where('status', 'ditutup')
                    ->whereDoesntHave('cashHandover')
                    ->get();
                if ($shifts->isEmpty()) {
                    return;
                }

                $service = app(CashHandoverService::class);
                $expected = (float) $shifts->sum(fn ($s) => (float) $s->kas_fisik - (float) $s->modal_awal);
                $hasTakeDiff = mt_rand(1, 100) <= 10;
                $taken = $hasTakeDiff ? max(0, $expected - 5000) : $expected;

                $h = $service->take(
                    Outlet::find($outletId),
                    $this->spvFor($outletId),
                    $shifts->pluck('id')->all(),
                    $taken,
                    $hasTakeDiff ? 'Selisih uang kecil saat serah terima di booth' : null
                );
                $hid = $h->id;

                $this->at(now()->copy()->addDay(), 10, function () use ($hid, $service) {
                    $service->markDeposited(CashHandover::find($hid));
                });
                $this->at(now()->copy()->addDays(2), 10, function () use ($hid, $service) {
                    $handover = CashHandover::find($hid);
                    $hasBankDiff = mt_rand(1, 100) <= 10;
                    $received = $hasBankDiff ? max(0, (float) $handover->total_kas_fisik - 2000) : null;
                    $service->confirmLunas(
                        $handover,
                        $this->admin,
                        $received,
                        $hasBankDiff ? 'Biaya admin transfer antarbank' : null,
                        $this->dummyExpensePhoto()
                    );
                });
            });
        }
    }

    // ------------------------------------------------------------------
    // GUDANG, LOT, PENERIMAAN, PENGGAJIAN & FEEDBACK
    // ------------------------------------------------------------------

    private function seedProductionSettingsAndWarehouse(): void
    {
        $this->call(ProductionSettingDummySeeder::class);
        Carbon::setTestNow($this->fixtureTimestamp(16));

        $pattern = ['aman', 'aman', 'menipis', 'aman', 'kosong', 'aman', 'aman', 'menipis'];
        $service = app(WarehouseStockService::class);
        $settings = ProductionSetting::with('ingredient')
            ->where('min_stock_qty', '>', 0)
            ->get()
            ->sortBy(fn ($s) => $s->ingredient->code)
            ->values();

        foreach ($settings as $i => $setting) {
            $min = (float) $setting->min_stock_qty;
            $target = match ($pattern[$i % count($pattern)]) {
                'kosong' => 0.0,
                'menipis' => round($min * 0.4),
                default => round($min * (3 + $i % 3)),
            };
            $target = max($target, app(WarehouseLotService::class)->reservedQty($setting->ingredient_id));

            try {
                $service->adjust($setting->ingredient, $target, 'stock_opname', 'Stok awal demo', $this->spvProduksi);
            } catch (\RuntimeException) {
                // stok sudah sama dengan target
            }
        }

        $today = $this->realNow->copy()->startOfDay();
        foreach (['RM-DAI-002' => 12, 'RM-SUG-003' => 24, 'RM-FLV-001' => -2] as $code => $days) {
            $ingredientId = Ingredient::where('code', $code)->value('id');
            if ($ingredientId) {
                DB::table('warehouse_stock_lots')
                    ->where('ingredient_id', $ingredientId)
                    ->where('source', 'koreksi')
                    ->where('qty_remaining', '>', 0)
                    ->update(['expiry_date' => $today->copy()->addDays($days)->toDateString()]);
            }
        }
    }

    private function seedOutletLots(): void
    {
        $lots = app(OutletLotService::class);
        $lots->rebuildAll();
        $today = $this->realNow->copy()->startOfDay();
        $outletIds = array_keys($this->outletMeta);

        foreach ([0 => [-1, 3], 1 => [5], 2 => [], 3 => [4]] as $idx => $offsets) {
            if (! isset($outletIds[$idx])) {
                continue;
            }
            $outletId = $outletIds[$idx];
            $rows = DB::table('outlet_stock_lots')
                ->where('outlet_id', $outletId)
                ->where('qty_remaining', '>', 0)
                ->whereNotNull('expiry_date')
                ->orderBy('expiry_date')
                ->limit(count($offsets))
                ->pluck('id');

            foreach ($rows as $k => $id) {
                DB::table('outlet_stock_lots')
                    ->where('id', $id)
                    ->update(['expiry_date' => $today->copy()->addDays($offsets[$k])->toDateString()]);
            }
        }
    }

    private function seedReceivingFixtures(): void
    {
        $transit = Shipment::where('status', 'dalam_perjalanan')->orderBy('id')->get();

        if ($transit->count() < 3) {
            return;
        }

        $shipments = app(ShipmentService::class);
        $shipments->markDelivered($transit[0], $this->spvPengiriman, 'Tiba di outlet', [$this->dummyReceivingPhoto()], 'spv_pengiriman');

        $withShortage = $transit[1];
        $shipments->markDelivered($withShortage, $this->spvPengiriman, 'Tiba di outlet', [$this->dummyReceivingPhoto()], 'spv_pengiriman');
        $service = app(DeliveryInvoiceService::class);
        $expected = $service->expected($withShortage);
        $items = [];
        $first = true;

        foreach ($expected as $ingredientId => $qty) {
            $short = $first && $qty >= 2;
            $items[] = [
                'ingredient_id' => $ingredientId,
                'qty_real' => $short ? max(0, min($qty - 1, round($qty * 0.9))) : $qty,
                'variance_reason' => $short ? 'rusak' : null,
            ];
            $first = false;
        }

        $outletId = $withShortage->outlet_id;
        $service->submit(
            Outlet::find($outletId),
            User::find($this->outletMeta[$outletId]['kasirs'][0]),
            'SJ-'.now()->format('Ymd').'-'.$this->outletMeta[$outletId]['code'].str_pad((string) $withShortage->id, 3, '9', STR_PAD_LEFT),
            $withShortage->id,
            $items,
            [$this->dummyReceivingPhoto()],
            'Sebagian kemasan penyok saat diterima.'
        );
    }

    private function settleOldClaims(): void
    {
        $service = app(DeliveryInvoiceService::class);

        foreach (ReceivingClaim::where('status', 'ditagihkan')->where('created_at', '<', now()->subDays(20))->get() as $claim) {
            $service->settleClaim($claim, $this->admin, 'Dipotong dari tagihan bulanan PT penanggung');
        }
    }

    private function seedPayroll(): void
    {
        $service = app(PayrollService::class);
        $months = [];
        $cursor = $this->startDate->copy()->startOfMonth();
        $lastMonth = $this->endDate->copy()->startOfMonth();

        while ($cursor->lte($lastMonth)) {
            $months[] = $cursor->copy();
            $cursor->addMonth();
        }

        foreach (Company::all() as $company) {
            foreach ($months as $monthStart) {
                $isCurrentMonth = $monthStart->isSameDay($lastMonth);
                $genAt = $isCurrentMonth
                    ? $this->realNow->copy()->subMinutes(2)
                    : $monthStart->copy()->addMonth()->setTime(9, 0);

                Carbon::setTestNow($genAt);
                $period = $service->generate($company, $monthStart->toDateString());

                // Tambah komponen bonus/potongan pada beberapa slip sebagai bahan review.
                foreach ($period->payslips->take(2) as $idx => $slip) {
                    $service->setComponents($slip, [
                        ['type' => 'tambah', 'label' => 'Tunjangan Kehadiran', 'amount' => 150000],
                        ...($idx === 1 ? [['type' => 'potong', 'label' => 'Potongan Keterlambatan', 'amount' => 50000]] : []),
                    ], $this->admin);
                }

                if (! $isCurrentMonth && $period->payslips()->count() > 0) {
                    $period = $service->finalize($period->fresh());
                    if ($monthStart->lt($lastMonth->copy()->subMonth())) {
                        $paidDate = $monthStart->copy()->endOfMonth()->toDateString();
                        $service->markPaid($period, $this->admin, $paidDate, 'Transfer payroll bulanan');
                    } elseif (mt_rand(1, 100) <= 60) {
                        $service->markPaid($period, $this->admin, $monthStart->copy()->endOfMonth()->toDateString(), 'Transfer payroll bulanan');
                    }
                }
            }
        }
    }

    private function seedFeedback(): void
    {
        $samples = [
            ['bug', 'tinggi', 'baru', 'Tombol cetak ulang struk kadang tidak merespons setelah shift baru dibuka.', '/pos'],
            ['saran', 'sedang', 'diproses', 'Tambahkan filter outlet pada halaman rekap setoran kas agar lebih cepat dicek.', '/admin/cash-handovers'],
            ['fitur', 'sedang', 'selesai', 'Mohon tambahkan pilihan login dengan kredensial bersama per outlet/perusahaan.', '/staff/login'],
            ['pertanyaan', 'rendah', 'selesai', 'Apakah kupon promo bisa dibatasi hanya untuk satu outlet tertentu saja?', '/admin/coupons'],
            ['lainnya', 'rendah', 'ditolak', 'Warna tombol konfirmasi penerimaan di POS sudah jelas, tidak perlu diubah.', '/pos'],
        ];

        $userIds = User::whereIn('username', ['admin', 'spv1', 'rangga', 'dewi', 'spvproduksi'])->pluck('id')->all();
        $total = 5 * $this->scale;

        for ($i = 0; $i < $total; $i++) {
            [$cat, $prio, $status, $msg, $url] = $samples[$i % count($samples)];
            $createdAt = $this->startDate->copy()->addDays($i % $this->totalDays)->setTime(mt_rand(9, 17), mt_rand(0, 59));

            Feedback::create([
                'user_id' => $userIds[$i % max(1, count($userIds))] ?? null,
                'category' => $cat,
                'priority' => $prio,
                'message' => $i >= count($samples) ? "{$msg} (#".($i + 1).')' : $msg,
                'page_url' => $url,
                'page_title' => 'CBMS Dev',
                'viewport' => '1440x900',
                'status' => $status,
                'admin_note' => $status !== 'baru' ? 'Ditinjau oleh tim pengembang.' : null,
                'resolved_at' => in_array($status, ['selesai', 'ditolak'], true) ? $createdAt->copy()->addHours(4) : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            $this->stats['feedback']++;
        }
    }

    private function fixtureTimestamp(int $targetHour): Carbon
    {
        $candidate = $this->endDate->copy()->setTime($targetHour, 0, 0);

        return $candidate->gt($this->realNow)
            ? $this->realNow->copy()->subMinutes(5)
            : $candidate;
    }

    private function report(): void
    {
        $this->command?->info(sprintf(
            'Selesai (scale=%d, %d hari, %d outlet). Order: %d, pembatalan: %d, PO otomatis: %d, kupon: %d, pengeluaran: %d, feedback: %d',
            $this->scale,
            $this->totalDays,
            count($this->outletMeta),
            $this->stats['orders'],
            $this->stats['cancel'],
            $this->stats['po'],
            $this->stats['coupons'],
            $this->stats['expenses'],
            $this->stats['feedback'],
        ));
    }
}
