<?php

namespace App\Filament\Resources\Ingredients;

use App\Filament\Resources\Ingredients\Pages\CreateIngredient;
use App\Filament\Resources\Ingredients\Pages\EditIngredient;
use App\Filament\Resources\Ingredients\Pages\ListIngredients;
use App\Filament\Resources\Ingredients\Schemas\IngredientForm;
use App\Filament\Resources\Ingredients\Tables\IngredientsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Ingredient;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Master item bisnis kopi (bahan baku, produk antara, kemasan, operasional):
 * satuan beli/stok, isi bersih, pelacakan batch & kedaluwarsa, masa simpan,
 * dan penanda "boleh dibeli outlet sendiri". Item tidak dihapus (riwayat stok
 * dan resep merujuknya) — cukup dinonaktifkan.
 */
class IngredientResource extends Resource
{
    protected static ?string $model = Ingredient::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?string $navigationLabel = 'Master Item';

    protected static ?string $modelLabel = 'Item';

    protected static ?string $pluralModelLabel = 'Master Item';

    protected static ?string $slug = 'master-item';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 3;

    /** SPV Produksi: grup Stok; Admin Pusat: grup Master Data. */
    public static function getNavigationGroup(): ?string
    {
        return CompanyRoleAccess::check(['spv_produksi']) ? 'Stok' : 'Master Data';
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::allowed();
    }

    public static function canViewAny(): bool
    {
        return self::allowed();
    }

    public static function canCreate(): bool
    {
        return self::allowed();
    }

    public static function canEdit($record): bool
    {
        return self::allowed();
    }

    public static function canDelete($record): bool
    {
        return false;   // riwayat stok & resep merujuk item — nonaktifkan saja
    }

    private static function allowed(): bool
    {
        return CompanyRoleAccess::check(['admin_pusat', 'manajer_holding', 'spv_produksi']);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'name'];
    }

    public static function form(Schema $schema): Schema
    {
        return IngredientForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return IngredientsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIngredients::route('/'),
            'create' => CreateIngredient::route('/create'),
            'edit' => EditIngredient::route('/{record}/edit'),
        ];
    }
}
