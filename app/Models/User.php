<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'username', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public static function findByLogin(string $login): ?self
    {
        $normalized = trim($login);

        if ($normalized === '') {
            return null;
        }

        return static::query()
            ->where('username', $normalized)
            ->orWhere(function ($query) use ($normalized): void {
                $query->whereNotNull('email')
                    ->where('email', $normalized);
            })
            ->first();
    }

    public function outletRoles()
    {
        return $this->hasMany(UserOutletRole::class);
    }

    public function companyRoles()
    {
        return $this->hasMany(UserCompanyRole::class);
    }

    /**
     * Outlet-outlet yang termasuk "region" SPV Regional ini (2026-09-23,
     * panel Filament kedua) — sumbernya TETAP `user_outlet_roles` (bukan
     * `user_company_roles`), karena baris itu tidak pernah dihapus saat
     * migrasi ke company_roles, dan memang lebih tepat: 1 SPV bisa
     * mencakup beberapa outlet spesifik, bukan seluruh PT Penjualan.
     */
    public function regionOutletIds()
    {
        return $this->outletRoles()
            ->where('role', 'spv_regional')
            ->where('is_active', true)
            ->pluck('outlet_id');
    }

    public function employee()
    {
        return $this->hasOne(Employee::class);
    }

    public function dailyPins(): HasMany
    {
        return $this->hasMany(EmployeeDailyPin::class);
    }

    public function todayPin(): HasOne
    {
        return $this->hasOne(EmployeeDailyPin::class)
            ->where('valid_date', now()->toDateString());
    }

    public function faceEnrollments()
    {
        return $this->hasMany(FaceEnrollment::class);
    }

    public function latestFaceEnrollment()
    {
        return $this->hasOne(FaceEnrollment::class)->latestOfMany('id');
    }

    /**
     * Gerbang akses panel Filament. Awalnya (2026-09-22) cuma Admin Pusat/
     * Manajer Holding/Owner — SPV Produksi/Packing/Pengiriman ditambahkan
     * 2026-09-23 (migrasi SCM ke Filament, lihat ProductionBatchResource/
     * PackingOrderResource/ShipmentResource/ReturnRequestResource). SPV
     * Regional ditambahkan (2026-09-23, sore) sebagai panel KEDUA — mereka
     * TETAP juga login lewat Inertia/POS (overlay di kasir, ambil kas
     * fisik, tidak berubah) — Filament ini cuma untuk approve PO/retur
     * lintas-outlet yang tidak perlu hadir fisik. Kasir POS TETAP TIDAK
     * PERNAH masuk sini — 100% Inertia.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->companyRoles()
            ->whereIn('role', ['admin_pusat', 'manajer_holding', 'owner', 'spv_produksi', 'spv_packing', 'spv_pengiriman', 'spv_regional'])
            ->where('is_active', true)
            ->exists();
    }
}
