<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\DocumentActions;
use App\Filament\Support\TableExporter;
use App\Services\ActivityLogger;
use App\Services\Dsh\ProductionReportService;
use App\Services\Pdf\DocumentPdf;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Laporan Produksi (Tahap 1 SPV Produksi, 2026-10-03): volume vs target per
 * bahan, waktu proses, capaian vs rencana PO, serta mutu (QC gagal, kemas
 * ulang, dimusnahkan, dibatalkan) untuk periode pilihan. Read-only dari data
 * batch & packing lewat ProductionReportService.
 */
class LaporanProduksi extends Page
{
    protected string $view = 'filament.pages.laporan-produksi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Laporan Produksi';

    protected static ?string $title = 'Laporan Produksi';

    protected static ?string $slug = 'laporan-produksi';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return CompanyRoleAccess::check(['spv_produksi']) ? 'Laporan' : 'Pantau SCM';
    }

    public string $period = '30_hari';

    public ?string $from = null;

    public ?string $to = null;

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']) || CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function getRange(): array
    {
        return ProductionReportService::range($this->period, $this->from, $this->to);
    }

    public function getReport(): array
    {
        [$from, $to] = $this->getRange();

        return app(ProductionReportService::class)->build($from, $to);
    }

    protected function getHeaderActions(): array
    {
        return [
            DocumentActions::print('cetakPdf', 'production_report', 'Cetak PDF', function ($record, array $data, $livewire) {
                [$from, $to] = $livewire->getRange();

                return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
            })->color('gray'),
            Action::make('unduhPdf')
                ->label('Unduh PDF')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->action(function () {
                    [$from, $to] = $this->getRange();

                    return app(DocumentPdf::class)->productionReport($from, $to);
                }),
            Action::make('unduhExcel')
                ->label('Unduh Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(function () {
                    [$from, $to] = $this->getRange();
                    $report = $this->getReport();

                    $rows = collect($report['perIngredient'])->map(fn ($r) => [
                        $r['name'], $r['unit'], $r['target'], $r['hasil'], $r['pct'] === null ? '' : $r['pct'] / 100,
                        $r['rencana'], $r['capaianRencana'] === null ? '' : $r['capaianRencana'] / 100, $r['dimusnahkan'],
                    ]);

                    ActivityLogger::log('export.table', 'Mengekspor Laporan Produksi '.$from->format('d/m/Y').' - '.$to->format('d/m/Y').' (XLSX)', null, ['format' => 'xlsx']);

                    return response()->streamDownload(
                        fn () => TableExporter::write('xlsx', ['Bahan', 'Satuan', 'Target', 'Dihasilkan', 'Capaian target', 'Rencana PO', 'Capaian rencana', 'Dimusnahkan'], $rows),
                        'laporan-produksi-'.$from->format('Ymd').'-'.$to->format('Ymd').'.xlsx',
                    );
                }),
        ];
    }
}
