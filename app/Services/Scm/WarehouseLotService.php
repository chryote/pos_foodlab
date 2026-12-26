<?php

namespace App\Services\Scm;

use App\Models\Ingredient;
use App\Models\ProductionBatchItem;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLot;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Stok gudang PT Produksi per LOT: penerimaan (produksi/koreksi/retur), pengeluaran
 * FEFO (kedaluwarsa terdekat dulu, tanpa kedaluwarsa paling akhir; lot yang SUDAH
 * kedaluwarsa tidak boleh dikemas), dan rekonsiliasi. Invarian: `warehouse_stocks.current_stock`
 * = jumlah `qty_remaining` seluruh lot bahan itu. Pemanggil bertanggung jawab atas
 * transaksi DB dan pencatatan `warehouse_stock_movements`.
 */
class WarehouseLotService
{
    public function receive(
        int $companyId,
        int $ingredientId,
        float $qty,
        string $lotNo,
        string $source,
        ?Carbon $expiry = null,
        ?int $productionBatchId = null,
        ?Carbon $receivedAt = null,
    ): WarehouseStockLot {
        $stock = $this->lockedStock($companyId, $ingredientId);
        $stock->increment('current_stock', $qty);

        return WarehouseStockLot::create([
            'company_id' => $companyId,
            'ingredient_id' => $ingredientId,
            'production_batch_id' => $productionBatchId,
            'lot_no' => $lotNo,
            'source' => $source,
            'expiry_date' => $expiry?->toDateString(),
            'qty_received' => $qty,
            'qty_remaining' => $qty,
            'received_at' => $receivedAt ?? now(),
        ]);
    }

    /**
     * Stok yang layak dikemas: lot tanpa kedaluwarsa / belum lewat tanggalnya, dikurangi stok yang
     * sudah DICADANGKAN untuk PO lain (batch selesai yang belum dikemas) — kecuali batch `$forBatchId`
     * itu sendiri, supaya pemilik cadangan bisa mengemasnya.
     */
    public function usableQty(int $companyId, int $ingredientId, ?int $forBatchId = null): float
    {
        $lots = (float) $this->lotsQuery($companyId, $ingredientId, includeExpired: false)->sum('qty_remaining');

        return max(0.0, $lots - $this->reservedQty($ingredientId, $forBatchId));
    }

    /**
     * Cadangan: hasil batch PESANAN / DARI STOK yang sudah selesai tetapi belum dikemas — belum ada
     * paket, atau paket masih menunggu. Stok itu sudah milik PO-nya, jadi tidak boleh dipakai PO lain.
     * Batch `stok` TIDAK mencadangkan apa pun: hasilnya memang untuk mengisi gudang (tanpa PO / packing).
     */
    public function reservedQty(int $ingredientId, ?int $exceptBatchId = null): float
    {
        return (float) $this->reservedBase($ingredientId, $exceptBatchId)->sum('production_batch_items.qty_dihasilkan');
    }

    /**
     * Rincian cadangan per batch untuk satu bahan.
     *
     * @return list<array{batch_no: string, qty: float}>
     */
    public function reservations(int $ingredientId): array
    {
        return $this->reservedBase($ingredientId, null)
            ->groupBy('b.id', 'b.batch_no')
            ->orderBy('b.id')
            ->selectRaw('b.batch_no, sum(production_batch_items.qty_dihasilkan) as qty')
            ->get()
            ->map(fn ($r) => ['batch_no' => $r->batch_no, 'qty' => (float) $r->qty])
            ->all();
    }

    private function reservedBase(int $ingredientId, ?int $exceptBatchId)
    {
        return ProductionBatchItem::query()
            ->join('production_batches as b', 'b.id', '=', 'production_batch_items.production_batch_id')
            ->leftJoin('packing_orders as p', 'p.production_batch_id', '=', 'b.id')
            ->where('b.status', 'selesai')
            ->where('b.kind', '!=', 'stok')
            ->where(fn ($q) => $q->whereNull('p.id')->orWhere('p.status', 'menunggu'))
            ->where('production_batch_items.ingredient_id', $ingredientId)
            ->when($exceptBatchId, fn ($q) => $q->where('b.id', '!=', $exceptBatchId));
    }

