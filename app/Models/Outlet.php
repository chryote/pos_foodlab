<?php

namespace App\Models;

use App\Models\Concerns\HasSharedCredential;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

#[Fillable(['erp_id', 'company_id', 'brand_id', 'code', 'name', 'address', 'area', 'city_id', 'city_name', 'modal_awal', 'shared_username', 'shared_password', 'is_active'])]
#[Hidden(['shared_password', 'shared_password_encrypted', 'pin_hash', 'pin_encrypted'])]
class Outlet extends Model
{
    use HasSharedCredential;

    protected function casts(): array
    {
        return [
            'erp_id' => 'integer',
            'brand_id' => 'integer',
            'city_id' => 'integer',
            'modal_awal' => 'decimal:2',
            'is_active' => 'boolean',
            'pin_encrypted' => 'encrypted',
            'pin_updated_at' => 'datetime',
        ];
    }

    public function getPinAttribute(): ?string
    {
        return $this->pin_encrypted;
    }

    public function setOutletPin(string $pin): void
    {
        $normalized = trim($pin);

        $this->forceFill([
            'pin_hash' => Hash::make($normalized),
            'pin_encrypted' => $normalized,
            'pin_updated_at' => now(),
        ])->save();
    }

    public function rotateOutletPin(): string
    {
        $pin = (string) random_int(100000, 999999);
        $this->setOutletPin($pin);

        return $pin;
    }

    public function verifyOutletPin(string $pin): bool
    {
        return filled($this->pin_hash) && Hash::check(trim($pin), $this->pin_hash);
    }

    public static function resolveForPos(?Request $request = null): self
    {
        $request ??= request();
        $hasSession = $request->hasSession();
        $outletId = $hasSession ? $request->session()->get('pos_outlet_id') : null;

        if ($outletId && ($outlet = static::find($outletId))) {
            return $outlet;
        }

        if (Auth::check()) {
            $roleOutletId = UserOutletRole::where('user_id', Auth::id())
                ->whereIn('role', ['kasir', 'barista'])
                ->where('is_active', true)
                ->orderBy('outlet_id')
                ->value('outlet_id');

            if ($roleOutletId && ($outlet = static::find($roleOutletId))) {
                return $outlet;
            }
        }

        if ($hasSession && ($spvUserId = $request->session()->get('spv_session.user_id'))) {
            $spvOutletId = UserOutletRole::where('user_id', $spvUserId)
                ->where('role', 'spv_regional')
                ->where('is_active', true)
                ->orderBy('outlet_id')
                ->value('outlet_id');

            if ($spvOutletId && ($outlet = static::find($spvOutletId))) {
                return $outlet;
            }
        }

        abort(403, 'Outlet POS tidak teridentifikasi untuk sesi ini.');
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function userRoles()
    {
        return $this->hasMany(UserOutletRole::class);
    }

    public function shifts()
    {
        return $this->hasMany(Shift::class);
    }

    public function ingredientStocks()
    {
        return $this->hasMany(IngredientStock::class);
    }

    public function deliveryInvoices()
    {
        return $this->hasMany(DeliveryInvoice::class);
    }

    public function closingStocks()
    {
        return $this->hasMany(ClosingStock::class);
    }

    public function weatherLogs()
    {
        return $this->hasMany(WeatherLog::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function dailyCredentials()
    {
        return $this->hasMany(DailyCredential::class);
    }

    public function stockThresholds()
    {
        return $this->hasMany(StockThreshold::class);
    }

    public function purchaseOrders()
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function shipments()
    {
        return $this->hasMany(Shipment::class);
    }

    public function returnRequests()
    {
        return $this->hasMany(ReturnRequest::class);
    }

    public function posStatus()
    {
        return $this->hasOne(OutletPosStatus::class);
    }

    public function offlineIncidents()
    {
        return $this->hasMany(OutletOfflineIncident::class);
    }
}
