<?php

namespace App\Models;

use App\Models\Concerns\HasSharedCredential;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['erp_id', 'name', 'code', 'series', 'type', 'shared_username', 'shared_password', 'is_active'])]
#[Hidden(['shared_password', 'shared_password_encrypted'])]
class Company extends Model
{
    use HasSharedCredential;

    /**
     * Canonical company types consolidated from erp_foodlab (CompanyType enum).
     *
     * @var array<string, string>
     */
    public const TYPES = [
        'Utama' => 'Utama',
        'Packing' => 'Packing',
        'Kelengkapan' => 'Kelengkapan',
        'Sarpras' => 'Sarpras',
        'Bahan' => 'Bahan',
    ];

    /**
     * Mapping from internal POS operational roles to ERP-consolidated company types
     * (with legacy POS type names kept as fallback for backwards compatibility).
     *
     * @var array<string, list<string>>
     */
    public const OPERATIONAL_ROLE_TYPES = [
        'holding' => ['Utama', 'holding'],
        'penjualan' => ['Utama', 'penjualan'],
        'produksi' => ['Bahan', 'produksi'],
        'packing' => ['Packing', 'packing'],
        'pengiriman' => ['Kelengkapan', 'Sarpras', 'pengiriman'],
    ];

    protected function casts(): array
    {
        return [
            'erp_id' => 'integer',
            'series' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return list<string>
     */
    public static function operationalTypesFor(string $role): array
    {
        return self::OPERATIONAL_ROLE_TYPES[$role] ?? [$role];
    }

    public function scopeForOperationalRole(Builder $query, string $role): Builder
    {
        return $query->whereIn('type', self::operationalTypesFor($role));
    }

    public static function idForOperationalRole(string $role): ?int
    {
        $id = static::query()->forOperationalRole($role)->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    public static function firstForOperationalRole(string $role): ?self
    {
        return static::query()->forOperationalRole($role)->orderBy('id')->first();
    }

    public function matchesOperationalRole(string $role): bool
    {
        return in_array((string) $this->type, self::operationalTypesFor($role), true);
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
