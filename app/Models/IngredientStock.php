<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['outlet_id', 'ingredient_id', 'current_stock'])]
class IngredientStock extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'current_stock' => 'decimal:4',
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
