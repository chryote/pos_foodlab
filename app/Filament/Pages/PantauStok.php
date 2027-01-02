<?php

namespace App\Filament\Pages;

use App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\Idr;
use App\Filament\Support\TableExporter;
use App\Models\DeliveryInvoice;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Models\OutletRestockOrder;
use App\Models\StockCorrectionRequest;
use App\Models\StockMovement;
use App\Services\ActivityLogger;
use App\Services\Dsh\ConsolidatedStockService;
use App\Services\Stk\InventoryLedgerService;
use App\Support\Documents;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\WithPagination;

/**
 * Konsolidasi tampilan stok (outlet + mutasi + closing stock)
 * di bawah grup Master Data untuk Admin Pusat / Manajer Holding / Owner.
 */
class PantauStok extends Page
{
    use WithPagination;

    public const PAGE_OPTIONS = [15, 25, 50, 100];

    protected string $view = 'filament.pages.pantau-stok';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Stok Outlet';

    protected static ?string $title = 'Stok Outlet';

    protected static ?string $slug = 'pantau-stok';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 4;

    public string $tab = 'stok_outlet';

    public string|int|null $outletId = '';

    public string|int|null $stockOutletId = '';

    public string|int|null $invoiceOutletId = '';

    public ?string $category = '';

    public ?string $status = 'semua';

    public ?string $search = '';

    public ?string $movementType = '';

    public bool $onlyLoss = false;

    public ?string $from = null;

    public ?string $to = null;

    public int $perPage = 25;

    /** @var array<int, bool> */
    public array $restockSelection = [];

    /** @var array<int, int|float|string> */
    public array $restockQuantities = [];

    public function mount(): void
    {
        $requestedOutletId = request()->query('outlet_id');

        if (is_numeric($requestedOutletId) && Outlet::query()->whereKey((int) $requestedOutletId)->exists()) {
            $this->stockOutletId = (string) $requestedOutletId;
            $this->invoiceOutletId = $this->stockOutletId;

            return;
        }

        $this->stockOutletId = (string) (Outlet::query()->orderBy('created_at')->orderBy('id')->value('id') ?? '');
        $this->invoiceOutletId = $this->stockOutletId;
    }

    public function updatedTab(string $value): void
    {
        if (! in_array($value, ['stok_outlet', 'invoice_outlet', 'mutasi', 'closing'], true)) {
            $this->tab = 'stok_outlet';
        }

        if ($this->tab !== 'stok_outlet') {
            $this->restockSelection = [];
            $this->restockQuantities = [];
            $this->dispatch('close-modal', id: 'confirm-outlet-restock');
        }
    }

    public function updatedOutletId(): void
    {
        $this->resetAllPages();
    }

    public function updatedStockOutletId(): void
    {
        if (! is_numeric($this->stockOutletId) || ! Outlet::query()->whereKey((int) $this->stockOutletId)->exists()) {
            $this->stockOutletId = (string) (Outlet::query()->orderBy('created_at')->orderBy('id')->value('id') ?? '');
        }

        $this->restockSelection = [];
        $this->restockQuantities = [];
        $this->dispatch('close-modal', id: 'confirm-outlet-restock');
        $this->resetPage('stokPage');
        $this->resetPage('restockPage');
    }

    public function updatedInvoiceOutletId(): void
    {
        if (! is_numeric($this->invoiceOutletId) || ! Outlet::query()->whereKey((int) $this->invoiceOutletId)->exists()) {
            $this->invoiceOutletId = (string) (Outlet::query()->orderBy('created_at')->orderBy('id')->value('id') ?? '');
        }
    }

    public function updatedCategory(): void
    {
        $this->resetAllPages();
    }

    public function updatedStatus(): void
    {
        $this->resetAllPages();
    }

    public function updatedSearch(): void
    {
        $this->resetAllPages();
    }

    public function updatedMovementType(): void
    {
        $this->resetAllPages();
    }

    public function updatedOnlyLoss(): void
    {
        $this->resetAllPages();
    }

    public function updatedFrom(): void
    {
        $this->resetAllPages();
    }

