<?php

namespace App\Filament\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Dipakai untuk override shouldRegisterNavigation() di 4 Resource yang cuma
 * boleh admin_pusat (Pegawai/Penggajian/Kas/Invoice) — supaya juga hilang
 * dari sidebar manajer_holding/owner, bukan cuma ditolak aksesnya (yang
 * sudah dijaga terpisah lewat Policy, lihat App\Policies).
 */
class AdminPusatAccess
{
    public static function check(): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        return $user->companyRoles()
            ->where('role', 'admin_pusat')
            ->where('is_active', true)
            ->exists();
    }
}
