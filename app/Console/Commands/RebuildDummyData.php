<?php

namespace App\Console\Commands;

use Database\Seeders\DummyDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bangun ulang data dummy transaksional (60 hari) dari master item terbaru.
 * Outlet, akun, karyawan, perangkat, dan face enrollment TIDAK dihapus; hanya dipastikan ada & ditata ulang oleh
 * `App\Support\DemoOutlets::ensure()` (6 outlet dalam 2 wilayah, lihat config/demo_outlets.php).
 * Hanya untuk masa review — ditolak di production. Buat mysqldump dulu.
 */
class RebuildDummyData extends Command
{
    protected $signature = 'dummy:rebuild {--force : Lewati konfirmasi}';

    protected $description = 'Hapus data transaksional/master item dummy lalu seed ulang 60 hari memakai master item bisnis kopi';

    /** Tabel yang dikosongkan (semua turunan data dummy / bergantung pada master item). */
    /**
     * Hanya data TRANSAKSIONAL & stok. Master item (`ingredients`) dan resep (`product_ingredients`) sengaja
     * TIDAK dihapus: itu data asli klien yang dikoreksi lewat menu Master Item. ItemMasterSeeder idempoten
     * (hanya menambah item baru, tidak menimpa koreksi admin).
     */
    private const TABLES = [
        'order_items', 'payments', 'cancellation_requests', 'orders',
        'shift_checklists', 'expenses', 'closing_stock_items', 'closing_stocks',
        'cash_handover_shifts', 'cash_handovers', 'shifts',
        'stock_movements', 'ingredient_stocks', 'stock_thresholds', 'weather_logs',
        'receiving_claims', 'delivery_invoice_items', 'delivery_invoices', 'shipment_incidents', 'shipments', 'return_request_items', 'return_requests',
        'packing_order_item_lots', 'packing_order_items', 'packing_orders', 'production_batch_items', 'production_batches',
        'purchase_order_items', 'purchase_orders',
        'warehouse_stock_movements', 'outlet_stock_lots', 'warehouse_stock_lots', 'warehouse_stocks', 'production_settings',
        'attendance_logs', 'payslips', 'payroll_periods', 'task_reads', 'activity_logs',
    ];

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Ditolak: tidak boleh dijalankan di production.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Semua transaksi & stok dummy akan dihapus lalu dibuat ulang (master item & resep tetap). Sudah backup (mysqldump)?')) {
            return self::FAILURE;
        }

        Schema::disableForeignKeyConstraints();
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }
        Schema::enableForeignKeyConstraints();

        // Menu snack dihapus (bukan bagian bisnis kopi).
        $snackIds = DB::table('products')->whereIn('name', ['Roti Bakar', 'Pisang Goreng'])->pluck('id');
        DB::table('products')->whereIn('id', $snackIds)->delete();
        DB::table('product_categories')->where('name', 'Snack')
            ->whereNotIn('id', DB::table('products')->select('category_id'))->delete();

        app(DummyDataSeeder::class)->rebuild()->setContainer(app())->setCommand($this)->run();

        return self::SUCCESS;
    }
}
