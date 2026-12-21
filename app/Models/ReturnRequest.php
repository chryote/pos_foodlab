<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use App\Services\DocumentService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'outlet_id', 'delivery_invoice_id', 'type', 'note', 'photo_paths', 'status', 'requested_by', 'approved_by', 'decision_note',
    'disposition', 'disposition_by', 'disposition_at', 'disposition_note', 'replacement_po_id', 'outlet_stock_out_at',
])]
class ReturnRequest extends Model
{
    use HasDocuments;

    protected function casts(): array
    {
        return [
            'photo_paths' => 'array',
            'disposition_at' => 'datetime',
            'outlet_stock_out_at' => 'datetime',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function deliveryInvoice()
    {
        return $this->belongsTo(DeliveryInvoice::class);
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function dispositionBy()
    {
        return $this->belongsTo(User::class, 'disposition_by');
    }

    public function items()
    {
        return $this->hasMany(ReturnRequestItem::class);
    }

    public function replacementPo()
    {
        return $this->belongsTo(PurchaseOrder::class, 'replacement_po_id');
    }

    /** URL publik foto bukti (disk `public`). */
    public function photoUrls(): array
    {
        return app(DocumentService::class)->urls($this->photo_paths ?? [], disk: app(DocumentService::class)->publicDisk());
    }

    /** Nilai nota kredit: hanya untuk keputusan "kredit" (Rp0 untuk keputusan lain). */
    public function creditValue(): float
    {
        return $this->disposition === 'kredit' ? (float) $this->items->sum(fn ($i) => $i->creditValue()) : 0.0;
    }

    /** Ringkasan item untuk daftar/notifikasi, mis. "Susu UHT 2.000 ml, Cup 16 oz 10 pcs". */
    public function itemsSummary(): string
    {
        return $this->items->loadMissing('ingredient')->map(fn ($i) => $i->ingredient->name.' '
            .rtrim(rtrim(number_format((float) $i->qty, 4, ',', '.'), '0'), ',').' '.$i->ingredient->unit)->implode(', ');
    }
}
