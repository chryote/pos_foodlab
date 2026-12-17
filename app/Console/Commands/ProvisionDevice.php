<?php

namespace App\Console\Commands;

use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('pos:provision-device {outlet? : Outlet ID (default: outlet pertama)}')]
#[Description('Provisioning token device baru untuk tablet outlet — dilakukan tim IT sebelum tablet dikirim (lihat Keputusan Arsitektur Dokumen 2 Bagian 4.1)')]
class ProvisionDevice extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $outlet = $this->argument('outlet')
            ? Outlet::findOrFail($this->argument('outlet'))
            : Outlet::firstOrFail();

        $admin = User::whereHas('companyRoles', fn ($q) => $q->where('role', 'admin_pusat'))->first();

        $token = Str::random(48);

        $provisioning = DeviceProvisioning::create([
            'outlet_id' => $outlet->id,
            'device_token' => $token,
            'provisioned_by' => $admin?->id ?? $this->ambilAdminFallback(),
            'provisioned_at' => now(),
            'status' => 'aktif',
        ]);

        $activationUrl = config('app.url')."/pos/login?device_token={$token}";

        $this->info("Device berhasil di-provision untuk outlet \"{$outlet->name}\" (ID provisioning: {$provisioning->id}).");
        $this->line("Buka URL berikut SEKALI di tablet untuk mengaktifkan (setelah itu token tersimpan otomatis):");
        $this->line($activationUrl);

        return self::SUCCESS;
    }

    protected function ambilAdminFallback(): int
    {
        return User::firstOrFail()->id;
    }
}
