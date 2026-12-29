<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\Ingredient;
use App\Models\Outlet;
use App\Services\Stk\InventoryLedgerService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\WithPagination;

class BukuBesarPersediaan extends Page
{
    use WithPagination;

    protected string $view = 'filament.pages.buku-besar-persediaan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $navigationLabel = 'Buku Besar Persediaan';

    protected static ?string $title = 'Buku Besar Persediaan';

    protected static ?string $slug = 'buku-besar-persediaan';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 5;

    public string|int|null $outletId = '';

    public string|int|null $ingredientId = '';

    public ?string $search = '';

    public string $from;

    public string $to;

    public int $perPage = 25;

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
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
        return Outlet::query()->orderBy('name')->pluck('name', 'id')->all();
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

    public function entries(): LengthAwarePaginator
    {
        [$from, $to] = $this->dateRange();

        return app(InventoryLedgerService::class)->paginate([
            'outlet_id' => filled($this->outletId) ? (int) $this->outletId : null,
            'ingredient_id' => filled($this->ingredientId) ? (int) $this->ingredientId : null,
            'search' => $this->search,
            'from' => $from,
            'to' => $to,
        ], $this->perPage, 'ledgerPage');
    }

    public function updatedOutletId(): void
    {
        $this->resetPage('ledgerPage');
    }

    public function updatedIngredientId(): void
    {
        $this->resetPage('ledgerPage');
    }

    public function updatedSearch(): void
    {
        $this->resetPage('ledgerPage');
    }

    public function updatedFrom(): void
    {
        $this->resetPage('ledgerPage');
    }

    public function updatedTo(): void
    {
        $this->resetPage('ledgerPage');
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [15, 25, 50, 100], true)) {
            $this->perPage = 25;
        }

        $this->resetPage('ledgerPage');
    }

    public function resetFilters(): void
    {
        $this->outletId = '';
        $this->ingredientId = '';
        $this->search = '';
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
        $this->resetPage('ledgerPage');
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
