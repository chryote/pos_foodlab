<?php

namespace App\Policies;

use App\Policies\Concerns\RestrictsToAdminPusat;

class DeliveryInvoicePolicy
{
    use RestrictsToAdminPusat;
}
