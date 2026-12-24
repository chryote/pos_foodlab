<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Kupon pembayaran (WhatsApp gateway): kode sekali pakai yang menggantikan penuh total satu transaksi. */
#[Fillable(['code', 'status', 'nominal', 'expires_on', 'outlet_id', 'note', 'created_by', 'order_id', 'used_outlet_id', 'used_at'])]
class Coupon extends Model
{
    public const STATUSES = ['aktif' => 'Aktif', 'terpakai' => 'Terpakai', 'dibatalkan' => 'Dibatalkan'];

    protected function casts(): array
    {
        return ['nominal' => 'decimal:2', 'expires_on' => 'date', 'used_at' => 'datetime'];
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

    public function isExpired(): bool
    {
        return $this->expires_on->endOfDay()->isPast();
    }

    /** Status tampil: aktif yang sudah lewat masa berlaku disebut kedaluwarsa. */
    public function displayStatus(): string
    {
        return $this->status === 'aktif' && $this->isExpired() ? 'kedaluwarsa' : $this->status;
    }

    /** Kode tampil dengan strip: KPN-XXXX-XXXX (di basis data disimpan 8 karakter tanpa strip). */
    public function displayCode(): string
    {
        return 'KPN-'.substr($this->code, 0, 4).'-'.substr($this->code, 4, 4);
    }
}
