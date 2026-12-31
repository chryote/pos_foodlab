<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToCompanyRoles;

class PurchaseOrderPolicy
{
    use RestrictsToCompanyRoles;

    protected function allowedRoles(): array
    {
        return ['admin_pusat', 'manajer_holding'];
    }
}
