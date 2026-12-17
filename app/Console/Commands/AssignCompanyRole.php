<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompanyRole;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pos:assign-company-role {user : User ID} {company : Company ID} {role : spv_produksi|spv_packing|spv_pengiriman|manajer_holding|owner|admin_pusat|spv_regional}')]
#[Description('Assign role PT-scoped (SPV Produksi/Packing/Pengiriman/Manajer Holding/Owner/Admin Pusat/SPV Regional) ke user — pengganti sementara panel admin yang belum dibangun, sama seperti pos:provision-device.')]
class AssignCompanyRole extends Command
{
    public function handle(): int
    {
        $user = User::findOrFail($this->argument('user'));
        $company = Company::findOrFail($this->argument('company'));
        $role = $this->argument('role');

        if (! in_array($role, ['spv_produksi', 'spv_packing', 'spv_pengiriman', 'manajer_holding', 'owner', 'admin_pusat', 'spv_regional'], true)) {
            $this->error("Role \"{$role}\" tidak valid.");

            return self::FAILURE;
        }

        UserCompanyRole::firstOrCreate([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'role' => $role,
        ]);

        $this->info("\"{$user->name}\" di-assign sebagai {$role} di \"{$company->name}\".");

        return self::SUCCESS;
    }
}
