<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

#[Fillable(['outlet_id', 'po_no', 'status', 'source', 'parent_po_id', 'approved_by', 'approved_at', 'decision_note'])]
class PurchaseOrder extends Model
{
    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function items()
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /** Batch AKTIF (diproses/selesai) — batch yang dibatalkan/dimusnahkan diabaikan. */
    public function productionBatch()
    {
        return $this->hasOne(ProductionBatch::class)->whereIn('status', ['diproses', 'selesai']);
    }

    public function productionBatches()
    {
        return $this->hasMany(ProductionBatch::class);
    }

    /** PO asal bila ini PO susulan kekurangan produksi (source = susulan). */
    public function parentPo()
    {
        return $this->belongsTo(PurchaseOrder::class, 'parent_po_id');
    }

    /** PO susulan yang lahir dari kekurangan produksi PO ini. */
    public function backorders()
    {
        return $this->hasMany(PurchaseOrder::class, 'parent_po_id');
    }

    /** Retur barang rusak yang melahirkan PO pengganti ini (source = retur). */
    public function returnRequest()
    {
        return $this->hasOne(ReturnRequest::class, 'replacement_po_id');
    }

    /** Nilai PO (estimasi, harga serah terkunci per item). */
    public function estimatedValue(): float
    {
        return (float) $this->items->sum(fn ($i) => $i->lineValue());
    }

    /** Nomor PO berikutnya (PO-YYYYMMDD-nnnn), unik. */
    public static function generatePoNo(): string
    {
        $date = now()->format('Ymd');

        return Cache::lock("po_no_seq_{$date}", 5)->block(3, function () use ($date): string {
            $n = static::whereDate('created_at', now()->toDateString())->count();

            do {
                $n++;
                $poNo = sprintf('PO-%s-%04d', $date, $n);
            } while (static::where('po_no', $poNo)->exists());

            return $poNo;
        });
    }

    /** PO yang batch sebelumnya dimusnahkan (gagal QC) dan harus diproduksi ulang. */
    public function isRework(): bool
    {
        return $this->productionBatches()->where('status', 'dimusnahkan')->exists();
    }

    /** Sejak kapan PO ini menunggu produksi (persetujuan, atau waktu batch terakhir gugur). */
    public function readySince(): Carbon
    {
        $dropped = $this->productionBatches()->whereIn('status', ['dibatalkan', 'dimusnahkan'])
            ->get()->map(fn ($b) => $b->cancelled_at ?? $b->updated_at)->max();

        return collect([$this->approved_at, $dropped])->filter()->max() ?? $this->created_at;
    }
}
