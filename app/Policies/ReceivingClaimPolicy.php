<?php

namespace App\Policies;

use App\Models\ReceivingClaim;
use App\Models\User;
use App\Policies\Concerns\RestrictsToAdminPusat;

/**
 * Admin Pusat: penuh. SPV Packing / SPV Pengiriman: hanya LIHAT tagihan yang dibebankan ke PT-nya
 * (`responsible` = packing / pengiriman) — tidak bisa menyelesaikan atau mengubah.
 */
class ReceivingClaimPolicy
{
    use RestrictsToAdminPusat {
        viewAny as private adminViewAny;
        view as private adminView;
    }

    /** Peran PT → nilai `responsible` yang boleh dilihatnya. */
    public const PT_ROLES = ['spv_packing' => 'packing', 'spv_pengiriman' => 'pengiriman'];

    /** @return list<string> nilai `responsible` yang boleh dilihat pengguna ini (selain sebagai Admin Pusat). */
    public static function ptResponsibles(User $user): array
    {
        return array_values(array_intersect_key(
            self::PT_ROLES,
            array_flip($user->companyRoles()->where('is_active', true)->pluck('role')->all())
        ));
    }

    public function viewAny(User $user): bool
    {
        return $this->adminViewAny($user) || self::ptResponsibles($user) !== [];
    }

    public function view(User $user, $model): bool
    {
        return $this->adminView($user, $model)
            || ($model instanceof ReceivingClaim && in_array($model->responsible, self::ptResponsibles($user), true));
    }
}
