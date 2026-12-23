<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'kasir_id', 'modal_awal', 'opened_at', 'closed_at', 'kas_fisik', 'modal_berikutnya', 'selisih', 'status'])]
class Shift extends Model
{
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'modal_awal' => 'decimal:2',
            'kas_fisik' => 'decimal:2',
            'modal_berikutnya' => 'decimal:2',
            'selisih' => 'decimal:2',
        ];
    }

    /**
     * Modal yang ditinggal di laci untuk shift berikutnya (fallback ke modal_awal untuk shift lama).
     */
    public function retainedModal(): float
    {
        return (float) ($this->modal_berikutnya ?? $this->modal_awal);
    }

    /**
     * Setoran tunai yang diambil dari laci = kas fisik dikurangi modal yang ditinggal.
     */
    public function setoranAmount(): ?float
    {
        if ($this->kas_fisik === null) {
            return null;
        }

        return (float) $this->kas_fisik - $this->retainedModal();
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function kasir()
    {
        return $this->belongsTo(User::class, 'kasir_id');
    }

    public function checklists()
    {
        return $this->hasMany(ShiftChecklist::class);
    }

    public function staff()
    {
        return $this->hasMany(ShiftStaff::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function cashHandover()
    {
        return $this->belongsToMany(CashHandover::class, 'cash_handover_shifts');
    }
}
