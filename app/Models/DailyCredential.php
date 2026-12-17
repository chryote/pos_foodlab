<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'valid_date', 'username', 'password_hash', 'generated_at'])]
class DailyCredential extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'valid_date' => 'date',
            'generated_at' => 'datetime',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }
}
