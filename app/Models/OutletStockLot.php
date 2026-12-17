<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Lot stok outlet (item berkedaluwarsa) — satuan FEFO, pembuangan, dan telusur ke lot gudang asal. */
#[Fillable(['outlet_id', 'ingredient_id', 'lot_no', 'source', 'expiry_date', 'qty_received', 'qty_remaining', 'warehouse_stock_lot_id', 'delivery_invoice_id', 'received_at'])]
class OutletStockLot extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date',
            'received_at' => 'datetime',
            'qty_received' => 'decimal:4',
            'qty_remaining' => 'decimal:4',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function warehouseLot()
    {
        return $this->belongsTo(WarehouseStockLot::class, 'warehouse_stock_lot_id');
    }

    /** Selisih hari ke kedaluwarsa (negatif = sudah lewat); null bila tidak kedaluwarsa. */
    public function daysToExpiry(): ?int
    {
        return $this->expiry_date ? (int) now()->startOfDay()->diffInDays($this->expiry_date, false) : null;
    }
}
