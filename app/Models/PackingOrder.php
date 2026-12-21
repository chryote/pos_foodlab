<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

#[Fillable(['production_batch_id', 'status', 'packed_by', 'qc_by', 'qc_note', 'packed_at', 'qc_fail_reason', 'qc_failed_at', 'repack_count', 'disposition', 'disposition_by', 'disposition_at', 'disposition_note', 'shortfall_reason', 'shortfall_note', 'qc_passed_at', 'qc_checklist', 'qc_photo_paths', 'qc_fail_photo_paths', 'handover_note', 'box_count', 'qc_addenda', 'qc_history'])]
class PackingOrder extends Model
{
    use HasDocuments;

    protected function casts(): array
    {
        return [
            'packed_at' => 'datetime',
            'qc_failed_at' => 'datetime',
            'qc_passed_at' => 'datetime',
            'qc_checklist' => 'array',
            'qc_photo_paths' => 'array',
            'qc_fail_photo_paths' => 'array',
            'qc_addenda' => 'array',
            'qc_history' => 'array',
            'disposition_at' => 'datetime',
        ];
    }

    public function productionBatch()
    {
        return $this->belongsTo(ProductionBatch::class);
    }

    public function packedBy()
    {
        return $this->belongsTo(User::class, 'packed_by');
    }

    public function qcBy()
    {
        return $this->belongsTo(User::class, 'qc_by');
    }

    public function dispositionBy()
    {
        return $this->belongsTo(User::class, 'disposition_by');
    }

    public function items()
    {
        return $this->hasMany(PackingOrderItem::class);
    }

    public function shipment()
    {
        return $this->hasOne(Shipment::class);
    }

    /** Sejak kapan paket menunggu tindakan pada status sekarang (null bila tidak sedang menunggu siapa pun). */
    public function waitingSince(): ?Carbon
    {
        return match ($this->status) {
            'menunggu' => $this->created_at,
            'dikemas' => $this->packed_at ?? $this->updated_at,
            'qc_gagal' => $this->qc_failed_at ?? $this->updated_at,
            'qc_lolos' => $this->qc_passed_at ?? $this->updated_at,
            default => null,
        };
    }

    /** Batas waktu (jam) tindakan berikutnya — `config/tasks.php` → sla_hours. */
    public function slaHours(): int
    {
        $key = ['menunggu' => 'pack_pending', 'dikemas' => 'qc_pending', 'qc_gagal' => 'qc_failed', 'qc_lolos' => 'ship_ready'][$this->status] ?? null;

        return $key ? (int) config("tasks.sla_hours.$key") : 0;
    }

    public function isOverdue(): bool
    {
        $since = $this->waitingSince();

        return $since !== null && $this->slaHours() > 0 && $since->diffInHours(now()) >= $this->slaHours();
    }

    /** Tindakan berikutnya, dalam bahasa kerja SPV Packing. */
    public function nextActionLabel(): string
    {
        return [
            'menunggu' => 'catat hasil kemas',
            'dikemas' => 'periksa QC',
            'qc_gagal' => 'putuskan: kemas ulang atau musnahkan',
            'qc_lolos' => 'menunggu diambil PT Pengiriman',
        ][$this->status] ?? '—';
    }
}
