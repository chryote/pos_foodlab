<?php

namespace App\Filament\Resources\WarehouseStocks;

use App\Filament\Resources\WarehouseStocks\Pages\ListWarehouseStocks;
use App\Filament\Resources\WarehouseStocks\Pages\ViewWarehouseStock;
use App\Filament\Resources\WarehouseStocks\RelationManagers\LotsRelationManager;
use App\Filament\Resources\WarehouseStocks\RelationManagers\MovementsRelationManager;
use App\Filament\Resources\WarehouseStocks\Schemas\WarehouseStockInfolist;
use App\Filament\Resources\WarehouseStocks\Tables\WarehouseStocksTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Company;
use App\Models\ProductionSetting;
use App\Models\WarehouseStock;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stok gudang PT Produksi untuk SPV Produksi: daftar stok vs minimum,
 * riwayat gerakan per bahan, dan koreksi stok (stock opname) dengan alasan
 * wajib. Stok berubah lewat Service (produksi/packing/koreksi) — tidak ada
 * edit langsung.
 */
class WarehouseStockResource extends Resource
{
    protected static ?string $model = WarehouseStock::class;

    protected static ?string $recordTitleAttribute = 'id';

    public static function getGloballySearchableAttributes(): array
    {
        return ['ingredient.name'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return 'Stok '.($record->ingredient?->name ?? '#'.$record->id);
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return ['Stok' => rtrim(rtrim(number_format((float) $record->current_stock, 4, ',', '.'), '0'), ',').' '.($record->ingredient?->unit ?? '')];
    }

    public static function getGlobalSearchEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return static::getEloquentQuery()->with('ingredient');
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?string $navigationLabel = 'Stok Gudang';

    protected static ?string $modelLabel = 'Stok Gudang';

    protected static ?string $pluralModelLabel = 'Stok Gudang';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Stok';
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

    /** Hanya gudang PT Produksi, plus stok minimum & gerakan terakhir sebagai subselect (tanpa join). */
    public static function getEloquentQuery(): Builder
    {
        $produksiId = Company::where('type', 'produksi')->value('id');

        return parent::getEloquentQuery()
            ->where('warehouse_stocks.company_id', $produksiId)
            ->addSelect('warehouse_stocks.*')
            ->addSelect([
                'min_stock_qty' => ProductionSetting::select('min_stock_qty')
                    ->whereColumn('production_settings.ingredient_id', 'warehouse_stocks.ingredient_id')
                    ->limit(1),
                'expired_qty' => \App\Models\WarehouseStockLot::selectRaw('coalesce(sum(qty_remaining), 0)')
                    ->whereColumn('warehouse_stock_lots.ingredient_id', 'warehouse_stocks.ingredient_id')
                    ->whereColumn('warehouse_stock_lots.company_id', 'warehouse_stocks.company_id')
                    ->where('qty_remaining', '>', 0)
                    ->whereNotNull('expiry_date')
                    ->where('expiry_date', '<', now()->toDateString()),
                'nearest_expiry' => \App\Models\WarehouseStockLot::selectRaw('min(expiry_date)')
                    ->whereColumn('warehouse_stock_lots.ingredient_id', 'warehouse_stocks.ingredient_id')
                    ->whereColumn('warehouse_stock_lots.company_id', 'warehouse_stocks.company_id')
                    ->where('qty_remaining', '>', 0),
                'last_movement_at' => \App\Models\WarehouseStockMovement::select('created_at')
                    ->whereColumn('warehouse_stock_movements.ingredient_id', 'warehouse_stocks.ingredient_id')
                    ->whereColumn('warehouse_stock_movements.company_id', 'warehouse_stocks.company_id')
                    ->orderByDesc('created_at')
                    ->limit(1),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WarehouseStockInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WarehouseStocksTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            LotsRelationManager::class,
            MovementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWarehouseStocks::route('/'),
            'view' => ViewWarehouseStock::route('/{record}'),
        ];
    }
}
