<?php

namespace App\Filament\Resources\ReturnRequests\Schemas;

use App\Filament\Resources\ReturnRequests\Tables\ReturnRequestsTable;
use App\Services\Scm\ReturnRequestService;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReturnRequestInfolist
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
                        TextEntry::make('outlet.name')->label('Outlet'),
                        TextEntry::make('type')->label('Tipe')
                            ->formatStateUsing(fn (string $state) => $state === 'barang_rusak' ? 'Barang Rusak' : 'Kelebihan Stok'),
                        TextEntry::make('status')
                            ->badge()
                            ->formatStateUsing(fn (string $state) => ReturnRequestsTable::STATUS_LABELS[$state] ?? $state)
                            ->color(fn (string $state) => ReturnRequestsTable::STATUS_COLORS[$state] ?? 'gray'),
                        TextEntry::make('deliveryInvoice.invoice_no')->label('No. Invoice')->placeholder('—'),
                        TextEntry::make('requestedBy.name')->label('Diajukan Oleh'),
                        TextEntry::make('created_at')->label('Diajukan')->dateTime('d M Y H:i'),
                        TextEntry::make('approvedBy.name')->label('Disetujui/Ditolak Oleh (Regional)')->placeholder('—'),
                        TextEntry::make('outlet_stock_out_at')->label('Stok outlet dikurangi')->dateTime('d M Y H:i')->placeholder('Belum'),
                        TextEntry::make('note')->label('Catatan outlet')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('decision_note')->label('Alasan penolakan SPV Regional')->color('danger')->columnSpanFull()
                            ->visible(fn ($record) => filled($record->decision_note)),
                    ]),

                Section::make('Bahan yang diretur')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->label('')
                            ->schema([
                                TextEntry::make('ingredient.name')->label('Bahan'),
                                TextEntry::make('qty')->label('Diretur')
                                    ->formatStateUsing(fn ($state, $record) => self::qty($state).' '.$record->ingredient->unit),
                                TextEntry::make('reason')->label('Alasan')
                                    ->formatStateUsing(fn ($state) => ReturnRequestService::RUSAK_REASONS[$state] ?? '—'),
                                TextEntry::make('qty_diterima')->label('Diakui / layak')
                                    ->formatStateUsing(fn ($state, $record) => $state === null ? '—' : self::qty($state).' '.$record->ingredient->unit),
                                TextEntry::make('expiry_date')->label('Kedaluwarsa lot')->date('d M Y')->placeholder('—'),
                            ])
                            ->columns(5),
                    ]),

                Section::make('Foto bukti')
                    ->visible(fn ($record) => ! empty($record->photo_paths))
                    ->schema([
                        ImageEntry::make('photo_paths')->label('')->disk('public')->imageHeight(140),
                    ]),

                Section::make('Keputusan PT Produksi')
                    ->columns(3)
                    ->visible(fn ($record) => $record->disposition !== null)
                    ->schema([
                        TextEntry::make('disposition')->label('Keputusan')->badge()
                            ->formatStateUsing(fn ($state) => ReturnRequestService::DISPOSITIONS[$state] ?? $state),
                        TextEntry::make('dispositionBy.name')->label('Oleh')->placeholder('—'),
                        TextEntry::make('disposition_at')->label('Waktu')->dateTime('d M Y H:i')->placeholder('—'),
                        TextEntry::make('replacementPo.po_no')->label('PO pengganti')->placeholder('—'),
                        TextEntry::make('disposition_note')->label('Catatan')->placeholder('—')->columnSpan(2),
                    ]),
            ]);
    }
}
