<?php

namespace App\Services\Dsh;

use App\Models\Company;
use App\Models\Order;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\ProductionBatchItem;
use App\Models\ProductionSetting;
use App\Models\PurchaseOrder;
use App\Models\ReturnRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Models\WarehouseStock;

/**
 * Angka dasbor per role SCM (SPV Produksi/Packing/Pengiriman/Regional) —
 * murni agregasi read-only. Dipisah dari DashboardService (konsolidasi
 * keuangan Admin Pusat/Manajer/Owner) supaya logika tiap role mudah diuji.
 */
class ScmInsightsService
{
    /** @return array{siapProduksi:int, produksiUlang:int, gantiRetur:int, diproses:int, selesai7d:int, returRusak:int} */
    public function productionQueue(): array
    {
        return [
            'siapProduksi' => PurchaseOrder::where('status', 'disetujui_spv')->whereDoesntHave('productionBatch')->count(),
            'produksiUlang' => PurchaseOrder::where('status', 'disetujui_spv')->whereDoesntHave('productionBatch')
                ->whereNotIn('source', ['retur', 'susulan'])
                ->whereHas('productionBatches', fn ($q) => $q->where('status', 'dimusnahkan'))->count(),
            'gantiRetur' => PurchaseOrder::where('status', 'disetujui_spv')->whereDoesntHave('productionBatch')->whereIn('source', ['retur', 'susulan'])->count(),
            'diproses' => ProductionBatch::where('status', 'diproses')->count(),
            'selesai7d' => ProductionBatch::where('status', 'selesai')->where('kind', '!=', 'dari_stok')->where('finished_at', '>=', now()->subDays(7))->count(),
            'returRusak' => ReturnRequest::where('type', 'barang_rusak')->where('status', 'disetujui_spv')->count()
                + ReturnRequest::where('type', 'kelebihan_stok')->where('status', 'diambil_pengiriman')->count(),
        ];
    }

