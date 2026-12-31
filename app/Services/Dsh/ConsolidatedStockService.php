<?php

namespace App\Services\Dsh;

use App\Models\ClosingStock;
use App\Models\Company;
use App\Models\DeliveryInvoice;
use App\Models\Expense;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletStockLot;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use App\Models\ProductionSetting;
use App\Models\ReturnRequest;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLot;
use App\Models\WarehouseStockMovement;
use App\Services\Scm\WarehouseLotService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

/**
 * Agregasi read-only stok bahan baku lintas outlet dan gudang pusat untuk
 * halaman konsolidasi di bawah Master Data (Admin Pusat / Manajer / Owner).
 */
class ConsolidatedStockService
{
    public const MOVEMENT_LABELS = [
        'masuk_invoice' => 'Masuk Invoice',
        'masuk_manual' => 'Belanja Outlet',
        'keluar_penjualan' => 'Penjualan Kasir',
        'penyesuaian_closing' => 'Penyesuaian Closing',
        'penyesuaian_admin' => 'Penyesuaian Admin',
        'keluar_retur_rusak' => 'Retur Rusak',
        'keluar_retur_kelebihan' => 'Retur Kelebihan',
        'buang' => 'Dibuang (Susut)',
    ];

    public const WAREHOUSE_MOVEMENT_LABELS = [
        'produksi_masuk' => 'Masuk Produksi',
        'keluar_ke_packing' => 'Keluar ke Packing',
        'penyesuaian' => 'Koreksi Stok',
        'retur_masuk' => 'Retur Masuk',
        'buang' => 'Dibuang (Susut)',
    ];

    public const LOT_SOURCE_LABELS = [
        'pengiriman' => 'Pengiriman',
        'manual' => 'Belanja Manual',
        'stok_masuk' => 'Stok Masuk POS',
        'rekonsiliasi' => 'Rekonsiliasi',
        'stok_awal' => 'Stok Awal',
    ];

    /**
     * Ringkasan KPI stok outlet, lot kedaluwarsa, stok gudang, dan kerugian closing.
     *
     * @return array{
     *     outletHabis: int,
     *     outletMenipis: int,
     *     outletExpiredLots: int,
     *     outletSoonLots: int,
     *     warehouseKosong: int,
     *     warehouseMenipis: int,
     *     warehouseExpiringLots: int,
     *     closingLossCount: int,
     *     closingLossValue: float,
     * }
     */
    public function summary(?int $outletId = null): array
    {
        $outletRows = $this->outletStocks(['outlet_id' => $outletId]);
        $today = now()->toDateString();
        $outletSoon = now()->addDays((int) config('tasks.outlet_expiry_warning_days'))->toDateString();
        $whSoon = now()->addDays((int) config('tasks.expiry_warning_days'))->toDateString();

        $outletLots = OutletStockLot::query()
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->where('qty_remaining', '>', 0)
            ->whereNotNull('expiry_date');

        $warehouse = collect(app(ScmInsightsService::class)->warehouseStock());

        $closings = ClosingStock::query()
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->where('has_kerugian', true)
            ->where('created_at', '>=', now()->subDays(30)->startOfDay());

        return [
            'outletHabis' => $outletRows->where('status', 'habis')->count(),
            'outletMenipis' => $outletRows->where('status', 'menipis')->count(),
            'outletExpiredLots' => (clone $outletLots)->where('expiry_date', '<', $today)->count(),
            'outletSoonLots' => (clone $outletLots)->whereBetween('expiry_date', [$today, $outletSoon])->count(),
            'warehouseKosong' => $warehouse->where('status', 'kosong')->count(),
            'warehouseMenipis' => $warehouse->where('status', 'menipis')->count(),
            'warehouseExpiringLots' => WarehouseStockLot::where('qty_remaining', '>', 0)
                ->whereNotNull('expiry_date')
                ->where('expiry_date', '<=', $whSoon)
                ->count(),
            'closingLossCount' => (clone $closings)->count(),
            'closingLossValue' => (float) (clone $closings)->sum('kerugian_nilai'),
        ];
    }

