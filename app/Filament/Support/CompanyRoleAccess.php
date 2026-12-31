<?php

namespace App\Filament\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Versi generik dari `AdminPusatAccess` (Fase 1) — dipakai override
 * `shouldRegisterNavigation()` di Resource migrasi SCM (2026-09-23), yang
 * masing-masing dibatasi role berbeda-beda (bukan cuma admin_pusat).
 */
class CompanyRoleAccess
{
    /** @param  array<int, string>  $roles */
    public static function check(array $roles): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        return $user->companyRoles()
            ->whereIn('role', $roles)
            ->where('is_active', true)
            ->exists();
    }

    /** Role Holding (penyetuju koreksi stok admin, dengan akses setara admin). */
    public static function isHolding(?User $user = null): bool
    {
        $user ??= Auth::user();

        if (! $user) {
            return false;
        }

        return $user->companyRoles()
            ->where('role', 'manajer_holding')
            ->where('is_active', true)
            ->exists();
    }

    /** Role manajemen holding: melihat dasbor konsolidasi (keuangan + SCM). */
    public static function management(): bool
    {
        return self::check(['admin_pusat', 'manajer_holding', 'owner']);
    }
}
