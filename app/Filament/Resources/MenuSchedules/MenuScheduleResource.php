<?php

namespace App\Filament\Resources\MenuSchedules;

use App\Filament\Resources\MenuSchedules\Pages\CreateMenuSchedule;
use App\Filament\Resources\MenuSchedules\Pages\EditMenuSchedule;
use App\Filament\Resources\MenuSchedules\Pages\ListMenuSchedules;
use App\Filament\Resources\MenuSchedules\Schemas\MenuScheduleForm;
use App\Filament\Resources\MenuSchedules\Tables\MenuSchedulesTable;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\MenuSchedule;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Master Menu Berjangka: pengaturan global "Jam Tersedia" menu di seluruh outlet.
 * Di luar jam tersedia tersebut, menu otomatis berstatus "Tidak Dapat Dijual" dan tidak dapat dibeli.
 * Dikelola Admin Pusat; Manajer Holding / Owner hanya melihat.
 */
class MenuScheduleResource extends Resource
{
    protected static ?string $model = MenuSchedule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $navigationLabel = 'Menu Berjangka';

    protected static ?string $modelLabel = 'Menu Berjangka';

    protected static ?string $pluralModelLabel = 'Menu Berjangka';

    protected static ?string $slug = 'menu-berjangka';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 4;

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
        return AdminPusatAccess::check();
    }

    public static function canEdit($record): bool
    {
        return AdminPusatAccess::check();
    }

    public static function canDelete($record): bool
    {
        return AdminPusatAccess::check();
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['product.name', 'note'];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['product.category']);
    }

    public static function form(Schema $schema): Schema
    {
        return MenuScheduleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MenuSchedulesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMenuSchedules::route('/'),
            'create' => CreateMenuSchedule::route('/create'),
            'edit' => EditMenuSchedule::route('/{record}/edit'),
        ];
    }
}
