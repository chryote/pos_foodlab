<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @deprecated Device-provisioning is deprecated; retained only for historical schema compatibility.
 */
#[Fillable(['outlet_id', 'company_id', 'device_token', 'provisioned_by', 'provisioned_at', 'status'])]
class DeviceProvisioning extends Model
{
    protected static function booted(): void
    {
        static::creating(function (self $provisioning) {
            if (! $provisioning->outlet_id && ! $provisioning->company_id) {
                throw new \RuntimeException('DeviceProvisioning wajib punya outlet_id (POS) atau company_id (staf PT lain).');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'provisioned_at' => 'datetime',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function provisionedBy()
    {
        return $this->belongsTo(User::class, 'provisioned_by');
    }
}
