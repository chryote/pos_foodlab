<?php

namespace App\Console\Commands;

use App\Services\Erp\ErpMasterSyncService;
use Illuminate\Console\Command;

class SyncErpMasterData extends Command
{
    protected $signature = 'erp:sync-master-data {--deactivate-unlinked : Nonaktifkan data perusahaan/outlet/pegawai POS yang tidak ada di snapshot ERP}';

    protected $description = 'Tarik snapshot data master (perusahaan, outlet, pegawai) dari erp_foodlab.';

    public function handle(ErpMasterSyncService $sync): int
    {
        $counts = $sync->pullFromErp((bool) $this->option('deactivate-unlinked'));

        $this->info(sprintf(
            'Sinkronisasi ERP selesai: %d perusahaan, %d brand, %d outlet, %d pegawai.',
            $counts['companies'],
            $counts['brands'],
            $counts['outlets'],
            $counts['employees'],
        ));

        return self::SUCCESS;
    }
}
