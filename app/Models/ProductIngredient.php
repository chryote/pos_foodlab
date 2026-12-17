<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['product_id', 'ingredient_id', 'qty_per_unit'])]
class ProductIngredient extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'qty_per_unit' => 'decimal:4',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(Ingredient::class);
    }
}
