<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdminPusatAccess;
use App\Models\Ingredient;
use App\Models\IngredientStock;
use App\Models\Outlet;
use App\Models\StockThreshold;
use App\Models\User;
use App\Services\Pos\OutletLotService;
use App\Services\Stk\InventoryLedgerService;
use App\Support\Documents;
use Carbon\Carbon;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use RuntimeException;

class OutletStockAdjustment extends Page
{
    protected string $view = 'filament.pages.outlet-stock-adjustment';

    protected static ?string $title = 'Input / Koreksi Stok Outlet';

    protected static ?string $slug = 'input-koreksi-stok-outlet';

    public function getBreadcrumbs(): array
    {
        return [
            PantauStok::getUrl() => PantauStok::getNavigationLabel(),
            static::getUrl() => static::getTitle(),
        ];
    }

    /** @var array{outlet_id:string,mode:string,reason:string,invoice_code:string,note:string} */
    public array $stockFormData = [
        'outlet_id' => '',
        'mode' => 'add',
        'reason' => 'stok_awal',
        'invoice_code' => '',
        'note' => '',
    ];

    /** @var array{ingredient_id:string|null} */
    public array $ingredientPickerData = ['ingredient_id' => null];

    /** @var array<int, array<string, int|float|string|bool|null>> */
    public array $rows = [];

    /** @var array<int, float> */
    #[Locked]
    public array $expectedCurrentStocks = [];

    /** @var array<int, string> */
    #[Locked]
    public array $idempotencyKeys = [];

    #[Locked]
    public bool $isRestockDraft = false;

    #[Locked]
    public ?string $lastSavedRestockInvoiceCode = null;

    #[Locked]
    public ?int $lastSavedRestockOutletId = null;

    public static function canAccess(): bool
    {
        return AdminPusatAccess::check();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);

        $outletId = request()->query('outlet_id');
        $mode = request()->query('mode');

        if (is_numeric($outletId)) {
            $this->stockFormData['outlet_id'] = (string) $outletId;
        }

        if (in_array($mode, ['add', 'set'], true)) {
            $this->stockFormData['mode'] = $mode;
            $this->stockFormData['reason'] = $mode === 'set' ? 'stock_opname' : 'stok_awal';
        }

        $reason = request()->query('reason');
        if (is_string($reason) && array_key_exists($reason, OutletLotService::ADMIN_REASONS)) {
            $this->stockFormData['reason'] = $reason;
        }

        if (filled($this->stockFormData['outlet_id'])) {
            $this->loadOutletRows();
        }

        $restockItems = request()->query('restock');
        if ($restockItems !== null) {
            $this->isRestockDraft = true;
            $this->loadRestockDraft($restockItems);
        }

