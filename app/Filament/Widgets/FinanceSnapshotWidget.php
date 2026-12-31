<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\LaporanKeuangan;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\CashHandover;
use App\Services\Keu\KeuReportService;
use Filament\Widgets\Widget;

/**
 * Manajer Holding / Owner — strip "Keuangan bulan ini" di dasbor: pendapatan, laba bersih konsolidasi, kas terkonfirmasi,
 * dan setoran yang masih tertahan. Angkanya dari KeuReportService (sama dengan Laporan Keuangan); bulan berjalan = sampai hari ini.
 */
class FinanceSnapshotWidget extends Widget
{
    protected string $view = 'filament.widgets.finance-snapshot-widget';

    protected ?string $pollingInterval = '60s';

    protected static ?int $sort = -8;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return CompanyRoleAccess::check(['owner']) && ! AdminPusatAccess::check();
    }

    /** @return array<string, mixed> */
    public function getSnapshot(): array
    {
        $month = now()->format('Y-m');
        $report = app(KeuReportService::class)->buildConsolidated($month);

        return [
            'label' => now()->translatedFormat('F Y'),
            'revenue' => $report['totalRevenue'],
            'net' => $report['totalNetProfit'],
            'cash' => (float) collect($report['perCompany'])->sum('cashConfirmed'),
            'pending' => (float) CashHandover::where('status', 'disetor')->sum('total_kas_fisik'),
            'pendingCount' => CashHandover::where('status', 'disetor')->count(),
            'payrollDraft' => $report['payrollDraft'],
            'url' => LaporanKeuangan::getUrl(),
        ];
    }
}
