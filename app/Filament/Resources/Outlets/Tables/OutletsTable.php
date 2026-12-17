<?php

namespace App\Filament\Resources\Outlets\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Models\Outlet;
use App\Services\ActivityLogger;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class OutletsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nama Outlet')->searchable()->sortable(),
                TextColumn::make('company.name')->label('Perusahaan')->sortable(),
                TextColumn::make('address')->label('Alamat')->placeholder('—')->wrap()->searchable(),
                TextColumn::make('spv_regional')
                    ->label('SPV Regional')
                    ->state(function (Outlet $record): ?string {
                        return $record->userRoles
                            ->firstWhere('role', 'spv_regional')
                            ?->user?->name;
                    })
                    ->placeholder('Belum ditugaskan'),
                TextColumn::make('kasirs_count')->label('Kasir Aktif')->alignCenter(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                SelectFilter::make('company_id')
                    ->label('Perusahaan')
                    ->relationship('company', 'name'),
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('toggleActive')
                    ->label(fn (Outlet $record) => $record->is_active ? 'Nonaktifkan' : 'Aktifkan')
                    ->icon(fn (Outlet $record) => $record->is_active ? Heroicon::OutlinedNoSymbol : Heroicon::OutlinedCheckCircle)
                    ->color(fn (Outlet $record) => $record->is_active ? 'danger' : 'success')
                    ->visible(fn () => AdminPusatAccess::check())
                    ->requiresConfirmation()
                    ->modalHeading(fn (Outlet $record) => ($record->is_active ? 'Nonaktifkan ' : 'Aktifkan ').$record->name.'?')
                    ->modalDescription(fn (Outlet $record) => $record->is_active
                        ? 'Outlet akan ditandai nonaktif. Data transaksi dan stok sebelumnya tetap tersimpan.'
                        : 'Outlet akan diaktifkan kembali.')
                    ->action(function (Outlet $record): void {
                        $next = ! $record->is_active;
                        $record->update(['is_active' => $next]);

                        ActivityLogger::log(
                            $next ? 'outlet.activated' : 'outlet.deactivated',
                            ($next ? 'Mengaktifkan' : 'Menonaktifkan')." outlet {$record->name}",
                            $record
                        );

                        Notification::make()->title('Status outlet diperbarui.')->success()->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedBuildingStorefront)
            ->emptyStateHeading('Belum ada outlet')
            ->emptyStateDescription('Klik "Tambah Outlet" untuk menambahkan outlet pertama.');
    }
}
