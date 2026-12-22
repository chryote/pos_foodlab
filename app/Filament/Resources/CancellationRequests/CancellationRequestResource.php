<?php

namespace App\Filament\Resources\CancellationRequests;

use App\Filament\Resources\CancellationRequests\Pages\ListCancellationRequests;
use App\Filament\Resources\CancellationRequests\Schemas\CancellationRequestInfolist;
use App\Filament\Resources\CancellationRequests\Tables\CancellationRequestsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\CancellationRequest;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pengajuan dan persetujuan pembatalan pesanan POS di bawah grup Sistem.
 * Seluruh role manajemen (Admin Pusat, Manajer Holding, Owner) dapat melihat
 * daftarnya; hanya Admin Pusat yang dapat menyetujui, menolak, atau
 * membatalkan pesanan aktif (`diproses` / `siap`) secara langsung.
 */
class CancellationRequestResource extends Resource
{
    protected static ?string $model = CancellationRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedXCircle;

    protected static ?string $navigationLabel = 'Pembatalan Pesanan';

    protected static ?string $modelLabel = 'Pembatalan Pesanan';

    protected static ?string $pluralModelLabel = 'Pembatalan Pesanan';

    protected static ?string $slug = 'pembatalan-pesanan';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 3;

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

        $count = CancellationRequest::where('status', 'menunggu')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['order.outlet', 'order.items.product', 'requestedBy', 'approvedBy']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CancellationRequestInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CancellationRequestsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCancellationRequests::route('/'),
        ];
    }
}
