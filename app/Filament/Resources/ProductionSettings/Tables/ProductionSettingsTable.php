<?php

namespace App\Filament\Resources\ProductionSettings\Tables;

use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;

class ProductionSettingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('ingredient'))
            ->columns([
                TextColumn::make('ingredient.name')
                    ->label('Bahan')
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy(
                        \App\Models\Ingredient::select('name')->whereColumn('ingredients.id', 'production_settings.ingredient_id'),
                        $direction
                    )),
                TextColumn::make('ingredient.unit')
                    ->label('Satuan'),
                TextInputColumn::make('target_daily_qty')
                    ->label('Target produksi / hari')
                    ->type('number')
                    ->rules(['required', 'numeric', 'min:0'])
                    ->afterStateUpdated(function ($state, $old, $record) {
                        \App\Services\ActivityLogger::log('settings.production_updated', "Mengubah target produksi {$record->ingredient->name}: {$old} → {$state} {$record->ingredient->unit}/hari", $record, ['sebelum' => $old, 'sesudah' => $state]);
                        Notification::make()->title('Target tersimpan.')->success()->send();
                    }),
                TextInputColumn::make('min_stock_qty')
                    ->label('Stok minimum gudang')
                    ->type('number')
                    ->rules(['required', 'numeric', 'min:0'])
                    ->afterStateUpdated(function ($state, $old, $record) {
                        \App\Services\ActivityLogger::log('settings.production_updated', "Mengubah stok minimum gudang {$record->ingredient->name}: {$old} → {$state} {$record->ingredient->unit}", $record, ['sebelum' => $old, 'sesudah' => $state]);
                        Notification::make()->title('Stok minimum tersimpan.')->success()->send();
                    }),
            ])
            ->paginated(false)
            ->emptyStateIcon(Heroicon::OutlinedFlag)
            ->emptyStateHeading('Belum ada bahan')
            ->emptyStateDescription('Bahan baku muncul di sini otomatis.');
    }
}
