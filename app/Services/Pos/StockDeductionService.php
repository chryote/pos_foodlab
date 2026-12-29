<?php

namespace App\Services\Pos;

use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\ProductIngredient;
use App\Services\Stk\InventoryLedgerService;
use Carbon\Carbon;

/**
 * Pengurangan stok bahan baku otomatis dari resep (product_ingredients) saat
 * order terjual. Resep belum diisi klien (lihat ERD Dokumen 3 Bagian 4) — jadi
 * saat ini loop di bawah tidak akan menemukan resep apa pun dan tidak melakukan
 * apa-apa, tapi logikanya sudah siap begitu data resep tersedia.
 */
class StockDeductionService
{
    /**
     * Porsi yang masih bisa dibuat per menu di sebuah outlet menurut stok bahan sekarang: [product_id => ['portions' => int|null,
     * 'shortage' => nama bahan yang paling membatasi|null]]. `portions` null = menu tanpa resep (tidak mengurangi stok apa pun).
     *
     * @param  array<int, int>|null  $productIds
     * @return array<int, array{portions: int|null, shortage: string|null}>
     */
    public function availability(int $outletId, ?array $productIds = null): array
    {
        $stocks = IngredientStock::where('outlet_id', $outletId)->pluck('current_stock', 'ingredient_id');
        $lines = ProductIngredient::with('ingredient:id,name')
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->get()->groupBy('product_id');

        $result = [];
        foreach ($lines as $productId => $recipe) {
            $portions = null;
            $limiting = null;

            foreach ($recipe as $line) {
                $need = (float) $line->qty_per_unit;
                if ($need <= 0) {
                    continue;
                }

                $can = (int) floor(max(0.0, (float) ($stocks[$line->ingredient_id] ?? 0)) / $need);
                if ($portions === null || $can < $portions) {
                    $portions = $can;
                    $limiting = $line->ingredient?->name;
                }
            }

            $result[$productId] = ['portions' => $portions, 'shortage' => $portions === 0 ? $limiting : null];
        }

        return $result;
    }

    /**
     * Pastikan stok bahan outlet cukup untuk seluruh pesanan (jumlah bahan dijumlahkan lintas menu). Baris stok dikunci supaya dua
     * kasir tidak sama-sama menghabiskan stok yang sama. Hanya berlaku pada mode 'block' (config/pos.php).
     *
     * @param  array<int, array{product_id:int|string, qty:int|string}>  $items
     *
     * @throws InsufficientStockException
     */
    public function assertAvailable(int $outletId, array $items): void
    {
        if (config('pos.out_of_stock_mode') !== 'block') {
            return;
        }

        $short = $this->computeShortages($outletId, $items, true);

        if ($short !== []) {
            throw new InsufficientStockException('Stok bahan tidak cukup: '.implode('; ', $short).'. Kurangi pesanan, catat Stock Kecil, atau hubungi SPV.');
        }
    }

    /**
     * Kembalikan daftar bahan yang stoknya kurang (tanpa melempar exception) — dipakai sinkronisasi transaksi offline.
     *
     * @param  array<int, array{product_id:int|string, qty:int|string}>  $items
     * @return list<string>
     */
    public function shortagesFor(int $outletId, array $items): array
    {
        return $this->computeShortages($outletId, $items, true);
    }

    /**
     * @param  array<int, array{product_id:int|string, qty:int|string}>  $items
     * @return list<string>
     */
    private function computeShortages(int $outletId, array $items, bool $lockForUpdate): array
    {
        $qtyByProduct = collect($items)->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('qty'));
        $lines = ProductIngredient::with('ingredient:id,name,unit', 'product:id,name')->whereIn('product_id', $qtyByProduct->keys())->get();

        $need = [];
        foreach ($lines as $line) {
            $need[$line->ingredient_id] = ($need[$line->ingredient_id] ?? 0) + (float) $line->qty_per_unit * $qtyByProduct[$line->product_id];
        }

        if ($need === []) {
            return [];
        }

        $query = IngredientStock::where('outlet_id', $outletId)->whereIn('ingredient_id', array_keys($need));
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $stocks = $query->pluck('current_stock', 'ingredient_id');
        $short = [];

        foreach ($need as $ingredientId => $qty) {
            $have = (float) ($stocks[$ingredientId] ?? 0);
            if ($have + 1e-9 < $qty) {
                $ingredient = $lines->firstWhere('ingredient_id', $ingredientId)->ingredient;
                $short[] = $ingredient->name.' (butuh '.rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',').' '.$ingredient->unit.', tersedia '.rtrim(rtrim(number_format(max(0, $have), 2, ',', '.'), '0'), ',').' '.$ingredient->unit.')';
            }
        }

        return $short;
    }

    public function deductForOrder(Order $order, ?Carbon $at = null): void
    {
        $outletLots = app(OutletLotService::class);
        $timestamp = $at ?? now();

        foreach ($order->items as $item) {
            $recipe = ProductIngredient::where('product_id', $item->product_id)->get();

            foreach ($recipe as $usage) {
                $qtyToDeduct = $usage->qty_per_unit * $item->qty;

                // Total stok + lot (FEFO) lewat OutletLotService.
                $outletLots->decrease($order->outlet_id, $usage->ingredient_id, (float) $qtyToDeduct);

                app(InventoryLedgerService::class)->recordMovement([
                    'outlet_id' => $order->outlet_id,
                    'ingredient_id' => $usage->ingredient_id,
                    'type' => 'keluar_penjualan',
                    'qty' => -$qtyToDeduct,
                    'ref_type' => 'orders',
                    'ref_id' => $order->id,
                    'created_at' => $timestamp,
                ]);
            }
        }
    }
}
