<?php

namespace App\Filament\Resources\MenuSchedules\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Models\MenuSchedule;
use App\Models\Product;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MenuSchedulesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('available_from')
            ->columns([
                TextColumn::make('product.name')
                    ->label('Menu')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('product.category.name')
                    ->label('Kategori')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('window')
                    ->label('Jam Tersedia')
                    ->state(fn (MenuSchedule $record): string => $record->windowLabel())
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('available_from', $direction)),
                TextColumn::make('days')
                    ->label('Hari Tersedia')
                    ->state(fn (MenuSchedule $record): string => $record->daysLabel())
                    ->badge()
                    ->color('info'),
                TextColumn::make('current_status')
                    ->label('Status Saat Ini')
                    ->badge()
                    ->state(fn (MenuSchedule $record): string => ! $record->is_active ? 'Nonaktif' : ($record->isUnavailableAt() ? 'Tidak Dapat Dijual' : 'Tersedia'))
                    ->color(fn (string $state): string => match ($state) {
                        'Tidak Dapat Dijual' => 'danger',
                        'Tersedia' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('note')
                    ->label('Catatan')
                    ->placeholder('—')
                    ->limit(40)
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label('Diubah')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('product_id')
                    ->label('Menu')
                    ->options(fn (): array => Product::orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
                TernaryFilter::make('is_active')
                    ->label('Status Aturan')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (): bool => AdminPusatAccess::check())
                    ->after(function (MenuSchedule $record): void {
                        $menuName = $record->product?->name ?? "#{$record->product_id}";
                        ActivityLogger::log(
                            'settings.menu_schedule_deleted',
                            "Menghapus jadwal menu berjangka {$menuName} ({$record->windowLabel()})",
                            $record,
                        );
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedClock)
            ->emptyStateHeading('Belum ada jadwal menu berjangka')
            ->emptyStateDescription('Tambahkan jadwal "Jam Tersedia" untuk membatasi jam penjualan menu di semua outlet. Di luar jam tersebut, menu otomatis bertanda "Tidak Dapat Dijual".');
    }
}
