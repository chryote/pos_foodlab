<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompanyRole;
use Illuminate\Database\Seeder;

/**
 * PT Penjualan sudah dibuat lewat PilotOutletSeeder (Fase POS). 4 PT lain
 * dalam struktur grup baru dibutuhkan mulai modul SCM — masing-masing 1 fasilitas fisik.
 *
 * Idempoten: aman dijalankan berulang dan juga memastikan role `admin_pusat` (PT Holding)
 * serta `spv_regional` (PT Penjualan) terpasang di `user_company_roles` agar login `/staff/login`
 * dan akses panel `/admin` langsung berfungsi setelah fresh install.
 */
class CompanyStructureSeeder extends Seeder
{
    public function run(): void
    {
        $companies = [
            ['name' => 'PT Penjualan', 'code' => 'PENJUALAN', 'type' => 'penjualan', 'shared_username' => 'penjualan.staff'],
            ['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding', 'shared_username' => 'holding.staff'],
            ['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi', 'shared_username' => 'produksi.staff'],
            ['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing', 'shared_username' => 'packing.staff'],
            ['name' => 'PT Pengiriman', 'code' => 'PENGIRIMAN', 'type' => 'pengiriman', 'shared_username' => 'pengiriman.staff'],
        ];

        $usersPerCompany = [
            'HOLDING' => [
                ['name' => 'Admin Pusat', 'username' => 'admin', 'role' => 'admin_pusat'],
                ['name' => 'Manajer Holding', 'username' => 'manajerholding', 'role' => 'manajer_holding'],
                ['name' => 'Owner', 'username' => 'owner', 'role' => 'owner'],
            ],
            'PRODUKSI' => [
                ['name' => 'SPV Produksi', 'username' => 'spvproduksi', 'role' => 'spv_produksi'],
            ],
            'PACKING' => [
                ['name' => 'SPV Packing', 'username' => 'spvpacking', 'role' => 'spv_packing'],
            ],
            'PENGIRIMAN' => [
                ['name' => 'SPV Pengiriman', 'username' => 'spvpengiriman', 'role' => 'spv_pengiriman'],
            ],
        ];

        foreach ($companies as $data) {
            $company = Company::firstOrCreate(
                ['code' => $data['code']],
                [
                    'name' => $data['name'],
                    'type' => $data['type'],
                    'is_active' => true,
                    'shared_username' => $data['shared_username'],
                    'shared_password' => 'Demo@2026',
                ]
            );

            if ($company->shared_username === null) {
                $company->update([
                    'shared_username' => $data['shared_username'],
                    'shared_password' => 'Demo@2026',
                ]);
            }

            foreach ($usersPerCompany[$data['code']] ?? [] as $userData) {
                $user = User::firstOrCreate(
                    ['username' => $userData['username']],
                    [
                        'name' => $userData['name'],
                        'password' => 'Demo@2026',
                        'is_active' => true,
                    ]
                );

                UserCompanyRole::firstOrCreate([
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'role' => $userData['role'],
                ]);
            }
        }

        if ($penjualan = Company::where('code', 'PENJUALAN')->first()) {
            foreach (['spv1', 'tes.spv'] as $spvUsername) {
                if ($spv = User::where('username', $spvUsername)->first()) {
                    UserCompanyRole::firstOrCreate([
                        'user_id' => $spv->id,
                        'company_id' => $penjualan->id,
                        'role' => 'spv_regional',
                    ]);
                }
            }
        }
    }
}
