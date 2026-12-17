<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToAdminPusat;

class PayrollPeriodPolicy
{
    use RestrictsToAdminPusat;
}
