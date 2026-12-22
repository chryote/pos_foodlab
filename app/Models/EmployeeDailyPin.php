<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'employee_id',
    'user_id',
    'valid_date',
    'pin_hash',
    'pin_encrypted',
    'generated_by',
    'generated_at',
    'last_used_at',
])]
#[Hidden(['pin_hash', 'pin_encrypted'])]
class EmployeeDailyPin extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'valid_date' => 'date',
            'pin_encrypted' => 'encrypted',
            'generated_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function getPinAttribute(): ?string
    {
        return $this->pin_encrypted;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
