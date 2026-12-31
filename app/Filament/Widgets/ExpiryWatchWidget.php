<?php

namespace App\Filament\Widgets;

use App\Models\WarehouseStockLot;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/** SPV Produksi — lot gudang yang sudah lewat atau segera kedaluwarsa. Tersembunyi bila tidak ada. */
class ExpiryWatchWidget extends Widget
{
    protected string $view = 'filament.widgets.expiry-watch-widget';

    protected ?string $pollingInterval = '60s';

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return false;
    }

    private static function query()
    {
        return WarehouseStockLot::with('ingredient')
            ->where('qty_remaining', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<=', now()->addDays((int) config('tasks.expiry_warning_days'))->toDateString());
    }

    /** @return Collection<int, WarehouseStockLot> */
    public function getLots()
    {
        return self::query()->orderBy('expiry_date')->limit(8)->get();
    }

    public function getTotal(): int
    {
        return self::query()->count();
    }
}