    /** Stok pada lot yang belum kedaluwarsa (tanpa memperhitungkan cadangan). */
    public function unexpiredQty(int $companyId, int $ingredientId): float
    {
        return (float) $this->lotsQuery($companyId, $ingredientId, includeExpired: false)->sum('qty_remaining');
    }

    /**
     * Stok belum-kedaluwarsa SETELAH koreksi ke `$counted` (pengurangan mengambil lot FEFO, jadi yang
     * kedaluwarsa habis lebih dulu; penambahan menjadi lot baru yang belum kedaluwarsa).
     */
    public function unexpiredAfterAdjust(int $companyId, int $ingredientId, float $counted): float
    {
        $total = (float) WarehouseStock::where('company_id', $companyId)->where('ingredient_id', $ingredientId)->value('current_stock');
        $unexpired = $this->unexpiredQty($companyId, $ingredientId);
        $delta = round($counted - $total, 4);

        if ($delta >= 0) {
            return $unexpired + $delta;
        }

        $removed = -$delta;
        $fromExpired = min($this->expiredQty($companyId, $ingredientId), $removed);

        return max(0.0, $unexpired - ($removed - $fromExpired));
    }

    /**
     * Bila stok belum-kedaluwarsa `$unexpiredAfter` lebih kecil dari yang dicadangkan batch selesai-belum-dikemas,
     * kembalikan rinciannya (batch itu tak akan bisa dikemas); null bila aman.
     *
     * @return array{reserved: float, after: float, batches: list<array{batch_no: string, qty: float}>}|null
     */
    public function reservationConflict(int $ingredientId, float $unexpiredAfter): ?array
    {
        $reserved = $this->reservedQty($ingredientId);

        if ($unexpiredAfter + 1e-9 >= $reserved) {
            return null;
        }

        return ['reserved' => $reserved, 'after' => $unexpiredAfter, 'batches' => $this->reservations($ingredientId)];
    }

    /** Stok pada lot yang sudah lewat kedaluwarsa (belum dibuang). */
    public function expiredQty(int $companyId, int $ingredientId): float
    {
        return (float) WarehouseStockLot::where('company_id', $companyId)->where('ingredient_id', $ingredientId)
            ->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')
            ->where('expiry_date', '<', now()->toDateString())->sum('qty_remaining');
    }

    /**
     * Keluarkan `$qty` secara FEFO. Lot kedaluwarsa dilewati kecuali `$includeExpired`
     * (koreksi stok/opname mencerminkan hitungan fisik, termasuk barang kedaluwarsa).
     *
     * @return array<int, array{lot: WarehouseStockLot, qty: float}>
     */
    public function consume(int $companyId, int $ingredientId, float $qty, bool $includeExpired = false, ?int $forBatchId = null): array
    {
        $stock = $this->lockedStock($companyId, $ingredientId);
        $this->reconcile($stock);

        $available = $includeExpired
            ? (float) $stock->current_stock
            : $this->usableQty($companyId, $ingredientId, $forBatchId);

        if ($available + 1e-9 < $qty) {
            $name = Ingredient::whereKey($ingredientId)->value('name') ?? 'bahan';
            $expired = $this->expiredQty($companyId, $ingredientId);

            throw new RuntimeException("Stok gudang PT Produksi tidak cukup untuk dikemas: {$name} (layak kemas ".$this->fmt($available)
                .($expired > 0 ? ', '.$this->fmt($expired).' kedaluwarsa belum dibuang' : '').').');
        }

        $lots = $this->lotsQuery($companyId, $ingredientId, $includeExpired)
            ->orderByRaw('expiry_date is null')
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $left = $qty;
        $allocations = [];

        foreach ($lots as $lot) {
            if ($left <= 1e-9) {
                break;
            }
            $take = round(min((float) $lot->qty_remaining, $left), 4);
            $lot->decrement('qty_remaining', $take);
            $allocations[] = ['lot' => $lot, 'qty' => $take];
            $left = round($left - $take, 4);
        }

        $stock->decrement('current_stock', $qty);

        return $allocations;
    }

