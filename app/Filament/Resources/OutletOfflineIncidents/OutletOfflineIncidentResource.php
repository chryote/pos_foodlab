<?php

namespace App\Filament\Resources\OutletOfflineIncidents;

use App\Filament\Resources\OutletOfflineIncidents\Pages\ListOutletOfflineIncidents;
use App\Filament\Resources\OutletOfflineIncidents\Schemas\OutletOfflineIncidentInfolist;
use App\Filament\Resources\OutletOfflineIncidents\Tables\OutletOfflineIncidentsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\OutletOfflineIncident;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Riwayat insiden offline dan sinkronisasi transaksi POS per outlet — read-only untuk manajemen & analisis teknis.
 */
class OutletOfflineIncidentResource extends Resource
{
    protected static ?string $model = OutletOfflineIncident::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWifi;

    protected static ?string $navigationLabel = 'Detektor Offline Outlet';

    protected static ?string $modelLabel = 'Insiden Offline Outlet';

    protected static ?string $pluralModelLabel = 'Insiden Offline Outlet';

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
        return OutletOfflineIncidentInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return OutletOfflineIncidentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOutletOfflineIncidents::route('/'),
        ];
    }
}
