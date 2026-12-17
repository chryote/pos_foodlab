<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use Illuminate\Database\Seeder;

class PilotOutletSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $company = Company::firstOrCreate(
            ['code' => 'PENJUALAN'],
            [
                'name' => 'PT Penjualan',
                'type' => 'penjualan',
                'is_active' => true,
            ]
        );

        $outlet = Outlet::where('company_id', $company->id)->orderBy('id')->first()
            ?? Outlet::create([
                'company_id' => $company->id,
                'name' => 'Jl. Merdeka No. 12',
                'address' => 'Jl. Merdeka No. 12',
                'is_active' => true,
            ]);

        foreach (['Rangga', 'Dewi', 'Yusuf'] as $name) {
            $user = User::firstOrCreate(
                ['username' => strtolower($name)],
                [
                    'name' => $name,
                    'password' => 'Demo@2026',
                    'is_active' => true,
                ]
            );

            UserOutletRole::firstOrCreate([
                'user_id' => $user->id,
                'outlet_id' => $outlet->id,
                'role' => 'kasir',
            ]);
        }

        $spv = User::firstOrCreate(
            ['username' => 'spv1'],
            [
                'name' => 'SPV Regional',
                'password' => 'Demo@2026',
                'is_active' => true,
            ]
        );

        UserOutletRole::firstOrCreate([
            'user_id' => $spv->id,
            'outlet_id' => $outlet->id,
            'role' => 'spv_regional',
        ]);

        User::firstOrCreate(
            ['username' => 'admin'],
            [
                'name' => 'Admin Pusat',
                'password' => 'Demo@2026',
                'is_active' => true,
            ]
        );
    }
}
