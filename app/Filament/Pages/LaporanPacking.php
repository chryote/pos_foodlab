<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\TableExporter;
use App\Services\ActivityLogger;
use App\Services\Dsh\PackingReportService;
use App\Services\Dsh\ProductionReportService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Laporan Packing (2026-10-04): paket dikemas per hari, mutu QC dan penyebab gagal, kemas kurang, kemas ulang,
 * dimusnahkan, serta kecepatan kerja untuk periode pilihan. Read-only; dibaca SPV Packing dan manajemen.
 */
class LaporanPacking extends Page
{
    protected string $view = 'filament.pages.laporan-packing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Laporan Packing';

    protected static ?string $title = 'Laporan Packing';

    protected static ?string $slug = 'laporan-packing';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return CompanyRoleAccess::check(['spv_packing']) ? 'Laporan' : 'Pantau SCM';
    }

    public string $period = '30_hari';

    public ?string $from = null;

    public ?string $to = null;

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::check(['spv_packing']) || CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_packing']);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function getRange(): array
    {
        return ProductionReportService::range($this->period, $this->from, $this->to);
    }

    public function getReport(): array
    {
        [$from, $to] = $this->getRange();

        return app(PackingReportService::class)->build($from, $to);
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
                        ['Paket dikemas', $k['dikemas']], ['QC diperiksa', $k['qcDiperiksa']], ['QC lolos', $k['qcLolos']], ['QC gagal', $k['qcGagal']],
                        ['QC gagal (%)', $k['qcGagalPct'] ?? ''], ['Kemas ulang', $k['kemasUlang']], ['Dimusnahkan', $k['dimusnahkan']],
                        ['Kemas kurang', $k['kemasKurang']], ['PO susulan dibuat', $k['poSusulan']],
                        ['Rata-rata menunggu → dikemas (menit)', $k['avgMenungguDikemas'] ?? ''], ['Rata-rata dikemas → QC lolos (menit)', $k['avgDikemasKeQc'] ?? ''],
                    ])->concat(collect($report['failReasons'])->map(fn ($r) => ['QC gagal: '.$r['label'], $r['count']]))
                        ->concat(collect($report['shortReasons'])->map(fn ($r) => ['Kemas kurang: '.$r['label'], $r['count']]))
                        ->concat(collect($report['daily'])->map(fn ($d) => ['Dikemas '.$d['date'], $d['count']]));

                    ActivityLogger::log('export.table', 'Mengekspor Laporan Packing '.$from->format('d/m/Y').' - '.$to->format('d/m/Y').' (XLSX)', null, ['format' => 'xlsx']);

                    return response()->streamDownload(
                        fn () => TableExporter::write('xlsx', ['Ukuran', 'Nilai'], $rows),
                        'laporan-packing-'.$from->format('Ymd').'-'.$to->format('Ymd').'.xlsx',
                    );
                }),
        ];
    }
}
