<?php

namespace App\Filament\Resources\WarehouseStocks\RelationManagers;

use App\Filament\Resources\WarehouseStocks\Tables\WarehouseStocksTable;
use App\Models\PackingOrder;
use App\Models\ProductionBatch;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Riwayat gerakan stok satu bahan: dari produksi, ke packing, dan koreksi manual. */
class MovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'movements';

    protected static ?string $title = 'Riwayat Gerakan Stok';

    private const TYPE_LABEL = [
        'produksi_masuk' => 'Masuk dari produksi',
        'keluar_ke_packing' => 'Keluar ke packing',
        'penyesuaian' => 'Koreksi stok',
        'retur_masuk' => 'Retur masuk gudang',
        'buang' => 'Dibuang',
    ];

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(fn ($query) => $query->with('createdBy'))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
                TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::TYPE_LABEL[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'produksi_masuk' => 'success',
                        'keluar_ke_packing' => 'info',
                        'retur_masuk' => 'success',
                        'buang' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('qty')
                    ->label('Jumlah')
                    ->formatStateUsing(fn ($state) => ((float) $state > 0 ? '+' : '').WarehouseStocksTable::qty($state))
                    ->color(fn ($state) => (float) $state < 0 ? 'danger' : 'success')
                    ->weight('semibold'),
                TextColumn::make('referensi')
                    ->label('Referensi')
                    ->state(fn ($record) => match ($record->type) {
                        'produksi_masuk' => 'Batch '.(ProductionBatch::find($record->ref_id)?->batch_no ?? '#'.$record->ref_id),
                        'keluar_ke_packing' => 'Packing batch '.(PackingOrder::with('productionBatch')->find($record->ref_id)?->productionBatch?->batch_no ?? '#'.$record->ref_id),
                        default => $record->note ?? '—',
                    })
                    ->wrap(),
                TextColumn::make('createdBy.name')
                    ->label('Oleh')
                    ->placeholder('Otomatis'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('type')->label('Jenis')->options(self::TYPE_LABEL),
            ])
            ->recordActions([
                \App\Filament\Support\DocumentActions::print('printDiscard', 'lot_discard', 'Cetak BA')->color('gray')->visible(fn ($record) => $record->type === 'buang'),
                \App\Filament\Support\DocumentActions::download('downloadDiscard', 'lot_discard', 'Unduh BA')->color('gray')->visible(fn ($record) => $record->type === 'buang'),
            ])
            ->toolbarActions([]);
    }
}
