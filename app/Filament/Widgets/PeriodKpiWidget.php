<?php

namespace App\Filament\Widgets;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\Idr;
use App\Filament\Support\StatCardsWidget;
use App\Services\Dsh\SalesAnalyticsService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/** KPI penjualan periode terpilih + pertumbuhan dibanding periode sebelumnya yang sama panjang. */
class PeriodKpiWidget extends StatCardsWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = -3;

    protected ?string $pollingInterval = '60s';

    public static function canView(): bool
    {
        return CompanyRoleAccess::management();
    }

    private static function growth(?float $pct): string
    {
        if ($pct === null) {
            return 'belum ada pembanding';
        }

        $arrow = $pct >= 0 ? '▲' : '▼';

        return $arrow.' '.number_format(abs($pct), 1, ',', '.').'% dibanding periode sebelumnya';
    }

    public function cards(): array
    {
        $svc = app(SalesAnalyticsService::class);
        $filters = $this->pageFilters ?? [];
        $k = $svc->kpi($filters);
        $label = $svc->label($filters);

        return [
            ['label' => 'Omzet · '.$label, 'value' => Idr::format($k['revenue']), 'description' => self::growth($k['revenueGrowth']), 'icon' => 'currency-dollar',
                'accent' => ($k['revenueGrowth'] ?? 0) >= 0 ? 'success' : 'danger'],
            ['label' => 'Transaksi', 'value' => number_format($k['orders'], 0, ',', '.'), 'description' => self::growth($k['ordersGrowth']), 'icon' => 'shopping-bag',
                'accent' => ($k['ordersGrowth'] ?? 0) >= 0 ? 'primary' : 'warning'],
            ['label' => 'Rata-rata per transaksi', 'value' => Idr::format($k['avgTicket']), 'description' => 'omzet ÷ jumlah transaksi', 'icon' => 'receipt-percent', 'accent' => 'primary'],
            ['label' => 'Tingkat pembatalan', 'value' => number_format($k['cancelRate'], 1, ',', '.').'%', 'description' => 'dari seluruh pesanan periode ini', 'icon' => 'x-circle',
                'accent' => $k['cancelRate'] >= 5 ? 'danger' : 'gray'],
            ['label' => 'Selisih kas shift', 'value' => ($k['cashVariance'] > 0 ? '+' : ($k['cashVariance'] < 0 ? '−' : '')).Idr::format(abs($k['cashVariance'])), 'description' => 'total selisih penutupan shift', 'icon' => 'banknotes',
                'accent' => abs($k['cashVariance']) >= (int) config('tasks.cash_variance_alert') ? 'warning' : 'gray'],
        ];
    }
}
