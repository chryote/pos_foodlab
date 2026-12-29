<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\Idr;
use App\Filament\Support\TableExporter;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use App\Services\Dsh\ConsolidatedStockService;
use App\Services\Pos\OutletLotService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\WithPagination;
use RuntimeException;

/**
 * Konsolidasi tampilan stok (outlet + mutasi + closing stock)
 * di bawah grup Master Data untuk Admin Pusat / Manajer Holding / Owner. Read-only.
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

    public function openAdjust(int $outletId, int $ingredientId): mixed
    {
        abort_unless(AdminPusatAccess::check(), 403);

        return $this->mountAction('inputStok', [
            'outlet_id' => $outletId,
            'ingredient_id' => $ingredientId,
            'mode' => 'set',
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inputStok')
                ->label('Input / Koreksi Stok Outlet')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('primary')
                ->visible(fn () => AdminPusatAccess::check())
                ->authorize(fn (): bool => AdminPusatAccess::check())
                ->modalHeading(fn (array $arguments) => ($arguments['mode'] ?? 'add') === 'set' ? 'Koreksi Stok Outlet' : 'Input / Tambah Stok Outlet')
                ->modalDescription('Tambahkan stok awal / manual atau sesuaikan saldo stok fisik outlet. Setiap perubahan tercatat di riwayat mutasi stok dan log aktivitas.')
                ->fillForm(function (array $arguments): array {
                    $outletId = $arguments['outlet_id'] ?? $this->resolvedOutletId();
                    $ingredientId = $arguments['ingredient_id'] ?? null;
                    $mode = $arguments['mode'] ?? 'add';
                    $ing = $ingredientId ? Ingredient::find($ingredientId) : null;

                    $current = ($outletId && $ingredientId)
                        ? (float) (IngredientStock::where('outlet_id', $outletId)->where('ingredient_id', $ingredientId)->value('current_stock') ?? 0)
                        : null;

                    return [
                        'outlet_id' => $outletId,
                        'ingredient_id' => $ingredientId,
                        'mode' => $mode,
                        'qty' => $mode === 'set' ? $current : null,
                        'total_price' => null,
                        'expected_current_stock' => $current,
                        'idempotency_key' => (string) Str::uuid(),
                        'expiry_date' => ($ing?->track_expiry && $ing->shelf_life_days)
                            ? now()->addDays($ing->shelf_life_days)->toDateString()
                            : null,
                        'reason' => $mode === 'set' ? 'stock_opname' : 'stok_awal',
                    ];
                })
                ->schema([
                    Hidden::make('idempotency_key')->default(fn () => (string) Str::uuid()),
                    Hidden::make('expected_current_stock'),
                    Select::make('outlet_id')
                        ->label('Outlet')
                        ->options(fn () => Outlet::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                        ->searchable()
                        ->native(false)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                            if ($state && $get('ingredient_id')) {
                                $current = (float) (IngredientStock::where('outlet_id', $state)
                                    ->where('ingredient_id', $get('ingredient_id'))
                                    ->value('current_stock') ?? 0);
                                $set('expected_current_stock', $current);
                            }
                        }),
                    Select::make('ingredient_id')
                        ->label('Bahan / Item')
                        ->options(fn () => Ingredient::where('is_active', true)->orderBy('name')->get()
                            ->mapWithKeys(fn (Ingredient $i) => [$i->id => $i->code.' — '.$i->name.' ('.$i->unit.')']))
                        ->searchable()
                        ->native(false)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                            $ing = $state ? Ingredient::find($state) : null;
                            $set('expiry_date', ($ing?->track_expiry && $ing->shelf_life_days)
                                ? now()->addDays($ing->shelf_life_days)->toDateString()
                                : null);
                            if ($state && $get('outlet_id')) {
                                $current = (float) (IngredientStock::where('outlet_id', $get('outlet_id'))
                                    ->where('ingredient_id', $state)
                                    ->value('current_stock') ?? 0);
                                $set('expected_current_stock', $current);
                            }
                        }),
                    Select::make('mode')
                        ->label('Jenis Pembaruan')
                        ->options([
                            'add' => 'Tambah stok (+) — stok awal / tambah manual',
                            'set' => 'Set stok fisik (=) — koreksi opname',
                        ])
                        ->native(false)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                            $set('reason', $state === 'set' ? 'stock_opname' : 'stok_awal');
                            if ($state === 'set' && $get('outlet_id') && $get('ingredient_id')) {
                                $current = (float) (IngredientStock::where('outlet_id', $get('outlet_id'))
                                    ->where('ingredient_id', $get('ingredient_id'))
                                    ->value('current_stock') ?? 0);
                                $set('qty', $current);
                            }
                        }),
                    Text::make(function (Get $get): string {
                        $outletId = $get('outlet_id');
                        $ingredientId = $get('ingredient_id');
                        if (! $outletId || ! $ingredientId) {
                            return '';
                        }
                        $ing = Ingredient::find($ingredientId);
                        $current = (float) (IngredientStock::where('outlet_id', $outletId)->where('ingredient_id', $ingredientId)->value('current_stock') ?? 0);

                        return 'Stok sistem saat ini di outlet terpilih: '.self::formatQty($current).' '.($ing?->unit ?? '');
                    })
                        ->color('info')
                        ->visible(fn (Get $get) => filled($get('outlet_id')) && filled($get('ingredient_id'))),
                    TextInput::make('qty')
                        ->label(fn (Get $get) => $get('mode') === 'set' ? 'Stok fisik hasil hitung' : 'Jumlah yang ditambahkan')
                        ->numeric()
                        ->integer()
                        ->minValue(fn (Get $get) => $get('mode') === 'set' ? 0 : 1)
                        ->required()
                        ->live(onBlur: true)
                        ->suffix(fn (Get $get) => Ingredient::whereKey($get('ingredient_id'))->value('unit')),
                    TextInput::make('total_price')
                        ->label('Harga total (Rp)')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(999999999999.99)
                        ->required(fn (Get $get): bool => $get('mode') === 'add')
                        ->helperText('HPP per unit dihitung dari harga total dibagi jumlah stok yang ditambahkan.')
                        ->visible(fn (Get $get): bool => $get('mode') === 'add'),
                    TextInput::make('lot_no')
                        ->label('Nomor Lot (opsional)')
                        ->maxLength(50)
                        ->placeholder('Otomatis: STOK-AWAL atau ADMIN-YYYYMMDD')
                        ->visible(fn (Get $get) => $get('mode') === 'add' && (bool) Ingredient::whereKey($get('ingredient_id'))->value('track_expiry')),
                    DatePicker::make('expiry_date')
                        ->label('Tanggal Kedaluwarsa')
                        ->minDate(now()->startOfDay())
                        ->helperText('Terisi dari masa simpan item bila ada; sesuaikan dengan tanggal di kemasan.')
                        ->visible(fn (Get $get) => self::needsAdminExpiry($get))
                        ->required(fn (Get $get) => self::needsAdminExpiry($get)),
                    Select::make('reason')
                        ->label('Alasan')
                        ->options(OutletLotService::ADMIN_REASONS)
                        ->native(false)
                        ->required()
                        ->live(),
                    Textarea::make('note')
                        ->label('Keterangan')
                        ->rows(2)
                        ->maxLength(200)
                        ->required(fn (Get $get) => $get('reason') === 'lainnya')
                        ->helperText('Wajib diisi bila alasan "Lainnya".'),
                ])
                ->modalSubmitActionLabel('Simpan Stok')
                ->modalCancelActionLabel('Batal')
                ->action(function (array $data, OutletLotService $lots): void {
                    abort_unless(AdminPusatAccess::check(), 403);

                    $outlet = Outlet::findOrFail($data['outlet_id']);
                    $ingredient = Ingredient::findOrFail($data['ingredient_id']);

                    try {
                        $movement = $lots->adminUpdateStock(
                            $outlet,
                            $ingredient,
                            $data['mode'],
                            (float) $data['qty'],
                            $data['reason'],
                            $data['note'] ?? null,
                            Auth::user(),
                            ! empty($data['expiry_date']) ? Carbon::parse($data['expiry_date']) : null,
                            $data['lot_no'] ?? null,
                            isset($data['expected_current_stock']) && is_numeric($data['expected_current_stock'])
                                ? (float) $data['expected_current_stock']
                                : null,
                            $data['idempotency_key'] ?? null,
                            isset($data['total_price']) && is_numeric($data['total_price'])
                                ? (float) $data['total_price']
                                : null,
                        );
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    $sign = (float) $movement->qty > 0 ? '+' : '';
                    Notification::make()
                        ->title("Stok {$ingredient->name} di {$outlet->name} diperbarui ({$sign}".self::formatQty((float) $movement->qty)." {$ingredient->unit}).")
                        ->success()
                        ->send();
                }),
            Action::make('unduhExcel')
                ->label('Unduh Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(function () {
                    [$headers, $rows, $name] = match ($this->tab) {
                        'mutasi' => [
                            ['Waktu', 'Outlet', 'Kode', 'Bahan', 'Jenis', 'Jumlah', 'Satuan', 'Referensi', 'Catatan'],
                            $this->getOutletMovements()->map(fn ($r) => [
                                $r['created_at']?->format('d/m/Y H:i'), $r['outlet'], $r['code'], $r['ingredient'],
                                $r['type_label'], $r['qty'], $r['unit'], $r['reference'], $r['note'] ?? '',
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

    private static function needsAdminExpiry(Get $get): bool
    {
        $ingredientId = $get('ingredient_id');
        if (! $ingredientId) {
            return false;
        }

        $ing = Ingredient::find($ingredientId);
        if (! $ing || ! $ing->track_expiry) {
            return false;
        }

        if ($get('mode') === 'add') {
            return true;
        }

        $outletId = $get('outlet_id');
        $qty = $get('qty');
        if (! $outletId || $qty === null || $qty === '' || ! is_numeric($qty)) {
            return false;
        }

        $current = (float) (IngredientStock::where('outlet_id', $outletId)->where('ingredient_id', $ingredientId)->value('current_stock') ?? 0);

        return (float) $qty > $current + 1e-9;
    }
}
