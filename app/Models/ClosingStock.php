<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'shift_id', 'tanggal', 'has_kerugian', 'kerugian_nilai', 'created_at'])]
class ClosingStock extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'has_kerugian' => 'boolean',
            'kerugian_nilai' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function items()
    {
        return $this->hasMany(ClosingStockItem::class);
    }
}
