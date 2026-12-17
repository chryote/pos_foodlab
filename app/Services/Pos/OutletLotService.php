<?php

namespace App\Services\Pos;

use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\OutletStockLot;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stok outlet. Semua perubahan stok bahan outlet lewat sini (increase / decrease / setStock / discard)
 * supaya `ingredient_stocks.current_stock` dan lot (hanya untuk item yang mencatat kedaluwarsa) selalu
 * sinkron. Item tanpa kedaluwarsa (cup, tisu, dll.) hanya mengubah total stok, tanpa lot.
 *
 * Penjualan memakai FEFO: lot yang belum kedaluwarsa dulu (terdekat kedaluwarsa lebih awal); lot yang SUDAH
 * kedaluwarsa tidak dipakai kecuali stok layak habis — supaya terlihat dan dibuang, bukan "tersamar".
 */
class OutletLotService
{
    public const DISCARD_REASONS = [
        'kedaluwarsa' => 'Kedaluwarsa',
        'rusak' => 'Rusak / tercemar',
        'lainnya' => 'Lainnya',
    ];

    /** @var array<int, bool> */
    private array $trackedCache = [];

    public function isTracked(int $ingredientId): bool
    {
        return $this->trackedCache[$ingredientId] ??= (bool) Ingredient::whereKey($ingredientId)->value('track_expiry');
    }

    /** Tambah stok outlet; untuk item berkedaluwarsa sekaligus membuat lot. */
    public function increase(
        int $outletId,
        int $ingredientId,
        float $qty,
        string $lotNo = 'MANUAL',
        string $source = 'manual',
        ?Carbon $expiry = null,
        ?int $warehouseLotId = null,
        ?int $invoiceId = null,
        ?Carbon $at = null,
    ): ?OutletStockLot {
        $tracked = $this->isTracked($ingredientId);
        $stock = $this->lockedStock($outletId, $ingredientId);

        if ($tracked) {
            $this->reconcile($stock);
        }

        $stock->increment('current_stock', $qty);

        if (! $tracked) {
            return null;
        }

        return OutletStockLot::create([
            'outlet_id' => $outletId,
            'ingredient_id' => $ingredientId,
            'lot_no' => $lotNo,
            'source' => $source,
            'expiry_date' => $expiry?->toDateString(),
            'qty_received' => $qty,
            'qty_remaining' => $qty,
            'warehouse_stock_lot_id' => $warehouseLotId,
            'delivery_invoice_id' => $invoiceId,
            'received_at' => $at ?? now(),
        ]);
    }

    /**
     * Kurangi stok outlet (penjualan, retur). Stok boleh menjadi negatif seperti sebelumnya; lot hanya
     * berkurang sebanyak yang ada. `$expiredFirst` dipakai retur "kedaluwarsa" untuk mengeluarkan lot lewat tanggal dulu.
     */
    public function decrease(int $outletId, int $ingredientId, float $qty, bool $expiredFirst = false): void
    {
        $tracked = $this->isTracked($ingredientId);
        $stock = $this->lockedStock($outletId, $ingredientId);

        if ($tracked) {
            $this->reconcile($stock);
            $this->takeFromLots($outletId, $ingredientId, $qty, $expiredFirst);
        }

        $stock->decrement('current_stock', $qty);
    }

    /** Samakan stok dengan hitungan fisik (closing stock). Kembali: selisih yang diterapkan. */
    public function setStock(int $outletId, int $ingredientId, float $counted): float
    {
        $stock = $this->lockedStock($outletId, $ingredientId);
        $delta = round($counted - (float) $stock->current_stock, 4);

        if ($delta == 0.0) {
            return 0.0;
        }

        if (! $this->isTracked($ingredientId)) {
            $stock->update(['current_stock' => $counted]);

            return $delta;
        }

        $this->reconcile($stock);

        if ($delta > 0) {
            $stock->increment('current_stock', $delta);
            OutletStockLot::create([
                'outlet_id' => $outletId, 'ingredient_id' => $ingredientId, 'lot_no' => 'KOREKSI-'.now()->format('Ymd'),
                'source' => 'rekonsiliasi', 'qty_received' => $delta, 'qty_remaining' => $delta, 'received_at' => now(),
            ]);
        } else {
            // Hitungan fisik mencakup barang kedaluwarsa juga: yang kurang diambil dari lot terlama dulu.
            $this->takeFromLots($outletId, $ingredientId, -$delta, true);
            $stock->decrement('current_stock', -$delta);
        }

        return $delta;
    }

