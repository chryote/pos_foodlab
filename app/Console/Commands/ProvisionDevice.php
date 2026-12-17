<?php

namespace App\Console\Commands;

use App\Models\DeviceProvisioning;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * @deprecated Device-provisioning is deprecated; login no longer uses device tokens.
 */
#[Signature('pos:provision-device {outlet? : Outlet ID (default: outlet pertama)}')]
#[Description('[DEPRECATED] Provisioning token device baru untuk tablet outlet')]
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
        $this->line('Buka URL berikut SEKALI di tablet untuk mengaktifkan (setelah itu token tersimpan otomatis):');
        $this->line($activationUrl);

        return self::SUCCESS;
    }

    protected function ambilAdminFallback(): int
    {
        return User::firstOrFail()->id;
    }
}
