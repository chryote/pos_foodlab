<?php

namespace App\Http\Controllers\Pos\Concerns;

use App\Models\Outlet;

/**
 * Outlet aktif untuk sesi POS: diambil dari session (`pos_outlet_id` yang
 * ditetapkan saat login kredensial harian / SPV) atau dari peran kasir aktif
 * pengguna yang sedang login.
 */
trait ResolvesCurrentOutlet
{
    protected function currentOutlet(): Outlet
    {
        return Outlet::resolveForPos(request());
    }
}
