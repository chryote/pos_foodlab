<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToAdminPusat;

class EmployeePolicy
{
    use RestrictsToAdminPusat;
}
