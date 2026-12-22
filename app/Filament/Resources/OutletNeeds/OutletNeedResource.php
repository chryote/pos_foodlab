<?php

namespace App\Filament\Resources\OutletNeeds;

use App\Filament\Resources\OutletNeeds\Pages\CreateOutletNeed;
use App\Filament\Resources\OutletNeeds\Pages\EditOutletNeed;
use App\Filament\Resources\OutletNeeds\Pages\ListOutletNeeds;
use App\Filament\Resources\OutletNeeds\Schemas\OutletNeedForm;
use App\Filament\Resources\OutletNeeds\Tables\OutletNeedsTable;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\OutletNeed;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Master Kebutuhan Outlet non-stok (mis. gunting, lakban, perlengkapan operasional).
 * Item di sini muncul di tab "Kebutuhan outlet" pada layar Pengeluaran kasir tanpa melacak stok.
 */
class OutletNeedResource extends Resource
{
    protected static ?string $model = OutletNeed::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?string $navigationLabel = 'Kebutuhan Outlet';

    protected static ?string $modelLabel = 'Kebutuhan Outlet';

    protected static ?string $pluralModelLabel = 'Kebutuhan Outlet';

    protected static ?string $slug = 'kebutuhan-outlet';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'name';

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
        return AdminPusatAccess::check() && ! $record->expenseOutletNeeds()->exists();
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'unit'];
    }

    public static function form(Schema $schema): Schema
    {
        return OutletNeedForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return OutletNeedsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOutletNeeds::route('/'),
            'create' => CreateOutletNeed::route('/create'),
            'edit' => EditOutletNeed::route('/{record}/edit'),
        ];
    }
}
