<?php

namespace App\Filament\Resources\DeliveryInvoices\Schemas;

use App\Services\Dsh\PoTimelineService;
use App\Services\Pos\DeliveryInvoiceService;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class DeliveryInvoiceInfolist
{
    public static function statusLabel($record): string
    {
        return match ($record->status) {
            'disetujui' => $record->validation === 'otomatis' ? ($record->hasExcess() ? 'Sah otomatis (kelebihan dicatat)' : 'Sah otomatis (tanpa selisih)') : 'Divalidasi Pusat',
            'cek_ulang' => 'Menunggu cek ulang kasir',
            default => 'Menunggu validasi Pusat',
        };
    }

    public static function statusColor($record): string
    {
        return match ($record->status) {
            'disetujui' => 'success',
            'cek_ulang' => 'danger',
            default => 'warning',
        };
    }

    public static function configure(Schema $schema): Schema
    {
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');

        return $schema
            ->components([
                TextEntry::make('invoice_no')->label('No. Invoice'),
                TextEntry::make('outlet.name')->label('Outlet'),
                TextEntry::make('tanggal')->date('d M Y'),
                TextEntry::make('status')
                    ->badge()
                    ->state(fn ($record) => self::statusLabel($record))
                    ->color(fn ($record) => self::statusColor($record)),
                TextEntry::make('approvedBy.name')->label('Divalidasi Oleh')
                    ->state(fn ($record) => $record->validation === 'otomatis' ? ($record->hasExcess() ? 'Otomatis (kelebihan dicatat)' : 'Otomatis (tanpa selisih)') : $record->approvedBy?->name)
                    ->placeholder('—'),
                TextEntry::make('approved_at')->label('Divalidasi Pada')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('total')->label('Total nilai')
                    ->state(fn ($record) => $record->total())
                    ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state))
                    ->weight('bold'),
                TextEntry::make('shipment.packingOrder.productionBatch.purchaseOrder.po_no')->label('PO')->placeholder('Input manual (tanpa pengiriman)'),
                TextEntry::make('variance_note')->label('Catatan kasir')->placeholder('—')->columnSpanFull()
                    ->visible(fn ($record) => $record->variance_note !== null),
                TextEntry::make('recheck_note')->label('Permintaan cek ulang dari Pusat')->columnSpanFull()
                    ->color('danger')
                    ->visible(fn ($record) => $record->status === 'cek_ulang' || $record->recheck_note !== null),
                TextEntry::make('responsible')->label('Penanggung selisih')
                    ->formatStateUsing(fn ($state) => DeliveryInvoiceService::RESPONSIBLE[$state] ?? $state)
                    ->visible(fn ($record) => $record->responsible !== null),
                TextEntry::make('resolution_note')->label('Catatan penyelesaian')->visible(fn ($record) => $record->resolution_note !== null),
                TextEntry::make('claim.amount')->label('Tagihan selisih')
                    ->formatStateUsing(fn ($state, $record) => \App\Filament\Support\Idr::format($state).' — '.(\App\Models\ReceivingClaim::STATUS_LABELS[$record->claim->status] ?? $record->claim->status).($record->claim->status === 'ditagihkan' ? ' ke '.($record->claim->company?->name ?? '—') : ''))
                    ->color(fn ($record) => $record->claim?->status === 'ditagihkan' ? 'warning' : 'gray')
                    ->visible(fn ($record) => $record->claim !== null),
                TextEntry::make('kelebihan')->label('Kelebihan diterima (info)')
                    ->state(fn ($record) => $record->hasExcess() ? 'Nilai '.\App\Filament\Support\Idr::format($record->excessValue()).' — diterima & dicatat, stok sudah bertambah' : null)
                    ->visible(fn ($record) => $record->hasExcess()),
                ImageEntry::make('photo_paths')
                    ->label('Foto bukti selisih')
                    ->disk('public')
                    ->imageHeight(140)
                    ->columnSpanFull()
                    ->visible(fn ($record) => ! empty($record->photo_paths)),
                RepeatableEntry::make('items')
                    ->label('Barang')
                    ->schema([
                        TextEntry::make('ingredient.name')->label('Bahan'),
                        TextEntry::make('qty_kirim')->label('Dikirim')
                            ->formatStateUsing(fn ($state, $record) => $fmt($state).' '.$record->ingredient->unit),
                        TextEntry::make('qty_real')->label('Diterima')
                            ->formatStateUsing(fn ($state, $record) => $fmt($state).' '.$record->ingredient->unit),
                        TextEntry::make('selisih')->label('Selisih')
                            ->state(fn ($record) => $record->deliveryInvoice->shipment_id ? $record->variance() : null)
                            ->formatStateUsing(fn ($state, $record) => $state === null ? '—' : ($state == 0 ? 'Sesuai' : ($state > 0 ? '+' : '').$fmt($state).' '.$record->ingredient->unit))
                            ->color(fn ($state) => $state === null || $state == 0 ? 'gray' : ($state < 0 ? 'danger' : 'warning'))
                            ->weight('bold'),
                        TextEntry::make('variance_reason')->label('Alasan selisih')
                            ->formatStateUsing(fn ($state) => DeliveryInvoiceService::VARIANCE_REASONS[$state] ?? $state)
                            ->placeholder('—'),
                        TextEntry::make('qty_posted')->label('Sudah masuk stok')
                            ->formatStateUsing(fn ($state, $record) => $fmt($state).' '.$record->ingredient->unit),
                        TextEntry::make('unit_price')->label('Harga satuan')
                            ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state)),
                        TextEntry::make('subtotal')->label('Subtotal')
                            ->state(fn ($record) => $record->subtotal())
                            ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state)),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                \Filament\Infolists\Components\ViewEntry::make('bukti_packing')
                    ->label('')
                    ->view('filament.infolists.packing-evidence')
                    ->columnSpanFull(),
                PoTimelineService::entry(fn ($record) => $record->shipment?->packingOrder?->productionBatch?->purchaseOrder),
            ]);
    }
}
