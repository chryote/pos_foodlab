<?php

namespace App\Filament\Resources\ProductionOrders;

use App\Filament\Resources\ProductionOrders\Pages\ListProductionOrders;
use App\Filament\Resources\ProductionOrders\Tables\ProductionOrdersTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PurchaseOrder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Order Masuk — antrean PO yang sudah disetujui SPV Regional dan menunggu
 * diproduksi (termasuk PO produksi ulang akibat QC gagal). Produksi dimulai
 * langsung dari baris ini lewat ProductionBatchService::start(); tidak ada
 * logika bisnis baru di sini.
 */
class ProductionOrderResource extends Resource
{
    protected static ?string $model = PurchaseOrder::class;

    protected static ?string $recordTitleAttribute = 'po_no';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?string $navigationLabel = 'Order Masuk';

    protected static ?string $modelLabel = 'Order Masuk';

    protected static ?string $pluralModelLabel = 'Order Masuk';

    protected static ?string $slug = 'order-masuk';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Produksi';
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
    }

    public static function canViewAny(): bool
    {
        return CompanyRoleAccess::check(['spv_produksi']);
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

    /** PO disetujui SPV Regional yang belum punya batch aktif. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('purchase_orders.status', 'disetujui_spv')
            ->whereDoesntHave('productionBatch')
            ->with(['outlet', 'items.ingredient']);
    }

    public static function table(Table $table): Table
    {
        return ProductionOrdersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductionOrders::route('/'),
        ];
    }
}