    /**
     * Realisasi produksi N hari terakhir vs target (target harian × N).
     *
     * @return list<array{name:string, unit:string, target:float, realisasi:float, pct:int}>
     */
    public function productionTarget(int $days = 7): array
    {
        $since = now()->subDays($days)->startOfDay();

        $produced = ProductionBatchItem::query()
            ->join('production_batches as b', 'b.id', '=', 'production_batch_items.production_batch_id')
            ->where('b.status', 'selesai')
            ->where('b.kind', '!=', 'dari_stok')   // dipenuhi dari stok = bukan produksi baru
            ->where('b.finished_at', '>=', $since)
            ->groupBy('production_batch_items.ingredient_id')
            ->selectRaw('production_batch_items.ingredient_id as ingredient_id, SUM(production_batch_items.qty_dihasilkan) as total')
            ->pluck('total', 'ingredient_id');

        return ProductionSetting::with('ingredient')
            ->where('target_daily_qty', '>', 0)
            ->get()
            ->map(function (ProductionSetting $s) use ($produced, $days) {
                $target = (float) $s->target_daily_qty * $days;
                $real = (float) ($produced[$s->ingredient_id] ?? 0);

                return [
                    'name' => $s->ingredient->name,
                    'unit' => $s->ingredient->unit,
                    'target' => $target,
                    'realisasi' => $real,
                    'pct' => $target > 0 ? (int) round($real / $target * 100) : 0,
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * Stok gudang PT Produksi vs stok minimum.
     * status: kosong (≤0) · menipis (<minimum) · aman.
     *
     * @return list<array{name:string, unit:string, stock:float, min:float, status:string}>
     */
    public function warehouseStock(): array
    {
        $produksiId = Company::where('type', 'produksi')->value('id');
        $stocks = WarehouseStock::where('company_id', $produksiId)->pluck('current_stock', 'ingredient_id');
        $expired = \App\Models\WarehouseStockLot::where('company_id', $produksiId)->where('qty_remaining', '>', 0)
            ->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString())
            ->selectRaw('ingredient_id, sum(qty_remaining) as qty')->groupBy('ingredient_id')->pluck('qty', 'ingredient_id');

        return ProductionSetting::with('ingredient')
            ->where('min_stock_qty', '>', 0)
            ->get()
            ->map(function (ProductionSetting $s) use ($stocks, $expired) {
                $exp = (float) ($expired[$s->ingredient_id] ?? 0);
                $stock = max(0.0, (float) ($stocks[$s->ingredient_id] ?? 0) - $exp);   // hanya stok layak kemas
                $min = (float) $s->min_stock_qty;

                return [
                    'name' => $s->ingredient->name,
                    'unit' => $s->ingredient->unit,
                    'expired' => $exp,
                    'stock' => $stock,
                    'min' => $min,
                    'status' => self::stockStatus($stock, $min),
                ];
            })
            ->sortBy(fn ($r) => ['kosong' => 0, 'menipis' => 1, 'aman' => 2][$r['status']].$r['name'])
            ->values()
            ->all();
    }

    /** kosong (≤0) · menipis (di bawah minimum) · aman. Dipakai widget dan halaman Stok Gudang. */
    public static function stockStatus(float $stock, float $min): string
    {
        return $stock <= 0 ? 'kosong' : ($stock < $min ? 'menipis' : 'aman');
    }

    /** @return array{menungguKemas:int, menungguQc:int, qcGagal:int, siapSerah:int, diserahkan7:int} */
    public function packingQueue(): array
    {
        return [
            'menungguKemas' => ProductionBatch::awaitingPacking()->count()
                + PackingOrder::where('status', 'menunggu')->count(),
            'menungguQc' => PackingOrder::where('status', 'dikemas')->count(),
            'qcGagal' => PackingOrder::where('status', 'qc_gagal')->count(),
            'siapSerah' => PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment')->count(),
            'diserahkan7' => PackingOrder::whereHas('shipment', fn ($s) => $s->where('shipped_at', '>=', now()->subDays(7)))->count(),
        ];
    }

    /** @return array{siapKirim:int, dalamPerjalanan:int, menungguInvoice:int, returPickup:int} */
    public function shippingQueue(): array
    {
        return [
            'siapKirim' => PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment')->count(),
            'dalamPerjalanan' => Shipment::where('status', 'dalam_perjalanan')->count(),
            'menungguInvoice' => Shipment::where('status', 'terkirim')->whereDoesntHave('deliveryInvoice')->count(),
            'returPickup' => ReturnRequest::where('type', 'kelebihan_stok')->where('status', 'disetujui_spv')->count(),
        ];
    }

    /** @return array{poMenunggu:int, returMenunggu:int, penjualanHariIni:float, transaksiHariIni:int, jumlahOutlet:int} */
    public function regionApproval(User $spv): array
    {
        $outletIds = $spv->regionOutletIds();

        $today = Order::whereIn('outlet_id', $outletIds)->whereDate('created_at', today())->where('status', '!=', 'dibatalkan');

        return [
            'poMenunggu' => PurchaseOrder::whereIn('outlet_id', $outletIds)->where('status', 'menunggu_approval_spv')->count(),
            'returMenunggu' => ReturnRequest::whereIn('outlet_id', $outletIds)->where('status', 'diajukan')->count(),
            // Hanya informasi (aksinya tetap di kasir, butuh kehadiran fisik): pembatalan transaksi & setoran kas yang menunggu.
            'pembatalanMenunggu' => \App\Models\CancellationRequest::where('status', 'menunggu')->whereHas('order', fn ($q) => $q->whereIn('outlet_id', $outletIds))->count(),
            'setoranMenunggu' => \App\Models\Shift::whereIn('outlet_id', $outletIds)->where('status', 'ditutup')->whereDoesntHave('cashHandover')->count(),
            'penjualanHariIni' => (float) (clone $today)->sum('total'),
            'transaksiHariIni' => (clone $today)->count(),
            'jumlahOutlet' => $outletIds->count(),
        ];
    }
}
