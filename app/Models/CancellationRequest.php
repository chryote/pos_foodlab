<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['order_id', 'requested_by', 'note', 'status', 'approved_by', 'decision_note', 'requested_at', 'resolved_at', 'acknowledged_at'])]
class CancellationRequest extends Model
{
    public $timestamps = false;

    public const STATUSES = [
        'menunggu' => 'Menunggu',
        'disetujui' => 'Disetujui',
        'ditolak' => 'Ditolak',
    ];

    /**
     * Lencana di layar kasir: permintaan yang masih menunggu (kuning) dan keputusan Admin yang belum dilihat kasir —
     * disetujui (hijau) atau ditolak. Hanya permintaan hari ini di outlet ini.
     *
     * @return array{pending:int, approved:int, rejected:int}
     */
    public static function badgeFor(int $outletId): array
    {
        $base = fn () => static::whereHas('order', fn ($q) => $q->where('outlet_id', $outletId))->whereDate('requested_at', today());

        return [
            'pending' => $base()->where('status', 'menunggu')->count(),
            'approved' => $base()->where('status', 'disetujui')->whereNull('acknowledged_at')->count(),
            'rejected' => $base()->where('status', 'ditolak')->whereNull('acknowledged_at')->count(),
        ];
    }

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
