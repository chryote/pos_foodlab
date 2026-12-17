<?php

namespace App\Console\Commands;

use Database\Seeders\DevelopmentSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Bangun ulang data dummy transaksional memakai `DevelopmentSeeder` dan faktor skala integer.
 * Hanya untuk lingkungan non-production.
 */
class RebuildDummyData extends Command
{
    protected $signature = 'dummy:rebuild
        {--scale= : Faktor pengali integer >= 1 (default dari DEV_SEED_SCALE / 1)}
        {--force : Lewati konfirmasi}';

    protected $description = 'Hapus data transaksional/stok dummy lalu seed ulang memakai master item terbaru';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Ditolak: tidak boleh dijalankan di production.');

            return self::FAILURE;
        }

        $scale = max(1, (int) ($this->option('scale') ?: config('seeding.scale', 1)));

        if (! $this->option('force') && ! $this->confirm("Semua transaksi & stok dummy akan dihapus lalu dibuat ulang (scale={$scale}). Lanjutkan?")) {
            return self::FAILURE;
        }

        // Menu snack lama dibersihkan bila masih tersisa dari dump lama.
        $snackIds = DB::table('products')->whereIn('name', ['Roti Bakar', 'Pisang Goreng'])->pluck('id');
        DB::table('products')->whereIn('id', $snackIds)->delete();
        DB::table('product_categories')->where('name', 'Snack')
            ->whereNotIn('id', DB::table('products')->select('category_id'))
            ->delete();

        app(DevelopmentSeeder::class)
            ->withScale($scale)
            ->setContainer(app())
            ->setCommand($this)
            ->run();

        return self::SUCCESS;
    }
}
