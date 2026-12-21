<?php

namespace App\Console\Commands;

use App\Services\Pos\RainCounterService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pos:close-rain-cutoff')]
#[Description('Tutup otomatis periode hujan outlet yang melewati batas cutoff 22:00 WIB')]
class CloseRainCutoffCommand extends Command
{
    public function handle(RainCounterService $rainCounter): int
    {
        $closed = $rainCounter->enforceCutoff();

        $this->info("Periode hujan ditutup otomatis: {$closed} outlet.");

        return self::SUCCESS;
    }
}
