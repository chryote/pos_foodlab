<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['payroll_period_id', 'employee_id', 'total_shift_hadir', 'gaji_pokok', 'total_gaji', 'generated_at'])]
class Payslip extends Model
{
    protected function casts(): array
    {
        return [
            'gaji_pokok' => 'decimal:2',
            'total_gaji' => 'decimal:2',
            'generated_at' => 'datetime',
        ];
    }

    public function components()
    {
        return $this->hasMany(PayslipComponent::class);
    }

    /** Total diterima = gaji pokok + tambahan - potongan. */
    public function computeTotal(): float
    {
        $components = $this->components()->get();

        return (float) $this->gaji_pokok
            + (float) $components->where('type', 'tambah')->sum('amount')
            - (float) $components->where('type', 'potong')->sum('amount');
    }

    public function payrollPeriod()
    {
        return $this->belongsTo(PayrollPeriod::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
