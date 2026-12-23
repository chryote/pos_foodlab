<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use App\Services\DocumentService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'outlet_id',
    'shift_id',
    'company_id',
    'verified_at',
    'checked_out_at',
    'method',
    'photo_path',
    'checkout_photo_path',
    'verification_status',
    'verified_by',
    'reviewed_at',
    'review_note',
])]
class AttendanceLog extends Model
{
    use HasDocuments;

    public const STATUS_LABELS = [
        'menunggu' => 'Menunggu',
        'sesuai' => 'Sesuai',
        'tidak_sesuai' => 'Tidak Sesuai',
    ];

    public const STATUS_COLORS = [
        'menunggu' => 'warning',
        'sesuai' => 'success',
        'tidak_sesuai' => 'danger',
    ];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            if (! $log->outlet_id && ! $log->company_id) {
                throw new \RuntimeException('AttendanceLog wajib punya outlet_id (kasir) atau company_id (staf PT lain).');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function photoUrl(): ?string
    {
        return app(DocumentService::class)->url($this->photo_path);
    }

    public function checkoutPhotoUrl(): ?string
    {
        return app(DocumentService::class)->url($this->checkout_photo_path);
    }
}
