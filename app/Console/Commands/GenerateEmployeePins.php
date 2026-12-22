<?php

namespace App\Console\Commands;

use App\Services\Sdm\EmployeePinService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pos:generate-employee-pins {--force : Putar ulang PIN meskipun sudah dibuat hari ini}')]
#[Description('Generate PIN absensi harian untuk seluruh pegawai aktif.')]
class GenerateEmployeePins extends Command
{
    public function handle(EmployeePinService $pinService): int
    {
        $result = $pinService->generateDailyForAllActive(
            actor: null,
            overwriteExisting: (bool) $this->option('force'),
            source: 'scheduler',
        );

        $this->info("PIN absensi harian dibuat untuk {$result['generated']} pegawai (dilewati: {$result['skipped']}).");

        return self::SUCCESS;
    }
}
