<?php

namespace App\Filament\Resources\Employees\Schemas;

use App\Filament\Support\Idr;
use App\Models\Employee;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class EmployeeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('display_name')->label('Pegawai'),
                TextEntry::make('user.username')->label('Username Login')->placeholder('—'),
                TextEntry::make('company.name')->label('PT'),
                TextEntry::make('jenis_kelamin')
                    ->label('Jenis Kelamin')
                    ->formatStateUsing(fn (?string $state) => $state === 'L' ? 'Laki-laki' : ($state === 'P' ? 'Perempuan' : '—')),
                TextEntry::make('no_hp')->label('Nomor HP')->placeholder('—'),
                TextEntry::make('email')->placeholder('—'),
                TextEntry::make('employment_status_name')
                    ->label('Jenis Kepegawaian')
                    ->state(fn (Employee $record): string => filled($record->employment_status_name)
                        ? (string) $record->employment_status_name
                        : ($record->employment_type === 'tetap' ? 'Tetap' : 'Paruh Waktu')),
                TextEntry::make('daily_payroll_amount')
                    ->label('Nominal Payroll Harian')
                    ->state(fn (Employee $record) => $record->daily_payroll_amount ?? $record->base_salary)
                    ->formatStateUsing(fn ($state) => Idr::format($state)),
                TextEntry::make('joined_at')->label('Tanggal Bergabung')->date('d M Y'),
                TextEntry::make('ended_at')->label('Tanggal Berhenti')->date('d M Y')->placeholder('—'),
                TextEntry::make('status')
                    ->badge()
                    ->color(fn (string $state) => $state === 'aktif' ? 'success' : 'gray'),
            ]);
    }
}
