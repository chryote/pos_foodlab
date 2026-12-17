<?php

namespace App\Filament\Resources\Shipments;

use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Filament\Resources\Shipments\Pages\ViewShipment;
use App\Filament\Resources\Shipments\Schemas\ShipmentInfolist;
use App\Filament\Resources\Shipments\Tables\ShipmentsTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\Shipment;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Migrasi SCM ke Filament (2026-09-23) — SPV Pengiriman. Tidak ada form
 * Create standar, cuma aksi header "Mulai Pengiriman" (pilih packing order
 * yang sudah lolos QC) yang memanggil ShipmentService::dispatch() apa
 * adanya; row action "Tandai Terkirim" memanggil
 * ShipmentService::markDelivered() apa adanya. Menggantikan
 * `Scm/Dev/Shipment.jsx` (Inertia).
 */
class ShipmentResource extends Resource
{
    protected static ?string $model = Shipment::class;

    /** Pencarian di header: no. batch, no. PO, nama outlet, atau ekspedisi. */
    public static function getGloballySearchableAttributes(): array
    {
        return ['packingOrder.productionBatch.batch_no', 'packingOrder.productionBatch.purchaseOrder.po_no', 'outlet.name', 'vendor_logistik'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return $record->packingOrder?->productionBatch?->batch_no ?? 'Pengiriman #'.$record->id;
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return [
            'Outlet' => $record->outlet?->name ?? '—',
            'Status' => ['dalam_perjalanan' => 'Dalam perjalanan', 'terkirim' => 'Tiba di outlet'][$record->status] ?? $record->status,
        ];
    }

    public static function getGlobalSearchEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['outlet', 'packingOrder.productionBatch.purchaseOrder']);
    }


    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $navigationLabel = 'Pengiriman';

    protected static ?string $modelLabel = 'Pengiriman';

    protected static ?string $pluralModelLabel = 'Pengiriman';

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_pengiriman']);
    }

    /** Jumlah pekerjaan SPV Pengiriman: paket siap diambil + pengiriman yang masih di jalan. */
    public static function getNavigationBadge(): ?string
    {
        $count = \App\Models\PackingOrder::where('status', 'qc_lolos')->whereDoesntHave('shipment')->count()
            + Shipment::where('status', 'dalam_perjalanan')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return Shipment::where('status', 'dalam_perjalanan')->where('shipped_at', '<=', now()->subHours((int) config('shipping.transit_sla_hours')))->exists() ? 'danger' : 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return ShipmentInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ShipmentsTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShipments::route('/'),
            'view' => ViewShipment::route('/{record}'),
        ];
    }
}
