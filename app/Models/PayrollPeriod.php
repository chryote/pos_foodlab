<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'period_month', 'status', 'generated_at', 'paid_on', 'paid_by', 'payment_note'])]
class PayrollPeriod extends Model
{
    protected function casts(): array
    {
        return [
            'period_month' => 'date',
            'generated_at' => 'datetime',
            'paid_on' => 'date',
        ];
    }

    public const STATUSES = ['draft' => 'Draft', 'final' => 'Final (belum dibayar)', 'dibayar' => 'Dibayar'];

    public const STATUS_COLORS = ['draft' => 'warning', 'final' => 'info', 'dibayar' => 'success'];

    /** Angka sudah dikunci (final atau sudah dibayar). */
    public function isLocked(): bool
    {
        return in_array($this->status, ['final', 'dibayar'], true);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function payslips()
    {
        return $this->hasMany(Payslip::class);
    }
}
