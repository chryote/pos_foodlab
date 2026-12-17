<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['ingredient_id', 'target_daily_qty', 'min_stock_qty'])]
class ProductionSetting extends Model
{
    protected function casts(): array
    {
        return [
            // float (bukan decimal:4) agar kolom yang diedit di tabel tampil "3660", bukan "3660,0000".
            'target_daily_qty' => 'float',
            'min_stock_qty' => 'float',
        ];
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
