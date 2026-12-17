<?php

namespace App\Filament\Resources\ReceivingClaims;

use App\Filament\Resources\ReceivingClaims\Pages\ListReceivingClaims;
use App\Filament\Resources\ReceivingClaims\Tables\ReceivingClaimsTable;
use App\Filament\Support\AdminPusatAccess;
use App\Models\ReceivingClaim;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Tagihan selisih penerimaan: nilai kekurangan barang yang DITAGIHKAN ke PT penanggung (Packing / Pengiriman)
 * setelah Admin Pusat memvalidasi invoice. Admin Pusat menandai tagihan diselesaikan. Tanpa Create/Edit —
 * tagihan lahir dari validasi invoice (`DeliveryInvoiceService::approve`).
 */
class ReceivingClaimResource extends Resource
{
    protected static ?string $model = ReceivingClaim::class;

    /** Pencarian di header: no. invoice atau nama outlet; hasil membuka invoice terkait (tagihan hanya punya daftar). */
    public static function getGloballySearchableAttributes(): array
    {
        return ['deliveryInvoice.invoice_no', 'deliveryInvoice.outlet.name'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return 'Tagihan '.($record->deliveryInvoice?->invoice_no ?? '#'.$record->id);
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return [
            'Nilai' => \App\Filament\Support\Idr::format($record->amount),
            'Status' => ReceivingClaim::STATUS_LABELS[$record->status] ?? $record->status,
        ];
    }

    public static function getGlobalSearchResultUrl(\Illuminate\Database\Eloquent\Model $record): ?string
    {
        return \App\Filament\Resources\DeliveryInvoices\DeliveryInvoiceResource::getUrl('view', ['record' => $record->delivery_invoice_id]);
    }

    public static function getGlobalSearchEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('deliveryInvoice');
    }


    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $navigationLabel = 'Tagihan Selisih';

    protected static ?string $modelLabel = 'Tagihan Selisih';

    protected static ?string $pluralModelLabel = 'Tagihan Selisih';

    protected static ?string $slug = 'tagihan-selisih';

    public static function getNavigationGroup(): ?string
    {
        return AdminPusatAccess::check() ? 'Kas & Keuangan' : null;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return AdminPusatAccess::check() || \App\Filament\Support\CompanyRoleAccess::check(array_keys(\App\Policies\ReceivingClaimPolicy::PT_ROLES));
    }

    /** Pencarian header hanya untuk Admin Pusat (hasilnya membuka invoice, yang khusus Admin Pusat). */
    public static function canGloballySearch(): bool
    {
        return AdminPusatAccess::check() && parent::canGloballySearch();
    }

    /** Admin Pusat melihat semua; SPV Packing / Pengiriman hanya tagihan yang dibebankan ke PT-nya. */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery();
        $user = \Illuminate\Support\Facades\Auth::user();

        if (! $user || AdminPusatAccess::check()) {
            return $query;
        }

        return $query->whereIn('responsible', \App\Policies\ReceivingClaimPolicy::ptResponsibles($user) ?: ['-']);
    }

    public static function getNavigationBadge(): ?string
    {
        $open = static::getEloquentQuery()->where('status', 'ditagihkan')->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return ReceivingClaimsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReceivingClaims::route('/'),
        ];
    }
}
