<?php

namespace App\Filament\Resources\DeliveryInvoices;

use App\Filament\Resources\DeliveryInvoices\Pages\ListDeliveryInvoices;
use App\Filament\Resources\DeliveryInvoices\Pages\ViewDeliveryInvoice;
use App\Filament\Resources\DeliveryInvoices\Schemas\DeliveryInvoiceInfolist;
use App\Filament\Resources\DeliveryInvoices\Tables\DeliveryInvoicesTable;
use App\Filament\Support\AdminPusatAccess;
use App\Models\DeliveryInvoice;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Invoice dibuat kasir lewat POS Dashboard (DeliveryInvoiceController::store,
 * tetap Inertia — bagian kasir tidak dimigrasi). Filament di sini murni
 * tugas Admin Pusat: approve. Tidak ada Create/Edit.
 */
class DeliveryInvoiceResource extends Resource
{
    protected static ?string $model = DeliveryInvoice::class;

    protected static ?string $recordTitleAttribute = 'invoice_no';

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return ['Outlet' => $record->outlet?->name ?? '—', 'Status' => str_replace('_', ' ', $record->status)];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Invoice Pengiriman';

    protected static ?string $modelLabel = 'Invoice Pengiriman';

    protected static ?string $pluralModelLabel = 'Invoice Pengiriman';

    protected static string|\UnitEnum|null $navigationGroup = 'Kas & Keuangan';

    public static function shouldRegisterNavigation(): bool
    {
        return AdminPusatAccess::check();
    }

    public static function infolist(Schema $schema): Schema
    {
        return DeliveryInvoiceInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DeliveryInvoicesTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveryInvoices::route('/'),
            'view' => ViewDeliveryInvoice::route('/{record}'),
        ];
    }
}
