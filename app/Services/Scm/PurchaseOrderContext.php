<?php

namespace App\Services\Scm;

use App\Models\IngredientStock;
use App\Models\PurchaseOrder;
use App\Models\StockThreshold;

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
        $thresholds = StockThreshold::where('outlet_id', $po->outlet_id)->whereIn('ingredient_id', $po->items->pluck('ingredient_id'))->get()->keyBy('ingredient_id');

        $items = $po->items->map(fn ($i) => [
            'id' => $i->id,
            'name' => $i->ingredient->name,
            'unit' => $i->ingredient->unit,
            'qty_diminta' => (float) $i->qty_diminta,
            'stock' => (float) ($stocks[$i->ingredient_id] ?? 0),
            'min' => isset($thresholds[$i->ingredient_id]) ? (float) $thresholds[$i->ingredient_id]->min_qty : null,
            'par' => isset($thresholds[$i->ingredient_id]) ? (float) $thresholds[$i->ingredient_id]->par_qty : null,
            'unit_price' => (float) $i->unit_price,
            'value' => (float) $i->qty_diminta * (float) $i->unit_price,
        ])->values()->all();

        return ['items' => $items, 'total' => (float) collect($items)->sum('value')];
    }
}
