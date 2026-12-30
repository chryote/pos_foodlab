<?php

namespace App\Filament\Resources\Employees\Tables;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Support\Idr;
use App\Models\Company;
use App\Models\Employee;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EmployeesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('display_name')
                    ->label('Pegawai')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $q) use ($search): void {
                            $q->where('employees.name', 'like', "%{$search}%")
                                ->orWhereHas('user', fn (Builder $uq) => $uq->where('name', 'like', "%{$search}%"));
                        });
                    })
                    ->sortable(['name']),
                TextColumn::make('company.name')
                    ->label('PT')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('no_hp')
                    ->label('No. HP')
                    ->placeholder('—'),
                TextColumn::make('email')
                    ->placeholder('—'),
                TextColumn::make('employment_status_name')
                    ->label('Jenis')
                    ->state(fn (Employee $record): string => filled($record->employment_status_name)
                        ? (string) $record->employment_status_name
                        : ($record->employment_type === 'tetap' ? 'Tetap' : 'Paruh Waktu'))
                    ->badge(),
                TextColumn::make('daily_payroll_amount')
                    ->label('Nominal Payroll Harian')
                    ->state(fn (Employee $record) => $record->daily_payroll_amount ?? $record->base_salary)
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw("COALESCE(daily_payroll_amount, base_salary) {$direction}")),
                TextColumn::make('joined_at')
                    ->label('Bergabung')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => $state === 'aktif' ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('company_id')
                    ->label('PT')
                    ->options(fn () => Company::orderBy('name')->pluck('name', 'id')),
                SelectFilter::make('status')
                    ->options(['aktif' => 'Aktif', 'nonaktif' => 'Nonaktif'])
                    ->default('aktif'),
            ])
            ->emptyStateIcon(Heroicon::OutlinedUsers)
            ->emptyStateHeading('Belum ada pegawai')
            ->emptyStateDescription('Data pegawai disinkronkan dari sistem ERP.')
            ->recordActions([
                ViewAction::make(),
                Action::make('daftarWajah')
                    ->label('Daftar Wajah')
                    ->icon(Heroicon::OutlinedFaceSmile)
                    ->color('gray')
                    ->visible(fn (Employee $record): bool => $record->user_id !== null)
                    ->url(fn (Employee $record) => route('pos.dev.enroll-face', ['user_id' => $record->user_id, 'return' => parse_url(EmployeeResource::getUrl('index'), PHP_URL_PATH)])),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start');
    }
}
