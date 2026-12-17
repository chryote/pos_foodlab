<?php

namespace App\Filament\Resources\PurchaseOrders\Schemas;

use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class PurchaseOrderInfolist
{
    protected const STATUS_LABELS = \App\Support\PoStatus::LABELS;

    private static function qty($v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('po_no')->label('No. PO'),
                TextEntry::make('outlet.name')->label('Outlet'),
                TextEntry::make('source')
                    ->label('Sumber')
                    ->formatStateUsing(fn (string $state) => ['auto' => 'Otomatis (stok menipis)', 'retur' => 'Penggantian retur', 'susulan' => 'Susulan (kekurangan produksi)'][$state] ?? 'Manual'),
                TextEntry::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state) => \App\Support\PoStatus::COLORS[$state] ?? 'gray'),
                TextEntry::make('approvedBy.name')->label('Diproses Oleh')->placeholder('—'),
                TextEntry::make('approved_at')->label('Diproses Pada')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('nilai')->label('Nilai (est.)')
                    ->state(fn ($record) => $record->estimatedValue())
                    ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state))
                    ->weight('bold'),
                TextEntry::make('decision_note')->label('Catatan / alasan SPV')->columnSpanFull()
                    ->visible(fn ($record) => filled($record->decision_note)),
                \Filament\Infolists\Components\ViewEntry::make('konteks')
                    ->label('Konteks stok outlet saat diajukan')
                    ->view('filament.infolists.po-context')
                    ->columnSpanFull()
                    ->visible(fn ($record) => $record->status === 'menunggu_approval_spv'),
                RepeatableEntry::make('items')
                    ->label('Item')
                    ->schema([
                        TextEntry::make('ingredient.name')->label('Bahan'),
                        TextEntry::make('qty_diminta')->label('Qty Diminta')
                            ->formatStateUsing(fn ($state, $record) => self::qty($state).' '.$record->ingredient->unit),
                        TextEntry::make('qty_disetujui')->label('Qty Disetujui')->placeholder('—')
                            ->formatStateUsing(fn ($state, $record) => self::qty($state).' '.$record->ingredient->unit),
                        TextEntry::make('unit_price')->label('Harga satuan')
                            ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state)),
                    ])
                    ->columns(4),
                \App\Services\Dsh\PoTimelineService::entry(fn ($record) => $record),
            ]);
    }
}
