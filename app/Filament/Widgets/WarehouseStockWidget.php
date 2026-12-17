<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\ScmInsightsService;
use Filament\Widgets\Widget;

/** SPV Produksi — stok gudang PT Produksi vs stok minimum. */
class WarehouseStockWidget extends Widget
{
    protected string $view = 'filament.widgets.warehouse-stock-widget';

    protected ?string $pollingInterval = '30s';

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 1;

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public function getRows(): array
    {
        return app(ScmInsightsService::class)->warehouseStock();
    }
}
