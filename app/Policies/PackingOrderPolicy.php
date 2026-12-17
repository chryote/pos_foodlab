<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToCompanyRoles;

class PackingOrderPolicy
{
    use RestrictsToCompanyRoles;

    protected function allowedRoles(): array
    {
        return ['spv_packing'];
    }
}
