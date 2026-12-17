<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\ReturnRequest;
use App\Models\Shift;
use App\Models\User;
use App\Services\Kas\CashHandoverService;
use App\Services\Pos\DeliveryInvoiceService;
use App\Models\ProductionSetting;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\WarehouseStockService;
use App\Services\Scm\ProductionBatchService;
use App\Services\Scm\PurchaseOrderService;
use App\Services\Scm\ReturnRequestService;
use App\Services\Scm\ShipmentService;
use App\Services\Sdm\PayrollService;
use App\Services\Stk\AutoOrderGenerator;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Data dummy 60 hari (2026-08-03 s/d 2026-10-01) untuk 3 outlet — masa review.
 *
 * Dua lapis:
 *  1. Volume riwayat (order, order_items, payments, stock_movements, absensi)
 *     di-insert langsung — murni untuk mengisi grafik/dashboard.
 *  2. Semua alur bisnis yang punya Service (auto-order PO, approval SPV,
 *     produksi, packing, QC, pengiriman, invoice, retur, setoran kas, gaji)
 *     dijalankan lewat Service ASLI dengan Carbon::setTestNow() ke tanggal
 *     historis, jadi logika bisnisnya benar-benar teruji, bukan sekadar
 *     data terisi.
 *
 * Penanda: user dummy berusername `dm.*`. Tidak ada tombol "hapus dummy" —
 * titik pulih = mysqldump di _backups/ yang dibuat sebelum seeder dijalankan.
 *
 * Jalankan: php artisan db:seed --class=DummyDataSeeder
 */
class DummyDataSeeder extends Seeder
{
    private const START = '2026-08-03';
    private const END = '2026-10-01';

    /** @var array<int, array{at: Carbon, fn: \Closure}> */
    private array $events = [];
    private array $scheduledPos = [];
    private array $stock = [];          // [outlet][ing] => qty
    private array $recipes = [];        // [product][ing] => qty
    private array $products = [];       // id => [price, weight, name]
    private array $outletMeta = [];     // id => [code, mult, kasirs[], idx]
    private array $expected = [];       // [outlet][ing] => qty/hari
    private array $rain = [];           // [outlet] => bool (hari sebelumnya)
    private array $stats = ['orders' => 0, 'cancel' => 0, 'po' => 0];
    private int $rejectedPos = 0;
    private bool $rebuild = false;
    private int $qcFailSeq = 0;

    /** @var array<int, User> SPV Regional per wilayah (1 = spv1, 2 = tes.spv) */
    private array $regionSpv = [];
    private User $admin;
    private User $spvProduksi;
    private User $spvPacking;
    private User $spvPengiriman;

    /** Dipakai `php artisan dummy:rebuild`: lewati guard "sudah di-seed" & pembuatan outlet/akun. */
    public function rebuild(): static
    {
        $this->rebuild = true;

        return $this;
    }

