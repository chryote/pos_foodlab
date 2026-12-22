<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'user_id', 'company_id', 'jenis_kelamin', 'no_hp', 'email',
    'employment_type', 'base_salary', 'joined_at', 'ended_at', 'status',
])]
class Employee extends Model
{
    protected function casts(): array
    {
        return [
            'base_salary' => 'decimal:2',
            'joined_at' => 'date',
            'ended_at' => 'date',
        ];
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
