<?php

namespace App\Filament\Resources\Employees\Tables;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Support\EmployeePinSupport;
use App\Filament\Support\Idr;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class EmployeesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.name')
                    ->label('Pegawai')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('company.name')
                    ->label('PT')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('no_hp')
                    ->label('No. HP')
                    ->placeholder('—'),
                TextColumn::make('email')
                    ->placeholder('—'),
                TextColumn::make('employment_type')
                    ->label('Jenis')
                    ->formatStateUsing(fn (string $state) => $state === 'tetap' ? 'Tetap' : 'Paruh Waktu')
                    ->badge(),
                TextColumn::make('base_salary')
                    ->label('Gaji Pokok')
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->sortable(),
                TextColumn::make('joined_at')
                    ->label('Bergabung')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => $state === 'aktif' ? 'success' : 'gray'),
                EmployeePinSupport::pinColumn(),
            ])
            ->filters([
                SelectFilter::make('company_id')
                    ->label('PT')
                    ->options(fn () => Company::orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('status')
                    ->options(['aktif' => 'Aktif', 'nonaktif' => 'Nonaktif']),
            ])
            ->emptyStateIcon(Heroicon::OutlinedUsers)
            ->emptyStateHeading('Belum ada pegawai')
            ->emptyStateDescription('Data pegawai yang ditambahkan akan muncul di sini.')
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                EmployeePinSupport::generatePinAction(
                    userResolver: fn (Employee $record): ?User => $record->user,
                    visibilityResolver: fn (Employee $record): bool => $record->status === 'aktif' && (bool) $record->user?->is_active,
                ),
                Action::make('daftarWajah')
                    ->label('Daftar Wajah')
                    ->icon(Heroicon::OutlinedFaceSmile)
                    ->color('gray')
                    ->url(fn ($record) => route('pos.dev.enroll-face', ['user_id' => $record->user_id, 'return' => parse_url(EmployeeResource::getUrl('index'), PHP_URL_PATH)])),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->toolbarActions([
                BulkActionGroup::make([
                    EmployeePinSupport::generateSelectedPinsBulkAction(fn (Employee $record): ?User => $record->user),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
