<?php

namespace App\Filament\Resources\Expenses;

use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\Expenses\Schemas\ExpenseInfolist;
use App\Filament\Resources\Expenses\Tables\ExpensesTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Expense;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Pengeluaran Outlet (2026-10-04): semua pengeluaran dari laci kasir beserta foto nota/foto barang dan bahan yang dibeli
 * (belanja bahan). Hanya dilihat: manajemen (semua outlet) dan SPV Regional (outlet wilayahnya). Belanja dengan harga per unit
 * janggal ditandai "Perlu ditinjau".
 */
class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $navigationLabel = 'Pengeluaran Outlet';

    protected static ?string $slug = 'pengeluaran-outlet';

    protected static ?string $modelLabel = 'Pengeluaran';

    protected static ?string $pluralModelLabel = 'Pengeluaran Outlet';

    protected static string|\UnitEnum|null $navigationGroup = 'Kas & Keuangan';

    protected static ?int $navigationSort = 7;

    public static function canViewAny(): bool
    {
        return CompanyRoleAccess::management() || CompanyRoleAccess::check(['spv_regional']);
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
        $query = parent::getEloquentQuery();

        // SPV Regional hanya melihat outlet wilayahnya; manajemen melihat semua.
        return CompanyRoleAccess::management() ? $query : $query->whereIn('outlet_id', Auth::user()->regionOutletIds());
    }

    public static function getNavigationBadge(): ?string
    {
        $n = static::getEloquentQuery()->whereNotNull('review_flag')->where('created_at', '>=', now()->subDays(7))->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return ExpenseInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ExpensesTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListExpenses::route('/')];
    }
}
