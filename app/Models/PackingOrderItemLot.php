<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Lot gudang mana (dan berapa banyak) yang dipakai sebuah item packing — jejak kedaluwarsa ke outlet. */
#[Fillable(['packing_order_item_id', 'warehouse_stock_lot_id', 'qty', 'expiry_date'])]
class PackingOrderItemLot extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['qty' => 'decimal:4', 'expiry_date' => 'date'];
    }

    public function packingOrderItem()
    {
        return $this->belongsTo(PackingOrderItem::class);
    }

    public function lot()
    {
        return $this->belongsTo(WarehouseStockLot::class, 'warehouse_stock_lot_id');
    }
}
