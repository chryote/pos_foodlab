<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Lot stok gudang PT Produksi — satuan FEFO & pelacakan kedaluwarsa. */
#[Fillable(['company_id', 'ingredient_id', 'production_batch_id', 'lot_no', 'source', 'expiry_date', 'qty_received', 'qty_remaining', 'received_at'])]
class WarehouseStockLot extends Model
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

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function productionBatch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }

    /** Selisih hari ke kedaluwarsa (negatif = sudah lewat); null bila tidak kedaluwarsa. */
    public function daysToExpiry(): ?int
    {
        return $this->expiry_date ? (int) now()->startOfDay()->diffInDays($this->expiry_date, false) : null;
    }
}
