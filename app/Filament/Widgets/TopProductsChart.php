<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\SalesAnalyticsService;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** Produk terlaris menurut omzet pada periode & outlet terpilih. */
class TopProductsChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $heading = 'Produk Terlaris';

    protected ?string $description = 'Berdasarkan omzet pada periode terpilih';

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = 1;

    protected ?string $pollingInterval = '60s';

    protected static ?int $sort = -1;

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
        $rows = app(SalesAnalyticsService::class)->topProducts($this->pageFilters ?? []);

        return [
            'datasets' => [[
                'label' => 'Omzet',
                'data' => array_column($rows, 'revenue'),
                'backgroundColor' => '#2f6feb',
                'borderRadius' => 4,
            ]],
            'labels' => array_column($rows, 'name'),
        ];
    }

    protected function getOptions(): array|RawJs|null
    {
        return RawJs::make(<<<'JS'
        {
            indexAxis: 'y',
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: (c) => 'Rp' + Number(c.parsed.x).toLocaleString('id-ID') } },
            },
            scales: { x: { beginAtZero: true, ticks: { callback: (v) => 'Rp' + Number(v).toLocaleString('id-ID') } } },
        }
        JS);
    }
}
