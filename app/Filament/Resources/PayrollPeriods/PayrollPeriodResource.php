<?php

namespace App\Filament\Resources\PayrollPeriods;

use App\Filament\Resources\PayrollPeriods\Pages\ListPayrollPeriods;
use App\Filament\Resources\PayrollPeriods\Pages\ViewPayrollPeriod;
use App\Filament\Resources\PayrollPeriods\RelationManagers\PayslipsRelationManager;
use App\Filament\Resources\PayrollPeriods\Schemas\PayrollPeriodInfolist;
use App\Filament\Resources\PayrollPeriods\Tables\PayrollPeriodsTable;
use App\Models\PayrollPeriod;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Periode payroll TIDAK dibuat lewat form Create standar — cuma lewat aksi
 * "Generate Slip Gaji" di header tabel (lihat PayrollPeriodsTable), yang
 * memanggil PayrollService::generate() apa adanya (logic tidak ditulis
 * ulang). Makanya tidak ada halaman/route 'create' & 'edit' di sini.
 */
class PayrollPeriodResource extends Resource
{
    protected static ?string $model = PayrollPeriod::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet; // beda dari ikon Kas (Banknotes) agar terbaca di sidebar ciut

    protected static ?string $navigationLabel = 'Penggajian';

    protected static string|\UnitEnum|null $navigationGroup = 'SDM';

    protected static ?string $modelLabel = 'Periode Payroll';

    protected static ?string $pluralModelLabel = 'Periode Payroll';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canViewAny(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return PayrollPeriodInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PayrollPeriodsTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getRelations(): array
    {
        return [
            PayslipsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayrollPeriods::route('/'),
            'view' => ViewPayrollPeriod::route('/{record}'),
        ];
    }
}
