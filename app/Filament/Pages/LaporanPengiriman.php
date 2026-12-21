<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\TableExporter;
use App\Services\ActivityLogger;
use App\Services\Dsh\ProductionReportService;
use App\Services\Dsh\ShippingReportService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Laporan Pengiriman (2026-10-04): jumlah kirim, waktu tempuh, keterlambatan, kendala, paket ditolak, dan kinerja
 * per ekspedisi untuk periode pilihan. Read-only; dibaca SPV Pengiriman dan manajemen.
 */
class LaporanPengiriman extends Page
{
    protected string $view = 'filament.pages.laporan-pengiriman';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Laporan Pengiriman';

    protected static ?string $title = 'Laporan Pengiriman';

    protected static ?string $slug = 'laporan-pengiriman';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return CompanyRoleAccess::check(['spv_pengiriman']) ? 'Laporan' : 'Pantau SCM';
    }

    public string $period = '30_hari';

    public ?string $from = null;

    public ?string $to = null;

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::check(['spv_pengiriman']) || CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_pengiriman']);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function getRange(): array
    {
        return ProductionReportService::range($this->period, $this->from, $this->to);
    }

    public function getReport(): array
    {
        [$from, $to] = $this->getRange();

        return app(ShippingReportService::class)->build($from, $to);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('unduhExcel')
                ->label('Unduh Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(function () {
                    [$from, $to] = $this->getRange();
                    $report = $this->getReport();
                    $k = $report['kpi'];

                    $rows = collect([
                        ['Pengiriman dimulai', $k['dikirim']], ['Sudah tiba', $k['tiba']], ['Rata-rata waktu tempuh (jam)', $k['avgTempuhJam'] ?? ''],
                        ['Terlambat (>'.$report['sla'].' jam)', $k['terlambat']], ['Kendala dilaporkan', $k['kendala']], ['Paket ditolak saat serah terima', $k['ditolak']],
                        ['Tiba dikonfirmasi kasir outlet', $k['tibaOlehOutlet']], ['Tiba dikonfirmasi SPV Pengiriman', $k['tibaOlehSpv']],
                    ])->concat(collect($report['incidentTypes'])->map(fn ($r) => ['Kendala: '.$r['label'], $r['count']]))
                        ->concat(collect($report['rejectReasons'])->map(fn ($r) => ['Ditolak: '.$r['label'], $r['count']]))
                        ->concat(collect($report['perVendor'])->map(fn ($v) => ['Ekspedisi '.$v['vendor'].' (kirim / tiba / rata-rata jam / terlambat / kendala)', $v['count'].' / '.$v['delivered'].' / '.($v['avgHours'] ?? '-').' / '.$v['late'].' / '.$v['incidents']]));

                    ActivityLogger::log('export.table', 'Mengekspor Laporan Pengiriman '.$from->format('d/m/Y').' - '.$to->format('d/m/Y').' (XLSX)', null, ['format' => 'xlsx']);

                    return response()->streamDownload(
                        fn () => TableExporter::write('xlsx', ['Ukuran', 'Nilai'], $rows),
                        'laporan-pengiriman-'.$from->format('Ymd').'-'.$to->format('Ymd').'.xlsx',
                    );
                }),
        ];
    }
}
