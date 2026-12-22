<?php

namespace App\Filament\Resources\ActivityLogs\Tables;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ActivityLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Pengguna')
                    ->placeholder('Sistem / tidak login')
                    ->searchable(),
                TextColumn::make('group')
                    ->label('Kategori')
                    ->state(fn ($record) => $record->group)
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ActivityLogger::GROUPS[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'auth' => 'gray',
                        'profile' => 'info',
                        'attendance' => 'success',
                        'stock', 'cash', 'payroll', 'settings' => 'warning',
                        default => 'primary',
                    }),
                TextColumn::make('description')
                    ->label('Aktivitas')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('ip_address')
                    ->label('IP')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('user_id')
                    ->label('Pengguna')
                    ->options(fn () => User::whereIn('id', ActivityLog::query()->select('user_id')->whereNotNull('user_id')->distinct())->orderBy('name')->pluck('name', 'id'))
                    ->searchable(),
                SelectFilter::make('group')
                    ->label('Kategori')
                    ->options(ActivityLogger::GROUPS)
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->where('action', 'like', $data['value'].'.%')
                        : $query),
                Filter::make('periode')
                    ->label('Periode')
                    ->schema([
                        DatePicker::make('dari')->label('Dari tanggal'),
                        DatePicker::make('sampai')->label('Sampai tanggal'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['dari'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['sampai'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->recordActions([])
            ->toolbarActions([])
            ->emptyStateIcon(Heroicon::OutlinedClipboardDocumentList)
            ->emptyStateHeading('Belum ada aktivitas tercatat')
            ->emptyStateDescription('Aktivitas penting (persetujuan, koreksi stok, setoran, login) muncul di sini.');
    }
}
