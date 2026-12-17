<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToCompanyRoles;

class ProductionBatchPolicy
{
    use RestrictsToCompanyRoles;

    protected function allowedRoles(): array
    {
        return ['spv_produksi'];
    }
}
