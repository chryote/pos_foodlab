<?php

namespace App\Http\Controllers\Pos\Concerns;

use App\Models\Outlet;

/**
 * Outlet aktif = outlet milik device yang sedang dipakai. Middleware
 * `device.provisioned` mengisi `device_outlet_id` dari token device (cookie/
 * query) — jadi tiap tablet otomatis bekerja di outletnya sendiri.
 *
 * Fallback ke outlet pertama hanya untuk route di luar gate device (mis.
 * layar TV publik tanpa `?outlet=`), sama seperti perilaku saat pilot 1 outlet.
 */
trait ResolvesCurrentOutlet
{
    protected function currentOutlet(): Outlet
    {
        $outletId = request()->attributes->get('device_outlet_id');

        return $outletId ? Outlet::findOrFail($outletId) : Outlet::firstOrFail();
    }
}
