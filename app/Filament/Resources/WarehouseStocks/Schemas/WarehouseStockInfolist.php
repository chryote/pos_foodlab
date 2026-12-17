<?php

namespace App\Filament\Resources\WarehouseStocks\Schemas;

use App\Filament\Resources\WarehouseStocks\Tables\WarehouseStocksTable;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class WarehouseStockInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('ingredient.name')->label('Bahan'),
                TextEntry::make('current_stock')
                    ->label('Stok Saat Ini')
                    ->formatStateUsing(fn ($state, $record) => WarehouseStocksTable::qty($state).' '.$record->ingredient->unit),
                TextEntry::make('min_stock_qty')
                    ->label('Stok Minimum')
                    ->formatStateUsing(fn ($state, $record) => (float) $state > 0 ? WarehouseStocksTable::qty($state).' '.$record->ingredient->unit : 'Belum diatur'),
                TextEntry::make('status')
                    ->label('Status')
                    ->state(fn ($record) => WarehouseStocksTable::statusOf($record))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => WarehouseStocksTable::STATUS_LABEL[$state])
                    ->color(fn (string $state) => match ($state) {
                        'kosong' => 'danger',
                        'menipis' => 'warning',
                        default => 'success',
                    }),
            ]);
    }
}
