<?php

namespace App\Services\Dsh;

use App\Models\OutletStockLot;
use App\Models\PackingOrderItemLot;
use App\Models\WarehouseStockLot;
use App\Models\WarehouseStockMovement;
use App\Models\StockMovement;

/**
 * Telusur lot: dari satu lot gudang (nomor batch) ke mana saja barangnya pergi — dikemas, dikirim ke outlet
 * mana, sisa di outlet, dan yang dibuang. Dipakai untuk penarikan produk dan investigasi mutu.
 */
class LotTraceService
{
    /** Kode QR label ("CBMS|LOT|BATCH-xxx|kode|tgl") dipangkas ke nomor lotnya saja. */
    public static function normalize(string $input): string
    {
        $input = trim($input);

        if (str_starts_with($input, 'CBMS|LOT|')) {
            return explode('|', $input)[2] ?? $input;
        }

        return $input;
    }

    /** @return list<array<string, mixed>> */
    public function search(string $input, int $limit = 8): array
    {
        $term = self::normalize($input);

        if (mb_strlen($term) < 3) {
            return [];
        }

        return WarehouseStockLot::with(['ingredient', 'productionBatch.purchaseOrder.outlet'])
            ->where('lot_no', 'like', '%'.$term.'%')
            ->orderByDesc('id')->limit($limit)->get()
            ->map(fn (WarehouseStockLot $lot) => $this->trace($lot))->all();
    }

    /** @return array<string, mixed> */
    public function trace(WarehouseStockLot $lot): array
    {
        $packed = PackingOrderItemLot::with(['packingOrderItem.packingOrder.shipment.outlet', 'packingOrderItem.packingOrder.productionBatch.purchaseOrder.outlet'])
            ->where('warehouse_stock_lot_id', $lot->id)->get();

        // Dikemas per tujuan (outlet dari PO), lengkap dengan status pengiriman.
        $byOutlet = [];

        foreach ($packed as $alloc) {
            $order = $alloc->packingOrderItem->packingOrder;
            $outlet = $order->shipment?->outlet ?? $order->productionBatch?->purchaseOrder?->outlet;
            $key = $outlet?->id ?? 0;
            $byOutlet[$key] ??= ['outlet' => $outlet?->name ?? '—', 'outletId' => $key, 'packed' => 0.0, 'status' => []];
            $byOutlet[$key]['packed'] += (float) $alloc->qty;
            $byOutlet[$key]['status'][$order->shipment?->status ?? $order->status] = true;
        }

        $atOutlets = OutletStockLot::with('outlet')->where('warehouse_stock_lot_id', $lot->id)->get();

        foreach ($atOutlets as $o) {
            $key = $o->outlet_id;
            $byOutlet[$key] ??= ['outlet' => $o->outlet->name, 'outletId' => $key, 'packed' => 0.0, 'status' => []];
            $byOutlet[$key]['received'] = ($byOutlet[$key]['received'] ?? 0) + (float) $o->qty_received;
            $byOutlet[$key]['remaining'] = ($byOutlet[$key]['remaining'] ?? 0) + (float) $o->qty_remaining;
        }

        $discardedWarehouse = (float) abs(WarehouseStockMovement::where('type', 'buang')->where('ref_type', 'warehouse_stock_lots')->where('ref_id', $lot->id)->sum('qty'));
        $discardedOutlets = (float) abs(StockMovement::where('type', 'buang')->where('ref_type', 'outlet_stock_lots')
            ->whereIn('ref_id', $atOutlets->pluck('id'))->sum('qty'));

        return [
            'lot' => $lot,
            'ingredient' => $lot->ingredient,
            'batch' => $lot->productionBatch,
            'received' => (float) $lot->qty_received,
            'warehouseRemaining' => (float) $lot->qty_remaining,
            'packedTotal' => (float) $packed->sum('qty'),
            'outletRemaining' => (float) $atOutlets->sum('qty_remaining'),
            'discardedWarehouse' => $discardedWarehouse,
            'discardedOutlets' => $discardedOutlets,
            'outlets' => array_values($byOutlet),
        ];
    }
}
