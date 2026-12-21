<?php

namespace App\Providers;

use App\Filament\Support\TableExporter;
use App\Support\PrivateFileUrl;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureTableDefaults();
        PrivateFileUrl::install();
        Blade::directive('documentUrl', fn (string $expression): string => "<?php echo e(app(\\App\\Services\\DocumentService::class)->url({$expression})); ?>");
    }

    /**
     * Bawaan SEMUA tabel panel (tabel yang mengatur sendiri tetap menang):
     *  - tombol "Ekspor" (Excel/CSV) sesuai kolom, filter, dan urutan yang sedang aktif;
     *  - filter & urutan diingat selama sesi (pindah halaman lalu kembali tidak mereset);
     *    pencarian SENGAJA tidak diingat agar tabel tidak tampak kosong tanpa sebab;
     *  - 25 baris per halaman dengan pilihan 10/25/50/100.
     */
    private function configureTableDefaults(): void
    {
        Table::configureUsing(function (Table $table): void {
            $table
                ->persistFiltersInSession()
                ->persistSortInSession()
                ->paginationPageOptions([10, 25, 50, 100])
                ->defaultPaginationPageOption(25)
                ->headerActions([
                    ActionGroup::make([
                        Action::make('exportXlsx')
                            ->label('Excel (.xlsx)')
                            ->icon(Heroicon::OutlinedTableCells)
                            ->action(fn ($livewire) => TableExporter::download($livewire, 'xlsx')),
                        Action::make('exportCsv')
                            ->label('CSV (.csv)')
                            ->icon(Heroicon::OutlinedDocumentText)
                            ->action(fn ($livewire) => TableExporter::download($livewire, 'csv')),
                    ])
                        ->label('Ekspor')
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->button()
                        ->color('gray')
                        ->size('sm'),
                ]);
        });
    }
}
