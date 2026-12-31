<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\Idr;
use App\Filament\Support\TableExporter;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use App\Services\Dsh\ConsolidatedStockService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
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

    protected static ?string $navigationLabel = 'Stok Outlet & Gudang';

    protected static ?string $title = 'Stok Outlet & Gudang';

    protected static ?string $slug = 'pantau-stok';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 4;

    public string $tab = 'stok_outlet';

    public string|int|null $outletId = '';

    public string|int|null $stockOutletId = '';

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

            return;
        }

        $this->stockOutletId = (string) (Outlet::query()->orderBy('created_at')->orderBy('id')->value('id') ?? '');
    }

    public function updatedTab(string $value): void
    {
        if (! in_array($value, ['stok_outlet', 'mutasi', 'closing'], true)) {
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

    /** @return list<array{key: string, outlet_id: int, outlet: string, ingredient_id: int, ingredient: string, stock: float, minimum: float, unit: string}> */
    public function getLowStockAlerts(): array
    {
        return app(ConsolidatedStockService::class)
            ->outletStocks(['status' => 'bermasalah'])
            ->filter(fn (array $row): bool => $row['outlet_active'] && $row['ingredient_active'] && in_array($row['status'], ['habis', 'menipis'], true))
            ->map(fn (array $row): array => [
                'key' => $row['outlet_id'].':'.$row['ingredient_id'],
                'outlet_id' => $row['outlet_id'],
                'outlet' => $row['outlet_name'],
                'ingredient_id' => $row['ingredient_id'],
                'ingredient' => $row['name'],
                'stock' => $row['current_stock'],
                'minimum' => (float) $row['min_qty'],
                'unit' => $row['unit'],
            ])
            ->values()
            ->all();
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

        $this->dispatch('close-modal', id: 'confirm-outlet-restock');
        $restockItems = $selectedIds
            ->mapWithKeys(fn (int $ingredientId): array => [
                $ingredientId => $this->restockQuantities[$ingredientId],
            ])
            ->all();

        $this->redirect(OutletStockAdjustment::getUrl([
            'outlet_id' => $outlet->id,
            'mode' => 'add',
            'reason' => 'tambahan_pusat',
            'restock' => $restockItems,
        ]), navigate: true);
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

    protected function getHeaderActions(): array
    {
        $outletForAdjustment = $this->tab === 'stok_outlet' ? $this->stockOutletId : $this->outletId;

        return [
            Action::make('inputStok')
                ->label('Input / Koreksi Stok Outlet')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('primary')
                ->url(fn (): string => OutletStockAdjustment::getUrl(
                    filled($outletForAdjustment) ? ['outlet_id' => $outletForAdjustment] : [],
                ))
                ->visible(fn () => AdminPusatAccess::check())
                ->authorize(fn (): bool => AdminPusatAccess::check())
                ->tooltip('Buka halaman input atau koreksi stok outlet'),
            Action::make('unduhExcel')
                ->label('Unduh Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(function () {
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
}
