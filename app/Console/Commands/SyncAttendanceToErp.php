<?php

namespace App\Console\Commands;

use App\Services\Erp\ErpAttendanceSyncService;
use Illuminate\Console\Command;

class SyncAttendanceToErp extends Command
{
    protected $signature = 'erp:sync-attendance {--days=35 : Jumlah hari terakhir yang disinkronkan ke ERP}';

    protected $description = 'Kirim catatan absensi check-in/check-out outlet POS ke erp_foodlab.';

    public function handle(ErpAttendanceSyncService $sync): int
    {
        if (! $sync->isEnabled()) {
            $this->info('Sinkronisasi ERP dinonaktifkan.');

            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        $endDate = now()->toDateString();
        $startDate = now()->subDays($days)->toDateString();

        $count = $sync->pushRange($startDate, $endDate);

        $this->info("Berhasil mengirim {$count} catatan absensi ke ERP ({$startDate} s/d {$endDate}).");

        return self::SUCCESS;
    }
}
