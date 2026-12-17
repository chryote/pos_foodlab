<?php

namespace App\Filament\Resources\ProductionBatches\Schemas;

use App\Filament\Resources\ProductionBatches\Tables\ProductionBatchesTable;
use App\Filament\Support\BatchStage;
use App\Services\Scm\PackingOrderService;
use App\Services\Scm\ProductionBatchService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProductionBatchInfolist
{
    private static function qty($v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Ringkasan')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('batch_no')->label('No. Batch'),
                        TextEntry::make('purchaseOrder.po_no')->label('PO'),
                        TextEntry::make('purchaseOrder.outlet.name')->label('Outlet'),
                        TextEntry::make('status')
                            ->badge()
                            ->formatStateUsing(fn (string $state) => ProductionBatchesTable::STATUS_LABELS[$state] ?? $state)
                            ->color(fn (string $state) => ProductionBatchesTable::STATUS_COLORS[$state] ?? 'gray'),
                        TextEntry::make('stage')
                            ->label('Posisi saat ini')
                            ->state(fn ($record) => BatchStage::of($record)[0])
                            ->badge()
                            ->color(fn ($record) => BatchStage::of($record)[1]),
                        TextEntry::make('producedBy.name')->label('Diproses Oleh'),
                        TextEntry::make('started_at')->label('Mulai')->dateTime('d M Y H:i'),
                        TextEntry::make('finished_at')->label('Selesai')->dateTime('d M Y H:i')->placeholder('—'),
                        TextEntry::make('duration')->label('Durasi')->state(fn ($record) => BatchStage::duration($record))->placeholder('—'),
                    ]),

                Section::make('Pembatalan / pemusnahan')
                    ->columns(3)
                    ->visible(fn ($record) => in_array($record->status, ['dibatalkan', 'dimusnahkan'], true))
                    ->schema([
                        TextEntry::make('cancel_reason')
                            ->label('Alasan')
                            ->formatStateUsing(fn ($state) => ProductionBatchService::CANCEL_REASONS[$state]
                                ?? (str_starts_with((string) $state, 'dilepas_') ? 'Dilepas: '.(ProductionBatchService::RELEASE_REASONS[substr($state, 8)] ?? substr($state, 8)) : ($state === 'qc_gagal' ? 'QC gagal' : $state))),
                        TextEntry::make('cancelledBy.name')->label('Oleh')->placeholder('—'),
                        TextEntry::make('cancelled_at')->label('Waktu')->dateTime('d M Y H:i')->placeholder('—'),
                        TextEntry::make('cancel_note')->label('Keterangan')
                            ->state(fn ($record) => $record->cancel_note ?: $record->packingOrder?->disposition_note)
                            ->placeholder('—')->columnSpanFull(),
                    ]),

                Section::make('Hasil produksi vs rencana')
                    ->visible(fn ($record) => $record->items->isNotEmpty())
                    ->schema([
                        RepeatableEntry::make('items')
                            ->label('')
                            ->schema([
                                TextEntry::make('ingredient.name')->label('Bahan'),
                                TextEntry::make('qty_rencana')->label('Rencana')
                                    ->formatStateUsing(fn ($state, $record) => $state === null ? '—' : self::qty($state).' '.$record->ingredient->unit),
                                TextEntry::make('qty_dihasilkan')->label('Dihasilkan')
                                    ->formatStateUsing(fn ($state, $record) => self::qty($state).' '.$record->ingredient->unit),
                                TextEntry::make('selisih')->label('Capaian')
                                    ->state(fn ($record) => (float) $record->qty_rencana > 0 ? round((float) $record->qty_dihasilkan / (float) $record->qty_rencana * 100).'%' : '—')
                                    ->color(fn ($record) => (float) $record->qty_rencana > 0 && (float) $record->qty_dihasilkan < (float) $record->qty_rencana * 0.95 ? 'danger' : null),
                                TextEntry::make('expiry_date')->label('Kedaluwarsa')->date('d M Y')->placeholder('—'),
                            ])
                            ->columns(5),
                    ]),

                Section::make('Packing & QC')
                    ->columns(3)
                    ->visible(fn ($record) => $record->packingOrder !== null)
                    ->schema([
                        TextEntry::make('packingOrder.status')->label('Status packing')->badge()
                            ->formatStateUsing(fn ($state) => \App\Filament\Resources\PackingOrders\Tables\PackingOrdersTable::STATUS_LABELS[$state] ?? $state),
                        TextEntry::make('packingOrder.repack_count')->label('Kemas ulang')->suffix('×'),
                        TextEntry::make('packingOrder.qc_fail_reason')->label('Alasan QC gagal')
                            ->formatStateUsing(fn ($state) => PackingOrderService::QC_FAIL_REASONS[$state] ?? $state)
                            ->placeholder('—'),
                        TextEntry::make('packingOrder.qc_note')->label('Catatan QC')->columnSpanFull()
                            ->visible(fn ($record) => filled($record->packingOrder?->qc_note) && $record->packingOrder->status !== 'handover_pengiriman'),
                        \Filament\Infolists\Components\ImageEntry::make('packingOrder.qc_fail_photo_paths')
                            ->label('Foto bukti QC gagal')
                            ->disk(\App\Support\QcPhotos::DISK)
                            ->visibility('private')
                            ->imageHeight(120)
                            ->columnSpanFull()
                            ->visible(fn ($record) => ! empty($record->packingOrder?->qc_fail_photo_paths)),
                    ]),
            ]);
    }
}