    /**
     * Pratinjau pengambilan FEFO tanpa mengubah apa pun: lot mana dan berapa yang AKAN diambil untuk `$qty`
     * (lot kedaluwarsa dilewati, seperti `consume`). `short` = bagian yang tidak tertutup stok layak kemas.
     *
     * @return array{rows: list<array{lot_no: string, expiry: ?string, qty: float}>, short: float}
     */
    public function previewConsume(int $companyId, int $ingredientId, float $qty): array
    {
        $lots = $this->lotsQuery($companyId, $ingredientId, includeExpired: false)
            ->orderByRaw('expiry_date is null')->orderBy('expiry_date')->orderBy('received_at')->orderBy('id')->get();

        $left = $qty;
        $rows = [];

        foreach ($lots as $lot) {
            if ($left <= 1e-9) {
                break;
            }

            $take = round(min((float) $lot->qty_remaining, $left), 4);
            $rows[] = ['lot_no' => $lot->lot_no, 'expiry' => $lot->expiry_date?->toDateString(), 'qty' => $take];
            $left = round($left - $take, 4);
        }

        return ['rows' => $rows, 'short' => max(0.0, $left)];
    }

    /** Kurangi satu lot tertentu (buang/musnahkan), memperbarui total stok. */
    public function takeFromLot(WarehouseStockLot $lot, float $qty): void
    {
        $stock = $this->lockedStock($lot->company_id, $lot->ingredient_id);
        $lot = WarehouseStockLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

        if ($qty <= 0 || $qty > (float) $lot->qty_remaining + 1e-9) {
            throw new RuntimeException('Jumlah melebihi sisa lot.');
        }

        $lot->decrement('qty_remaining', $qty);
        $stock->decrement('current_stock', $qty);
    }

    /** Samakan total stok dengan jumlah lot (koreksi stok / opname). Kembali: selisih yang diterapkan. */
    public function adjustTo(int $companyId, int $ingredientId, float $counted, Carbon $now, ?Carbon $expiry = null): float
    {
        $stock = $this->lockedStock($companyId, $ingredientId);
        $this->reconcile($stock);

        $delta = round($counted - (float) $stock->current_stock, 4);

        if ($delta > 0) {
            $this->receive($companyId, $ingredientId, $delta, 'KOREKSI-'.$now->format('Ymd'), 'koreksi', $expiry, null, $now);
        } elseif ($delta < 0) {
            $this->consume($companyId, $ingredientId, -$delta, includeExpired: true);
        }

        return $delta;
    }

    private function lotsQuery(int $companyId, int $ingredientId, bool $includeExpired): Builder
    {
        return WarehouseStockLot::where('company_id', $companyId)
            ->where('ingredient_id', $ingredientId)
            ->where('qty_remaining', '>', 0)
            ->when(! $includeExpired, fn (Builder $q) => $q->where(
                fn (Builder $e) => $e->whereNull('expiry_date')->orWhere('expiry_date', '>=', now()->toDateString())
            ));
    }

    /** Lot sehat: jika total stok > jumlah lot (data lama/impor langsung), tambahkan lot rekonsiliasi. */
    private function reconcile(WarehouseStock $stock): void
    {
        $lotSum = (float) WarehouseStockLot::where('company_id', $stock->company_id)
            ->where('ingredient_id', $stock->ingredient_id)->sum('qty_remaining');
        $gap = round((float) $stock->current_stock - $lotSum, 4);

        if ($gap > 0) {
            WarehouseStockLot::create([
                'company_id' => $stock->company_id, 'ingredient_id' => $stock->ingredient_id, 'lot_no' => 'REKONSILIASI',
                'source' => 'rekonsiliasi', 'qty_received' => $gap, 'qty_remaining' => $gap, 'received_at' => now(),
            ]);
        }
    }

    private function lockedStock(int $companyId, int $ingredientId): WarehouseStock
    {
        WarehouseStock::insertOrIgnore([
            'company_id' => $companyId,
            'ingredient_id' => $ingredientId,
            'current_stock' => 0,
        ]);

        return WarehouseStock::where('company_id', $companyId)
            ->where('ingredient_id', $ingredientId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 4, ',', '.'), '0'), ',');
    }
}
