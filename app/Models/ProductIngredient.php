<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

#[Fillable(['product_id', 'ingredient_id', 'qty_per_unit'])]
class ProductIngredient extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::saving(function (ProductIngredient $line): void {
            $productBrandId = $line->product?->brand_id ?? Product::whereKey($line->product_id)->value('brand_id');
            $ingredientBrandId = $line->ingredient?->brand_id ?? Ingredient::whereKey($line->ingredient_id)->value('brand_id');

            if ($productBrandId !== null || $ingredientBrandId !== null) {
                if ($productBrandId === null || $ingredientBrandId === null || (int) $productBrandId !== (int) $ingredientBrandId) {
                    throw ValidationException::withMessages([
                        'ingredient_id' => ['Item resep harus berasal dari brand yang sama dengan menu.'],
                    ]);
                }
            }
        });
    }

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
