<?php

namespace App\Filament\Resources\StockCorrectionRequests;

use App\Filament\Resources\StockCorrectionRequests\Pages\ListStockCorrectionRequests;
use App\Filament\Resources\StockCorrectionRequests\Schemas\StockCorrectionRequestInfolist;
use App\Filament\Resources\StockCorrectionRequests\Tables\StockCorrectionRequestsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\StockCorrectionRequest;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pengajuan koreksi stok outlet (`mode = set`) oleh Admin Pusat yang harus
 * disetujui Manajer Holding sebelum mengubah stok sistem.
 */
class StockCorrectionRequestResource extends Resource
{
    protected static ?string $model = StockCorrectionRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?string $navigationLabel = 'Persetujuan Koreksi Stok';

    protected static ?string $modelLabel = 'Koreksi Stok';

    protected static ?string $pluralModelLabel = 'Persetujuan Koreksi Stok';

    protected static ?string $slug = 'persetujuan-koreksi-stok';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Data';

    protected static ?int $navigationSort = 6;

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

        $count = StockCorrectionRequest::query()->where('status', 'menunggu')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['outlet', 'requestedBy', 'reviewedBy', 'deliveryInvoice', 'items.ingredient']);
    }

    public static function infolist(Schema $schema): Schema
    {
        return StockCorrectionRequestInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return StockCorrectionRequestsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockCorrectionRequests::route('/'),
        ];
    }
}
