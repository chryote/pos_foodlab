<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Kupon pembayaran (WhatsApp gateway): kode yang menggantikan penuh total transaksi sesuai kuota pakai dan batas menu. */
#[Fillable(['code', 'status', 'usage_limit', 'used_count', 'max_items', 'expires_on', 'outlet_id', 'note', 'created_by', 'order_id', 'used_outlet_id', 'used_at'])]
class Coupon extends Model
{
    public const STATUSES = ['aktif' => 'Aktif', 'terpakai' => 'Terpakai', 'dibatalkan' => 'Dibatalkan'];

    protected function casts(): array
    {
        return [
            'usage_limit' => 'integer',
            'used_count' => 'integer',
            'max_items' => 'integer',
            'expires_on' => 'date',
            'used_at' => 'datetime',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function usedOutlet()
    {
        return $this->belongsTo(Outlet::class, 'used_outlet_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_on->endOfDay()->isPast();
    }

    public function hasRemainingUses(): bool
    {
        return $this->usage_limit === null || $this->used_count < $this->usage_limit;
    }

    public function remainingUses(): ?int
    {
        return $this->usage_limit === null ? null : max(0, $this->usage_limit - $this->used_count);
    }

    public function displayUsage(): string
    {
        return $this->usage_limit === null
            ? "{$this->used_count} / ∞"
            : "{$this->used_count} / {$this->usage_limit}";
    }

    /** Status tampil: aktif yang sudah habis kuota disebut terpakai, yang lewat masa berlaku disebut kedaluwarsa. */
    public function displayStatus(): string
    {
        if ($this->status === 'dibatalkan') {
            return 'dibatalkan';
        }

        if ($this->status === 'terpakai' || ! $this->hasRemainingUses()) {
            return 'terpakai';
        }

        return $this->isExpired() ? 'kedaluwarsa' : 'aktif';
    }

    /** Kode tampil dengan strip: KPN-XXXX-XXXX (di basis data disimpan 8 karakter tanpa strip). */
    public function displayCode(): string
    {
        return 'KPN-'.substr($this->code, 0, 4).'-'.substr($this->code, 4, 4);
    }
}
