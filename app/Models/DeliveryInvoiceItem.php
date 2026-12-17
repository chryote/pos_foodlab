<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['delivery_invoice_id', 'ingredient_id', 'qty_kirim', 'qty_real', 'qty_posted', 'unit_price', 'variance_reason'])]
class DeliveryInvoiceItem extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty_kirim' => 'decimal:4',
            'qty_real' => 'decimal:4',
            'qty_posted' => 'decimal:4',
            'unit_price' => 'decimal:2',
        ];
    }

    /**
     * Harga satuan dikunci saat item invoice dibuat: harga item yang sama di PO asal (bila invoice
     * tertaut pengiriman SCM — penggantian retur otomatis Rp0), jika tidak harga serah saat ini.
     */
    protected static function booted(): void
    {
        static::creating(function (self $item) {
            if ($item->unit_price !== null) {
                return;
            }

            $po = DeliveryInvoice::with('shipment.packingOrder.productionBatch.purchaseOrder.items')
                ->find($item->delivery_invoice_id)?->shipment?->packingOrder?->productionBatch?->purchaseOrder;
            $poItem = $po?->items->firstWhere('ingredient_id', $item->ingredient_id);

            $item->unit_price = $poItem?->unit_price ?? Ingredient::whereKey($item->ingredient_id)->value('transfer_price') ?? 0;
        });
    }

    /** Selisih diterima − dikirim (negatif = kurang, positif = lebih). */
    public function variance(): float
    {
        return round((float) $this->qty_real - (float) $this->qty_kirim, 4);
    }

    /** Nilai yang ditagihkan = jumlah yang benar-benar diterima outlet × harga satuan. */
    public function subtotal(): float
    {
        return (float) $this->qty_real * (float) $this->unit_price;
    }

    public function deliveryInvoice()
    {
        return $this->belongsTo(DeliveryInvoice::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
