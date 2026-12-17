<?php

namespace App\Support;

use App\Models\Ingredient;
use Illuminate\Support\Collection;

/**
 * Bahan yang relevan bagi sebuah outlet: aktif DAN (punya catatan stok di outlet itu, dipakai resep menu,
 * atau boleh dibeli outlet). Dipakai closing stock supaya kasir tidak diminta menghitung puluhan item
 * master yang tidak pernah ada di outletnya.
 */
class OutletStockScope
{
    /** @return Collection<int, Ingredient> */
    public static function ingredients(int $outletId): Collection
    {
        return Ingredient::where('is_active', true)
            ->where(fn ($q) => $q
                ->where('outlet_purchasable', true)
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('ingredient_stocks')
                    ->whereColumn('ingredient_stocks.ingredient_id', 'ingredients.id')->where('ingredient_stocks.outlet_id', $outletId))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('product_ingredients')
                    ->whereColumn('product_ingredients.ingredient_id', 'ingredients.id')))
            ->orderBy('category')->orderBy('name')
            ->get();
    }
}