        $ingredientId = request()->query('ingredient_id');
        if (is_numeric($ingredientId) && filled($this->stockFormData['outlet_id'])) {
            $ingredient = Ingredient::query()
                ->where('is_active', true)
                ->find((int) $ingredientId);

            if ($ingredient && ! array_key_exists($ingredient->id, $this->rows)) {
                $this->appendIngredient($ingredient);
            }
        }
    }

    /** @return array<int, string> */
    public function outletOptions(): array
    {
        return Outlet::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return Collection<int, Ingredient> */
    public function availableIngredients(?string $search = null): Collection
    {
        if (blank($this->stockFormData['outlet_id'])) {
            return collect();
        }

        $selectedIds = array_map('intval', array_keys($this->rows));
        $search = trim((string) $search);

        return Ingredient::query()
            ->where('is_active', true)
            ->when($selectedIds !== [], fn (Builder $query) => $query->whereNotIn('id', $selectedIds))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            }))
            ->orderBy('name')
            ->when($search !== '', fn (Builder $query) => $query->limit(50))
            ->get();
    }

    /** @return array<int, string> */
    public function availableIngredientOptions(?string $search = null): array
    {
        return $this->availableIngredients($search)
            ->mapWithKeys(fn (Ingredient $ingredient): array => [
                $ingredient->id => $ingredient->code.' — '.$ingredient->name.' ('.$ingredient->unit.')',
            ])
            ->all();
    }

    public function stockControlsForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(4)->schema([
                    Select::make('outlet_id')
                        ->label('Outlet')
                        ->options(fn (): array => $this->outletOptions())
                        ->searchable()
                        ->native(false)
                        ->required()
                        ->live(),
                    Select::make('mode')
                        ->label('Jenis Pembaruan')
                        ->options([
                            'add' => 'Tambah stok',
                            'set' => 'Koreksi / set stok fisik',
                        ])
                        ->native(false)
                        ->required()
                        ->disabled(fn (): bool => $this->isRestockDraft)
                        ->live(),
                    Select::make('reason')
                        ->label('Alasan')
                        ->options(OutletLotService::ADMIN_REASONS)
                        ->native(false)
                        ->required()
                        ->disabled(fn (): bool => $this->isRestockDraft)
                        ->live(),
                    TextInput::make('invoice_code')
                        ->label('Kode Invoice')
                        ->placeholder('Contoh: INV20261230')
                        ->helperText(fn (Get $get): string => $get('reason') === 'tambahan_pusat'
                            ? 'Wajib diisi untuk order re-stok; hanya huruf dan angka (alfanumerik).'
                            : 'Opsional, hanya huruf dan angka (alfanumerik).')
                        ->required(fn (Get $get): bool => $get('reason') === 'tambahan_pusat')
                        ->maxLength(64)
                        ->rules(['alpha_num:ascii'])
                        ->extraInputAttributes(['pattern' => '[A-Za-z0-9]*']),
                    Textarea::make('note')
                        ->label('Keterangan')
                        ->rows(2)
                        ->maxLength(200)
                        ->required(fn (Get $get): bool => $get('reason') === 'lainnya')
                        ->visible(fn (Get $get): bool => $get('reason') === 'lainnya')
                        ->columnSpanFull(),
                ]),
            ])
            ->statePath('stockFormData');
    }

    public function ingredientPickerForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('ingredient_id')
                    ->label('Cari bahan/item aktif')
                    ->placeholder('Pilih bahan/item aktif...')
                    ->searchable()
                    ->native(false)
                    ->options(fn (): array => $this->availableIngredientOptions())
                    ->preload()
                    ->optionsLimit(50)
                    ->getSearchResultsUsing(fn (string $search): array => $this->availableIngredientOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => Ingredient::query()
                        ->where('is_active', true)
                        ->find($value)?->name)
                    ->searchPrompt('Ketik nama atau kode bahan/item...')
                    ->noOptionsMessage('Tidak ada bahan/item aktif yang tersedia untuk ditambahkan.')
                    ->noSearchResultsMessage('Tidak ada bahan/item aktif yang cocok.')
                    ->live(),
            ])
            ->statePath('ingredientPickerData');
    }

    public function updatedStockFormData(mixed $value, ?string $key = null): void
    {
        abort_if($this->isRestockDraft && in_array($key, ['outlet_id', 'mode', 'reason'], true), 422, 'Data utama order re-stok tidak dapat diubah.');

        $this->lastSavedRestockInvoiceCode = null;
        $this->lastSavedRestockOutletId = null;

        if ($key === 'outlet_id') {
            $this->resetValidation();
            $this->rows = [];
            $this->expectedCurrentStocks = [];
            $this->idempotencyKeys = [];
            $this->ingredientPickerData['ingredient_id'] = null;

            if (filled($value)) {
                $this->loadOutletRows();
            }
        }

        if ($key === 'mode') {
            if (! in_array($value, ['add', 'set'], true)) {
                $this->stockFormData['mode'] = 'add';
            }

            $this->stockFormData['reason'] = $this->stockFormData['mode'] === 'set' ? 'stock_opname' : 'stok_awal';

            foreach ($this->rows as $ingredientId => &$row) {
                $row['qty'] = $this->stockFormData['mode'] === 'set'
                    ? (string) ($this->expectedCurrentStocks[$ingredientId] ?? 0)
                    : '0';
            }
            unset($row);
        }
    }

    public function updatedRows(): void
    {
        $this->lastSavedRestockInvoiceCode = null;
        $this->lastSavedRestockOutletId = null;
    }

    public function updatedIngredientPickerData(mixed $value, ?string $key = null): void
    {
        if ($key !== 'ingredient_id' || ! is_numeric($value)) {
            return;
        }

        $this->addIngredient((int) $value);
        $this->ingredientPickerData['ingredient_id'] = null;
    }

    public function addIngredient(int $ingredientId): void
    {
        if (blank($this->stockFormData['outlet_id']) || ! Outlet::query()->where('is_active', true)->whereKey($this->stockFormData['outlet_id'])->exists()) {
            $this->addError('stockFormData.outlet_id', 'Pilih outlet aktif terlebih dahulu.');

            return;
        }

        $ingredient = Ingredient::query()
            ->where('is_active', true)
            ->find($ingredientId);

        if (! $ingredient) {
            $this->addError('ingredientPickerData.ingredient_id', 'Bahan/item tidak aktif atau tidak ditemukan.');

            return;
        }

        if (array_key_exists($ingredient->id, $this->rows)) {
            $this->addError('ingredientPickerData.ingredient_id', 'Bahan/item tersebut sudah ada di tabel.');

            return;
        }

        $this->appendIngredient($ingredient);
        $this->ingredientPickerData['ingredient_id'] = null;
        $this->resetValidation('ingredientPickerData.ingredient_id');
    }

    public function removeIngredient(int $ingredientId): void
    {
        unset(
            $this->rows[$ingredientId],
            $this->expectedCurrentStocks[$ingredientId],
            $this->idempotencyKeys[$ingredientId],
        );
    }

    public function save(OutletLotService $lots): void
    {
        abort_unless(self::canAccess(), 403);

        $validated = $this->validate([
            'stockFormData.outlet_id' => ['required', 'integer', Rule::exists('outlets', 'id')->where('is_active', true)],
            'stockFormData.mode' => ['required', Rule::in(['add', 'set'])],
            'stockFormData.reason' => ['required', Rule::in(array_keys(OutletLotService::ADMIN_REASONS))],
            'stockFormData.invoice_code' => ['required_if:stockFormData.reason,tambahan_pusat', 'nullable', 'string', 'max:64', 'alpha_num:ascii'],
            'stockFormData.note' => ['nullable', 'string', 'max:200', 'required_if:stockFormData.reason,lainnya'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.ingredient_id' => ['required', 'integer', 'distinct', Rule::exists('ingredients', 'id')->where('is_active', true)],
            'rows.*.qty' => ['nullable', 'integer', 'min:0'],
            'rows.*.min_qty' => ['required', 'numeric', 'min:0', 'max:9999999999.9999'],
            'rows.*.par_qty' => ['required', 'numeric', 'min:0', 'max:9999999999.9999'],
            'rows.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'rows.*.lot_no' => ['nullable', 'string', 'max:50'],
            'rows.*.expiry_date' => ['nullable', 'date', 'after_or_equal:today'],
        ]);

        $outlet = Outlet::query()
            ->where('is_active', true)
            ->findOrFail((int) $validated['stockFormData']['outlet_id']);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $mode = $validated['stockFormData']['mode'];

        $updates = [];
        $thresholds = StockThreshold::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('ingredient_id', collect($validated['rows'])->pluck('ingredient_id'))
            ->get()
            ->keyBy('ingredient_id');
        $thresholdUpdates = [];

        foreach ($validated['rows'] as $rowKey => $row) {
            $ingredientId = (int) $row['ingredient_id'];

            if ((int) $rowKey !== $ingredientId || ! array_key_exists($ingredientId, $this->expectedCurrentStocks)) {
                abort(422, 'Muat ulang halaman sebelum menyimpan perubahan stok.');
            }

            $minQty = (float) $row['min_qty'];
            $parQty = (float) $row['par_qty'];

            if ($parQty <= $minQty) {
                $this->addError("rows.{$ingredientId}.par_qty", 'Stok maksimum harus lebih besar dari stok minimum.');

                return;
            }

            $existingThreshold = $thresholds->get($ingredientId);
            if (! $existingThreshold || abs((float) $existingThreshold->min_qty - $minQty) > 1e-9 || abs((float) $existingThreshold->par_qty - $parQty) > 1e-9) {
                $thresholdUpdates[$ingredientId] = [
                    'min_qty' => $minQty,
                    'par_qty' => $parQty,
                ];
            }

            if ($row['qty'] === null || $row['qty'] === '') {
                continue;
            }

            $qty = (float) $row['qty'];
            if ($mode === 'add' && $qty === 0.0) {
                continue;
            }

            $ingredient = Ingredient::query()
                ->where('is_active', true)
                ->findOrFail((int) $row['ingredient_id']);
            $ingredientId = (int) $ingredient->id;

            $expectedCurrentStock = (float) $this->expectedCurrentStocks[$ingredientId];

            if ($mode === 'set' && abs($qty - $expectedCurrentStock) < 1e-9) {
                continue;
            }

            if ($mode === 'add' && ! is_numeric($row['unit_price'] ?? null)) {
                $this->addError("rows.{$ingredientId}.unit_price", 'Harga per unit wajib diisi untuk penambahan stok.');

                return;
            }

            $willIncrease = $mode === 'add' || $qty > $expectedCurrentStock + 1e-9;
            $updates[] = [
                'ingredient' => $ingredient,
                'qty' => $qty,
                'unit_price' => (float) ($row['unit_price'] ?? 0),
                'expiry_date' => $row['expiry_date'] ?? null,
                'lot_no' => $row['lot_no'] ?? null,
                'expected_current_stock' => $expectedCurrentStock,
                'idempotency_key' => $this->idempotencyKeys[$ingredientId] ?? null,
            ];
        }

        if ($updates === [] && $thresholdUpdates === []) {
            $this->addError('rows', 'Tidak ada perubahan stok atau batas minimum/maksimum untuk disimpan.');

            return;
        }

        $invoiceCode = filled($validated['stockFormData']['invoice_code'] ?? null)
            ? trim((string) $validated['stockFormData']['invoice_code'])
            : null;

        try {
            DB::transaction(function () use ($updates, $thresholdUpdates, $outlet, $user, $lots, $validated, $mode, $invoiceCode): void {
                foreach ($thresholdUpdates as $ingredientId => $threshold) {
                    StockThreshold::updateOrCreate(
                        ['outlet_id' => $outlet->id, 'ingredient_id' => $ingredientId],
                        $threshold,
                    );
                }

                foreach ($updates as $update) {
                    $lots->adminUpdateStock(
                        $outlet,
                        $update['ingredient'],
                        $mode,
                        $update['qty'],
                        $validated['stockFormData']['reason'],
                        $validated['stockFormData']['note'] ?? null,
                        $user,
                        filled($update['expiry_date']) ? Carbon::parse($update['expiry_date']) : null,
                        $update['lot_no'],
                        $update['expected_current_stock'],
                        $update['idempotency_key'],
                        $mode === 'add'
                            ? round($update['qty'] * $update['unit_price'], 2)
                            : null,
                        $invoiceCode,
                    );
                }
            });
        } catch (RuntimeException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        if ($mode === 'add' && $validated['stockFormData']['reason'] === 'tambahan_pusat' && $invoiceCode !== null) {
            $this->lastSavedRestockInvoiceCode = $invoiceCode;
            $this->lastSavedRestockOutletId = $outlet->id;

            Notification::make()
                ->title('Order re-stok berhasil disimpan. Order dan invoice siap dicetak.')
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('Pembaruan stok berhasil disimpan.')
            ->success()
            ->send();

        $this->redirect(PantauStok::getUrl(), navigate: true);
    }

    public function restockPrintUrl(): ?string
    {
        if (! $this->lastSavedRestockInvoiceCode || ! $this->lastSavedRestockOutletId) {
            return null;
        }

        return Documents::printUrl('outlet_restock', null, [
            'outlet_id' => $this->lastSavedRestockOutletId,
            'invoice_code' => $this->lastSavedRestockInvoiceCode,
        ]);
    }

    private function loadOutletRows(): void
    {
        $outlet = Outlet::query()
            ->where('is_active', true)
            ->find((int) $this->stockFormData['outlet_id']);

        if (! $outlet) {
            $this->stockFormData['outlet_id'] = '';
            $this->rows = [];
            $this->expectedCurrentStocks = [];
            $this->idempotencyKeys = [];

            return;
        }

        $this->rows = [];
        $this->expectedCurrentStocks = [];
        $this->idempotencyKeys = [];
        $ledgerRows = $this->ledgerRows($outlet->id);
        $latestLedgerRows = $ledgerRows->unique('ingredient_id')->keyBy('ingredient_id');
        $latestIncomingPrices = $ledgerRows
            ->filter(fn (array $row): bool => $row['incoming_price'] !== null)
            ->unique('ingredient_id')
            ->mapWithKeys(fn (array $row): array => [$row['ingredient_id'] => (float) $row['incoming_price']]);
        $thresholds = StockThreshold::query()
            ->where('outlet_id', $outlet->id)
            ->get()
            ->keyBy('ingredient_id');

        IngredientStock::query()
            ->where('outlet_id', $outlet->id)
            ->whereHas('ingredient', fn (Builder $query) => $query->where('is_active', true))
            ->with('ingredient')
            ->orderBy('ingredient_id')
            ->get()
            ->each(function (IngredientStock $stock) use ($latestLedgerRows, $latestIncomingPrices, $thresholds): void {
                if ($stock->ingredient) {
                    $ledgerRow = $latestLedgerRows->get($stock->ingredient_id);
                    $threshold = $thresholds->get($stock->ingredient_id);
                    $currentStock = $ledgerRow === null
                        ? (float) $stock->current_stock
                        : (float) $ledgerRow['balance_unit'];
                    $balancePrice = $latestIncomingPrices->get($stock->ingredient_id)
                        ?? $ledgerRow['balance_price']
                        ?? (float) $stock->ingredient->cost_per_unit;

                    $this->appendIngredient(
                        $stock->ingredient,
                        $currentStock,
                        (float) $balancePrice,
                        $threshold,
                        true,
                    );
                }
            });
    }

    private function appendIngredient(
        Ingredient $ingredient,
        ?float $currentStock = null,
        ?float $balancePrice = null,
        ?StockThreshold $threshold = null,
        bool $thresholdResolved = false,
    ): void {
        $ledgerRows = collect();
        if ($currentStock === null || $balancePrice === null) {
            $ledgerRows = $this->ledgerRows((int) $this->stockFormData['outlet_id'], (int) $ingredient->id);
        }
        $ledgerRow = $ledgerRows->first();

        if (! $thresholdResolved) {
            $threshold = StockThreshold::query()
                ->where('outlet_id', $this->stockFormData['outlet_id'])
                ->where('ingredient_id', $ingredient->id)
                ->first();
        }

        $currentStock ??= $ledgerRow !== null
            ? (float) $ledgerRow['balance_unit']
            : (float) (IngredientStock::query()
                ->where('outlet_id', $this->stockFormData['outlet_id'])
                ->where('ingredient_id', $ingredient->id)
                ->value('current_stock') ?? 0);

        if ($balancePrice === null) {
            $latestIncomingPrice = $ledgerRows->first(fn (array $row): bool => $row['incoming_price'] !== null);
            $balancePrice = $latestIncomingPrice['incoming_price']
                ?? $ledgerRow['balance_price']
                ?? (float) $ingredient->cost_per_unit;
        }

        $unitPrice = rtrim(rtrim(number_format($balancePrice, 2, '.', ''), '0'), '.');

        $this->rows[$ingredient->id] = [
            'ingredient_id' => $ingredient->id,
            'name' => $ingredient->name,
            'code' => $ingredient->code,
            'category' => $ingredient->category,
            'unit' => $ingredient->unit,
            'track_expiry' => (bool) $ingredient->track_expiry,
            'current_stock' => $currentStock,
            'min_qty' => $threshold ? (string) $threshold->min_qty : '',
            'par_qty' => $threshold ? (string) $threshold->par_qty : '',
            'qty' => $this->stockFormData['mode'] === 'set' ? (string) $currentStock : '0',
            'unit_price' => $unitPrice,
            'lot_no' => '',
            'expiry_date' => ($ingredient->track_expiry && $ingredient->shelf_life_days)
                ? now()->addDays($ingredient->shelf_life_days)->toDateString()
                : '',
        ];
        $this->expectedCurrentStocks[$ingredient->id] = $currentStock;
        $this->idempotencyKeys[$ingredient->id] = (string) Str::uuid();
    }

    private function ledgerRows(int $outletId, ?int $ingredientId = null): Collection
    {
        return app(InventoryLedgerService::class)->rows([
            'outlet_id' => $outletId,
            'ingredient_id' => $ingredientId,
            'sort_direction' => 'desc',
        ]);
    }

    private function loadRestockDraft(mixed $restockItems): void
    {
        abort_unless(
            is_array($restockItems)
                && $restockItems !== []
                && $this->stockFormData['mode'] === 'add'
                && $this->stockFormData['reason'] === 'tambahan_pusat'
                && filled($this->stockFormData['outlet_id']),
            422,
            'Data order re-stok tidak valid.',
        );

        Validator::make(
            ['items' => $restockItems],
            [
                'items' => ['required', 'array', 'min:1'],
                'items.*' => ['required', 'numeric', 'gt:0', 'max:9999999999.9999'],
            ],
        )->validate();

        foreach ($restockItems as $ingredientId => $quantity) {
            abort_unless(
                is_int($ingredientId) || (is_string($ingredientId) && ctype_digit($ingredientId)),
                422,
                'Bahan order re-stok tidak valid.',
            );

            $ingredientId = (int) $ingredientId;
            $ingredient = Ingredient::query()
                ->where('is_active', true)
                ->find($ingredientId);
            abort_unless($ingredient, 422, 'Bahan order re-stok tidak aktif atau tidak ditemukan.');

            if (! array_key_exists($ingredientId, $this->rows)) {
                $this->appendIngredient($ingredient);
            }

            $this->rows[$ingredientId]['qty'] = (string) $quantity;
        }
    }
}
