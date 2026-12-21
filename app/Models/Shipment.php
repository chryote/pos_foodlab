<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

#[Fillable(['packing_order_id', 'outlet_id', 'vendor_logistik', 'tracking_no', 'boxes_picked', 'status', 'shipped_by', 'shipped_at', 'delivered_at', 'delivered_by', 'delivered_source', 'delivered_note', 'delivered_photo_paths'])]
class Shipment extends Model
{
    use HasDocuments;

    protected function casts(): array
    {
        return [
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'delivered_photo_paths' => 'array',
        ];
    }

    public function packingOrder()
    {
        return $this->belongsTo(PackingOrder::class);
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function shippedBy()
    {
        return $this->belongsTo(User::class, 'shipped_by');
    }

    public function deliveredBy()
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    public function incidents()
    {
        return $this->hasMany(ShipmentIncident::class);
    }

    /** Sejak kapan di jalan (null bila sudah tiba). */
    public function inTransitSince(): ?Carbon
    {
        return $this->status === 'dalam_perjalanan' ? $this->shipped_at : null;
    }

    public function isLate(): bool
    {
        $since = $this->inTransitSince();

        return $since !== null && $since->diffInHours(now()) >= (int) config('shipping.transit_sla_hours');
    }

    public function deliveryInvoice()
    {
        return $this->hasOne(DeliveryInvoice::class);
    }
}
