<?php

namespace App\Models;

use App\Models\Concerns\HasSharedCredential;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

#[Fillable(['company_id', 'name', 'address', 'modal_awal', 'shared_username', 'shared_password', 'is_active'])]
#[Hidden(['shared_password'])]
class Outlet extends Model
{
    use HasSharedCredential;

    protected function casts(): array
    {
        return [
            'modal_awal' => 'decimal:2',
            'is_active' => 'boolean',
            'shared_password' => 'hashed',
        ];
    }

    public static function resolveForPos(?Request $request = null): self
    {
        $request ??= request();
        $outletId = $request->session()->get('pos_outlet_id');

        if ($outletId && ($outlet = static::find($outletId))) {
            return $outlet;
        }

        if (Auth::check()) {
            $roleOutletId = UserOutletRole::where('user_id', Auth::id())
                ->where('role', 'kasir')
                ->where('is_active', true)
                ->orderBy('outlet_id')
                ->value('outlet_id');

            if ($roleOutletId && ($outlet = static::find($roleOutletId))) {
                return $outlet;
            }
        }

        if ($spvUserId = $request->session()->get('spv_session.user_id')) {
            $spvOutletId = UserOutletRole::where('user_id', $spvUserId)
                ->where('role', 'spv_regional')
                ->where('is_active', true)
                ->orderBy('outlet_id')
                ->value('outlet_id');

            if ($spvOutletId && ($outlet = static::find($spvOutletId))) {
                return $outlet;
            }
        }

        return static::firstOrFail();
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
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
}
