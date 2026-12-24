<?php

namespace App\Http\Controllers\Pos\Concerns;

use App\Models\CancellationRequest;
use App\Models\Expense;
use App\Models\Order;
use App\Models\Shift;

/**
 * Rumus kas (konsep kas disetujui 2026-10-02):
 *   kasSistem   = modal awal + penjualan tunai − pengeluaran bernota
 *   selisih     = kas fisik − kasSistem
 *   setoran     = kas fisik − modal yang ditinggal di laci (default modal awal)
 *   setoranSistem = penjualan tunai − pengeluaran
 */
trait ComputesShiftSummary
{
    protected function shiftSummary(Shift $shift): array
    {
        $orders = Order::where('shift_id', $shift->id)->get();
        $nonCancelled = $orders->where('status', '!=', 'dibatalkan');

        // Kupon bukan penerimaan: tidak masuk total penjualan maupun kas (hanya dihitung jumlah transaksinya).
        $totalPenjualan = (float) $nonCancelled->where('payment_method', '!=', 'kupon')->sum('total');
        $tunaiSales = (float) $nonCancelled->where('payment_method', 'tunai')->sum('total');
        $qrisSales = (float) $nonCancelled->where('payment_method', 'qris')->sum('total');
        $kuponOrders = $nonCancelled->where('payment_method', 'kupon');
        if ($kuponOrders->isNotEmpty()) {
            $kuponOrders->loadMissing(['items.product:id,name']);
        }
        $kuponMenuItems = $kuponOrders
            ->flatMap(fn (Order $order) => $order->items->map(fn ($item): array => [
                'name' => (int) $item->qty.' '.($item->product?->name ?? 'Menu'),
                'total' => (float) $item->price * (int) $item->qty,
            ]))
            ->values()
            ->all();
        $kuponItems = $kuponOrders
            ->map(function (Order $order): array {
                $menuSummary = $order->items
                    ->map(fn ($item) => ($item->product?->name ?? 'Menu').' ×'.(int) $item->qty)
                    ->implode(', ');
                $menuTotal = $order->items->isNotEmpty()
                    ? (float) $order->items->sum(fn ($item) => (float) $item->price * (int) $item->qty)
                    : (float) $order->total;

                return [
                    'orderId' => (int) $order->id,
                    'name' => $menuSummary ?: ($order->invoice_no ?? 'Kupon'),
                    'total' => $menuTotal,
                ];
            })
            ->values()
            ->all();
        $kuponNominal = (float) collect($kuponItems)->sum('total');
        $pendingCancellations = CancellationRequest::whereIn('order_id', $orders->pluck('id'))->where('status', 'menunggu')->count();
        $pengeluaran = (float) Expense::where('shift_id', $shift->id)->sum('nominal');
        $modal = (float) $shift->modal_awal;
        $kasSistem = $modal + $tunaiSales - $pengeluaran;
        $kasFisik = $shift->kas_fisik !== null ? (float) $shift->kas_fisik : null;

        return [
            'id' => $shift->id,
            'modalAwal' => $modal,
            'modalBerikutnya' => $shift->modal_berikutnya !== null ? (float) $shift->modal_berikutnya : null,
            'openedAt' => $shift->opened_at->toIso8601String(),
            'closedAt' => $shift->closed_at?->toIso8601String(),
            'kasFisik' => $kasFisik,
            'selisih' => $shift->selisih !== null ? (float) $shift->selisih : null,
            'status' => $shift->status,
            'jumlahTransaksi' => $nonCancelled->count(),
            'jumlahDibatalkan' => $orders->count() - $nonCancelled->count(),
            'totalPenjualan' => $totalPenjualan,
            'tunaiSales' => $tunaiSales,
            'qrisSales' => $qrisSales,
            'kuponSales' => 0,
            'kuponNominal' => $kuponNominal,
            'kuponCount' => $kuponOrders->count(),
            'kuponItems' => $kuponItems,
            'kuponMenuItems' => $kuponMenuItems,
            'pendingCancellations' => $pendingCancellations,
            'pengeluaran' => $pengeluaran,
            'kasSistem' => $kasSistem,
            'setoranSistem' => $tunaiSales - $pengeluaran,
            'setoran' => $shift->setoranAmount(),
        ];
    }
}
