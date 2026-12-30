<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Kupon pembayaran (WhatsApp gateway): kode yang menggantikan penuh total transaksi sesuai kuota pakai dan batas menu. */
#[Fillable(['code', 'status', 'is_daily', 'is_active', 'usage_limit', 'used_count', 'max_items', 'expires_on', 'outlet_id', 'employee_id', 'note', 'created_by', 'order_id', 'used_outlet_id', 'used_at'])]
class Coupon extends Model
{
    public const STATUSES = ['aktif' => 'Aktif', 'terpakai' => 'Terpakai', 'dibatalkan' => 'Dibatalkan'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_daily' => false,
        'is_active' => true,
        'used_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_daily' => 'boolean',
            'is_active' => 'boolean',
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

    public function employee()
    {
        return $this->belongsTo(Employee::class);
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
        if ($this->is_daily || $this->expires_on === null) {
            return false;
        }

        return $this->expires_on->endOfDay()->isPast();
    }

    public function dailyUsedCount(?CarbonInterface $date = null): int
    {
        if ($date === null && array_key_exists('today_used_count', $this->attributes)) {
            return (int) $this->attributes['today_used_count'];
        }

        $targetDate = ($date ?? now())->toDateString();

        return $this->orders()
            ->where('status', '!=', 'dibatalkan')
            ->whereDate('created_at', $targetDate)
            ->count();
    }

    public function hasRemainingUses(?CarbonInterface $date = null): bool
    {
        if ($this->usage_limit === null) {
            return true;
        }

        if ($this->is_daily) {
            return $this->dailyUsedCount($date) < $this->usage_limit;
        }

        return $this->used_count < $this->usage_limit;
    }

    public function remainingUses(?CarbonInterface $date = null): ?int
    {
        if ($this->usage_limit === null) {
            return null;
        }

        $used = $this->is_daily ? $this->dailyUsedCount($date) : $this->used_count;

        return max(0, $this->usage_limit - $used);
    }

    public function displayUsage(): string
    {
        if ($this->is_daily) {
            $usedToday = $this->dailyUsedCount();

            return $this->usage_limit === null
                ? "{$usedToday} / ∞ per hari"
                : "{$usedToday} / {$this->usage_limit} per hari";
        }

        return $this->usage_limit === null
            ? "{$this->used_count} / ∞"
            : "{$this->used_count} / {$this->usage_limit}";
    }

    /** Status tampil: aktif yang sudah habis kuota disebut terpakai, yang dinonaktifkan disebut nonaktif, yang lewat masa berlaku disebut kedaluwarsa. */
    public function displayStatus(): string
    {
        if ($this->status === 'dibatalkan') {
            return 'dibatalkan';
        }

        if (! $this->is_active) {
            return 'nonaktif';
        }

        if ($this->is_daily) {
            return 'aktif';
        }

        if ($this->status === 'terpakai' || ! $this->hasRemainingUses()) {
            return 'terpakai';
        }

        return $this->isExpired() ? 'kedaluwarsa' : 'aktif';
    }

    /** Kode tampil 4 digit angka (atau KPN-XXXX-XXXX untuk kupon 8 karakter lama). */
    public function displayCode(): string
    {
        if (preg_match('/^\d{4}$/', $this->code) === 1 || strlen($this->code) <= 4) {
            return $this->code;
        }

        return 'KPN-'.substr($this->code, 0, 4).'-'.substr($this->code, 4, 4);
    }
}
