<?php

namespace App\Filament\Pages;

use App\Filament\Support\DocumentActions;
use App\Filament\Support\TableExporter;
use App\Services\ActivityLogger;
use App\Services\Keu\KeuReportService;
use App\Services\Pdf\DocumentPdf;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laporan Keuangan (migrasi Filament Fase 5, 2026-09-22) — Page kustom
 * (BUKAN Resource) karena datanya agregasi read-only dari modul lain
 * (KeuReportService, dipakai apa adanya), bukan 1 model Eloquent mentah.
 * Akses dibatasi admin_pusat/manajer_holding/owner via canAccess() —
 * sebelumnya (versi Inertia) cuma digembok `company.auth` generik, staf PT
 * manapun bisa lihat; ini perbaikan celah lama, bukan scope tambahan.
 */
class LaporanKeuangan extends Page
{
    protected string $view = 'filament.pages.laporan-keuangan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static ?string $navigationLabel = 'Laporan Keuangan';

    protected static ?string $title = 'Laporan Keuangan';

    protected static string|\UnitEnum|null $navigationGroup = 'Kas & Keuangan';

    public string $periodMonth;

    public array $consolidated = [];

    public array $previous = [];

    public function mount(): void
    {
        // <input type="month"> cuma terima format "Y-m" persis — "Y-m-d"
        // (toDateString()) diam-diam ditolak browser, field jadi kosong
        // walau data laporannya sendiri tetap kebaca benar (Carbon::parse
        // juga terima "Y-m"). Ditemukan lewat verifikasi Playwright.
        $this->periodMonth = now()->startOfMonth()->format('Y-m');
        $this->loadReport();
    }

    public function updatedPeriodMonth(): void
    {
        $this->loadReport();
    }

    protected function loadReport(): void
    {
        $svc = app(KeuReportService::class);
        $this->consolidated = $svc->buildConsolidated($this->periodMonth);
        // Bulan sebelumnya (penuh) untuk pembanding ▲▼ di ubin konsolidasi.
        $this->previous = $svc->buildConsolidated(Carbon::parse($this->periodMonth)->subMonthNoOverflow()->format('Y-m'));
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                DocumentActions::print('cetakPdf', 'financial_report', 'Cetak PDF (tab baru)', fn ($record, array $data, $livewire) => ['period' => $livewire->periodMonth]),
                Action::make('unduhPdf')
                    ->label('PDF (.pdf)')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->action(fn () => app(DocumentPdf::class)->financialReport($this->periodMonth)),
                Action::make('unduhExcel')
                    ->label('Excel (.xlsx)')
                    ->icon(Heroicon::OutlinedTableCells)
                    ->action(fn () => $this->downloadExcel()),
            ])
                ->label('Cetak / unduh laporan')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->button()
                ->color('gray'),
        ];
    }

    /** Excel: satu baris per PT + total konsolidasi; kolom uang berupa ANGKA agar bisa dijumlah. */
    protected function downloadExcel(): StreamedResponse
    {
        $report = $this->consolidated;
        $rows = collect($report['perCompany'])->map(fn ($r) => [
            $r['companyName'], $r['revenue'], $r['cogs'], $r['operationalExpenses'], $r['payrollExpenses'], $r['netProfit'], $r['cashConfirmed'],
        ]);
        $rows->push(['Total konsolidasi', $report['totalRevenue'], $report['totalCogs'], $report['totalOperationalExpenses'], $report['totalPayrollExpenses'], $report['totalNetProfit'], $rows->sum(6)]);

        ActivityLogger::log('export.table', 'Mengekspor laporan keuangan '.Carbon::parse($this->periodMonth)->translatedFormat('F Y').' (XLSX)', null, ['format' => 'xlsx']);

        return response()->streamDownload(
            fn () => TableExporter::write('xlsx', ['PT', 'Pendapatan', 'HPP', 'Beban operasional', 'Beban payroll', 'Laba bersih', 'Kas terkonfirmasi'], $rows),
            'laporan-keuangan-'.$this->periodMonth.'.xlsx',
        );
    }

    public static function canAccess(): bool
    {
        return Auth::user()->companyRoles()
            ->whereIn('role', ['admin_pusat', 'manajer_holding', 'owner'])
            ->where('is_active', true)
            ->exists();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }
}
