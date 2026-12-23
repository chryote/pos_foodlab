<?php

namespace App\Filament\Resources\PrinterConnectionLogs\Tables;

use App\Models\Outlet;
use App\Models\PrinterConnectionLog;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PrinterConnectionLogsTable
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
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('user.name')
                    ->label('Kasir')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('mode')
                    ->label('Mode')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => PrinterConnectionLog::MODE_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'bluetooth' => 'info',
                        'usb' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('operation')
                    ->label('Aksi')
                    ->formatStateUsing(fn (string $state): string => PrinterConnectionLog::OPERATION_LABELS[$state] ?? $state),
                TextColumn::make('printer_name')
                    ->label('Printer')
                    ->placeholder('Belum terpilih')
                    ->searchable(),
                TextColumn::make('device_label')
                    ->label('Perangkat')
                    ->placeholder('—')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('error_message')
                    ->label('Pesan Error')
                    ->searchable()
                    ->limit(80)
                    ->wrap(),
                TextColumn::make('bytes_progress')
                    ->label('Terkirim')
                    ->state(fn (PrinterConnectionLog $record): string => $record->bytes_total !== null
                        ? ($record->bytes_sent ?? 0).' / '.$record->bytes_total.' B'
                        : '—'),
                TextColumn::make('duration_ms')
                    ->label('Durasi')
                    ->state(fn (PrinterConnectionLog $record): string => $record->duration_ms !== null
                        ? $record->duration_ms.' ms'
                        : '—'),
            ])
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('outlet_id')
                    ->label('Outlet')
                    ->options(fn (): array => Outlet::orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('mode')
                    ->label('Mode')
                    ->options(PrinterConnectionLog::MODE_LABELS),
                SelectFilter::make('operation')
                    ->label('Aksi')
                    ->options(PrinterConnectionLog::OPERATION_LABELS),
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
                ViewAction::make()->iconButton()->tooltip('Lihat detail handshake & metrik'),
            ])
            ->toolbarActions([])
            ->emptyStateIcon(Heroicon::OutlinedPrinter)
            ->emptyStateHeading('Belum ada kegagalan printer tercatat')
            ->emptyStateDescription('Log perangkat, trace handshake GATT/USB, dan metrik error muncul di sini bila koneksi/cetak gagal.');
    }
}
