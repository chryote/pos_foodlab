<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Filament\Support\TableExporter;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use App\Services\Keu\ProfitCalculationService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Perhitungan Laba di grup Kas & Keuangan (Manajemen: Admin Pusat, Manajer Holding, Owner).
 * Menghitung penjualan dari shift yang sudah ditutup per hari across seluruh outlet dengan
 * rincian Harga Jual, HPP, Margin per item per outlet, serta Biaya Operasional dari rugi
 * closing stock bahan operasional di ringkasan outlet/hari untuk Laba Bersih.
 */
class PerhitunganLaba extends Page
{
    protected string $view = 'filament.pages.perhitungan-laba';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static ?string $navigationLabel = 'Perhitungan Laba';

    protected static ?string $title = 'Perhitungan Laba';

    protected static ?string $slug = 'perhitungan-laba';

    protected static string|\UnitEnum|null $navigationGroup = 'Kas & Keuangan';

    protected static ?int $navigationSort = 1;

    public string $period = '30_hari';

    public ?string $from = null;

    public ?string $to = null;

    public string|int|null $outletId = '';

    /** @var list<string> */
    public array $expandedDays = [];

    public static function canAccess(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canAccess();
    }

    /** @return array<int, string> */
    public function outletOptions(): array
    {
        return Outlet::orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function getRange(): array
    {
        return ProfitCalculationService::range($this->period, $this->from, $this->to);
    }

    public function getReport(): array
    {
        [$from, $to] = $this->getRange();

        return app(ProfitCalculationService::class)->build(
            $from,
            $to,
            filled($this->outletId) ? (int) $this->outletId : null,
        );
    }

    public function toggleDay(string $date): void
    {
        if (in_array($date, $this->expandedDays, true)) {
            $this->expandedDays = array_values(array_diff($this->expandedDays, [$date]));

            return;
        }

        $this->expandedDays[] = $date;
    }

    public function expandAllDays(): void
    {
        $this->expandedDays = collect($this->getReport()['days'])->pluck('date')->all();
    }

    public function collapseAllDays(): void
    {
        $this->expandedDays = [];
    }

    public function updatedPeriod(): void
    {
        $this->expandedDays = [];
    }

    public function updatedFrom(): void
    {
        $this->expandedDays = [];
    }

    public function updatedTo(): void
    {
        $this->expandedDays = [];
    }

    public function updatedOutletId(): void
    {
        $this->expandedDays = [];
    }

    public static function formatQty(float|int $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('unduhExcel')
                ->label('Unduh Excel (.xlsx)')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn () => $this->downloadExcel()),
        ];
    }

    protected function downloadExcel(): StreamedResponse
    {
        [$from, $to] = $this->getRange();
        $report = $this->getReport();

        $rows = collect();
        foreach ($report['days'] as $day) {
            foreach ($day['outlets'] as $outlet) {
                if ($outlet['items'] === [] && $outlet['operational_items'] === []) {
                    $rows->push([
                        $day['date'],
                        $outlet['outlet_name'],
                        '— (tidak ada transaksi)',
                        0,
                        0,
                        0,
                        0,
                        0,
                        0,
                        0,
                        0,
                    ]);

                    continue;
                }

                foreach ($outlet['items'] as $item) {
                    $rows->push([
                        $day['date'],
                        $outlet['outlet_name'],
                        $item['product_name'],
                        $item['harga_menu'],
                        $item['qty'],
                        $item['kupon_qty'],
                        $item['harga_jual'],
                        $item['hpp'],
                        $item['margin'],
                        0,
                        $item['margin'],
                    ]);
                }

                foreach ($outlet['operational_items'] as $op) {
                    $rows->push([
                        $day['date'],
                        $outlet['outlet_name'],
                        'Biaya Operasional: '.$op['ingredient_name'].' (Rugi closing)',
                        $op['unit_price'],
                        $op['rugi_qty'],
                        0,
                        0,
                        0,
                        0,
                        $op['biaya_operasional'],
                        -$op['biaya_operasional'],
                    ]);
                }
            }
        }

        $t = $report['totals'];
        $rows->push([
            'TOTAL',
            $t['outlet_count'].' outlet',
            $t['days_count'].' hari · '.$t['shift_count'].' shift',
            '',
            $t['qty'],
            $t['kupon_qty'],
            $t['harga_jual'],
            $t['hpp'],
            $t['margin'],
            $t['biaya_operasional'],
            $t['laba_bersih'],
        ]);

        ActivityLogger::log(
            'export.table',
            'Mengekspor Perhitungan Laba '.$from->format('d/m/Y').' - '.$to->format('d/m/Y').' (XLSX)',
            null,
            ['format' => 'xlsx'],
        );

        return response()->streamDownload(
            fn () => TableExporter::write(
                'xlsx',
                ['Tanggal', 'Outlet', 'Menu / Keterangan', 'Harga Satuan', 'Qty', 'Kupon', 'Harga Jual', 'HPP', 'Margin', 'Biaya Operasional', 'Laba Bersih'],
                $rows,
            ),
            'perhitungan-laba-'.$from->format('Ymd').'-'.$to->format('Ymd').'.xlsx',
        );
    }
}
