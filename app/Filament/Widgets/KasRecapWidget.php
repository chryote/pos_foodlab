<?php

namespace App\Filament\Widgets;

use App\Services\Dsh\DashboardService;
use Filament\Widgets\Widget;

class KasRecapWidget extends Widget
{
    protected string $view = 'filament.widgets.kas-recap-widget';

    protected ?string $pollingInterval = '10s';

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 1;

    public static function canView(): bool
    {
        return \App\Filament\Support\CompanyRoleAccess::management();
    }

    public function getKasRecap(): array
    {
        return app(DashboardService::class)->kasRecap();
    }
}
