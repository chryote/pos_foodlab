<?php

namespace App\Filament\Pages;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\Outlet;
use App\Services\Dsh\SalesAnalyticsService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * Dasbor dengan filter periode & outlet. Filter hanya tampil untuk role
 * manajemen (admin_pusat/manajer_holding/owner) — widget analitik penjualan
 * hanya untuk mereka; dasbor SPV tidak memakai filter ini.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function persistsFiltersInSession(): bool
    {
        return true;
    }

    /**
     * Wadah filter hanya dipasang untuk role manajemen. Menyembunyikan isinya saja
     * (Section->visible) tidak cukup — Filament tetap merender wadah kosongnya dan
     * dasbor SPV jadi turun ±32 px dengan celah kosong di bawah judul.
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            ...(CompanyRoleAccess::management() ? [$this->getFiltersFormContentComponent()] : []),
            $this->getWidgetsContentComponent(),
        ]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->visible(fn () => CompanyRoleAccess::management())
                ->columnSpanFull()
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->compact()
                ->schema([
                    Select::make('period')
                        ->label('Periode')
                        ->options(SalesAnalyticsService::PERIODS)
                        ->default('30_hari')
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->live(),
                    DatePicker::make('dari')
                        ->label('Dari tanggal')
                        ->visible(fn (Get $get) => $get('period') === 'kustom')
                        ->maxDate(now())
                        ->live(),
                    DatePicker::make('sampai')
                        ->label('Sampai tanggal')
                        ->visible(fn (Get $get) => $get('period') === 'kustom')
                        ->maxDate(now())
                        ->live(),
                    Select::make('outlet')
                        ->label('Outlet')
                        ->options(fn () => Outlet::orderBy('name')->pluck('name', 'id'))
                        ->placeholder('Semua outlet')
                        ->native(false)
                        ->live(),
                ]),
        ]);
    }
}