    public function updatedTo(): void
    {
        $this->resetAllPages();
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, self::PAGE_OPTIONS, true)) {
            $this->perPage = 25;
        }

        $this->resetAllPages();
    }

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    /** @return array<int, string> */
    public function outletOptions(): array
    {
        return Outlet::query()->orderBy('created_at')->orderBy('id')->pluck('name', 'id')->all();
    }

    /** @return array<string, mixed> */
    public function getSummary(): array
    {
        return app(ConsolidatedStockService::class)->summary($this->resolvedOutletId());
    }

    /** @return Collection<int, array<string, mixed>> */
    public function getOutletStocks(): Collection
    {
        return app(ConsolidatedStockService::class)->outletStocks($this->outletStockFilters());
    }

    public function getOutletStocksPaginated(): LengthAwarePaginator
    {
        return app(ConsolidatedStockService::class)->outletStocksPaginated($this->outletStockFilters(), $this->resolvedPerPage(), 'stokPage');
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function getInvoiceOutletSections(): Collection
    {
        $invoices = DeliveryInvoice::query()
            ->where('status', 'disetujui')
            ->whereNotNull('stock_posted_at')
            ->whereHas('items')
            ->when($this->resolvedInvoiceOutletId(), fn ($query, int $outletId) => $query->where('outlet_id', $outletId))
            ->with('items:id,delivery_invoice_id,ingredient_id,qty_posted,unit_price')
            ->orderByDesc('stock_posted_at')
            ->orderByDesc('id')
            ->get();

        $sections = $invoices->map(fn (DeliveryInvoice $invoice): array => [
            'key' => 'delivery-'.$invoice->id,
            'invoice_no' => $invoice->invoice_no,
            'outlet_id' => (int) $invoice->outlet_id,
            'date' => $invoice->stock_posted_at,
            'items' => $invoice->items->map(fn ($item): array => [
                'ingredient_id' => (int) $item->ingredient_id,
                'qty' => (float) $item->qty_posted,
                'unit_price' => (float) $item->unit_price,
                'total_price' => round((float) $item->qty_posted * (float) $item->unit_price, 2),
            ]),
            'invoice_id' => $invoice->id,
            'invoice_code' => null,
        ]);

        $manualInvoiceMovements = StockMovement::query()
            ->where('type', 'masuk_manual')
            ->where('qty', '>', 0)
            ->whereNotNull('invoice_code')
            ->where('invoice_code', '!=', '')
            ->when($this->resolvedInvoiceOutletId(), fn ($query, int $outletId) => $query->where('outlet_id', $outletId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'outlet_id', 'ingredient_id', 'invoice_code', 'qty', 'unit_cost', 'total_cost', 'created_at'])
            ->groupBy(fn (StockMovement $movement): string => $movement->outlet_id.'|'.$movement->invoice_code)
            ->map(function (Collection $movements): array {
                $movement = $movements->first();

                return [
                    'key' => 'manual-'.$movement->outlet_id.'-'.$movement->invoice_code,
                    'invoice_no' => $movement->invoice_code,
                    'outlet_id' => (int) $movement->outlet_id,
                    'date' => $movements->max('created_at'),
                    'items' => $movements
                        ->groupBy('ingredient_id')
                        ->map(function (Collection $ingredientMovements): array {
                            $qty = (float) $ingredientMovements->sum(fn (StockMovement $row): float => (float) $row->qty);
                            $hasPrice = $ingredientMovements->contains(fn (StockMovement $row): bool => $row->total_cost !== null || $row->unit_cost !== null);
                            $totalPrice = $hasPrice
                                ? (float) $ingredientMovements->sum(fn (StockMovement $row): float => $row->total_cost !== null
                                    ? (float) $row->total_cost
                                    : (float) $row->unit_cost * (float) $row->qty)
                                : null;

                            return [
                                'ingredient_id' => (int) $ingredientMovements->first()->ingredient_id,
                                'qty' => $qty,
                                'unit_price' => $totalPrice !== null && $qty > 0 ? round($totalPrice / $qty, 4) : null,
                                'total_price' => $totalPrice,
                            ];
                        })
                        ->values(),
                    'invoice_id' => null,
                    'invoice_code' => $movement->invoice_code,
                ];
            });

        $sections = $sections->concat($manualInvoiceMovements)
            ->sortByDesc('date')
            ->values();

        $ingredientIds = $sections->flatMap(fn (array $section): Collection => collect($section['items'])->pluck('ingredient_id'))->unique();
        $ingredients = Ingredient::query()
            ->whereIn('id', $ingredientIds)
            ->get(['id', 'code', 'name', 'category', 'unit', 'min_stock_qty', 'max_stock_qty'])
            ->keyBy('id');

        return $sections
            ->map(function (array $section) use ($ingredients): array {
                $section['rows'] = collect($section['items'])
                    ->map(function (array $item) use ($section, $ingredients): ?array {
                        $ingredient = $ingredients->get($item['ingredient_id']);
                        if (! $ingredient) {
                            return null;
                        }

                        if (($this->category && $ingredient->category !== $this->category)
                            || ($this->search && ! str_contains(mb_strtolower($ingredient->name.' '.$ingredient->code), mb_strtolower(trim($this->search))))) {
                            return null;
                        }

                        $hasStockLimits = $ingredient->min_stock_qty !== null
                            && $ingredient->max_stock_qty !== null
                            && (float) $ingredient->max_stock_qty > (float) $ingredient->min_stock_qty;

                        return [
                            ...$item,
                            'outlet_id' => $section['outlet_id'],
                            'ingredient_id' => (int) $ingredient->id,
                            'name' => $ingredient->name,
                            'code' => $ingredient->code,
                            'category' => $ingredient->category,
                            'unit' => $ingredient->unit,
                            'min_qty' => $hasStockLimits ? (float) $ingredient->min_stock_qty : null,
                            'par_qty' => $hasStockLimits ? (float) $ingredient->max_stock_qty : null,
                        ];
                    })
                    ->filter()
                    ->values();

                return $section;
            })
            ->filter(fn (array $section): bool => $section['rows']->isNotEmpty())
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function getSelectedRestockRows(): Collection
    {
        $outletId = $this->resolvedStockOutletId();
        $selectedIds = collect($this->restockSelection)
            ->filter(fn (mixed $selected): bool => $selected === true || $selected === 1 || $selected === '1')
            ->keys()
            ->map(fn (string|int $id): int => (int) $id);

        if ($outletId === null || $selectedIds->isEmpty()) {
            return collect();
        }

        return app(ConsolidatedStockService::class)
            ->outletStocks(['outlet_id' => $outletId])
            ->whereIn('ingredient_id', $selectedIds)
            ->values();
    }

    public function getRestockOrdersPaginated(): LengthAwarePaginator
    {
        $outletId = $this->resolvedStockOutletId();

        return OutletRestockOrder::query()
            ->where('outlet_id', $outletId)
            ->with('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage, ['*'], 'restockPage');
    }

    /** @return list<array{key: string, outlet_id: int, outlet: string, ingredient_id: int, ingredient: string, stock: float, minimum: ?float, unit: string, status: 'habis'|'menipis'}> */
    public function getLowStockAlerts(): array
    {
        return app(ConsolidatedStockService::class)->outletStockAlerts();
    }

    public function checkLowStock(): void
    {
        if ($this->tab === 'stok_outlet') {
            $this->dispatch('stock-alerts-checked', items: $this->getLowStockAlerts());
        }
    }

    public function toggleRestockItem(int $ingredientId): void
    {
        abort_unless(AdminPusatAccess::check() && $this->tab === 'stok_outlet', 403);

        $outletId = $this->resolvedStockOutletId();
        if ($outletId === null) {
            return;
        }

        $row = app(ConsolidatedStockService::class)
            ->outletStocks(['outlet_id' => $outletId])
            ->firstWhere('ingredient_id', $ingredientId);

        if (! $row || ! $row['outlet_active'] || ! $row['ingredient_active'] || $row['min_qty'] === null || $row['par_qty'] === null || (float) $row['par_qty'] <= (float) $row['min_qty']) {
            return;
        }

        if (! empty($this->restockSelection[$ingredientId])) {
            unset($this->restockSelection[$ingredientId], $this->restockQuantities[$ingredientId]);
        } else {
            $this->restockSelection[$ingredientId] = true;
            $this->restockQuantities[$ingredientId] = max(0, round((float) $row['par_qty'] - (float) $row['current_stock'], 4));
        }

    }

    public function openRestockConfirmation(): void
    {
        abort_unless(AdminPusatAccess::check() && $this->tab === 'stok_outlet', 403);

        if ($this->getSelectedRestockRows()->isEmpty()) {
            Notification::make()->title('Pilih minimal satu bahan untuk re-stok.')->warning()->send();

            return;
        }

        $this->dispatch('open-modal', id: 'confirm-outlet-restock');
    }

    public function closeRestockConfirmation(): void
    {
        $this->dispatch('close-modal', id: 'confirm-outlet-restock');
    }

    public function confirmRestock(): void
    {
        abort_unless(AdminPusatAccess::check() && $this->tab === 'stok_outlet', 403);

        $outletId = $this->resolvedStockOutletId();
        $outlet = Outlet::query()->where('is_active', true)->findOrFail($outletId);
        $selectedIds = collect($this->restockSelection)
            ->filter(fn (mixed $selected): bool => $selected === true || $selected === 1 || $selected === '1')
            ->keys()
            ->map(fn (string|int $id): int => (int) $id);

        if ($selectedIds->isEmpty()) {
            $this->addError('restockSelection', 'Pilih minimal satu bahan untuk re-stok.');

            return;
        }

        $rows = app(ConsolidatedStockService::class)
            ->outletStocks(['outlet_id' => $outlet->id])
            ->keyBy('ingredient_id');
        $rules = [
            'restockSelection' => ['required', 'array', 'min:1'],
            'restockQuantities' => ['required', 'array'],
        ];

        foreach ($selectedIds as $ingredientId) {
            $row = $rows->get($ingredientId);

            if (! $row || ! $row['outlet_active'] || ! $row['ingredient_active'] || $row['min_qty'] === null || $row['par_qty'] === null || (float) $row['par_qty'] <= (float) $row['min_qty']) {
                abort(422, 'Data bahan atau batas stok sudah berubah. Muat ulang halaman sebelum melanjutkan.');
            }

            $rules["restockQuantities.{$ingredientId}"] = ['required', 'integer', 'gt:0'];
        }

        Validator::make([
            'restockSelection' => $this->restockSelection,
            'restockQuantities' => $this->restockQuantities,
        ], $rules)->validate();

        $ingredients = Ingredient::query()
            ->whereIn('id', $selectedIds)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');
        $ledgerRows = app(InventoryLedgerService::class)->rows([
            'outlet_id' => $outlet->id,
            'ingredient_ids' => $selectedIds->all(),
            'sort_direction' => 'desc',
        ]);
        $latestLedgerRows = $ledgerRows->unique('ingredient_id')->keyBy('ingredient_id');
        $latestIncomingPrices = $ledgerRows
            ->filter(fn (array $row): bool => $row['incoming_price'] !== null)
            ->unique('ingredient_id')
            ->mapWithKeys(fn (array $row): array => [$row['ingredient_id'] => (float) $row['incoming_price']]);

        $order = DB::transaction(function () use ($outlet, $selectedIds, $ingredients, $latestLedgerRows, $latestIncomingPrices): OutletRestockOrder {
            $order = OutletRestockOrder::query()->create([
                'outlet_id' => $outlet->id,
                'created_by' => Auth::id(),
                'invoice_code' => $this->generateRestockInvoiceCode(),
            ]);

            foreach ($selectedIds as $ingredientId) {
                $ingredient = $ingredients->get($ingredientId);
                abort_unless($ingredient, 422, 'Data bahan order re-stok sudah berubah. Muat ulang halaman sebelum melanjutkan.');

                $ledgerRow = $latestLedgerRows->get($ingredientId);
                $unitPrice = $latestIncomingPrices->get($ingredientId)
                    ?? $ledgerRow['balance_price']
                    ?? (float) $ingredient->cost_per_unit;
                $qty = (float) $this->restockQuantities[$ingredientId];

                $order->items()->create([
                    'ingredient_id' => $ingredient->id,
                    'ingredient_code' => $ingredient->code,
                    'ingredient_name' => $ingredient->name,
                    'unit' => $ingredient->unit,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'subtotal' => round($qty * $unitPrice, 2),
                ]);
            }

            return $order;
        });

        $this->dispatch('close-modal', id: 'confirm-outlet-restock');
        $this->redirect(Documents::printUrl('outlet_restock', $order), navigate: false);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function getOutletMovements(): Collection
    {
        return app(ConsolidatedStockService::class)->outletMovements($this->outletMovementFilters());
    }

    public function getOutletMovementsPaginated(): LengthAwarePaginator
    {
        return app(ConsolidatedStockService::class)->outletMovementsPaginated($this->outletMovementFilters(), $this->resolvedPerPage(), 'mutasiPage');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function getOutletLots(): Collection
    {
        return app(ConsolidatedStockService::class)->outletLots([
            'outlet_id' => $this->resolvedOutletId(),
            'expiry' => 'semua',
            'search' => $this->search,
        ]);
    }

    /** @return array{items: Collection<int, array<string, mixed>>, movements: Collection<int, array<string, mixed>>} */
    public function getWarehouseData(): array
    {
        return app(ConsolidatedStockService::class)->warehouseStocks([
            'category' => $this->category ?: null,
            'status' => $this->status ?: 'semua',
            'search' => $this->search,
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function getClosingStocks(): Collection
    {
        return app(ConsolidatedStockService::class)->closingStocks($this->closingStockFilters());
    }

    public function getClosingStocksPaginated(): LengthAwarePaginator
    {
        return app(ConsolidatedStockService::class)->closingStocksPaginated($this->closingStockFilters(), $this->resolvedPerPage(), 'closingPage');
    }

    public function resetFilters(): void
    {
        $this->outletId = '';
        $this->category = '';
        $this->status = 'semua';
        $this->search = '';
        $this->movementType = '';
        $this->onlyLoss = false;
        $this->from = null;
        $this->to = null;
        $this->resetAllPages();
    }

    private function resetAllPages(): void
    {
        $this->resetPage('stokPage');
        $this->resetPage('mutasiPage');
        $this->resetPage('closingPage');
    }

    private function resolvedPerPage(): int
    {
        return in_array($this->perPage, self::PAGE_OPTIONS, true) ? $this->perPage : 25;
    }

    /** @return array{outlet_id: ?int, category: ?string, status: string, search: ?string} */
    private function outletStockFilters(): array
    {
        return [
            'outlet_id' => $this->resolvedStockOutletId(),
            'category' => $this->category ?: null,
            'status' => $this->status ?: 'semua',
            'search' => $this->search,
        ];
    }

    /** @return array{outlet_id: ?int, type: ?string, search: ?string, from: ?string, to: ?string} */
    private function outletMovementFilters(): array
    {
        return [
            'outlet_id' => $this->resolvedOutletId(),
            'type' => $this->movementType ?: null,
            'search' => $this->search,
            'from' => $this->from,
            'to' => $this->to,
        ];
    }

    /** @return array{outlet_id: ?int, only_loss: bool, from: ?string, to: ?string} */
    private function closingStockFilters(): array
    {
        return [
            'outlet_id' => $this->resolvedOutletId(),
            'only_loss' => $this->onlyLoss,
            'from' => $this->from,
            'to' => $this->to,
        ];
    }

    public function getPendingStockCorrectionsCount(): int
    {
        return StockCorrectionRequest::query()->where('status', 'menunggu')->count();
    }

    protected function getHeaderActions(): array
    {
        $pendingCorrections = $this->getPendingStockCorrectionsCount();

        return [
            Action::make('persetujuanKoreksiStok')
                ->label('Persetujuan Koreksi Stok')
                ->badge($pendingCorrections > 0 ? (string) $pendingCorrections : null)
                ->badgeColor('warning')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->color('warning')
                ->outlined()
                ->url(fn (): string => StockCorrectionRequestResource::getUrl('index'))
                ->visible(fn (): bool => AdminPusatAccess::check() && $pendingCorrections > 0),
            Action::make('inputStok')
                ->label('Input / Koreksi Stok Outlet')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('primary')
                ->url(function (): string {
                    $outletForAdjustment = $this->tab === 'stok_outlet' ? $this->stockOutletId : $this->outletId;

                    return OutletStockAdjustment::getUrl(array_filter([
                        'outlet_id' => filled($outletForAdjustment) ? $outletForAdjustment : null,
                        'mode' => 'add',
                        'reason' => 'stok_awal',
                    ]));
                })
                ->visible(fn () => AdminPusatAccess::check() && $this->tab !== 'invoice_outlet')
                ->authorize(fn (): bool => AdminPusatAccess::check())
                ->tooltip('Buka halaman input atau koreksi stok outlet'),
            Action::make('unduhExcel')
                ->label('Unduh Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(function () {
                    $outlets = $this->outletOptions();

                    [$headers, $rows, $name] = match ($this->tab) {
                        'mutasi' => [
                            ['Waktu', 'Outlet', 'Kode', 'Bahan', 'Jenis', 'Jumlah', 'Satuan', 'Kode Invoice', 'Referensi', 'Catatan'],
                            $this->getOutletMovements()->map(fn ($r) => [
                                $r['created_at']?->format('d/m/Y H:i'), $r['outlet'], $r['code'], $r['ingredient'],
                                $r['type_label'], $r['qty'], $r['unit'], $r['invoice_code'] ?? '', $r['reference'], $r['note'] ?? '',
                            ]),
                            'mutasi-stok-outlet',
                        ],
                        'closing' => [
                            ['Tanggal', 'Outlet', 'Kasir', 'Item Diperiksa', 'Item Selisih', 'Ada Kerugian', 'Nilai Kerugian (Rp)'],
                            $this->getClosingStocks()->map(fn ($r) => [
                                $r['created_at']?->format('d/m/Y H:i'), $r['outlet'], $r['kasir'],
                                $r['total_items'], $r['diff_count'], $r['has_kerugian'] ? 'Ya' : 'Tidak', $r['kerugian_nilai'],
                            ]),
                            'closing-stock-outlet',
                        ],
                        'invoice_outlet' => [
                            ['Invoice', 'Tanggal', 'Outlet', 'Kode', 'Bahan', 'Kategori', 'Jumlah Invoice', 'Minimum', 'Target (Par)', 'Satuan', 'Harga per Unit', 'Harga Total'],
                            collect($this->getInvoiceOutletSections())->flatMap(fn (array $section) => $section['rows']->map(fn ($r) => [
                                $section['invoice_no'], $section['date']?->format('d/m/Y'),
                                $outlets[$section['outlet_id']] ?? '', $r['code'], $r['name'], $r['category'], $r['qty'],
                                $r['min_qty'] ?? '', $r['par_qty'] ?? '', $r['unit'], $r['unit_price'] ?? '', $r['total_price'] ?? '',
                            ])),
                            'invoice-outlet',
                        ],
                        default => [
                            ['Outlet', 'Kode', 'Bahan', 'Kategori', 'Stok Saat Ini', 'Minimum', 'Target (Par)', 'Satuan', 'Status', 'Nilai (est.)'],
                            $this->getOutletStocks()->map(fn ($r) => [
                                $r['outlet_name'], $r['code'], $r['name'], $r['category'], $r['current_stock'],
                                $r['min_qty'] ?? '', $r['par_qty'] ?? '', $r['unit'], $r['status'], $r['est_value'],
                            ]),
                            'stok-outlet',
                        ],
                    };

                    ActivityLogger::log('export.table', 'Mengekspor '.str_replace('-', ' ', $name).' (XLSX)', null, ['format' => 'xlsx', 'tab' => $this->tab]);

                    return response()->streamDownload(
                        fn () => TableExporter::write('xlsx', $headers, $rows),
                        $name.'-'.now()->format('Ymd-His').'.xlsx',
                    );
                }),
        ];
    }

    public static function formatQty(float|int|null $v): string
    {
        if ($v === null) {
            return '—';
        }

        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }

    public static function formatIdr(float|int $v): string
    {
        return Idr::format($v);
    }

    private function resolvedOutletId(): ?int
    {
        return filled($this->outletId) ? (int) $this->outletId : null;
    }

    private function resolvedStockOutletId(): ?int
    {
        return filled($this->stockOutletId) ? (int) $this->stockOutletId : null;
    }

    private function generateRestockInvoiceCode(): string
    {
        do {
            $invoiceCode = 'INV'.now()->format('YmdHis').Str::upper(Str::random(6));
        } while (OutletRestockOrder::query()->where('invoice_code', $invoiceCode)->exists());

        return $invoiceCode;
    }

    private function resolvedInvoiceOutletId(): ?int
    {
        return filled($this->invoiceOutletId) ? (int) $this->invoiceOutletId : null;
    }
}
