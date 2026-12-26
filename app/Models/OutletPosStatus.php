<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Status konektivitas POS terkini per outlet (1 baris per outlet) untuk detektor offline di /admin.
 */
#[Fillable([
    'outlet_id',
    'kasir_id',
    'last_seen_at',
    'last_online_at',
    'last_offline_started_at',
    'last_synced_at',
    'pending_offline_count',
    'failed_offline_count',
    'last_error',
    'last_ip',
    'client_info',
    'last_sync_summary',
])]
class OutletPosStatus extends Model
{
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'last_online_at' => 'datetime',
            'last_offline_started_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'pending_offline_count' => 'integer',
            'failed_offline_count' => 'integer',
            'client_info' => 'array',
            'last_sync_summary' => 'array',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function kasir(): BelongsTo
    {
        return $this->belongsTo(User::class, 'kasir_id');
    }
}
