<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat insiden offline & sinkronisasi POS per outlet untuk audit manusia dan analisis agentic coder.
 */
#[Fillable([
    'outlet_id',
    'user_id',
    'event_type',
    'started_at',
    'resolved_at',
    'duration_seconds',
    'offline_orders_count',
    'synced_orders_count',
    'failed_orders_count',
    'warnings_count',
    'client_info',
    'details',
    'created_at',
])]
class OutletOfflineIncident extends Model
{
    public $timestamps = false;

    public const EVENT_LABELS = [
        'offline_detected' => 'Terputus (Heartbeat Stale)',
        'back_online' => 'Kembali Online',
        'sync_completed' => 'Sinkronisasi Sukses',
        'sync_warning' => 'Sinkronisasi Dengan Peringatan',
        'sync_failed' => 'Sinkronisasi Gagal Sebagian/Penuh',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'resolved_at' => 'datetime',
            'duration_seconds' => 'integer',
            'offline_orders_count' => 'integer',
            'synced_orders_count' => 'integer',
            'failed_orders_count' => 'integer',
            'warnings_count' => 'integer',
            'client_info' => 'array',
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
