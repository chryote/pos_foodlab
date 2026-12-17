<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['purchase_order_id', 'ingredient_id', 'qty_diminta', 'qty_disetujui', 'unit_price'])]
class PurchaseOrderItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty_diminta' => 'decimal:4',
            'qty_disetujui' => 'decimal:4',
            'unit_price' => 'decimal:2',
        ];
    }

    /** Harga satuan dikunci saat item PO dibuat (harga serah saat itu), kecuali diisi eksplisit (mis. 0 untuk penggantian retur). */
    protected static function booted(): void
    {
        static::creating(function (self $item) {
            if ($item->unit_price === null) {
                $item->unit_price = Ingredient::whereKey($item->ingredient_id)->value('transfer_price') ?? 0;
            }
        });
    }

    /** Nilai baris = jumlah (disetujui, jika ada) × harga satuan terkunci. */
    public function lineValue(): float
    {
        return (float) ($this->qty_disetujui ?? $this->qty_diminta) * (float) $this->unit_price;
    }

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
