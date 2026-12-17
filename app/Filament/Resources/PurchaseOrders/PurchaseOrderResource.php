<?php

namespace App\Filament\Resources\PurchaseOrders;

use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Resources\PurchaseOrders\Pages\ViewPurchaseOrder;
use App\Filament\Resources\PurchaseOrders\Schemas\PurchaseOrderInfolist;
use App\Filament\Resources\PurchaseOrders\Tables\PurchaseOrdersTable;
use App\Filament\Support\CompanyRoleAccess;
use App\Models\PurchaseOrder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Panel Filament KEDUA untuk SPV Regional (2026-09-23) — approve/reject PO
 * lintas-outlet di region-nya, sambil TETAP login overlay fisik di kasir
 * (Pos\PurchaseOrderController, tidak disentuh) untuk ambil kas seperti
 * biasa. Logic approve/reject direuse 100% dari `PurchaseOrderService`
 * (diekstrak dari controller Inertia lama) — Filament cuma lapisan UI
 * kedua, bukan pengganti.
 *
 * Baris disaring per REGION (outlet-outlet yang SPV ini punya baris aktif
 * `user_outlet_roles` role=spv_regional — lihat `User::regionOutletIds()`),
 * BUKAN per company_id — 1 SPV bisa mencakup beberapa outlet spesifik,
 * bukan seluruh PT Penjualan (sesuai Rancangan Custom ERP Bab 3).
 */
class PurchaseOrderResource extends Resource
{
    protected static ?string $model = PurchaseOrder::class;

    // Pencarian global di topbar (hasil hanya muncul untuk role yang boleh melihat resource ini).
    protected static ?string $recordTitleAttribute = 'po_no';

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return ['Outlet' => $record->outlet?->name ?? '—', 'Status' => str_replace('_', ' ', $record->status)];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $navigationLabel = 'Order Bahan';

    protected static ?string $modelLabel = 'Purchase Order';

    protected static ?string $pluralModelLabel = 'Order Bahan';

    public static function shouldRegisterNavigation(): bool
    {
        return CompanyRoleAccess::check(['spv_regional']);
    }

    /** Jumlah order yang menunggu persetujuan SPV Regional ini. */
    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->where('status', 'menunggu_approval_spv')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();

        if (! $user || ! CompanyRoleAccess::check(['spv_regional'])) {
            return parent::getEloquentQuery()->whereRaw('1 = 0');
        }

        return parent::getEloquentQuery()->whereIn('outlet_id', $user->regionOutletIds());
    }

    public static function infolist(Schema $schema): Schema
    {
        return PurchaseOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PurchaseOrdersTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPurchaseOrders::route('/'),
            'view' => ViewPurchaseOrder::route('/{record}'),
        ];
    }
}
