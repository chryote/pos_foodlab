<?php

namespace App\Filament\Resources\Ingredients\Tables;

use App\Filament\Resources\Ingredients\Schemas\IngredientForm;
use App\Filament\Support\Idr;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class IngredientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('brand'))
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')->label('Kode')->searchable()->sortable(),
                TextColumn::make('name')->label('Nama')->searchable()->sortable()->wrap(),
                TextColumn::make('brand.name')->label('Brand')->badge()->color('info')->placeholder('—')->sortable(),
                TextColumn::make('category')->label('Kategori')->badge()->sortable(),
                TextColumn::make('cost_group')->label('Kelompok biaya')->badge()
                    ->formatStateUsing(fn (?string $state) => IngredientForm::COST_GROUPS[$state] ?? 'HPP')
                    ->color(fn (?string $state) => $state === 'biaya_operasional' ? 'warning' : 'info')
                    ->sortable(),
                TextColumn::make('purchase_uom')->label('Satuan beli')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('purchase_conversion')->label('Isi / satuan beli')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : rtrim(rtrim(number_format((float) $state, 4, ',', '.'), '0'), ','))
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('track_batch')->label('Batch')->boolean()->hidden(),
                IconColumn::make('track_expiry')->label('Kedaluwarsa')->boolean()->hidden(),
                TextColumn::make('shelf_life_days')->label('Masa simpan')->suffix(' hari')->placeholder('—')->hidden(),
                TextColumn::make('transfer_price')->label('Harga serah')
                    ->formatStateUsing(fn ($state) => Idr::format($state))->alignEnd(),
                TextColumn::make('cost_per_unit')->label('Biaya prod. (est.)')
                    ->formatStateUsing(fn ($state) => Idr::format($state))->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('outlet_purchasable')->label('Dibeli outlet')->boolean(),
                IconColumn::make('needs_confirmation')->label('Perlu konfirmasi')->boolean()
                    ->trueIcon('heroicon-o-exclamation-triangle')->falseIcon('')->trueColor('warning')->toggleable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                SelectFilter::make('brand_id')->label('Brand')
                    ->relationship('brand', 'name'),
                SelectFilter::make('category')->label('Kategori')
                    ->options(array_combine(IngredientForm::CATEGORIES, IngredientForm::CATEGORIES)),
                SelectFilter::make('cost_group')->label('Kelompok biaya')
                    ->options(IngredientForm::COST_GROUPS),
                TernaryFilter::make('is_active')->label('Aktif'),
                TernaryFilter::make('outlet_purchasable')->label('Boleh dibeli outlet'),
                TernaryFilter::make('needs_confirmation')->label('Perlu konfirmasi'),
            ])
            ->recordActions([EditAction::make()], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->paginated([25, 50, 100]);
    }
}
