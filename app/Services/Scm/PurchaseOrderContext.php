<?php

namespace App\Services\Scm;

use App\Models\IngredientStock;
use App\Models\PurchaseOrder;

/**
 * Konteks keputusan SPV Regional untuk satu PO: per bahan — stok outlet sekarang, batas minimum, par (target), jumlah
 * diminta, harga serah, dan nilai baris — plus total nilai PO. Dipakai modal Setujui di panel dan kartu approval di kasir.
 */
class PurchaseOrderContext
{
    /** @return array{items: list<array<string, mixed>>, total: float} */
    public static function for(PurchaseOrder $po): array
    {
        $po->loadMissing('items.ingredient');

        $stocks = IngredientStock::where('outlet_id', $po->outlet_id)->whereIn('ingredient_id', $po->items->pluck('ingredient_id'))->pluck('current_stock', 'ingredient_id');

        $items = $po->items->map(function ($item) use ($stocks): array {
            $hasStockLimits = $item->ingredient->min_stock_qty !== null
                && $item->ingredient->max_stock_qty !== null
                && (float) $item->ingredient->max_stock_qty > (float) $item->ingredient->min_stock_qty;

            return [
                'id' => $item->id,
                'name' => $item->ingredient->name,
                'unit' => $item->ingredient->unit,
                'qty_diminta' => (float) $item->qty_diminta,
                'stock' => (float) ($stocks[$item->ingredient_id] ?? 0),
                'min' => $hasStockLimits ? (float) $item->ingredient->min_stock_qty : null,
                'par' => $hasStockLimits ? (float) $item->ingredient->max_stock_qty : null,
                'unit_price' => (float) $item->unit_price,
                'value' => (float) $item->qty_diminta * (float) $item->unit_price,
            ];
        })->values()->all();

        return ['items' => $items, 'total' => (float) collect($items)->sum('value')];
    }
}
