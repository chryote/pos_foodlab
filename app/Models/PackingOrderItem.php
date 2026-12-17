<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['packing_order_id', 'ingredient_id', 'qty_dikemas'])]
class PackingOrderItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty_dikemas' => 'decimal:4',
        ];
    }

    public function packingOrder()
    {
        return $this->belongsTo(PackingOrder::class);
    }

    public function lots()
    {
        return $this->hasMany(PackingOrderItemLot::class);
    }

    /** Kedaluwarsa terdekat di antara lot yang dikemas (null = tidak kedaluwarsa). */
    public function earliestExpiry(): ?\Illuminate\Support\Carbon
    {
        return $this->lots->pluck('expiry_date')->filter()->min();
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
