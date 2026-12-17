<?php

namespace App\Http\Controllers\Scm\Concerns;

use App\Models\Company;
use Illuminate\Http\Request;

/**
 * @deprecated Device-provisioning is deprecated; company context is resolved from authenticated user roles.
 */
trait ResolvesCurrentCompanyDevice
{
    protected function currentCompany(Request $request): Company
    {
        // Login terbuka masa review: tanpa token perangkat PT belum diketahui → Company kosong (id null) sampai kredensial
        // diverifikasi dan PT ditentukan dari akun.
        return $request->attributes->get('companyDeviceProvisioning')?->company ?? new Company(['name' => 'CBMS']);
    }
}
