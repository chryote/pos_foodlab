<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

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
}
