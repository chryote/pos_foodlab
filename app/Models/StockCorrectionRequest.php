<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'request_no',
    'outlet_id',
    'requested_by',
    'reason',
    'invoice_code',
    'delivery_invoice_id',
    'note',
    'status',
    'reviewed_by',
    'reviewed_at',
    'review_note',
    'idempotency_key',
])]
class StockCorrectionRequest extends Model
{
    public const STATUSES = [
        'menunggu' => 'Menunggu Persetujuan',
        'disetujui' => 'Disetujui',
        'ditolak' => 'Ditolak',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function deliveryInvoice(): BelongsTo
    {
        return $this->belongsTo(DeliveryInvoice::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockCorrectionRequestItem::class)->orderBy('id');
    }
}
