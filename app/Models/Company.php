<?php

namespace App\Models;

use App\Models\Concerns\HasSharedCredential;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'code', 'type', 'shared_username', 'shared_password', 'is_active'])]
#[Hidden(['shared_password'])]
class Company extends Model
{
    use HasSharedCredential;

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'shared_password' => 'hashed',
        ];
    }

    public function outlets()
    {
        return $this->hasMany(Outlet::class);
    }

    public function userRoles()
    {
        return $this->hasMany(UserCompanyRole::class);
    }

    public function warehouseStocks()
    {
        return $this->hasMany(WarehouseStock::class);
    }

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }

    public function payrollPeriods()
    {
        return $this->hasMany(PayrollPeriod::class);
    }
}
