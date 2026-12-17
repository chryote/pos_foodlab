<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'outlet_id', 'company_id', 'verified_at', 'method'])]
class AttendanceLog extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(function (self $log) {
            if (! $log->outlet_id && ! $log->company_id) {
                throw new \RuntimeException('AttendanceLog wajib punya outlet_id (kasir) atau company_id (staf PT lain).');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
