<?php

namespace App\Filament\Resources\PrinterConnectionLogs;

use App\Filament\Resources\PrinterConnectionLogs\Pages\ListPrinterConnectionLogs;
use App\Filament\Resources\PrinterConnectionLogs\Schemas\PrinterConnectionLogInfolist;
use App\Filament\Resources\PrinterConnectionLogs\Tables\PrinterConnectionLogsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PrinterConnectionLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Log diagnostik kegagalan koneksi/cetak printer thermal — read-only untuk role manajemen agar tim teknis/pusat dapat menginvestigasi handshake Bluetooth/USB per perangkat.
 */
class PrinterConnectionLogResource extends Resource
{
    protected static ?string $model = PrinterConnectionLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPrinter;

    protected static ?string $navigationLabel = 'Log Printer';

    protected static ?string $modelLabel = 'Log Printer';

    protected static ?string $pluralModelLabel = 'Log Printer';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function canViewAny(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['outlet', 'user']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return PrinterConnectionLogInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PrinterConnectionLogsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPrinterConnectionLogs::route('/'),
        ];
    }
}
