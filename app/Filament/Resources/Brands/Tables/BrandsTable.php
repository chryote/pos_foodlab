<?php

namespace App\Filament\Resources\Brands\Tables;

use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class BrandsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama Brand')->searchable()->sortable()->weight('bold'),
                TextColumn::make('outlets_count')->label('Outlet')->alignCenter(),
                TextColumn::make('products_count')->label('Menu & Resep')->alignCenter(),
                TextColumn::make('ingredients_count')->label('Item')->alignCenter(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif')
                    ->default(true),
            ])
            ->emptyStateIcon(Heroicon::OutlinedTag)
            ->emptyStateHeading('Belum ada brand')
            ->emptyStateDescription('Data brand disinkronkan secara otomatis (read-only) dari master brand CMO di sistem ERP.');
    }
}
