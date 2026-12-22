<?php

namespace App\Filament\Resources\ReceiptFormats;

use App\Filament\Resources\ReceiptFormats\Pages\CreateReceiptFormat;
use App\Filament\Resources\ReceiptFormats\Pages\EditReceiptFormat;
use App\Filament\Resources\ReceiptFormats\Pages\ListReceiptFormats;
use App\Filament\Resources\ReceiptFormats\Schemas\ReceiptFormatForm;
use App\Filament\Resources\ReceiptFormats\Tables\ReceiptFormatsTable;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\ReceiptFormat;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Format Nota (struk POS setelah pelanggan membayar) di bawah Master Data.
 * Mendukung 1 pengaturan global (Semua Outlet) dan override per outlet:
 * gambar header, gambar QRIS, subjudul header, dan teks footer.
 * Admin Pusat mengelola; Manajer Holding / Owner hanya melihat.
 */
class ReceiptFormatResource extends Resource
{
    protected static ?string $model = ReceiptFormat::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPrinter;

    protected static ?string $navigationLabel = 'Format Nota';

    protected static ?string $modelLabel = 'Format Nota';

    protected static ?string $pluralModelLabel = 'Format Nota';

    protected static ?string $slug = 'format-nota';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 8;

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

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['outlet', 'updatedBy', 'documents']);
    }

    public static function form(Schema $schema): Schema
    {
        return ReceiptFormatForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReceiptFormatsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReceiptFormats::route('/'),
            'create' => CreateReceiptFormat::route('/create'),
            'edit' => EditReceiptFormat::route('/{record}/edit'),
        ];
    }
}
