<?php

namespace App\Filament\Resources\Shipments\Schemas;

use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class ShipmentInfolist
{
    protected const STATUS_LABELS = [
        'dalam_perjalanan' => 'Dalam Perjalanan',
        'terkirim' => 'Tiba di Outlet',
    ];

    protected const STATUS_COLORS = [
        'dalam_perjalanan' => 'warning',
        'terkirim' => 'success',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('packingOrder.productionBatch.batch_no')->label('No. Batch'),
                TextEntry::make('packingOrder.productionBatch.purchaseOrder.po_no')->label('PO'),
                TextEntry::make('outlet.name')->label('Outlet Tujuan'),
                TextEntry::make('vendor_logistik')->label('Ekspedisi')->placeholder('—'),
                TextEntry::make('tracking_no')->label('No. resi / kendaraan')->placeholder('—'),
                TextEntry::make('boxes_picked')->label('Jumlah kardus')->placeholder('—'),
                TextEntry::make('shippedBy.name')->label('Dikirim Oleh'),
                TextEntry::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => self::STATUS_COLORS[$state] ?? 'gray'),
                TextEntry::make('shipped_at')->label('Dikirim')->dateTime('d M Y H:i'),
                TextEntry::make('delivered_at')->label('Sampai')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('delivered_source')->label('Tiba dikonfirmasi oleh')
                    ->state(fn ($record) => $record->status === 'terkirim' ? ($record->delivered_source === 'outlet' ? 'Kasir outlet (saat menerima barang)' : ($record->deliveredBy?->name ?? 'SPV Pengiriman')) : null)
                    ->placeholder('—'),
                TextEntry::make('deliveryInvoice.invoice_no')->label('No. Invoice Konfirmasi')->placeholder('Belum ada'),
                TextEntry::make('packingOrder.box_count')->label('Jumlah kardus')->placeholder('—')
                    ->visible(fn ($record) => $record->packingOrder?->box_count !== null),
                TextEntry::make('packingOrder.handover_note')
                    ->label('Catatan serah terima dari Packing')
                    ->columnSpanFull()
                    ->color('warning')
                    ->visible(fn ($record) => $record->packingOrder?->handover_note !== null),
                ImageEntry::make('packingOrder.qc_photo_paths')
                    ->label('Foto paket saat QC (kondisi saat diserahkan)')
                    ->disk(\App\Support\QcPhotos::DISK)
                    ->visibility('private')
                    ->imageHeight(120)
                    ->columnSpanFull()
                    ->visible(fn ($record) => ! empty($record->packingOrder?->qc_photo_paths)),
                RepeatableEntry::make('isi_paket')
                    ->label('Isi paket & kedaluwarsa')
                    ->columnSpanFull()
                    ->state(fn ($record) => $record->packingOrder->items->load('ingredient', 'lots')->map(fn ($i) => [
                        'bahan' => $i->ingredient->name,
                        'qty' => rtrim(rtrim(number_format((float) $i->qty_dikemas, 4, ',', '.'), '0'), ',').' '.$i->ingredient->unit,
                        'expiry' => $i->earliestExpiry()?->format('d M Y') ?? '—',
                    ])->all())
                    ->schema([
                        TextEntry::make('bahan')->label('Bahan'),
                        TextEntry::make('qty')->label('Qty'),
                        TextEntry::make('expiry')->label('Kedaluwarsa terdekat'),
                    ])
                    ->columns(3),
                \Filament\Infolists\Components\ViewEntry::make('kendala_view')
                    ->label('')
                    ->view('filament.infolists.shipment-incidents')
                    ->columnSpanFull(),
                \App\Services\Dsh\PoTimelineService::entry(fn ($record) => $record->packingOrder->productionBatch->purchaseOrder),
            ]);
    }
}
