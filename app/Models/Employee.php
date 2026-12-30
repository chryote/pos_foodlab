<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'erp_id', 'user_id', 'company_id', 'employee_type', 'name', 'jenis_kelamin', 'no_hp', 'email', 'photo_url',
    'employment_type', 'employment_status_name', 'base_salary', 'daily_payroll_amount', 'joined_at', 'ended_at', 'status',
])]
class Employee extends Model
{
    protected function casts(): array
    {
        return [
            'erp_id' => 'integer',
            'base_salary' => 'decimal:2',
            'daily_payroll_amount' => 'decimal:2',
            'joined_at' => 'date',
            'ended_at' => 'date',
        ];
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->name ?: ($this->user?->name ?? 'Pegawai #'.$this->id);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function payslips()
    {
        return $this->hasMany(Payslip::class);
    }

    public function dailyPins(): HasMany
    {
        return $this->hasMany(EmployeeDailyPin::class, 'user_id', 'user_id');
    }

    public function todayPin(): HasOne
    {
        return $this->hasOne(EmployeeDailyPin::class, 'user_id', 'user_id')
            ->where('valid_date', now()->toDateString());
    }
}
