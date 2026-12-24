<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'shift_id', 'kasir_id', 'invoice_no', 'queue_no', 'total', 'payment_method', 'coupon_id', 'status', 'created_at'])]
class Order extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Jumlah pesanan yang masih dibuat (status `diproses`) hari ini di satu outlet: angka lencana tombol Antrian.
     * Cakupannya sama dengan halaman Antrian (hari ini, per outlet); `siap`/`diambil`/`dibatalkan` tidak dihitung.
     */
    public static function activeQueueCount(int $outletId): int
    {
        return static::where('outlet_id', $outletId)
            ->whereDate('created_at', today())
            ->where('status', 'diproses')
            ->count();
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function kasir()
    {
        return $this->belongsTo(User::class, 'kasir_id');
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function cancellationRequests()
    {
        return $this->hasMany(CancellationRequest::class);
    }

    public function cancellationRequest()
    {
        return $this->hasOne(CancellationRequest::class)->latestOfMany('requested_at');
    }
}
