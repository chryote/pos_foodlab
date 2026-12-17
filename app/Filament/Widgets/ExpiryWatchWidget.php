<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\WarehouseStocks\WarehouseStockResource;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\WarehouseStockLot;
use Filament\Widgets\Widget;

/** SPV Produksi — lot gudang yang sudah lewat atau segera kedaluwarsa. Tersembunyi bila tidak ada. */
class ExpiryWatchWidget extends Widget
{
    protected string $view = 'filament.widgets.expiry-watch-widget';

    protected ?string $pollingInterval = '60s';

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']) && self::query()->exists();
    }

    private static function query()
    {
        return WarehouseStockLot::with('ingredient')
            ->where('qty_remaining', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', now()->addDays((int) config('tasks.expiry_warning_days'))->toDateString());
    }

    /** @return \Illuminate\Support\Collection<int, WarehouseStockLot> */
    public function getLots()
    {
        return self::query()->orderBy('expiry_date')->limit(8)->get();
    }

    public function getTotal(): int
    {
        return self::query()->count();
    }

    public function getUrl(): string
    {
        return WarehouseStockResource::getUrl('index').'?filters[segera_kedaluwarsa][value]=1';
    }
}
