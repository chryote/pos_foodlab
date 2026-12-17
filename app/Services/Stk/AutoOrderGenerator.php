<?php

namespace App\Services\Stk;

use App\Models\IngredientStock;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockThreshold;
use Illuminate\Support\Facades\DB;

class AutoOrderGenerator
{
    /**
     * @return array<int, PurchaseOrderItem>
     */
    public function run(): array
    {
        $created = [];

        StockThreshold::query()->chunkById(100, function ($thresholds) use (&$created) {
            foreach ($thresholds as $threshold) {
                $item = $this->processThreshold($threshold);

                if ($item) {
                    $created[] = $item;
                }
            }
        });

        return $created;
    }

    protected function processThreshold(StockThreshold $threshold): ?PurchaseOrderItem
    {
        $currentStock = IngredientStock::where('outlet_id', $threshold->outlet_id)
            ->where('ingredient_id', $threshold->ingredient_id)
            ->value('current_stock') ?? 0;

        if ($currentStock >= $threshold->min_qty) {
            return null;
        }

        $hasActivePo = PurchaseOrderItem::where('ingredient_id', $threshold->ingredient_id)
            ->whereHas('purchaseOrder', function ($query) use ($threshold) {
                $query->where('outlet_id', $threshold->outlet_id)
                    ->whereNotIn('status', ['diterima', 'ditolak_spv']);
            })
            ->exists();

        if ($hasActivePo) {
            return null;
        }

        // Baru saja ditolak SPV Regional → jangan langsung dipesan ulang (lihat config/ordering.php).
        $cooldown = (int) config('ordering.reject_cooldown_days');

        if ($cooldown > 0 && PurchaseOrderItem::where('ingredient_id', $threshold->ingredient_id)
            ->whereHas('purchaseOrder', fn ($q) => $q->where('outlet_id', $threshold->outlet_id)
                ->where('status', 'ditolak_spv')
                ->where('approved_at', '>=', now()->subDays($cooldown)))
            ->exists()) {
            return null;
        }

        // Bulatkan ke atas ke satuan utuh (g/ml/pcs) — tidak ada pesanan pecahan.
        $qtyDiminta = ceil($threshold->par_qty - $currentStock);

        if ($qtyDiminta <= 0) {
            return null;
        }

        return DB::transaction(function () use ($threshold, $qtyDiminta) {
            // Status langsung 'menunggu_approval_spv', bukan 'draft' — jalur
            // auto tidak punya langkah "submit" manusia terpisah (sistem yang
            // langsung mengajukan). 'draft' direservasi untuk PO manual yang
            // SPV susun sendiri sebelum disubmit (belum dibangun).
            $po = PurchaseOrder::firstOrCreate(
                [
                    'outlet_id' => $threshold->outlet_id,
                    'status' => 'menunggu_approval_spv',
                    'source' => 'auto',
                ],
                [
                    'po_no' => $this->generatePoNo(),
                ]
            );

            return $po->items()->create([
                'ingredient_id' => $threshold->ingredient_id,
                'qty_diminta' => $qtyDiminta,
            ]);
        });
    }

    protected function generatePoNo(): string
    {
        return PurchaseOrder::generatePoNo();
    }
}
