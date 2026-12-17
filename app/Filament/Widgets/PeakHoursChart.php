<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Services\Dsh\SalesAnalyticsService;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** Jumlah transaksi per jam — mengungkap jam ramai untuk penjadwalan staf. */
class PeakHoursChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $heading = 'Jam Ramai';

    protected ?string $description = 'Jumlah transaksi per jam pada periode terpilih';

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
        $hours = app(SalesAnalyticsService::class)->ordersByHour($this->pageFilters ?? []);
        $max = max($hours['data'] ?: [0]);

        return [
            'datasets' => [[
                'label' => 'Transaksi',
                // Jam teramai disorot warna lain agar langsung terbaca.
                'data' => $hours['data'],
                'backgroundColor' => array_map(fn ($n) => $max > 0 && $n === $max ? '#f59e0b' : '#2f8f5b', $hours['data']),
                'borderRadius' => 4,
            ]],
            'labels' => $hours['labels'],
        ];
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
        ];
    }
}
