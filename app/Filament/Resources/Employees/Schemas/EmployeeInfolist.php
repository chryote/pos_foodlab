<?php

namespace App\Filament\Resources\Employees\Schemas;

use App\Filament\Support\Idr;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class EmployeeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('user.name')->label('Pegawai'),
                TextEntry::make('user.username')->label('Username Login'),
                TextEntry::make('company.name')->label('PT'),
                TextEntry::make('jenis_kelamin')
                    ->label('Jenis Kelamin')
                    ->formatStateUsing(fn (?string $state) => $state === 'L' ? 'Laki-laki' : ($state === 'P' ? 'Perempuan' : '—')),
                TextEntry::make('no_hp')->label('Nomor HP')->placeholder('—'),
                TextEntry::make('email')->placeholder('—'),
                TextEntry::make('employment_type')
                    ->label('Jenis Kepegawaian')
                    ->formatStateUsing(fn (string $state) => $state === 'tetap' ? 'Tetap' : 'Paruh Waktu'),
                TextEntry::make('base_salary')->label('Gaji Pokok')->formatStateUsing(fn ($state) => Idr::format($state)),
                TextEntry::make('joined_at')->label('Tanggal Bergabung')->date('d M Y'),
                TextEntry::make('ended_at')->label('Tanggal Berhenti')->date('d M Y')->placeholder('—'),
                TextEntry::make('status')
                    ->badge()
                    ->color(fn (string $state) => $state === 'aktif' ? 'success' : 'gray'),
                TextEntry::make('todayPin.pin')
                    ->label('PIN Hari Ini')
                    ->fontFamily('mono')
                    ->badge()
                    ->color(fn (?string $state): string => filled($state) ? 'success' : 'gray')
                    ->placeholder('Belum dibuat')
                    ->copyable()
                    ->copyMessage('PIN disalin'),
                TextEntry::make('todayPin.generated_at')
                    ->label('PIN Dibuat Pada')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—'),
            ]);
    }
}
