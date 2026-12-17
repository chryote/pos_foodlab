<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\SalesAnalyticsService;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** Perbandingan omzet antar SEMUA outlet pada periode terpilih (tidak mengikuti filter outlet — itu fungsinya). */
class OutletComparisonChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $heading = 'Perbandingan Outlet';

    protected ?string $description = 'Omzet per outlet pada periode terpilih';

    protected ?string $maxHeight = '260px';

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected static ?int $sort = 0;

    public static function canView(): bool
    {
        return CompanyRoleAccess::management();
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $rows = app(SalesAnalyticsService::class)->revenueByOutlet($this->pageFilters ?? []);

        return [
            'datasets' => [[
                'label' => 'Omzet',
                'data' => array_column($rows, 'revenue'),
                'backgroundColor' => array_map(fn ($i) => SalesTrendChart::PALETTE[$i % count(SalesTrendChart::PALETTE)], array_keys($rows)),
                'borderRadius' => 4,
            ]],
            'labels' => array_column($rows, 'name'),
        ];
    }

    protected function getOptions(): RawJs
    {
        return RawJs::make(<<<'JS'
        {
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: (c) => 'Rp' + Number(c.parsed.y).toLocaleString('id-ID') } },
            },
            scales: { y: { beginAtZero: true, ticks: { callback: (v) => 'Rp' + Number(v).toLocaleString('id-ID') } } },
        }
        JS);
    }
}
