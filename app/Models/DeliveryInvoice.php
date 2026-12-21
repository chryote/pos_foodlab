<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

#[Fillable(['outlet_id', 'shipment_id', 'invoice_no', 'tanggal', 'status', 'validation', 'approved_by', 'approved_at', 'stock_posted_at', 'photo_paths', 'variance_note', 'responsible', 'resolution_note', 'recheck_note', 'recheck_at'])]
class DeliveryInvoice extends Model
{
    use HasDocuments;

    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'approved_at' => 'datetime',
            'stock_posted_at' => 'datetime',
            'recheck_at' => 'datetime',
            'photo_paths' => 'array',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function shipment()
    {
        return $this->belongsTo(Shipment::class);
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function items()
    {
        return $this->hasMany(DeliveryInvoiceItem::class);
    }

    /**
     * Baris yang jumlah diterimanya berbeda dari yang dikirim (di luar toleransi `config('penerimaan.tolerance')`).
     * Invoice manual tanpa pengiriman tidak punya acuan jumlah kirim, jadi tidak pernah punya selisih.
     */
    public function varianceItems(): Collection
    {
        $tolerance = (float) config('penerimaan.tolerance');

        return $this->items->filter(fn ($i) => $this->shipment_id && abs((float) $i->qty_real - (float) $i->qty_kirim) > $tolerance + 1e-9)->values();
    }

    public function hasShortage(): bool
    {
        return $this->varianceItems()->contains(fn ($i) => (float) $i->qty_real < (float) $i->qty_kirim);
    }

    public function hasExcess(): bool
    {
        return $this->varianceItems()->contains(fn ($i) => (float) $i->qty_real > (float) $i->qty_kirim);
    }

    /**
     * Perlu tinjauan Pusat: ada yang KURANG (Pusat menetapkan penanggung & tagihan), atau tidak ada acuan pengiriman
     * (input manual). Selisih LEBIH tidak menunggu siapa pun: barangnya sudah di outlet, langsung diterima dan dicatat.
     */
    public function needsReview(): bool
    {
        return ! $this->shipment_id || $this->hasShortage();
    }

    /** Nilai kekurangan (jumlah kurang × harga serah di invoice) — dasar tagihan ke PT penanggung. */
    public function shortageValue(): float
    {
        return (float) $this->varianceItems()->sum(fn ($i) => max(0.0, (float) $i->qty_kirim - (float) $i->qty_real) * (float) $i->unit_price);
    }

    /** Nilai kelebihan (jumlah lebih × harga serah) — hanya informasi. */
    public function excessValue(): float
    {
        return (float) $this->varianceItems()->sum(fn ($i) => max(0.0, (float) $i->qty_real - (float) $i->qty_kirim) * (float) $i->unit_price);
    }

    public function claim()
    {
        return $this->hasOne(ReceivingClaim::class);
    }

    /** Total tagihan invoice (harga serah × jumlah diterima). */
    public function total(): float
    {
        return (float) $this->items->sum(fn ($i) => $i->subtotal());
    }
}
