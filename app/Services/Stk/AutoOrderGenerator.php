<?php

namespace App\Services\Stk;

use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AutoOrderGenerator
{
    /**
     * @return array<int, PurchaseOrderItem>
     */
    public function run(): array
    {
        return Cache::lock('stk:check-auto-order', 300)->block(5, function (): array {
            $created = [];

            $outletIds = Outlet::query()->where('is_active', true)->pluck('id');

            Ingredient::query()
                ->whereNotNull('min_stock_qty')
                ->whereNotNull('max_stock_qty')
                ->whereColumn('max_stock_qty', '>', 'min_stock_qty')
                ->chunkById(100, function ($ingredients) use (&$created, $outletIds): void {
                    foreach ($ingredients as $ingredient) {
                        foreach ($outletIds as $outletId) {
                            $item = $this->processIngredient($ingredient, (int) $outletId);

                            if ($item) {
                                $created[] = $item;
                            }
                        }
                    }
                });

            return $created;
        });
    }

    protected function processIngredient(Ingredient $ingredient, int $outletId): ?PurchaseOrderItem
    {
        return DB::transaction(function () use ($ingredient, $outletId): ?PurchaseOrderItem {
            $lockedIngredient = Ingredient::query()
                ->whereKey($ingredient->id)
                ->whereNotNull('min_stock_qty')
                ->whereNotNull('max_stock_qty')
                ->whereColumn('max_stock_qty', '>', 'min_stock_qty')
                ->lockForUpdate()
                ->first();
            $outlet = Outlet::query()
                ->whereKey($outletId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $lockedIngredient || ! $outlet) {
                return null;
            }

            $currentStock = IngredientStock::where('outlet_id', $outlet->id)
                ->where('ingredient_id', $lockedIngredient->id)
                ->lockForUpdate()
                ->value('current_stock') ?? 0;

            if ($currentStock >= $lockedIngredient->min_stock_qty) {
                return null;
            }

            $hasActivePo = PurchaseOrderItem::where('ingredient_id', $lockedIngredient->id)
                ->whereHas('purchaseOrder', function ($query) use ($outlet) {
                    $query->where('outlet_id', $outlet->id)
                        ->whereNotIn('status', ['diterima', 'ditolak_spv']);
                })
                ->lockForUpdate()
                ->exists();

            if ($hasActivePo) {
                return null;
            }

            // Baru saja ditolak SPV Regional → jangan langsung dipesan ulang (lihat config/ordering.php).
            $cooldown = (int) config('ordering.reject_cooldown_days');

            if ($cooldown > 0 && PurchaseOrderItem::where('ingredient_id', $lockedIngredient->id)
                ->whereHas('purchaseOrder', fn ($q) => $q->where('outlet_id', $outlet->id)
                    ->where('status', 'ditolak_spv')
                    ->where('approved_at', '>=', now()->subDays($cooldown)))
                ->exists()) {
                return null;
            }

            // Bulatkan ke atas ke satuan utuh (unit) — tidak ada pesanan pecahan.
            $qtyDiminta = ceil((float) $lockedIngredient->max_stock_qty - $currentStock);

            if ($qtyDiminta <= 0) {
                return null;
            }

            // Status langsung 'menunggu_approval_spv', bukan 'draft' — jalur
            // auto tidak punya langkah "submit" manusia terpisah (sistem yang
            // langsung mengajukan). 'draft' direservasi untuk PO manual yang
            // SPV susun sendiri sebelum disubmit (belum dibangun).
            $po = PurchaseOrder::where('outlet_id', $outlet->id)
                ->where('status', 'menunggu_approval_spv')
                ->where('source', 'auto')
                ->lockForUpdate()
                ->first();

            if (! $po) {
                $po = PurchaseOrder::create([
                    'outlet_id' => $outlet->id,
                    'status' => 'menunggu_approval_spv',
                    'source' => 'auto',
                    'po_no' => $this->generatePoNo(),
                ]);
            }

            if ($po->items()->where('ingredient_id', $lockedIngredient->id)->exists()) {
                return null;
            }

            return $po->items()->create([
                'ingredient_id' => $lockedIngredient->id,
                'qty_diminta' => $qtyDiminta,
            ]);
        });
    }

    protected function generatePoNo(): string
    {
        return PurchaseOrder::generatePoNo();
    }
}