    public function run(): void
    {
        $guardName = config('demo_outlets.outlets')[1]['name'];

        if (! $this->rebuild && Outlet::where('name', $guardName)->exists()) {
            $this->command?->error('Data dummy sudah pernah di-seed (outlet "'.$guardName.'" sudah ada). Dibatalkan.');

            return;
        }

        mt_srand(20260802);

        try {
            $this->command?->info('1/7 Master data (outlet, bahan, produk, resep, staf)...');
            $this->seedMaster();
            $this->command?->info('2/7 Simulasi 60 hari (penjualan, stok, SCM, kas)...');
            $this->simulate();
            $this->command?->info('2b/7 Target produksi & stok gudang dummy...');
            $this->seedProductionSettingsAndWarehouse();
            $this->seedReturnFixtures();
            $this->seedReceivingFixtures();
            $this->settleOldClaims();
            $this->seedOutletLots();
            $this->command?->info('3/7 Penggajian...');
            $this->seedPayroll();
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
        $penjualan = Company::where('code', 'PENJUALAN')->first();

        $this->admin = User::where('username', 'admin')->first();
        $this->spvProduksi = User::where('username', 'spvproduksi')->first();
        $this->spvPacking = User::where('username', 'spvpacking')->first();
        $this->spvPengiriman = User::where('username', 'spvpengiriman')->first();

        // 6 outlet demo dalam 2 wilayah (lihat config/demo_outlets.php): ganti nama outlet lama, buat yang baru, akun & peran.
        if (! User::where('username', 'tes.spv')->exists()) {
            \Illuminate\Support\Facades\Artisan::call('review:test-accounts');   // SPV Wilayah 2 + akun uji (peran diatur DemoOutlets)
        }

        $outlets = \App\Support\DemoOutlets::ensure()->all();
        $cfg = config('demo_outlets.outlets');

        foreach (config('demo_outlets.regions') as $region => $rc) {
            $this->regionSpv[$region] = User::where('username', $rc['spv'])->firstOrFail();
        }

        $kasirNames = [1 => ['Siti Aminah', 'Budi Santoso', 'Rina Wijaya'], 2 => ['Agus Prasetyo', 'Lestari Dewi', 'Hendra Kurniawan']];

        foreach ($outlets as $i => $outlet) {
            $kasirs = match (true) {
                $i === 0 => User::whereIn('username', ['rangga', 'dewi', 'yusuf'])->pluck('id')->all(),
                $i <= 2 => User::where('username', 'like', 'dm.kasir'.$i.'%')->orderBy('username')->pluck('id')->all(),
                default => User::where('username', 'like', 'w2.kasir'.($i + 1).'%')->orderBy('username')->pluck('id')->all(),
            };

            if (! $this->rebuild && in_array($i, [1, 2], true) && $kasirs === []) {
                foreach ($kasirNames[$i] as $n => $name) {
                    $u = User::create(['name' => $name, 'username' => 'dm.kasir'.$i.($n + 1), 'password' => 'Demo@2026']);
                    DB::table('user_outlet_roles')->insert([
                        'user_id' => $u->id, 'outlet_id' => $outlet->id, 'role' => 'kasir', 'is_active' => 1,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $kasirs[] = $u->id;
                    $this->makeEmployee($u, $penjualan->id, 'paruh_waktu', 1800000 + 100000 * $n);
                }
            }

            $days = $cfg[$i]['days'];
            $start = $days ? Carbon::parse(self::END)->subDays($days - 1)->toDateString() : self::START;
            $this->outletMeta[$outlet->id] = [
                'code' => $cfg[$i]['code'], 'mult' => $cfg[$i]['mult'], 'kasirs' => $kasirs, 'idx' => $i,
                'region' => $cfg[$i]['region'], 'start' => $start,
            ];
        }

        if (! $this->rebuild) {
            // Staf per PT (non-kasir)
            $staff = [
                'HOLDING' => [['Maya Kusuma', 'P', 5200000], ['Dimas Pratama', 'L', 5200000]],
                'PRODUKSI' => [['Joko Susilo', 'L', 3800000], ['Sri Handayani', 'P', 3800000], ['Eko Saputra', 'L', 3600000], ['Wati Lestari', 'P', 3600000], ['Anto Wibowo', 'L', 3500000]],
                'PACKING' => [['Nur Hidayah', 'P', 3500000], ['Rudi Hartono', 'L', 3500000], ['Fitri Ani', 'P', 3400000]],
                'PENGIRIMAN' => [['Slamet Riyadi', 'L', 3700000], ['Bambang Irawan', 'L', 3700000], ['Taufik Hidayat', 'L', 3600000], ['Yoga Pratama', 'L', 3600000]],
            ];
            $n = 0;
            foreach ($staff as $code => $people) {
                $company = Company::where('code', $code)->first();
                foreach ($people as [$name, $jk, $salary]) {
                    $u = User::create(['name' => $name, 'username' => 'dm.staf'.(++$n), 'password' => 'Demo@2026']);
                    $this->makeEmployee($u, $company->id, 'tetap', $salary, $jk);
                }
            }

            // Karyawan untuk user yang sudah ada
            $existing = [
                'rangga' => ['PENJUALAN', 'paruh_waktu', 1800000, 'L'], 'dewi' => ['PENJUALAN', 'paruh_waktu', 1900000, 'P'],
                'yusuf' => ['PENJUALAN', 'paruh_waktu', 1800000, 'L'], 'spv1' => ['PENJUALAN', 'tetap', 6500000, 'L'],
                'admin' => ['HOLDING', 'tetap', 6000000, 'P'], 'spvproduksi' => ['PRODUKSI', 'tetap', 6200000, 'L'],
                'spvpacking' => ['PACKING', 'tetap', 6000000, 'P'], 'spvpengiriman' => ['PENGIRIMAN', 'tetap', 6000000, 'L'],
                'manajerholding' => ['HOLDING', 'tetap', 9000000, 'L'], 'owner' => ['HOLDING', 'tetap', 15000000, 'L'],
            ];
            foreach ($existing as $username => [$code, $type, $salary, $jk]) {
                $u = User::where('username', $username)->first();
                if ($u && ! DB::table('employees')->where('user_id', $u->id)->exists()) {
                    $this->makeEmployee($u, Company::where('code', $code)->value('id'), $type, $salary, $jk);
                }
            }
        }

        // Master item bisnis kopi, produk tambahan & resep (idempoten)
        $this->call(RecipeDummySeeder::class);

        // Cache resep & bobot popularitas
        $weights = ['Kopi Susu Gula Aren' => 30, 'Kopi Susu Original' => 14, 'Kopi Hitam' => 8, 'Cappuccino' => 10, 'Americano' => 7,
            'Teh Manis' => 7, 'Teh Tarik' => 5, 'Coklat Susu' => 6, 'Matcha Latte' => 5];
        foreach (DB::table('products')->get() as $p) {
            $this->products[$p->id] = ['price' => (float) $p->price, 'weight' => $weights[$p->name] ?? 4, 'name' => $p->name];
        }
        foreach (DB::table('product_ingredients')->get() as $r) {
            $this->recipes[$r->product_id][$r->ingredient_id] = (float) $r->qty_per_unit;
        }

        // Ekspektasi konsumsi per hari, threshold, & stok awal
        $totalW = array_sum(array_column($this->products, 'weight'));
        $perProduct = []; // unit terjual per order-rata2 per produk
        foreach ($this->products as $id => $p) {
            $perProduct[$id] = ($p['weight'] / $totalW) * 1.7 * 1.25; // item/order × qty/item
        }
        $ingredientIds = Ingredient::pluck('id')->all();
        foreach ($outlets as $outlet) {
            $avgOrders = 52 * $this->outletMeta[$outlet->id]['mult'];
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
                DB::table('stock_thresholds')->insert([
                    'outlet_id' => $outlet->id, 'ingredient_id' => $iid,
                    'min_qty' => ceil($perDay * 9), 'par_qty' => ceil($perDay * 18),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $init = ceil($perDay * 16);
                $this->stock[$outlet->id][$iid] = $init;
                $this->persistStock($outlet->id, $iid);
                DB::table('stock_movements')->insert([
                    'outlet_id' => $outlet->id, 'ingredient_id' => $iid, 'type' => 'masuk_manual', 'qty' => $init,
                    'ref_type' => 'dummy_seed', 'ref_id' => 0, 'created_at' => Carbon::parse($this->outletMeta[$outlet->id]['start'])->subDay()->setTime(7, 0)->toDateTimeString(),
                ]);
            }
        }
    }

    /** SPV Regional yang membawahi outlet ini (per wilayah). */
    private function spvFor(int $outletId): User
    {
        return $this->regionSpv[$this->outletMeta[$outletId]['region']];
    }

    private function makeEmployee(User $u, int $companyId, string $type, float $salary, ?string $jk = null): void
    {
        DB::table('employees')->insert([
            'user_id' => $u->id, 'company_id' => $companyId, 'jenis_kelamin' => $jk ?? (mt_rand(0, 1) ? 'L' : 'P'),
            'no_hp' => '08'.mt_rand(11, 99).mt_rand(1000000, 9999999), 'email' => null,
            'employment_type' => $type, 'base_salary' => $salary,
            'joined_at' => Carbon::parse('2026-01-05')->subDays(mt_rand(0, 400))->toDateString(),
            'status' => 'aktif', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function persistStock(int $outletId, int $ingId): void
    {
        DB::table('ingredient_stocks')->updateOrInsert(
            ['outlet_id' => $outletId, 'ingredient_id' => $ingId],
            ['current_stock' => round($this->stock[$outletId][$ingId], 4)]
        );
    }

    // ------------------------------------------------------------------
    // SIMULASI HARIAN
    // ------------------------------------------------------------------

    private function simulate(): void
    {
        $totalDays = 60;
        $i = 0;
        foreach (CarbonPeriod::create(self::START, self::END) as $day) {
            $i++;
            $day = Carbon::instance($day)->startOfDay();
            $this->runEventsFor($day);

            DB::transaction(function () use ($day, $i, $totalDays) {
                foreach (array_keys($this->outletMeta) as $outletId) {
                    if ($day->toDateString() < $this->outletMeta[$outletId]['start']) {
                        continue;   // outlet Wilayah 2: riwayat ringkas (hari-hari terakhir saja)
                    }

                    $this->simulateOutletDay($outletId, $day, $i / $totalDays);
                }
                $this->simulateStaffAttendance($day);
            });

            Carbon::setTestNow($day->copy()->setTime(21, 30));
            (new AutoOrderGenerator())->run();
            $this->scheduleNewPos($day);
            $this->scheduleHandovers($day);
            if ($i % 9 === 4) {
                $this->scheduleStockBatch($day);
            }

            if ($i % 10 === 0) {
                $this->command?->line("   hari ke-$i/$totalDays selesai ({$day->toDateString()})");
            }
        }
    }

    private function simulateOutletDay(int $outletId, Carbon $day, float $progress): void
    {
        $meta = &$this->outletMeta[$outletId];
        $isWeekend = $day->isWeekend();
        $kasirId = $meta['kasirs'][($day->dayOfYear + $meta['idx']) % count($meta['kasirs'])];

        // Cuaca (Markov sederhana)
        $wasRain = $this->rain[$outletId] ?? false;
        $rain = mt_rand(1, 100) <= ($wasRain ? 45 : 18);
        $this->rain[$outletId] = $rain;
        if ($rain) {
            $start = $day->copy()->setTime(mt_rand(11, 15), mt_rand(0, 59));
            DB::table('weather_logs')->insert([
                ['outlet_id' => $outletId, 'status' => 'hujan', 'changed_by' => $kasirId, 'changed_at' => $start],
                ['outlet_id' => $outletId, 'status' => 'normal', 'changed_by' => $kasirId, 'changed_at' => $start->copy()->addHours(mt_rand(2, 4))],
            ]);
        }

        // Jumlah order
        $base = 45 * $meta['mult'] * (1 + 0.15 * $progress) * ($isWeekend ? 1.4 : 1) * ($rain ? 0.8 : 1);
        $n = max(15, (int) round($base * (0.88 + mt_rand(0, 24) / 100)));

        // Shift
        $modal = [300000, 400000, 500000][mt_rand(0, 2)];
        $opened = $day->copy()->setTime(7, mt_rand(45, 59), mt_rand(0, 59));
        $shiftId = DB::table('shifts')->insertGetId([
            'outlet_id' => $outletId, 'kasir_id' => $kasirId, 'modal_awal' => $modal, 'opened_at' => $opened,
            'status' => 'berjalan', 'created_at' => $opened, 'updated_at' => $opened,
        ]);
        DB::table('shift_checklists')->insert(array_map(fn ($k) => ['shift_id' => $shiftId, 'item_key' => $k, 'checked_at' => $opened], ['meja', 'tv', 'mesin', 'alat']));
        DB::table('attendance_logs')->insert(['user_id' => $kasirId, 'outlet_id' => $outletId, 'company_id' => null,
            'verified_at' => $opened->copy()->subMinutes(mt_rand(5, 15)), 'method' => 'face_recognition']);

        // Waktu order (terurut), campuran jam sibuk
        $times = [];
        for ($k = 0; $k < $n; $k++) {
            $r = mt_rand(1, 100);
            $hour = $r <= 25 ? mt_rand(8, 10) : ($r <= 50 ? mt_rand(12, 14) : ($r <= 80 ? mt_rand(16, 19) : mt_rand(8, 20)));
            $times[] = $day->copy()->setTime($hour, mt_rand(0, 59), mt_rand(0, 59));
        }
        usort($times, fn ($a, $b) => $a <=> $b);

        // Antrian lanjutan (ada order uji lama di 2026-09-13 outlet 1)
        $queue = DB::table('orders')->where('outlet_id', $outletId)->whereDate('created_at', $day)->count();
        $tunaiTotal = 0;
        $itemsRows = $payRows = $moveRows = $cancelRows = [];
        $consumed = [];
        $cancelledIds = [];

        foreach ($times as $t) {
            $queue++;
            [$lines, $total] = $this->randomCart();
            $status = 'diambil';
            $cancelStatus = null;
            $roll = mt_rand(1, 1000);
            if ($roll <= 15) {
                $status = 'dibatalkan';
                $cancelStatus = 'disetujui';
            } elseif ($roll <= 20) {
                $cancelStatus = 'ditolak';
            }

            $invoiceNo = $outletId === 1
                ? 'INV-'.$day->format('Ymd').'-'.str_pad($queue, 4, '0', STR_PAD_LEFT)
                : 'INV-'.$day->format('Ymd').'-'.$meta['code'].str_pad($queue, 4, '0', STR_PAD_LEFT);

            $orderId = DB::table('orders')->insertGetId([
                'outlet_id' => $outletId, 'shift_id' => $shiftId, 'kasir_id' => $kasirId, 'invoice_no' => $invoiceNo,
                'queue_no' => $queue, 'total' => $total, 'payment_method' => 'tunai', 'status' => $status, 'created_at' => $t,
            ]);
            foreach ($lines as [$pid, $qty]) {
                $itemsRows[] = ['order_id' => $orderId, 'product_id' => $pid, 'qty' => $qty, 'price' => $this->products[$pid]['price']];
                foreach ($this->recipes[$pid] ?? [] as $iid => $per) {
                    $consumed[$orderId][$iid] = ($consumed[$orderId][$iid] ?? 0) + $per * $qty;
                }
            }
            $paid = (int) (ceil($total / 5000) * 5000);
            if (mt_rand(1, 100) <= 25) {
                $paid = (int) (ceil($total / 50000) * 50000);
            }
            $payRows[] = ['order_id' => $orderId, 'method' => 'tunai', 'amount' => $total, 'tunai_dibayar' => $paid,
                'kembalian' => $paid - $total, 'status' => 'berhasil', 'paid_at' => $t];

            if ($status !== 'dibatalkan') {
                $tunaiTotal += $total;
            }
            if ($cancelStatus) {
                $cancelRows[] = ['order_id' => $orderId, 'requested_by' => $kasirId, 'status' => $cancelStatus,
                    'approved_by' => $this->spvFor($outletId)->id, 'requested_at' => $t->copy()->addMinutes(3),
                    'resolved_at' => $t->copy()->addMinutes(mt_rand(8, 25))];
                $this->stats['cancel']++;
            }
            $this->stats['orders']++;

            foreach ($consumed[$orderId] ?? [] as $iid => $qty) {
                $this->stock[$outletId][$iid] -= $qty;
                $moveRows[] = ['outlet_id' => $outletId, 'ingredient_id' => $iid, 'type' => 'keluar_penjualan', 'qty' => -$qty,
                    'ref_type' => 'orders', 'ref_id' => $orderId, 'created_at' => $t];
            }
        }
        foreach (array_chunk($itemsRows, 500) as $c) DB::table('order_items')->insert($c);
        foreach (array_chunk($payRows, 500) as $c) DB::table('payments')->insert($c);
        foreach (array_chunk($moveRows, 500) as $c) DB::table('stock_movements')->insert($c);
        if ($cancelRows) DB::table('cancellation_requests')->insert($cancelRows);

        // Pengeluaran
        // [keterangan, kategori] — batas konsep kas: ≤Rp100rb/transaksi, ≤Rp300rb/shift.
        $expenseNotes = [['Beli es batu', 'es_batu'], ['Galon air minum', 'lainnya'], ['Plastik & sedotan', 'kemasan'],
            ['Tisu & sabun', 'kebersihan'], ['Gas LPG', 'gas'], ['Parkir/ongkir bahan', 'transport']];
        $expenseTotal = 0;
        for ($e = mt_rand(0, 2); $e > 0; $e--) {
            [$noteText, $cat] = $expenseNotes[mt_rand(0, 5)];
            $nominal = mt_rand(3, 20) * 5000;
            $expenseTotal += $nominal;
            DB::table('expenses')->insert(['outlet_id' => $outletId, 'shift_id' => $shiftId, 'category' => $cat,
                'nominal' => $nominal, 'note' => $noteText, 'photo_path' => 'expenses/dummy-nota.jpg',
                'created_by' => $kasirId, 'created_at' => $day->copy()->setTime(mt_rand(9, 18), mt_rand(0, 59))]);
        }

        // Closing stock (rata-rata kecil selisih; 30% hari ada sedikit kerugian)
        $closeAt = $day->copy()->setTime(20, 55);
        $closingId = DB::table('closing_stocks')->insertGetId(['outlet_id' => $outletId, 'shift_id' => $shiftId,
            'tanggal' => $day->toDateString(), 'has_kerugian' => 0, 'created_at' => $closeAt]);
        $kerugian = false;
        $shortage = mt_rand(1, 100) <= 30;
        $itemRows = [];
        foreach ($this->stock[$outletId] as $iid => $sistem) {
            $sistem = max(0, $sistem);
            $real = $sistem;
            if ($shortage && mt_rand(1, 100) <= 40) {
                $real = round($sistem * (1 - mt_rand(1, 4) / 100));
            } elseif (mt_rand(1, 100) <= 5) {
                $real = round($sistem * (1 + mt_rand(1, 2) / 100));
            }
            $sel = round($real - $sistem, 4);
            if ($sel < 0) $kerugian = true;
            $itemRows[] = ['closing_stock_id' => $closingId, 'ingredient_id' => $iid, 'stok_sistem' => $sistem, 'stok_real' => $real, 'selisih' => $sel];
            if ($sel != 0) {
                DB::table('stock_movements')->insert(['outlet_id' => $outletId, 'ingredient_id' => $iid, 'type' => 'penyesuaian_closing',
                    'qty' => $sel, 'ref_type' => 'closing_stocks', 'ref_id' => $closingId, 'created_at' => $closeAt]);
            }
            $this->stock[$outletId][$iid] = $real;
            $this->persistStock($outletId, $iid);
        }
        DB::table('closing_stock_items')->insert($itemRows);
        DB::table('closing_stocks')->where('id', $closingId)->update(['has_kerugian' => $kerugian ? 1 : 0]);

        // Tutup shift
        $kasSistem = $modal + $tunaiTotal - $expenseTotal; // konsep kas: pengeluaran dari laci
        $selisih = mt_rand(1, 100) <= 82 ? 0 : (mt_rand(0, 1) ? -1 : 1) * mt_rand(1, 10) * 1000;
        DB::table('shifts')->where('id', $shiftId)->update([
            'kas_fisik' => $kasSistem + $selisih, 'selisih' => $selisih, 'closed_at' => $day->copy()->setTime(21, mt_rand(0, 15)),
            'status' => 'ditutup', 'updated_at' => $day->copy()->setTime(21, 10),
        ]);
    }

    /** @return array{0: array<int, array{0:int,1:int}>, 1: float} */
    private function randomCart(): array
    {
        $r = mt_rand(1, 100);
        $lines = $r <= 55 ? 1 : ($r <= 85 ? 2 : 3);
        $ids = array_keys($this->products);
        $weights = array_column($this->products, 'weight');
        $cart = [];
        $total = 0;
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

    private function weightedPick(array $ids, array $weights): int
    {
        $r = mt_rand(1, array_sum($weights));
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
        $employees = DB::table('employees')->join('companies', 'companies.id', '=', 'employees.company_id')
            ->where('companies.code', '!=', 'PENJUALAN')->get(['employees.user_id', 'employees.company_id']);
        foreach ($employees as $e) {
            if (mt_rand(1, 100) <= 93) {
                $rows[] = ['user_id' => $e->user_id, 'outlet_id' => null, 'company_id' => $e->company_id,
                    'verified_at' => $day->copy()->setTime(7, mt_rand(30, 59), mt_rand(0, 59)), 'method' => 'face_recognition'];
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

    private function runEventsFor(Carbon $day): void
    {
        $due = array_filter($this->events, fn ($e) => $e['at']->isSameDay($day));
        usort($due, fn ($a, $b) => $a['at'] <=> $b['at']);
        foreach ($due as $e) {
            Carbon::setTestNow($e['at']);
            ($e['fn'])();
        }
        $this->events = array_values(array_filter($this->events, fn ($e) => ! $e['at']->isSameDay($day) && $e['at'] > $day));
    }

    private function scheduleNewPos(Carbon $day): void
    {
        $pos = PurchaseOrder::where('status', 'menunggu_approval_spv')->whereNotIn('id', $this->scheduledPos)->get();
        foreach ($pos as $po) {
            $this->scheduledPos[] = $po->id;
            $this->stats['po']++;
            $outletId = $po->outlet_id;
            $poId = $po->id;
            $reject = $this->rejectedPos === 0 && $this->stats['po'] === 3;
            $qcFail = $day->gte(Carbon::parse('2026-09-18')) && $this->outletMeta[$outletId]['idx'] === 2;
            $d = $day->copy();

            if ($reject) {
                $this->rejectedPos++;
                $this->at($d->copy()->addDay(), 10, fn () => app(PurchaseOrderService::class)->reject(PurchaseOrder::find($poId), $this->spvFor($outletId), 'Stok outlet masih cukup, order belum diperlukan'));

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
                app(PurchaseOrderService::class)->approve($po, $rev, $this->spvFor($outletId), $rev ? 'Disesuaikan dengan stok gudang' : null);
            });
            // Pola QC gagal Diponegoro (sejak 18 Sep): #1 kemas ulang, #2 dimusnahkan + produksi ulang,
            // #3 kemas ulang, #4 dibiarkan menunggu keputusan (untuk review), berikutnya kemas ulang.
            $mode = 'pass';
            if ($qcFail) {
                $this->qcFailSeq++;
                $mode = [1 => 'repack', 2 => 'destroy', 3 => 'repack', 4 => 'stuck'][$this->qcFailSeq] ?? 'repack';
            }
            // PO ke-4: batch dibatalkan (mesin bermasalah) lalu dimulai ulang.
            $this->scheduleFlow($poId, $outletId, $d, 2, $mode, $this->stats['po'] === 4);
        }
    }

    private const QC_REASONS = ['kemasan_rusak' => 'Segel kemasan bocor pada sebagian item', 'label_salah' => 'Tanggal produksi pada label salah cetak',
        'jumlah_tidak_sesuai' => 'Isi kemasan kurang dari yang tertera', 'produk_cacat' => 'Sebagian produk menggumpal'];

    /**
     * Rantai produksi → packing → QC → (kemas ulang/musnahkan) → kirim → invoice, mulai
     * hari ke-$o setelah PO dibuat. $mode: pass | repack | destroy | stuck.
     */
    private function scheduleFlow(int $poId, int $outletId, Carbon $d, int $o, string $mode, bool $cancelFirst = false): void
    {
        $prod = fn () => app(ProductionBatchService::class);
        $pack = fn () => app(PackingOrderService::class);

        if ($cancelFirst) {
            $this->at($d->copy()->addDays($o), 8, fn () => $prod()->start(PurchaseOrder::find($poId), $this->spvProduksi));
            $this->at($d->copy()->addDays($o), 11, fn () => $prod()->cancel(PurchaseOrder::find($poId)->productionBatch, $this->spvProduksi, 'kendala_alat', 'Mesin pengaduk bermasalah, menunggu teknisi'));
            $o++;
        }

        $this->at($d->copy()->addDays($o), 8, function () use ($poId, $prod) {
            $po = PurchaseOrder::with('items.ingredient')->find($poId);
            // Sesekali PO dipenuhi langsung dari stok gudang bila stok layak kemas cukup.
            if (mt_rand(1, 100) <= 12 && \App\Filament\Resources\ProductionOrders\Tables\ProductionOrdersTable::stockEnough($po)) {
                $prod()->fulfillFromStock($po, $this->spvProduksi);
            } else {
                $prod()->start($po, $this->spvProduksi);
            }
        });
        $this->at($d->copy()->addDays($o + 1), 15, function () use ($poId, $outletId, $prod) {
            $po = PurchaseOrder::with('items')->find($poId);
            $batch = $po->productionBatch;
            if ($batch->kind === 'dari_stok') {
                return;   // sudah selesai saat dipenuhi dari stok
            }
            $short = mt_rand(1, 100) <= 6;   // sesekali hasil di bawah rencana
            $prod()->finish($batch, $po->items->map(fn ($i) => [
                'ingredient_id' => $i->ingredient_id,
                'qty_dihasilkan' => round((float) ($i->qty_disetujui ?? $i->qty_diminta) * ($short ? 0.97 : 1)),
            ])->all(), $short ? 'kendala_alat' : null, true, $short ? 'Mesin pengaduk melambat' : null);

            // Kekurangan produksi melahirkan PO susulan — ikut diproduksi sampai diterima outlet.
            $backorder = PurchaseOrder::where('parent_po_id', $poId)->whereDoesntHave('productionBatch')->latest('id')->first();
            if ($backorder && ! in_array($backorder->id, $this->scheduledPos, true)) {
                $this->scheduledPos[] = $backorder->id;
                $this->scheduleFlow($backorder->id, $outletId, now()->copy()->startOfDay(), 1, 'pass');
            }
        });
        $this->at($d->copy()->addDays($o + 1), 16, fn () => $pack()->start(PurchaseOrder::find($poId)->productionBatch, $this->spvPacking));
        $this->at($d->copy()->addDays($o + 2), 9, function () use ($poId, $pack) {
            $batch = PurchaseOrder::find($poId)->productionBatch->load('items');
            $pack()->pack($batch->packingOrder, $batch->items->map(fn ($i) => [
                'ingredient_id' => $i->ingredient_id, 'qty_dikemas' => (float) $i->qty_dihasilkan,
            ])->all(), $this->spvPacking);
        });

        if ($mode === 'pass') {
            $this->at($d->copy()->addDays($o + 2), 11, fn () => $pack()->qc(PurchaseOrder::find($poId)->productionBatch->packingOrder, $this->spvPacking, true, 'Kemasan & jumlah sesuai', null, [$this->dummyQcPhoto()], \App\Support\QcChecklist::allChecked()));
            $this->scheduleShipping($poId, $outletId, $d, $o + 2, 14);

            return;
        }

        $reasonKey = array_keys(self::QC_REASONS)[$this->qcFailSeq % 4];
        $this->at($d->copy()->addDays($o + 2), 11, fn () => $pack()->qc(PurchaseOrder::find($poId)->productionBatch->packingOrder, $this->spvPacking, false, self::QC_REASONS[$reasonKey], $reasonKey, [$this->dummyQcPhoto()]));

        if ($mode === 'repack') {
            $this->at($d->copy()->addDays($o + 3), 9, fn () => $pack()->repack(PurchaseOrder::find($poId)->productionBatch->packingOrder, $this->spvPacking, 'Kemasan diganti dan segel dicek ulang'));
            $this->at($d->copy()->addDays($o + 3), 13, fn () => $pack()->qc(PurchaseOrder::find($poId)->productionBatch->packingOrder, $this->spvPacking, true, 'Lolos setelah dikemas ulang', null, [$this->dummyQcPhoto()], \App\Support\QcChecklist::allChecked()));
            $this->scheduleShipping($poId, $outletId, $d, $o + 3, 15);
        } elseif ($mode === 'destroy') {
            $this->at($d->copy()->addDays($o + 3), 9, fn () => $pack()->destroy(PurchaseOrder::find($poId)->productionBatch->packingOrder, $this->spvPacking, 'Dimusnahkan, produksi ulang dijadwalkan'));
            $this->scheduleFlow($poId, $outletId, $d, $o + 4, 'pass');
        }
        // 'stuck': dibiarkan QC gagal menunggu keputusan SPV Packing.
    }

    private int $stockBatchSeq = 0;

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
                app(ProductionBatchService::class)->finish(ProductionBatch::find($batchId), array_map(
                    fn ($p) => ['ingredient_id' => $p['ingredient_id'], 'qty_dihasilkan' => $p['qty']], $plan
                ));
            }
        });
    }

    private function scheduleShipping(int $poId, int $outletId, Carbon $d, int $base, int $dispatchHour): void
    {
        $vendors = ['JNE Trucking', 'SiCepat Cargo', 'Kurir Internal', 'Lalamove'];
        $vendor = $vendors[mt_rand(0, 3)];
        $this->at($d->copy()->addDays($base), $dispatchHour, fn () => app(ShipmentService::class)->dispatch(
            PurchaseOrder::find($poId)->productionBatch->packingOrder, $this->spvPengiriman, $vendor
        ));
        $this->at($d->copy()->addDays($base + 1), 11, fn () => app(ShipmentService::class)->markDelivered(
            PurchaseOrder::find($poId)->productionBatch->packingOrder->shipment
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

            $invoice = app(DeliveryInvoiceService::class)->submit(
                $outlet, $kasir,
                'SJ-'.now()->format('Ymd').'-'.$this->outletMeta[$outletId]['code'].str_pad($po->id, 3, '0', STR_PAD_LEFT),
                $shipment->id, $items,
                collect($items)->contains(fn ($i) => $i['variance_reason']) ? [$this->dummyReceivingPhoto()] : [],
                collect($items)->contains(fn ($i) => $i['variance_reason']) ? 'Dihitung ulang di outlet, selisih sudah dicek.' : null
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
            // Tanpa selisih sudah sah otomatis; Pusat hanya meninjau pengecualian (selisih) dan menetapkan penanggung.
            if ($inv->status === 'menunggu_approval') {
                app(DeliveryInvoiceService::class)->approve($inv->load('items'), $this->admin,
                    $inv->hasShortage() ? ['packing', 'pengiriman', 'pengiriman', 'outlet'][mt_rand(0, 3)] : null,
                    $inv->hasShortage() ? 'Selisih dicatat sebagai susut pengiriman.' : null);
            }
            // sinkronkan stok memori dengan DB (invoice menambah stok outlet)
            foreach ($inv->items as $it) {
                $this->stock[$inv->outlet_id][$it->ingredient_id] = (float) DB::table('ingredient_stocks')
                    ->where('outlet_id', $inv->outlet_id)->where('ingredient_id', $it->ingredient_id)->value('current_stock');
            }
        });
    }

    private const RETURN_REASONS = ['rusak', 'kemasan_bocor', 'kedaluwarsa', 'tidak_sesuai'];

    /** Foto bukti dummy (PNG kecil) di disk public, dibuat sekali. */
    private function dummyReturnPhoto(): string
    {
        $path = 'returns/dummy-foto-retur.png';
        $disk = \Illuminate\Support\Facades\Storage::disk('public');

        if (! $disk->exists($path)) {
            $img = imagecreatetruecolor(320, 240);
            imagefill($img, 0, 0, imagecolorallocate($img, 226, 232, 240));
            imagefilledrectangle($img, 60, 70, 260, 190, imagecolorallocate($img, 148, 163, 184));
            imagestring($img, 5, 92, 20, 'FOTO BUKTI (DUMMY)', imagecolorallocate($img, 51, 65, 85));
            ob_start();
            imagepng($img);
            $disk->put($path, ob_get_clean());
        }

        return $path;
    }

    /** Foto bukti QC dummy (PNG kecil) di disk public, dibuat sekali. */
    private function dummyQcPhoto(): string
    {
        $path = 'qc/dummy-foto-qc.png';
        $disk = \Illuminate\Support\Facades\Storage::disk('public');

        if (! $disk->exists($path)) {
            $img = imagecreatetruecolor(320, 240);
            imagefill($img, 0, 0, imagecolorallocate($img, 220, 252, 231));
            imagefilledrectangle($img, 60, 70, 260, 190, imagecolorallocate($img, 34, 197, 94));
            imagestring($img, 5, 90, 20, 'FOTO QC (DUMMY)', imagecolorallocate($img, 20, 83, 45));
            ob_start();
            imagepng($img);
            $disk->put($path, ob_get_clean());
        }

        return $path;
    }

    /** Foto bukti selisih penerimaan dummy (PNG kecil) di disk public, dibuat sekali. */
    private function dummyReceivingPhoto(): string
    {
        $path = 'receiving/dummy-foto-selisih.png';
        $disk = \Illuminate\Support\Facades\Storage::disk('public');

        if (! $disk->exists($path)) {
            $img = imagecreatetruecolor(320, 240);
            imagefill($img, 0, 0, imagecolorallocate($img, 254, 243, 199));
            imagefilledrectangle($img, 60, 70, 260, 190, imagecolorallocate($img, 217, 119, 6));
            imagestring($img, 5, 70, 20, 'FOTO SELISIH (DUMMY)', imagecolorallocate($img, 120, 53, 15));
            ob_start();
            imagepng($img);
            $disk->put($path, ob_get_clean());
        }

        return $path;
    }

    /** Samakan stok memori simulasi dengan DB setelah retur mengubah stok outlet. */
    private function syncStock(int $outletId, array $ingredientIds): void
    {
        foreach ($ingredientIds as $iid) {
            $this->stock[$outletId][$iid] = (float) DB::table('ingredient_stocks')
                ->where('outlet_id', $outletId)->where('ingredient_id', $iid)->value('current_stock');
        }
    }

    /** Item retur: barang rusak diambil dari isi invoice; kelebihan stok dari bahan yang stoknya terbanyak. */
    private function returnItems(int $outletId, ?int $invoiceId, string $type): array
    {
        if ($type === 'barang_rusak' && $invoiceId) {
            return DB::table('delivery_invoice_items')->where('delivery_invoice_id', $invoiceId)->orderBy('id')->limit(2)->get()
                ->map(fn ($it) => [
                    'ingredient_id' => $it->ingredient_id,
                    'qty' => max(1, (int) round($it->qty_real * 0.06)),
                    'reason' => self::RETURN_REASONS[mt_rand(0, 3)],
                ])->all();
        }

        return DB::table('ingredient_stocks')->where('outlet_id', $outletId)->where('current_stock', '>', 100)
            ->orderByDesc('current_stock')->limit(2)->get()
            ->map(fn ($st) => ['ingredient_id' => $st->ingredient_id, 'qty' => max(1, (int) floor($st->current_stock * 0.1)), 'reason' => null])->all();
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
            $photos = $type === 'barang_rusak' || mt_rand(1, 100) <= 40 ? [$this->dummyReturnPhoto()] : [];
            $rid = $svc()->submit(Outlet::find($outletId), User::find($kasir), $type, $type === 'barang_rusak' ? $invoiceId : null, $note, $items, $photos)->id;
        });
        $this->at($base->copy()->addDays(2), 10, function () use (&$rid, $outletId, $svc) {
            if (! $rid) {
                return;
            }
            $r = ReturnRequest::with('items')->find($rid);
            if (mt_rand(1, 100) <= 15) {
                $svc()->reject($r, $this->spvFor($outletId), 'Foto bukti kurang jelas, mohon ajukan ulang');   // sebagian kecil ditolak Regional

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
        $this->at($base->copy()->addDays(4), 10, function () use (&$rid, $outletId, $svc, $base) {
            $r = $rid ? ReturnRequest::with('items.ingredient')->find($rid) : null;
            if (! $r) {
                return;
            }

            if ($r->type === 'barang_rusak' && $r->status === 'disetujui_spv') {
                $roll = mt_rand(1, 100);
                $disposition = $roll <= 55 ? 'ganti_baru' : ($roll <= 80 ? 'kredit' : 'tolak_klaim');
                $done = $svc()->decideDamaged($r, $this->spvProduksi, $disposition, [], $disposition === 'tolak_klaim' ? 'Foto tidak menunjukkan kerusakan' : null);
                if ($done->replacementPo) {
                    // PO pengganti prioritas ikut diproduksi → dikemas → dikirim sampai diterima outlet.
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

    /**
     * Fixture review di akhir simulasi (deterministik): satu retur menunggu approval Regional,
     * satu barang rusak menunggu keputusan SPV Produksi, satu kelebihan stok menunggu pemeriksaan.
     */
    private function seedReturnFixtures(): void
    {
        Carbon::setTestNow('2026-10-01 17:00:00');
        $svc = app(ReturnRequestService::class);
        $outlets = array_keys($this->outletMeta);
        $photo = $this->dummyReturnPhoto();

        foreach ([[$outlets[0], 'barang_rusak', 'submit'], [$outlets[1], 'barang_rusak', 'approve'], [$outlets[2], 'kelebihan_stok', 'pickup'], [$outlets[3], 'barang_rusak', 'submit']] as [$outletId, $type, $stage]) {
            $kasir = User::find($this->outletMeta[$outletId]['kasirs'][0]);
            $invoiceId = DB::table('delivery_invoices')->where('outlet_id', $outletId)->where('status', 'disetujui')->orderByDesc('id')->value('id');
            $items = $this->returnItems($outletId, $invoiceId, $type);
            if ($items === []) {
                continue;
            }

            $note = $type === 'barang_rusak' ? 'Kardus basah, sebagian kemasan sobek saat diterima' : 'Stok berlebih menjelang akhir pekan';
            $r = $svc->submit(Outlet::find($outletId), $kasir, $type, $type === 'barang_rusak' ? $invoiceId : null, $note, $items, $type === 'barang_rusak' ? [$photo] : []);

            if ($stage !== 'submit') {
                $svc->approve($r, $this->spvFor($outletId));
            }
            if ($stage === 'pickup') {
                $svc->markPickedUp($r->fresh());
            }
            $this->syncStock($outletId, array_column($items, 'ingredient_id'));
        }

        // Satu produksi stok sedang berjalan (rencana = saran dari stok minimum) untuk bahan review.
        $suggest = app(ProductionBatchService::class)->stockSuggestions();
        if ($suggest !== []) {
            app(ProductionBatchService::class)->startStock($this->spvProduksi, array_map(
                fn ($r) => ['ingredient_id' => $r['ingredient_id'], 'qty' => $r['qty']], array_slice($suggest, 0, 3)
            ));
        }
    }

    private function scheduleHandovers(Carbon $day): void
    {
        if ($day->dayOfYear % 2 !== 0) {
            return;
        }
        foreach (array_keys($this->outletMeta) as $outletId) {
            $this->at($day->copy()->addDay(), 8, function () use ($outletId) {
                $shifts = Shift::where('outlet_id', $outletId)->where('status', 'ditutup')->whereDoesntHave('cashHandover')->get();
                if ($shifts->isEmpty()) {
                    return;
                }
                $service = app(CashHandoverService::class);
                $h = $service->take(Outlet::find($outletId), $this->spvFor($outletId), $shifts->pluck('id')->all(), (float) $shifts->sum(fn ($s) => $s->kas_fisik - $s->modal_awal)); // setoran, modal tetap di outlet
                $hid = $h->id;
                $this->at(now()->copy()->addDay(), 10, function () use ($hid, $service) {
                    $service->markDeposited(\App\Models\CashHandover::find($hid));
                });
                $this->at(now()->copy()->addDays(2), 10, function () use ($hid, $service) {
                    $service->confirmLunas(\App\Models\CashHandover::find($hid), $this->admin);
                });
            });
        }
    }

    // ------------------------------------------------------------------
    // PENGGAJIAN
    // ------------------------------------------------------------------

    /**
     * Target produksi/stok minimum (dari konsumsi outlet) + stok fisik gudang yang
     * realistis lewat Koreksi Stok (stock opname) — simulasi produksi hanya
     * memproduksi sesuai PO, jadi sisa gudang hampir nol tanpa langkah ini.
     * Pola status disengaja beragam supaya Aman / Menipis / Kosong terlihat.
     */
    private function seedProductionSettingsAndWarehouse(): void
    {
        $this->call(ProductionSettingDummySeeder::class);
        Carbon::setTestNow('2026-10-01 16:00:00');

        $pattern = ['aman', 'aman', 'menipis', 'aman', 'kosong', 'aman', 'aman', 'menipis'];
        $service = app(WarehouseStockService::class);
        $settings = ProductionSetting::with('ingredient')->where('min_stock_qty', '>', 0)->get()->sortBy(fn ($s) => $s->ingredient->code)->values();

        foreach ($settings as $i => $setting) {
            $min = (float) $setting->min_stock_qty;
            $target = match ($pattern[$i % count($pattern)]) {
                'kosong' => 0.0,
                'menipis' => round($min * 0.4),
                default => round($min * (3 + $i % 3)),
            };
            // Jangan turunkan stok di bawah yang sudah dicadangkan batch selesai-belum-dikemas (batch itu jadi tak bisa dikemas).
            $target = max($target, app(\App\Services\Scm\WarehouseLotService::class)->reservedQty($setting->ingredient_id));

            try {
                $service->adjust($setting->ingredient, $target, 'stock_opname', 'Stok awal demo', $this->spvProduksi);
            } catch (\RuntimeException) {
                // stok sudah sama dengan target — tidak perlu koreksi
            }
        }

        // Kedaluwarsa demo (relatif terhadap HARI INI yang sebenarnya, bukan tanggal simulasi):
        // satu lot segera kedaluwarsa, satu agak jauh, satu sudah lewat — supaya peringatan terlihat.
        $today = Carbon::parse(date('Y-m-d'));
        foreach (['RM-DAI-002' => 12, 'RM-SUG-003' => 24, 'RM-FLV-001' => -2] as $code => $days) {
            $ingredientId = Ingredient::where('code', $code)->value('id');
            DB::table('warehouse_stock_lots')->where('ingredient_id', $ingredientId)->where('source', 'koreksi')
                ->where('qty_remaining', '>', 0)->update(['expiry_date' => $today->copy()->addDays($days)->toDateString()]);
        }
    }

    /**
     * Lot stok outlet dibangun dari riwayat (invoice + lot gudang), lalu beberapa lot diberi tanggal dekat/lewat
     * (relatif terhadap HARI INI yang sebenarnya) supaya tab Kedaluwarsa, lonceng, dan telusur lot punya bahan review.
     */
    private function seedOutletLots(): void
    {
        $lots = app(\App\Services\Pos\OutletLotService::class);
        $lots->rebuildAll();
        $today = Carbon::parse(date('Y-m-d'));

        // [indeks outlet => [hari relatif untuk lot ke-1, ke-2 dst.]]
        foreach ([0 => [-1, 3], 1 => [5], 2 => [], 3 => [4]] as $idx => $offsets) {
            $outletId = array_keys($this->outletMeta)[$idx];
            $rows = DB::table('outlet_stock_lots')->where('outlet_id', $outletId)->where('qty_remaining', '>', 0)
                ->whereNotNull('expiry_date')->orderBy('expiry_date')->limit(count($offsets))->pluck('id');

            foreach ($rows as $k => $id) {
                DB::table('outlet_stock_lots')->where('id', $id)->update(['expiry_date' => $today->copy()->addDays($offsets[$k])->toDateString()]);
            }
        }
    }

    /**
     * Bahan review alur penerimaan: dari pengiriman yang masih di jalan — satu dibiarkan DALAM PERJALANAN (uji "Konfirmasi
     * Tiba" SPV Pengiriman), satu TIBA tapi belum dikonfirmasi kasir (uji kasir: PO `tiba`), satu TIBA dan sudah
     * dikonfirmasi kasir dengan selisih kurang (uji Admin Pusat: `diterima_outlet`, menunggu validasi).
     */
    private function seedReceivingFixtures(): void
    {
        $transit = \App\Models\Shipment::where('status', 'dalam_perjalanan')->orderBy('id')->get();

        if ($transit->count() < 3) {
            return;
        }

        $shipments = app(ShipmentService::class);
        $shipments->markDelivered($transit[0]);                                            // tiba, belum dikonfirmasi kasir

        $withShortage = $transit[1];                                                       // tiba + kasir konfirmasi dengan selisih
        $shipments->markDelivered($withShortage);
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
            Outlet::find($outletId), User::find($this->outletMeta[$outletId]['kasirs'][0]),
            'SJ-'.now()->format('Ymd').'-'.$this->outletMeta[$outletId]['code'].str_pad($withShortage->id, 3, '9', STR_PAD_LEFT),
            $withShortage->id, $items, [$this->dummyReceivingPhoto()], 'Sebagian kemasan penyok saat diterima.'
        );
    }

    /** Tagihan selisih lama dianggap sudah diselesaikan (dipotong) — yang baru dibiarkan terbuka untuk bahan review. */
    private function settleOldClaims(): void
    {
        $service = app(DeliveryInvoiceService::class);

        foreach (\App\Models\ReceivingClaim::where('status', 'ditagihkan')->where('created_at', '<', now()->subDays(20))->get() as $claim) {
            $service->settleClaim($claim, $this->admin, 'Dipotong dari tagihan bulanan PT penanggung');
        }
    }

    private function seedPayroll(): void
    {
        $service = app(PayrollService::class);
        foreach (Company::all() as $company) {
            Carbon::setTestNow('2026-09-01 09:00:00');
            $period = $service->generate($company, '2026-08-01');
            $service->finalize($period);
            Carbon::setTestNow('2026-10-01 09:00:00');
            $service->generate($company, '2026-09-01');
        }
    }

    // ------------------------------------------------------------------

    private function report(): void
    {
        $this->command?->info(sprintf('Selesai. Order: %d, pembatalan: %d, PO dibuat otomatis: %d', $this->stats['orders'], $this->stats['cancel'], $this->stats['po']));
    }
}
