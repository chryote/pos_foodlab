<?php

namespace App\Filament\Resources\Coupons;

use App\Filament\Resources\Coupons\Pages\ListCoupons;
use App\Filament\Resources\Coupons\Tables\CouponsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Coupon;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Kupon pembayaran kasir (WhatsApp gateway). Dibuat oleh Admin Pusat; manajemen boleh melihat. Kasir memasukkan kodenya
 * saat membayar: kupon menggantikan penuh total satu transaksi dan tampil Rp0 di kas.
 */
class CouponResource extends Resource
{
    protected static ?string $model = Coupon::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?string $navigationLabel = 'Kupon';

    protected static ?string $slug = 'kupon';

    protected static ?string $modelLabel = 'Kupon';

    protected static ?string $pluralModelLabel = 'Kupon';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 5;

    public static function canViewAny(): bool
    {
        return CompanyRoleAccess::management();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;   // dibuat lewat aksi "Buat Kupon" di daftar
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return CouponsTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListCoupons::route('/')];
    }
}
