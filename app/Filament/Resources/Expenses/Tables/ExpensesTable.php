<?php

namespace App\Filament\Resources\Expenses\Tables;

use App\Filament\Support\Idr;
use App\Models\ExpenseCategory;
use App\Models\Outlet;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ExpensesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['outlet', 'creator', 'items.ingredient:id,name,unit', 'outletNeeds.outletNeed:id,name,unit'])
                ->orderByRaw('review_flag is null')->orderByDesc('created_at'))   // yang perlu ditinjau di atas, lalu terbaru
            ->persistFiltersInSession(false)
            ->columns([
                TextColumn::make('created_at')->label('Waktu')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('outlet.name')->label('Outlet'),
                TextColumn::make('creator.name')->label('Kasir')->placeholder('—'),
                TextColumn::make('category')->label('Jenis')->badge()
                    ->formatStateUsing(fn ($state) => ExpenseCategory::labelMap()[$state] ?? $state)
                    ->color(fn ($state) => $state === 'belanja_bahan' ? 'primary' : 'gray'),
                TextColumn::make('nominal')->label('Nominal')->formatStateUsing(fn ($state) => Idr::format($state))->sortable(),
                TextColumn::make('bahan')->label('Item / Bahan')
                    ->state(function ($record): ?string {
                        $lines = $record->items->map(fn ($i) => $i->ingredient->name.' '.rtrim(rtrim(number_format((float) $i->qty, 2, ',', '.'), '0'), ',').' '.$i->ingredient->unit);

                        if ($lines->isEmpty()) {
                            $lines = $record->outletNeeds->map(fn ($n) => $n->outletNeed->name.' '.rtrim(rtrim(number_format((float) $n->qty, 2, ',', '.'), '0'), ',').' '.$n->outletNeed->unit);
                        }

                        return $lines->implode(', ') ?: null;
                    })
                    ->placeholder('—')->wrap()->limit(60),
                TextColumn::make('review_flag')->label('Tinjau')->badge()->color('warning')
                    ->formatStateUsing(fn ($state) => $state ? 'Perlu ditinjau' : null)
                    ->tooltip(fn ($record) => $record->review_flag),
            ])
            ->filters([
                Filter::make('perlu_ditinjau')->label('Perlu ditinjau')->toggle()->query(fn ($query) => $query->whereNotNull('review_flag')),
                SelectFilter::make('outlet_id')->label('Outlet')->options(fn () => Outlet::orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('category')->label('Jenis')->options(fn (): array => ExpenseCategory::labelMap()),
                Filter::make('tanggal')->label('Tanggal')
                    ->schema([DatePicker::make('from')->label('Dari')->native(false), DatePicker::make('until')->label('Sampai')->native(false)])
                    ->query(fn ($query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()->label('Buka')], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedReceiptPercent)
            ->emptyStateHeading('Belum ada pengeluaran')
            ->emptyStateDescription('Pengeluaran dari laci kasir (termasuk belanja bahan) muncul di sini beserta foto nota dan foto barang.');
    }
}