    /** Buang sebagian/seluruh sisa satu lot outlet (susut kedaluwarsa/rusak). */
    public function discard(OutletStockLot $lot, float $qty, string $reasonKey, ?string $note, User $by): StockMovement
    {
        if (! array_key_exists($reasonKey, self::DISCARD_REASONS)) {
            throw new RuntimeException('Alasan pembuangan tidak valid.');
        }

        $note = trim((string) $note);

        if ($reasonKey === 'lainnya' && $note === '') {
            throw new RuntimeException('Keterangan wajib diisi untuk alasan "Lainnya".');
        }

        if ($qty <= 0) {
            throw new RuntimeException('Jumlah yang dibuang harus lebih dari 0.');
        }

        if ($reasonKey === 'kedaluwarsa' && ! ($lot->expiry_date && $lot->expiry_date->lt(now()->startOfDay()))) {
            throw new RuntimeException('Lot ini belum kedaluwarsa — pilih alasan lain.');
        }

        $movement = DB::transaction(function () use ($lot, $qty, $reasonKey, $note) {
            $fresh = OutletStockLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if ($qty > (float) $fresh->qty_remaining + 1e-9) {
                throw new RuntimeException('Jumlah melebihi sisa lot.');
            }

            $stock = $this->lockedStock($fresh->outlet_id, $fresh->ingredient_id);
            $fresh->decrement('qty_remaining', $qty);
            $stock->decrement('current_stock', $qty);

            return StockMovement::create([
                'outlet_id' => $fresh->outlet_id,
                'ingredient_id' => $fresh->ingredient_id,
                'type' => 'buang',
                'qty' => -$qty,
                'ref_type' => 'outlet_stock_lots',
                'ref_id' => $fresh->id,
                'note' => 'Dibuang ('.self::DISCARD_REASONS[$reasonKey].") — lot {$fresh->lot_no}".($note !== '' ? ": {$note}" : ''),
                'created_at' => now(),
            ]);
        });

        $lot->loadMissing('ingredient', 'outlet');
        ActivityLogger::log(
            'outlet.discarded',
            "Membuang {$lot->ingredient->name} lot {$lot->lot_no} di {$lot->outlet->name}: ".rtrim(rtrim(number_format($qty, 4, ',', '.'), '0'), ',')." {$lot->ingredient->unit} (".self::DISCARD_REASONS[$reasonKey].')',
            $movement,
            ['lot' => $lot->lot_no, 'jumlah' => $qty, 'alasan' => $reasonKey],
            $by
        );

        return $movement;
    }

    /** Stok layak (belum kedaluwarsa) per bahan di satu outlet — untuk tampilan. */
    public function expiredQty(int $outletId, int $ingredientId): float
    {
        return (float) OutletStockLot::where('outlet_id', $outletId)->where('ingredient_id', $ingredientId)
            ->where('qty_remaining', '>', 0)->whereNotNull('expiry_date')->where('expiry_date', '<', now()->toDateString())->sum('qty_remaining');
    }

