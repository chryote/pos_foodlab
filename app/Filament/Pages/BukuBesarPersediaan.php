<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Services\Stk\InventoryLedgerService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

class BukuBesarPersediaan extends Page
{
    protected string $view = 'filament.pages.buku-besar-persediaan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $navigationLabel = 'Buku Besar Persediaan';

    protected static ?string $title = 'Buku Besar Persediaan';

    protected static ?string $slug = 'buku-besar-persediaan';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 5;

    public string|int|null $outletId = '';

    /** @var array{ingredientIds?: array<int, int|string>} */
    public array $filterData = [];

    public string $sortDirection = 'desc';

    public string $from;

    public string $to;

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
        $this->outletId = $this->firstOutletId() ?? '';
        $this->filterData = ['ingredientIds' => []];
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

    /** @return array<int, string> */
    public function ingredientOptions(): array
    {
        return Ingredient::query()
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (Ingredient $ingredient): array => [
                $ingredient->id => $ingredient->code.' — '.$ingredient->name,
            ])
            ->all();
    }

    public function ingredientFilterForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('ingredientIds')
                    ->label('Cari bahan / kode')
                    ->options(fn (): array => $this->ingredientOptions())
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->placeholder('Pilih bahan')
                    ->live(),
            ])
            ->statePath('filterData');
    }

    /** @return Collection<int, Collection<int, array<string, mixed>>> */
    public function entriesByIngredient(): Collection
    {
        [$from, $to] = $this->dateRange();

        return app(InventoryLedgerService::class)->rows([
            'outlet_id' => filled($this->outletId) ? (int) $this->outletId : null,
            'ingredient_ids' => collect($this->filterData['ingredientIds'] ?? [])
                ->filter(fn ($ingredientId): bool => is_numeric($ingredientId) && (int) $ingredientId > 0)
                ->map(fn ($ingredientId): int => (int) $ingredientId)
                ->unique()
                ->values()
                ->all(),
            'sort_direction' => $this->sortDirection,
            'from' => $from,
            'to' => $to,
        ])->groupBy('ingredient_id')->sortBy(fn (Collection $rows): string => $rows->first()['ingredient_code'].' '.$rows->first()['ingredient']);
    }

    public function resetFilters(): void
    {
        $this->outletId = $this->firstOutletId() ?? '';
        $this->filterData = ['ingredientIds' => []];
        $this->sortDirection = 'desc';
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    private function firstOutletId(): ?int
    {
        $outletId = Outlet::query()->orderBy('created_at')->orderBy('id')->value('id');

        return $outletId === null ? null : (int) $outletId;
    }

    public static function formatQuantity(float|int|null $quantity, string $unit = ''): string
    {
        if ($quantity === null) {
            return '—';
        }

        $formatted = rtrim(rtrim(number_format((float) $quantity, 4, ',', '.'), '0'), ',');

        return $unit === '' ? $formatted : "{$formatted} {$unit}";
    }

    public static function formatPrice(float|int|null $price): string
    {
        if ($price === null) {
            return '—';
        }

        $formatted = rtrim(rtrim(number_format((float) $price, 2, ',', '.'), '0'), ',');

        return 'Rp'.$formatted;
    }

    /** @return array{0:string,1:string} */
    private function dateRange(): array
    {
        $from = Carbon::parse($this->from)->toDateString();
        $to = Carbon::parse($this->to)->toDateString();

        return $from <= $to ? [$from, $to] : [$to, $from];
    }
}
