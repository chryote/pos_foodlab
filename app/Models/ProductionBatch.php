<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['purchase_order_id', 'batch_no', 'kind', 'plan_items', 'status', 'produced_by', 'started_at', 'finished_at', 'cancel_reason', 'cancel_note', 'cancelled_by', 'cancelled_at', 'shortfall_reason', 'shortfall_note'])]
class ProductionBatch extends Model
{
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'plan_items' => 'array',
        ];
    }

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function producedBy()
    {
        return $this->belongsTo(User::class, 'produced_by');
    }

    public function items()
    {
        return $this->hasMany(ProductionBatchItem::class);
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Batch masih aktif (belum dibatalkan/dimusnahkan). */
    public function isActive(): bool
    {
        return in_array($this->status, ['diproses', 'selesai'], true);
    }

    public function packingOrder()
    {
        return $this->hasOne(PackingOrder::class);
    }

    /**
     * Batch yang menunggu dikemas: selesai, belum punya packing order, dan BUKAN produksi stok
     * (hasil batch stok masuk gudang, tidak pernah dikemas).
     */
    public function scopeAwaitingPacking($query)
    {
        return $query->where('status', 'selesai')->where('kind', '!=', 'stok')->whereDoesntHave('packingOrder');
    }
}
