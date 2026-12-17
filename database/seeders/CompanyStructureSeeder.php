<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompanyRole;
use Illuminate\Database\Seeder;

/**
 * PT Penjualan sudah dibuat lewat PilotOutletSeeder (Fase POS). 4 PT lain
 * dalam struktur grup (lihat dokumen Rancangan Sistem, Bagian 2) baru dibutuhkan mulai modul SCM —
 * masing-masing 1 fasilitas fisik saja (terkonfirmasi ke user, lihat
 * ERD_Skema_Database_STK_SCM_SDM_v1.md Bagian 7), jadi tidak perlu tabel
 * `outlets`/`facilities` terpisah untuk PT-PT ini.
 *
 * Juga seed user placeholder per PT (SPV Produksi/Packing/Pengiriman, dan
 * sejak 2026-09-22 audit menyeluruh: Manajer Holding + Owner juga — dua role
 * ini sebelumnya ada di enum tapi TIDAK ADA satu pun user yang di-assign,
 * jadi tidak ada apa pun untuk diuji klien) — sama seperti PilotOutletSeeder
 * yang sudah seed spv1/admin untuk PT Penjualan, supaya dev-tool SCM (Fase
 * 3-5) & login staf (Fase 8) langsung ada user untuk dipilih tanpa perlu
 * setup manual tiap kali.
 */
class CompanyStructureSeeder extends Seeder
{
    public function run(): void
    {
        $companies = [
            ['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding'],
            ['name' => 'PT Produksi', 'code' => 'PRODUKSI', 'type' => 'produksi'],
            ['name' => 'PT Packing', 'code' => 'PACKING', 'type' => 'packing'],
            ['name' => 'PT Pengiriman', 'code' => 'PENGIRIMAN', 'type' => 'pengiriman'],
        ];

        // Bisa lebih dari 1 user per PT (PT Holding: Manajer Holding + Owner).
        $usersPerCompany = [
            'HOLDING' => [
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
            $company = Company::firstOrCreate(['code' => $data['code']], $data);

            foreach ($usersPerCompany[$data['code']] ?? [] as $userData) {
                $user = User::firstOrCreate(
                    ['username' => $userData['username']],
                    ['name' => $userData['name'], 'password' => 'password']
                );

                UserCompanyRole::firstOrCreate([
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'role' => $userData['role'],
                ]);
            }
        }
    }
}
