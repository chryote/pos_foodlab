<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'name', 'address', 'is_active'])]
class Outlet extends Model
{
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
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
