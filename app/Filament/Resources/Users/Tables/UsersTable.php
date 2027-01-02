<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Support\AdminPusatAccess;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas(
                'employee',
                fn (Builder $employeeQuery): Builder => $employeeQuery->where('employee_type', 'outlet')
            ))
            ->recordUrl(null)
            ->columns([
                TextColumn::make('no')
                    ->label('No')
                    ->rowIndex(),
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('area')
                    ->label('Area')
                    ->state(fn (User $record, ListUsers $livewire): string => $livewire->getSelectedOutlet($record)?->area ?: '—'),
                TextColumn::make('kota')
                    ->label('Kota')
                    ->state(fn (User $record, ListUsers $livewire): string => $livewire->getSelectedOutlet($record)?->city_name ?: '—'),
                ImageColumn::make('photo_url')
                    ->label('Foto')
                    ->getStateUsing(fn (User $record): ?string => self::resolveEmployeePhotoUrl($record))
                    ->circular()
                    ->imageHeight(40)
                    ->placeholder('—'),
                ViewColumn::make('outlet_picker')
                    ->label('Outlet')
                    ->view('filament.tables.columns.outlet-picker'),
                ViewColumn::make('shift_picker')
                    ->label('Shift')
                    ->view('filament.tables.columns.shift-picker'),
            ])
            ->defaultSort('name')
            ->recordActions([
                Action::make('saveOutlet')
                    ->label('Simpan')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('primary')
                    ->button()
                    ->authorize(fn (): bool => AdminPusatAccess::check())
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => "Simpan outlet untuk {$record->name}?")
                    ->modalDescription(function (User $record, ListUsers $livewire): string {
                        $outlet = $livewire->getSelectedOutlet($record);
                        if (! $outlet) {
                            return 'Pilih outlet terlebih dahulu sebelum menyimpan.';
                        }

                        $shift = $livewire->getSelectedShift($record);
                        $meta = collect([
                            $shift ? "Shift {$shift}" : null,
                            $outlet->area ? "Area: {$outlet->area}" : null,
                            $outlet->city_name ? "Kota: {$outlet->city_name}" : null,
                        ])->filter()->implode(', ');

                        return "Akun {$record->name} akan disimpan ke {$outlet->name}".($meta !== '' ? " ({$meta})" : '').'.';
                    })
                    ->action(function (User $record, ListUsers $livewire): void {
                        $livewire->saveOutletAssignment($record);
                    }),
            ], position: RecordActionsPosition::AfterCells)
            ->recordActionsAlignment('end')
            ->emptyStateIcon(Heroicon::OutlinedKey)
            ->emptyStateHeading('Belum ada akun karyawan outlet')
            ->emptyStateDescription('Akun pengguna dibuat otomatis saat karyawan tipe Outlet disinkronkan dari sistem ERP.');
    }

    private static function resolveEmployeePhotoUrl(User $record): ?string
    {
        $raw = trim((string) ($record->employee?->photo_url ?? ''));
        if ($raw === '') {
            return null;
        }

        $photoBaseUrl = rtrim((string) config('erp_sync.photo_url'), '/');
        $erpBaseUrl = rtrim((string) config('erp_sync.url'), '/');

        if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://')) {
            if ($photoBaseUrl !== '' && $erpBaseUrl !== '' && str_starts_with($raw, $erpBaseUrl.'/')) {
                return $photoBaseUrl.substr($raw, strlen($erpBaseUrl));
            }

            return $raw;
        }

        if ($photoBaseUrl === '') {
            return $raw;
        }

        if (str_starts_with($raw, '/')) {
            return $photoBaseUrl.$raw;
        }

        return $photoBaseUrl.'/'.$raw;
    }
}
