<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'kasir_id', 'modal_awal', 'opened_at', 'closed_at', 'kas_fisik', 'selisih', 'status'])]
class Shift extends Model
{
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'modal_awal' => 'decimal:2',
            'kas_fisik' => 'decimal:2',
            'selisih' => 'decimal:2',
        ];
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
