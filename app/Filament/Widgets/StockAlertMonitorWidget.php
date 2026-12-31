<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\ConsolidatedStockService;
use Filament\Widgets\Widget;

class StockAlertMonitorWidget extends Widget
{
    protected static ?bool $isLazyLoaded = false;

    protected string $view = 'filament.widgets.stock-alert-monitor';

    public static function canView(): bool
    {
        return CompanyRoleAccess::management();
    }

    /** @return list<array{key: string, outlet_id: int, outlet: string, ingredient_id: int, ingredient: string, stock: float, minimum: ?float, unit: string, status: 'habis'|'menipis'}> */
    public function getLowStockAlerts(): array
    {
        if (! CompanyRoleAccess::management()) {
            return [];
        }

        return app(ConsolidatedStockService::class)->outletStockAlerts();
    }

    public function checkLowStock(): void
    {
        if (CompanyRoleAccess::management()) {
            $this->dispatch('stock-alerts-checked', items: $this->getLowStockAlerts());
        }
    }
}
