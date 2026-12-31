<?php

namespace App\Console\Commands;

use App\Models\Ingredient;
use App\Models\Outlet;
use App\Services\Pos\OutletLotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Kosongkan data TRANSAKSI semua modul (POS, SCM, kas, SDM) dan pertahankan master + konfigurasi + STOK.
 *
 * Dipakai untuk permintaan klien "kosongkan data transaksi" (2026-10-05) dan nanti saat go-live (buang data dummy).
 * Default = dry-run (hanya menampilkan rencana). `--force` menjalankan. Selalu buat backup (mysqldump) dulu.
 *
 * Stok DIPERTAHANKAN karena saldo (`ingredient_stocks`, `warehouse_stocks`) dibaca langsung oleh kasir/produksi
 * (bukan dihitung dari mutasi) dan lot (`*_stock_lots`, kedaluwarsa + FEFO) konsisten dengan saldo itu. Yang dihapus
 * hanya RIWAYAT mutasinya; tautan lot ke batch/invoice yang dihapus dikosongkan (null) agar tidak yatim.
 * `--termasuk-stok` ikut mengosongkan saldo + lot (untuk go-live). `--naikkan-stok-ke-par` menaikkan stok outlet yang di
 * bawah minimum ke par lewat OutletLotService (sumber `stok_awal`) supaya PO otomatis tidak langsung muncul.
 */
class KosongkanTransaksi extends Command
{
    protected $signature = 'data:kosongkan-transaksi
        {--force : Jalankan (tanpa ini hanya menampilkan rencana)}
        {--termasuk-stok : Ikut kosongkan saldo & lot stok (untuk go-live)}
        {--naikkan-stok-ke-par : Setelah dibersihkan, naikkan stok outlet di bawah minimum ke par}
        {--izinkan-production : Izinkan di APP_ENV=production (tetap meminta konfirmasi ketik)}';

    protected $description = 'Kosongkan semua data transaksi (POS & semua modul); master, konfigurasi, dan stok dipertahankan';

    /** Transaksi & dokumen: dikosongkan. */
    public const CLEAR = [
        // POS
        'order_items', 'payments', 'cancellation_requests', 'orders', 'coupons',
        'shift_checklists', 'shift_staff', 'closing_stock_items', 'closing_stocks', 'expense_items', 'expenses',
        'cash_handover_shifts', 'cash_handovers', 'shifts', 'weather_logs',
        'outlet_offline_incidents', 'outlet_pos_statuses',
        // SCM
        'receiving_claims', 'delivery_invoice_items', 'delivery_invoices', 'shipment_incidents', 'shipments',
        'return_request_items', 'return_requests',
        'packing_order_item_lots', 'packing_order_items', 'packing_orders',
        'production_batch_items', 'production_batches',
        'purchase_order_items', 'purchase_orders',
        // riwayat mutasi stok (saldo & lot TIDAK ikut)
        'stock_correction_request_items', 'stock_correction_requests',
        'stock_movements', 'warehouse_stock_movements',
        // SDM
        'attendance_logs', 'payslip_components', 'payslips', 'payroll_periods',
        // lain-lain
        'task_reads', 'activity_logs',
    ];

    /** Saldo & lot stok: dipertahankan kecuali `--termasuk-stok`. */
    public const STOCK = ['ingredient_stocks', 'outlet_stock_lots', 'warehouse_stocks', 'warehouse_stock_lots'];

    /** Foto/berkas milik dokumen yang dihapus (disk => folder). Folder `masukan` (Beri Masukan klien) dan `face-enrollments` (foto referensi Akun Pengguna) sengaja TIDAK ikut. */
    public const FILE_DIRS = [
        'local' => ['qc', 'shipments', 'expenses', 'returns', 'attendance'],
        'public' => ['qc', 'receiving', 'returns', 'expenses'],
    ];

    public function handle(): int
    {
        if (app()->isProduction()) {
            if (! $this->option('izinkan-production')) {
                $this->error('Ditolak di production. Pakai --izinkan-production bila memang untuk go-live (akan meminta konfirmasi ketik).');

                return self::FAILURE;
            }
            if ($this->option('force') && $this->ask('Ini MENGHAPUS data transaksi di PRODUCTION. Ketik KOSONGKAN untuk lanjut') !== 'KOSONGKAN') {
                $this->warn('Dibatalkan.');

                return self::FAILURE;
            }
        }

        $withStock = (bool) $this->option('termasuk-stok');
        $clear = array_values(array_filter(array_merge(self::CLEAR, $withStock ? self::STOCK : []), fn ($t) => Schema::hasTable($t)));
        $keptStock = $withStock ? [] : array_values(array_filter(self::STOCK, fn ($t) => Schema::hasTable($t)));

        $this->plan($clear, $keptStock);

        if (! $this->option('force')) {
            $this->newLine();
            $this->info('(dry-run) Tidak ada yang diubah. Tambahkan --force untuk menjalankan. Backup database dulu (mysqldump).');

            return self::SUCCESS;
        }

        $this->wipe($clear, $withStock);

        if ($this->option('naikkan-stok-ke-par') && ! $withStock) {
            $this->topUpToPar();
        }

        $this->newLine();
        $this->info('Selesai. Master, konfigurasi, dan '.($withStock ? 'stok juga dikosongkan.' : 'stok dipertahankan.'));

        return self::SUCCESS;
    }