    /**
     * Bangun ulang seluruh lot outlet dari riwayat (invoice disetujui + lot gudang yang dikirim) dan stok
     * saat ini: yang tersisa dianggap lot TERBARU (FEFO ≈ yang tertua habis duluan); sisa tanpa riwayat
     * menjadi lot "stok awal" tanpa kedaluwarsa. Dipakai migrasi data lama dan data dummy.
     */
    public function rebuildAll(): int
    {
        OutletStockLot::query()->delete();
        $this->trackedCache = [];
        $created = 0;
        $tracked = Ingredient::where('track_expiry', true)->pluck('id');

        foreach (IngredientStock::whereIn('ingredient_id', $tracked)->where('current_stock', '>', 0)->get() as $stock) {
            $remaining = (float) $stock->current_stock;

            foreach (array_reverse($this->receiptChunks($stock->outlet_id, $stock->ingredient_id)) as $chunk) {
                if ($remaining <= 0.0001) {
                    break;
                }

                $take = min($chunk['qty'], $remaining);
                OutletStockLot::create([
                    'outlet_id' => $stock->outlet_id,
                    'ingredient_id' => $stock->ingredient_id,
                    'lot_no' => $chunk['lot_no'],
                    'source' => 'pengiriman',
                    'expiry_date' => $chunk['expiry'],
                    'qty_received' => $chunk['qty'],
                    'qty_remaining' => $take,
                    'warehouse_stock_lot_id' => $chunk['warehouse_lot_id'],
                    'delivery_invoice_id' => $chunk['invoice_id'],
                    'received_at' => $chunk['at'],
                ]);
                $remaining = round($remaining - $take, 4);
                $created++;
            }

            if ($remaining > 0.0001) {
                OutletStockLot::create([
                    'outlet_id' => $stock->outlet_id, 'ingredient_id' => $stock->ingredient_id, 'lot_no' => 'STOK-AWAL', 'source' => 'stok_awal',
                    'qty_received' => $remaining, 'qty_remaining' => $remaining, 'received_at' => now(),
                ]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * Penerimaan bahan di outlet berurutan waktu, dipecah per lot gudang asal bila invoice tertaut pengiriman.
     *
     * @return list<array{qty: float, lot_no: string, expiry: ?string, warehouse_lot_id: ?int, invoice_id: int, at: mixed}>
     */
    public function receiptChunks(int $outletId, int $ingredientId): array
    {
        $invoices = DeliveryInvoice::where('outlet_id', $outletId)->whereNotNull('stock_posted_at')
            ->whereHas('items', fn ($q) => $q->where('ingredient_id', $ingredientId)->where('qty_posted', '>', 0))
            ->with(['items' => fn ($q) => $q->where('ingredient_id', $ingredientId), 'shipment.packingOrder.items' => fn ($q) => $q->where('ingredient_id', $ingredientId), 'shipment.packingOrder.items.lots.lot'])
            ->orderBy('stock_posted_at')->orderBy('id')->get();

        $chunks = [];

        foreach ($invoices as $invoice) {
            array_push($chunks, ...$this->invoiceChunks($invoice, $ingredientId));
        }

        return $chunks;
    }

    /**
     * Pecahan lot dari satu invoice untuk satu bahan: jumlah yang MASUK STOK outlet (`$qty`, bawaan = `qty_posted`)
     * dibagi proporsional ke lot gudang yang dikemas (kedaluwarsa ikut); tanpa pengiriman SCM → satu lot "MANUAL"
     * tanpa kedaluwarsa. Total pecahan = `$qty`.
     *
     * @return list<array{qty: float, lot_no: string, expiry: ?string, warehouse_lot_id: ?int, invoice_id: int, at: mixed}>
     */
    public function invoiceChunks(DeliveryInvoice $invoice, int $ingredientId, ?float $qty = null): array
    {
        $invoice->loadMissing('items', 'shipment.packingOrder.items.lots.lot');
        $qtyReal = $qty ?? (float) $invoice->items->where('ingredient_id', $ingredientId)->sum('qty_posted');

        if ($qtyReal <= 0) {
            return [];
        }

        $at = $invoice->stock_posted_at ?? $invoice->approved_at ?? $invoice->created_at;
        $allocations = $invoice->shipment?->packingOrder?->items->where('ingredient_id', $ingredientId)->flatMap(fn ($i) => $i->lots)->values() ?? collect();
        $allocated = (float) $allocations->sum('qty');

        if ($allocated <= 0) {
            return [['qty' => $qtyReal, 'lot_no' => 'MANUAL-'.$invoice->invoice_no, 'expiry' => null, 'warehouse_lot_id' => null, 'invoice_id' => $invoice->id, 'at' => $at]];
        }

        $chunks = [];
        $assigned = 0.0;

        foreach ($allocations->values() as $i => $alloc) {
            $isLast = $i === $allocations->count() - 1;
            $qty = $isLast ? round($qtyReal - $assigned, 4) : round((float) $alloc->qty / $allocated * $qtyReal, 4);
            $assigned += $qty;

            if ($qty <= 0) {
                continue;
            }

            $chunks[] = [
                'qty' => $qty,
                'lot_no' => $alloc->lot?->lot_no ?? 'SJ-'.$invoice->invoice_no,
                'expiry' => $alloc->expiry_date?->toDateString(),
                'warehouse_lot_id' => $alloc->warehouse_stock_lot_id,
                'invoice_id' => $invoice->id,
                'at' => $at,
            ];
        }

        return $chunks;
    }

    /** Ambil dari lot: belum-kedaluwarsa FEFO dulu, lalu yang kedaluwarsa (atau terbalik bila `$expiredFirst`). */
    private function takeFromLots(int $outletId, int $ingredientId, float $qty, bool $expiredFirst): void
    {
        $today = now()->toDateString();
        $lots = OutletStockLot::where('outlet_id', $outletId)->where('ingredient_id', $ingredientId)->where('qty_remaining', '>', 0)
            ->orderByRaw('(expiry_date is not null and expiry_date < ?) '.($expiredFirst ? 'desc' : 'asc'), [$today])
            ->orderByRaw('expiry_date is null')
            ->orderBy('expiry_date')->orderBy('received_at')->orderBy('id')
            ->lockForUpdate()->get();

        $left = $qty;

        foreach ($lots as $lot) {
            if ($left <= 1e-9) {
                break;
            }

            $take = round(min((float) $lot->qty_remaining, $left), 4);
            $lot->decrement('qty_remaining', $take);
            $left = round($left - $take, 4);
        }
    }

    /** Jaga invarian: lot menutup stok yang ada (kurang → lot rekonsiliasi; lebih → kurangi lot). */
    private function reconcile(IngredientStock $stock): void
    {
        $lotSum = (float) OutletStockLot::where('outlet_id', $stock->outlet_id)->where('ingredient_id', $stock->ingredient_id)->sum('qty_remaining');
        $stockQty = max(0.0, (float) $stock->current_stock);
        $gap = round($stockQty - $lotSum, 4);

        if ($gap > 0.0001) {
            OutletStockLot::create([
                'outlet_id' => $stock->outlet_id, 'ingredient_id' => $stock->ingredient_id, 'lot_no' => 'REKONSILIASI', 'source' => 'rekonsiliasi',
                'qty_received' => $gap, 'qty_remaining' => $gap, 'received_at' => now(),
            ]);
        } elseif ($gap < -0.0001) {
            $this->takeFromLots($stock->outlet_id, $stock->ingredient_id, -$gap, true);
        }
    }

    private function lockedStock(int $outletId, int $ingredientId): IngredientStock
    {
        $stock = IngredientStock::firstOrCreate(['outlet_id' => $outletId, 'ingredient_id' => $ingredientId], ['current_stock' => 0]);

        return IngredientStock::whereKey($stock->id)->lockForUpdate()->first();
    }
}
