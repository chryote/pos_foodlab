<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Services\Pos\DailyCredentialGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pos:generate-daily-credential {outlet? : Outlet ID (default: outlet pertama)}')]
#[Description("Generate/rotate kredensial harian (username/password) untuk login outlet POS. Menggantikan dashboard Pusat yang belum dibangun.")]
class GenerateDailyCredential extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DailyCredentialGenerator $generator): int
    {
        $outlet = $this->argument('outlet')
            ? Outlet::findOrFail($this->argument('outlet'))
            : Outlet::firstOrFail();

        ['credential' => $credential, 'password' => $password] = $generator->generateFor($outlet);

        $this->info("Kredensial harian outlet \"{$outlet->name}\" ({$credential->valid_date->toDateString()}):");
        $this->line("Username: {$credential->username}");
        $this->line("Password: {$password}");

        return self::SUCCESS;
    }
}
