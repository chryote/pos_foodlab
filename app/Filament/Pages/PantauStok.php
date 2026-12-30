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
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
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

    public ?string $category = '';

    public ?string $status = 'semua';

    public ?string $search = '';

    public ?string $movementType = '';

    public ?string $expiryFilter = 'semua';

    public bool $onlyLoss = false;

    public ?string $from = null;

    public ?string $to = null;

    public int $perPage = 25;

    public function updatedTab(string $value): void
    {
        if (! in_array($value, ['stok_outlet', 'mutasi', 'closing'], true)) {
            $this->tab = 'stok_outlet';
        }
    }

    public function updatedOutletId(): void
    {
        $this->resetAllPages();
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
        return Outlet::orderBy('name')->pluck('name', 'id')->all();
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
            'expiry' => $this->expiryFilter ?: 'semua',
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
        $this->expiryFilter = 'semua';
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
            'outlet_id' => $this->resolvedOutletId(),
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
        return [
            Action::make('inputStok')
                ->label('Input / Koreksi Stok Outlet')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('primary')
                ->url(fn (): string => OutletStockAdjustment::getUrl(
                    filled($this->outletId) ? ['outlet_id' => $this->outletId] : [],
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
                            ['Outlet', 'Kode', 'Bahan', 'Kategori', 'Stok Saat Ini', 'Minimum', 'Target (Par)', 'Satuan', 'Status', 'Kedaluwarsa Terdekat', 'Nilai (est.)'],
                            $this->getOutletStocks()->map(fn ($r) => [
                                $r['outlet_name'], $r['code'], $r['name'], $r['category'], $r['current_stock'],
                                $r['min_qty'] ?? '', $r['par_qty'] ?? '', $r['unit'], $r['status'],
                                $r['nearest_expiry']?->format('d/m/Y') ?? '', $r['est_value'],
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
}
