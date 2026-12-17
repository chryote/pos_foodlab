<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutletRole;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PilotOutletSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $company = Company::create([
            'name' => 'PT Penjualan',
            'code' => 'PENJUALAN',
        ]);

        $outlet = Outlet::create([
            'company_id' => $company->id,
            'name' => 'Jl. Merdeka No. 12',
            'address' => 'Jl. Merdeka No. 12',
        ]);

        $kasirNames = ['Rangga', 'Dewi', 'Yusuf'];

        foreach ($kasirNames as $name) {
            $user = User::create([
                'name' => $name,
                'username' => strtolower($name),
                'password' => 'password',
            ]);

            UserOutletRole::create([
                'user_id' => $user->id,
                'outlet_id' => $outlet->id,
                'role' => 'kasir',
            ]);
        }

        $spv = User::create([
            'name' => 'SPV Regional',
            'username' => 'spv1',
            'password' => 'password',
        ]);

        UserOutletRole::create([
            'user_id' => $spv->id,
            'outlet_id' => $outlet->id,
            'role' => 'spv_regional',
        ]);

        $admin = User::create([
            'name' => 'Admin Pusat',
            'username' => 'admin',
            'password' => 'password',
        ]);

        UserOutletRole::create([
            'user_id' => $admin->id,
            'outlet_id' => $outlet->id,
            'role' => 'admin_pusat',
        ]);
    }
}
