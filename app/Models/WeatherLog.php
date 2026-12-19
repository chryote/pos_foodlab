<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'status', 'changed_by', 'changed_at', 'is_auto_cutoff'])]
class WeatherLog extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
            'is_auto_cutoff' => 'boolean',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
