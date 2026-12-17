<?php

namespace App\Console\Commands;

use Database\Seeders\DevelopmentSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DevSeedCommand extends Command
{
    protected $signature = 'dev:seed
        {scale? : Integer scale factor >= 1 (default from DEV_SEED_SCALE or 1)}
        {--scale= : Override integer scale factor >= 1}
        {--force : Skip confirmation when transactional data already exists}';

    protected $description = 'Generate scaled dummy data for local development using an integer scale multiplier';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Ditolak: dev:seed tidak boleh dijalankan di production.');

            return self::FAILURE;
        }

        $rawScale = $this->option('scale') ?? $this->argument('scale') ?? config('seeding.scale', 1);
        $scale = (int) $rawScale;

        if ($scale < 1) {
            $this->error('Scale harus berupa bilangan bulat >= 1.');

            return self::FAILURE;
        }

        $existingOrders = Schema::hasTable('orders') ? DB::table('orders')->count() : 0;

        if ($existingOrders > 5 && ! $this->option('force')) {
            if (! $this->confirm("Terdapat {$existingOrders} order di database. Data transaksi/dummy akan direset lalu dibuat ulang dengan scale={$scale}. Lanjutkan?")) {
                return self::FAILURE;
            }
        }

        $this->info("Menjalankan DevelopmentSeeder dengan scale={$scale}...");

        app(DevelopmentSeeder::class)
            ->withScale($scale)
            ->setContainer(app())
            ->setCommand($this)
            ->run();

        $this->newLine();
        $this->line('Akun utama: admin / spv1 / tes.spv / spvproduksi / spvpacking / spvpengiriman (password: Demo@2026)');
        $this->line('Shared login: holding.staff, produksi.staff, kotabaru.pos, dll (password: Demo@2026)');

        return self::SUCCESS;
    }
}
