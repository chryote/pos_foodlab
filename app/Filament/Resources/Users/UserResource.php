<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Filament\Support\AdminPusatAccess;
use App\Models\ActivityLog;
use App\Models\FaceEnrollment;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Akun login oleh Admin Pusat: buat akun, ubah peran, aktif/nonaktif, reset
 * password. Semua perubahan lewat UserAdministrationService (pengaman + log).
 * Data kepegawaian (gaji, HP, dst) tetap di menu Manajemen Pegawai.
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'Akun Pengguna';

    protected static ?string $modelLabel = 'Akun Pengguna';

    protected static ?string $pluralModelLabel = 'Akun Pengguna';

    protected static ?string $slug = 'akun-pengguna';

    protected static string|\UnitEnum|null $navigationGroup = 'SDM';

    protected static ?string $recordTitleAttribute = 'name';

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
        return AdminPusatAccess::check();
    }

    public static function canEdit($record): bool
    {
        return AdminPusatAccess::check();
    }

    public static function canDelete($record): bool
    {
        return false;   // akun tidak dihapus (jejak audit) — cukup dinonaktifkan
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'username'];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['companyRoles.company', 'outletRoles.outlet', 'employee', 'todayPin', 'latestFaceEnrollment.documents'])
            ->addSelect('users.*')
            ->addSelect([
                'last_login_at' => ActivityLog::select('created_at')
                    ->whereColumn('activity_logs.user_id', 'users.id')
                    ->where('action', 'auth.login')
                    ->orderByDesc('created_at')
                    ->limit(1),
                'has_face' => FaceEnrollment::selectRaw('1')
                    ->whereColumn('face_enrollments.user_id', 'users.id')
                    ->limit(1),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
