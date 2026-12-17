<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\DeviceProvisioning;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * @deprecated Device-provisioning is deprecated; login no longer uses device tokens.
 */
#[Signature('pos:provision-company-device {company : Company ID}')]
#[Description('[DEPRECATED] Provisioning token device baru untuk staf non-kasir')]
class ProvisionCompanyDevice extends Command
{
    public function handle(): int
    {
        $company = Company::findOrFail($this->argument('company'));

        $admin = User::whereHas('companyRoles', fn ($q) => $q->where('role', 'admin_pusat'))->first();

        $token = Str::random(48);

        $provisioning = DeviceProvisioning::create([
            'company_id' => $company->id,
            'device_token' => $token,
            'provisioned_by' => $admin?->id ?? User::firstOrFail()->id,
            'provisioned_at' => now(),
            'status' => 'aktif',
        ]);

        $activationUrl = config('app.url')."/staff/login?device_token={$token}";

        $this->info("Device berhasil di-provision untuk \"{$company->name}\" (ID provisioning: {$provisioning->id}).");
        $this->line('Buka URL berikut SEKALI di device staf untuk mengaktifkan (setelah itu token tersimpan otomatis):');
        $this->line($activationUrl);

        return self::SUCCESS;
    }
}
