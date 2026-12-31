<?php

namespace App\Support;

use App\Models\Ingredient;
use App\Models\Outlet;
use Illuminate\Support\Collection;

/**
 * Bahan aktif yang terdaftar pada outlet melalui catatan stok dan memiliki brand yang sama.
 */
class OutletStockScope
{
    /** @return Collection<int, Ingredient> */
    public static function ingredients(int $outletId): Collection
    {
        $brandId = Outlet::query()->whereKey($outletId)->value('brand_id');

        return Ingredient::where('is_active', true)
            ->where('brand_id', $brandId)
            ->whereExists(fn ($e) => $e->selectRaw('1')->from('ingredient_stocks')
                ->whereColumn('ingredient_stocks.ingredient_id', 'ingredients.id')
                ->where('ingredient_stocks.outlet_id', $outletId))
            ->orderBy('category')->orderBy('name')
            ->get();
    }
}
