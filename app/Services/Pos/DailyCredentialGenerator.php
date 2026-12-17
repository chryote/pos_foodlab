<?php

namespace App\Services\Pos;

use App\Models\DailyCredential;
use App\Models\Outlet;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Hash;

class DailyCredentialGenerator
{
    /**
     * @return array{credential: DailyCredential, password: string}
     */
    public function generateFor(Outlet $outlet, ?CarbonInterface $date = null): array
    {
        $date ??= now();
        // Memakai nama outlet (mis. `kotabaru-1004`) — lebih mudah dikenali daripada nomor ID.
        $username = \Illuminate\Support\Str::slug($outlet->name).'-'.$date->format('md');
        $password = (string) random_int(100000, 999999);

        $credential = DailyCredential::updateOrCreate(
            ['outlet_id' => $outlet->id, 'valid_date' => $date->toDateString()],
            [
                'username' => $username,
                'password_hash' => Hash::make($password),
                'generated_at' => now(),
            ]
        );

        return ['credential' => $credential, 'password' => $password];
    }
}