    /** @param  list<string>  $clear  @param  list<string>  $keptStock */
    private function plan(array $clear, array $keptStock): void
    {
        $this->info('DIKOSONGKAN:');
        $this->table(['Tabel', 'Baris'], array_map(fn ($t) => [$t, number_format(DB::table($t)->count())], $clear));

        if ($keptStock) {
            $this->info('DIPERTAHANKAN (stok):');
            $this->table(['Tabel', 'Baris'], array_map(fn ($t) => [$t, number_format(DB::table($t)->count())], $keptStock));
            $this->line('Tautan lot ke invoice/batch yang dihapus akan dikosongkan (null); saldo & lot tidak berubah.');
        }

        $files = 0;
        foreach (self::FILE_DIRS as $disk => $dirs) {
            foreach ($dirs as $dir) {
                $files += count(Storage::disk($disk)->allFiles($dir));
            }
        }
        $this->line("Foto/berkas dokumen yang ikut dihapus: {$files} berkas (folder masukan klien tidak disentuh).");

        if ($this->option('naikkan-stok-ke-par') && ! $this->option('termasuk-stok')) {
            $low = $this->belowMinimum();
            $perOutlet = collect($low)->groupBy('outlet_id')->map->count();
            $this->line('Stok di bawah minimum yang akan dinaikkan ke par: '.count($low).' bahan di '.$perOutlet->count().' outlet.');
        }
    }

    /** @param  list<string>  $clear */
    private function wipe(array $clear, bool $withStock): void
    {
        if (! $withStock) {
            // Lot yang dipertahankan tidak boleh menunjuk dokumen yang akan dihapus (FK SET NULL tidak berjalan pada TRUNCATE).
            if (Schema::hasTable('outlet_stock_lots')) {
                DB::table('outlet_stock_lots')->update(['delivery_invoice_id' => null]);
            }
            if (Schema::hasTable('warehouse_stock_lots')) {
                DB::table('warehouse_stock_lots')->update(['production_batch_id' => null]);
            }
        }

        // TRUNCATE (reset id & cepat) melakukan commit implisit di MySQL; di dalam transaksi (tes) pakai DELETE agar bisa di-rollback.
        $inTransaction = DB::transactionLevel() > 0;

        Schema::disableForeignKeyConstraints();
        try {
            foreach ($clear as $table) {
                $inTransaction ? DB::table($table)->delete() : DB::table($table)->truncate();
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        foreach (self::FILE_DIRS as $disk => $dirs) {
            foreach ($dirs as $dir) {
                Storage::disk($disk)->deleteDirectory($dir);
            }
        }

        if (Schema::hasTable('documents')) {
            DB::table('documents')->where(function ($q): void {
                $q->whereNull('collection')->orWhereNotIn('collection', ['masukan', 'face_enrollments']);
            })->delete();
        }

        $this->info(count($clear).' tabel dikosongkan, foto dokumen dihapus.');
    }

    /** @return list<array{outlet_id:int,ingredient_id:int,current:float,par:float}> */
    private function belowMinimum(): array
    {
        $out = [];
        $outletIds = Outlet::query()->where('is_active', true)->pluck('id');
        $stocks = DB::table('ingredient_stocks')
            ->whereIn('outlet_id', $outletIds)
            ->get(['outlet_id', 'ingredient_id', 'current_stock'])
            ->keyBy(fn (object $stock): string => $stock->outlet_id.'|'.$stock->ingredient_id);

        foreach (Ingredient::query()
            ->whereNotNull('min_stock_qty')
            ->whereNotNull('max_stock_qty')
            ->whereColumn('max_stock_qty', '>', 'min_stock_qty')
            ->get(['id', 'min_stock_qty', 'max_stock_qty']) as $ingredient) {
            foreach ($outletIds as $outletId) {
                $current = (float) ($stocks->get($outletId.'|'.$ingredient->id)?->current_stock ?? 0);

                if ($current < (float) $ingredient->min_stock_qty && (float) $ingredient->max_stock_qty > $current) {
                    $out[] = [
                        'outlet_id' => (int) $outletId,
                        'ingredient_id' => (int) $ingredient->id,
                        'current' => $current,
                        'par' => (float) $ingredient->max_stock_qty,
                    ];
                }
            }
        }

        return $out;
    }

    private function topUpToPar(): void
    {
        $lots = app(OutletLotService::class);
        $n = 0;

        foreach ($this->belowMinimum() as $row) {
            $ing = Ingredient::find($row['ingredient_id']);
            $expiry = $ing?->track_expiry ? now()->addDays((int) ($ing->shelf_life_days ?: 30))->startOfDay() : null;
            $lots->increase($row['outlet_id'], $row['ingredient_id'], (float) ceil($row['par'] - $row['current']), 'STOK-AWAL', 'stok_awal', $expiry);
            $n++;
        }

        $this->info("{$n} stok outlet dinaikkan ke par (lot STOK-AWAL untuk bahan berkedaluwarsa).");
    }
}
