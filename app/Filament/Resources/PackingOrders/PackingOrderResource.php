<?php

namespace App\Filament\Resources\PackingOrders;

use App\Filament\Resources\PackingOrders\Pages\ListPackingOrders;
use App\Filament\Resources\PackingOrders\Pages\ViewPackingOrder;
use App\Filament\Resources\PackingOrders\Schemas\PackingOrderInfolist;
use App\Filament\Resources\PackingOrders\Tables\PackingOrdersTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PackingOrder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Migrasi SCM ke Filament (2026-09-23) — SPV Packing. Tidak ada form Create
 * standar, cuma aksi header "Mulai Packing" (pilih batch produksi yang sudah
 * selesai) yang memanggil PackingOrderService::start() apa adanya; row
 * action "Catat Hasil Kemas"/"QC Lolos"/"QC Gagal" memanggil
 * PackingOrderService::pack()/qc() apa adanya. Menggantikan
 * `Scm/Dev/Packing.jsx` (Inertia).
 */
class PackingOrderResource extends Resource
{
    protected static ?string $model = PackingOrder::class;

    /** Pencarian di header: no. batch, no. PO, atau nama outlet. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['productionBatch.batch_no', 'productionBatch.purchaseOrder.po_no', 'productionBatch.purchaseOrder.outlet.name'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return $record->productionBatch?->batch_no ?? 'Paket #'.$record->id;
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return [
            'Outlet' => $record->productionBatch?->purchaseOrder?->outlet?->name ?? '—',
            'Status' => \App\Support\PackingStatus::label($record->status),
        ];
    }

    public static function getGlobalSearchEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('productionBatch.purchaseOrder.outlet');
    }


    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Packing & QC';

    protected static ?string $modelLabel = 'Packing Order';

    protected static ?string $pluralModelLabel = 'Packing Order';

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_packing']);
    }

    /** Jumlah paket yang menunggu tindakan (QC gagal, menunggu QC, menunggu dikemas). */
    public static function getNavigationBadge(): ?string
    {
        $count = PackingOrder::whereIn('status', \App\Support\PackingStatus::ACTIONABLE)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return PackingOrder::where('status', 'qc_gagal')->exists() ? 'danger' : 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return PackingOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PackingOrdersTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPackingOrders::route('/'),
            'view' => ViewPackingOrder::route('/{record}'),
        ];
    }
}
