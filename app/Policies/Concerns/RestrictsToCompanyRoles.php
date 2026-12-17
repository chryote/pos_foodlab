<?php

namespace App\Policies\Concerns;

use App\Models\User;

/**
 * Versi generik dari `RestrictsToAdminPusat` (Fase 1, 2026-09-22) — dipakai
 * Policy migrasi SCM ke Filament (2026-09-23, SPV Produksi/Packing/
 * Pengiriman) yang masing-masing dibatasi role BERBEDA (bukan admin_pusat
 * semua), dan `ReturnRequestPolicy` butuh 2 role sekaligus (spv_produksi
 * ATAU spv_pengiriman). Subclass cuma perlu isi `allowedRoles()`.
 */
trait RestrictsToCompanyRoles
{
    /** @return array<int, string> */
    abstract protected function allowedRoles(): array;

    protected function userHasAllowedRole(User $user): bool
    {
        return $user->companyRoles()
            ->whereIn('role', $this->allowedRoles())
            ->where('is_active', true)
            ->exists();
    }

    public function viewAny(User $user): bool
    {
        return $this->userHasAllowedRole($user);
    }

    public function view(User $user, $model): bool
    {
        return $this->userHasAllowedRole($user);
    }
}
