<?php

namespace App\Filament\Resources\Companies\Tables;

use App\Filament\Resources\Companies\Schemas\CompanyForm;
use App\Filament\Support\AdminPusatAccess;
use App\Filament\Support\SharedCredentialSupport;
use App\Models\Company;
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

class CompaniesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('code')->label('Kode')->searchable()->sortable()->fontFamily('mono'),
                TextColumn::make('name')->label('Nama Perusahaan')->searchable()->sortable(),
                TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => CompanyForm::TYPES[$state] ?? $state)
                    ->sortable(),
                TextColumn::make('outlets_count')->label('Outlet')->alignCenter(),
                TextColumn::make('employees_count')->label('Pegawai')->alignCenter(),
                TextColumn::make('shared_username')->label('Username Bersama')->fontFamily('mono')->placeholder('—')->searchable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Jenis PT')
                    ->options(CompanyForm::TYPES),
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif'),
            ])
            ->recordActions([
                EditAction::make(),
                SharedCredentialSupport::rotateAction(
                    logPrefix: 'company',
                    defaultUsernameResolver: fn (Company $record): string => Str::lower($record->code).'.staff',
                    labelResolver: fn (Company $record): string => $record->name
                ),
                Action::make('toggleActive')
                    ->label(fn (Company $record) => $record->is_active ? 'Nonaktifkan' : 'Aktifkan')
                    ->icon(fn (Company $record) => $record->is_active ? Heroicon::OutlinedNoSymbol : Heroicon::OutlinedCheckCircle)
                    ->color(fn (Company $record) => $record->is_active ? 'danger' : 'success')
                    ->visible(fn () => AdminPusatAccess::check())
                    ->authorize(fn (): bool => AdminPusatAccess::check())
                    ->requiresConfirmation()
                    ->modalHeading(fn (Company $record) => ($record->is_active ? 'Nonaktifkan ' : 'Aktifkan ').$record->name.'?')
                    ->modalDescription(fn (Company $record) => $record->is_active
                        ? 'Perusahaan akan ditandai nonaktif. Data pegawai, outlet, dan stok sebelumnya tetap tersimpan.'
                        : 'Perusahaan akan diaktifkan kembali.')
                    ->action(function (Company $record): void {
                        $next = ! $record->is_active;
                        $record->update(['is_active' => $next]);

                        ActivityLogger::log(
                            $next ? 'company.activated' : 'company.deactivated',
                            ($next ? 'Mengaktifkan' : 'Menonaktifkan')." perusahaan {$record->name}",
                            $record
                        );

                        Notification::make()->title('Status perusahaan diperbarui.')->success()->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedBuildingOffice2)
            ->emptyStateHeading('Belum ada perusahaan')
            ->emptyStateDescription('Klik "Tambah Perusahaan" untuk menambahkan PT pertama.');
    }
}
