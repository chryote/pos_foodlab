<?php

namespace App\Filament\Resources\Feedbacks;

use App\Filament\Resources\Feedbacks\Pages\ListFeedbacks;
use App\Filament\Resources\Feedbacks\Schemas\FeedbackInfolist;
use App\Filament\Resources\Feedbacks\Tables\FeedbackTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Feedback;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Kotak masukan dari pengguna (masa review). Dilihat role manajemen; hanya
 * Admin Pusat yang mengubah status/catatan.
 */
class FeedbackResource extends Resource
{
    protected static ?string $model = Feedback::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftEllipsis;

    protected static ?string $navigationLabel = 'Masukan Pengguna';

    protected static ?string $slug = 'masukan';

    protected static ?string $modelLabel = 'Masukan';

    protected static ?string $pluralModelLabel = 'Masukan Pengguna';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    /** Manajemen melihat semua masukan; peran lain hanya masukannya sendiri ("Masukan Saya") beserta tanggapan Admin. */
    public static function getNavigationLabel(): string
    {
        return CompanyRoleAccess::management() ? 'Masukan Pengguna' : 'Masukan Saya';
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canViewAny();
    }

    public static function canViewAny(): bool
    {
        return \Illuminate\Support\Facades\Auth::check();
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery();

        return CompanyRoleAccess::management() ? $query : $query->where('user_id', \Illuminate\Support\Facades\Auth::id());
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

    public static function getNavigationBadge(): ?string
    {
        if (! CompanyRoleAccess::management()) {
            return null;
        }

        $new = Feedback::where('status', 'baru')->count();

        return $new > 0 ? (string) $new : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return FeedbackInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FeedbackTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFeedbacks::route('/'),
        ];
    }
}
