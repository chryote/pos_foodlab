<?php

namespace App\Policies\Concerns;

use App\Models\User;

/**
 * Dipakai 4 Policy Resource Filament yang cuma boleh diakses admin_pusat
 * (Pegawai/Penggajian/Kas/Invoice) — manajer_holding/owner cuma boleh
 * Laporan Keuangan & Dashboard (read-only), sesuai keputusan migrasi
 * Filament yang sempat tertinggal & baru dibereskan 2026-09-22.
 */
trait RestrictsToAdminPusat
{
    protected function isAdminPusat(User $user): bool
    {
        return $user->companyRoles()
            ->whereIn('role', ['admin_pusat', 'manajer_holding'])
            ->where('is_active', true)
            ->exists();
    }

    public function viewAny(User $user): bool
    {
        return $this->isAdminPusat($user);
    }

    public function view(User $user, $model): bool
    {
        return $this->isAdminPusat($user);
    }

    public function create(User $user): bool
    {
        return $this->isAdminPusat($user);
    }

    public function update(User $user, $model): bool
    {
        return $this->isAdminPusat($user);
    }

    public function delete(User $user, $model): bool
    {
        return $this->isAdminPusat($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->isAdminPusat($user);
    }
}
