<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\SalesAnalyticsService;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** Tren pendapatan per hari (per jam bila 1 hari), satu garis per outlet. */
class SalesTrendChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $heading = 'Tren Penjualan';

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected static ?int $sort = -2;

    public const PALETTE = ['#2f6feb', '#2f8f5b', '#f59e0b', '#8b5cf6', '#ef4444', '#0ea5e9'];

    public static function canView(): bool
    {
        return CompanyRoleAccess::management();
    }

    public function getDescription(): ?string
    {
        $svc = app(SalesAnalyticsService::class);
        $filters = $this->pageFilters ?? [];
        [$start, $end] = $svc->range($filters);

        return 'Pendapatan '.($start->isSameDay($end) ? 'per jam' : 'per hari').' · '.$svc->label($filters);
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $trend = app(SalesAnalyticsService::class)->revenueTrend($this->pageFilters ?? []);

        return [
            'datasets' => collect($trend['series'])->values()->map(fn ($s, $i) => [
                'label' => $s['name'],
                'data' => $s['data'],
                'borderColor' => self::PALETTE[$i % count(self::PALETTE)],
                'backgroundColor' => self::PALETTE[$i % count(self::PALETTE)].'22',
                'tension' => 0.3,
                'pointRadius' => 2,
                'fill' => count($trend['series']) === 1,
            ])->all(),
            'labels' => $trend['labels'],
        ];
    }

    protected function getOptions(): array|RawJs|null
    {
        return RawJs::make(<<<'JS'
        {
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { position: 'bottom' },
                tooltip: { callbacks: { label: (c) => c.dataset.label + ': Rp' + Number(c.parsed.y).toLocaleString('id-ID') } },
            },
            scales: {
                y: { beginAtZero: true, ticks: { callback: (v) => 'Rp' + Number(v).toLocaleString('id-ID') } },
                x: { ticks: { maxTicksLimit: 12 } },
            },
        }
        JS);
    }
}