    /**
     * Daftar stok bahan per outlet (gabungan saldo stok dan item dengan batas global yang belum punya baris stok).
     *
     * @param  array{outlet_id?: ?int, category?: ?string, status?: ?string, search?: ?string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function outletStocks(array $filters = []): Collection
    {
        $outletId = ! empty($filters['outlet_id']) ? (int) $filters['outlet_id'] : null;
        $category = $filters['category'] ?? null;
        $statusFilter = $filters['status'] ?? null;
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));

        $outlets = Outlet::when($outletId, fn ($q) => $q->where('id', $outletId))
            ->orderBy('name')
            ->get(['id', 'name', 'is_active'])
            ->keyBy('id');

        if ($outlets->isEmpty()) {
            return collect();
        }

        $ingredients = Ingredient::query()
            ->when($category, fn ($q) => $q->where('category', $category))
            ->get(['id', 'code', 'name', 'category', 'unit', 'cost_per_unit', 'transfer_price', 'track_expiry', 'shelf_life_days', 'is_active', 'min_stock_qty', 'max_stock_qty'])
            ->keyBy('id');

        $stocks = IngredientStock::whereIn('outlet_id', $outlets->keys())
            ->get()
            ->keyBy(fn ($s) => $s->outlet_id.'|'.$s->ingredient_id);

        $today = now()->toDateString();

        $lotStats = OutletStockLot::whereIn('outlet_id', $outlets->keys())
            ->where('qty_remaining', '>', 0)
            ->selectRaw('outlet_id, ingredient_id, count(*) as lot_count, min(expiry_date) as nearest_expiry')
            ->selectRaw('sum(case when expiry_date is not null and expiry_date < ? then qty_remaining else 0 end) as expired_qty', [$today])
            ->groupBy('outlet_id', 'ingredient_id')
            ->get()
            ->keyBy(fn ($r) => $r->outlet_id.'|'.$r->ingredient_id);

        $latestIds = StockMovement::whereIn('outlet_id', $outlets->keys())
            ->selectRaw('MAX(id) as id')
            ->groupBy('outlet_id', 'ingredient_id');

        $latestMovements = StockMovement::whereIn('id', $latestIds)
            ->get(['outlet_id', 'ingredient_id', 'type', 'qty', 'invoice_code', 'created_at'])
            ->keyBy(fn ($m) => $m->outlet_id.'|'.$m->ingredient_id);

        $configuredIngredientIds = $ingredients
            ->filter(fn (Ingredient $ingredient): bool => $ingredient->min_stock_qty !== null
                && $ingredient->max_stock_qty !== null
                && (float) $ingredient->max_stock_qty > (float) $ingredient->min_stock_qty)
            ->keys();
        $thresholdKeys = $outlets->keys()->flatMap(
            fn (int|string $outletId) => $configuredIngredientIds->map(
                fn (int|string $ingredientId): string => $outletId.'|'.$ingredientId,
            ),
        );
        $keys = $stocks->keys()->merge($thresholdKeys)->unique()->values();
        $warnDays = (int) config('tasks.outlet_expiry_warning_days');

        return $keys->map(function (string $key) use ($stocks, $outlets, $ingredients, $lotStats, $latestMovements, $warnDays) {
            [$oid, $iid] = array_map('intval', explode('|', $key));
            $outlet = $outlets->get($oid);
            $ing = $ingredients->get($iid);

            if (! $outlet || ! $ing) {
                return null;
            }

            $stock = (float) ($stocks->get($key)?->current_stock ?? 0);
            $hasStockLimits = $ing->min_stock_qty !== null
                && $ing->max_stock_qty !== null
                && (float) $ing->max_stock_qty > (float) $ing->min_stock_qty;
            $min = $hasStockLimits ? (float) $ing->min_stock_qty : null;
            $par = $hasStockLimits ? (float) $ing->max_stock_qty : null;
            $lot = $lotStats->get($key);
            $expiredQty = (float) ($lot->expired_qty ?? 0);
            $usable = max(0.0, $stock - $expiredQty);

            $status = match (true) {
                $stock <= 0 => 'habis',
                $min !== null && $stock < $min => 'menipis',
                default => 'aman',
            };

            $nearestExpiry = $lot?->nearest_expiry ? Carbon::parse($lot->nearest_expiry) : null;
            $daysToExpiry = $nearestExpiry ? (int) now()->startOfDay()->diffInDays($nearestExpiry, false) : null;
            $lastMove = $latestMovements->get($key);
            $unitCost = (float) $ing->transfer_price > 0 ? (float) $ing->transfer_price : (float) $ing->cost_per_unit;

            return [
                'outlet_id' => $oid,
                'outlet_name' => $outlet->name,
                'outlet_active' => (bool) $outlet->is_active,
                'ingredient_id' => $iid,
                'ingredient_active' => (bool) $ing->is_active,
                'code' => $ing->code,
                'name' => $ing->name,
                'category' => $ing->category,
                'unit' => $ing->unit,
                'track_expiry' => (bool) $ing->track_expiry,
                'shelf_life_days' => $ing->shelf_life_days,
                'current_stock' => $stock,
                'expired_qty' => $expiredQty,
                'usable_stock' => $usable,
                'min_qty' => $min,
                'par_qty' => $par,
                'status' => $status,
                'lot_count' => (int) ($lot->lot_count ?? 0),
                'nearest_expiry' => $nearestExpiry,
                'days_to_expiry' => $daysToExpiry,
                'expiry_warning' => $daysToExpiry !== null && $daysToExpiry <= $warnDays,
                'last_movement_at' => $lastMove?->created_at,
                'last_movement_type' => $lastMove?->type,
                'last_movement_qty' => $lastMove ? (float) $lastMove->qty : null,
                'last_movement_invoice_code' => $lastMove?->invoice_code,
                'est_value' => max(0.0, $stock) * $unitCost,
            ];
        })
            ->filter()
            ->when($search !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r['name'].' '.$r['code']), $search)))
            ->when($statusFilter && $statusFilter !== 'semua', function ($c) use ($statusFilter) {
                if ($statusFilter === 'bermasalah') {
                    return $c->whereIn('status', ['habis', 'menipis']);
                }

                if ($statusFilter === 'kedaluwarsa') {
                    return $c->where('expiry_warning', true);
                }

                return $c->where('status', $statusFilter);
            })
            ->sortBy([
                fn ($a, $b) => (['habis' => 0, 'menipis' => 1, 'aman' => 2][$a['status']]) <=> (['habis' => 0, 'menipis' => 1, 'aman' => 2][$b['status']]),
                fn ($a, $b) => $a['outlet_name'] <=> $b['outlet_name'],
                fn ($a, $b) => $a['name'] <=> $b['name'],
            ])
            ->values();
    }

    /**
     * @return list<array{key: string, outlet_id: int, outlet: string, ingredient_id: int, ingredient: string, stock: float, minimum: ?float, unit: string, status: 'habis'|'menipis'}>
     */
    public function outletStockAlerts(): array
    {
        return $this->outletStocks(['status' => 'bermasalah'])
            ->filter(fn (array $row): bool => $row['outlet_active']
                && $row['ingredient_active']
                && in_array($row['status'], ['habis', 'menipis'], true))
            ->map(fn (array $row): array => [
                'key' => $row['outlet_id'].':'.$row['ingredient_id'],
                'outlet_id' => $row['outlet_id'],
                'outlet' => $row['outlet_name'],
                'ingredient_id' => $row['ingredient_id'],
                'ingredient' => $row['name'],
                'stock' => $row['current_stock'],
                'minimum' => $row['min_qty'] === null ? null : (float) $row['min_qty'],
                'unit' => $row['unit'],
                'status' => $row['status'],
            ])
            ->values()
            ->all();
    }

