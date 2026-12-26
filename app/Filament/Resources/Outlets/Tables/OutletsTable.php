<?php

namespace App\Filament\Resources\Outlets\Tables;

use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\Idr;
use App\Filament\Support\SharedCredentialSupport;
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
use Illuminate\Support\Str;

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
                TextColumn::make('modal_awal')
                    ->label('Modal Awal')
                    ->formatStateUsing(fn ($state): string => $state !== null ? Idr::format($state) : 'Belum dicatat')
                    ->placeholder('Belum dicatat')
                    ->alignEnd(),
                TextColumn::make('kasirs_count')->label('Staf Outlet')->alignCenter(),
                TextColumn::make('shared_username')
                    ->label('Username Login')
                    ->fontFamily('mono')
                    ->copyable()
                    ->copyMessage('Username login disalin')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('shared_password_plain')
                    ->label('Password Login')
                    ->fontFamily('mono')
                    ->badge()
                    ->color(fn (?string $state): string => filled($state) ? 'info' : 'gray')
                    ->placeholder(fn (Outlet $record): string => filled($record->shared_password) ? 'Putar untuk lihat' : 'Belum diatur')
                    ->copyable()
                    ->copyMessage('Password login disalin')
                    ->visible(fn (): bool => AdminPusatAccess::check()),
                TextColumn::make('pin')
                    ->label('PIN Outlet')
                    ->fontFamily('mono')
                    ->badge()
                    ->color(fn (?string $state): string => filled($state) ? 'success' : 'gray')
                    ->placeholder('Belum diatur')
                    ->copyable()
                    ->copyMessage('PIN outlet disalin')
                    ->visible(fn (): bool => AdminPusatAccess::check())
                    ->tooltip(fn (Outlet $record): string => $record->pin_updated_at
                        ? 'Diperbarui '.$record->pin_updated_at->format('d M Y H:i')
                        : 'Belum ada PIN outlet'),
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
                SharedCredentialSupport::rotateAction(
                    logPrefix: 'outlet',
                    defaultUsernameResolver: fn (Outlet $record): string => Str::slug($record->name).'.pos',
                    labelResolver: fn (Outlet $record): string => "outlet {$record->name}"
                ),
                Action::make('rotatePin')
                    ->label(fn (Outlet $record): string => $record->pin_hash ? 'Putar PIN' : 'Generate PIN')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color(fn (Outlet $record): string => $record->pin_hash ? 'warning' : 'primary')
                    ->visible(fn (): bool => AdminPusatAccess::check())
                    ->authorize(fn (): bool => AdminPusatAccess::check())
                    ->requiresConfirmation()
                    ->modalHeading(fn (Outlet $record): string => ($record->pin_hash ? 'Putar PIN outlet ' : 'Generate PIN outlet ').$record->name.'?')
                    ->modalDescription(fn (Outlet $record): string => $record->pin_hash
                        ? 'PIN outlet lama tidak berlaku lagi dan diganti dengan PIN 6 digit baru.'
                        : 'Membuat PIN 6 digit baru untuk verifikasi login POS outlet ini.')
                    ->action(function (Outlet $record): void {
                        $pin = $record->rotateOutletPin();

                        ActivityLogger::log(
                            'outlet.pin_rotated',
                            "Membuat/memutar PIN outlet {$record->name}",
                            $record,
                        );

                        Notification::make()
                            ->title("PIN outlet {$record->name}")
                            ->body("PIN: {$pin} — berlaku untuk login POS di outlet ini.")
                            ->success()
                            ->persistent()
                            ->send();
                    }),
                Action::make('toggleActive')
                    ->label(fn (Outlet $record) => $record->is_active ? 'Nonaktifkan' : 'Aktifkan')
                    ->icon(fn (Outlet $record) => $record->is_active ? Heroicon::OutlinedNoSymbol : Heroicon::OutlinedCheckCircle)
                    ->color(fn (Outlet $record) => $record->is_active ? 'danger' : 'success')
                    ->visible(fn () => AdminPusatAccess::check())
                    ->authorize(fn (): bool => AdminPusatAccess::check())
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
