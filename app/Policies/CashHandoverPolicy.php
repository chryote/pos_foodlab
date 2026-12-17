<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToAdminPusat;

class CashHandoverPolicy
{
    use RestrictsToAdminPusat;
}