    /**
     * Daftar stok bahan per outlet terpaginasi.
     *
     * @param  array{outlet_id?: ?int, category?: ?string, status?: ?string, search?: ?string}  $filters
     */
    public function outletStocksPaginated(array $filters = [], int $perPage = 25, string $pageName = 'stokPage'): LengthAwarePaginatorContract
    {
        $items = $this->outletStocks($filters);
        $page = max(1, Paginator::resolveCurrentPage($pageName));

        return new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ],
        );
    }

    /**
     * Lot stok outlet aktif (qty_remaining > 0), urut kedaluwarsa terdekat.
     *
     * @param  array{outlet_id?: ?int, expiry?: ?string, search?: ?string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function outletLots(array $filters = []): Collection
    {
        $outletId = ! empty($filters['outlet_id']) ? (int) $filters['outlet_id'] : null;
        $expiry = $filters['expiry'] ?? null;
        $search = trim((string) ($filters['search'] ?? ''));
        $warnDays = (int) config('tasks.outlet_expiry_warning_days');
        $today = now()->toDateString();

        return OutletStockLot::with(['outlet:id,name', 'ingredient:id,code,name,unit', 'warehouseLot:id,lot_no'])
            ->where('qty_remaining', '>', 0)
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('lot_no', 'like', "%{$search}%")
                ->orWhereHas('ingredient', fn ($iq) => $iq->where(fn ($w) => $w
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")))))
            ->when($expiry === 'lewat', fn ($q) => $q->whereNotNull('expiry_date')->where('expiry_date', '<', $today))
            ->when($expiry === 'segera', fn ($q) => $q->whereNotNull('expiry_date')->whereBetween('expiry_date', [$today, now()->addDays($warnDays)->toDateString()]))
            ->orderByRaw('expiry_date is null')
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->limit(250)
            ->get()
            ->map(function (OutletStockLot $lot) use ($warnDays) {
                $days = $lot->daysToExpiry();
                $state = match (true) {
                    $days === null => 'tanpa_ed',
                    $days < 0 => 'lewat',
                    $days <= $warnDays => 'segera',
                    default => 'aman',
                };

                return [
                    'id' => $lot->id,
                    'outlet' => $lot->outlet?->name ?? '—',
                    'code' => $lot->ingredient?->code ?? '',
                    'name' => $lot->ingredient?->name ?? '—',
                    'unit' => $lot->ingredient?->unit ?? '',
                    'lot_no' => $lot->lot_no,
                    'warehouse_lot_no' => $lot->warehouseLot?->lot_no,
                    'source' => self::LOT_SOURCE_LABELS[$lot->source] ?? $lot->source,
                    'qty_received' => (float) $lot->qty_received,
                    'qty_remaining' => (float) $lot->qty_remaining,
                    'expiry_date' => $lot->expiry_date,
                    'days' => $days,
                    'state' => $state,
                    'received_at' => $lot->received_at,
                ];
            });
    }

    /**
     * Riwayat mutasi stok outlet (`stock_movements`) lengkap dengan referensi dokumen/order.
     *
     * @param  array{outlet_id?: ?int, type?: ?string, search?: ?string, from?: ?string, to?: ?string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function outletMovements(array $filters = [], int $limit = 200): Collection
    {
        $rows = $this->outletMovementsQuery($filters)
            ->limit($limit)
            ->get();

        return $this->mapOutletMovements($rows);
    }

    /**
     * Riwayat mutasi stok outlet terpaginasi.
     *
     * @param  array{outlet_id?: ?int, type?: ?string, search?: ?string, from?: ?string, to?: ?string}  $filters
     */
    public function outletMovementsPaginated(array $filters = [], int $perPage = 25, string $pageName = 'mutasiPage'): LengthAwarePaginatorContract
    {
        $paginator = $this->outletMovementsQuery($filters)->paginate($perPage, ['*'], $pageName);

        return $paginator->setCollection($this->mapOutletMovements($paginator->getCollection()));
    }

    /**
     * @param  array{outlet_id?: ?int, type?: ?string, search?: ?string, from?: ?string, to?: ?string}  $filters
     * @return Builder<StockMovement>
     */
    private function outletMovementsQuery(array $filters): Builder
    {
        $outletId = ! empty($filters['outlet_id']) ? (int) $filters['outlet_id'] : null;
        $type = $filters['type'] ?? null;
        $search = trim((string) ($filters['search'] ?? ''));
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : null;

        return StockMovement::with(['outlet:id,name', 'ingredient:id,code,name,unit'])
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->when($type, fn ($q) => $q->where('type', $type))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('invoice_code', 'like', "%{$search}%")
                ->orWhereHas('ingredient', fn ($iq) => $iq->where(fn ($w) => $w
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")))))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * @param  Collection<int, StockMovement>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function mapOutletMovements(Collection $rows): Collection
    {
        $refs = $this->resolveMovementRefs($rows);

        return $rows->map(function (StockMovement $m) use ($refs) {
            $refKey = $m->ref_type.'|'.$m->ref_id;

            return [
                'id' => $m->id,
                'created_at' => $m->created_at,
                'outlet' => $m->outlet?->name ?? '—',
                'code' => $m->ingredient?->code ?? '',
                'ingredient' => $m->ingredient?->name ?? '—',
                'unit' => $m->ingredient?->unit ?? '',
                'type' => $m->type,
                'type_label' => self::MOVEMENT_LABELS[$m->type] ?? $m->type,
                'qty' => (float) $m->qty,
                'invoice_code' => $m->invoice_code,
                'reference' => $refs[$refKey] ?? ($m->ref_type ? $m->ref_type.' #'.$m->ref_id : '—'),
                'note' => $m->note,
            ];
        });
    }

    /**
     * Stok gudang PT Produksi (read-only) beserta mutasi gudang terbaru.
     *
     * @param  array{category?: ?string, status?: ?string, search?: ?string}  $filters
     * @return array{items: Collection<int, array<string, mixed>>, movements: Collection<int, array<string, mixed>>}
     */
    public function warehouseStocks(array $filters = []): array
    {
        $produksiId = Company::idForOperationalRole('produksi');

        if (! $produksiId) {
            return ['items' => collect(), 'movements' => collect()];
        }

        $category = $filters['category'] ?? null;
        $statusFilter = $filters['status'] ?? null;
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $today = now()->toDateString();
        $warnDays = (int) config('tasks.expiry_warning_days');

        $stocks = WarehouseStock::with('ingredient:id,code,name,category,unit,cost_per_unit,transfer_price')
            ->where('company_id', $produksiId)
            ->get();

        $settings = ProductionSetting::pluck('min_stock_qty', 'ingredient_id');

        $lotStats = WarehouseStockLot::where('company_id', $produksiId)
            ->where('qty_remaining', '>', 0)
            ->selectRaw('ingredient_id, min(expiry_date) as nearest_expiry')
            ->selectRaw('sum(case when expiry_date is not null and expiry_date < ? then qty_remaining else 0 end) as expired_qty', [$today])
            ->groupBy('ingredient_id')
            ->get()
            ->keyBy('ingredient_id');

        $lotService = app(WarehouseLotService::class);

        $items = $stocks->map(function (WarehouseStock $ws) use ($settings, $lotStats, $lotService, $warnDays) {
            $ing = $ws->ingredient;
            if (! $ing) {
                return null;
            }

            $lot = $lotStats->get($ws->ingredient_id);
            $expired = (float) ($lot->expired_qty ?? 0);
            $current = (float) $ws->current_stock;
            $usable = max(0.0, $current - $expired);
            $min = (float) ($settings[$ws->ingredient_id] ?? 0);
            $reserved = $lotService->reservedQty($ws->ingredient_id);
            $status = $min > 0 ? ScmInsightsService::stockStatus($usable, $min) : ($usable <= 0 ? 'kosong' : 'aman');
            $nearest = $lot?->nearest_expiry ? Carbon::parse($lot->nearest_expiry) : null;
            $days = $nearest ? (int) now()->startOfDay()->diffInDays($nearest, false) : null;

            return [
                'ingredient_id' => $ws->ingredient_id,
                'code' => $ing->code,
                'name' => $ing->name,
                'category' => $ing->category,
                'unit' => $ing->unit,
                'current_stock' => $current,
                'expired_qty' => $expired,
                'usable_stock' => $usable,
                'reserved_qty' => $reserved,
                'min_qty' => $min > 0 ? $min : null,
                'status' => $status,
                'nearest_expiry' => $nearest,
                'days_to_expiry' => $days,
                'expiry_warning' => $days !== null && $days <= $warnDays,
                'est_value' => max(0.0, $current) * (float) $ing->cost_per_unit,
            ];
        })
            ->filter()
            ->when($category, fn ($c) => $c->where('category', $category))
            ->when($search !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r['name'].' '.$r['code']), $search)))
            ->when($statusFilter && $statusFilter !== 'semua', function ($c) use ($statusFilter) {
                if ($statusFilter === 'bermasalah') {
                    return $c->whereIn('status', ['kosong', 'menipis']);
                }

                if ($statusFilter === 'kedaluwarsa') {
                    return $c->where('expiry_warning', true);
                }

                $mapped = $statusFilter === 'habis' ? 'kosong' : $statusFilter;

                return $c->where('status', $mapped);
            })
            ->sortBy([
                fn ($a, $b) => (['kosong' => 0, 'menipis' => 1, 'aman' => 2][$a['status']]) <=> (['kosong' => 0, 'menipis' => 1, 'aman' => 2][$b['status']]),
                fn ($a, $b) => $a['name'] <=> $b['name'],
            ])
            ->values();

        $rawMoves = WarehouseStockMovement::with(['ingredient:id,code,name,unit', 'createdBy:id,name'])
            ->where('company_id', $produksiId)
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('invoice_code', 'like', "%{$search}%")
                ->orWhereHas('ingredient', fn ($iq) => $iq->where(fn ($w) => $w
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")))))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(80)
            ->get();

        $batchIds = $rawMoves->where('type', 'produksi_masuk')->pluck('ref_id')->filter()->unique();
        $packIds = $rawMoves->where('type', 'keluar_ke_packing')->pluck('ref_id')->filter()->unique();
        $batches = $batchIds->isNotEmpty() ? ProductionBatch::whereIn('id', $batchIds)->pluck('batch_no', 'id') : collect();
        $packs = $packIds->isNotEmpty() ? PackingOrder::with('productionBatch:id,batch_no')->whereIn('id', $packIds)->get()->keyBy('id') : collect();

        $movements = $rawMoves->map(function (WarehouseStockMovement $m) use ($batches, $packs) {
            $ref = match ($m->type) {
                'produksi_masuk' => 'Batch '.($batches[$m->ref_id] ?? '#'.$m->ref_id),
                'keluar_ke_packing' => 'Packing '.($packs[$m->ref_id]?->productionBatch?->batch_no ?? '#'.$m->ref_id),
                default => $m->note ?: '—',
            };

            return [
                'id' => $m->id,
                'created_at' => $m->created_at,
                'code' => $m->ingredient?->code ?? '',
                'ingredient' => $m->ingredient?->name ?? '—',
                'unit' => $m->ingredient?->unit ?? '',
                'type' => $m->type,
                'type_label' => self::WAREHOUSE_MOVEMENT_LABELS[$m->type] ?? $m->type,
                'qty' => (float) $m->qty,
                'reference' => $ref,
                'actor' => $m->createdBy?->name ?? 'Otomatis',
            ];
        });

        return ['items' => $items, 'movements' => $movements];
    }

    /**
     * Daftar closing stock outlet beserta rincian item yang mengalami selisih/audit.
     *
     * @param  array{outlet_id?: ?int, only_loss?: bool, from?: ?string, to?: ?string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function closingStocks(array $filters = []): Collection
    {
        return $this->closingStocksQuery($filters)
            ->limit(60)
            ->get()
            ->map(fn (ClosingStock $cs) => $this->mapClosingStock($cs));
    }

    /**
     * Daftar closing stock outlet terpaginasi.
     *
     * @param  array{outlet_id?: ?int, only_loss?: bool, from?: ?string, to?: ?string}  $filters
     */
    public function closingStocksPaginated(array $filters = [], int $perPage = 25, string $pageName = 'closingPage'): LengthAwarePaginatorContract
    {
        $paginator = $this->closingStocksQuery($filters)->paginate($perPage, ['*'], $pageName);

        return $paginator->setCollection(
            $paginator->getCollection()->map(fn (ClosingStock $cs) => $this->mapClosingStock($cs)),
        );
    }

    /**
     * @param  array{outlet_id?: ?int, only_loss?: bool, from?: ?string, to?: ?string}  $filters
     * @return Builder<ClosingStock>
     */
    private function closingStocksQuery(array $filters): Builder
    {
        $outletId = ! empty($filters['outlet_id']) ? (int) $filters['outlet_id'] : null;
        $onlyLoss = (bool) ($filters['only_loss'] ?? false);
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : null;
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : null;

        return ClosingStock::with(['outlet:id,name', 'shift.kasir:id,name', 'items.ingredient:id,code,name,unit'])
            ->when($outletId, fn ($q) => $q->where('outlet_id', $outletId))
            ->when($onlyLoss, fn ($q) => $q->where('has_kerugian', true))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** @return array<string, mixed> */
    private function mapClosingStock(ClosingStock $cs): array
    {
        $diffItems = $cs->items->filter(fn ($it) => (float) $it->selisih != 0.0)->values();

        return [
            'id' => $cs->id,
            'tanggal' => $cs->tanggal,
            'created_at' => $cs->created_at,
            'outlet' => $cs->outlet?->name ?? '—',
            'kasir' => $cs->shift?->kasir?->name ?? '—',
            'has_kerugian' => (bool) $cs->has_kerugian,
            'kerugian_nilai' => (float) $cs->kerugian_nilai,
            'total_items' => $cs->items->count(),
            'diff_count' => $diffItems->count(),
            'items' => $diffItems->map(fn ($it) => [
                'name' => $it->ingredient?->name ?? '—',
                'unit' => $it->ingredient?->unit ?? '',
                'stok_sistem' => (float) $it->stok_sistem,
                'stok_real' => (float) $it->stok_real,
                'selisih' => (float) $it->selisih,
            ])->all(),
        ];
    }

    /**
     * Resolve referensi dokumen untuk daftar mutasi outlet dalam satu batch per tabel (hindari N+1).
     *
     * @param  Collection<int, StockMovement>  $rows
     * @return array<string, string>
     */
    private function resolveMovementRefs(Collection $rows): array
    {
        $byType = $rows->groupBy('ref_type');
        $map = [];

        if ($ids = $byType->get('orders')?->pluck('ref_id')->unique()->filter()) {
            foreach (Order::whereIn('id', $ids)->pluck('invoice_no', 'id') as $id => $no) {
                $map['orders|'.$id] = $no;
            }
        }

        if ($ids = $byType->get('delivery_invoices')?->pluck('ref_id')->unique()->filter()) {
            foreach (DeliveryInvoice::whereIn('id', $ids)->pluck('invoice_no', 'id') as $id => $no) {
                $map['delivery_invoices|'.$id] = 'Invoice '.$no;
            }
        }

        if ($ids = $byType->get('closing_stocks')?->pluck('ref_id')->unique()->filter()) {
            foreach (ClosingStock::whereIn('id', $ids)->get(['id', 'tanggal']) as $cs) {
                $map['closing_stocks|'.$cs->id] = 'Closing '.$cs->tanggal?->format('d/m/Y');
            }
        }

        if ($ids = $byType->get('expenses')?->pluck('ref_id')->unique()->filter()) {
            foreach (Expense::whereIn('id', $ids)->get(['id', 'note']) as $ex) {
                $map['expenses|'.$ex->id] = 'Belanja #'.$ex->id.($ex->note ? ' · '.$ex->note : '');
            }
        }

        if ($ids = $byType->get('return_requests')?->pluck('ref_id')->unique()->filter()) {
            foreach (ReturnRequest::whereIn('id', $ids)->pluck('id') as $id) {
                $map['return_requests|'.$id] = 'Retur #'.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
            }
        }

        if ($ids = $byType->get('outlet_stock_lots')?->pluck('ref_id')->unique()->filter()) {
            foreach (OutletStockLot::whereIn('id', $ids)->pluck('lot_no', 'id') as $id => $lotNo) {
                $map['outlet_stock_lots|'.$id] = 'Lot '.$lotNo;
            }
        }

        if ($ids = $byType->get('admin_adjustment')?->pluck('ref_id')->unique()->filter()) {
            foreach (User::whereIn('id', $ids)->pluck('name', 'id') as $id => $name) {
                $map['admin_adjustment|'.$id] = 'Admin: '.$name;
            }
        }

        if ($ids = $byType->get('pos_incoming')?->pluck('ref_id')->unique()->filter()) {
            foreach (User::whereIn('id', $ids)->pluck('name', 'id') as $id => $name) {
                $map['pos_incoming|'.$id] = 'Stok Masuk · Kasir: '.$name;
            }
        }

        return $map;
    }
}
