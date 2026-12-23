<?php

namespace App\Filament\Resources\PosChecklistItems;

use App\Filament\Resources\PosChecklistItems\Pages\CreatePosChecklistItem;
use App\Filament\Resources\PosChecklistItems\Pages\EditPosChecklistItem;
use App\Filament\Resources\PosChecklistItems\Pages\ListPosChecklistItems;
use App\Filament\Resources\PosChecklistItems\Schemas\PosChecklistItemForm;
use App\Filament\Resources\PosChecklistItems\Tables\PosChecklistItemsTable;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PosChecklistItem;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Master Checklist POS ("Checklist Sebelum Buka Booth" saat kasir login).
 * Berlaku global untuk semua outlet; dikelola Admin Pusat, manajer/owner hanya melihat.
 */
class PosChecklistItemResource extends Resource
{
    protected static ?string $model = PosChecklistItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $navigationLabel = 'Checklist POS';

    protected static ?string $modelLabel = 'Item Checklist POS';

    protected static ?string $pluralModelLabel = 'Checklist POS';

    protected static ?string $slug = 'checklist-pos';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 9;

    protected static ?string $recordTitleAttribute = 'label';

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
        return ['label', 'key'];
    }

    public static function form(Schema $schema): Schema
    {
        return PosChecklistItemForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PosChecklistItemsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPosChecklistItems::route('/'),
            'create' => CreatePosChecklistItem::route('/create'),
            'edit' => EditPosChecklistItem::route('/{record}/edit'),
        ];
    }
}
