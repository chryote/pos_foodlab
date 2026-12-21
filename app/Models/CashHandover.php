<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'spv_id', 'total_kas_fisik', 'expected_amount', 'taken_note', 'status', 'taken_at', 'deposited_at', 'confirmed_by', 'confirmed_at', 'received_amount', 'variance_note', 'proof_path'])]
class CashHandover extends Model
{
    use HasDocuments;

    protected function casts(): array
    {
        return [
            'total_kas_fisik' => 'decimal:2',
            'expected_amount' => 'decimal:2',
            'received_amount' => 'decimal:2',
            'taken_at' => 'datetime',
            'deposited_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function spv()
    {
        return $this->belongsTo(User::class, 'spv_id');
    }

    public function confirmedBy()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** Selisih jumlah diterima dibanding jumlah diambil (negatif = kurang); null bila belum dikonfirmasi. */
    public function variance(): ?float
    {
        return $this->received_amount === null ? null : round((float) $this->received_amount - (float) $this->total_kas_fisik, 2);
    }

    public function shifts()
    {
        return $this->belongsToMany(Shift::class, 'cash_handover_shifts');
    }
}
