<?php

namespace App\Console\Commands;

use App\Services\Pos\OutletLotService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('scm:rebuild-outlet-lots {--force : Jalankan walau di production}')]
#[Description('Bangun ulang lot stok outlet (item berkedaluwarsa) dari riwayat invoice pengiriman dan stok saat ini — untuk migrasi data lama.')]
class RebuildOutletLots extends Command
{
    public function handle(OutletLotService $lots): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Di production perintah ini menghapus seluruh lot outlet lalu membangunnya dari riwayat. Tambahkan --force bila memang dimaksudkan.');

            return self::FAILURE;
        }

        $n = $lots->rebuildAll();
        $this->info("Lot outlet dibangun ulang: {$n} lot.");

        return self::SUCCESS;
    }
}
