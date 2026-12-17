<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'ingredient_id', 'min_qty', 'par_qty'])]
class StockThreshold extends Model
{
    protected function casts(): array
    {
        return [
            'min_qty' => 'decimal:4',
            'par_qty' => 'decimal:4',
        ];
    }

    public function outlet()
    {
        return $this->belongsTo(Outlet::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
