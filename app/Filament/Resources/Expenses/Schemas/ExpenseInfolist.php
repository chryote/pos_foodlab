<?php

namespace App\Filament\Resources\Expenses\Schemas;

use App\Filament\Support\Idr;
use App\Models\ExpenseCategory;
use App\Services\DocumentService;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class ExpenseInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('created_at')->label('Waktu')->dateTime('d M Y H:i'),
            TextEntry::make('outlet.name')->label('Outlet'),
            TextEntry::make('creator.name')->label('Kasir')->placeholder('—'),
            TextEntry::make('category')->label('Jenis')->badge()->formatStateUsing(fn ($state) => ExpenseCategory::labelMap()[$state] ?? $state),
            TextEntry::make('nominal')->label('Nominal')->formatStateUsing(fn ($state) => Idr::format($state))->weight('bold'),
            TextEntry::make('note')->label('Keterangan')->placeholder('—'),
            TextEntry::make('review_flag')->label('Perlu ditinjau')->color('warning')->columnSpanFull()->visible(fn ($record) => filled($record->review_flag)),
            RepeatableEntry::make('items')->label('Bahan dibeli (stok outlet bertambah)')->columnSpanFull()
                ->visible(fn ($record) => $record->items->isNotEmpty())
                ->schema([
                    TextEntry::make('ingredient.name')->label('Bahan'),
                    TextEntry::make('qty')->label('Jumlah')->formatStateUsing(fn ($state, $record) => rtrim(rtrim(number_format((float) $state, 2, ',', '.'), '0'), ',').' '.$record->ingredient->unit),
                    TextEntry::make('expiry_date')->label('Kedaluwarsa')->date('d M Y')->placeholder('—'),
                ])->columns(3),
            RepeatableEntry::make('outletNeeds')->label('Kebutuhan outlet (non-stok)')->columnSpanFull()
                ->visible(fn ($record) => $record->outletNeeds->isNotEmpty())
                ->schema([
                    TextEntry::make('outletNeed.name')->label('Kebutuhan'),
                    TextEntry::make('qty')->label('Jumlah')->formatStateUsing(fn ($state, $record) => rtrim(rtrim(number_format((float) $state, 2, ',', '.'), '0'), ',').' '.$record->outletNeed->unit),
                ])->columns(2),
            ImageEntry::make('photo_path')->label('Foto nota')->getStateUsing(fn ($record) => app(DocumentService::class)->url($record->photo_path))->imageHeight(220)->visible(fn ($record) => (bool) $record->photo_path),
            ImageEntry::make('goods_photo_path')->label('Foto barang')->getStateUsing(fn ($record) => app(DocumentService::class)->url($record->goods_photo_path))->imageHeight(220)->visible(fn ($record) => (bool) $record->goods_photo_path),
        ])->columns(2);
    }
}
