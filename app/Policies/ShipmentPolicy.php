<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToCompanyRoles;

class ShipmentPolicy
{
    use RestrictsToCompanyRoles;

    protected function allowedRoles(): array
    {
        return ['spv_pengiriman'];
    }
}
