<?php

namespace App\Filament\Resources\Ingredients\Tables;

use App\Filament\Resources\Ingredients\Schemas\IngredientForm;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class IngredientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')->label('Kode')->searchable()->sortable(),
                TextColumn::make('name')->label('Nama')->searchable()->sortable()->wrap(),
                TextColumn::make('category')->label('Kategori')->badge()->sortable(),
                TextColumn::make('unit')->label('Satuan stok'),
                TextColumn::make('purchase_uom')->label('Satuan beli')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('purchase_conversion')->label('Isi / satuan beli')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : rtrim(rtrim(number_format((float) $state, 4, ',', '.'), '0'), ','))
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('track_batch')->label('Batch')->boolean(),
                IconColumn::make('track_expiry')->label('Kedaluwarsa')->boolean(),
                TextColumn::make('shelf_life_days')->label('Masa simpan')->suffix(' hari')->placeholder('—')->toggleable(),
                TextColumn::make('transfer_price')->label('Harga serah')
                    ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state))->alignEnd(),
                TextColumn::make('cost_per_unit')->label('Biaya prod. (est.)')
                    ->formatStateUsing(fn ($state) => \App\Filament\Support\Idr::format($state))->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('outlet_purchasable')->label('Dibeli outlet')->boolean(),
                IconColumn::make('needs_confirmation')->label('Perlu konfirmasi')->boolean()
                    ->trueIcon('heroicon-o-exclamation-triangle')->falseIcon('')->trueColor('warning')->toggleable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                SelectFilter::make('category')->label('Kategori')
                    ->options(array_combine(IngredientForm::CATEGORIES, IngredientForm::CATEGORIES)),
                TernaryFilter::make('is_active')->label('Aktif'),
                TernaryFilter::make('outlet_purchasable')->label('Boleh dibeli outlet'),
                TernaryFilter::make('needs_confirmation')->label('Perlu konfirmasi'),
                TernaryFilter::make('track_expiry')->label('Catat kedaluwarsa'),
            ])
            ->recordActions([EditAction::make()], position: \Filament\Tables\Enums\RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->paginated([25, 50, 100]);
    }
}
