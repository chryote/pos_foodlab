<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\TableExporter;
use App\Models\Outlet;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Dsh\ProductionReportService;
use App\Services\Dsh\RegionReportService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Laporan Region (2026-10-04): ringkasan tiap outlet di region SPV Regional — penjualan, pembatalan, kas (selisih dan
 * setoran tertunda), stok kritis, kedaluwarsa, antrean PO dan retur. Read-only; hanya untuk SPV Regional (outlet region-nya).
 */
class LaporanRegion extends Page
{
    protected string $view = 'filament.pages.laporan-region';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Laporan Region';

    protected static ?string $title = 'Laporan Region';

    protected static ?string $slug = 'laporan-region';

    protected static ?int $navigationSort = 5;

    public static function getNavigationGroup(): ?string
    {
        return CompanyRoleAccess::check(['spv_regional']) ? 'Laporan' : 'Pantau SCM';
    }

    public string $period = '7_hari';

    public ?string $from = null;

    public ?string $to = null;

    /** Wilayah (id SPV Regional) yang dipilih manajemen; kosong = semua outlet. SPV Regional selalu hanya wilayahnya sendiri. */
    public string|int|null $wilayah = null;

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::check(['spv_regional']) || CompanyRoleAccess::management();
    }

    public static function isManagement(): bool
    {
        return ! CompanyRoleAccess::check(['spv_regional']) && CompanyRoleAccess::management();
    }

    /**
     * Pilihan wilayah untuk manajemen: tiap SPV Regional beserta jumlah outletnya.
     *
     * @return array<int, string>
     */
    public function wilayahOptions(): array
    {
        return User::whereHas('outletRoles', fn ($q) => $q->where('role', 'spv_regional')->where('is_active', true))
            ->orderBy('name')->get()
            ->mapWithKeys(fn ($u) => [$u->id => 'Wilayah '.$u->name.' ('.$u->regionOutletIds()->count().' outlet)'])->all();
    }

    /** Outlet yang dilaporkan: wilayah SPV Regional yang login; atau (manajemen) wilayah terpilih / semua outlet. */
    public function outletIds()
    {
        if (! self::isManagement()) {
            return Auth::user()->regionOutletIds();
        }

        $spv = filled($this->wilayah) ? User::find((int) $this->wilayah) : null;

        return $spv ? $spv->regionOutletIds() : Outlet::orderBy('id')->pluck('id');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_regional']);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function getRange(): array
    {
        return ProductionReportService::range($this->period, $this->from, $this->to);
    }

    public function getReport(): array
    {
        [$from, $to] = $this->getRange();

        return app(RegionReportService::class)->build($from, $to, $this->outletIds());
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

                    $rows = collect($report['rows'])->map(fn ($r) => [
                        $r['outlet'], $r['sales'], $r['transactions'], $r['cancelled'], $r['cancelWaiting'], $r['cashVariance'], $r['handoverWaiting'],
                        $r['stockLoss'], $r['criticalStock'], $r['expiringLots'], $r['poWaiting'], $r['poRejected'], $r['returWaiting'],
                    ]);

                    ActivityLogger::log('export.table', 'Mengekspor Laporan Region '.$from->format('d/m/Y').' - '.$to->format('d/m/Y').' (XLSX)', null, ['format' => 'xlsx']);

                    return response()->streamDownload(
                        fn () => TableExporter::write('xlsx', ['Outlet', 'Penjualan', 'Transaksi', 'Dibatalkan', 'Pembatalan menunggu', 'Selisih kas', 'Setoran menunggu', 'Kerugian stok', 'Stok kritis', 'Lot segera kedaluwarsa', 'PO menunggu', 'PO ditolak', 'Retur menunggu'], $rows),
                        'laporan-region-'.$from->format('Ymd').'-'.$to->format('Ymd').'.xlsx',
                    );
                }),
        ];
    }
}
