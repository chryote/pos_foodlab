<?php

namespace App\Filament\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Dipakai untuk akses penuh Admin Pusat & Manajer Holding (yang memegang hak
 * akses setara admin plus persetujuan koreksi stok) — supaya fitur tulis/aksi
 * tetap tertutup bagi Owner yang hanya melihat.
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
            ->whereIn('role', ['admin_pusat', 'manajer_holding'])
            ->where('is_active', true)
            ->exists();
    }
}
