<?php

namespace App\Filament\Resources\AttendanceLogs;

use App\Filament\Resources\AttendanceLogs\Pages\ListAttendanceLogs;
use App\Filament\Resources\AttendanceLogs\Schemas\AttendanceLogInfolist;
use App\Filament\Resources\AttendanceLogs\Tables\AttendanceLogsTable;
use App\Filament\Support\AdminPusatAccess;
use App\Models\AttendanceLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Daftar absensi / foto check-in harian pegawai (kasir outlet & staf) di bawah grup SDM.
 * Admin Pusat memeriksa kecocokan foto check-in terhadap foto referensi dari Akun Pengguna (Daftar Wajah).
 */
class AttendanceLogResource extends Resource
{
    protected static ?string $model = AttendanceLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCamera;

    protected static ?string $navigationLabel = 'Absensi';

    protected static ?string $modelLabel = 'Absensi';

    protected static ?string $pluralModelLabel = 'Absensi';

    protected static ?string $slug = 'absensi';

    protected static string|\UnitEnum|null $navigationGroup = 'SDM';

    public static function shouldRegisterNavigation(): bool
    {
        return AdminPusatAccess::check();
    }

    public static function canViewAny(): bool
    {
        return AdminPusatAccess::check();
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
        $count = AttendanceLog::where('verification_status', 'menunggu')
            ->whereNotNull('photo_path')
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['user.latestFaceEnrollment.documents', 'documents', 'outlet', 'company', 'verifier']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AttendanceLogInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AttendanceLogsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAttendanceLogs::route('/'),
        ];
    }
}
