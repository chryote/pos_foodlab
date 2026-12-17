<?php

namespace App\Filament\Widgets;

use App\Services\Dsh\DashboardService;
use Filament\Widgets\Widget;

class WeatherVsRevenueWidget extends Widget
{
    protected string $view = 'filament.widgets.weather-vs-revenue-widget';

    protected ?string $pollingInterval = '10s';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 1;

    public static function canView(): bool
    {
        return \App\Filament\Support\CompanyRoleAccess::management();
    }

    public function getWeatherVsRevenue(): array
    {
        return app(DashboardService::class)->weatherVsRevenue(); // konsolidasi semua outlet
    }
}
