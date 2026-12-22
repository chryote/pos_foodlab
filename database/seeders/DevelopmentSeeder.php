<?php

namespace Database\Seeders;

use App\Console\Commands\KosongkanTransaksi;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seeder pengembangan utama yang dapat diskalakan menggunakan faktor pengali integer (`scale >= 1`).
 *
 * Aman dijalankan ulang kapan saja pada database non-production: membersihkan data transaksi/stok
 * dan outlet/user tambahan `dev.*` dari seed sebelumnya, mempertahankan master item, resep,
 * akun utama, serta akun pengembang pribadi.
 */
class DevelopmentSeeder extends Seeder
{
    /** Tabel konfigurasi & review dummy tambahan di luar `KosongkanTransaksi::CLEAR` + `STOCK`. */
    private const EXTRA_TABLES = [
        'stock_thresholds',
        'production_settings',
        'daily_credentials',
        'employee_daily_pins',
        'feedback',
    ];

    private ?int $scale = null;

    public function withScale(int $scale): static
    {
        $this->scale = max(1, $scale);

        return $this;
    }

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Ditolak: DevelopmentSeeder tidak boleh dijalankan di production.');

            return;
        }

        $scale = $this->scale ?? max(1, (int) config('seeding.scale', 1));

        $this->resetDummyState();

        $seeder = app(DummyDataSeeder::class)
            ->rebuild()
            ->withScale($scale);

        if ($this->container) {
            $seeder->setContainer($this->container);
        }

        if ($this->command) {
            $seeder->setCommand($this->command);
        }

        $seeder->run();
    }

    public function resetDummyState(): void
    {
        $tables = array_values(array_unique(array_merge(
            KosongkanTransaksi::CLEAR,
            KosongkanTransaksi::STOCK,
            self::EXTRA_TABLES,
        )));

        $inTransaction = DB::transactionLevel() > 0;

        Schema::disableForeignKeyConstraints();
        try {
            foreach ($tables as $table) {
                if (Schema::hasTable($table)) {
                    $inTransaction ? DB::table($table)->delete() : DB::table($table)->truncate();
                }
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        // Bersihkan outlet & user dev ekstra agar scale-down (mis. 3 -> 1) tetap akurat.
        User::where('username', 'like', 'dev.%')->delete();
        Outlet::where('name', 'like', 'Outlet Dev %')->delete();
    }
}
