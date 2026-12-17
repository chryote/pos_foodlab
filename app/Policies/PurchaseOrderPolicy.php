<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToCompanyRoles;

class PurchaseOrderPolicy
{
    use RestrictsToCompanyRoles;

    protected function allowedRoles(): array
    {
        return ['spv_regional'];
    }
}
