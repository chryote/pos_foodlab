<?php

namespace App\Services\Dsh;

use App\Models\CancellationRequest;
use App\Models\ClosingStock;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\Shift;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Laporan Region (SPV Regional): ringkasan outlet di region — penjualan, pembatalan, kas (selisih & setoran tertunda),
 * stok kritis, serta antrean PO dan retur. Read-only; angka "sekarang" (stok kritis, antrean)
 * tidak bergantung periode, angka lainnya mengikuti periode.
 */
class RegionReportService
{
    /**
     * @param  Collection<int, int>|array<int, int>  $outletIds
     * @return array<string, mixed>
     */
    public function build(Carbon $from, Carbon $to, $outletIds): array
    {
        $ids = collect($outletIds)->values();
        $range = [$from, $to];
        $outlets = Outlet::whereIn('id', $ids)->orderBy('name')->get();

        $sales = Order::whereIn('outlet_id', $ids)->whereBetween('created_at', $range)->get()->groupBy('outlet_id');
        $cancelRequests = CancellationRequest::whereHas('order', fn ($q) => $q->whereIn('outlet_id', $ids))->where('status', 'menunggu')->with('order:id,outlet_id')->get()->groupBy(fn ($c) => $c->order->outlet_id);
        $shifts = Shift::whereIn('outlet_id', $ids)->where('status', 'ditutup')->whereBetween('closed_at', $range)->get()->groupBy('outlet_id');
        $handoverPending = Shift::whereIn('outlet_id', $ids)->where('status', 'ditutup')->whereDoesntHave('cashHandover')->get()->groupBy('outlet_id');
        $poWaiting = PurchaseOrder::whereIn('outlet_id', $ids)->where('status', 'menunggu_approval_spv')->get()->groupBy('outlet_id');
        $poRange = PurchaseOrder::whereIn('outlet_id', $ids)->whereBetween('created_at', $range)->get()->groupBy('outlet_id');
        $returWaiting = ReturnRequest::whereIn('outlet_id', $ids)->where('status', 'diajukan')->get()->groupBy('outlet_id');
        $returRange = ReturnRequest::whereIn('outlet_id', $ids)->whereBetween('created_at', $range)->get()->groupBy('outlet_id');
        $closings = ClosingStock::whereIn('outlet_id', $ids)->where('has_kerugian', true)->whereBetween('created_at', $range)->get()->groupBy('outlet_id');

        $ingredients = Ingredient::query()
            ->whereNotNull('min_stock_qty')
            ->whereNotNull('max_stock_qty')
            ->whereColumn('max_stock_qty', '>', 'min_stock_qty')
            ->get(['id', 'min_stock_qty']);
        $stocks = IngredientStock::whereIn('outlet_id', $ids)->get()->groupBy('outlet_id');
        $critical = $outlets->mapWithKeys(fn (Outlet $outlet): array => [
            $outlet->id => $ingredients->filter(function (Ingredient $ingredient) use ($stocks, $outlet): bool {
                $current = (float) ($stocks[$outlet->id] ?? collect())->firstWhere('ingredient_id', $ingredient->id)?->current_stock;

                return $current < (float) $ingredient->min_stock_qty;
            })->count(),
        ]);

        $rows = $outlets->map(function ($o) use ($sales, $cancelRequests, $shifts, $handoverPending, $poWaiting, $poRange, $returWaiting, $returRange, $critical, $closings) {
            $orders = ($sales[$o->id] ?? collect());
            $valid = $orders->where('status', '!=', 'dibatalkan');
            $paid = $valid->where('payment_method', '!=', 'kupon');   // kupon bukan penerimaan
            $closed = ($shifts[$o->id] ?? collect());

            return [
                'outlet' => $o->name,
                'sales' => (float) $paid->sum('total'),
                'coupons' => $valid->where('payment_method', 'kupon')->count(),
                'stockLoss' => (float) ($closings[$o->id] ?? collect())->sum('kerugian_nilai'),
                'transactions' => $valid->count(),
                'cancelled' => $orders->count() - $valid->count(),
                'cancelWaiting' => ($cancelRequests[$o->id] ?? collect())->count(),
                'shifts' => $closed->count(),
                'cashVariance' => (float) $closed->sum('selisih'),
                'handoverWaiting' => ($handoverPending[$o->id] ?? collect())->count(),
                'criticalStock' => (int) ($critical[$o->id] ?? 0),
                'poWaiting' => ($poWaiting[$o->id] ?? collect())->count(),
                'poRejected' => ($poRange[$o->id] ?? collect())->where('status', 'ditolak_spv')->count(),
                'poTotal' => ($poRange[$o->id] ?? collect())->count(),
                'returWaiting' => ($returWaiting[$o->id] ?? collect())->count(),
                'returTotal' => ($returRange[$o->id] ?? collect())->count(),
            ];
        })->values()->all();

        $sum = fn (string $key) => collect($rows)->sum($key);

        return [
            'days' => max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1),
            'rows' => $rows,
            'totals' => [
                'sales' => $sum('sales'), 'coupons' => $sum('coupons'), 'stockLoss' => $sum('stockLoss'), 'transactions' => $sum('transactions'), 'cancelled' => $sum('cancelled'),
                'cancelWaiting' => $sum('cancelWaiting'), 'cashVariance' => $sum('cashVariance'), 'handoverWaiting' => $sum('handoverWaiting'),
                'criticalStock' => $sum('criticalStock'), 'poWaiting' => $sum('poWaiting'),
                'returWaiting' => $sum('returWaiting'),
            ],
        ];
    }
}
