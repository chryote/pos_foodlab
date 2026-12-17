<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Komponen gaji di luar gaji pokok: tambahan (lembur, bonus, tunjangan) atau potongan (kasbon, terlambat). Diinput manual selama periode draft. */
#[Fillable(['payslip_id', 'type', 'label', 'amount'])]
class PayslipComponent extends Model
{
    public const TYPES = ['tambah' => 'Tambahan', 'potong' => 'Potongan'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function payslip()
    {
        return $this->belongsTo(Payslip::class);
    }
}
