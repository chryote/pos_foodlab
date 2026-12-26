<?php

namespace App\Filament\Resources\OutletOfflineIncidents\Tables;

use App\Models\Outlet;
use App\Models\OutletOfflineIncident;
use App\Services\Pos\OutletConnectivityService;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OutletOfflineIncidentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),
                TextColumn::make('outlet.name')
                    ->label('Outlet')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Kasir')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('event_type')
                    ->label('Kejadian')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => OutletOfflineIncident::EVENT_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'sync_failed', 'offline_detected' => 'danger',
                        'sync_warning', 'back_online' => 'warning',
                        'sync_completed' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('duration_seconds')
                    ->label('Durasi')
                    ->state(fn (OutletOfflineIncident $record): string => $record->duration_seconds !== null
                        ? app(OutletConnectivityService::class)->formatDuration($record->duration_seconds)
                        : '—'),
                TextColumn::make('sync_counts')
                    ->label('Sinkron / Total')
                    ->state(fn (OutletOfflineIncident $record): string => $record->offline_orders_count > 0
                        ? "{$record->synced_orders_count} / {$record->offline_orders_count}"
                        : '—'),
                TextColumn::make('failed_orders_count')
                    ->label('Gagal')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
                TextColumn::make('warnings_count')
                    ->label('Warning')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray'),
            ])
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('outlet_id')
                    ->label('Outlet')
                    ->options(fn (): array => Outlet::orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('event_type')
                    ->label('Jenis Kejadian')
                    ->options(OutletOfflineIncident::EVENT_LABELS),
                TernaryFilter::make('bermasalah')
                    ->label('Ada Gagal / Warning')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where(fn (Builder $q): Builder => $q
                            ->where('failed_orders_count', '>', 0)
                            ->orWhere('warnings_count', '>', 0)),
                        false: fn (Builder $query): Builder => $query
                            ->where('failed_orders_count', 0)
                            ->where('warnings_count', 0),
                    ),
                Filter::make('periode')
                    ->label('Periode')
                    ->schema([
                        DatePicker::make('dari')->label('Dari tanggal'),
                        DatePicker::make('sampai')->label('Sampai tanggal'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['dari'] ?? null, fn (Builder $q, string $d): Builder => $q->whereDate('created_at', '>=', $d))
                        ->when($data['sampai'] ?? null, fn (Builder $q, string $d): Builder => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([
                ViewAction::make()->iconButton()->tooltip('Lihat JSON detail & perangkat'),
            ])
            ->toolbarActions([])
            ->emptyStateIcon(Heroicon::OutlinedWifi)
            ->emptyStateHeading('Belum ada insiden offline tercatat')
            ->emptyStateDescription('Peristiwa pemulihan koneksi dan hasil sinkronisasi transaksi offline POS muncul di sini.');
    }
}
