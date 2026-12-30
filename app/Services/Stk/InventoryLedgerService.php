<?php

namespace App\Services\Stk;

use App\Models\CancellationRequest;
use App\Models\ClosingStock;
use App\Models\DeliveryInvoice;
use App\Models\DeliveryInvoiceItem;
use App\Models\Expense;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Pos\OutletLotService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryLedgerService
{
    /** @var list<string> */
    private const DERIVED_COST_MOVEMENT_TYPES = [
        'keluar_penjualan',
        'penyesuaian_closing',
        'buang',
        'keluar_retur_kelebihan',
        'keluar_retur_rusak',
        'penyesuaian_admin',
    ];

    /**
     * @param  array{outlet_id:int,ingredient_id:int,type:string,qty:int|float|string,ref_type:string,ref_id:int,note?:?string,created_at?:Carbon|string|null}  $attributes
     */
    public function recordMovement(array $attributes): StockMovement
    {
        return DB::transaction(function () use ($attributes): StockMovement {
            IngredientStock::query()
                ->where('outlet_id', $attributes['outlet_id'])
                ->where('ingredient_id', $attributes['ingredient_id'])
                ->lockForUpdate()
                ->first();

            $movement = StockMovement::create($attributes + [
                'unit_cost' => null,
                'total_cost' => null,
            ]);

            $this->refreshCostSnapshots((int) $movement->outlet_id, (int) $movement->ingredient_id);

            return $movement->fresh();
        });
    }

    public function recordApprovedRefund(Order $order, CancellationRequest $cancellation): void
    {
        if (StockMovement::query()
            ->where('ref_type', 'cancellation_requests')
            ->where('ref_id', $cancellation->id)
            ->exists()) {
            return;
        }

        $deductedIngredients = StockMovement::query()
            ->where('ref_type', 'orders')
            ->where('ref_id', $order->id)
            ->where('type', 'keluar_penjualan')
            ->where('qty', '<', 0)
            ->selectRaw('ingredient_id, SUM(ABS(qty)) as qty, SUM(total_cost) as total_cost, SUM(ABS(qty) * unit_cost) as weighted_unit_cost, SUM(CASE WHEN unit_cost IS NOT NULL AND total_cost IS NOT NULL THEN total_cost ELSE 0 END) as costed_total_cost, COUNT(*) as movement_count, COUNT(total_cost) as costed_movement_count, COUNT(unit_cost) as costed_unit_movement_count, SUM(CASE WHEN unit_cost IS NOT NULL AND total_cost IS NOT NULL THEN 1 ELSE 0 END) as fully_costed_count')
            ->groupBy('ingredient_id')
            ->get();

        foreach ($deductedIngredients as $deductedIngredient) {
            $quantity = (float) $deductedIngredient->qty;

            if ($quantity <= 0) {
                continue;
            }

            $movementCount = (int) $deductedIngredient->movement_count;
            $fullyCostedCount = (int) $deductedIngredient->fully_costed_count;
            $hasCompleteCost = (int) $deductedIngredient->costed_movement_count === $movementCount
                && (int) $deductedIngredient->costed_unit_movement_count === $movementCount;

            if ($hasCompleteCost) {
                $refundTotalCost = (float) $deductedIngredient->total_cost;
                $refundUnitCost = round((float) $deductedIngredient->weighted_unit_cost / $quantity, 4);
            } elseif ($fullyCostedCount > 0) {
                $refundTotalCost = round((float) $deductedIngredient->costed_total_cost, 2);
                $refundUnitCost = round($refundTotalCost / $quantity, 4);
            } else {
                $refundTotalCost = null;
                $refundUnitCost = null;
            }

            app(OutletLotService::class)->increase(
                (int) $order->outlet_id,
                (int) $deductedIngredient->ingredient_id,
                $quantity,
                'REFUND-'.$cancellation->id,
                'refund',
                at: now(),
            );

            $this->recordMovement([
                'outlet_id' => (int) $order->outlet_id,
                'ingredient_id' => (int) $deductedIngredient->ingredient_id,
                'type' => 'masuk_manual',
                'qty' => $quantity,
                'unit_cost' => $refundUnitCost,
                'total_cost' => $refundTotalCost,
                'ref_type' => 'cancellation_requests',
                'ref_id' => (int) $cancellation->id,
                'note' => 'Refund disetujui untuk '.$order->invoice_no,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * @param  array{outlet_id?:int|null,ingredient_id?:int|null,ingredient_ids?:array<int, int>,search?:string|null,from?:string|null,to?:string|null,sort_direction?:string}  $filters
     */
    public function paginate(array $filters = [], int $perPage = 25, string $pageName = 'ledgerPage'): LengthAwarePaginator
    {
        $rows = $this->rows($filters);
        $page = Paginator::resolveCurrentPage($pageName);

        return new Paginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => $pageName],
        );
    }

    /**
     * @param  array{outlet_id?:int|null,ingredient_id?:int|null,ingredient_ids?:array<int, int>,search?:string|null,from?:string|null,to?:string|null,sort_direction?:string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(array $filters = []): Collection
    {
        [$from, $to] = $this->dateRange($filters);
        $sortDirection = in_array($filters['sort_direction'] ?? 'desc', ['asc', 'desc'], true)
            ? $filters['sort_direction'] ?? 'desc'
            : 'desc';
        $movements = StockMovement::query()
            ->with(['outlet:id,name', 'ingredient:id,code,name,unit'])
            ->when(filled($filters['outlet_id'] ?? null), fn ($query) => $query->where('outlet_id', $filters['outlet_id']))
            ->when(filled($filters['ingredient_id'] ?? null), fn ($query) => $query->where('ingredient_id', $filters['ingredient_id']))
            ->when(filled($filters['ingredient_ids'] ?? null), fn ($query) => $query->whereIn('ingredient_id', $filters['ingredient_ids']))
            ->when(filled($filters['search'] ?? null), function ($query) use ($filters): void {
                $search = trim((string) $filters['search']);
                $query->whereHas('ingredient', fn ($ingredientQuery) => $ingredientQuery
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%"));
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($movements->isEmpty()) {
            return collect();
        }

        $currentStocks = IngredientStock::query()
            ->whereIn('outlet_id', $movements->pluck('outlet_id')->unique())
            ->whereIn('ingredient_id', $movements->pluck('ingredient_id')->unique())
            ->get(['outlet_id', 'ingredient_id', 'current_stock'])
            ->keyBy(fn (IngredientStock $stock): string => $stock->outlet_id.'|'.$stock->ingredient_id);
        $invoicePrices = $this->invoicePrices($movements);
        $references = $this->resolveReferences($movements);

        return $movements
            ->groupBy(fn (StockMovement $movement): string => $movement->outlet_id.'|'.$movement->ingredient_id)
            ->flatMap(function (EloquentCollection|Collection $group) use ($currentStocks, $invoicePrices, $references, $from, $to): Collection {
                /** @var StockMovement $first */
                $first = $group->first();
                $key = $first->outlet_id.'|'.$first->ingredient_id;
                $currentQuantity = (float) ($currentStocks->get($key)?->current_stock ?? 0);
                $openingQuantity = $currentQuantity - (float) $group->sum('qty');
                $inventoryValue = null;
                $balanceQuantity = $openingQuantity;
                $rows = collect();

                foreach ($group as $movement) {
                    $quantity = (float) $movement->qty;
                    $movementUnitCost = $movement->unit_cost !== null
                        ? (float) $movement->unit_cost
                        : $this->movementUnitCost($movement, $inventoryValue, $balanceQuantity, $invoicePrices);
                    $movementTotalCost = $movement->total_cost !== null
                        ? (float) $movement->total_cost
                        : ($movementUnitCost === null ? null : round(abs($quantity) * $movementUnitCost, 2));

                    [$inventoryValue, $balanceQuantity] = $this->applyMovementToBalance(
                        $quantity,
                        $movementUnitCost,
                        $movementTotalCost,
                        $inventoryValue,
                        $balanceQuantity,
                    );

                    $date = $movement->created_at;
                    $details = $this->movementDetails($movement, $references);

                    if (($from && $date?->lt($from)) || ($to && $date?->gt($to))) {
                        continue;
                    }

                    $unit = $movement->ingredient?->unit ?? '';
                    $balancePrice = $inventoryValue !== null && $balanceQuantity > 0
                        ? round($inventoryValue / $balanceQuantity, 4)
                        : null;

                    $rows->push([
                        'id' => $movement->id,
                        'date' => $date,
                        'ingredient_id' => $movement->ingredient_id,
                        'outlet' => $movement->outlet?->name ?? '—',
                        'ingredient' => $movement->ingredient?->name ?? '—',
                        'ingredient_code' => $movement->ingredient?->code ?? '',
                        'unit' => $unit,
                        'reference' => $details['reference'],
                        'description' => $details['description'],
                        'incoming_unit' => $quantity > 0 ? $quantity : null,
                        'incoming_price' => $quantity > 0 ? $movementUnitCost : null,
                        'incoming_total' => $quantity > 0 ? $movementTotalCost : null,
                        'outgoing_unit' => $quantity < 0 ? abs($quantity) : null,
                        'outgoing_price' => $quantity < 0 ? $movementUnitCost : null,
                        'outgoing_total' => $quantity < 0 ? $movementTotalCost : null,
                        'balance_unit' => $balanceQuantity,
                        'balance_price' => $balancePrice,
                        'balance_total' => $inventoryValue,
                    ]);
                }

                return $rows;
            })
            ->sortBy([
                ['date', $sortDirection],
                ['id', $sortDirection],
            ])
            ->values();
    }

    /**
     * Reconcile derived cost snapshots when an offline order is synced out of order.
     */
    public function reconcileOutOfOrderOrder(Order $order, Carbon $at): void
    {
        $ingredientIds = StockMovement::query()
            ->where('ref_type', 'orders')
            ->where('ref_id', $order->id)
            ->distinct()
            ->pluck('ingredient_id');

        if ($ingredientIds->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($order, $at, $ingredientIds): void {
            foreach ($ingredientIds as $ingredientId) {
                $hasNewerMovement = StockMovement::query()
                    ->where('outlet_id', $order->outlet_id)
                    ->where('ingredient_id', $ingredientId)
                    ->where('created_at', '>', $at)
                    ->exists();

                if (! $hasNewerMovement) {
                    continue;
                }

                IngredientStock::query()
                    ->where('outlet_id', $order->outlet_id)
                    ->where('ingredient_id', $ingredientId)
                    ->lockForUpdate()
                    ->first();

                StockMovement::query()
                    ->where('outlet_id', $order->outlet_id)
                    ->where('ingredient_id', $ingredientId)
                    ->where('created_at', '>=', $at)
                    ->whereIn('type', self::DERIVED_COST_MOVEMENT_TYPES)
                    ->update(['unit_cost' => null, 'total_cost' => null]);

                $this->refreshCostSnapshots((int) $order->outlet_id, (int) $ingredientId);
            }
        });
    }

    private function refreshCostSnapshots(int $outletId, int $ingredientId): void
    {
        $movements = StockMovement::query()
            ->where('outlet_id', $outletId)
            ->where('ingredient_id', $ingredientId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($movements->isEmpty()) {
            return;
        }

        $currentQuantity = (float) IngredientStock::query()
            ->where('outlet_id', $outletId)
            ->where('ingredient_id', $ingredientId)
            ->value('current_stock');
        $openingQuantity = $currentQuantity - (float) $movements->sum('qty');
        $invoicePrices = $this->invoicePrices($movements);
        $inventoryValue = null;
        $balanceQuantity = $openingQuantity;

        foreach ($movements as $movement) {
            $quantity = (float) $movement->qty;
            $unitCost = $movement->unit_cost !== null
                ? (float) $movement->unit_cost
                : $this->movementUnitCost($movement, $inventoryValue, $balanceQuantity, $invoicePrices);
            $totalCost = $movement->total_cost !== null
                ? (float) $movement->total_cost
                : ($unitCost === null ? null : round(abs($quantity) * $unitCost, 2));

            [$inventoryValue, $balanceQuantity] = $this->applyMovementToBalance(
                $quantity,
                $unitCost,
                $totalCost,
                $inventoryValue,
                $balanceQuantity,
            );

            DB::table('stock_movements')
                ->where('id', $movement->id)
                ->update(['unit_cost' => $unitCost, 'total_cost' => $totalCost]);
        }
    }

    /**
     * @return array{0:?float,1:float}
     */
    private function applyMovementToBalance(
        float $quantity,
        ?float $unitCost,
        ?float $totalCost,
        ?float $inventoryValue,
        float $balanceQuantity,
    ): array {
        $previousBalance = $balanceQuantity;
        $balanceQuantity += $quantity;

        if ($quantity > 0) {
            if ($previousBalance < 0) {
                if ($balanceQuantity > 0) {
                    $positiveValue = $unitCost !== null
                        ? round($balanceQuantity * $unitCost, 2)
                        : ($totalCost !== null ? round($totalCost * ($balanceQuantity / $quantity), 2) : null);

                    if ($positiveValue !== null) {
                        $inventoryValue = $positiveValue;
                    }
                }
            } elseif ($totalCost !== null) {
                $inventoryValue = round(($inventoryValue ?? 0.0) + $totalCost, 2);
            }
        } elseif ($quantity < 0) {
            if ($totalCost !== null && $inventoryValue !== null) {
                $inventoryValue = round($inventoryValue - $totalCost, 2);
            }
        }

        if ($balanceQuantity <= 0) {
            $inventoryValue = null;
        }

        return [$inventoryValue, $balanceQuantity];
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     * @return array<string, float>
     */
    private function invoicePrices(Collection $movements): array
    {
        $invoiceIds = $movements
            ->where('ref_type', 'delivery_invoices')
            ->pluck('ref_id')
            ->unique()
            ->values();

        if ($invoiceIds->isEmpty()) {
            return [];
        }

        return DeliveryInvoiceItem::query()
            ->whereIn('delivery_invoice_id', $invoiceIds)
            ->get(['delivery_invoice_id', 'ingredient_id', 'unit_price'])
            ->mapWithKeys(fn (DeliveryInvoiceItem $item): array => [
                $item->delivery_invoice_id.'|'.$item->ingredient_id => (float) $item->unit_price,
            ])
            ->all();
    }

    /**
     * @param  array<string, float>  $invoicePrices
     */
    private function movementUnitCost(StockMovement $movement, ?float $inventoryValue, float $balanceQuantity, array $invoicePrices = []): ?float
    {
        $invoicePrice = $invoicePrices[$movement->ref_id.'|'.$movement->ingredient_id] ?? null;

        if ($invoicePrice !== null && (($movement->type === 'masuk_invoice' && (float) $movement->qty > 0) || ($movement->type === 'koreksi_invoice' && (float) $movement->qty < 0))) {
            return round($invoicePrice, 4);
        }

        if ($inventoryValue === null || $balanceQuantity <= 0) {
            return null;
        }

        return round($inventoryValue / $balanceQuantity, 4);
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     * @return array<string, string>
     */
    private function resolveReferences(Collection $movements): array
    {
        $byType = $movements->groupBy('ref_type');
        $references = [];

        if ($ids = $byType->get('orders')?->pluck('ref_id')->unique()->filter()) {
            $orders = Order::query()->whereIn('id', $ids)->get(['id', 'invoice_no'])->keyBy('id');

            foreach ($orders as $order) {
                $references['orders|'.$order->id] = $order->invoice_no;
            }
        }

        if ($ids = $byType->get('cancellation_requests')?->pluck('ref_id')->unique()->filter()) {
            foreach (CancellationRequest::query()->with('order:id,invoice_no')->whereIn('id', $ids)->get() as $cancellation) {
                $invoiceNumber = $cancellation->order?->invoice_no;
                $references['cancellation_requests|'.$cancellation->id] = $invoiceNumber ?? 'INV tidak tersedia';
            }
        }

        if ($ids = $byType->get('delivery_invoices')?->pluck('ref_id')->unique()->filter()) {
            foreach (DeliveryInvoice::query()->whereIn('id', $ids)->get(['id', 'invoice_no']) as $invoice) {
                $references['delivery_invoices|'.$invoice->id] = $invoice->invoice_no;
            }
        }

        if ($ids = $byType->get('closing_stocks')?->pluck('ref_id')->unique()->filter()) {
            foreach (ClosingStock::query()->whereIn('id', $ids)->get(['id', 'tanggal']) as $closing) {
                $references['closing_stocks|'.$closing->id] = 'Closing · '.$closing->tanggal?->format('d/m/Y');
            }
        }

        if ($ids = $byType->get('admin_adjustment')?->pluck('ref_id')->unique()->filter()) {
            foreach (User::query()->whereIn('id', $ids)->pluck('name', 'id') as $id => $name) {
                $references['admin_adjustment|'.$id] = $name;
            }
        }

        if ($ids = $byType->get('expenses')?->pluck('ref_id')->unique()->filter()) {
            foreach (Expense::query()->whereIn('id', $ids)->get(['id', 'note']) as $expense) {
                $references['expenses|'.$expense->id] = '#'.$expense->id;
            }
        }

        if ($ids = $byType->get('pos_incoming')?->pluck('ref_id')->unique()->filter()) {
            foreach (User::query()->whereIn('id', $ids)->pluck('name', 'id') as $id => $name) {
                $references['pos_incoming|'.$id] = $name;
            }
        }

        if ($ids = $byType->get('return_requests')?->pluck('ref_id')->unique()->filter()) {
            foreach ($ids as $id) {
                $references['return_requests|'.$id] = 'Retur #'.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
            }
        }

        return $references;
    }

    /**
     * @param  array<string, string>  $references
     * @return array{reference:string,description:string}
     */
    private function movementDetails(StockMovement $movement, array $references): array
    {
        $reference = $references[$movement->ref_type.'|'.$movement->ref_id] ?? ($movement->ref_type.' #'.$movement->ref_id);

        if ($movement->ref_type === 'closing_stocks') {
            return [
                'reference' => $reference,
                'description' => (float) $movement->qty < 0 ? 'Hilang/Rugi' : 'Revisi Kasir',
            ];
        }

        if ($movement->type === 'penyesuaian_admin' && (float) $movement->qty > 0) {
            return ['reference' => $reference, 'description' => 'Lebih'];
        }

        $description = match (true) {
            $movement->ref_type === 'orders' => 'Penjualan',
            $movement->ref_type === 'cancellation_requests' => 'Refund',
            in_array($movement->type, ['buang', 'keluar_retur_rusak'], true) => 'Hilang/Rugi',
            $movement->type === 'keluar_retur_kelebihan' => 'Retur Kelebihan',
            $movement->type === 'masuk_invoice' => 'Penerimaan',
            $movement->type === 'masuk_manual' => 'Datang',
            $movement->type === 'koreksi_invoice' => 'Koreksi Invoice',
            $movement->type === 'keluar_penjualan' => 'Penjualan',
            $movement->type === 'penyesuaian_admin' => 'Koreksi Admin',
            default => ucfirst(str_replace('_', ' ', $movement->type)),
        };

        return ['reference' => $reference, 'description' => $description];
    }

    /**
     * @param  array{from?:string|null,to?:string|null}  $filters
     * @return array{0:?Carbon,1:?Carbon}
     */
    private function dateRange(array $filters): array
    {
        $from = filled($filters['from'] ?? null) ? Carbon::parse($filters['from'])->startOfDay() : null;
        $to = filled($filters['to'] ?? null) ? Carbon::parse($filters['to'])->endOfDay() : null;

        if ($from && $to && $from->gt($to)) {
            return [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        return [$from, $to];
    }
}
