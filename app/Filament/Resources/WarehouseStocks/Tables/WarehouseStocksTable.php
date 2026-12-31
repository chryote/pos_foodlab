<?php

namespace App\Filament\Resources\WarehouseStocks\Tables;

use App\Filament\Resources\WarehouseStocks\Actions\AdjustStockAction;
use App\Filament\Support\Idr;
use App\Models\Ingredient;
use App\Services\Dsh\ScmInsightsService;
use App\Services\Scm\WarehouseLotService;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WarehouseStocksTable
{
    public const STATUS_LABEL = ['kosong' => 'Kosong', 'menipis' => 'Menipis', 'aman' => 'Aman'];

    public static function qty(float|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, ',', '.'), '0'), ',');
    }

    public static function statusOf($record): string
    {
        return ScmInsightsService::stockStatus($record->usableStock(), (float) ($record->min_stock_qty ?? 0));
    }

    public static function configure(Table $table): Table
    {
        $minSub = '(select min_stock_qty from production_settings ps where ps.ingredient_id = warehouse_stocks.ingredient_id limit 1)';
        // Stok layak kemas = total − lot kedaluwarsa.
        $usable = '(warehouse_stocks.current_stock - coalesce((select sum(l.qty_remaining) from warehouse_stock_lots l where l.ingredient_id = warehouse_stocks.ingredient_id and l.company_id = warehouse_stocks.company_id and l.qty_remaining > 0 and l.expiry_date is not null and l.expiry_date < curdate()), 0))';

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('ingredient'))
            ->columns([
                TextColumn::make('ingredient.name')
                    ->label('Bahan')
                    ->searchable()
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy(
                        Ingredient::select('name')->whereColumn('ingredients.id', 'warehouse_stocks.ingredient_id'),
                        $direction
                    )),
                TextColumn::make('current_stock')
                    ->label('Stok Saat Ini')
                    ->formatStateUsing(fn ($state, $record) => self::qty($state).' '.$record->ingredient->unit)
                    ->description(function ($record) {
                        $parts = [];
                        $reserved = app(WarehouseLotService::class)->reservedQty($record->ingredient_id);
                        if ($reserved > 0) {
                            $parts[] = self::qty($reserved).' '.$record->ingredient->unit.' dicadangkan untuk PO yang belum dikemas';
                        }

                        return $parts ? implode(' · ', $parts) : null;
                    })
                    ->sortable(),
                TextColumn::make('nilai')
                    ->label('Nilai (est.)')
                    ->state(fn ($record) => (float) $record->current_stock * (float) $record->ingredient->cost_per_unit)
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('min_stock_qty')
                    ->label('Stok Minimum')
                    ->formatStateUsing(fn ($state, $record) => (float) $state > 0 ? self::qty($state).' '.$record->ingredient->unit : '—'),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn ($record) => self::statusOf($record))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUS_LABEL[$state])
                    ->color(fn (string $state) => match ($state) {
                        'kosong' => 'danger',
                        'menipis' => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('last_movement_at')
                    ->label('Gerakan Terakhir')
                    ->formatStateUsing(fn ($state) => $state ? Carbon::parse($state)->format('d M Y H:i') : '—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('current_stock', 'asc')
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(self::STATUS_LABEL)
                    ->query(function ($query, array $data) use ($minSub, $usable) {
                        return match ($data['value'] ?? null) {
                            'kosong' => $query->whereRaw("$usable <= 0"),
                            'menipis' => $query->whereRaw("$usable > 0")
                                ->whereRaw("$usable < coalesce($minSub, 0)"),
                            'aman' => $query->whereRaw("$usable > 0")
                                ->whereRaw("$usable >= coalesce($minSub, 0)"),
                            default => $query,
                        };
                    }),
            ])
            ->recordActions([
                ViewAction::make()->label('Lot & Riwayat'),
                AdjustStockAction::make(),
            ])
            ->paginated(false)
            ->emptyStateIcon(Heroicon::OutlinedCube)
            ->emptyStateHeading('Belum ada stok gudang')
            ->emptyStateDescription('Stok muncul setelah batch produksi pertama selesai.');
    }
}
